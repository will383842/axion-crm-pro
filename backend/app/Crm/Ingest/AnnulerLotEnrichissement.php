<?php

namespace App\Crm\Ingest;

use App\Crm\Propositions\Propositions;
use App\Crm\Taxonomy;
use App\Models\User;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * MC-05 — « Annuler ce lot » : remonte le journal d'une validation (MC-04) pendant 90 jours. ÉTEINT tant que la réception est fermée.
 *
 *  - VALEUR : si la fiche porte encore ce que le lot a écrit (valeur ET origine), l'ancienne valeur et son ancienne origine reviennent.
 *    Sinon « modifiée depuis, laissée telle quelle ». `email_status` et `person_key` suivent l'adresse, `website_method` suit le site :
 *    un « vérifié » sans adresse n'aurait pas de sens.
 *  - FICHE CRÉÉE : corbeille (`deleted_at`), jamais de suppression, et seulement si rien d'autre ne s'y est rattaché et si personne ne l'a
 *    corrigée. Les personnes d'abord : une entreprise ne part pas si une personne lui reste.
 *  - OPPOSITION : aucune liste ni marque n'est touchée. Une fiche opposée depuis ne bouge plus (retirer son adresse, sa clé ou son SIREN la
 *    cacherait à l'opposition), et une ancienne valeur opposée n'est jamais remise. Sa transmission est vidée, comme à la validation.
 *  - PROPOSITIONS encore ouvertes du lot : refusées, sinon une valeur annulée resterait acceptable. PROVENANCE : gardée (jamais supprimée).
 *  - Même ordre de verrous que MC-04 : espace, file, (propositions), entreprises, personnes. Journal : lignes `annulation`, en ajout seul.
 *  - L'aperçu passe par le même calcul, sans verrou ni écriture.
 *
 * @phpstan-type Remise array{entite: string, entite_id: int, champ: string, valeur_actuelle: ?string, valeur_remise: ?string}
 * @phpstan-type Laissee array{entite: string, entite_id: int, champ: ?string, raison: string, message: string, tables: list<string>}
 */
final class AnnulerLotEnrichissement
{
    public const JOURS = 90;

    private const TABLES = [Propositions::ENTREPRISE => 'companies', Propositions::PERSONNE => 'contacts'];

    /** Colonne qui suit une autre, écrite avec elle par MC-04. */
    private const SUIT = ['email_status' => 'email', 'person_key' => 'email', 'website_method' => 'website'];

    private const EFFACE = '[effacé]';

    private const MESSAGES = [
        'modifiee_depuis' => 'modifiée depuis, laissée telle quelle',
        'rattachee_depuis' => 'autre chose s\'y est rattaché depuis, fiche laissée',
        'opposee_depuis' => 'opposition reçue depuis, laissée telle quelle',
        'a_la_corbeille' => 'fiche déjà à la corbeille, laissée telle quelle',
        'introuvable' => 'fiche introuvable',
        'journal_efface' => 'valeurs effacées du journal, laissée telle quelle',
    ];

    public function __construct(private readonly AppliquerEnrichissement $appliquer, private readonly Propositions $propositions) {}

    /**
     * @return array{lot: string, apercu: bool, remises: list<Remise>, laissees: list<Laissee>, corbeille: list<array{entite: string, entite_id: int}>, propositions_refermees: int}
     *
     * @throws EnrichissementRefuse
     */
    public function annuler(string $espace, string $lot, User $par, bool $apercu = false): array
    {
        if (! ReseauEnrichissementIngest::ouverte()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FERME);
        }

