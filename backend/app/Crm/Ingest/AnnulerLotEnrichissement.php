<?php

namespace App\Crm\Ingest;

use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Propositions\Propositions;
use App\Crm\Rgpd\CauseEffacement;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Taxonomy;
use App\Models\User;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * MC-05 — « Annuler ce lot » : remonte le journal d'une validation (MC-04) pendant 90 jours. ÉTEINT tant que la réception est fermée.
 *
 *  - VALEUR : si la fiche porte encore ce que le lot a écrit (valeur ET origine), on revient à la dernière valeur qui ne vient d'aucun lot
 *    annulé, avec son origine (`RemonteeDesChamps` : ordre réel des validations, tous lots confondus). Sinon « modifiée depuis, laissée telle
 *    quelle ». `email_status` et `person_key` suivent l'adresse, `website_method` suit le site : un « vérifié » sans adresse n'aurait pas de sens.
 *  - FICHE CRÉÉE : corbeille (`deleted_at`), jamais de suppression, et seulement si rien d'autre ne s'y est rattaché et si personne ne l'a
 *    corrigée. Les personnes d'abord : une entreprise ne part pas si une personne lui reste. Une fiche créée par un lot annulé PLUS TÔT, et
 *    gardée seulement à cause de celui-ci, part avec lui.
 *  - OPPOSITION : aucune liste ni marque n'est touchée. Une fiche opposée depuis ne bouge plus (retirer son adresse, sa clé ou son SIREN la
 *    cacherait à l'opposition), et une ancienne valeur opposée n'est jamais remise. Sa transmission est vidée, comme à la validation.
 *  - PROPOSITIONS encore ouvertes par CE lot : refusées, sinon une valeur annulée resterait acceptable ; sauf si un lot encore valide a
 *    transmis la même valeur. PROVENANCE : gardée (jamais supprimée).
 *  - Même ordre de verrous que MC-04 : espace, file, propositions, entreprises, personnes. Journal : lignes `annulation`, en ajout seul.
 *  - L'aperçu passe par le même calcul, sans verrou ni écriture.
 *
 * @phpstan-type Remise array{entite: string, entite_id: int, champ: string, valeur_actuelle: ?string, valeur_remise: ?string}
 * @phpstan-type Laissee array{entite: string, entite_id: int, champ: ?string, raison: string, message: string, tables: list<string>}
 * @phpstan-type Fiches array<string, array<int, stdClass>>
 */
final class AnnulerLotEnrichissement
{
    public const JOURS = 90;

    private const TABLES = [Propositions::ENTREPRISE => 'companies', Propositions::PERSONNE => 'contacts'];

    /** Un état qui ne se rouvre jamais (déclencheur de la table) : la ligne n'est pas touchée. */
    private const DEFINITIFS = ['opposee', 'effacee'];

    private const MESSAGES = [
        'modifiee_depuis' => 'modifiée depuis, laissée telle quelle',
        'rattachee_depuis' => 'autre chose s\'y est rattaché depuis, fiche laissée',
        'opposee_depuis' => 'opposition reçue depuis, laissée telle quelle',
        'ancien_numero_refuse' => 'ancien numéro refusé depuis par une autre personne : rien n\'est remis, la personne n\'est pas opposée',
        'a_la_corbeille' => 'fiche déjà à la corbeille, laissée telle quelle',
        'introuvable' => 'fiche introuvable',
        'journal_efface' => 'valeurs effacées du journal, laissée telle quelle',
        'acceptee_depuis' => 'proposition acceptée depuis par un humain, laissée telle quelle',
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

        // Reprise bornée si la base a dû trancher un interblocage : tout a été annulé, on recommence.
        return WorkspaceContext::run($espace, fn (): array => DB::transaction(fn (): array => $this->dansTransaction($espace, $lot, $par, $apercu), AppliquerEnrichissement::ESSAIS));
    }

