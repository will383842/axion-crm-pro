<?php

namespace App\Envoi\Campagnes;

use App\Crm\Campagnes\EntrepriseOrdinaire;
use App\Crm\Campagnes\FormesAdmises;
use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\Segments;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Emails\VerificationEmail;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\PreuveOrigineAdresse;
use App\Crm\Sites\QuarantaineSite;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Information\MessageInformation;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\MemeEntreprise;
use App\Socle\Espace\FonctionsEspace;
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
 *    comptée UNE fois : retenue, ou sous la première raison de `RAISONS` qui s'applique. Une « autre ligne de la même entreprise »
 *    (`entreprise_deja_couverte`) n'est pas une raison : la réponse est la même avec une ou deux personnes, avec ou sans segment.
 *  - « Forme » et « adresse » sont détaillées ; « origine inconnue » est croisée avec la preuve gardée, le site et la vérification.
 *  - `seul_contact` : parmi les examinées, celles dont tous les contacts à adresse ont une adresse générale.
 *  - `reglage_segment` : le réglage du segment ferme l'adresse générale (personnes nommées, fonction, personnes cochées).
 *  - `recevraient_si_preuve` : la même mesure, rejouée comme si l'origine était notée là où {@see PreuveOrigineAdresse} l'admet.
 *  - Par tranches : une fiche est toujours dans la même (son numéro modulo le nombre de tranches), et elle y est jugée comme dans la
 *    mesure entière. À données égales, les nombres des tranches s'additionnent ; une tranche seule n'est jamais un total.
 *  - Bornée : chaque lecture (`DELAI_SQL_MS`) et la mesure entière (`$dureeMaxS`), sinon `lectureTropLongue`. Les fiches sont lues puis
 *    comptées par paquets, sans être toutes gardées en mémoire.
 */
final class MesureAdressesGenerales
{
    /** Raisons d'écarter, dans l'ordre où elles sont jugées. */
    public const RAISONS = ['opposition', 'deja_servie', 'information_en_cours', 'entrepreneur_individuel', 'sante', 'fiche_etiquetee', 'forme_non_admise',
        'personne_joignable', 'personne_a_verifier', 'reglage_segment', 'origine_inconnue', 'adresse_non_utilisable', 'adresse_partagee', 'autre'];

    private const MOTIFS_OPPOSITION = ['opposition', 'rgpd_en_cours', 'ne_pas_demarcher', 'ressemble_a_un_refus'];

    public const DETAIL_FORMES = ['hors_champ', 'nature_vide', 'siren', 'forme_vide', 'forme_refusee'];

    public const DETAIL_ADRESSES = ['mot', 'grand_public', 'openstreetmap', 'site_non_prouve', 'invalide', 'jamais_verifiee', 'autre'];

    /** Croisement de « origine inconnue » : preuve gardée × site prouvé × vérification de l'adresse. */
    public const INCONNUES = ['preuve_site_valide', 'preuve_site_jamais', 'preuve_site_invalide', 'preuve_hors_site_valide', 'preuve_hors_site_jamais',
        'preuve_hors_site_invalide', 'sans_preuve_site_valide', 'sans_preuve_site_jamais', 'sans_preuve_site_invalide', 'sans_preuve_hors_site_valide',
        'sans_preuve_hors_site_jamais', 'sans_preuve_hors_site_invalide'];

    private const MOTIFS_SERVIE = ['deja_en_sequence', 'deja_repondu', ReglesSollicitation::DEJA_RECU_CAMPAGNE, ReglesSollicitation::SOLLICITEE_RECEMMENT, ReglesSollicitation::CAMPAGNE_EXCLUE];

    private const DELAI_SQL_MS = 60000;

    private readonly SelectionDestinataires $selection;

    /** La même sélection, les origines admissibles tenues pour notées. */
    private readonly SelectionDestinataires $supposee;

    /** Instant (horloge monotone, en ns) où la mesure s'arrête. */
    private int $echeance = 0;

