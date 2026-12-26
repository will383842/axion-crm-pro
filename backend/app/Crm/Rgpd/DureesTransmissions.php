<?php

namespace App\Crm\Rgpd;

use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\OppositionsTelephone;
use App\Crm\Propositions\Propositions;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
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
 * Le journal se vide avant la ligne (90 jours, contre 12 mois), une fois prouvé qu'aucun refus ne touche les anciennes coordonnées qu'il donne : la ligne le retient
 * ({@see self::JOURNAL_CONTROLE}), et pourra être vidée à son tour. Un refus arrivé plus tard à une ancienne coordonnée est au registre ; la garder n'y relierait rien.
 * Une demande RGPD ouverte retient l'écriture : ces lignes sont parfois seules à relier la personne à ses autres coordonnées.
 *
 * Les numéros opposés ne se lisent qu'UNE FOIS PAR LOT ({@see OppositionsTelephone}). Un lot juge donc d'abord, et n'écrit qu'à la fin, après avoir vérifié
 * qu'aucun refus n'est arrivé depuis cette lecture ({@see self::aucunRefusDepuis()}) ; sinon ses lignes sont gardées, le passage suivant les reprendra.
 *
 * @phpstan-type Vidage array{id: int, n: int, prouvee: bool, geste: Closure(): mixed}
 * @phpstan-type Comptes array{validees: int, refusees: int, opposees: int, journal: int, gardees: int}
 */
final class DureesTransmissions
{
    /** Mois après la décision, par statut. Les autres statuts n'ont pas de durée décidée. */
    public const MOIS = ['validee' => 12, 'refusee' => 3, 'opposee' => 3];

    /** La fenêtre « Annuler ce lot ». */
    public const JOURNAL_JOURS = AnnulerLotEnrichissement::JOURS;

    public const LOT = 200;

    /** Un lot qui écrit tient le verrou de l'espace, et la réception attend : passé ce temps, il se termine et le suivant reprend. */
    public const SECONDES = 2;

    /** Ce qui reste dans la `charge` : marque et empreinte d'un effacement, confirmation humaine, repères des fiches d'un autre nom. Ni nom ni coordonnée. */
    private const PREUVES = [TransmissionsDuDemandeur::MARQUE, 'nom_efface', 'doute', 'confirmation_humaine', 'fiches_d_un_autre_nom'];

    /** Clé de la `charge` : dernière ligne du journal dont une ancienne coordonnée a été effacée ICI, donc après contrôle des refus. Part avec le contenu. */
    private const JOURNAL_CONTROLE = 'journal_controle';

    /** Celles des tables de refus que l'application peut fermer un instant aux écritures ; elle n'en a pas le droit sur les registres en ajout seul. */
    private const A_FERMER = 'opt_out, email_suppressions, envoi_oppositions, rgpd_requests, contacts_retires';

