<?php

namespace App\Crm\Rgpd;

use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Propositions\Propositions;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * MC-18 — les contenus transmis par les apporteurs qui ont dépassé leur durée. COMPTE par défaut ; ne vide que si on le demande ET si
 * `CRM_PURGE_ENABLED` vaut vrai (contrôlé ici aussi, à chaque lot : aucun appelant ne peut passer outre).
 *
 * Vider : le contenu part (`charge`, `candidats`, valeurs du journal), la ligne, son statut et ses dates restent. Rien n'est supprimé.
 *
 * AUCUN REFUS NE SE PERD. Une ligne vidée par une opposition n'a plus de contenu : elle n'est ni comptée ni écrite. Une ligne n'est vidée que si l'on a la PREUVE
 * qu'aucun refus connu ce jour ne touche la personne : ni sur ses transmissions, ni sur leur journal, ni sur sa fiche ({@see AppliquerEnrichissement::refusConnu()}).
 * Sinon, ou au doute (lecture impossible, ancienne adresse déjà effacée du journal), elle est GARDÉE ENTIÈRE, son journal aussi, et comptée à part. Sinon, une ligne mise à l'écart par un effacement garde sa marque, et son nom y devient l'empreinte que la réception
 * sait déjà lire ({@see TransmissionsDuDemandeur::traceDuNom()}) ; si une seule empreinte n'y suffit pas, la ligne est gardée entière.
 * Une demande RGPD ouverte retient l'écriture : ces lignes sont parfois seules à relier la personne à ses autres coordonnées.
 *
 * @phpstan-type Comptes array{validees: int, refusees: int, opposees: int, journal: int, gardees: int}
 */
final class DureesTransmissions
{
    /** Mois après la décision, par statut. Les autres statuts n'ont pas de durée décidée. */
    public const MOIS = ['validee' => 12, 'refusee' => 3, 'opposee' => 3];

    /** La fenêtre « Annuler ce lot ». */
    public const JOURNAL_JOURS = AnnulerLotEnrichissement::JOURS;

    public const LOT = 200;

    /** Ce qui reste dans la `charge` : marque et empreinte d'un effacement, confirmation humaine. Ni nom ni coordonnée. */
    private const PREUVES = [TransmissionsDuDemandeur::MARQUE, 'nom_efface', 'doute', 'confirmation_humaine'];

    private const VALEURS = "(valeur_avant <> '[effacé]' OR valeur_apres <> '[effacé]')";

    public function __construct(private readonly AppliquerEnrichissement $appliquer) {}

    /** @return list<string> tous les espaces, corbeille comprise : une durée y court aussi */
    public function espaces(): array
    {
        return array_values(array_map(static fn (stdClass $e): string => (string) $e->id, DB::table('workspaces')->orderBy('id')->get(['id', 'deleted_at'])->all()));
    }

    /** Demandes RGPD pas encore traitées, tous espaces : une adresse opposée l'est partout. */
    public function demandesOuvertes(): int
    {
        return array_sum(array_map(static fn (string $ws): int => WorkspaceContext::run($ws, static fn (): int => self::demandes($ws)), $this->espaces()));
    }

    /**
     * Un espace, par petits lots, chacun dans sa transaction : rejouable, une interruption ne perd rien.
     *
     * @return Comptes ce qui est échu ; en écriture, ce qui vient d'être vidé
     *
     * @throws DomainException écriture demandée alors qu'elle est fermée, ou retenue par une demande
     */
    public function passer(string $espace, bool $ecrire = false): array
    {
        return WorkspaceContext::run($espace, function () use ($espace, $ecrire): array {
            $maintenant = CarbonImmutable::now();
            [$n, $gardees] = [[], []]; // une transmission gardée ne compte qu'une fois, ligne et journal
            foreach (self::MOIS as $statut => $mois) {
                // Sans débordement : trois mois avant le 31 mai, c'est fin février, pas début mars.
                $avant = $maintenant->subMonthsNoOverflow($mois)->toIso8601String();
                $n[$statut] = $this->parLots($espace, $ecrire, function (int $apres) use ($espace, $statut, $avant, $ecrire, &$gardees): array {
                    return $this->lignes($espace, $statut, $avant, $apres, $ecrire, $gardees);
                });
            }
            // Après les lignes : tant qu'il se lit, le journal prouve ce qu'elles peuvent perdre.
            $avant = $maintenant->subDays(self::JOURNAL_JOURS)->toIso8601String();
            $n['journal'] = $this->parLots($espace, $ecrire, function (int $apres) use ($espace, $avant, $ecrire, &$gardees): array {
                return $this->journal($espace, $avant, $apres, $ecrire, $gardees);
            });

            return ['validees' => $n['validee'], 'refusees' => $n['refusee'], 'opposees' => $n['opposee'], 'journal' => $n['journal'], 'gardees' => count($gardees)];
        });
    }

    /** @param  callable(int): array{0: ?int, 1: int}  $lot  reçoit le dernier numéro vu ; rend le sien (`null` : fini) et son compte */
    private function parLots(string $espace, bool $ecrire, callable $lot): int
    {
        [$total, $dernier] = [0, 0];
        do {
            [$dernier, $n] = $ecrire ? DB::transaction(static function () use ($espace, $lot, $dernier): array {
                // Même verrou que la réception, la validation et l'effacement : ce qu'on vide ne change pas sous nos yeux.
                ReseauEnrichissementIngest::verrouiller($espace);
                self::exigerOuverte($espace);

                return $lot($dernier);
            }) : $lot($dernier);
            $total += $n;
        } while ($dernier !== null);

        return $total;
    }

