<?php

namespace App\Envoi\Campagnes;

use App\Crm\Campagnes\EntrepriseOrdinaire;
use App\Crm\Campagnes\FormesAdmises;
use App\Crm\Campagnes\Segments;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Propositions\Propositions;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * MESURE avant allumage de l'adresse générale : combien d'entreprises recevraient le message unique, et pourquoi les autres n'en
 * recevraient pas. LECTURE SEULE : une seule transaction `READ ONLY`, annulée à la fin.
 *
 *  - Qui recevrait : la sélection réelle (`SelectionDestinataires::simuler`), puis les contrôles de la préparation sur les faits déjà
 *    connus (`FiltresPreparation::motifsConnus`, `PremierJoignable`). Aucune vérification nouvelle d'adresse.
 *  - Examinées : les entreprises qui ont une adresse générale (sur la fiche, ou un contact à adresse générale admise). Chacune est
 *    comptée UNE fois : retenue, ou sous la première raison de `RAISONS` qui s'applique.
 *  - Bornée : chaque lecture (`DELAI_SQL_MS`) et la mesure entière (`$dureeMaxS`), sinon `lectureTropLongue`. Les fiches sont lues puis
 *    comptées par paquets, sans être toutes gardées en mémoire.
 */
final class MesureAdressesGenerales
{
    /** Raisons d'écarter, dans l'ordre où elles sont jugées. */
    public const RAISONS = ['opposition', 'deja_servie', 'entrepreneur_individuel', 'sante', 'fiche_etiquetee', 'forme_non_admise',
        'personne_joignable', 'personne_a_verifier', 'origine_inconnue', 'adresse_non_utilisable', 'adresse_partagee', 'autre'];

    private const MOTIFS_OPPOSITION = ['opposition', 'rgpd_en_cours', 'ne_pas_demarcher', 'ressemble_a_un_refus'];

    private const MOTIFS_SERVIE = ['deja_en_sequence', 'deja_repondu', 'entreprise_deja_couverte', ReglesSollicitation::DEJA_RECU_CAMPAGNE, ReglesSollicitation::SOLLICITEE_RECEMMENT, ReglesSollicitation::CAMPAGNE_EXCLUE];

    private const DELAI_SQL_MS = 60000;

    private readonly SelectionDestinataires $selection;

    /** Instant (horloge monotone, en ns) où la mesure s'arrête. */
    private int $echeance = 0;

    /**
     * @param  int  $dureeMaxS  durée de la mesure entière ; au-delà, elle est refusée (une longue lecture retient le ménage de la base)
     * @param  int  $parLecture  fiches parcourues par lecture
     */
    public function __construct(?SelectionDestinataires $selection = null, private readonly int $dureeMaxS = 1800, private readonly int $parLecture = 5000)
    {
        $this->selection = $selection ?? new SelectionDestinataires(delaiSqlMs: self::DELAI_SQL_MS);
    }

