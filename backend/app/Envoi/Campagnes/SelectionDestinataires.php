<?php

namespace App\Envoi\Campagnes;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\EntrepriseOrdinaire;
use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Campagnes\GardeConsoleClient;
use App\Crm\Campagnes\GardePresse;
use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\Segments;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Ingest\DementiPresentation;
use App\Crm\Listes\ListesManuelles;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\PorteursAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Origines\RequetesOrigines;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Envoi\Creation\DateDepart;
use App\Envoi\Gardes\AdressesClientes;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Gardes\RessembleAUnRefus;
use App\Envoi\Information\EligibiliteInformation;
use App\Envoi\Reponses\ValidationsExpediteur;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\JoursOuvres;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\MemeEntreprise;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Audiences\SuiviCalcul;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * X1-L2 — « qui reçoit cette campagne ? » : lit la cible d'une campagne, par lots à curseur, et rend les destinataires retenus
 * avec le compte de chaque exclusion. LECTURE SEULE : aucune écriture, aucune migration, aucune route.
 *
 *  - Transaction en lecture seule (REPEATABLE READ, READ ONLY si on est racine) et `statement_timeout` de 3 s ; le code 57014 devient
 *    `lectureTropLongue`. Modèle : `AssistantCreation::mesurer`.
 *  - FERMÉ EN CAS D'ERREUR : toute exception d'une lecture d'exclusion annule le lot (`lectureOppositionImpossible`) ; une adresse
 *    absente de la réponse du lecteur d'opposition compte comme opposée.
 *  - UNE unité par entreprise, quelle que soit la cible : la première ligne de ses personnes la représente (les suivantes, même d'un
 *    autre lot, sont `entreprise_deja_couverte`), et les seuls candidats sont les personnes nommées dans la cible. Une entreprise déjà
 *    inscrite à la séquence de la campagne, quel que soit le statut, est écartée (sous-compte `entreprises_deja_inscrites`).
 *  - Segment : son réglage « à qui écrire » (fonctions, personnes cochées, mode) est suivi ; « adresse générale seulement » n'est accepté
 *    qu'avec le repli allumé.
 *  - Une personne écartée pour un motif qui vaut pour l'entreprise (VALENT_POUR_L_ENTREPRISE) écarte ses collègues ; sinon la suivante prend
 *    sa place. Les autres personnes possibles suivent le destinataire (`remplacants`) : son adresse n'est vérifiée qu'à la préparation.
 *  - Entreprise (règle E7) : on retient le plus petit `contact_id` NOMINATIF sans motif d'exclusion. L'adresse générale est le DERNIER
 *    remplaçant (repli, interrupteur `RepliGenerique::ouvert` allumé) : celle de la FICHE (`AdresseGeneraleFiche`), sinon un contact à
 *    adresse générale de la liste blanche (lecture non tronquée). Elle n'est prise que si toute personne nommée de la fiche est morte
 *    (sans adresse, invalide, risquée, construite) ou sera jugée par la préparation, et si aucune n'a refusé, n'est en
 *    corbeille, cliente ou de la presse, ni ne remplit pas le filtre de fonction. Une personne en quarantaine la ferme aussi. Jamais de repli passé ni d'adresse partagée.
 *    Interrupteur éteint ou illisible = comportement d'avant, à l'identique.
 *  - Adresse en quarantaine (site deviné non vérifié) : écartée dès ici, par la règle du départ (`LecteurFicheDb`) ; un collègue sain prend
 *    sa place.
 *    Le refus au départ reste la dernière barrière.
 *  - Ordre strict des motifs : PRIORITE. Le dédoublonnage par empreinte ne vaut que DANS le lot.
 *  - « Exclure aussi » (`ExclusionsLibres`) : motif `saisies`, APRÈS les motifs de PRIORITE ; illisible = refus, jamais ignoré.
 *  - Aucune adresse n'est rendue : seulement des identifiants et l'empreinte.
 */
final class SelectionDestinataires
{
    public const POPULATIONS_OUVERTES = ['entreprises'];

    public const TAILLE_MAX = 500;

    public const CONTACTS_PAR_ENTREPRISE = 20;

    public const DELAI_SQL_MS = 3000;

    /** Fiche au stade client, ou adresse portée par n'importe quelle fiche cliente de l'espace (`AdressesClientes`). */
    public const CLIENT = 'client';

    /** Entreprise ordinaire, segment « entreprises » fermé : pas d'inscription. */
    public const SEGMENT_FERME = EnvoiAutorise::SEGMENT_FERME;

    /** Ni étiquette d'un segment connu, ni entreprise ordinaire. */
    public const HORS_SEGMENT = 'hors_segment';

    /** La porte refuserait : une information (art. 14) reste due, ou date de moins de 15 jours. */
    public const INFORMATION_A_DONNER = 'information_a_donner';

    /** Réponse (ou refus) déjà reçue de l'entreprise, que le départ arrêterait, ou de cette adresse (au doute : écartée). */
    public const DEJA_REPONDU = 'deja_repondu';

    /** « Adresse générale seulement » : une personne peut encore être jointe (ou reste à vérifier), le message unique n'est pas pris. */
    public const PERSONNE_JOIGNABLE = 'personne_joignable';

    public const MOTIFS = ['opposition', 'rgpd_en_cours', 'presse', self::CLIENT, 'client_console', EligibiliteAdresse::HORS_PROSPECTION, 'deja_en_sequence', self::DEJA_REPONDU, 'doublon',
        'sans_contact', 'sans_adresse', 'sans_entreprise', 'fiche_supprimee', 'generique_cible', 'entreprise_deja_couverte', self::SEGMENT_FERME, self::HORS_SEGMENT, self::INFORMATION_A_DONNER, 'ne_pas_demarcher', DementiPresentation::MOTIF, 'saisies', EligibiliteAdresse::SITE_NON_VERIFIE, EligibiliteAdresse::NON_VERIFIEE, RessembleAUnRefus::MOTIF, 'fonction_non_retenue', 'personne_non_cochee', ReglesSollicitation::DEJA_RECU_CAMPAGNE, ReglesSollicitation::CAMPAGNE_EXCLUE, ReglesSollicitation::SOLLICITEE_RECEMMENT, self::PERSONNE_JOIGNABLE, 'hors_reseau'];

    public const PRIORITE = ['opposition', 'rgpd_en_cours', 'presse', self::CLIENT, 'client_console', EligibiliteAdresse::HORS_PROSPECTION, 'deja_en_sequence', self::DEJA_REPONDU, ReglesSollicitation::DEJA_RECU_CAMPAGNE, ReglesSollicitation::CAMPAGNE_EXCLUE, ReglesSollicitation::SOLLICITEE_RECEMMENT, 'doublon', DementiPresentation::MOTIF]; // ordre strict

    /**
     * Motifs d'UNE personne qui valent pour toute son entreprise : aucune collègue n'est prise à sa place. Exception : une « opposition » qui n'est
     * qu'un rebond ou une syntaxe invalide ne ferme que l'adresse. `client` n'y est pas : une fiche cliente écarte déjà tous ses contacts, et
     * l'adresse d'une personne portée AUSSI par une cliente ne rend pas son entreprise cliente. Les autres motifs ne valent que pour la personne.
     */
    private const VALENT_POUR_L_ENTREPRISE = ['opposition', 'presse', 'client_console', 'deja_en_sequence', self::DEJA_REPONDU,
        ReglesSollicitation::DEJA_RECU_CAMPAGNE, ReglesSollicitation::CAMPAGNE_EXCLUE, ReglesSollicitation::SOLLICITEE_RECEMMENT];

    private const FICHE_CLIENT = "(o.lifecycle_stage IS NOT DISTINCT FROM '" . AdressesClientes::ETAPE . "') AS fiche_client";

    /** V3-05 : présentation démentie, compté à part (jamais une opposition). */
    private const DEMENTI = "(c.metadata ->> '" . DementiPresentation::MARQUE . "' IS NOT NULL)";