    private static function exigerOuverte(string $espace): void
    {
        if (config('crm.purges_enabled') !== true) {
            throw new DomainException('CRM_PURGE_ENABLED n’est pas à vrai');
        }
        if (self::demandes($espace) > 0) {
            throw new DomainException('une demande RGPD attend encore d’être traitée');
        }
    }

    private static function demandes(string $espace): int
    {
        return DB::table('rgpd_requests')->where('workspace_id', $espace)->whereIn('status', ['pending', 'processing'])->count();
    }

    /**
     * Par transmission : la fonction de la table, seule à pouvoir réécrire le journal, n'en prend qu'une.
     *
     * @param  array<int, true>  $gardees
     * @return array{0: ?int, 1: int}
     */
    private function journal(string $espace, string $avant, int $apres, bool $ecrire, array &$gardees): array
    {
        $echues = static fn (): Builder => DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('le', '<', $avant)->whereRaw(self::VALEURS);
        $ids = $echues()->where('enrichissement_id', '>', $apres)->distinct()->orderBy('enrichissement_id')->limit(self::LOT)->pluck('enrichissement_id')->all();
        if ($ids === []) {
            return [null, 0];
        }
        $aEffacer = [];
        foreach (DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('id', $ids)->orderBy('id')->get(['id', 'charge']) as $l) {
            if ($this->refusee($espace, self::charge($l))) {
                $gardees[(int) $l->id] = true;
            } else {
                $aEffacer[] = (int) $l->id;
            }
        }
        $n = $echues()->whereIn('enrichissement_id', $aEffacer)->count();
        foreach ($ecrire ? $aEffacer : [] as $id) {
            DB::select('SELECT reseau_enrichissements_journal_effacer(?::timestamptz, ?::bigint)', [$avant, $id]);
        }

        return [(int) end($ids), $n];
    }

    /**
     * @param  array<int, true>  $gardees
     * @return array{0: ?int, 1: int} dernier numéro vu, lignes échues
     */
    private function lignes(string $espace, string $statut, string $avant, int $apres, bool $ecrire, array &$gardees): array
    {
        // Une ligne opposée n'a souvent pas de date de décision : la sienne est celle de son dernier changement, l'opposition.
        $date = $statut === 'opposee' ? 'GREATEST(decidee_le, updated_at)' : 'decidee_le';
        $lignes = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('statut', $statut)->where('id', '>', $apres)->whereRaw("{$date} < ?::timestamptz", [$avant])
            ->whereRaw("(candidats <> '[]'::jsonb OR charge - ?::text[] <> '{}'::jsonb)", ['{' . implode(',', [...self::PREUVES, 'carnet_ref']) . '}'])
            ->orderBy('id')->limit(self::LOT)->when($ecrire, static fn (Builder $q): Builder => $q->lockForUpdate())->get(['id', 'charge']);
        if ($lignes->isEmpty()) {
            return [null, 0];
        }
        $n = 0;
        foreach ($lignes as $l) {
            $charge = self::charge($l);
            $reste = $this->refusee($espace, $charge, (int) $l->id) ? null : self::reste($charge);
            if ($reste === null) {
                $gardees[(int) $l->id] = true;

                continue;
            }
            $n++;
            if ($ecrire) {
                // `updated_at` ne bouge pas : sur une ligne opposée, il date l'opposition.
                DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $l->id)->update(['charge' => json_encode((object) $reste, JSON_THROW_ON_ERROR), 'candidats' => '[]']);
            }
        }

        return [(int) $lignes->last()->id, $n];
    }

    /** @return array<string, mixed> */
    private static function charge(stdClass $ligne): array
    {
        return json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Un refus touche-t-il la personne aujourd'hui ? Au doute, oui.
     *
     * @param  array<string, mixed>  $charge
     * @param  ?int  $aVider  la ligne qu'on s'apprête à vider : son journal doit encore dire toutes les anciennes coordonnées
     */
    private function refusee(string $espace, array $charge, ?int $aVider = null): bool
    {
        if (AppliquerEnrichissement::personnes($charge) === []) {
            return false; // entreprise seule, ou déjà vidée : personne à relier
        }
        if (! is_string($charge['carnet_ref'] ?? null)) {
            return true;
        }
        try {
            // Transaction imbriquée : une lecture en erreur ne condamne pas celle du lot.
            return DB::transaction(function () use ($espace, $charge, $aVider): bool {
                return ($aVider !== null && DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('enrichissement_id', $aVider)->where('entite', 'personne')
                    ->whereIn('champ', ['email', 'phone'])->where('valeur_avant', Propositions::EFFACE)->exists()) || $this->appliquer->refusConnu($espace, $charge['carnet_ref']);
            });
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return ?array<string, mixed> les seules preuves ; `null` : elles ne tiendraient pas sans le contenu
     */
    private static function reste(array $charge): ?array
    {
        $preuves = array_intersect_key($charge, array_flip(self::PREUVES));
        if (! isset($charge[TransmissionsDuDemandeur::MARQUE])) {
            return $preuves;
        }
        $carnet = $charge['carnet_ref'] ?? null;
        if (! is_string($carnet)) {
            return null;
        }
        $traces = [];
        foreach (AppliquerEnrichissement::personnes($charge) as $rang => $p) {
            if (! TransmissionsDuDemandeur::estEcartee($charge, $rang)) {
                continue;
            }
            if (TransmissionsDuDemandeur::parNom($p)->noms() === []) {
                return null;
            }
            $traces[] = TransmissionsDuDemandeur::traceDuNom($carnet, $p, true);
        }
        $traces = array_unique($traces, SORT_REGULAR);

        return count($traces) === 1 ? ['carnet_ref' => $carnet] + $traces[0] + $preuves : null;
    }
}