    /**
     * @param  int|null  $segment  numéro d'un segment ; null = toutes les fiches de l'espace
     * @return array{examinees: int, sans_adresse_generale: int, recevraient: int, formes: array<int|string, int>, origines: array<string, int>, ecartees: array<string, int>, plafond_jour: int, retenues: list<int>}
     *                                                                                                                                                                                                                 `retenues` sert aux essais : la commande ne l'affiche jamais
     */
    public function mesurer(string $ws, ?int $segment = null): array
    {
        $racine = DB::transactionLevel() === 0;
        $this->echeance = hrtime(true) + $this->dureeMaxS * 1_000_000_000;

        return WorkspaceContext::run($ws, function () use ($ws, $segment, $racine): array {
            DB::beginTransaction();
            try {
                DB::statement($racine ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY' : 'SET TRANSACTION READ ONLY');
                DB::statement("SET LOCAL statement_timeout = '" . self::DELAI_SQL_MS . "'"); // toutes les lectures, pas seulement celles de la sélection

                return $this->compter($ws, $segment);
            } catch (QueryException $e) {
                throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : $e;
            } finally {
                DB::rollBack();
            }
        });
    }

    /** @return array{examinees: int, sans_adresse_generale: int, recevraient: int, formes: array<int|string, int>, origines: array<string, int>, ecartees: array<string, int>, plafond_jour: int, retenues: list<int>} */
    private function compter(string $ws, ?int $segment): array
    {
        $bilan = ['retenues' => [], 'formes' => [], 'origines' => ['site' => 0, 'annuaire' => 0, 'contact' => 0], 'ecartees' => array_fill_keys(self::RAISONS, 0), 'sans' => 0];
        $servies = []; // empreintes retenues, tous lots confondus
        $apres = 0;
        if ($segment !== null) { // une entreprise peut revenir dans un autre lot : comptée à la fin
            $issues = [];
            do {
                $lot = $this->selection->simuler($ws, ['type' => 'audience', 'reference' => $segment], [], $apres);
                $this->noter($ws, $lot, $issues, $servies);
                $apres = $lot->curseurSuivant;
            } while ($apres !== null);
            $this->classer($ws, $issues, $bilan);
        } else { // chaque fiche n'est vue qu'une fois : comptée aussitôt
            do {
                [$apres, $sans, $avec] = $this->lireFiches($ws, $apres);
                $bilan['sans'] += $sans;
                foreach (array_chunk($avec, SelectionDestinataires::TAILLE_MAX) as $fiches) {
                    $issues = [];
                    $this->noter($ws, $this->selection->simuler($ws, null, $fiches), $issues, $servies);
                    $this->classer($ws, $issues, $bilan);
                }
            } while ($apres !== null);
        }
        ['retenues' => $retenues, 'formes' => $formes, 'origines' => $origines, 'ecartees' => $ecartees, 'sans' => $sansAdresse] = $bilan;
        ksort($formes);
        $socle = app(DepotSocle::class);
        $recevraient = count($retenues);

        return ['examinees' => $recevraient + array_sum($ecartees), 'sans_adresse_generale' => $sansAdresse, 'recevraient' => $recevraient, 'formes' => $formes, 'origines' => $origines,
            'ecartees' => $ecartees, 'retenues' => $retenues,
            'plafond_jour' => RepliGenerique::plafondJour($ws, min((int) config('envoi.plafond_jour'), $socle->plafondEspace($ws), $socle->plafondDur($ws)))];
    }

    private function verifierDuree(): void
    {
        if (hrtime(true) >= $this->echeance) {
            throw SelectionRefusee::lectureTropLongue();
        }
    }

    /**
     * L'issue de chaque entreprise d'un lot de la sélection, après les contrôles de la préparation.
     *
     * @param  array<int, array{string, int|null}>  $issues  entreprise => ['repli', contact] | ['personne', contact] | [motif, null], modifié en place
     * @param  array<string, true>  $servies  empreintes retenues, modifié en place
     */
    private function noter(string $ws, LotDestinataires $lot, array &$issues, array &$servies): void
    {
        $this->verifierDuree();
        foreach ($lot->ecartes as [$motif, $entreprise]) {
            if ($entreprise !== null) {
                $issues[$entreprise] ??= [$motif, null];
            }
        }
        $refus = FiltresPreparation::motifsConnus($ws, $lot->destinataires);
        [$joignables, , $motifs] = PremierJoignable::parmi($lot->destinataires, static fn (): array => $refus);
        foreach ($motifs as $rang => $motif) {
            $issues[(int) $lot->destinataires[$rang]->entrepriseId] = [$motif, null];
        }
        foreach ($joignables as $d) {
            $e = (int) $d->entrepriseId;
            if (isset($servies[$d->empreinte])) {
                $issues[$e] ??= ['doublon', null];

                continue;
            }
            $servies[$d->empreinte] = true;
            $issues[$e] = [$d->repliGenerique ? 'repli' : 'personne', $d->contactId];
        }
    }

    /**
     * Compte ces entreprises : retenue, sans adresse générale, ou écartée sous une seule raison.
     *
     * @param  array<int, array{string, int|null}>  $issues
     * @param  array{retenues: list<int>, formes: array<int|string, int>, origines: array<string, int>, ecartees: array<string, int>, sans: int}  $bilan  modifié en place
     */
    private function classer(string $ws, array $issues, array &$bilan): void
    {
        $slugs = array_map(Segments::tag(...), Segments::CONNUS);
        ksort($issues);
        foreach (array_chunk(array_keys($issues), SelectionDestinataires::TAILLE_MAX) as $paquet) {
            $this->verifierDuree();
            $ids = '{' . implode(',', $paquet) . '}';
            $lignes = DB::select(
                "SELECT o.id, o.legal_form, o.naf, o.naf_rev2, btrim(COALESCE(o.email_generic, '')::text) AS email, o.field_origins ->> 'email_generic' AS origine,
                        EXISTS (SELECT 1 FROM contacts c WHERE c.workspace_id = o.workspace_id AND c.company_id = o.id AND c.deleted_at IS NULL AND lower(btrim(c.email::text)) ~ ?) AS a_contact_generique,
                        EXISTS (SELECT 1 FROM company_tag ct JOIN tags t ON t.id = ct.tag_id WHERE t.workspace_id = o.workspace_id AND ct.company_id = o.id AND lower(t.slug) = ANY(?::text[])) AS etiquetee
                   FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND o.id = ANY(?::bigint[]) ORDER BY o.id",
                [self::motifAdresseGenerale(), '{' . implode(',', $slugs) . '}', $ws, $ids],
            );
            // Les raisons ne se cherchent que pour les entreprises écartées.
            $aExpliquer = array_values(array_filter($paquet, static fn (int $id): bool => $issues[$id][0] !== 'repli'));
            $personnes = AdresseGeneraleFiche::juger($ws, $aExpliquer);
            $vivantes = array_values(array_unique(array_merge([], ...array_column($personnes, 'vivantes'))));
            $aVerifier = $vivantes === [] ? [] : (new LecteurFicheDb)->sansVerification($ws, $vivantes);
            $admises = array_values(array_filter(array_column($personnes, 'adresse')));
            $partagees = AdresseGeneraleFiche::partagees($ws, $admises);
            $ordinaires = EntrepriseOrdinaire::parmiEntreprises($ws, $aExpliquer);

            foreach ($lignes as $l) {
                $id = (int) $l->id;
                [$issue, $contact] = $issues[$id];
                if ($issue === 'repli') {
                    $bilan['retenues'][] = $id;
                    $bilan['formes'][(string) $l->legal_form] = ($bilan['formes'][(string) $l->legal_form] ?? 0) + 1;
                    $origine = $contact !== null ? 'contact' : ($l->origine === Propositions::ORIGINE_ANNUAIRE ? 'annuaire' : 'site');
                    $bilan['origines'][$origine]++;

                    continue;
                }
                if ((string) $l->email === '' && ! $l->a_contact_generique) {
                    $bilan['sans']++;

                    continue;
                }
                $p = $personnes[$id] ?? null;
                $adresse = $p['adresse'] ?? null;
                $raison = match (true) {
                    in_array($issue, self::MOTIFS_OPPOSITION, true), ($p['barree'] ?? false), ($p['refusees'] ?? []) !== [] => 'opposition',
                    in_array($issue, self::MOTIFS_SERVIE, true) => 'deja_servie',
                    str_starts_with((string) $l->legal_form, '1') => 'entrepreneur_individuel',
                    FormesAdmises::deSante($l->naf), FormesAdmises::deSante($l->naf_rev2) => 'sante',
                    (bool) $l->etiquetee => 'fiche_etiquetee',
                    ! isset($ordinaires[$id]) => 'forme_non_admise',
                    $issue === 'personne', array_diff($p['vivantes'] ?? [], array_keys($aVerifier)) !== [] => 'personne_joignable',
                    ($p['vivantes'] ?? []) !== [], $issue === PremierJoignable::A_VERIFIER => 'personne_a_verifier',
                    $adresse === null && RepliGenerique::admise((string) $l->email) && AdresseGeneraleFiche::source($l->origine) === null => 'origine_inconnue',
                    $issue === 'doublon', $adresse !== null && isset($partagees[QualificationEmail::normaliser($adresse)]) => 'adresse_partagee',
                    $adresse === null => 'adresse_non_utilisable',
                    default => 'autre',
                };
                $bilan['ecartees'][$raison]++;
            }
        }
    }

    private const SQL_A_UNE_ADRESSE = "(btrim(COALESCE(o.email_generic, '')::text) <> '' OR EXISTS (SELECT 1 FROM contacts c WHERE c.workspace_id = o.workspace_id
        AND c.company_id = o.id AND c.deleted_at IS NULL AND lower(btrim(c.email::text)) ~ ?))";

    /** Un mot de la liste blanche, seul ou suivi de chiffres : le même découpage que `RepliGenerique::admise`. */
    private static function motifAdresseGenerale(): string
    {
        return '^(' . implode('|', RepliGenerique::MOTS) . ')[0-9]*@';
    }

    /**
     * Les fiches suivantes, comptées par la base ; seuls les numéros de celles qui ont une adresse générale reviennent.
     *
     * @return array{int|null, int, list<int>} curseur (null : fini), nombre de fiches sans adresse générale, numéros des autres
     */
    private function lireFiches(string $ws, int $apres): array
    {
        $this->verifierDuree();
        $l = DB::selectOne(
            'WITH o AS MATERIALIZED (SELECT id, workspace_id, email_generic FROM companies WHERE workspace_id = ? AND deleted_at IS NULL AND id > ? ORDER BY id LIMIT ?),
                  v AS (SELECT o.id, ' . self::SQL_A_UNE_ADRESSE . ' AS adresse FROM o)
             SELECT max(id) AS dernier, count(*) AS lues, count(*) FILTER (WHERE NOT adresse) AS sans, to_json(array_agg(id ORDER BY id) FILTER (WHERE adresse)) AS avec FROM v',
            [$ws, $apres, $this->parLecture, self::motifAdresseGenerale()],
        );

        return [(int) $l->lues === $this->parLecture ? (int) $l->dernier : null, (int) $l->sans, array_values(array_map(intval(...), (array) json_decode((string) ($l->avec ?? '[]'), true)))];
    }
}