    /** @return array{lot: string, apercu: bool, remises: list<Remise>, laissees: list<Laissee>, corbeille: list<array{entite: string, entite_id: int}>, propositions_refermees: int} */
    private function dansTransaction(string $espace, string $lot, User $par, bool $apercu): array
    {
        if (! $apercu) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['reseau_enrichissements:' . $espace]);
        }
        $verrou = static fn (Builder $q): Builder => $apercu ? $q : $q->lockForUpdate();
        $journal = array_values(DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where('lot_id', $lot)->orderByDesc('id')->get()->all());
        // Le journal fait foi : une transmission opposée depuis porte dans `lot_id` la marque de son carnet fermé, plus son lot.
        $file = array_values($verrou(DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where(static fn (Builder $q): Builder => $q
            ->whereIn('id', array_unique(array_column($journal, 'enrichissement_id')))->orWhere(static fn (Builder $w): Builder => $w->where('lot_id', $lot)->where('statut', '!=', 'opposee')))->orderBy('id'))
            ->get(['id', 'statut', 'charge', 'cible_entreprise_id', 'cible_contact_id', 'decidee_le'])->all());
        if ($file === []) {
            throw new EnrichissementRefuse(EnrichissementRefuse::INTROUVABLE);
        }
        if (in_array('annulation', array_column($journal, 'geste'), true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::LOT_DEJA_ANNULE);
        }
        // Une ligne effacée peut avoir perdu sa date de décision : son journal la garde.
        $dates = array_filter([...array_column($file, 'decidee_le'), ...array_column($journal, 'le')]);
        $depuis = $dates === [] ? null : CarbonImmutable::parse((string) min(array_filter(array_column($file, 'decidee_le')) ?: $dates));
        if ($depuis === null || $depuis->lt(now()->subDays(self::JOURS))) {
            throw new EnrichissementRefuse(EnrichissementRefuse::LOT_TROP_ANCIEN);
        }

        $touchees = $this->touchees($file, $journal);
        $contexte = $this->contexte($espace, $lot, $touchees, array_map('intval', array_column($file, 'id')));
        $remontee = new RemonteeDesChamps($contexte['historique'], $contexte['lots'], $contexte['ecartees']);
        // Avant les fiches : accepter une proposition verrouille dans ce sens (proposition, puis fiche).
        $liees = $this->propositionsLiees($espace, $journal, $contexte, $verrou);
        $fiches = [];
        foreach (self::TABLES as $entite => $table) {
            $fiches[$entite] = $verrou(DB::table($table)->where('workspace_id', $espace)->whereIn('id', array_keys($touchees[$entite]))->orderBy('id'))->get(['*', 'deleted_at'])->keyBy('id')->all();
        }

        $opposees = $this->opposees($espace, $fiches, $journal, $remontee);
        $creees = $this->creees($espace, $fiches, $file, $lot, $contexte, $remontee, $depuis);
        $champs = $this->champs($espace, $fiches, $journal, $opposees, $creees['parties'], $remontee);
        $acceptees = $this->acceptees($fiches, $journal, $liees['acceptees'], $creees['parties']);

        if (! $apercu) {
            $env = ['espace' => $espace, 'lot' => $lot, 'par' => (string) $par->id];
            foreach ($champs['lignes'] as [$enr, $entite, $id, $champ, $avant, $apres, $origine]) {
                JournalEnrichissement::ecrire($env + ['enr' => $enr], $entite, $id, 'annulation', $champ, $avant, $apres, $origine);
            }
            $this->remettre($espace, $champs['ecritures']);
            foreach ($creees['corbeille'] as $c) {
                $this->jeter($espace, $c['entite'], $c['entite_id'], (string) $par->id);
                JournalEnrichissement::ecrire($env + ['enr' => $touchees[$c['entite']][$c['entite_id']]], $c['entite'], $c['entite_id'], 'annulation', 'deleted_at', null, now()->toIso8601String());
            }
            foreach ($liees['a_refermer'] as $id) {
                $this->propositions->refuser($espace, $id, $par);
            }
            foreach ($file as $l) {
                $this->clore($espace, $l, $opposees[Propositions::PERSONNE][(int) $l->cible_contact_id] ?? false);
                // Au moins une ligne par transmission : c'est elle qui dit « déjà annulé », même si rien n'était à remettre.
                JournalEnrichissement::ecrire($env + ['enr' => (int) $l->id], Propositions::ENTREPRISE, (int) $l->cible_entreprise_id, 'annulation');
            }
        }

        return ['lot' => $lot, 'apercu' => $apercu, 'remises' => $champs['remises'], 'laissees' => [...$creees['laissees'], ...$champs['laissees'], ...$acceptees],
            'corbeille' => $creees['corbeille'], 'propositions_refermees' => count($liees['a_refermer'])];
    }

    // ── Ce qu'il faut savoir avant de décider (lecture seule) ───────────────

    /**
     * Fiches écrites ou visées par le lot, avec une de ses transmissions (pour le journal).
     *
     * @param  list<stdClass>  $file
     * @param  list<stdClass>  $journal
     * @return array<string, array<int, int>>
     */
    private function touchees(array $file, array $journal): array
    {
        $touchees = [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []];
        foreach ($file as $l) {
            foreach ([Propositions::ENTREPRISE => $l->cible_entreprise_id, Propositions::PERSONNE => $l->cible_contact_id] as $entite => $id) {
                if ($id !== null) {
                    $touchees[$entite][(int) $id] ??= (int) $l->id;
                }
            }
        }
        foreach ($journal as $j) {
            $touchees[$j->entite][(int) $j->entite_id] ??= (int) $j->enrichissement_id;
        }

        return $touchees;
    }

    /**
     * L'histoire de ces fiches, tous lots confondus, et les lots déjà annulés (celui-ci compris).
     *
     * @param  array<string, array<int, int>>  $touchees
     * @param  list<int>  $duLot  ses transmissions
     * @return array{historique: list<stdClass>, lots: list<string>, ecartees: list<int>, enrichissements: list<int>, references: list<string>}
     */
    private function contexte(string $espace, string $lot, array $touchees, array $duLot): array
    {
        [$entreprises, $personnes] = [array_keys($touchees[Propositions::ENTREPRISE]), array_keys($touchees[Propositions::PERSONNE])];
        $historique = array_values(DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->where(static fn (Builder $q): Builder => $q
            ->where(static fn (Builder $w): Builder => $w->where('entite', Propositions::ENTREPRISE)->whereIn('entite_id', $entreprises))
            ->orWhere(static fn (Builder $w): Builder => $w->where('entite', Propositions::PERSONNE)->whereIn('entite_id', $personnes)))->orderBy('id')->get()->all());
        $lignes = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where(static fn (Builder $q): Builder => $q
            ->whereIn('cible_entreprise_id', $entreprises)->orWhereIn('cible_contact_id', $personnes)->orWhereIn('id', array_unique(array_column($historique, 'enrichissement_id'))))
            ->orderBy('id')->get(['id', 'subject_ref', 'statut']);
        // Chaque transmission annulée a sa ligne `annulation`.
        $annulations = DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->whereIn('enrichissement_id', $lignes->pluck('id')->all())
            ->where(static fn (Builder $q): Builder => $q->where('geste', 'annulation')->orWhere('lot_id', $lot))->distinct()->get(['lot_id', 'enrichissement_id']);
        $lots = array_unique([$lot, ...$annulations->pluck('lot_id')->all()]);
        $annulees = $lignes->whereIn('id', [...$annulations->pluck('enrichissement_id')->all(), ...$duLot]);

        return ['historique' => $historique, 'lots' => array_values(array_map('strval', $lots)),
            'ecartees' => array_values(array_map('intval', $lignes->whereIn('statut', self::DEFINITIFS)->pluck('id')->all())),
            'enrichissements' => array_values(array_map('intval', $annulees->pluck('id')->all())), 'references' => array_values(array_map('strval', $annulees->pluck('subject_ref')->all()))];
    }

    /**
     * Propositions liées à CE lot (jamais celles d'une autre validation de la même transmission) : à refermer, ou acceptées depuis.
     *
     * @param  list<stdClass>  $journal
     * @param  array{historique: list<stdClass>, lots: list<string>, ...}  $contexte
     * @param  Closure(Builder): Builder  $verrou
     * @return array{a_refermer: list<int>, acceptees: list<stdClass>}
     */
    private function propositionsLiees(string $espace, array $journal, array $contexte, Closure $verrou): array
    {
        $duLot = array_filter(array_map(JournalEnrichissement::proposition(...), $journal));
        $ouvertes = $tenues = [];
        foreach ($contexte['historique'] as $j) {
            $p = JournalEnrichissement::proposition($j);
            if ($p !== null && in_array($j->lot_id, $contexte['lots'], true)) {
                $ouvertes = $p['ouverte'] ? [...$ouvertes, $p['id']] : $ouvertes;
            } elseif ($p !== null) {
                $tenues[] = $p['id'];
            }
        }
        $sortie = ['a_refermer' => [], 'acceptees' => []];
        foreach ($verrou(DB::table('propositions_champs')->where('workspace_id', $espace)->whereIn('id', array_column($duLot, 'id'))->orderBy('id'))->get(['id', 'entite', 'entite_id', 'champ', 'statut', 'valeur_proposee']) as $p) {
            $id = (int) $p->id;
            if ($p->statut === 'en_attente' && in_array($id, $ouvertes, true) && ! in_array($id, $tenues, true)) {
                $sortie['a_refermer'][] = $id;
            } elseif ($p->statut === 'acceptee') {
                $sortie['acceptees'][] = $p;
            }
        }

        return $sortie;
    }

    // ── Le calcul (lecture seule, commun à l'aperçu et à l'annulation) ──────

    /**
     * Fiches opposées aujourd'hui, par leur état actuel OU par la valeur qu'on remettrait : leurs champs ne bougent plus. Faux : seul l'ancien numéro
     * qu'on remettrait est refusé, par un collègue ; la personne, elle, n'est pas opposée.
     *
     * @param  Fiches  $fiches
     * @param  list<stdClass>  $journal
     * @return array<string, array<int, bool>>
     */
    private function opposees(string $espace, array $fiches, array $journal, RemonteeDesChamps $remontee): array
    {
        $opposees = [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []];
        foreach ($fiches[Propositions::ENTREPRISE] as $id => $f) {
            if ($this->appliquer->opposee($espace, [$f->siren], [])) {
                $opposees[Propositions::ENTREPRISE][$id] = true;
            }
        }
        foreach ($fiches[Propositions::PERSONNE] as $id => $f) {
            $remises = [];
            foreach (array_intersect(self::meneuses($journal, Propositions::PERSONNE, $id), ['email', 'phone']) as $champ) {
                $r = $remontee->pour(Propositions::PERSONNE, $f, $champ);
                if ($r !== null) {
                    $remises[] = (object) ([$champ => $r['valeur']] + $r['suivent'] + ['id' => 0, 'email' => null, 'phone' => null, 'person_key' => null]);
                }
            }
            $siren = DB::table('companies')->where('workspace_id', $espace)->where('id', $f->company_id)->first(['siren', 'deleted_at'])?->siren;
            if ($this->appliquer->opposee($espace, [$siren], [$f, ...$remises])) {
                $opposees[Propositions::PERSONNE][$id] = $this->appliquer->opposee($espace, [$siren], [])
                    || $this->appliquer->personneOpposee($espace, [['prenom' => $f->first_name, 'nom' => $f->last_name, 'email' => $f->email]], [$f], $remises);
            }
        }

        return $opposees;
    }

    /**
     * Fiches créées par ce lot (corbeille, ou laissées avec la raison) ; et celles d'un lot annulé plus tôt, si plus rien ne les retient.
     *
     * @param  Fiches  $fiches
     * @param  list<stdClass>  $file
     * @param  array{historique: list<stdClass>, lots: list<string>, enrichissements: list<int>, references: list<string>, ...}  $contexte
     * @return array{corbeille: list<array{entite: string, entite_id: int}>, laissees: list<Laissee>, parties: array<string, list<int>>}
     */
    private function creees(string $espace, array $fiches, array $file, string $lot, array $contexte, RemonteeDesChamps $remontee, CarbonImmutable $depuis): array
    {
        $sortie = ['corbeille' => [], 'laissees' => [], 'parties' => [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []]];
        $entrepriseDe = array_column($file, 'cible_entreprise_id', 'cible_contact_id');
        $dejaParties = $this->dejaParties($espace, array_keys($fiches[Propositions::ENTREPRISE]), $contexte['lots']);
        foreach ([Propositions::PERSONNE, Propositions::ENTREPRISE] as $entite) {
            foreach (array_reverse($contexte['historique']) as $j) {
                if ($j->geste !== 'fiche_creee' || $j->entite !== $entite || ! in_array($j->lot_id, $contexte['lots'], true)) {
                    continue;
                }
                $id = (int) $j->entite_id;
                $f = $fiches[$entite][$id] ?? null;
                $du = ['lots' => $contexte['lots'], 'enrichissements' => $contexte['enrichissements'], 'references' => $contexte['references'],
                    'depuis' => $depuis->min(CarbonImmutable::parse((string) $j->le)), 'personnes_parties' => [...$dejaParties, ...$sortie['parties'][Propositions::PERSONNE]]];
                $tables = $f === null || $f->deleted_at !== null ? [] : RattachementsDepuis::trouver($entite, $id, $f->person_key ?? null, $du);
                // Passée dans une autre entreprise (fusion) : c'est aussi un rattachement.
                if ($f !== null && $entite === Propositions::PERSONNE && (int) $f->company_id !== (int) ($entrepriseDe[$id] ?? 0)) {
                    $tables[] = 'companies';
                }
                $raison = match (true) {
                    $f === null => 'introuvable',
                    $f->deleted_at !== null => 'a_la_corbeille',
                    $tables !== [] => 'rattachee_depuis',
                    $remontee->corrigeeDepuis($entite, $f, $j, Taxonomy::FIELD_ORIGINS_PROTEGEES) => 'modifiee_depuis',
                    default => null,
                };
                if ($raison === null) {
                    $sortie['corbeille'][] = ['entite' => $entite, 'entite_id' => $id];
                } elseif ($j->lot_id === $lot) { // celle d'un autre lot a été annoncée quand il a été annulé
                    $sortie['laissees'][] = self::laissee($entite, $id, null, $raison, $tables);
                }
                if ($raison === null || ($raison === 'a_la_corbeille' && $j->lot_id === $lot)) {
                    $sortie['parties'][$entite][] = $id;
                }
            }
        }

        return $sortie;
    }

    /**
     * Personnes de ces entreprises, créées par un lot annulé et déjà à la corbeille : elles ne retiennent plus leur entreprise.
     *
     * @param  list<int>  $entreprises
     * @param  list<string>  $lots
     * @return list<int>
     */
    private function dejaParties(string $espace, array $entreprises, array $lots): array
    {
        $creees = DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->whereIn('lot_id', $lots)->where('geste', 'fiche_creee')->where('entite', Propositions::PERSONNE)->pluck('entite_id')->all();

        return array_values(array_map('intval', DB::table('contacts')->where('workspace_id', $espace)->whereIn('company_id', $entreprises)->whereIn('id', $creees)->whereNotNull('deleted_at')->pluck('id')->all()));
    }

    /**
     * Champs écrits par le lot : ce qu'on remet, et ce qu'on laisse avec la raison.
     *
     * @param  Fiches  $fiches
     * @param  list<stdClass>  $journal
     * @param  array<string, array<int, bool>>  $opposees
     * @param  array<string, list<int>>  $parties  fiches qui partent à la corbeille : leurs valeurs restent, pour qui les restaurerait
     * @return array{remises: list<Remise>, laissees: list<Laissee>, ecritures: array<string, array<int, array<string, ?string>>>, lignes: list<array{0: int, 1: string, 2: int, 3: string, 4: ?string, 5: ?string, 6: ?string}>}
     */
    private function champs(string $espace, array $fiches, array $journal, array $opposees, array $parties, RemonteeDesChamps $remontee): array
    {
        $sortie = ['remises' => [], 'laissees' => [], 'ecritures' => [], 'lignes' => []];
        $vus = [];
        foreach ($journal as $j) {
            $id = (int) $j->entite_id;
            $champ = RemonteeDesChamps::SUIT[$j->champ] ?? $j->champ;
            if (! RemonteeDesChamps::ecrit($j) || in_array($id, $parties[$j->entite], true) || isset($vus["{$j->entite}.{$id}.{$champ}"])) {
                continue;
            }
            $vus["{$j->entite}.{$id}.{$champ}"] = true;
            $duChamp = array_filter($journal, static fn (stdClass $l): bool => RemonteeDesChamps::ecrit($l) && $l->entite === $j->entite && (int) $l->entite_id === $id && (RemonteeDesChamps::SUIT[$l->champ] ?? $l->champ) === $champ);
            $f = $fiches[$j->entite][$id] ?? null;
            $r = $f === null ? null : $remontee->pour($j->entite, $f, $champ);
            $raison = match (true) {
                $f === null => 'introuvable',
                $f->deleted_at !== null => 'a_la_corbeille',
                isset($opposees[$j->entite][$id]) => 'opposee_depuis',
                $r !== null && $champ === 'phone' && self::numeroRefuse($espace, $f, $r['valeur']) => 'opposee_depuis',
                $r === null => in_array(RemonteeDesChamps::EFFACE, [...array_column($duChamp, 'valeur_avant'), ...array_column($duChamp, 'valeur_apres')], true) ? 'journal_efface' : 'modifiee_depuis',
                // Une fiche garde toujours une ancre : SIREN ou identifiant de source.
                $champ === 'siren' && $r['valeur'] === null && ($f->foreign_id ?? null) === null => 'modifiee_depuis',
                default => null,
            };
            if ($raison !== null) {
                foreach (array_unique(array_column($duChamp, 'champ')) as $c) {
                    $sortie['laissees'][] = self::laissee($j->entite, $id, $c, $raison, message: $raison === 'opposee_depuis' && ($opposees[$j->entite][$id] ?? false) === false ? 'ancien_numero_refuse' : $raison);
                }

                continue;
            }
            foreach ([$champ => $r['valeur']] + $r['suivent'] as $c => $valeur) {
                $actuelle = $f->{$c} === null ? null : rtrim((string) $f->{$c});
                $sortie['lignes'][] = [(int) $j->enrichissement_id, $j->entite, $id, $c, $actuelle, $valeur, $c === $champ ? JournalEnrichissement::origine($f, $c) : null];
                $sortie['remises'][] = ['entite' => $j->entite, 'entite_id' => $id, 'champ' => $c, 'valeur_actuelle' => $actuelle, 'valeur_remise' => $valeur];
                $sortie['ecritures'][$j->entite][$id][$c] = $f->{$c} = $valeur;
            }
            foreach (['field_origins' => $r['origine'], 'field_origins_at' => $r['date']] as $colonne => $valeur) {
                $carte = OriginesDesChamps::decoder($f->{$colonne});
                unset($carte[$champ]);
                $sortie['ecritures'][$j->entite][$id][$colonne] = $f->{$colonne} = OriginesDesChamps::encoder($valeur === null ? $carte : $carte + [$champ => $valeur]);
            }
        }

        return $sortie;
    }

    /**
     * L'ancien numéro est-il refusé, alors que la personne n'est pas opposée ? Un contact de son entreprise, ou un homonyme connu par une fusion, l'a
     * refusé depuis : même règle qu'à la validation. (Une ancienne adresse ne se remet jamais : MC-04 n'en remplace aucune.)
     */
    private static function numeroRefuse(string $espace, stdClass $personne, ?string $numero): bool
    {
        return trim((string) $numero) !== '' && ($personne->company_id ?? null) !== null
            && AppliquerEnrichissement::permises($espace, (int) $personne->company_id, ['telephone' => $numero])['telephone'] === null;
    }

    /**
     * Propositions du lot qu'un humain a acceptées ENSUITE, sur leur propre écran : c'est sa décision, on la laisse et on le dit.
     *
     * @param  Fiches  $fiches
     * @param  list<stdClass>  $journal
     * @param  list<stdClass>  $acceptees
     * @param  array<string, list<int>>  $parties
     * @return list<Laissee>
     */
    private function acceptees(array $fiches, array $journal, array $acceptees, array $parties): array
    {
        $laissees = [];
        foreach ($acceptees as $p) {
            $id = (int) $p->entite_id;
            $f = $fiches[$p->entite][$id] ?? null;
            $parLeLot = array_filter($journal, static fn (stdClass $j): bool => RemonteeDesChamps::ecrit($j) && $j->entite === $p->entite && (int) $j->entite_id === $id && $j->champ === $p->champ);
            if ($parLeLot === [] && $f !== null && ! in_array($id, $parties[$p->entite], true) && RemonteeDesChamps::texte($f->{$p->champ}) === RemonteeDesChamps::texte($p->valeur_proposee)) {
                $laissees[] = self::laissee($p->entite, $id, $p->champ, 'acceptee_depuis');
            }
        }

        return $laissees;
    }

    /**
     * Champs du lot sur cette fiche, sans ceux qui en suivent un autre.
     *
     * @param  list<stdClass>  $journal
     * @return list<string>
     */
    private static function meneuses(array $journal, string $entite, int $id): array
    {
        return array_values(array_unique(array_map(
            static fn (stdClass $j): string => RemonteeDesChamps::SUIT[$j->champ] ?? $j->champ,
            array_filter($journal, static fn (stdClass $j): bool => RemonteeDesChamps::ecrit($j) && $j->entite === $entite && (int) $j->entite_id === $id),
        )));
    }

    /**
     * @param  list<string>  $tables
     * @return Laissee
     */
    private static function laissee(string $entite, int $id, ?string $champ, string $raison, array $tables = [], ?string $message = null): array
    {
        return ['entite' => $entite, 'entite_id' => $id, 'champ' => $champ, 'raison' => $raison, 'message' => self::MESSAGES[$message ?? $raison], 'tables' => $tables];
    }

    /** Reçue ou corrigée à la validation : une coordonnée opposée suffit ; sauf l'ancien numéro, corrigé depuis, qu'un collègue a refusé. */
    private function transmissionOpposee(string $espace, stdClass $ligne): bool
    {
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $e = is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : [];

        $versions = AppliquerEnrichissement::personnes($charge);
        $personnes = array_map(AppliquerEnrichissement::enPersonne(...), $versions);

        return $this->appliquer->opposee($espace, [ReseauEnrichissementIngest::siren($e)], [])
            || $this->appliquer->personneOpposee($espace, $versions, array_slice($personnes, -1), array_slice($personnes, 0, -1));
    }

    /** Un effacement ne vide jamais une transmission : elle s'annule comme une autre, sa charge est gardée, et sa marque la cache encore. */
    private function effacementSeul(string $espace, stdClass $ligne): bool
    {
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $fiche = $ligne->cible_contact_id === null ? null : DB::table('contacts')->where('workspace_id', $espace)->where('id', $ligne->cible_contact_id)->first(['id', 'email', 'phone', 'company_id', 'deleted_at']);
        $siren = $fiche === null ? null : DB::table('companies')->where('workspace_id', $espace)->where('id', $fiche->company_id)->first(['siren', 'deleted_at'])?->siren;

        return CauseEffacement::seule(
            $espace,
            [ReseauEnrichissementIngest::siren(is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : []), $siren],
            [...array_map(AppliquerEnrichissement::enPersonne(...), AppliquerEnrichissement::personnes($charge)), ...($fiche instanceof stdClass ? [$fiche] : [])],
            isset($charge[TransmissionsDuDemandeur::MARQUE]),
        );
    }

    // ── Les écritures ───────────────────────────────────────────────────────

    /** @param  array<string, array<int, array<string, ?string>>>  $ecritures */
    private function remettre(string $espace, array $ecritures): void
    {
        foreach ($ecritures as $entite => $fiches) {
            foreach ($fiches as $id => $valeurs) {
                // `city_name` qui suivait la ville revient avec elle (le membre droit lit la ligne d'avant la mise à jour).
                // Une ville remise à vide ne vide pas la commune affichée.
                $commune = $entite === Propositions::ENTREPRISE && trim((string) ($valeurs['city'] ?? '')) !== ''
                    ? ['city_name' => DB::raw('CASE WHEN city_name = left(city, 120) THEN ' . DB::getPdo()->quote(mb_substr((string) $valeurs['city'], 0, 120)) . ' ELSE city_name END')]
                    : [];
                DB::table(self::TABLES[$entite])->where('workspace_id', $espace)->where('id', $id)->whereNull('deleted_at')->update($valeurs + $commune + ['updated_at' => now()]);
            }
        }
        // L'ancien site revient : comme à l'écriture, l'état de la fiche est à recalculer.
        $sites = array_keys(array_filter($ecritures[Propositions::ENTREPRISE] ?? [], static fn (array $v): bool => array_key_exists('website', $v)));
        RecalculCible::fiches($sites, $espace);
    }

    /** Corbeille douce, avec la marque de la console : un humain peut restaurer (`GestesContact::restaurer`). */
    private function jeter(string $espace, string $entite, int $id, string $par): void
    {
        DB::update(
            'UPDATE ' . self::TABLES[$entite] . " SET deleted_at = now(), updated_at = now(), metadata = COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('retire_console_le', to_char(now() AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD\"T\"HH24:MI'), 'retire_console_par', ?::text)
              WHERE workspace_id = ? AND id = ? AND deleted_at IS NULL",
            [$par, $espace, $id],
        );
        $entite === Propositions::PERSONNE && RecalculCible::fichesDesContacts([$id]);
    }

    /** Déjà opposée ou effacée : son état est définitif, le reste du lot s'annule quand même. */
    private function clore(string $espace, stdClass $ligne, bool $personneOpposee): void
    {
        if (in_array($ligne->statut, self::DEFINITIFS, true)) {
            return;
        }
        if (($personneOpposee || $this->transmissionOpposee($espace, $ligne)) && ! $this->effacementSeul($espace, $ligne)) {
            // Comme à la validation : rien de nominatif n'est gardé, et tout son carnet est fermé.
            $carnet = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR)['carnet_ref'] ?? null;
            $this->appliquer->ecarter($espace, (int) $ligne->id, is_string($carnet) ? $carnet : null);

            return;
        }
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $ligne->id)->update(['statut' => 'annulee', 'updated_at' => now()]);
    }
}