        return WorkspaceContext::run($espace, fn (): array => DB::transaction(fn (): array => $this->dansTransaction($espace, $lot, $par, $apercu)));
    }

    /** @return array{lot: string, apercu: bool, remises: list<Remise>, laissees: list<Laissee>, corbeille: list<array{entite: string, entite_id: int}>, propositions_refermees: int} */
    private function dansTransaction(string $espace, string $lot, User $par, bool $apercu): array
    {
        if (! $apercu) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['reseau_enrichissements:' . $espace]);
        }
        $file = array_values(DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('lot_id', $lot)->orderBy('id')->when(! $apercu, static fn (Builder $q): Builder => $q->lockForUpdate())
            ->get(['id', 'subject_ref', 'charge', 'cible_entreprise_id', 'cible_contact_id', 'decidee_le'])->all());
        if ($file === []) {
            throw new EnrichissementRefuse(EnrichissementRefuse::INTROUVABLE);
        }
        $journal = array_values(DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('lot_id', $lot)->orderByDesc('id')->get()->all());
        if (in_array('annulation', array_column($journal, 'geste'), true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::LOT_DEJA_ANNULE);
        }
        $depuis = CarbonImmutable::parse((string) min(array_column($file, 'decidee_le')));
        if ($depuis->lt(now()->subDays(self::JOURS))) {
            throw new EnrichissementRefuse(EnrichissementRefuse::LOT_TROP_ANCIEN);
        }
        $references = array_map('strval', array_column($file, 'subject_ref'));
        // Avant les fiches : accepter une proposition verrouille dans ce sens (proposition, puis fiche).
        $ouvertes = DB::table('propositions_champs')->where('workspace_id', $espace)->where('origine', AppliquerEnrichissement::ORIGINE)->whereIn('reference_externe', $references)
            ->where('statut', 'en_attente')->orderBy('id')->when(! $apercu, static fn (Builder $q): Builder => $q->lockForUpdate())->pluck('id')->all();
        $fiches = [];
        foreach (self::TABLES as $entite => $table) {
            $ids = array_unique(array_column(array_filter($journal, static fn (stdClass $j): bool => $j->entite === $entite), 'entite_id'));
            $fiches[$entite] = DB::table($table)->where('workspace_id', $espace)->whereIn('id', $ids)->orderBy('id')->when(! $apercu, static fn (Builder $q): Builder => $q->lockForUpdate())->get(['*', 'deleted_at'])->keyBy('id')->all();
        }

        $opposees = $this->opposees($espace, $fiches, $journal);
        $creees = $this->creees($fiches, $file, $journal, ['lot' => $lot, 'enrichissements' => array_map('intval', array_column($file, 'id')), 'references' => $references, 'depuis' => $depuis]);
        $champs = $this->champs($fiches, $journal, $opposees, $creees['parties']);

        if (! $apercu) {
            $env = ['espace' => $espace, 'lot' => $lot, 'par' => (string) $par->id];
            foreach ($champs['lignes'] as [$j, $avant, $origine]) {
                JournalEnrichissement::ecrire($env + ['enr' => (int) $j->enrichissement_id], $j->entite, (int) $j->entite_id, 'annulation', $j->champ, $avant, $j->valeur_avant, $origine);
            }
            $this->remettre($espace, $champs['ecritures']);
            foreach ($creees['corbeille'] as $c) {
                $this->jeter($espace, $c['entite'], $c['entite_id'], (string) $par->id);
                JournalEnrichissement::ecrire($env + ['enr' => $creees['enrichissement'][$c['entite']][$c['entite_id']]], $c['entite'], $c['entite_id'], 'annulation', 'deleted_at', null, now()->toIso8601String());
            }
            foreach ($ouvertes as $id) {
                $this->propositions->refuser($espace, (int) $id, $par);
            }
            foreach ($file as $l) {
                $this->clore($espace, $l, isset($opposees[Propositions::PERSONNE][(int) $l->cible_contact_id]) || $this->transmissionOpposee($espace, $l));
                // Au moins une ligne par transmission : c'est elle qui dit « déjà annulé », même si rien n'était à remettre.
                JournalEnrichissement::ecrire($env + ['enr' => (int) $l->id], Propositions::ENTREPRISE, (int) $l->cible_entreprise_id, 'annulation');
            }
        }

        return ['lot' => $lot, 'apercu' => $apercu, 'remises' => $champs['remises'], 'laissees' => [...$creees['laissees'], ...$champs['laissees']],
            'corbeille' => $creees['corbeille'], 'propositions_refermees' => count($ouvertes)];
    }

    // ── Le calcul (lecture seule, commun à l'aperçu et à l'annulation) ──────

    /**
     * Fiches opposées aujourd'hui, par leur état actuel OU par la valeur qu'on remettrait.
     *
     * @param  array<string, array<int, stdClass>>  $fiches
     * @param  list<stdClass>  $journal
     * @return array<string, array<int, true>>
     */
    private function opposees(string $espace, array $fiches, array $journal): array
    {
        $opposees = [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []];
        foreach ($fiches[Propositions::ENTREPRISE] as $id => $f) {
            if ($this->appliquer->opposee($espace, [$f->siren], [])) {
                $opposees[Propositions::ENTREPRISE][$id] = true;
            }
        }
        foreach ($fiches[Propositions::PERSONNE] as $id => $f) {
            $personnes = [$f];
            foreach ($journal as $j) {
                if ($j->entite === Propositions::PERSONNE && (int) $j->entite_id === $id && in_array($j->champ, ['email', 'phone', 'person_key'], true) && ! in_array($j->valeur_avant, [null, '', self::EFFACE], true)) {
                    $personnes[] = (object) ([$j->champ => $j->valeur_avant] + ['id' => 0, 'email' => null, 'phone' => null, 'person_key' => null]);
                }
            }
            $siren = DB::table('companies')->where('workspace_id', $espace)->where('id', $f->company_id)->first(['siren', 'deleted_at'])?->siren;
            if ($this->appliquer->opposee($espace, [$siren], $personnes)) {
                $opposees[Propositions::PERSONNE][$id] = true;
            }
        }

        return $opposees;
    }

    /**
     * Fiches créées par le lot : corbeille, ou laissées avec la raison.
     *
     * @param  array<string, array<int, stdClass>>  $fiches
     * @param  list<stdClass>  $file
     * @param  list<stdClass>  $journal
     * @param  array{lot: string, enrichissements: list<int>, references: list<string>, depuis: CarbonImmutable}  $du
     * @return array{corbeille: list<array{entite: string, entite_id: int}>, laissees: list<Laissee>, parties: array<string, list<int>>, enrichissement: array<string, array<int, int>>}
     */
    private function creees(array $fiches, array $file, array $journal, array $du): array
    {
        $sortie = ['corbeille' => [], 'laissees' => [], 'parties' => [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []], 'enrichissement' => [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []]];
        $entrepriseDe = array_column($file, 'cible_entreprise_id', 'cible_contact_id');
        foreach ([Propositions::PERSONNE, Propositions::ENTREPRISE] as $entite) {
            foreach ($journal as $j) {
                if ($j->geste !== 'fiche_creee' || $j->entite !== $entite) {
                    continue;
                }
                $id = (int) $j->entite_id;
                $f = $fiches[$entite][$id] ?? null;
                $tables = $f === null || $f->deleted_at !== null ? [] : RattachementsDepuis::trouver($entite, $id, $f->person_key ?? null, $du + ['personnes_parties' => $sortie['parties'][Propositions::PERSONNE]]);
                // Passée dans une autre entreprise (fusion) : c'est aussi un rattachement.
                if ($f !== null && $entite === Propositions::PERSONNE && (int) $f->company_id !== (int) ($entrepriseDe[$id] ?? 0)) {
                    $tables[] = 'companies';
                }
                $raison = match (true) {
                    $f === null => 'introuvable',
                    $f->deleted_at !== null => 'a_la_corbeille',
                    $tables !== [] => 'rattachee_depuis',
                    array_intersect(OriginesDesChamps::decoder($f->field_origins), Taxonomy::FIELD_ORIGINS_PROTEGEES) !== [] => 'modifiee_depuis',
                    default => null,
                };
                if ($raison === null) {
                    $sortie['corbeille'][] = ['entite' => $entite, 'entite_id' => $id];
                    $sortie['enrichissement'][$entite][$id] = (int) $j->enrichissement_id;
                } else {
                    $sortie['laissees'][] = self::laissee($entite, $id, null, $raison, $tables);
                }
                if ($raison === null || $raison === 'a_la_corbeille') {
                    $sortie['parties'][$entite][] = $id;
                }
            }
        }

        return $sortie;
    }

    /**
     * Champs écrits par le lot, du plus récent au plus ancien : deux transmissions du lot sur un même champ se remontent dans l'ordre.
     *
     * @param  array<string, array<int, stdClass>>  $fiches  copies de travail : l'état y avance au fil du journal
     * @param  list<stdClass>  $journal
     * @param  array<string, array<int, true>>  $opposees
     * @param  array<string, list<int>>  $parties  fiches qui partent à la corbeille : leurs valeurs restent, pour qui les restaurerait
     * @return array{remises: list<Remise>, laissees: list<Laissee>, ecritures: array<string, array<int, array<string, ?string>>>, lignes: list<array{0: stdClass, 1: ?string, 2: ?string}>}
     */
    private function champs(array $fiches, array $journal, array $opposees, array $parties): array
    {
        $sortie = ['remises' => [], 'laissees' => [], 'ecritures' => [], 'lignes' => []];
        $lignes = array_values(array_filter($journal, static fn (stdClass $j): bool => in_array($j->geste, ['champ_rempli', 'champ_remplace'], true)
            && ! in_array((int) $j->entite_id, $parties[$j->entite], true)));
        // La colonne qui mène passe avant celles qui la suivent, à l'intérieur d'une même transmission.
        usort($lignes, static fn (stdClass $a, stdClass $b): int => [$b->enrichissement_id, isset(self::SUIT[$a->champ]), $b->id] <=> [$a->enrichissement_id, isset(self::SUIT[$b->champ]), $a->id]);
        $remis = [];
        foreach ($lignes as $j) {
            $id = (int) $j->entite_id;
            $f = $fiches[$j->entite][$id] ?? null;
            $actuelle = $f === null || $f->{$j->champ} === null ? null : rtrim((string) $f->{$j->champ});
            $meneuse = self::SUIT[$j->champ] ?? null;
            $cle = $j->enrichissement_id . '.' . $j->entite . '.' . $id . '.';
            $raison = match (true) {
                $f === null => 'introuvable',
                $f->deleted_at !== null => 'a_la_corbeille',
                isset($opposees[$j->entite][$id]) => 'opposee_depuis',
                in_array(self::EFFACE, [$j->valeur_avant, $j->valeur_apres], true) => 'journal_efface',
                $meneuse !== null && array_key_exists($cle . $meneuse, $remis) => $remis[$cle . $meneuse] ? null : 'modifiee_depuis',
                $actuelle !== rtrim((string) $j->valeur_apres) => 'modifiee_depuis',
                // Même valeur, mais une autre source l'a confirmée depuis : elle n'est plus celle du lot.
                $meneuse === null && ! in_array(OriginesDesChamps::decoder($f->field_origins)[$j->champ] ?? null, Propositions::ORIGINES, true) => 'modifiee_depuis',
                // Une fiche garde toujours une ancre : SIREN ou identifiant de source.
                $j->champ === 'siren' && $j->valeur_avant === null && ($f->foreign_id ?? null) === null => 'modifiee_depuis',
                default => null,
            };
            $remis[$cle . $j->champ] = $raison === null;
            if ($raison !== null || $f === null) {
                $sortie['laissees'][] = self::laissee($j->entite, $id, $j->champ, (string) $raison);

                continue;
            }
            $sortie['lignes'][] = [$j, $actuelle, JournalEnrichissement::origine($f, $j->champ)];
            $sortie['remises'][] = ['entite' => $j->entite, 'entite_id' => $id, 'champ' => $j->champ, 'valeur_actuelle' => $actuelle, 'valeur_remise' => $j->valeur_avant];
            $f->{$j->champ} = $j->valeur_avant;
            $sortie['ecritures'][$j->entite][$id][$j->champ] = $j->valeur_avant;
            if ($meneuse === null) {
                [$origine, $date] = JournalEnrichissement::lireOrigine($j->origine_avant);
                foreach (['field_origins' => $origine, 'field_origins_at' => $date] as $colonne => $valeur) {
                    $carte = OriginesDesChamps::decoder($f->{$colonne});
                    unset($carte[$j->champ]);
                    $f->{$colonne} = OriginesDesChamps::encoder($valeur === null ? $carte : $carte + [$j->champ => $valeur]);
                    $sortie['ecritures'][$j->entite][$id][$colonne] = $f->{$colonne};
                }
            }
        }

        return $sortie;
    }

    /**
     * @param  list<string>  $tables
     * @return Laissee
     */
    private static function laissee(string $entite, int $id, ?string $champ, string $raison, array $tables = []): array
    {
        return ['entite' => $entite, 'entite_id' => $id, 'champ' => $champ, 'raison' => $raison, 'message' => self::MESSAGES[$raison], 'tables' => $tables];
    }

    private function transmissionOpposee(string $espace, stdClass $ligne): bool
    {
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $e = is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : [];

        return $this->appliquer->opposee($espace, [ReseauEnrichissementIngest::siren($e)], [AppliquerEnrichissement::enPersonne(is_array($charge['personne'] ?? null) ? $charge['personne'] : null)]);
    }

    // ── Les écritures ───────────────────────────────────────────────────────

    /** @param  array<string, array<int, array<string, ?string>>>  $ecritures */
    private function remettre(string $espace, array $ecritures): void
    {
        foreach ($ecritures as $entite => $fiches) {
            foreach ($fiches as $id => $valeurs) {
                DB::table(self::TABLES[$entite])->where('workspace_id', $espace)->where('id', $id)->whereNull('deleted_at')->update($valeurs + ['updated_at' => now()]);
            }
        }
    }

    /** Corbeille douce, avec la marque de la console : un humain peut restaurer (`GestesContact::restaurer`). */
    private function jeter(string $espace, string $entite, int $id, string $par): void
    {
        DB::update(
            'UPDATE ' . self::TABLES[$entite] . " SET deleted_at = now(), updated_at = now(), metadata = COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('retire_console_le', to_char(now() AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD\"T\"HH24:MI'), 'retire_console_par', ?::text)
              WHERE workspace_id = ? AND id = ? AND deleted_at IS NULL",
            [$par, $espace, $id],
        );
    }

    private function clore(string $espace, stdClass $ligne, bool $opposee): void
    {
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $ligne->id)
            ->update(($opposee ? ['statut' => 'opposee', 'charge' => '{}', 'candidats' => '[]'] : ['statut' => 'annulee']) + ['updated_at' => now()]);
    }
}