    /**
     * La réponse `r` (événement `e`) écarte-t-elle ? Oui, quelle que soit sa classe, sauf si son classement courant est « absence » (posé par un humain
     * ou par la machine). Classement courant : le dernier, ou celui de la machine après une annulation (comme `ServiceReponses`) ; sans classement, une
     * réponse automatique vaut « absence », toute autre écarte (au doute, écarté).
     */
    private const REPONSE_COMPTE = ValidationsExpediteur::SQL_REPONSE . " AND COALESCE(
        (SELECT CASE WHEN k.geste = 'annulation' THEN (SELECT m.classement FROM envoi_reponses_classements m WHERE m.workspace_id = r.workspace_id AND m.reponse_id = r.id
                    AND m.geste = 'classement' AND m.auteur = 'classificateur' ORDER BY m.id DESC LIMIT 1) ELSE k.classement END
           FROM envoi_reponses_classements k WHERE k.workspace_id = r.workspace_id AND k.reponse_id = r.id AND k.geste IN ('classement', 'annulation') ORDER BY k.id DESC LIMIT 1),
        CASE WHEN e.classe = 'auto_reponse' THEN 'absence' ELSE '' END) <> 'absence'";

    /**
     * Réponses gardées dans `envoi_reponses`, avec ou sans trace d'inscription. `vues` : les adresses à chercher (celles du lot, puis celles des
     * inscriptions et des fiches de ses entreprises et de ses contacts) ; puis les fiches reliées à la main (dernier geste « fiche »).
     */
    private const REPONSES_RETENUES = "WITH vues AS MATERIALIZED (
            SELECT 'adresse' AS genre, a AS v, a::bpchar AS empreinte FROM unnest(?::text[]) a
            UNION SELECT 'entreprise', entreprise_id::text, empreinte_adresse FROM envoi_inscriptions WHERE workspace_id = ? AND entreprise_id = ANY(?::bigint[])
            UNION SELECT 'contact', contact_id::text, empreinte_adresse FROM envoi_inscriptions WHERE workspace_id = ? AND contact_id = ANY(?::bigint[])
            UNION SELECT 'entreprise', company_id::text, public.empreinte_adresse_sql(email::text)::bpchar FROM contacts WHERE workspace_id = ? AND company_id = ANY(?::bigint[]) AND email IS NOT NULL
        )
        SELECT DISTINCT vues.genre, vues.v FROM vues JOIN envoi_reponses r ON r.workspace_id = ? AND r.empreinte_expediteur = vues.empreinte
          JOIN envoi_evenements e ON e.workspace_id = r.workspace_id AND e.id = r.evenement_id WHERE " . self::REPONSE_COMPTE . "
        UNION SELECT cible.genre, cible.v
          FROM (SELECT 'contact' AS genre, c.id::text AS v, c.id FROM contacts c WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[])
                UNION ALL SELECT 'entreprise', c.company_id::text, c.id FROM contacts c WHERE c.workspace_id = ? AND c.company_id = ANY(?::bigint[])) cible
          JOIN envoi_reponses_classements f ON f.workspace_id = ? AND f.contact_id = cible.id AND f.geste = 'fiche'
          JOIN envoi_reponses r ON r.workspace_id = f.workspace_id AND r.id = f.reponse_id
          JOIN envoi_evenements e ON e.workspace_id = r.workspace_id AND e.id = r.evenement_id
         WHERE NOT EXISTS (SELECT 1 FROM envoi_reponses_classements g WHERE g.workspace_id = f.workspace_id AND g.reponse_id = f.reponse_id AND g.geste = 'fiche' AND g.id > f.id)
           AND " . self::REPONSE_COMPTE;

    /**
     * @param  (\Closure(string, array<int|string, array{email: ?string, siren: ?string}>): array<int|string, array{opposee: bool, motifs: list<string>}>)|null  $lecteurOpposition  injectable pour les tests
     * @param  int  $delaiSqlMs  `statement_timeout` du lot ; DELAI_SQL_MS partout en production, élargi seulement par un test qui ne mesure pas ce délai
     * @param  (\Closure(string, list<int>): array<int, true>)|null  $originesSupposees  MESURE seulement : origines tenues pour notées ; null en production
     * @param  bool  $typeSuppose  APERÇU seulement : le type « entreprises » tenu pour ouvert ; ne prépare jamais une campagne
     */
    public function __construct(private readonly ?\Closure $lecteurOpposition = null, private readonly int $delaiSqlMs = self::DELAI_SQL_MS, private readonly ?\Closure $originesSupposees = null, private readonly bool $typeSuppose = false) {}

    public function lot(string $ws, string $campagneId, string $population, int $apres = 0, int $taille = 200): LotDestinataires
    {
        if (! in_array($population, self::POPULATIONS_OUVERTES, true)) {
            throw SelectionRefusee::populationNonOuverte(); // AVANT toute requête
        }
        if ($taille < 1 || $taille > self::TAILLE_MAX || $apres < 0) {
            throw SelectionRefusee::tailleInvalide();
        }
        $racine = DB::transactionLevel() === 0;
        try {
            return WorkspaceContext::run($ws, fn (): LotDestinataires => DB::transaction(function () use ($ws, $campagneId, $apres, $taille, $racine): LotDestinataires {
                if ($racine) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                }
                DB::statement("SET LOCAL statement_timeout = '" . $this->delaiSqlMs . "'");

                return $this->calculer($ws, $campagneId, $apres, $taille);
            }));
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible($e);
        }
    }

    /**
     * MESURE avant allumage : ce que la préparation retiendrait si l'interrupteur de l'adresse générale était allumé et le segment
     * « entreprises » ouvert, sans campagne. LECTURE SEULE : à appeler dans le contexte de l'espace, dans la transaction de l'appelant.
     * Ni « Exclure aussi », ni filtre d'origine, ni règle propre à une campagne : les délais entre deux campagnes s'appliquent.
     *
     * @param  array{type: string, reference: int}|null  $segment  null : les fiches données dans `$fiches`
     * @param  list<int>  $fiches  entreprises à juger, croissantes (ignoré avec un segment)
     */
    public function simuler(string $ws, ?array $segment, array $fiches = [], int $apres = 0, int $taille = self::TAILLE_MAX): LotDestinataires
    {
        DB::statement("SET LOCAL statement_timeout = '" . $this->delaiSqlMs . "'");
        $membres = $segment === null
            ? array_map(static fn (int $id): \stdClass => (object) ['cle' => $id, 'contact_id' => null, 'company_id' => $id, 'couverte' => false], $fiches)
            : $this->membres($ws, $segment, $apres, $taille);

        return $this->juger($ws, null, null, $segment ?? [], $membres, $segment !== null && count($membres) === $taille ? (int) $membres[$taille - 1]->cle : null, true, commeOuvert: true);
    }

    private function calculer(string $ws, string $campagneId, int $apres, int $taille): LotDestinataires
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $campagneId) !== 1) {
            throw SelectionRefusee::campagneIntrouvable();
        }
        // `to_jsonb(k) -> 'filtre_origine'` (NULLIF : un NULL SQL devient le JSON `null`) : colonne absente (code déployé avant la migration) => null => pas de filtre, ce qui est exact
        $campagne = DB::selectOne("SELECT cible, saisie, sequence_id, envoi_prevu_le, NULLIF(to_jsonb(k) -> 'filtre_origine', 'null'::jsonb) AS filtre_origine, NULLIF(to_jsonb(k) -> 'filtre_origine_contenu', 'null'::jsonb) AS filtre_origine_contenu FROM envoi_campagnes k WHERE k.workspace_id = ? AND k.id = ?", [$ws, $campagneId]);
        if ($campagne === null) {
            throw SelectionRefusee::campagneIntrouvable();
        }
        $cible = json_decode((string) $campagne->cible, true);
        $saisie = json_decode((string) $campagne->saisie, true);
        $ids = is_array($saisie) && is_array($saisie['contenu'] ?? null) && is_array($saisie['contenu']['cible'] ?? null) ? ($saisie['contenu']['cible']['contact_ids'] ?? null) : null;
        if (is_array($ids) && $ids !== []) {
            throw SelectionRefusee::cibleNonSupportee(); // la colonne `cible` n'en garde pas trace : on ne devine pas
        }

        try {
            $exclusions = ExclusionsLibres::deSaisie($saisie);
        } catch (\InvalidArgumentException $e) {
            throw SelectionRefusee::exclusionsIllisibles($e->getMessage());
        }

        // Filtre « réseau d'origine » : il ne peut que RESTREINDRE. Forme invalide ou porte fermée = refus (jamais ignoré : ce serait élargir la cible).
        try {
            $filtre = FiltreOrigine::depuisColonne($campagne->filtre_origine);
            $contenu = FiltreOrigineContenu::depuisColonne($campagne->filtre_origine_contenu); // PONT-LINKEDIN PO-B : mots / guides (même porte)
        } catch (\InvalidArgumentException) {
            throw SelectionRefusee::filtreOrigineInactif();
        }
        if (($filtre !== null || $contenu !== null) && ! FiltreOrigine::actif($ws)) {
            throw SelectionRefusee::filtreOrigineInactif(); // AVANT toute lecture des membres
        }

        $cible = is_array($cible) ? $cible : [];
        $membres = $this->membres($ws, $cible, $apres, $taille);
        $curseur = count($membres) === $taille ? (int) $membres[$taille - 1]->cle : null;

        // UNE lecture de l'interrupteur par lot, dans la transaction en lecture seule. Éteint ou illisible : aucun repli.
        $sequenceId = $campagne->sequence_id === null ? null : (string) $campagne->sequence_id;

        return $this->juger($ws, $campagneId, $sequenceId, $cible, $membres, $curseur, RepliGenerique::ouvert($ws), $exclusions, $filtre, $contenu, $this->typeSuppose, DateDepart::deCampagne($campagne));
    }

    /**
     * @param  array<mixed>  $cible
     * @param  list<\stdClass>  $membres
     */
    private function juger(string $ws, ?string $campagneId, ?string $sequenceId, array $cible, array $membres, ?int $curseur, bool $repliOuvert, ?ExclusionsLibres $exclusions = null, ?FiltreOrigine $filtre = null, ?FiltreOrigineContenu $contenu = null, bool $commeOuvert = false, ?DateTimeImmutable $depart = null): LotDestinataires
    {
        $exclusions ??= ExclusionsLibres::deSaisie(null);
        $reglage = ($cible['type'] ?? '') === 'audience' ? $this->reglage($ws, (int) $cible['reference'], $repliOuvert) : null;
        $compteurs = array_fill_keys(self::MOTIFS, 0) + ['membres' => count($membres), 'retenus' => 0, 'sans_contact_generique_disponible' => 0];
        if ($repliOuvert) {
            $compteurs['retenus_repli_generique'] = 0; // sous-compte, hors de la somme `membres = retenus + Σ MOTIFS`
        }
        $effets = array_fill(0, count($exclusions->elements()), 0);
        $touchees = [];
        $doublons = [];
        $ecartes = [];
        $destinataires = $this->choisir($ws, $campagneId, $membres, $compteurs, $effets, $touchees, $doublons, $ecartes, $exclusions, $filtre, $contenu, $repliOuvert, $reglage, $sequenceId, $commeOuvert, $depart);
        $compteurs['retenus'] = count($destinataires);

        return new LotDestinataires($destinataires, $compteurs, $curseur, array_values($effets), array_map(array_keys(...), $touchees), $doublons, $ecartes);
    }

    /**
     * Membres de la cible : `cle > :apres ORDER BY cle LIMIT :taille`.
     *
     * @param  array<mixed>  $cible
     * @return list<\stdClass>
     */
    private function membres(string $ws, array $cible, int $apres, int $taille): array
    {
        $type = (string) ($cible['type'] ?? '');
        $ref = (string) ($cible['reference'] ?? '');
        $numerique = ctype_digit($ref) && strlen($ref) < 18;
        $introuvable = SelectionRefusee::cibleIntrouvable();
        if ($type !== 'etiquette' && $type !== 'tous' && ! $numerique) {
            throw $introuvable; // type inconnu (« personnes » compris) ou référence invalide : même refus
        }

        switch ($type) {
            case 'liste':
                if (DB::selectOne('SELECT 1 AS x FROM listes_manuelles WHERE workspace_id = ? AND id = ? AND deleted_at IS NULL', [$ws, (int) $ref]) === null) {
                    throw $introuvable;
                }
                $lignes = self::parEntreprise('listes_manuelles_membres', 'liste_id', ' AND %s.retire_le IS NULL', 'lot.company_id IS NOT NULL AND EXISTS (SELECT 1 FROM listes_manuelles_membres m2 JOIN contacts c2 ON c2.id = m2.contact_id
                            WHERE m2.liste_id = ? AND m2.workspace_id = ? AND m2.retire_le IS NULL AND c2.workspace_id = m2.workspace_id AND c2.company_id = lot.company_id)', $ws, (int) $ref, $apres, $taille);
                break;
            case 'audience':
                if (DB::selectOne('SELECT 1 AS x FROM email_audiences WHERE workspace_id = ? AND id = ? AND deleted_at IS NULL AND is_active', [$ws, (int) $ref]) === null) {
                    throw $introuvable;
                }
                // Même instantané que les membres lus dessous : jamais un lot tiré d'un segment vidé ou à moitié rempli.
                $incomplet = SuiviCalcul::incomplets($ws, [(int) $ref])[(int) $ref] ?? null;
                if ($incomplet !== null) {
                    throw SelectionRefusee::segmentIncomplet($incomplet);
                }
                $lignes = self::parEntreprise('audience_members', 'audience_id', '', 'lot.contact_id IS NULL AND EXISTS (SELECT 1 FROM audience_members m2
                            WHERE m2.audience_id = ? AND m2.workspace_id = ? AND m2.company_id = lot.company_id AND m2.contact_id IS NOT NULL)', $ws, (int) $ref, $apres, $taille);
                break;
            case 'etiquette':
                $tag = DB::selectOne('SELECT id FROM tags WHERE workspace_id = ? AND slug = ?', [$ws, $ref]);
                if ($tag === null) {
                    throw $introuvable;
                }
                // `company_tag.workspace_id` peut être vide : le filtre `o.workspace_id` est OBLIGATOIRE. LATERAL + LIMIT (jointure sur la clé primaire, même
                // résultat) : les fiches sont prises dans l'ordre de l'index, au lieu de lire puis trier toute une étiquette répandue.
                $lignes = DB::select(
                    'SELECT ct.company_id AS cle, NULL::bigint AS contact_id, ct.company_id, false AS couverte
                       FROM company_tag ct CROSS JOIN LATERAL (SELECT 1 FROM companies o WHERE o.id = ct.company_id AND o.workspace_id = ? LIMIT 1) o
                      WHERE ct.tag_id = ? AND ct.company_id > ?
                      ORDER BY ct.company_id LIMIT ?',
                    [$ws, (int) $tag->id, $apres, $taille],
                );
                break;
            case 'tous':
                // V2-36 « tous les contacts du CRM » : toutes les fiches de L'ESPACE, jugées une à une (règle E7 : un nominatif par fiche).
                // Mêmes exclusions que toute cible. Les prospects apporteurs collectés (`commerciaux_collectes`) ne sont PAS dans `companies` : exclus (D9).
                $lignes = DB::select(
                    'SELECT id AS cle, NULL::bigint AS contact_id, id AS company_id, false AS couverte FROM companies WHERE workspace_id = ? AND deleted_at IS NULL AND id > ? ORDER BY id LIMIT ?',
                    [$ws, $apres, $taille],
                );
                break;
            case 'carnet':
                if (DB::selectOne('SELECT 1 AS x FROM companies WHERE workspace_id = ? AND id = ?', [$ws, (int) $ref]) === null) {
                    throw $introuvable;
                }
                $lignes = DB::select(
                    'SELECT id AS cle, NULL::bigint AS contact_id, id AS company_id, false AS couverte FROM companies WHERE workspace_id = ? AND id = ? AND id > ? ORDER BY id LIMIT ?',
                    [$ws, (int) $ref, $apres, $taille],
                );
                break;
            default:
                throw $introuvable;
        }

        return array_values($lignes);
    }

    /**
     * Lignes d'une cible faite de personnes : la première ligne de l'entreprise porte ses `collegues`, les suivantes (même d'un autre lot) sont
     * `couverte`. Les personnes d'une entreprise sont réunies UNE fois par lot, jamais une fois par ligne : une très grande entreprise reste lisible.
     *
     * @param  literal-string  $table
     * @param  literal-string  $colonne
     * @param  literal-string  $actif  condition sur une ligne de `$table` (`%s` = son alias)
     * @param  literal-string  $couverte  ligne « entreprise seule » déjà couverte par une personne ; paramètres : cible, espace
     * @return list<\stdClass>
     */
    private static function parEntreprise(string $table, string $colonne, string $actif, string $couverte, string $ws, int $ref, int $apres, int $taille): array
    {
        return array_values(DB::select(
            "WITH lot AS MATERIALIZED (
                SELECT m.id AS cle, m.contact_id, m.company_id, c.company_id AS societe
                  FROM {$table} m LEFT JOIN contacts c ON c.id = m.contact_id AND c.workspace_id = m.workspace_id
                 WHERE m.workspace_id = ? AND m.{$colonne} = ? AND m.id > ?" . sprintf($actif, 'm') . "
                 ORDER BY m.id LIMIT ?
             ), societes AS MATERIALIZED (SELECT DISTINCT societe FROM lot WHERE societe IS NOT NULL
             ), g AS MATERIALIZED (
                SELECT s.societe, k.premiere, k.collegues FROM societes s CROSS JOIN LATERAL (
                    SELECT min(m3.id) AS premiere, array_agg(c3.id ORDER BY c3.id) AS collegues
                      FROM contacts c3 JOIN {$table} m3 ON m3.contact_id = c3.id AND m3.{$colonne} = ? AND m3.workspace_id = c3.workspace_id" . sprintf($actif, 'm3') . "
                     WHERE c3.workspace_id = ? AND c3.company_id = s.societe) k)
             SELECT lot.cle, lot.contact_id, lot.company_id, CASE WHEN g.premiere = lot.cle THEN g.collegues END AS collegues,
                    (COALESCE(g.premiere < lot.cle, false) OR ({$couverte})) AS couverte
               FROM lot LEFT JOIN g ON g.societe = lot.societe ORDER BY lot.cle",
            [$ws, $ref, $apres, $taille, $ref, $ws, $ref, $ws],
        ));
    }

    /**
     * @param  list<\stdClass>  $membres
     * @param  object{regle: ReglageDestinataires, listes: list<int>}|null  $reglage  réglage du segment
     * @param  array<string, int>  $compteurs  modifié en place
     * @param  array<int, int>  $effets  par élément de « Exclure aussi », modifié en place
     * @param  array<int, array<int, true>>  $touchees  entreprise => rangs des éléments comptés dans `$effets`, modifié en place
     * @param  array<string, list<int>>  $doublons  empreinte retenue => autres entreprises qui portent cette adresse, modifié en place
     * @param  list<array{string, int|null, int|null}>  $ecartes  [motif, entreprise, contact] de chaque membre écarté, modifié en place
     * @return list<Destinataire>
     */
    private function choisir(string $ws, ?string $campagneId, array $membres, array &$compteurs, array &$effets, array &$touchees, array &$doublons, array &$ecartes, ExclusionsLibres $exclusions, ?FiltreOrigine $filtre = null, ?FiltreOrigineContenu $contenu = null, bool $repliOuvert = false, ?object $reglage = null, ?string $sequenceId = null, bool $commeOuvert = false, ?DateTimeImmutable $depart = null): array
    {
        // Personnes cochées : celles des listes qu'exige le segment. Mode « nominatives » : jamais de repli sur une adresse générale.
        $regle = $reglage?->regle;
        $generiqueSeul = $regle?->mode === ReglageDestinataires::GENERIQUE; // aucune personne n'est écrite, ses refus valent toujours
        if ($regle !== null && ($regle->mode === ReglageDestinataires::NOMINATIVES || (! $generiqueSeul && $regle->personnesListees))) {
            $repliOuvert = false;
        }
        $filtre_personnes = $generiqueSeul ? null : $regle;
        $idsCibles = [];
        $idsEntreprises = [];
        foreach ($membres as $m) {
            if ($m->contact_id !== null) {
                if (! self::vrai($m->couverte)) {
                    array_push($idsCibles, ...self::personnes($m));
                }
            } elseif (! self::vrai($m->couverte) && $m->company_id !== null) {
                $idsEntreprises[] = (int) $m->company_id;
            }
        }
        $cibles = $this->lireCibles($ws, $idsCibles);
        $entreprises = $this->lireEntreprises($ws, $idsEntreprises);
        $cochees = [];
        if ($reglage !== null && $reglage->regle->personnesListees) {
            $societes = array_merge($idsEntreprises, array_map(static fn (\stdClass $c): int => (int) $c->o_id, array_values($cibles)));
            $cochees = ListesManuelles::personnesMembres($reglage->listes, array_values(array_unique($societes)));
        }
        $societes = array_values(array_unique(array_merge($idsEntreprises, array_map(static fn (\stdClass $c): int => (int) $c->o_id, array_values($cibles)))));
        $inscrites = self::inscritesALaSequence($ws, $sequenceId, $societes);
        $fiches = $repliOuvert ? $this->adressesGenerales($ws, $societes) : [];

        // Unités à juger : une par membre. `candidats` = contacts à qui l'on pourrait écrire (un seul pour un contact ciblé).
        $unites = [];
        foreach ($membres as $m) {
            if (self::vrai($m->couverte)) {
                $compteurs['entreprise_deja_couverte']++;
                $unites[] = null;
                $ecartes[] = ['entreprise_deja_couverte', $m->company_id === null ? null : (int) $m->company_id, $m->contact_id === null ? null : (int) $m->contact_id];

                continue;
            }
            $societe = $m->contact_id === null ? (int) $m->company_id : (int) ($cibles[(int) $m->contact_id]->o_id ?? 0);
            if (isset($inscrites[$societe])) {
                $compteurs['entreprise_deja_couverte']++;
                $compteurs['entreprises_deja_inscrites'] = ($compteurs['entreprises_deja_inscrites'] ?? 0) + 1; // sous-compte, hors de la somme
                $unites[] = null;
                $ecartes[] = ['entreprise_deja_couverte', $societe, $m->contact_id === null ? null : (int) $m->contact_id];
            } elseif ($m->contact_id !== null) {
                $unites[] = $this->uniteCiblee(array_map(static fn (int $id): ?\stdClass => $cibles[$id] ?? null, self::personnes($m)), $compteurs, $exclusions, $filtre_personnes, $cochees, $fiches[$societe] ?? null, $generiqueSeul);
            } else {
                $unites[] = $this->uniteEntreprise($entreprises[(int) $m->company_id] ?? null, $compteurs, $exclusions, $repliOuvert, $filtre_personnes, $cochees, $fiches[$societe] ?? null, $generiqueSeul);
            }
            $derniere = $unites[array_key_last($unites)];
            if (isset($derniere['motif_direct'])) {
                $ecartes[] = [(string) $derniere['motif_direct'], $societe === 0 ? null : $societe, $m->contact_id === null ? null : (int) $m->contact_id];
            }
        }

        // Filtre d'origine (seulement s'il y en a un) : UNE lecture ; une unité hors réseau est comptée puis sautée, sans lecture d'exclusion.
        $opposes = [];
        if ($filtre !== null || $contenu !== null) {
            $avant = $unites;
            $opposes = $this->appliquerFiltre($ws, $unites, $compteurs, $filtre, $contenu);
            foreach ($avant as $i => $u) {
                if ($u !== null && $unites[$i] === null) {
                    $ecartes[] = ['hors_reseau', (int) $u['entreprise_id'], null];
                }
            }
        }

        // Exclusions : UNE lecture chacune pour tout le lot ; une exception annule le lot (fermé en cas d'erreur).
        $quarantaine = $this->enQuarantaine($ws, $unites);
        $candidats = [];
        $sirens = [];
        $replis = []; // entreprise_id => candidat de repli (le même passe par les mêmes exclusions qu'un nommé)
        foreach ($unites as $u) {
            foreach ($u['candidats'] ?? [] as $c) {
                $candidats[$c['cle']] = $c;
            }
            if (isset($u['repli'])) {
                $candidats[$u['repli']['cle']] = $u['repli'];
                $replis[$u['entreprise_id']] = $u['repli']['email'];
            }
            if (isset($u['entreprise_id'], $u['siren'])) {
                $sirens[$u['entreprise_id']] = $u['siren'];
            }
        }
        $ex = ['quarantaine' => $quarantaine] + $this->lireExclusions($ws, $candidats, $sirens, $idsEntreprises, $replis, $sequenceId, $commeOuvert, $depart)
            + $this->lireSollicitations($ws, $campagneId, $sequenceId, $candidats);
        if ($commeOuvert) {
            $ex['entreprises_ouvert'] = true;
        }

        // Jugé en DERNIER, sur les seuls candidats qui seraient retenus : une lecture de la table des contacts pour tout le lot.
        $libres = [];
        foreach ($unites as $u) {
            foreach ($u['candidats'] ?? [] as $c) {
                if ($this->motifCandidat($c, $u, $ex, isset($opposes[$c['cle']])) === null) {
                    $libres[] = (int) $c['contact_id'];
                }
            }
            if (isset($u['repli']) && $u['repli']['contact_id'] !== null && $this->motifRepli($u['repli'], $u, $ex) === null) {
                $libres[] = (int) $u['repli']['contact_id'];
            }
        }
        $ex['ressemblent'] = $this->ressemblent($ws, $libres);

        $retenus = [];
        $vus = $ex['seq_ici']; // inscrites par un lot précédent de CETTE campagne : un doublon, comme dans un même lot
        foreach ($unites as $u) {
            if ($u === null || isset($u['motif_direct'])) {
                continue;
            }
            $possibles = []; // triés par contact_id : le premier est retenu, les suivants le remplacent si son adresse ne peut pas servir
            $motifs = [];
            $barrages = []; // motifs qui valent pour l'entreprise
            $actifs = []; // éléments de « Exclure aussi » qui écartent, seuls, une adresse de cette unité
            foreach ($u['candidats'] as $c) {
                $m = $this->motifCandidat($c, $u, $ex, isset($opposes[$c['cle']]));
                foreach ($m === 'saisies' ? $c['exclu'] : [] as $i) {
                    $actifs[(int) $i] = true;
                }
                if ($m === null) {
                    $possibles[] = $c;
                } else {
                    $motifs[] = $m;
                    if (in_array($m, self::VALENT_POUR_L_ENTREPRISE, true) && ! ($m === 'opposition' && isset($ex['adresse_seule'][$c['contact_id']]))
                        && ! isset($ex['personne_seule'][$m][$c['contact_id']])) {
                        $barrages[] = $m;
                    }
                }
            }
            if ($barrages !== []) {
                [$possibles, $motifs] = [[], $barrages];
            } elseif ($u['generique_seul'] ?? false) {
                $possibles = [];
            }
            // Toute personne joignable un jour doit être jugée AVANT elle par la préparation : écartée, filtrée ou non demandée, elle la ferme (le
            // départ s'arrêterait, et le message unique serait perdu). « Adresse générale seulement » n'y fait pas exception.
            $general = isset($u['repli']) && $barrages === [] && array_diff_key($u['vivantes'] ?? [], array_flip(array_column($possibles, 'cle'))) === [];
            $ecarter = static function (string $motif) use (&$ecartes, $u): void {
                $ecartes[] = [$motif, (int) $u['entreprise_id'], isset($u['candidats'][0]) ? (int) $u['candidats'][0]['contact_id'] : null];
            };
            if (($u['siren_oppose'] ?? false) || ($ex['entreprise_opposee'][$u['entreprise_id'] ?? 0] ?? false)) {
                $this->compter($compteurs, 'opposition');
                $ecarter('opposition');

                continue;
            }
            // V2-39 : entreprise à ne pas démarcher (liste reçue), quelle que soit l'adresse. Après l'opposition, avant la presse.
            if (isset($u['siren']) && isset($ex['ne_pas_demarcher'][trim((string) $u['siren'])])) {
                $this->compter($compteurs, 'ne_pas_demarcher');
                $ecarter('ne_pas_demarcher');

                continue;
            }
            if ($u['fiche_presse'] ?? false) {
                $this->compter($compteurs, 'presse');
                $ecarter('presse');

                continue;
            }
            foreach (array_keys($actifs) as $i) {
                $effets[$i]++;
                $touchees[(int) $u['entreprise_id']][$i] = true;
            }
            if ($general) { // dernier remplaçant : après la dernière personne possible
                $motifRepli = $this->motifRepli($u['repli'], $u, $ex);
                foreach ($motifRepli === 'saisies' ? $u['repli']['exclu'] : [] as $i) {
                    $effets[(int) $i]++;
                    $touchees[(int) $u['entreprise_id']][(int) $i] = true;
                }
                if ($motifRepli === null) {
                    $possibles[] = $u['repli'];
                } elseif ($u['candidats'] === [] || ($u['generique_seul'] ?? false)) {
                    $this->compter($compteurs, $motifRepli);
                    $ecarter($motifRepli);
                    self::noterRedevient($compteurs, $motifRepli, [$u['repli']], $ex);
                    if ($motifRepli === 'sans_contact') {
                        $compteurs['sans_contact_generique_disponible']++;
                    }

                    continue;
                }
            }
            $choisi = $possibles[0] ?? null;
            $repli = $choisi !== null && ($choisi['repli'] ?? false);
            if ($choisi === null) {
                if (($u['generique_seul'] ?? false) && $barrages === [] && isset($u['repli']) && ($u['vivantes'] ?? []) !== []) {
                    $this->compter($compteurs, self::PERSONNE_JOIGNABLE);
                    $ecarter(self::PERSONNE_JOIGNABLE);
                } elseif ($u['candidats'] === [] && ($u['fiche_client'] ?? false)) {
                    $this->compter($compteurs, self::CLIENT);
                    $ecarter(self::CLIENT);
                } elseif ($u['candidats'] === [] || $motifs === []) {
                    $this->compter($compteurs, 'sans_contact');
                    $ecarter('sans_contact');
                    if ($u['generique_disponible'] ?? false) {
                        $compteurs['sans_contact_generique_disponible']++;
                    }
                } else {
                    $motif = self::plusPrioritaire($motifs);
                    $this->compter($compteurs, $motif);
                    $ecarter($motif);
                    self::noterRedevient($compteurs, $motif, $u['candidats'], $ex);
                }

                continue;
            }
            $empreinte = ListeSuppression::empreinte($choisi['email']);
            if (isset($vus[$empreinte])) {
                $this->compter($compteurs, 'doublon');
                $ecarter('doublon');
                $doublons[$empreinte][] = (int) $choisi['entreprise_id']; // son adresse reçoit le message, par l'autre fiche

                continue;
            }
            $vus[$empreinte] = true;
            if ($repli) {
                $compteurs['retenus_repli_generique']++;
            }
            $retenus[] = new Destinataire('entreprises', $choisi['contact_id'], $choisi['entreprise_id'], null, $empreinte, $repli, array_map(
                static fn (array $c): Destinataire => new Destinataire('entreprises', $c['contact_id'], $c['entreprise_id'], null, ListeSuppression::empreinte($c['email']), $c['repli'] ?? false, [], $ex['informer_avant'][$c['cle']] ?? null),
                array_slice($possibles, 1),
            ), $ex['informer_avant'][$choisi['cle']] ?? null);
        }

        return $retenus;
    }

    /**
     * Applique le filtre : marque `hors_reseau` (compteur) toute unité non tranchée qui n'est pas « du réseau » (R1/R2), en la remplaçant
     * par `null` dans `$unites` (elle n'ira pas aux lectures d'exclusion). Rend les contacts rattachés à une personne opposée (O2).
     * Toute exception de lecture => `lectureOrigineImpossible` (aucun destinataire) ; jamais « du réseau » par défaut.
     *
     * @param  list<array<string, mixed>|null>  $unites  modifié en place
     * @param  array<string, int>  $compteurs  modifié en place
     * @return array<int, true>
     */
    private function appliquerFiltre(string $ws, array &$unites, array &$compteurs, ?FiltreOrigine $filtre, ?FiltreOrigineContenu $contenu = null): array
    {
        $entreprises = [];
        $contacts = [];
        foreach ($unites as $u) {
            if ($u === null || isset($u['motif_direct'])) {
                continue;
            }
            $entreprises[] = (int) $u['entreprise_id'];
            if ($u['ciblee']) {
                array_push($contacts, ...array_column($u['candidats'], 'contact_id'));
            }
        }
        if ($entreprises === []) {
            return [];
        }
        try {
            $ents = array_values(array_unique($entreprises));
            $cts = array_values(array_unique($contacts));
            // Réseau seul : chemin L2b-C inchangé. Avec mot / guide : UNE lecture « même entrée » (PO-A) ; hors origine demandée = `hors_reseau`.
            $reseau = $contenu === null
                ? RequetesOrigines::reseauxDesUnites($ws, $ents, $cts, $filtre->reseaux ?? [])
                : RequetesOrigines::unitesParOrigine($ws, $ents, $cts, $filtre?->reseaux, $contenu->mots, $contenu->guides);
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOrigineImpossible($e);
        } catch (\Throwable $e) {
            throw SelectionRefusee::lectureOrigineImpossible($e);
        }
        foreach ($unites as $i => $u) {
            if ($u === null || isset($u['motif_direct'])) {
                continue;
            }
            $dansReseau = isset($reseau['entreprises'][(int) $u['entreprise_id']]);
            if (! $dansReseau && $u['ciblee']) { // seules les personnes elles-mêmes du réseau restent candidates
                $u['candidats'] = array_values(array_filter($u['candidats'], static fn (array $c): bool => isset($reseau['contacts'][(int) $c['contact_id']])));
                $unites[$i] = $u;
                $dansReseau = $u['candidats'] !== [];
            }
            if (! $dansReseau) {
                $compteurs['hors_reseau']++;
                $unites[$i] = null;
            }
        }

        return $reseau['contacts_opposes'];
    }

    /**
     * Personnes d'UNE entreprise nommées dans la cible : les motifs de fiche et le réglage du segment écartent des personnes ;
     * s'il n'en reste aucune, l'unité prend le motif de la première.
     *
     * @param  list<\stdClass|null>  $personnes  triées par contact_id
     * @param  array<string, int>  $compteurs
     * @param  array<int, true>  $cochees
     * @param  array<string, mixed>|null  $fiche  `AdresseGeneraleFiche::juger`
     * @return array<string, mixed>
     */
    private function uniteCiblee(array $personnes, array &$compteurs, ExclusionsLibres $exclusions, ?ReglageDestinataires $regle, array $cochees, ?array $fiche = null, bool $generiqueSeul = false): array
    {
        $candidats = [];
        $generiques = []; // personnes visées à adresse générale : seconde source, pour « adresse générale seulement »
        $autres = false; // écartée pour autre chose que « sans adresse »
        $premier = null;
        foreach ($personnes as $c) {
            $motif = $c === null ? 'fiche_supprimee' : match (true) {
                self::vrai($c->c_supprime), self::vrai($c->o_supprimee) => 'fiche_supprimee',
                $c->o_id === null => 'sans_entreprise',
                trim((string) $c->email) === '' => 'sans_adresse',
                QualificationEmail::type((string) $c->email) === 'generique' => 'generique_cible',
                default => self::motifReglage($regle, $cochees, (int) $c->id, $c->role, $c->title),
            };
            if ($c !== null && $generiqueSeul && $motif === 'generique_cible' && RepliGenerique::admise((string) $c->email)) {
                $generiques[] = ['contact_id' => (int) $c->id, 'cle' => (int) $c->id, 'repli' => true, 'entreprise_id' => (int) $c->o_id, 'email' => (string) $c->email, 'siren' => $c->siren === null ? null : (string) $c->siren,
                    'exclu' => $exclusions->touches([$c->denomination, $c->enseigne], [$c->website, $c->domaine_general], (string) $c->email),
                    'presse' => self::vrai($c->contact_presse) || self::vrai($c->fiche_presse), 'client' => self::vrai($c->fiche_client), 'dementi' => self::vrai($c->dementi), 'jamais_lue' => self::vrai($c->jamais_lue)];
            }
            if ($c === null || $motif !== null) {
                $premier ??= (string) $motif;
                $autres = $autres || ($motif !== 'sans_adresse' && $motif !== 'generique_cible');

                continue;
            }
            $candidats[] = ['contact_id' => (int) $c->id, 'cle' => (int) $c->id, 'entreprise_id' => (int) $c->o_id, 'email' => (string) $c->email, 'siren' => $c->siren === null ? null : (string) $c->siren,
                'exclu' => $exclusions->touches([$c->denomination, $c->enseigne], [$c->website, $c->domaine_general], (string) $c->email),
                'presse' => self::vrai($c->contact_presse) || self::vrai($c->fiche_presse), 'client' => self::vrai($c->fiche_client), 'dementi' => self::vrai($c->dementi), 'jamais_lue' => self::vrai($c->jamais_lue)];
        }
        $entreprise = $candidats[0]['entreprise_id'] ?? (int) ($personnes[0]->o_id ?? 0);
        $general = self::adresseGenerale($entreprise, $fiche, $generiques, $candidats, $exclusions, $regle, $generiqueSeul);
        // Sans personne possible, la fiche n'a une chance que si les personnes visées sont sans adresse, ou à adresse générale.
        if ($candidats === [] && ($general['repli'] === null || ($autres && ! $generiqueSeul))) {
            $premier ??= 'fiche_supprimee';
            $compteurs[$premier]++;

            return ['motif_direct' => $premier];
        }

        return ['entreprise_id' => $entreprise, 'siren' => $candidats[0]['siren'] ?? $general['repli']['siren'] ?? null, 'ciblee' => true, 'siren_oppose' => false, 'candidats' => $candidats, 'generique_seul' => $generiqueSeul]
            + array_filter($general, static fn (mixed $v): bool => $v !== null);
    }

    /**
     * L'adresse générale qui pourrait servir de dernier remplaçant : celle de la fiche, sinon le contact à adresse générale retenu. Refusée si
     * une personne barre la fiche, si le filtre de fonction n'est rempli par personne, ou si une personne joignable un jour n'est pas jugée ici.
     *
     * @param  array<string, mixed>|null  $fiche  `AdresseGeneraleFiche::juger` (null : interrupteur éteint)
     * @param  list<array<string, mixed>>  $generiques
     * @param  list<array<string, mixed>>  $candidats
     * @return array{repli: array<string, mixed>|null, vivantes: array<int, int>|null}
     */
    private static function adresseGenerale(int $entreprise, ?array $fiche, array $generiques, array $candidats, ExclusionsLibres $exclusions, ?ReglageDestinataires $regle, bool $generiqueSeul): array
    {
        $aucune = ['repli' => null, 'vivantes' => null];
        if ($fiche === null || $fiche['barree'] || (! $generiqueSeul && $regle !== null && $candidats === [] && $regle->fonctions !== [])) {
            return $aucune;
        }
        if (! $generiqueSeul && array_diff($fiche['vivantes'], array_column($candidats, 'cle')) !== []) {
            return $aucune;
        }
        // Un contact à adresse générale que le départ refuserait ne la remplace pas.
        $generiques = array_values(array_filter($generiques, static fn (array $g): bool => ! in_array(QualificationEmail::normaliser($g['email']), $fiche['inenvoyables'], true)));
        $repli = $fiche['adresse'] !== null
            ? ['contact_id' => null, 'cle' => 'e' . $entreprise, 'entreprise_id' => $entreprise, 'email' => $fiche['adresse'], 'siren' => $fiche['siren'], 'presse' => $fiche['presse'],
                'client' => $fiche['client'], 'dementi' => false, 'jamais_lue' => false, 'exclu' => $exclusions->touches($fiche['noms'], $fiche['sites'], $fiche['adresse'])]
            : RepliGenerique::choisir($generiques);
        if ($repli !== null && array_diff($fiche['refusees'], [QualificationEmail::normaliser($repli['email'])]) !== []) {
            return $aucune; // une autre adresse générale de l'entreprise a refusé : celle-ci ne la contourne pas
        }

        return ['repli' => $repli === null ? null : ['repli' => true] + $repli, 'vivantes' => array_flip($fiche['vivantes'])];
    }

    /**
     * Le réglage du segment écarte-t-il cette personne ? La fonction est lue dans `role`, puis dans `title` si `role` est vide.
     *
     * @param  array<int, true>  $cochees
     */
    private static function motifReglage(?ReglageDestinataires $regle, array $cochees, int $contact, ?string $role, ?string $title): ?string
    {
        return match (true) {
            $regle === null => null,
            ! $regle->retientFonction(trim((string) $role) !== '' ? $role : $title) => 'fonction_non_retenue',
            $regle->personnesListees && ! isset($cochees[$contact]) => 'personne_non_cochee',
            default => null,
        };
    }

    /**
     * Réglage « à qui écrire » du segment et listes qu'il exige.
     *
     * @return object{regle: ReglageDestinataires, listes: list<int>}
     */
    private function reglage(string $ws, int $audience, bool $repliOuvert): object
    {
        $a = DB::selectOne('SELECT destinataires_mode, destinataires_fonctions, destinataires_personnes_listees, criteria FROM email_audiences WHERE workspace_id = ? AND id = ?', [$ws, $audience]);
        try {
            $regle = new ReglageDestinataires((string) $a->destinataires_mode, ReglageDestinataires::depuisTableauPg($a->destinataires_fonctions), self::vrai($a->destinataires_personnes_listees));
        } catch (\InvalidArgumentException $e) {
            throw SelectionRefusee::lectureOppositionImpossible($e);
        }
        if ($regle->mode === ReglageDestinataires::GENERIQUE && ! $repliOuvert) {
            throw SelectionRefusee::reglageGeneriqueSeul();
        }
        $criteres = json_decode((string) $a->criteria, true);

        return (object) ['regle' => $regle, 'listes' => AudienceBuilderService::listesCitees(is_array($criteres) ? $criteres : [])['exigees']];
    }

    /**
     * Entreprises déjà inscrites à la séquence de la campagne, tous statuts, fiches fusionnées comprises.
     *
     * @param  list<int>  $entreprises
     * @return array<int, true>
     */
    public static function inscritesALaSequence(string $ws, ?string $sequenceId, array $entreprises): array
    {
        if ($sequenceId === null || $entreprises === []) {
            return [];
        }
        $sortie = [];
        $familles = MemeEntreprise::parMembre($ws, array_values(array_unique($entreprises)));
        foreach (DB::select(
            'SELECT DISTINCT entreprise_id AS v FROM envoi_inscriptions WHERE workspace_id = ? AND sequence_id = ? AND entreprise_id = ANY(?::bigint[])',
            [$ws, $sequenceId, self::tableau(array_keys($familles))],
        ) as $r) {
            $sortie += array_fill_keys($familles[(int) $r->v], true);
        }

        return $sortie;
    }

    /** @return list<int> personnes de la cible dans l'entreprise de cette ligne (la sienne seule si elle n'a pas d'entreprise) */
    private static function personnes(\stdClass $m): array
    {
        $brut = trim((string) ($m->collegues ?? ''), '{}');

        return $brut === '' ? [(int) $m->contact_id] : array_map(intval(...), explode(',', $brut));
    }

    /**
     * Entreprise (E7) : candidats = contacts NOMINATIFS de la fiche. Un générique n'est que `repli`, dernier remplaçant
     * ({@see self::adresseGenerale}).
     *
     * @param  array<string, mixed>|null  $e
     * @param  array<string, int>  $compteurs
     * @param  array<int, true>  $cochees
     * @param  array<string, mixed>|null  $fiche  `AdresseGeneraleFiche::juger`
     * @return array<string, mixed>
     */
    private function uniteEntreprise(?array $e, array &$compteurs, ExclusionsLibres $exclusions, bool $repliOuvert, ?ReglageDestinataires $regle, array $cochees, ?array $fiche = null, bool $generiqueSeul = false): array
    {
        if ($e === null || $e['supprimee']) {
            $compteurs['fiche_supprimee']++;

            return ['motif_direct' => 'fiche_supprimee'];
        }
        $candidats = [];
        $generiques = [];
        $generique = $e['a_generique_fiche'];
        $ecartee = null; // première personne écartée par le réglage du segment
        foreach ($e['contacts'] as $k) {
            $candidat = ['contact_id' => $k['contact_id'], 'cle' => $k['contact_id'], 'entreprise_id' => $e['id'], 'email' => $k['email'], 'siren' => $e['siren'], 'presse' => $k['contact_presse'] || $e['fiche_presse'], 'client' => $e['fiche_client'], 'dementi' => $k['dementi'], 'jamais_lue' => $k['jamais_lue'],
                'exclu' => $exclusions->touches($e['noms'], $e['sites'], $k['email'])];
            if (QualificationEmail::type($k['email']) !== 'nominatif') {
                $generique = true;
                if ($repliOuvert && RepliGenerique::admise($k['email'])) { // `admise` exige déjà « générique » : jamais une adresse nominative
                    $generiques[] = $candidat;
                }

                continue;
            }
            $motif = self::motifReglage($regle, $cochees, $k['contact_id'], $k['role'], $k['title']);
            if ($motif !== null) {
                $ecartee ??= $motif;

                continue;
            }
            $candidats[] = $candidat;
        }
        if ($candidats === [] && $ecartee !== null) { // des personnes existent, aucune n'est demandée : ni repli, ni « sans contact »
            $compteurs[$ecartee]++;

            return ['motif_direct' => $ecartee];
        }
        // Les contacts à adresse générale ne servent que si la lecture n'est pas tronquée (on ne saurait pas qui d'autre existe).
        $general = $repliOuvert ? self::adresseGenerale($e['id'], $fiche, count($e['contacts']) < self::CONTACTS_PAR_ENTREPRISE ? $generiques : [], $candidats, $exclusions, $regle, $generiqueSeul) : ['repli' => null, 'vivantes' => null];

        return ['entreprise_id' => $e['id'], 'siren' => $e['siren'], 'ciblee' => false, 'fiche_presse' => $e['fiche_presse'], 'fiche_client' => $e['fiche_client'], 'candidats' => $candidats, 'generique_disponible' => $generique, 'generique_seul' => $generiqueSeul]
            + array_filter($general, static fn (mixed $v): bool => $v !== null);
    }

    /**
     * @param  list<int>  $entreprises
     * @return array<int, array<string, mixed>>
     */
    private function adressesGenerales(string $ws, array $entreprises): array
    {
        try {
            return AdresseGeneraleFiche::juger($ws, $entreprises, $this->originesSupposees === null ? [] : ($this->originesSupposees)($ws, $entreprises));
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible($e);
        } catch (\Throwable $e) {
            throw SelectionRefusee::lectureOppositionImpossible($e);
        }
    }

    /**
     * Quarantaine des adresses du lot, par la règle du départ : UNE lecture.
     *
     * @param  list<array<string, mixed>|null>  $unites
     * @return array<string, true> adresses normalisées
     */
    private function enQuarantaine(string $ws, array $unites): array
    {
        $adresses = [];
        foreach ($unites as $u) {
            foreach ([...($u['candidats'] ?? []), ...(isset($u['repli']) ? [$u['repli']] : [])] as $c) {
                $adresses[] = QualificationEmail::normaliser($c['email']);
            }
        }
        try {
            return (new LecteurFicheDb)->adressesEnQuarantaine($ws, array_values(array_unique($adresses)));
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible($e);
        } catch (\Throwable $e) {
            throw SelectionRefusee::lectureOppositionImpossible($e);
        }
    }

    /**
     * Premier motif de PRIORITE (sauf « doublon », traité à part) qui s'applique à ce candidat.
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $u
     * @param  array<string, mixed>  $ex
     * @param  bool  $personneOpposee  contact rattaché à une personne opposée (lecture des origines, chemin filtré seulement)
     */
    private function motifPrioritaire(array $c, array $u, array $ex, bool $personneOpposee = false): ?string
    {
        $id = $c['cle'];
        $formes = FormesAdresse::variantes($c['email']);
        $apporteur = isset($ex['apporteurs'][$c['email']]) || isset($ex['d_apporteurs'][$id]);
        $drapeaux = [
            // Un autre espace n'apprend pas qu'une personne est apporteur : compté avec les oppositions, sans rien écrire.
            'opposition' => $personneOpposee || ($ex['opposee']['c' . $id] ?? true) || ($apporteur && ! $ex['apporteurs_dicible']), // absent de la réponse : opposée
            'rgpd_en_cours' => array_intersect($formes, array_keys($ex['rgpd'])) !== [],
            'presse' => $c['presse'],
            self::CLIENT => $c['client'] || isset($ex['clientes'][$c['email']]),
            'client_console' => isset($ex['console'][QualificationEmail::normaliser($c['email'])]),
            EligibiliteAdresse::HORS_PROSPECTION => $apporteur && $ex['apporteurs_dicible'],
            'deja_en_sequence' => isset($ex['seq_ailleurs'][$c['entreprise_id']]) || isset($ex['seq_contacts'][$id]) || isset($ex['seq_empreintes'][ListeSuppression::empreinte($c['email'])]) || (! $u['ciblee'] && isset($ex['seq_entreprises'][$c['entreprise_id']])),
            self::DEJA_REPONDU => isset($ex['repondu_contacts'][$id]) || isset($ex['repondu_entreprises'][$c['entreprise_id']]) || isset($ex['repondu_empreintes'][ListeSuppression::empreinte($c['email'])]),
            ReglesSollicitation::DEJA_RECU_CAMPAGNE => self::sollicite($ex, $c, ReglesSollicitation::DEJA_RECU_CAMPAGNE),
            ReglesSollicitation::CAMPAGNE_EXCLUE => self::sollicite($ex, $c, ReglesSollicitation::CAMPAGNE_EXCLUE),
            ReglesSollicitation::SOLLICITEE_RECEMMENT => self::sollicite($ex, $c, ReglesSollicitation::SOLLICITEE_RECEMMENT),
            DementiPresentation::MOTIF => $c['dementi'],
        ];
        foreach (self::PRIORITE as $motif) {
            if ($motif !== 'doublon' && $drapeaux[$motif]) {
                return $motif;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $ex
     * @param  array<string, mixed>  $c
     */
    private static function sollicite(array $ex, array $c, string $motif): bool
    {
        return ($ex['sollicitations']['entreprises'][$c['entreprise_id']]['motif'] ?? null) === $motif
            || ($ex['sollicitations']['contacts'][$c['cle']]['motif'] ?? null) === $motif;
    }

    /**
     * La plus proche date (AAAAMMJJ, Paris) à laquelle une entreprise écartée `sollicitee_recemment` redevient possible : gardée avec les compteurs.
     *
     * @param  array<string, int>  $compteurs  modifié en place
     * @param  list<array<string, mixed>>  $candidats  les personnes de l'entreprise écartée
     * @param  array<string, mixed>  $ex
     */
    private static function noterRedevient(array &$compteurs, string $motif, array $candidats, array $ex): void
    {
        if ($motif !== ReglesSollicitation::SOLLICITEE_RECEMMENT) {
            return;
        }
        $dates = [];
        foreach ($candidats as $c) {
            if (self::sollicite($ex, $c, ReglesSollicitation::DEJA_RECU_CAMPAGNE)) {
                continue; // elle ne redeviendra jamais possible pour cette campagne
            }
            // L'entreprise ET la personne doivent être possibles : la plus tardive des deux dates.
            $attentes = array_filter([$ex['sollicitations']['entreprises'][$c['entreprise_id']]['possible_le'] ?? null, $ex['sollicitations']['contacts'][$c['cle']]['possible_le'] ?? null]);
            if ($attentes !== []) {
                $dates[] = max($attentes);
            }
        }
        if ($dates === []) {
            return;
        }
        $jour = (int) min($dates)->setTimezone(new \DateTimeZone(JoursOuvres::FUSEAU))->format('Ymd');
        $compteurs['redevient_possible_le'] = min($compteurs['redevient_possible_le'] ?? $jour, $jour);
    }

    /**
     * Motif d'exclusion d'un candidat de REPLI : mêmes exclusions qu'un nommé (PRIORITE, « Exclure aussi »), puis repli déjà fait un jour (tous statuts), ou adresse déjà
     * écrite ({@see AdresseGeneraleFiche::dejaEcrites}) = `deja_en_sequence`, puis adresse portée par plusieurs fiches (D10) = `sans_contact`. null = retenu.
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $u
     * @param  array<string, mixed>  $ex
     */
    private function motifRepli(array $c, array $u, array $ex): ?string
    {
        // L'entreprise entière compte (`ciblee` faux), et l'adresse générale est réservée aux entreprises ordinaires, jamais aux fiches étiquetées.
        return $this->motifPrioritaire($c, ['ciblee' => false] + $u, $ex)
            ?? (isset($ex['segmentees'][$c['entreprise_id']]) ? self::HORS_SEGMENT : null)
            ?? self::motifSegment($c, $ex)
            ?? ($c['exclu'] !== [] ? 'saisies' : null)
            ?? self::motifSite($c, $ex)
            ?? (($ex['repli_passe'][$c['entreprise_id']] ?? false) || isset($ex['ecrites'][ListeSuppression::empreinte($c['email'])]) ? 'deja_en_sequence' : null)
            ?? (isset($ex['partagees'][QualificationEmail::normaliser($c['email'])]) ? 'sans_contact' : null)
            ?? self::motifInformation($c, $ex)
            ?? self::motifRessemblance($c, $ex);
    }

    /**
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $u
     * @param  array<string, mixed>  $ex
     */
    private function motifCandidat(array $c, array $u, array $ex, bool $personneOpposee): ?string
    {
        return $this->motifPrioritaire($c, $u, $ex, $personneOpposee) ?? self::motifSegment($c, $ex) ?? ($c['exclu'] !== [] ? 'saisies' : null)
            ?? self::motifSite($c, $ex) ?? self::motifInformation($c, $ex) ?? self::motifRessemblance($c, $ex);
    }

    /**
     * Adresse en quarantaine (site deviné non vérifié), ou construite et jamais lue ({@see AdresseConstruite}) : refus définitif au départ,
     * donc écartée avant « information à donner ».
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $ex
     */
    private static function motifSite(array $c, array $ex): ?string
    {
        return match (true) {
            isset($ex['quarantaine'][QualificationEmail::normaliser($c['email'])]) => EligibiliteAdresse::SITE_NON_VERIFIE,
            $c['jamais_lue'] => EligibiliteAdresse::NON_VERIFIEE,
            default => null,
        };
    }

    /**
     * Doute d'identité avec une personne qui a refusé : compté à part, jamais comme une opposition.
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $ex
     */
    private static function motifRessemblance(array $c, array $ex): ?string
    {
        return isset($ex['ressemblent'][$c['cle']]) ? RessembleAUnRefus::MOTIF : null;
    }

    /**
     * @param  list<int>  $contacts
     * @return array<int, true>
     */
    private function ressemblent(string $ws, array $contacts): array
    {
        try {
            return $contacts === [] ? [] : RessembleAUnRefus::lire($ws, $contacts)->retenus($contacts);
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible($e);
        } catch (\Throwable $e) {
            throw SelectionRefusee::lectureOppositionImpossible($e);
        }
    }

    /**
     * Segment « entreprises », jugé APRÈS les motifs de PRIORITE. Une fiche étiquetée d'un segment connu n'est pas concernée.
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $ex
     */
    private static function motifSegment(array $c, array $ex): ?string
    {
        if (isset($ex['segmentees'][$c['entreprise_id']])) {
            return null;
        }
        if (! isset($ex['ordinaires'][$c['cle']])) {
            return self::HORS_SEGMENT;
        }

        return $ex['entreprises_ouvert'] ? null : self::SEGMENT_FERME;
    }

    /**
     * Jugé en DERNIER : ne change le motif d'aucune fiche déjà écartée, seulement de celles qui auraient été retenues.
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $ex
     */
    private static function motifInformation(array $c, array $ex): ?string
    {
        return isset($ex['a_informer'][$c['cle']]) ? self::INFORMATION_A_DONNER : null;
    }

    /** @param list<string> $motifs non vide */
    private static function plusPrioritaire(array $motifs): string
    {
        foreach ([...self::PRIORITE, RessembleAUnRefus::MOTIF, self::SEGMENT_FERME, self::INFORMATION_A_DONNER, EligibiliteAdresse::SITE_NON_VERIFIE, EligibiliteAdresse::NON_VERIFIEE] as $motif) {
            if (in_array($motif, $motifs, true)) {
                return $motif;
            }
        }

        return $motifs[0];
    }

    /** @param array<string, int> $compteurs */
    private function compter(array &$compteurs, string $motif): void
    {
        $compteurs[$motif]++;
    }

    /**
     * Contacts ciblés : UNE requête pour le lot.
     *
     * @param  list<int>  $ids
     * @return array<int, \stdClass>
     */
    private function lireCibles(string $ws, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $lignes = DB::select(
            'SELECT c.id, c.company_id, c.email::text AS email, c.role, c.title, (c.deleted_at IS NOT NULL) AS c_supprime,
                    o.id AS o_id, o.siren, o.denomination, o.enseigne, o.website, split_part(o.email_generic, \'@\', 2) AS domaine_general, (o.deleted_at IS NOT NULL) AS o_supprimee,
                    ' . GardePresse::estContactPresseSql('c') . ' AS contact_presse, NOT ' . GardePresse::conditionSql('o.id') . ' AS fiche_presse, ' . self::FICHE_CLIENT . ', ' . self::DEMENTI . ' AS dementi, ' . AdresseConstruite::jamaisLueSql('c') . ' AS jamais_lue
               FROM contacts c LEFT JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id
              WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[])',
            [$ws, self::tableau($ids)],
        );
        $par = [];
        foreach ($lignes as $l) {
            $par[(int) $l->id] = $l;
        }

        return $par;
    }

    /**
     * Entreprises du lot (règle E7) : UNE requête, au plus CONTACTS_PAR_ENTREPRISE contacts par fiche (index idx_contacts_company).
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function lireEntreprises(string $ws, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $lignes = DB::select(
            'SELECT o.id AS entreprise_id, o.siren, o.denomination, o.enseigne, o.website, split_part(o.email_generic, \'@\', 2) AS domaine_general, (o.deleted_at IS NOT NULL) AS o_supprimee,
                    NOT ' . GardePresse::conditionSql('o.id') . ' AS fiche_presse, ' . self::FICHE_CLIENT . ',
                    (o.email_generic IS NOT NULL AND btrim(o.email_generic) <> \'\') AS a_generique_fiche,
                    k.id AS contact_id, k.email, k.role, k.title, k.contact_presse, k.dementi, k.jamais_lue
               FROM companies o
               LEFT JOIN LATERAL (
                  SELECT c.id, c.email::text AS email, c.role, c.title, ' . GardePresse::estContactPresseSql('c') . ' AS contact_presse, ' . self::DEMENTI . ' AS dementi, ' . AdresseConstruite::jamaisLueSql('c') . ' AS jamais_lue
                    FROM contacts c
                   WHERE c.workspace_id = ? AND c.company_id = o.id AND c.deleted_at IS NULL
                     AND c.email IS NOT NULL AND btrim(c.email::text) <> \'\'
                   ORDER BY c.id LIMIT ' . self::CONTACTS_PAR_ENTREPRISE . ') k ON true
              WHERE o.workspace_id = ? AND o.id = ANY(?::bigint[])
              ORDER BY o.id, k.id',
            [$ws, $ws, self::tableau(array_values(array_unique($ids)))],
        );
        $par = [];
        foreach ($lignes as $l) {
            $id = (int) $l->entreprise_id;
            $par[$id] ??= ['id' => $id, 'siren' => $l->siren === null ? null : (string) $l->siren, 'supprimee' => self::vrai($l->o_supprimee), 'fiche_presse' => self::vrai($l->fiche_presse), 'fiche_client' => self::vrai($l->fiche_client),
                'a_generique_fiche' => self::vrai($l->a_generique_fiche), 'noms' => [$l->denomination, $l->enseigne], 'sites' => [$l->website, $l->domaine_general], 'contacts' => []];
            if ($l->contact_id !== null) {
                $par[$id]['contacts'][] = ['contact_id' => (int) $l->contact_id, 'email' => (string) $l->email, 'role' => $l->role, 'title' => $l->title, 'contact_presse' => self::vrai($l->contact_presse), 'dementi' => self::vrai($l->dementi), 'jamais_lue' => self::vrai($l->jamais_lue)];
            }
        }

        return $par;
    }

    /**
     * Les exclusions, chacune lue UNE fois. Toute exception => `SelectionRefusee` (aucun destinataire).
     *
     * @param  array<int, array<string, mixed>>  $candidats  contact_id => candidat
     * @param  array<int, string>  $sirens  entreprise_id => SIREN
     * @param  list<int>  $idsEntreprises
     * @param  array<int, string>  $replis  entreprise_id => adresse de repli (lectures supplémentaires seulement s'il y en a)
     * @param  string|null  $sequenceId  séquence de la campagne : ses propres inscriptions sont des doublons, pas « déjà dans une campagne »
     * @return array<string, mixed>
     */
    private function lireExclusions(string $ws, array $candidats, array $sirens, array $idsEntreprises, array $replis = [], ?string $sequenceId = null, bool $commeOuvert = false, ?DateTimeImmutable $depart = null): array
    {
        try {
            $lignes = [];
            foreach ($candidats as $id => $c) {
                $lignes['c' . $id] = ['email' => $c['email'], 'siren' => $c['siren']];
            }
            foreach ($sirens as $id => $siren) {
                $lignes['o' . $id] = ['email' => null, 'siren' => $siren];
            }
            $reponse = $lignes === [] ? [] : ($this->lecteurOpposition ?? fn (string $w, array $l): array => (new StatutOpposition)->pourLignes($w, $l))($ws, $lignes);
            $opposee = [];
            $entrepriseOpposee = [];
            foreach (array_keys($lignes) as $cle) {
                $opposee[$cle] = (bool) ($reponse[$cle]['opposee'] ?? true); // clé absente : opposée
            }
            foreach (array_keys($sirens) as $id) {
                $entrepriseOpposee[$id] = $opposee['o' . $id];
            }

            // Opposée pour son adresse seule (rebond, syntaxe) : lu seulement s'il y a des personnes opposées.
            $opposees = array_filter($lignes, static fn (array $l, string $cle): bool => $l['email'] !== null && isset($reponse[$cle]) && $opposee[$cle], ARRAY_FILTER_USE_BOTH);
            $adresseSeule = [];
            foreach ($opposees === [] ? [] : (new StatutOpposition)->pourLignes($ws, $opposees, sansRebondsDurs: true) as $cle => $r) {
                if (! $r['opposee']) {
                    $adresseSeule[substr((string) $cle, 1)] = true;
                }
            }

            $formes = [];
            $normalisees = [];
            $empreintes = [];
            foreach ($candidats as $c) {
                array_push($formes, ...FormesAdresse::variantes($c['email']));
                $normalisees[] = QualificationEmail::normaliser($c['email']);
                $empreintes[] = ListeSuppression::empreinte($c['email']);
            }
            $contacts = array_values(array_filter(array_keys($candidats), is_int(...))); // l'adresse générale d'une fiche n'a pas de contact
            $sansContact = array_filter($candidats, static fn (array $c): bool => $c['contact_id'] === null);

            $rgpd = [];
            if ($formes !== []) {
                foreach (DB::select(
                    "SELECT DISTINCT subject_email::text AS adresse FROM rgpd_requests WHERE workspace_id = ? AND status IN ('pending','processing') AND subject_email = ANY(?::citext[])",
                    [$ws, self::tableau(FormesAdresse::toutesCasses(array_unique($formes)))],
                ) as $r) {
                    $rgpd[mb_strtolower((string) $r->adresse)] = true;
                }
            }
            $console = $normalisees === [] ? [] : GardeConsoleClient::exclues($ws, $normalisees);
            $clientes = AdressesClientes::parmi($ws, array_values(array_unique(array_column($candidats, 'email'))));
            // Les replis génériques sont déjà dans `$candidats`.
            $apporteurs = GardeApporteurs::lire(array_values(array_unique(array_column($candidats, 'email'))));
            // V2-39 : entreprises à ne pas démarcher, par SIREN (candidats et fiches), UNE lecture pour le lot.
            $nePasDemarcher = NePasDemarcher::exclues($ws, array_merge(
                array_map(static fn (array $c): string => (string) ($c['siren'] ?? ''), array_values($candidats)),
                array_map(static fn (mixed $s): string => (string) $s, array_values($sirens)),
            ));

            $ordinaires = EntrepriseOrdinaire::parmi($ws, $contacts);
            foreach (array_keys(EntrepriseOrdinaire::parmiEntreprises($ws, array_column($sansContact, 'entreprise_id'))) as $id) {
                $ordinaires['e' . $id] = true;
            }
            $segmentees = [];
            if ($candidats !== []) {
                $etiquettes = array_map(Segments::tag(...), Segments::CONNUS);
                foreach (DB::select(
                    'SELECT DISTINCT ct.company_id AS v FROM company_tag ct JOIN tags t ON t.id = ct.tag_id
                      WHERE t.workspace_id = ? AND ct.company_id = ANY(?::bigint[]) AND lower(t.slug) = ANY(?::text[])',
                    [$ws, self::tableau(array_values(array_unique(array_column($candidats, 'entreprise_id')))), self::tableau($etiquettes)],
                ) as $r) {
                    $segmentees[(int) $r->v] = true;
                }
            }
            // Réglage lu seulement s'il y a une entreprise ordinaire à juger.
            $entreprisesOuvert = $ordinaires !== [] && ($commeOuvert || FonctionsEspace::ouverte($ws, 'segment.' . Segments::ENTREPRISES));
            // Entreprise d'un apporteur, par SIREN ou par domaine : les entreprises ordinaires seulement, jamais une fiche étiquetée. Type fermé : aucune ne part, rien à lire.
            $dApporteurs = $entreprisesOuvert ? GardeApporteurs::liees($ws, array_map(
                static fn (array $c): array => ['entreprise_id' => (int) $c['entreprise_id'], 'email' => (string) $c['email']],
                array_filter(array_intersect_key($candidats, $ordinaires), static fn (array $c): bool => ! isset($segmentees[$c['entreprise_id']])),
            )) : [];

            [$aInformer, $informerAvant] = $this->aInformer($ws, $candidats, $depart);

            $seqContacts = $this->inscrits('contact_id', $ws, $contacts, 'bigint');
            $seqEmpreintes = $this->inscrits('empreinte_adresse', $ws, $empreintes, 'text');
            $seqIci = $seqEmpreintes === [] || $sequenceId === null ? [] : $this->inscrits('empreinte_adresse', $ws, array_keys($seqEmpreintes), 'text', $sequenceId);
            $seqEmpreintes = array_diff_key($seqEmpreintes, $seqIci);
            $seqEntreprises = $this->inscrits('entreprise_id', $ws, array_values(array_unique(array_merge($idsEntreprises, array_keys($replis)))), 'bigint');
            [$reponduEntreprises, $reponduEmpreintes, $reponduContacts] = $this->dejaRepondu($ws, $contacts, array_values(array_unique(array_column($candidats, 'entreprise_id'))), array_values(array_unique($empreintes)));
            $replisPasses = [];
            $partagees = [];
            $ecrites = [];
            if ($replis !== []) {
                // Un seul repli par entreprise, À VIE : tous statuts, fiches fusionnées comprises.
                $familles = MemeEntreprise::parMembre($ws, array_keys($replis));
                foreach (DB::select('SELECT DISTINCT entreprise_id AS v FROM envoi_inscriptions WHERE workspace_id = ? AND repli_generique AND entreprise_id = ANY(?::bigint[])', [$ws, self::tableau(array_keys($familles))]) as $r) {
                    $replisPasses += array_fill_keys($familles[(int) $r->v], true);
                }
                // D10 : une adresse générale portée par plusieurs entreprises (cabinet, domiciliation) est exclue.
                $partagees = AdresseGeneraleFiche::partagees($ws, array_values($replis));
                $ecrites = AdresseGeneraleFiche::dejaEcrites($ws, array_values($replis));
            }
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible($e);
        } catch (\Throwable $e) {
            throw SelectionRefusee::lectureOppositionImpossible($e);
        }

        $dicible = ($apporteurs['connues'] !== [] || $apporteurs['incomplete'] || $dApporteurs !== []) && ApporteursDuDemandeur::lisibleDepuis($ws);
        if ($apporteurs['incomplete']) {
            throw SelectionRefusee::exclusionsIncompletes($dicible);
        }

        return ['apporteurs' => $apporteurs['connues'], 'd_apporteurs' => $dApporteurs, 'apporteurs_dicible' => $dicible, 'opposee' => $opposee, 'adresse_seule' => $adresseSeule, 'entreprise_opposee' => $entrepriseOpposee, 'rgpd' => $rgpd, 'console' => $console, 'clientes' => $clientes, 'ne_pas_demarcher' => $nePasDemarcher,
            'seq_contacts' => $seqContacts, 'seq_empreintes' => $seqEmpreintes, 'seq_ici' => $seqIci, 'seq_entreprises' => $seqEntreprises,
            'repondu_entreprises' => $reponduEntreprises, 'repondu_empreintes' => $reponduEmpreintes, 'repondu_contacts' => $reponduContacts,
            'repli_passe' => $replisPasses, 'partagees' => $partagees, 'ecrites' => $ecrites,
            'ordinaires' => $ordinaires, 'segmentees' => $segmentees, 'entreprises_ouvert' => $entreprisesOuvert, 'a_informer' => $aInformer, 'informer_avant' => $informerAvant];
    }

    /**
     * Famille de campagne et délai (`ReglesSollicitation`), et entreprises sollicitées en ce moment par une autre campagne. `personne_seule` : le
     * motif ne vient que de la personne, sa collègue peut prendre sa place.
     *
     * @param  array<int, array<string, mixed>>  $candidats  contact_id => candidat
     * @return array<string, mixed>
     */
    private function lireSollicitations(string $ws, ?string $campagneId, ?string $sequenceId, array $candidats): array
    {
        $entreprises = array_values(array_unique(array_map(intval(...), array_column($candidats, 'entreprise_id'))));
        try {
            $refus = app(ReglesSollicitation::class)->refus($ws, $campagneId, $entreprises, array_values(array_filter(array_keys($candidats), is_int(...))), DateTimeImmutable::createFromInterface(now()));
            $ailleurs = ReglesSollicitation::activesAilleurs($ws, $entreprises, $sequenceId);
        } catch (QueryException $e) {
            throw $e->getCode() === '57014' ? SelectionRefusee::lectureTropLongue() : SelectionRefusee::lectureOppositionImpossible($e);
        } catch (\Throwable $e) {
            throw SelectionRefusee::lectureOppositionImpossible($e);
        }
        $seules = [];
        foreach ($refus['contacts'] as $contact => $r) {
            if (($refus['entreprises'][$candidats[$contact]['entreprise_id']]['motif'] ?? null) !== $r['motif']) {
                $seules[$r['motif']][$contact] = true;
            }
        }

        return ['sollicitations' => $refus, 'seq_ailleurs' => $ailleurs, 'personne_seule' => $seules];
    }

    /**
     * Contacts que la porte refuserait au titre de l'art. 14 : mêmes faits que `LecteurFicheDb` (dates du CONTACT ; « transmis par
     * un tiers et jamais informé » sur toute fiche portant l'adresse) et mêmes calculs que `EnvoiAutorise`. Jugé à la date de DÉPART de la campagne :
     * les 15 jours peuvent être passés d'ici là. Une personne dans les temps aujourd'hui est toujours gardée : si ses 30 jours tombent avant son
     * départ, elle attendra d'être informée ; sa date limite sert à la faire partir en premier.
     *
     * @param  array<int, array<string, mixed>>  $candidats  contact_id => candidat
     * @return array{array<int|string, true>, array<int|string, DateTimeImmutable>} écartés, et date limite des personnes jamais informées
     */
    private function aInformer(string $ws, array $candidats, ?DateTimeImmutable $depart = null): array
    {
        if ($candidats === []) {
            return [[], []];
        }
        $adresses = array_map(static fn (array $c): string => QualificationEmail::normaliser($c['email']), $candidats);
        $tiers = [];
        foreach (DB::select(
            'SELECT DISTINCT c.email::text AS adresse FROM contacts c JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id
              WHERE c.workspace_id = ? AND c.deleted_at IS NULL AND c.first_info_at IS NULL AND ' . PorteursAdresse::SQL . ' AND ' . ProvenanceTiers::transmisSql('c'),
            [$ws, ...PorteursAdresse::liaisons($ws, array_unique($adresses))],
        ) as $r) {
            $tiers[mb_strtolower((string) $r->adresse)] = true;
        }
        $maintenant = DateTimeImmutable::createFromInterface(now());
        $date = static fn (mixed $v): ?DateTimeImmutable => $v === null ? null : new DateTimeImmutable((string) $v);
        $instants = $depart !== null && $depart > $maintenant ? [$maintenant, $depart->setTimezone($maintenant->getTimezone())] : [$maintenant];
        $ferme = static function (\Closure $aCetInstant) use ($instants): bool {
            foreach ($instants as $instant) {
                if (! $aCetInstant($instant)) {
                    return false;
                }
            }

            return true;
        };
        $recente = static fn (string $email, DateTimeImmutable $le): bool => app(EligibiliteInformation::class)->informationRecente($email, $le);
        $sortie = [];
        $limites = [];
        foreach ($candidats as $id => $c) { // sans contact : aucune date de fiche, seule une information récente à cette adresse fait attendre
            if ($c['contact_id'] === null && $ferme(static fn (DateTimeImmutable $le): bool => $recente($c['email'], $le))) {
                $sortie[$id] = true;
            }
        }
        foreach (DB::select('SELECT id, created_at, first_info_at FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[])', [$ws, self::tableau(array_values(array_filter(array_keys($candidats), is_int(...))))]) as $l) {
            $id = (int) $l->id;
            [$collectee, $informee, $parUnTiers] = [$date($l->created_at), $date($l->first_info_at), isset($tiers[mb_strtolower($adresses[$id])])];
            if ($ferme(static fn (DateTimeImmutable $le): bool => EnvoiAutorise::attenteArt14($collectee, $informee, $parUnTiers, $le) !== null || $recente($candidats[$id]['email'], $le))) {
                $sortie[$id] = true;
            } elseif ($informee === null && $collectee !== null) {
                $limites[$id] = EnvoiAutorise::informerAvant($collectee);
            }
        }

        return [$sortie, $limites];
    }

    /**
     * Ceux qui ont déjà répondu. Entreprise : la règle de `Sequenceur::entrepriseArretee` (inscription arrêtée pour réponse ou refus, ou trace de
     * l'événement). Adresse : une réponse reçue d'elle, même sur une autre fiche. Contact : le même, dont l'adresse et l'entreprise ont pu changer.
     * S'y ajoutent les réponses gardées sans trace d'inscription ({@see self::REPONSES_RETENUES}).
     *
     * @param  list<int>  $contacts
     * @param  list<int>  $entreprises
     * @param  list<string>  $empreintes
     * @return array{0: array<int|string, true>, 1: array<int|string, true>, 2: array<int|string, true>} entreprises, empreintes, contacts
     */
    private function dejaRepondu(string $ws, array $contacts, array $entreprises, array $empreintes): array
    {
        if ($contacts === [] && $entreprises === []) {
            return [[], [], []];
        }
        $propagent = self::tableau(Evenement::PROPAGENT_A_L_ENTREPRISE);
        $motifs = [Evenement::REPONSE, Evenement::OPPOSITION, Evenement::MOTIF_GARDE_OPPOSITION];
        $familles = MemeEntreprise::parMembre($ws, $entreprises); // fiches fusionnées : lues ensemble, rendues à la fiche demandée
        [$contacts, $entreprises, $empreintes] = [self::tableau($contacts), self::tableau(array_keys($familles)), self::tableau($empreintes)];
        $repondu = ['entreprise' => [], 'adresse' => [], 'contact' => []];
        $lectures = [
            ["SELECT 'entreprise' AS genre, entreprise_id::text AS v FROM envoi_inscriptions WHERE workspace_id = ? AND entreprise_id = ANY(?::bigint[]) AND statut = 'arretee' AND motif_arret = ANY(?::text[])
              UNION SELECT 'entreprise', entreprise_id::text FROM envoi_inscriptions_evenements WHERE workspace_id = ? AND entreprise_id = ANY(?::bigint[]) AND evenement = ANY(?::text[])",
                [$ws, $entreprises, self::tableau([...$motifs, Evenement::MOTIF_ENTREPRISE]), $ws, $entreprises, $propagent]],
            ["SELECT 'adresse' AS genre, empreinte_adresse::text AS v FROM envoi_inscriptions WHERE workspace_id = ? AND empreinte_adresse = ANY(?::bpchar[]) AND statut = 'arretee' AND motif_arret = ?
              UNION SELECT 'adresse', empreinte_adresse::text FROM envoi_inscriptions_evenements WHERE workspace_id = ? AND empreinte_adresse = ANY(?::bpchar[]) AND evenement = ?",
                [$ws, $empreintes, Evenement::REPONSE, $ws, $empreintes, Evenement::REPONSE]],
            ["SELECT 'contact' AS genre, i.contact_id::text AS v FROM envoi_inscriptions i WHERE i.workspace_id = ? AND i.contact_id = ANY(?::bigint[])
                AND ((i.statut = 'arretee' AND i.motif_arret = ANY(?::text[]))
                  OR EXISTS (SELECT 1 FROM envoi_inscriptions_evenements t WHERE t.workspace_id = i.workspace_id AND t.inscription_id = i.id AND t.evenement = ANY(?::text[])))",
                [$ws, $contacts, self::tableau($motifs), $propagent]],
            [self::REPONSES_RETENUES, [$empreintes, $ws, $entreprises, $ws, $contacts, $ws, $entreprises, $ws, $ws, $contacts, $ws, $entreprises, $ws]],
        ];
        foreach ($lectures as [$sql, $liaisons]) {
            foreach (DB::select($sql, $liaisons) as $r) {
                $v = trim((string) $r->v);
                foreach ($r->genre === 'entreprise' ? $familles[(int) $v] : [$v] as $cle) {
                    $repondu[$r->genre][$cle] = true; // clé numérique : redevient un entier
                }
            }
        }

        return [$repondu['entreprise'], $repondu['adresse'], $repondu['contact']];
    }

    /**
     * Inscriptions ACTIVES (d'une seule séquence si `$sequenceId`), une requête indexée par colonne (jamais un `OR`).
     *
     * @param  list<int|string>  $valeurs
     * @return array<int|string, true>
     */
    private function inscrits(string $colonne, string $ws, array $valeurs, string $type, ?string $sequenceId = null): array
    {
        if ($valeurs === []) {
            return [];
        }
        $sortie = [];
        foreach (DB::select("SELECT {$colonne} AS v FROM envoi_inscriptions WHERE workspace_id = ? AND statut = 'active' AND {$colonne} = ANY(?::{$type}[])" . ($sequenceId === null ? '' : ' AND sequence_id = ?::uuid'), [$ws, self::tableau($valeurs), ...($sequenceId === null ? [] : [$sequenceId])]) as $r) {
            $sortie[is_string($r->v) ? trim($r->v) : (int) $r->v] = true;
        }

        return $sortie;
    }

    /** @param list<int|string> $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (int|string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"', $valeurs)) . '}';
    }

    private static function vrai(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 1 || $v === '1';
    }
}