    /**
     * @param  int  $dureeMaxS  durée de la mesure entière ; au-delà, elle est refusée (une longue lecture retient le ménage de la base)
     * @param  int  $parLecture  fiches parcourues par lecture
     */
    public function __construct(?SelectionDestinataires $selection = null, private readonly int $dureeMaxS = 1800, private readonly int $parLecture = 5000)
    {
        $this->selection = $selection ?? new SelectionDestinataires(delaiSqlMs: self::DELAI_SQL_MS);
        $this->supposee = new SelectionDestinataires(delaiSqlMs: self::DELAI_SQL_MS, originesSupposees: PreuveOrigineAdresse::admissibles(...));
    }

    /**
     * @param  int|null  $segment  numéro d'un segment ; null = toutes les fiches de l'espace
     * @param  array{int, int}|null  $tranche  [rang, nombre de tranches], pour toutes les fiches seulement ; null = la mesure entière
     * @return array{examinees: int, sans_adresse_generale: int, type_ouvert: bool, recevraient: int, recevraient_si_preuve: int, si_type_ouvert: array{recevraient: int, recevraient_si_preuve: int, seul_contact: int, seul_contact_si_preuve: int}, reglage: ?string, filtres: list<string>, seul_contact: array{examinees: int, recevraient: int, recevraient_si_preuve: int}, formes: array<int|string, int>, origines: array<string, int>, ecartees: array<string, int>, formes_detail: array<string, int>, adresses_detail: array<string, int>, inconnues: array<string, int>, plafond_jour: int, retenues: list<int>}
     *                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        `retenues` sert aux essais : la commande ne l'affiche jamais.
     *                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        Type « entreprises » fermé : `recevraient*` valent 0, et `si_type_ouvert`, `retenues`, `formes` et `origines` disent ce qui partirait s'il était ouvert
     */
    public function mesurer(string $ws, ?int $segment = null, ?array $tranche = null): array
    {
        if ($tranche !== null && ($segment !== null || $tranche[0] < 1 || $tranche[0] > $tranche[1])) {
            throw new \InvalidArgumentException('tranche impossible');
        }
        $racine = DB::transactionLevel() === 0;
        $this->echeance = hrtime(true) + $this->dureeMaxS * 1_000_000_000;

        return WorkspaceContext::run($ws, function () use ($ws, $segment, $tranche, $racine): array {
            DB::beginTransaction();
            try {
                DB::statement($racine ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY' : 'SET TRANSACTION READ ONLY');
                DB::statement("SET LOCAL statement_timeout = '" . self::DELAI_SQL_MS . "'"); // toutes les lectures, pas seulement celles de la sélection

                return $this->compter($ws, $segment, $tranche ?? [1, 1]);
            } catch (QueryException $e) {
                throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : $e;
            } finally {
                DB::rollBack();
            }
        });
    }

    /**
     * @param  array{int, int}  $tranche
     * @return array{examinees: int, sans_adresse_generale: int, type_ouvert: bool, recevraient: int, recevraient_si_preuve: int, si_type_ouvert: array{recevraient: int, recevraient_si_preuve: int, seul_contact: int, seul_contact_si_preuve: int}, reglage: ?string, filtres: list<string>, seul_contact: array{examinees: int, recevraient: int, recevraient_si_preuve: int}, formes: array<int|string, int>, origines: array<string, int>, ecartees: array<string, int>, formes_detail: array<string, int>, adresses_detail: array<string, int>, inconnues: array<string, int>, plafond_jour: int, retenues: list<int>}
     */
    private function compter(string $ws, ?int $segment, array $tranche): array
    {
        $bilan = ['retenues' => [], 'formes' => [], 'origines' => ['site' => 0, 'annuaire' => 0, 'contact' => 0], 'ecartees' => array_fill_keys(self::RAISONS, 0), 'sans' => 0,
            'seul_contact' => ['examinees' => 0, 'recevraient' => 0, 'recevraient_si_preuve' => 0],
            'formes_detail' => array_fill_keys(self::DETAIL_FORMES, 0), 'adresses_detail' => array_fill_keys(self::DETAIL_ADRESSES, 0), 'inconnues' => array_fill_keys(self::INCONNUES, 0)];
        $servies = []; // empreintes retenues, tous lots confondus
        $serviesSupposees = [];
        $siPreuve = 0;
        $apres = 0;
        [$reglage, $filtres, $ferme] = $segment === null ? [null, [], false] : $this->reglage($ws, $segment);
        if ($segment !== null) { // une entreprise peut revenir dans un autre lot : comptée à la fin
            $issues = [];
            $supposees = [];
            $cible = ['type' => 'audience', 'reference' => $segment];
            do {
                $lot = $this->selection->simuler($ws, $cible, [], $apres);
                $this->noter($ws, $lot, $issues, $servies);
                $this->noter($ws, $this->supposee->simuler($ws, $cible, [], $apres), $supposees, $serviesSupposees);
                $apres = $lot->curseurSuivant;
            } while ($apres !== null);
            $this->classer($ws, $issues, $supposees, $ferme, $bilan);
            $siPreuve = self::replis($supposees);
        } else { // chaque fiche n'est vue qu'une fois : comptée aussitôt
            do {
                [$apres, $sans, $avec] = $this->lireFiches($ws, $apres, $tranche);
                $bilan['sans'] += $sans;
                foreach (array_chunk($avec, SelectionDestinataires::TAILLE_MAX) as $fiches) {
                    $issues = [];
                    $supposees = [];
                    $this->noter($ws, $this->selection->simuler($ws, null, $fiches), $issues, $servies);
                    $this->noter($ws, $this->supposee->simuler($ws, null, $fiches), $supposees, $serviesSupposees);
                    $this->classer($ws, $issues, $supposees, $ferme, $bilan);
                    $siPreuve += self::replis($supposees);
                }
            } while ($apres !== null);
        }
        ['retenues' => $retenues, 'formes' => $formes, 'origines' => $origines, 'ecartees' => $ecartees, 'sans' => $sansAdresse] = $bilan;
        ksort($formes);
        $socle = app(DepotSocle::class);
        // L'adresse générale est réservée aux entreprises ordinaires : leur type fermé, aucun de ces messages ne partirait.
        $ouvert = FonctionsEspace::ouverte($ws, 'segment.' . Segments::ENTREPRISES);
        $suppose = ['recevraient' => count($retenues), 'recevraient_si_preuve' => $siPreuve, 'seul_contact' => $bilan['seul_contact']['recevraient'], 'seul_contact_si_preuve' => $bilan['seul_contact']['recevraient_si_preuve']];
        $seulContact = $ouvert ? $bilan['seul_contact'] : ['recevraient' => 0, 'recevraient_si_preuve' => 0] + $bilan['seul_contact'];

        return ['examinees' => $suppose['recevraient'] + array_sum($ecartees), 'sans_adresse_generale' => $sansAdresse, 'type_ouvert' => $ouvert,
            'recevraient' => $ouvert ? $suppose['recevraient'] : 0, 'recevraient_si_preuve' => $ouvert ? $siPreuve : 0, 'si_type_ouvert' => $suppose,
            'reglage' => $reglage, 'filtres' => $filtres, 'seul_contact' => $seulContact,
            'formes' => $formes, 'origines' => $origines, 'ecartees' => $ecartees, 'formes_detail' => $bilan['formes_detail'], 'adresses_detail' => $bilan['adresses_detail'],
            'inconnues' => $bilan['inconnues'], 'retenues' => $retenues,
            'plafond_jour' => RepliGenerique::plafondJour($ws, min((int) config('envoi.plafond_jour'), $socle->plafondEspace($ws), $socle->plafondDur($ws)))];
    }

    /**
     * Le réglage « à qui écrire » du segment (déjà jugé lisible par la sélection).
     *
     * @return array{0: string, 1: list<string>, 2: bool} mode, restrictions, l'adresse générale est-elle fermée
     */
    private function reglage(string $ws, int $segment): array
    {
        $a = DB::selectOne('SELECT destinataires_mode, destinataires_fonctions, destinataires_personnes_listees FROM email_audiences WHERE workspace_id = ? AND id = ?', [$ws, $segment]);
        if ($a === null) {
            return ['', [], false]; // segment introuvable : la sélection le refuse juste après
        }
        $mode = (string) $a->destinataires_mode;
        $filtres = [];
        if (ReglageDestinataires::depuisTableauPg($a->destinataires_fonctions) !== []) {
            $filtres[] = 'fonctions';
        }
        if (in_array($a->destinataires_personnes_listees, [true, 't', 1, '1'], true)) {
            $filtres[] = 'personnes_cochees';
        }

        return [$mode, $filtres, $mode === ReglageDestinataires::NOMINATIVES || ($mode !== ReglageDestinataires::GENERIQUE && $filtres !== [])];
    }

    /** @param  array<int, array{string, int|null}>  $issues */
    private static function replis(array $issues): int
    {
        return count(array_filter($issues, static fn (array $i): bool => $i[0] === 'repli'));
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
            if ($entreprise !== null && $motif !== 'entreprise_deja_couverte') {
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
     * @param  array<int, array{string, int|null}>  $supposees  les mêmes, l'origine admise par la preuve
     * @param  bool  $ferme  le réglage du segment ferme l'adresse générale
     * @param  array{seul_contact: array{examinees: int, recevraient: int, recevraient_si_preuve: int}, retenues: list<int>, formes: array<int|string, int>, origines: array<string, int>, ecartees: array<string, int>, sans: int, formes_detail: array<string, int>, adresses_detail: array<string, int>, inconnues: array<string, int>}  $bilan  modifié en place
     */
    private function classer(string $ws, array $issues, array $supposees, bool $ferme, array &$bilan): void
    {
        $slugs = array_map(Segments::tag(...), Segments::CONNUS);
        ksort($issues);
        foreach (array_chunk(array_keys($issues), SelectionDestinataires::TAILLE_MAX) as $paquet) {
            $this->verifierDuree();
            $ids = '{' . implode(',', $paquet) . '}';
            $lignes = DB::select(
                "SELECT o.id, o.siren, o.legal_form, o.naf, o.naf_rev2, o.effectif_range, o.entity_nature, o.relation_type, o.lifecycle_stage,
                        btrim(COALESCE(o.email_generic, '')::text) AS email, o.field_origins ->> 'email_generic' AS origine, o.metadata ->> 'email_source' AS source,
                        o.signals -> 'email_generic_verification' AS verification, " . QuarantaineSite::generiqueSql('o') . ' AS quarantaine,
                        EXISTS (SELECT 1 FROM contacts c WHERE c.workspace_id = o.workspace_id AND c.company_id = o.id AND c.deleted_at IS NULL AND lower(btrim(c.email::text)) ~ ?) AS a_contact_generique,
                        EXISTS (SELECT 1 FROM contacts c WHERE c.workspace_id = o.workspace_id AND c.company_id = o.id AND c.deleted_at IS NULL AND btrim(c.email::text) <> \'\' AND lower(btrim(c.email::text)) !~ ?) AS a_autre_contact,
                        EXISTS (SELECT 1 FROM company_tag ct JOIN tags t ON t.id = ct.tag_id WHERE t.workspace_id = o.workspace_id AND ct.company_id = o.id AND lower(t.slug) = ANY(?::text[])) AS etiquetee
                   FROM companies o WHERE o.workspace_id = ? AND o.deleted_at IS NULL AND o.id = ANY(?::bigint[]) ORDER BY o.id',
                [self::motifAdresseGenerale(), self::motifAdresseGenerale(), '{' . implode(',', $slugs) . '}', $ws, $ids],
            );
            // Les raisons ne se cherchent que pour les entreprises écartées.
            $aExpliquer = array_values(array_filter($paquet, static fn (int $id): bool => $issues[$id][0] !== 'repli'));
            $personnes = AdresseGeneraleFiche::juger($ws, $aExpliquer);
            $vivantes = array_values(array_unique(array_merge([], ...array_column($personnes, 'vivantes'))));
            $aVerifier = $vivantes === [] ? [] : (new LecteurFicheDb)->sansVerification($ws, $vivantes);
            $admises = array_values(array_filter(array_column($personnes, 'adresse')));
            $partagees = AdresseGeneraleFiche::partagees($ws, $admises);
            $ordinaires = EntrepriseOrdinaire::parmiEntreprises($ws, $aExpliquer);
            $informations = $this->informationsEnCours($ws, array_values(array_filter($aExpliquer, static fn (int $id): bool => $issues[$id][0] === 'deja_en_sequence')));
            $inconnues = []; // fiches classées « origine inconnue », croisées ensuite

            foreach ($lignes as $l) {
                $id = (int) $l->id;
                [$issue, $contact] = $issues[$id];
                $seul = $l->a_contact_generique && ! $l->a_autre_contact;
                if ($seul) {
                    $bilan['seul_contact']['examinees']++;
                    $bilan['seul_contact']['recevraient'] += $issue === 'repli' ? 1 : 0;
                    $bilan['seul_contact']['recevraient_si_preuve'] += ($supposees[$id][0] ?? null) === 'repli' ? 1 : 0;
                }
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
                    isset($informations[$id]) => 'information_en_cours',
                    in_array($issue, self::MOTIFS_SERVIE, true) => 'deja_servie',
                    str_starts_with((string) $l->legal_form, '1') => 'entrepreneur_individuel',
                    FormesAdmises::deSante($l->naf), FormesAdmises::deSante($l->naf_rev2) => 'sante',
                    (bool) $l->etiquetee => 'fiche_etiquetee',
                    ! isset($ordinaires[$id]) => 'forme_non_admise',
                    $issue === 'personne', array_diff($p['vivantes'] ?? [], array_keys($aVerifier)) !== [] => 'personne_joignable',
                    ($p['vivantes'] ?? []) !== [], $issue === PremierJoignable::A_VERIFIER => 'personne_a_verifier',
                    $ferme && in_array($issue, ['generique_cible', 'sans_contact', 'fonction_non_retenue', 'personne_non_cochee'], true) => 'reglage_segment',
                    $adresse === null && RepliGenerique::admise((string) $l->email) && AdresseGeneraleFiche::source($l->origine) === null => 'origine_inconnue',
                    $issue === 'doublon', $adresse !== null && isset($partagees[QualificationEmail::normaliser($adresse)]) => 'adresse_partagee',
                    $adresse === null => 'adresse_non_utilisable',
                    default => 'autre',
                };
                $bilan['ecartees'][$raison]++;
                if ($raison === 'forme_non_admise') {
                    $bilan['formes_detail'][self::detailForme($l)]++;
                } elseif ($raison === 'adresse_non_utilisable') {
                    $bilan['adresses_detail'][self::detailAdresse($l)]++;
                } elseif ($raison === 'origine_inconnue') {
                    $inconnues[$id] = self::verification($l);
                }
            }
            $preuves = PreuveOrigineAdresse::lire($ws, array_keys($inconnues));
            foreach ($inconnues as $id => $verification) {
                $preuve = ($preuves[$id]['preuve'] ?? false) ? 'preuve' : 'sans_preuve';
                $site = ($preuves[$id]['site_prouve'] ?? false) ? 'site' : 'hors_site';
                $bilan['inconnues']["{$preuve}_{$site}_{$verification}"]++;
            }
        }
    }

    private static function detailForme(\stdClass $l): string
    {
        return match (true) {
            (string) $l->entity_nature === '' => 'nature_vide',
            ! in_array($l->entity_nature, ['entreprise', 'cabinet'], true), $l->relation_type !== 'prospect' => 'hors_champ',
            ! EnvoiAutorise::sirenValide($l->siren) => 'siren',
            trim((string) $l->legal_form) === '' => 'forme_vide',
            ! FormesAdmises::admise($l->legal_form, $l->naf, $l->naf_rev2, $l->effectif_range) => 'forme_refusee',
            default => 'hors_champ', // étape commerciale absente ou cliente, fiche protégée
        };
    }

    private static function detailAdresse(\stdClass $l): string
    {
        $email = (string) $l->email;

        return match (true) {
            ! RepliGenerique::admise($email) => 'mot',
            EnvoiAutorise::estWebmail($email) => 'grand_public',
            $l->source === 'osm', $l->origine === 'osm' => 'openstreetmap',
            (bool) $l->quarantaine => 'site_non_prouve',
            self::verification($l) === 'invalide' => 'invalide',
            self::verification($l) === 'jamais' => 'jamais_verifiee',
            default => 'autre',
        };
    }

    /** `valide`, `invalide` (ou jetable), ou `jamais` vérifiée (rien, ou pour une autre adresse). */
    private static function verification(\stdClass $l): string
    {
        return match (VerificationEmail::statutDe(json_decode((string) $l->verification, true), (string) $l->email)) {
            VerificationEmail::VALIDE => 'valide',
            null => 'jamais',
            default => 'invalide',
        };
    }

    /**
     * Parmi ces entreprises arrêtées pour « déjà en séquence » : celles que SEUL un message d'information en attente retient.
     *
     * @param  list<int>  $entreprises
     * @return array<int, true>
     */
    private function informationsEnCours(string $ws, array $entreprises): array
    {
        if ($entreprises === []) {
            return [];
        }
        $familles = MemeEntreprise::parMembre($ws, $entreprises);
        $membres = '{' . implode(',', array_keys($familles)) . '}';
        $lignes = DB::select(
            'WITH a AS MATERIALIZED (
                 SELECT c.company_id AS e, c.id AS contact, public.empreinte_adresse_sql(c.email::text)::bpchar AS h FROM contacts c
                  WHERE c.workspace_id = ? AND c.company_id = ANY(?::bigint[])
                 UNION ALL SELECT o.id, NULL, public.empreinte_adresse_sql(o.email_generic::text)::bpchar FROM companies o WHERE o.workspace_id = ? AND o.id = ANY(?::bigint[])
             ), i AS MATERIALIZED (
                 SELECT entreprise_id, contact_id, empreinte_adresse, (sequence_id = ?::uuid AND NOT repli_generique) AS information
                   FROM envoi_inscriptions WHERE workspace_id = ? AND (statut = \'active\' OR repli_generique)
             )
             SELECT a.e, bool_and(i.information) AS seule FROM a JOIN i ON i.contact_id = a.contact OR i.empreinte_adresse = a.h GROUP BY a.e
             UNION ALL SELECT i.entreprise_id, bool_and(i.information) FROM i WHERE i.entreprise_id = ANY(?::bigint[]) GROUP BY i.entreprise_id',
            [$ws, $membres, $ws, $membres, MessageInformation::sequence($ws), $ws, $membres],
        );
        $sortie = [];
        $autres = [];
        foreach ($lignes as $l) {
            foreach ($familles[(int) $l->e] ?? [] as $demandee) {
                if ($l->seule === true || $l->seule === 't') {
                    $sortie[$demandee] = true;
                } else {
                    $autres[$demandee] = true;
                }
            }
        }

        return array_diff_key($sortie, $autres);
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
     * @param  array{int, int}  $tranche
     * @return array{int|null, int, list<int>} curseur (null : fini), nombre de fiches sans adresse générale, numéros des autres
     */
    private function lireFiches(string $ws, int $apres, array $tranche): array
    {
        $this->verifierDuree();
        $l = DB::selectOne(
            'WITH o AS MATERIALIZED (SELECT id, workspace_id, email_generic FROM companies WHERE workspace_id = ? AND deleted_at IS NULL AND id > ? AND id % ? = ? ORDER BY id LIMIT ?),
                  v AS (SELECT o.id, ' . self::SQL_A_UNE_ADRESSE . ' AS adresse FROM o)
             SELECT max(id) AS dernier, count(*) AS lues, count(*) FILTER (WHERE NOT adresse) AS sans, to_json(array_agg(id ORDER BY id) FILTER (WHERE adresse)) AS avec FROM v',
            [$ws, $apres, $tranche[1], $tranche[0] - 1, $this->parLecture, self::motifAdresseGenerale()],
        );

        return [(int) $l->lues === $this->parLecture ? (int) $l->dernier : null, (int) $l->sans, array_values(array_map(intval(...), (array) json_decode((string) ($l->avec ?? '[]'), true)))];
    }
}
