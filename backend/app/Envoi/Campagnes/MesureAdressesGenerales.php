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
use Illuminate\Support\Facades\DB;

/**
 * MESURE avant allumage de l'adresse générale : combien d'entreprises recevraient le message unique, et pourquoi les autres n'en
 * recevraient pas. LECTURE SEULE : une seule transaction `READ ONLY`, annulée à la fin.
 *
 *  - Qui recevrait : la sélection réelle (`SelectionDestinataires::simuler`), puis les contrôles de la préparation sur les faits déjà
 *    connus (`FiltresPreparation::motifsConnus`, `PremierJoignable`). Aucune vérification nouvelle d'adresse.
 *  - Examinées : les entreprises qui ont une adresse générale (sur la fiche, ou un contact à adresse générale admise). Chacune est
 *    comptée UNE fois : retenue, ou sous la première raison de `RAISONS` qui s'applique.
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

    public function __construct(?SelectionDestinataires $selection = null)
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

        return WorkspaceContext::run($ws, function () use ($ws, $segment, $racine): array {
            DB::beginTransaction();
            try {
                DB::statement($racine ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY' : 'SET TRANSACTION READ ONLY');

                return $this->compter($ws, $segment);
            } finally {
                DB::rollBack();
            }
        });
    }

    /** @return array{examinees: int, sans_adresse_generale: int, recevraient: int, formes: array<int|string, int>, origines: array<string, int>, ecartees: array<string, int>, plafond_jour: int, retenues: list<int>} */
    private function compter(string $ws, ?int $segment): array
    {
        $issues = []; // entreprise => ['repli', contact] | ['personne', null] | [motif, null]
        $servies = []; // empreintes retenues, tous lots confondus
        $sansAdresse = 0;
        $cible = $segment === null ? null : ['type' => 'audience', 'reference' => $segment];
        $apres = 0;
        do {
            if ($cible === null) {
                $fiches = $this->avecAdresseGenerale($ws, $apres);
                if ($fiches === []) {
                    break;
                }
                $lot = $this->selection->simuler($ws, null, $fiches);
                $suite = count($fiches) === SelectionDestinataires::TAILLE_MAX ? $fiches[count($fiches) - 1] : null;
            } else {
                $lot = $this->selection->simuler($ws, $cible, [], $apres);
                $suite = $lot->curseurSuivant;
            }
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
            $apres = $suite ?? 0;
        } while ($suite !== null);

        $slugs = array_map(Segments::tag(...), Segments::CONNUS);
        $formes = [];
        $origines = ['site' => 0, 'annuaire' => 0, 'contact' => 0];
        $ecartees = array_fill_keys(self::RAISONS, 0);
        $retenues = [];
        ksort($issues);
        foreach (array_chunk(array_keys($issues), SelectionDestinataires::TAILLE_MAX) as $paquet) {
            $ids = '{' . implode(',', $paquet) . '}';
            $lignes = DB::select(
                "SELECT o.id, o.legal_form, o.naf, o.naf_rev2, btrim(COALESCE(o.email_generic, '')::text) AS email, o.field_origins ->> 'email_generic' AS origine,
                        EXISTS (SELECT 1 FROM contacts c WHERE c.workspace_id = o.workspace_id AND c.company_id = o.id AND c.deleted_at IS NULL AND lower(btrim(c.email::text)) ~ ?) AS a_contact_generique,
                        EXISTS (SELECT 1 FROM company_tag ct JOIN tags t ON t.id = ct.tag_id WHERE t.workspace_id = o.workspace_id AND ct.company_id = o.id AND lower(t.slug) = ANY(?::text[])) AS etiquetee
                   FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND o.id = ANY(?::bigint[]) ORDER BY o.id",
                [self::motifAdresseGenerale(), '{' . implode(',', $slugs) . '}', $ws, $ids],
            );
            $personnes = AdresseGeneraleFiche::juger($ws, array_map(intval(...), $paquet));
            $vivantes = array_values(array_unique(array_merge([], ...array_column($personnes, 'vivantes'))));
            $aVerifier = $vivantes === [] ? [] : (new LecteurFicheDb)->sansVerification($ws, $vivantes);
            $admises = array_values(array_filter(array_column($personnes, 'adresse')));
            $partagees = AdresseGeneraleFiche::partagees($ws, $admises);
            $ordinaires = EntrepriseOrdinaire::parmiEntreprises($ws, array_map(intval(...), $paquet));

            foreach ($lignes as $l) {
                $id = (int) $l->id;
                [$issue, $contact] = $issues[$id];
                if ($issue === 'repli') {
                    $retenues[] = $id;
                    $formes[(string) $l->legal_form] = ($formes[(string) $l->legal_form] ?? 0) + 1;
                    $origine = $contact !== null ? 'contact' : ($l->origine === Propositions::ORIGINE_ANNUAIRE ? 'annuaire' : 'site');
                    $origines[$origine]++;

                    continue;
                }
                if ((string) $l->email === '' && ! $l->a_contact_generique) {
                    $sansAdresse++;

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
                $ecartees[$raison]++;
            }
        }
        if ($cible === null) {
            $sansAdresse += (int) DB::scalar('SELECT count(*) FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND NOT ' . self::SQL_A_UNE_ADRESSE, [$ws, self::motifAdresseGenerale()]);
        }
        ksort($formes);
        $socle = app(DepotSocle::class);
        $recevraient = count($retenues);

        return ['examinees' => $recevraient + array_sum($ecartees), 'sans_adresse_generale' => $sansAdresse, 'recevraient' => $recevraient, 'formes' => $formes, 'origines' => $origines,
            'ecartees' => $ecartees, 'retenues' => $retenues,
            'plafond_jour' => RepliGenerique::plafondJour($ws, min((int) config('envoi.plafond_jour'), $socle->plafondEspace($ws), $socle->plafondDur($ws)))];
    }

    private const SQL_A_UNE_ADRESSE = "(btrim(COALESCE(o.email_generic, '')::text) <> '' OR EXISTS (SELECT 1 FROM contacts c WHERE c.workspace_id = o.workspace_id
        AND c.company_id = o.id AND c.deleted_at IS NULL AND lower(btrim(c.email::text)) ~ ?))";

    /** Un mot de la liste blanche, seul ou suivi de chiffres : le même découpage que `RepliGenerique::admise`. */
    private static function motifAdresseGenerale(): string
    {
        return '^(' . implode('|', RepliGenerique::MOTS) . ')[0-9]*@';
    }

    /** @return list<int> les fiches suivantes qui ont une adresse générale */
    private function avecAdresseGenerale(string $ws, int $apres): array
    {
        return array_map(intval(...), array_column(DB::select(
            'SELECT o.id FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND o.id > ? AND ' . self::SQL_A_UNE_ADRESSE . ' ORDER BY o.id LIMIT ?',
            [$ws, $apres, self::motifAdresseGenerale(), SelectionDestinataires::TAILLE_MAX],
        ), 'id'));
    }
}