    /** Tout ce qui fait refuser une personne, en un nombre par table : une ligne ajoutée ou changée le change. */
    private const ETAT_DES_REFUS = "SELECT string_agg(n || ':' || coalesce(h, 0), ' ' ORDER BY t) AS etat FROM (
        SELECT 1 AS t, count(*) AS n, sum(hashtextextended(xmin::text || ctid::text, 0)) AS h FROM opt_out
        UNION ALL SELECT 2, count(*), sum(hashtextextended(xmin::text || ctid::text, 0)) FROM email_suppressions
        UNION ALL SELECT 3, count(*), sum(hashtextextended(xmin::text || ctid::text, 0)) FROM envoi_oppositions WHERE workspace_id = :ws
        UNION ALL SELECT 4, count(*), sum(hashtextextended(xmin::text || ctid::text, 0)) FROM rgpd_requests WHERE workspace_id = :ws
        UNION ALL SELECT 5, count(*), sum(hashtextextended(xmin::text || ctid::text, 0)) FROM contacts_retires WHERE workspace_id = :ws
        UNION ALL SELECT 6, count(*), sum(hashtextextended(xmin::text || ctid::text, 0)) FROM envoi_oppositions_registre WHERE workspace_id = :ws
        UNION ALL SELECT 7, count(*), sum(hashtextextended(xmin::text || ctid::text, 0)) FROM commerciaux_collectes_oppositions WHERE workspace_id = :ws
        UNION ALL SELECT 10, count(*), sum(hashtextextended(xmin::text || ctid::text, 0)) FROM commerciaux_collectes_oppositions_canaux WHERE workspace_id = :ws
        UNION ALL SELECT 8, count(*), sum(hashtextextended(id::text, 0)) FROM personnes WHERE workspace_id = :ws AND opposition_at IS NOT NULL
        UNION ALL SELECT 9, count(*), sum(hashtextextended(concat_ws('|', id, deleted_at IS NULL, metadata ->> 'telephone_ecarte_le', metadata ->> 'mis_a_l_ecart_le', metadata ->> 'opposition_presse_le', metadata ->> 'motif'), 0))
            FROM contacts WHERE workspace_id = :ws AND (deleted_at IS NOT NULL OR jsonb_exists_any(metadata, ARRAY['telephone_ecarte_le', 'mis_a_l_ecart_le', 'opposition_presse_le', 'motif']))
    ) e";

    private const VALEURS = "(valeur_avant <> '[effacé]' OR valeur_apres <> '[effacé]')";

    /** @var ?array{etat: string, numeros: OppositionsTelephone} les refus du lot en cours, lus à la première personne à juger */
    private ?array $refus = null;

    /** Heure (`microtime`) où le lot en cours s'arrête de juger ; à blanc, il ne tient aucun verrou : jamais. */
    private float $fin = INF;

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
                $n[$statut] = $this->parLots($espace, $ecrire, $gardees, function (int $apres) use ($espace, $statut, $avant, $ecrire, &$gardees): array {
                    return $this->lignes($espace, $statut, $avant, $apres, $ecrire, $gardees);
                });
            }
            // Après les lignes : tant qu'il se lit, le journal prouve ce qu'elles peuvent perdre.
            $avant = $maintenant->subDays(self::JOURNAL_JOURS)->toIso8601String();
            $n['journal'] = $this->parLots($espace, $ecrire, $gardees, function (int $apres) use ($espace, $avant, &$gardees): array {
                return $this->journal($espace, $avant, $apres, $gardees);
            });

            return ['validees' => $n['validee'], 'refusees' => $n['refusee'], 'opposees' => $n['opposee'], 'journal' => $n['journal'], 'gardees' => count($gardees)];
        });
    }

    /**
     * @param  array<int, true>  $gardees
     * @param  callable(int): array{0: ?int, 1: list<Vidage>}  $lot  reçoit le dernier numéro vu ; rend le sien (`null` : fini) et ce qu'il y a à vider
     */
    private function parLots(string $espace, bool $ecrire, array &$gardees, callable $lot): int
    {
        [$total, $dernier] = [0, 0];
        do {
            [$this->refus, $this->fin] = [null, INF];
            [$dernier, $n] = $ecrire ? DB::transaction(function () use ($espace, $lot, $dernier, &$gardees): array {
                // Même verrou que la réception, la validation et l'effacement : ce qu'on vide ne change pas sous nos yeux.
                ReseauEnrichissementIngest::verrouiller($espace);
                $this->fin = microtime(true) + self::SECONDES;
                self::exigerOuverte($espace);
                [$vu, $vidages] = $lot($dernier);
                if (in_array(true, array_column($vidages, 'prouvee'), true) && ! $this->aucunRefusDepuis($espace)) {
                    foreach ($vidages as $i => $v) {
                        if ($v['prouvee']) {
                            $gardees[$v['id']] = true;
                            unset($vidages[$i]);
                        }
                    }
                }
                foreach ($vidages as $v) {
                    $v['geste']();
                }

                return [$vu, array_sum(array_column($vidages, 'n'))];
            }) : (static fn (array $r): array => [$r[0], array_sum(array_column($r[1], 'n'))])($lot($dernier));
            $total += $n;
        } while ($dernier !== null);
        $this->refus = null;

        return $total;
    }

    /**
     * Les numéros opposés, lus une fois pour le lot ; l'état des refus se relève AVANT : ce qui arrive entre les deux se verra.
     */
    private function numerosOpposes(string $espace): OppositionsTelephone
    {
        $this->refus ??= ['etat' => self::etatDesRefus($espace), 'numeros' => OppositionsTelephone::lire($espace)];

        return $this->refus['numeros'];
    }

    private static function etatDesRefus(string $espace): string
    {
        return (string) DB::scalar(str_replace(':ws', '?::uuid', self::ETAT_DES_REFUS), array_fill(0, substr_count(self::ETAT_DES_REFUS, ':ws'), $espace));
    }

    /**
     * Juste avant d'écrire : aucun refus n'a été validé depuis le début du lot, et aucun n'est en cours d'écriture. Les tables restent fermées aux écritures
     * jusqu'à la fin de la transaction, le temps d'écrire le lot. SANS ATTENDRE : qui inscrit un refus peut attendre notre verrou d'espace. Au doute, non.
     *
     * Reste hors d'atteinte : sur les registres en ajout seul, `personnes` et `contacts`, un refus pas encore validé à cet instant. Il passe pour postérieur.
     */
    private function aucunRefusDepuis(string $espace): bool
    {
        try {
            return DB::transaction(function () use ($espace): bool {
                DB::statement('LOCK TABLE ' . self::A_FERMER . ' IN SHARE MODE NOWAIT');

                return $this->refus !== null && self::etatDesRefus($espace) === $this->refus['etat'];
            });
        } catch (QueryException) {
            return false;
        }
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
     * @return array{0: ?int, 1: list<Vidage>}
     */
    private function journal(string $espace, string $avant, int $apres, array &$gardees): array
    {
        $echues = static fn (): Builder => DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('le', '<', $avant)->whereRaw(self::VALEURS);
        $ids = $echues()->where('enrichissement_id', '>', $apres)->distinct()->orderBy('enrichissement_id')->limit(self::LOT)->pluck('enrichissement_id')->all();
        if ($ids === []) {
            return [null, []];
        }
        $n = $echues()->whereIn('enrichissement_id', $ids)->selectRaw('enrichissement_id, count(*) AS n')->groupBy('enrichissement_id')->pluck('n', 'enrichissement_id')->all();
        $vidages = [];
        foreach (DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('id', $ids)->orderBy('id')->get(['id', 'charge']) as $l) {
            [$id, $charge] = [(int) $l->id, self::charge($l)];
            // Ligne gardée dans ce passage : son journal aussi, sinon la preuve manquerait à la relance.
            if (isset($gardees[$id]) || $this->refusee($espace, $charge)) {
                $gardees[$id] = true;
            } else {
                $vidages[] = ['id' => $id, 'n' => (int) ($n[$id] ?? 0), 'prouvee' => $prouvee = AppliquerEnrichissement::personnes($charge) !== [],
                    'geste' => static function () use ($espace, $avant, $id, $charge, $prouvee): void {
                        $controle = ! $prouvee || self::ancienneCoordonneePerdue($espace, $id, $charge) ? null
                            : self::anciennesCoordonnees($espace, $id)->where('le', '<', $avant)->whereNotNull('valeur_avant')->max('id');
                        DB::select('SELECT reseau_enrichissements_journal_effacer(?::timestamptz, ?::bigint)', [$avant, $id]);
                        $controle === null || DB::update('UPDATE reseau_enrichissements SET charge = charge || jsonb_build_object(?::text, ?::bigint) WHERE workspace_id = ? AND id = ?', [self::JOURNAL_CONTROLE, $controle, $espace, $id]);
                    }];
            }
            if (microtime(true) > $this->fin) {
                return [$id, $vidages];
            }
        }

        return [(int) end($ids), $vidages];
    }

    /**
     * @param  array<int, true>  $gardees
     * @return array{0: ?int, 1: list<Vidage>} dernier numéro vu, lignes à vider
     */
    private function lignes(string $espace, string $statut, string $avant, int $apres, bool $ecrire, array &$gardees): array
    {
        // Une ligne opposée n'a souvent pas de date de décision : la sienne est celle de son dernier changement, l'opposition.
        $date = $statut === 'opposee' ? 'GREATEST(decidee_le, updated_at)' : 'decidee_le';
        $lignes = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('statut', $statut)->where('id', '>', $apres)->whereRaw("{$date} < ?::timestamptz", [$avant])
            ->whereRaw("(candidats <> '[]'::jsonb OR charge - ?::text[] <> '{}'::jsonb)", ['{' . implode(',', [...self::PREUVES, 'carnet_ref']) . '}'])
            ->orderBy('id')->limit(self::LOT)->when($ecrire, static fn (Builder $q): Builder => $q->lockForUpdate())->get(['id', 'charge']);
        $vidages = [];
        foreach ($lignes as $l) {
            [$id, $charge] = [(int) $l->id, self::charge($l)];
            $reste = $this->refusee($espace, $charge, $id) ? null : self::reste($charge);
            if ($reste === null) {
                $gardees[$id] = true;
            } else {
                // `updated_at` ne bouge pas : sur une ligne opposée, il date l'opposition.
                $vidages[] = ['id' => $id, 'n' => 1, 'prouvee' => AppliquerEnrichissement::personnes($charge) !== [], 'geste' => static fn (): int => DB::table('reseau_enrichissements')->where('workspace_id', $espace)
                    ->where('id', $id)->update(['charge' => json_encode((object) $reste, JSON_THROW_ON_ERROR), 'candidats' => '[]'])];
            }
            if (microtime(true) > $this->fin) {
                return [$id, $vidages];
            }
        }

        return [$lignes->isEmpty() ? null : (int) $lignes->last()->id, $vidages];
    }

    /** @return array<string, mixed> */
    private static function charge(stdClass $ligne): array
    {
        return json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function anciennesCoordonnees(string $espace, int $id): Builder
    {
        return DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('enrichissement_id', $id)->where('entite', 'personne')->whereIn('champ', ['email', 'phone']);
    }

    /**
     * Une ancienne coordonnée a-t-elle été effacée du journal sans le contrôle de {@see self::journal()} ? Plus rien ne dit alors si elle était refusée.
     *
     * @param  array<string, mixed>  $charge
     */
    private static function ancienneCoordonneePerdue(string $espace, int $id, array $charge): bool
    {
        return self::anciennesCoordonnees($espace, $id)->where('valeur_avant', Propositions::EFFACE)->where('id', '>', (int) ($charge[self::JOURNAL_CONTROLE] ?? 0))->exists();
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
                return ($aVider !== null && self::ancienneCoordonneePerdue($espace, $aVider, $charge)) || $this->appliquer->refusConnu($espace, $charge['carnet_ref'], $this->numerosOpposes($espace));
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
        try { // la ligne vidée, plus rien ne dira qu'une autre personne était connue à ses adresses
            $preuves = DB::transaction(static fn (): array => TransmissionsDuDemandeur::fichesDUnAutreNom($charge)) + array_intersect_key($charge, array_flip(self::PREUVES));
        } catch (QueryException) {
            return null;
        }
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
