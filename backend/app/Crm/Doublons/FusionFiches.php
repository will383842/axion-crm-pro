<?php

namespace App\Crm\Doublons;

use App\Crm\Campagnes\AdressePresseFiable;
use App\Crm\Campagnes\GardePresse;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\FichesProtegees;
use App\Crm\Ingest\OriginesDesChamps;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Pharmacies\TelephonesFiness;
use App\Crm\Presse\ClassementMedia;
use App\Crm\Presse\DoublonsPresse;
use App\Crm\Presse\SiteMedia;
use App\Crm\Propositions\ValeurOpposee;
use App\Crm\Taxonomy;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Services\Audit\AuditHashChain;
use App\Support\CodeErreurSql;
use App\Support\DelaiRequeteSql;
use App\Support\LinkedinSlug;
use App\Support\TotalListe;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * FUSIONNER DEUX FICHES, SANS RIEN PERDRE, ET POUVOIR L'ANNULER (chantier 5).
 *
 * RÈGLE DE WILL : aucun contact supprimé, aucune fiche supprimée en dur, tout
 * est réversible.
 *
 * Une fusion, dans UNE transaction courte (jamais plusieurs fusions dans la
 * même : le nombre de verrous reste celui d'une seule fusion) :
 *
 *  1. verrouille les deux fiches, la paire de la file, puis les contacts en
 *     cause — même ordre à l'annulation, identifiants croissants : deux
 *     opérations simultanées s'attendent, sans interblocage ;
 *  2. refuse — sans rien écrire — deux SIREN différents, une fiche à la
 *     corbeille, une paire déjà traitée, deux fédérations, un lien de réseau
 *     entre les deux, des homonymes aux coordonnées contradictoires, et, en
 *     mode automatique, une preuve qui n'est plus certaine sur les données du
 *     moment, ou qui ne désigne plus UNE seule fiche (`preuve_ambigue`) ; une
 *     fiche de presse ne passe en automatique que par le motif
 *     `presse_meme_titre`, re-jugé ici (`DoublonsPresse::paireStricte`) ;
 *  3. RATTACHE à la fiche gardée tout ce qui pointe vers la fiche absorbée —
 *     `REFERENCES` (clés étrangères) et `REFERENCES_SANS_CLE` (références
 *     polymorphes) ; la garde « GARDE DE COUVERTURE » de `DoublonsFusionTest`
 *     rougit si une table nouvelle pointe vers `companies` sans y être :
 *     personnes, étiquettes (protection comprise : la fiche gardée en HÉRITE),
 *     liens d'événements, ligne fédération et antennes, activités et
 *     démarches, historique métier (`business_events`), affaires, audiences,
 *     collectes, médias, journalistes, praticiens, personnes de la lettre,
 *     IDCC / OPCO (`companies_opco`, si la fiche gardée n'en a pas ; en
 *     conflit, une saisie de l'absorbée l'emporte sur une ligne `siro`) ;
 *  4. recopie sur la fiche gardée les coordonnées qu'elle n'a pas (adresse
 *     générique, téléphone, site, LinkedIn, date d'information art. 14) et
 *     les métadonnées de la presse (`CLES_METADONNEES` : site vérifié,
 *     classement, adresses de liste presse) ;
 *  5. met la fiche absorbée à la CORBEILLE (jamais `DELETE`) ;
 *  6. écrit le journal (`fusions_fiches`) : chaque identifiant déplacé, chaque
 *     colonne recopiée ; l'EMPREINTE SALÉE de chaque valeur recopiée est posée
 *     par la base dans `fusions_empreintes`, illisible par le rôle applicatif
 *     — et une entrée de la chaîne d'audit. `annuler()` rejoue ce journal à
 *     l'envers.
 *
 * ── Après la fusion, les ancres de la fiche absorbée mènent à la gardée ─────
 *
 * Un import qui cherche la fiche absorbée par son SIREN ou son identifiant de
 * source la trouve à la corbeille : `gardeDe()` suit alors le journal (fusion
 * non annulée, en chaîne s'il le faut) jusqu'à la fiche gardée. Choisi plutôt
 * qu'une table `company_identifiants` : aucune colonne ni reprise sur les
 * 4,3 M de fiches, une seule vérité (le journal), et l'annulation défait le
 * renvoi d'elle-même (`annulee_at`). Un lien d'événement posé par ce renvoi est
 * inscrit au journal (`noterRattachement`) : l'annulation le rend à la fiche
 * absorbée.
 *
 * ── Les personnes homonymes ─────────────────────────────────────────────────
 *
 * La clé d'une personne est (nom normalisé, fiche) : la même personne présente
 * sur les deux fiches ne peut pas être rattachée deux fois à la fiche gardée.
 * Celle de la fiche gardée reste la référence ; elle reçoit les coordonnées
 * qu'elle n'a pas (e-mail, téléphone, LinkedIn). Celle de la fiche absorbée
 * n'est PAS supprimée : elle reste sur la fiche absorbée (corbeille), et
 * l'annulation la rend visible à nouveau. Si les deux ont un e-mail ou un
 * téléphone DIFFÉRENTS, la fusion est refusée : à régler à la main.
 * La corbeille des personnes (`deleted_at`) compte : une personne supprimée
 * de la fiche absorbée ne transmet rien et ne bloque rien ; une personne
 * VIVANTE de la fiche absorbée dont l'homonyme de la fiche gardée est
 * supprimé refuse la fusion (elle disparaîtrait de la vue).
 *
 * Tout se fait dans le contexte de l'espace (`WorkspaceContext`, RLS) et
 * chaque requête filtre AUSSI `workspace_id`.
 */
final class FusionFiches
{
    public const MODE_AUTO = 'auto';

    public const MODE_MANUEL = 'manuel';

    /**
     * Toute colonne de la base qui désigne une fiche par une clé étrangère,
     * et que la fusion rattache. Lue par la garde de couverture.
     *
     * @var list<string>
     */
    public const REFERENCES = [
        'audience_members.company_id',
        // 2026-10-05 (O14) : IDCC et OPCO de la fiche.
        'companies_opco.company_id',
        'company_tag.company_id',
        'contacts.company_id',
        'deals.company_id',
        'event_organizers.company_id',
        'federations.company_id',
        'federations.parent_company_id',
        // 2026-10-25 : établissements FINESS d'une société (import des officines).
        'finess_etablissements.company_id',
        'health_practitioners.company_id',
        'journalists.company_id',
        // 2026-09-30 : une organisation cochée dans une liste manuelle.
        'listes_manuelles_membres.company_id',
        'media.company_id',
        'personnes.company_id',
        'scraper_runs.company_id',
    ];

    /**
     * Les références SANS clé étrangère (polymorphes) : colonne => condition
     * qui dit « cette ligne désigne une fiche ». Rattachées et annulées comme
     * les autres ; la garde de couverture balaye le code pour qu'aucune
     * nouvelle (`*_type = 'company'`) n'y échappe.
     *
     * @var array<string, string>
     */
    public const REFERENCES_SANS_CLE = [
        'activities.subject_id' => "subject_type = 'company'",
        'business_events.resource_id' => "resource_type = 'company'",
    ];

    /** Tables rattachées ligne par ligne, par leur identifiant, sans conflit possible. */
    private const TABLES_SIMPLES = ['deals', 'scraper_runs', 'finess_etablissements', 'health_practitioners', 'media', 'journalists', 'personnes'];

    /** Coordonnées de la fiche recopiées sur la fiche gardée QUAND ELLE NE LES A PAS. */
    public const CHAMPS_FICHE = ['email_generic', 'phone', 'website', 'linkedin_url', 'first_info_at'];

    /**
     * Métadonnées de la presse (`companies.metadata`) reportées sur la fiche
     * gardée (2026-10-01, doublons de la presse) :
     *  - `site_media` (site vérifié) et `classement_media` (classement par la
     *    page d'accueil) : recopiés ENTIERS quand la fiche gardée n'en a pas ;
     *  - `emails_liste_presse` (provenance « liste presse » des adresses de
     *    rédaction) : les adresses que la fiche gardée n'a pas y sont ajoutées.
     * Le journal ne garde AUCUNE valeur : la clé recopiée, ou les RANGS des
     * adresses ajoutées dans la liste de la fiche absorbée (qui reste
     * inchangée à la corbeille). L'annulation relit la fiche absorbée : elle
     * retire une valeur recopiée seulement si elle n'a pas bougé depuis.
     */
    public const CLES_METADONNEES = [SiteMedia::CLE, ClassementMedia::CLE, AdressePresseFiable::CLE_EMAILS_LISTE];

    /** Coordonnées d'une personne recopiées sur son homonyme de la fiche gardée. */
    private const CHAMPS_PERSONNE = ['email', 'email_status', 'phone', 'linkedin_url'];

    /**
     * `contacts.metadata` : les homonymes qu'une fusion lui a reconnus (identifiants, jamais une coordonnée). Posée des deux côtés à chaque fusion,
     * refus ou pas, et JAMAIS retirée : le refus de l'un, même tardif, ferme les numéros du groupe sur les fiches de tous, quel que soit l'ordre
     * des annulations ({@see ValeurOpposee::fichesRefusees()}). Elle ne marque personne.
     */
    public const CLE_HOMONYMES = 'homonymes_fusion';

    /** `companies.metadata` : les contacts qu'une annulation n'a pas pu rendre à cette fiche (repartis plus haut) : leur refus y compte toujours. */
    public const CLE_NON_RENDUS = 'contacts_non_rendus';

    /**
     * `contacts.metadata` : la date (UTC) du dernier refus reçu par cette personne sous une autre adresse que la sienne d'aujourd'hui : son homonyme l'a reçu
     * ({@see self::suivreLesRefus()}), ou elle-même avant une correction. Les anciennes marques n'ont qu'un jour.
     */
    public const CLE_REFUS_ADRESSE = 'refus_adresse_suivi_le';

    /** `contacts.metadata` : la date (UTC) du dernier refus déjà inscrit à son adresse quand on l'a saisie : il ne dit rien d'elle. */
    public const CLE_REFUS_DEJA_LA = 'refus_deja_la_a_la_saisie';

    /** Les contacts d'une fiche absorbée et leurs homonymes de la gardée. Valeurs : gardée, espace, absorbée. */
    private const HOMONYMES_SQL = "FROM contacts ct_abs
             JOIN contacts ct_gar
               ON ct_gar.workspace_id = ct_abs.workspace_id
              AND ct_gar.normalized_hash = encode(digest(normalize_name(coalesce(ct_abs.first_name, '') || '_' || ct_abs.last_name) || '_' || CAST(? AS BIGINT)::TEXT, 'sha256'), 'hex')
             WHERE ct_abs.workspace_id = ? AND ct_abs.company_id = ?";

    /** Bornes de `ancresAbsorbees` : niveaux de chaîne, fiches absorbées. */
    public const ANCRES_NIVEAUX_MAX = 16;

    public const ANCRES_FICHES_MAX = 200;

    /** Verrous tenus au plus, mesurés juste avant la validation de chaque fusion. */
    public int $verrousMax = 0;

    public int $verrousTxMax = 0;

    /** @var array<string, true>|null */
    private ?array $sourcesCollecte = null;

    public function __construct(private readonly AuditHashChain $audit) {}

    /**
     * La même condition que `FichesProtegees::conditionSql` : « cette fiche
     * n'est ni absorbée ni gardée par une fusion en cours ». Posée dans les
     * purges (fiches et personnes) : la fiche gardée porte les personnes
     * rattachées, les purger rendrait l'annulation impossible. Alias INTERNES
     * réservés (`fu_fa`, `fu_fg`).
     */
    public static function conditionSql(string $colonneId = 'companies.id'): string
    {
        return 'NOT EXISTS (SELECT 1 FROM fusions_fiches fu_fa'
            . " WHERE fu_fa.absorbee_id = {$colonneId} AND fu_fa.annulee_at IS NULL)"
            . ' AND NOT EXISTS (SELECT 1 FROM fusions_fiches fu_fg'
            . " WHERE fu_fg.garde_id = {$colonneId} AND fu_fg.annulee_at IS NULL)";
    }

    /**
     * La fiche vers laquelle une fiche absorbée a été fusionnée (en suivant
     * les fusions en chaîne), ou null si elle n'est absorbée par aucune fusion
     * en cours. Servie par `idx_fusions_fiches_absorbee`.
     *
     * `fusions` : TOUTES les fusions de la chaîne (A→B puis B→C : les deux),
     * dans l'ordre. Un lien posé sur la fiche d'arrivée est inscrit au journal
     * de chacune : annulées dans l'ordre inverse, elles le ramènent pas à pas
     * jusqu'à la fiche d'origine.
     *
     * @return array{garde: int, fusions: list<int>}|null
     */
    public static function gardeDe(string $ws, int $companyId): ?array
    {
        $courant = $companyId;
        $fusions = [];
        for ($pas = 0; $pas < 16; $pas++) {
            $ligne = DB::selectOne(
                'SELECT id, garde_id FROM fusions_fiches WHERE absorbee_id = ? AND annulee_at IS NULL AND workspace_id = ? ORDER BY id DESC LIMIT 1',
                [$courant, $ws],
            );
            if (! $ligne instanceof stdClass) {
                break;
            }
            $courant = (int) $ligne->garde_id;
            $fusions[] = (int) $ligne->id;
        }

        return $fusions === [] ? null : ['garde' => $courant, 'fusions' => $fusions];
    }

    /**
     * `gardeDe` pour plusieurs fiches à la fois, une requête par niveau de fusion : même lien suivi, même limite de 16. Au-delà, la fiche
     * rendue n'est pas la dernière : `$tronquee` passe à vrai.
     *
     * @param  list<int>  $fiches
     *
     * @param-out bool $tronquee
     *
     * @return array<int, int> fiche => fiche gardée (elle-même sans fusion en cours)
     */
    public static function gardesDe(string $ws, array $fiches, ?bool &$tronquee = null): array
    {
        $tronquee = false;
        if ($fiches === []) {
            return [];
        }
        $gardes = array_combine($fiches, $fiches);
        for ($pas = 0; $pas <= self::ANCRES_NIVEAUX_MAX; $pas++) {
            $liens = array_column(DB::select(
                'SELECT DISTINCT ON (absorbee_id) absorbee_id, garde_id FROM fusions_fiches
                  WHERE absorbee_id = ANY(?::bigint[]) AND annulee_at IS NULL AND workspace_id = ? ORDER BY absorbee_id, id DESC',
                ['{' . implode(',', array_unique($gardes)) . '}', $ws],
            ), 'garde_id', 'absorbee_id');
            if ($liens === []) {
                break;
            }
            if ($pas === self::ANCRES_NIVEAUX_MAX) {
                $tronquee = true; // il restait un niveau à remonter
                break;
            }
            $gardes = array_map(static fn (int $g): int => (int) ($liens[$g] ?? $g), $gardes);
        }

        return $gardes;
    }

    /**
     * La personne a-t-elle été RETIRÉE (supprimée, effacée art. 17) sous l'UNE
     * de ces ancres ? Après un renvoi de fusion, l'import doit interroger le
     * registre `contacts_retires` avec l'ancre du fichier ET celle de la fiche
     * gardée : la personne effacée sur la gardée y est inscrite sous l'ancre
     * de la gardée (veto RGPD de la relecture #260).
     *
     * @param  list<array{siren: ?string, pays: ?string, foreign_id: ?string}>  $ancres
     */
    public static function personneRetiree(string $ws, array $ancres, ?string $prenom, ?string $nom): bool
    {
        if ($nom === null) {
            return false;
        }
        foreach ($ancres as $a) {
            if ($a['siren'] !== null) {
                $ligne = DB::selectOne('SELECT contacts_retires_contient(?::uuid, ?, ?, ?) AS e', [$ws, $a['siren'], $prenom, $nom]);
            } elseif ($a['foreign_id'] !== null && $a['pays'] !== null) {
                $ligne = DB::selectOne('SELECT contacts_retires_contient_ancre(?::uuid, ?, ?, ?, ?) AS e', [$ws, $a['pays'], $a['foreign_id'], $prenom, $nom]);
            } else {
                continue;
            }
            if ((bool) ($ligne->e ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Les ancres des fiches ABSORBÉES dans cette fiche (fusions non annulées,
     * en chaîne : A→B puis B→C donne A et B pour C). Une personne retirée de
     * A avant la fusion est inscrite au registre sous l'ancre de A : un import
     * par l'ancre de la fiche gardée doit la voir aussi (réserve C, #260).
     * Servie par `idx_fusions_fiches_garde` ; bornée à 16 niveaux et 200 fiches
     * absorbées. Borne ATTEINTE (il restait des fiches à voir) : `$tronquee`
     * passe à vrai et un avertissement part au journal — identifiants
     * seulement, aucune donnée personnelle —, car les ancres au-delà ne sont
     * pas interrogées : une personne retirée d'une fiche hors borne pourrait
     * revenir. L'appelant le compte dans son bilan.
     *
     * @param-out bool $tronquee
     *
     * @return list<array{siren: ?string, pays: ?string, foreign_id: ?string}>
     */
    public static function ancresAbsorbees(string $ws, int $companyId, ?bool &$tronquee = null): array
    {
        $tronquee = false;
        $vues = [$companyId => true];
        $aVoir = [$companyId];
        $ancres = [];
        for ($pas = 0; $aVoir !== []; $pas++) {
            $lignes = DB::select(
                'SELECT absorbee_id FROM fusions_fiches WHERE garde_id = ANY(?::bigint[]) AND annulee_at IS NULL AND workspace_id = ?',
                ['{' . implode(',', $aVoir) . '}', $ws],
            );
            $aVoir = [];
            foreach ($lignes as $l) {
                $id = (int) $l->absorbee_id;
                if (isset($vues[$id])) {
                    continue;
                }
                // Une fiche NON VUE au-delà d'une borne : la borne a coupé
                // quelque chose (pas seulement « atteinte »).
                if ($pas >= self::ANCRES_NIVEAUX_MAX || count($ancres) >= self::ANCRES_FICHES_MAX) {
                    $tronquee = true;
                    $aVoir = [];
                    break;
                }
                $vues[$id] = true;
                $aVoir[] = $id;
                $ancres[] = self::ancreDe($ws, $id);
            }
        }
        if ($tronquee) {
            Log::warning('crm.doublons.ancres_absorbees_tronquees', [
                'workspace_id' => $ws,
                'company_id' => $companyId,
                'fiches_vues' => count($ancres),
                'niveaux_max' => self::ANCRES_NIVEAUX_MAX,
                'fiches_max' => self::ANCRES_FICHES_MAX,
            ]);
        }

        return $ancres;
    }

    /**
     * L'ancre (SIREN, sinon pays + identifiant) d'une fiche, pour le registre.
     *
     * @return array{siren: ?string, pays: ?string, foreign_id: ?string}
     */
    public static function ancreDe(string $ws, int $companyId): array
    {
        $f = DB::table('companies')->where('workspace_id', $ws)->where('id', $companyId)
            ->first(['siren', 'country_code', 'foreign_id', 'deleted_at']);

        return [
            'siren' => $f === null ? null : self::texte($f->siren),
            'pays' => $f === null ? null : self::texte($f->country_code),
            'foreign_id' => $f === null ? null : self::texte($f->foreign_id),
        ];
    }

    /**
     * Un lien posé APRÈS la fusion sur la fiche gardée, en suivant l'ancre de
     * la fiche absorbée : inscrit au journal de la fusion, pour que
     * l'annulation le rende à la fiche absorbée.
     */
    public static function noterRattachement(string $ws, int $fusionId, string $table, int $cle): void
    {
        if (! in_array($table, ['event_organizers'], true)) {
            throw new InvalidArgumentException("Rattachement non journalisable : {$table}");
        }
        $n = DB::update(
            "UPDATE fusions_fiches
                SET journal = jsonb_set(journal, ARRAY['deplacements', ?::text],
                                        COALESCE(journal->'deplacements'->(?::text), '[]'::jsonb) || to_jsonb(?::bigint))
              WHERE workspace_id = ? AND id = ? AND annulee_at IS NULL",
            [$table, $table, $cle, $ws, $fusionId],
        );
        // La fusion a été annulée entre le renvoi et l'écriture : le lien ne
        // serait plus défait par personne. La ligne d'import est refusée (et
        // son point de sauvegarde annulé), jamais écrite à moitié.
        if ($n !== 1) {
            throw new InvalidArgumentException('renvoi_de_fusion_perdu');
        }
    }

    /**
     * @return int l'identifiant de la fusion (0 à blanc)
     *
     * @throws RefusFusion
     */
    public function fusionner(
        string $workspaceId,
        int $gardeId,
        int $absorbeeId,
        string $motif,
        string $mode,
        ?int $flagId = null,
        ?string $userId = null,
        string $operateur = '?',
        bool $aBlanc = false,
    ): int {
        if ($gardeId === $absorbeeId) {
            throw new RefusFusion('meme_fiche');
        }

        try {
            $id = DB::transaction(function () use ($workspaceId, $gardeId, $absorbeeId, $motif, $mode, $flagId, $userId, $operateur, $aBlanc): int {
                $id = $this->ecrire($workspaceId, $gardeId, $absorbeeId, $motif, $mode, $flagId, $userId, $operateur);
                $this->mesurerVerrous();
                if ($aBlanc) {
                    throw new FusionABlanc($id);
                }

                return $id;
            });
        } catch (FusionABlanc) {
            return 0;
        } catch (QueryException|DeadlockException $e) {
            // Un déclencheur (boucle de réseau, espace incohérent) ou une clé a
            // refusé : la transaction est annulée en entier. Seul le code
            // d'état part : le message SQL peut citer des valeurs.
            throw self::refusDeLaBase($e);
        }

        TotalListe::oublier($workspaceId);

        return $id;
    }

    /**
     * Les dernières fusions que {@see self::annuler()} accepterait et qui rendraient tout, la plus récente d'abord : fiche absorbée telle que
     * la fusion l'a laissée, fiche gardée hors corbeille (fusionnée à son tour, la fusion suivante s'annule d'abord), aucun refus depuis.
     *
     * @return list<array{id: int, garde: ?string, absorbee: ?string, faite_le: string}>
     */
    public static function annulables(string $workspaceId, int $limite): array
    {
        $lignes = DB::select(
            'SELECT ff.id, ff.created_at, ff.absorbee_supprimee_le, fg.denomination AS garde, fa.denomination AS absorbee, fg.siren AS siren_garde, fa.siren AS siren_absorbee
               FROM fusions_fiches ff
               JOIN companies fg ON fg.id = ff.garde_id AND fg.workspace_id = ff.workspace_id AND fg.deleted_at IS NULL
               JOIN companies fa ON fa.id = ff.absorbee_id AND fa.workspace_id = ff.workspace_id AND fa.deleted_at = ff.absorbee_supprimee_le
              WHERE ff.workspace_id = ? AND ff.annulee_at IS NULL ORDER BY ff.id DESC LIMIT ?',
            [$workspaceId, $limite],
        );
        $annulables = [];
        foreach ($lignes as $l) {
            if ($l instanceof stdClass && ! self::opposeeDepuis($workspaceId, $l->siren_garde, $l->siren_absorbee, (string) $l->absorbee_supprimee_le)) {
                $annulables[] = ['id' => (int) $l->id, 'garde' => self::texte($l->garde), 'absorbee' => self::texte($l->absorbee), 'faite_le' => Carbon::parse((string) $l->created_at)->toIso8601String()];
            }
        }

        return $annulables;
    }

    /** L'organisation gardée a-t-elle refusé tout contact depuis la fusion, par un SIREN que l'absorbée n'a pas ? Rendue, celle-ci serait rouverte. `$depuis` : l'heure de la base. */
    private static function opposeeDepuis(string $ws, mixed $sirenGarde, mixed $sirenAbsorbee, string $depuis): bool
    {
        $siren = self::texte($sirenGarde);

        if ($siren === null || $siren === self::texte($sirenAbsorbee)) {
            return false;
        }
        try {
            return DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)
                ->where('portee', 'organisation')->where('empreinte', RegistreOppositionManuel::empreinte($siren))
                ->whereRaw('cree_le > CAST(? AS timestamptz)', [$depuis])->exists();
        } catch (QueryException $e) {
            throw self::refusDeLaBase($e, 'oppositions_illisibles');
        }
    }

    /**
     * Rejoue le journal d'une fusion à l'envers.
     *
     * @return array<string, int> ce qui a été remis en place, et ce qui ne l'a pas été (déplacé depuis)
     *
     * @throws RefusFusion
     */
    public function annuler(string $workspaceId, int $fusionId, string $operateur = '?', bool $aBlanc = false, ?string $userId = null): array
    {
        try {
            $bilan = DB::transaction(function () use ($workspaceId, $fusionId, $operateur, $aBlanc, $userId): array {
                $bilan = $this->defaire($workspaceId, $fusionId, $operateur, $userId);
                $this->mesurerVerrous();
                if ($aBlanc) {
                    throw new FusionABlanc(0, $bilan);
                }

                return $bilan;
            });
        } catch (FusionABlanc $blanc) {
            return $blanc->bilan;
        } catch (QueryException|DeadlockException $e) {
            throw self::refusDeLaBase($e);
        }

        TotalListe::oublier($workspaceId);

        return $bilan;
    }

    /** Interblocage, sérialisation, verrou non obtenu : recommencer suffit. `$sinon` : le motif des autres erreurs. */
    private static function refusDeLaBase(RuntimeException $e, string $sinon = 'erreur_base'): RefusFusion
    {
        $code = CodeErreurSql::de($e);

        return new RefusFusion(match ($code) {
            '40P01', '40001', '55P03' => 'concurrence',
            DelaiRequeteSql::SQLSTATE_ANNULEE => 'delai_depasse',
            default => $sinon,
        }, $code === null ? null : 'SQLSTATE ' . $code);
    }

    // ── La fusion ───────────────────────────────────────────────────────────

    private function ecrire(string $ws, int $gardeId, int $absorbeeId, string $motif, string $mode, ?int $flagId, ?string $userId, string $operateur): int
    {
        $fiches = $this->verrouillerFiches($ws, $gardeId, $absorbeeId);
        $garde = $fiches[$gardeId] ?? null;
        $absorbee = $fiches[$absorbeeId] ?? null;
        if ($garde === null || $absorbee === null) {
            throw new RefusFusion('fiche_introuvable');
        }
        if ($garde->deleted_at !== null || $absorbee->deleted_at !== null) {
            throw new RefusFusion('fiche_a_la_corbeille');
        }
        if (! Rapprochement::pairePossible(self::texte($garde->siren), self::texte($absorbee->siren))) {
            throw new RefusFusion('sirens_differents');
        }
        if ($flagId !== null) {
            $this->verrouillerPaire($ws, $flagId, $gardeId, $absorbeeId);
        }
        if ($mode === self::MODE_AUTO && $motif === Rapprochement::PRESSE_MEME_TITRE) {
            // Doublons de la presse (`crm:presse:doublons`) : le SEUL chemin
            // automatique d'une fiche de presse — le cas strict, RE-JUGÉ ici
            // sur les données du moment, les deux fiches verrouillées (aucun
            // SIREN, même type, départements et adresses compatibles, aucune
            // relation saisie à la main).
            // Une paire qu'un humain tient ou a tranchée — dans la file (en
            // attente, « pas des doublons ») ou dont une fusion a été annulée —
            // ne repart JAMAIS d'office (relecture A09 de #276).
            if ($flagId !== null || $this->paireConnueDUnHumain($ws, $gardeId, $absorbeeId)) {
                throw new RefusFusion('presse_decision_humaine');
            }
            if (! DoublonsPresse::paireStricte($ws, $gardeId, $absorbeeId)) {
                throw new RefusFusion('presse_pas_stricte');
            }
        } else {
            // Harmonisation de la presse (relecture de #264) : une fiche de
            // presse n'est JAMAIS fusionnée sans un humain, hors cas strict.
            if ($mode === self::MODE_AUTO && ($this->estFichePresse($ws, $gardeId) || $this->estFichePresse($ws, $absorbeeId))) {
                throw new RefusFusion('presse_verification_humaine');
            }
            if ($mode === self::MODE_AUTO && ! Rapprochement::preuveCertaine(
                $motif,
                self::pourPreuve($garde),
                self::pourPreuve($absorbee),
                $this->vientDUneCollecte(self::texte($absorbee->discovery_source)),
            )) {
                throw new RefusFusion('preuve_insuffisante');
            }
            if ($mode === self::MODE_AUTO && $this->autreCandidatCertain($ws, $motif, $gardeId, $absorbee)) {
                throw new RefusFusion('preuve_ambigue');
            }
        }
        $this->refuserLiensDeReseau($ws, $gardeId, $absorbeeId);
        $this->verrouillerContacts($ws, 'SELECT id FROM contacts WHERE workspace_id = ? AND company_id = ? UNION ALL SELECT ct_gar.id ' . self::HOMONYMES_SQL, [$ws, $absorbeeId, $gardeId, $ws, $absorbeeId]);
        $jumeaux = $this->jumeaux($ws, $gardeId, $absorbeeId);

        $etaitProtegee = $this->estProtegee($ws, $absorbeeId);

        // ── Rattacher ───────────────────────────────────────────────────────
        $deplacements = [];
        $idsJumeaux = array_map(static fn (array $j): int => $j['absorbee_contact'], $jumeaux);
        $deplacements['contacts'] = $this->ids(DB::select(
            'UPDATE contacts SET company_id = ? WHERE workspace_id = ? AND company_id = ?'
            . ($idsJumeaux === [] ? '' : ' AND NOT (id = ANY(?::bigint[]))')
            . ' RETURNING id',
            array_merge([$gardeId, $ws, $absorbeeId], $idsJumeaux === [] ? [] : [self::tableau($idsJumeaux)]),
        ), 'id');
        // Après le rattachement (un numéro refusé par une personne rattachée compte) et les liens entre homonymes, avant la première recopie.
        self::lierHomonymes($ws, $jumeaux);
        $permis = $this->permis($ws, $garde, $absorbee, $jumeaux);
        $jumeauxPermis = array_map(static fn (array $j): array => ['champs' => self::sansOpposes($j['champs'], $permis)] + $j, $jumeaux);
        $jumeauxJournal = $this->completerJumeaux($ws, $jumeauxPermis);

        $deplacements['company_tag'] = $this->ids(DB::select(
            'UPDATE company_tag ct_abs SET company_id = ?
             WHERE ct_abs.workspace_id = ? AND ct_abs.company_id = ?
               AND NOT EXISTS (SELECT 1 FROM company_tag ct_gar WHERE ct_gar.company_id = ? AND ct_gar.tag_id = ct_abs.tag_id)
             RETURNING ct_abs.tag_id',
            [$gardeId, $ws, $absorbeeId, $gardeId],
        ), 'tag_id');

        $deplacements['event_organizers'] = $this->ids(DB::select(
            'UPDATE event_organizers eo_abs SET company_id = ?
             WHERE eo_abs.workspace_id = ? AND eo_abs.company_id = ?
               AND NOT EXISTS (SELECT 1 FROM event_organizers eo_gar WHERE eo_gar.company_id = ? AND eo_gar.event_id = eo_abs.event_id)
             RETURNING eo_abs.event_id',
            [$gardeId, $ws, $absorbeeId, $gardeId],
        ), 'event_id');

        $deplacements['audience_members'] = $this->ids(DB::select(
            'UPDATE audience_members am_abs SET company_id = ?
             WHERE am_abs.workspace_id = ? AND am_abs.company_id = ?
               AND NOT EXISTS (SELECT 1 FROM audience_members am_gar WHERE am_gar.company_id = ?
                               AND am_gar.audience_id = am_abs.audience_id
                               AND am_gar.contact_id IS NOT DISTINCT FROM am_abs.contact_id)
             RETURNING am_abs.id',
            [$gardeId, $ws, $absorbeeId, $gardeId],
        ), 'id');

        // Listes manuelles (2026-09-30) : l'organisation cochée dans une liste
        // le reste sous la fiche gardée. Si la fiche gardée y a déjà une
        // ligne, la ligne de l'absorbée reste où elle est (à la corbeille avec
        // elle) ; et si cette ligne de la fiche gardée était RETIRÉE alors que
        // l'absorbée est ACTIVE, elle est d'abord réactivée — sinon
        // l'appartenance cochée à la main serait perdue en silence (relecture
        // A09 de #266). Les PERSONNES cochées suivent `contacts.company_id`,
        // déjà rattaché plus haut ; les homonymes (qui restent sur la fiche
        // absorbée) reportent leurs appartenances sur leur jumeau, plus bas.
        $deplacements['listes_manuelles_reactivees'] = $this->reactiverAppartenances(
            $ws,
            'company_id',
            [['absorbee' => $absorbeeId, 'garde' => $gardeId]],
        );
        $deplacements['listes_manuelles_membres'] = $this->ids(DB::select(
            'UPDATE listes_manuelles_membres lmm_abs SET company_id = ?
             WHERE lmm_abs.workspace_id = ? AND lmm_abs.company_id = ?
               AND NOT EXISTS (SELECT 1 FROM listes_manuelles_membres lmm_gar WHERE lmm_gar.company_id = ?
                               AND lmm_gar.liste_id = lmm_abs.liste_id)
             RETURNING lmm_abs.id',
            [$gardeId, $ws, $absorbeeId, $gardeId],
        ), 'id');

        // Les homonymes VIVANTS de la fiche absorbée restent sur elle (à la
        // corbeille) : leurs appartenances passent à leur jumeau de la fiche
        // gardée — réactivées si le jumeau avait été retiré, déplacées s'il
        // n'avait aucune ligne dans la liste.
        $pairesPersonnes = [];
        foreach ($jumeaux as $j) {
            $pairesPersonnes[] = ['absorbee' => $j['absorbee_contact'], 'garde' => $j['garde_contact']];
        }
        $deplacements['listes_manuelles_reactivees'] = array_merge(
            $deplacements['listes_manuelles_reactivees'],
            $this->reactiverAppartenances($ws, 'contact_id', $pairesPersonnes),
        );
        $deplacements['listes_manuelles_personnes'] = $this->reporterPersonnes($ws, $pairesPersonnes);

        // IDCC / OPCO (O14) : une ligne par fiche. Celle de l'absorbée passe à
        // la fiche gardée si la gardée n'en a pas ; sinon elle reste sur
        // l'absorbée (à la corbeille avec elle) — jamais supprimée — et le
        // conflit est noté au journal (`companies_opco_restees`). Une ligne
        // déplacée garde son `siret` (celui de l'absorbée) : une ligne `siro`
        // est réalignée sur le SIRET de la gardée au passage suivant de la
        // table SIRO, une ligne `saisie` le garde jusqu'à sa correction.
        $deplacements['companies_opco'] = [];
        $deplacements['companies_opco_restees'] = [];
        $deplacements['companies_opco_echanges'] = [];
        $opco = [];
        foreach (DB::select(
            'SELECT id, company_id, source FROM companies_opco WHERE workspace_id = ? AND company_id IN (?, ?) ORDER BY id FOR UPDATE',
            [$ws, $gardeId, $absorbeeId],
        ) as $l) {
            if ($l instanceof stdClass) {
                $opco[(int) $l->company_id] = $l;
            }
        }
        if (isset($opco[$absorbeeId]) && ! isset($opco[$gardeId])) {
            $deplacements['companies_opco'] = $this->ids(DB::select(
                'UPDATE companies_opco co_abs SET company_id = ?, updated_at = now()
                 WHERE co_abs.workspace_id = ? AND co_abs.company_id = ?
                   AND NOT EXISTS (SELECT 1 FROM companies_opco co_gar WHERE co_gar.workspace_id = co_abs.workspace_id AND co_gar.company_id = ?)
                 RETURNING co_abs.id',
                [$gardeId, $ws, $absorbeeId, $gardeId],
            ), 'id');
        } elseif (isset($opco[$absorbeeId], $opco[$gardeId])) {
            $idGarde = (int) $opco[$gardeId]->id;
            $idAbsorbee = (int) $opco[$absorbeeId]->id;
            $deplacements['companies_opco_restees'] = [$idAbsorbee];
            // Priorité saisie > siro : une saisie de l'absorbée ne reste pas
            // invisible à la corbeille derrière une ligne `siro` de la gardée
            // (que la commande réécrirait). Les deux lignes ÉCHANGENT leur
            // contenu : la contrainte UNIQUE (workspace_id, company_id) n'est
            // pas différable (arbitre du ON CONFLICT de l'enrichissement), un
            // échange de `company_id` la heurterait. Chaque id reste sur sa
            // fiche ; l'annulation refait l'échange si aucune des deux lignes
            // n'a bougé depuis (`updated_at`).
            if ($opco[$gardeId]->source === 'siro' && $opco[$absorbeeId]->source === 'saisie') {
                $echange = DB::select(
                    'UPDATE companies_opco co SET siret = autre.siret, idcc = autre.idcc, opco = autre.opco,
                            opco_gestion = autre.opco_gestion, source = autre.source, releve_le = autre.releve_le, updated_at = now()
                       FROM companies_opco autre
                      WHERE co.workspace_id = ? AND autre.workspace_id = co.workspace_id
                        AND co.id IN (?, ?) AND autre.id IN (?, ?) AND autre.id <> co.id
                  RETURNING co.updated_at::text AS le',
                    [$ws, $idGarde, $idAbsorbee, $idGarde, $idAbsorbee],
                );
                if (count($echange) === 2 && $echange[0] instanceof stdClass) {
                    $deplacements['companies_opco_echanges'] = [[
                        'garde' => $idGarde, 'absorbee' => $idAbsorbee, 'le' => (string) $echange[0]->le,
                    ]];
                }
            }
        }

        foreach (self::TABLES_SIMPLES as $table) {
            $deplacements[$table] = $this->ids(DB::select(
                "UPDATE {$table} SET company_id = ? WHERE workspace_id = ? AND company_id = ? RETURNING id",
                [$gardeId, $ws, $absorbeeId],
            ), 'id');
        }

        // La ligne « fédération » (clé primaire = la fiche) suit la fiche
        // absorbée quand la fiche gardée n'en a pas (deux fédérations : refusé
        // plus haut). Puis ses antennes désignent la fiche gardée.
        $deplacements['federations'] = DB::update(
            'UPDATE federations SET company_id = ? WHERE workspace_id = ? AND company_id = ?',
            [$gardeId, $ws, $absorbeeId],
        ) > 0;
        $deplacements['federations_antennes'] = $this->ids(DB::select(
            'UPDATE federations SET parent_company_id = ? WHERE workspace_id = ? AND parent_company_id = ? RETURNING company_id',
            [$gardeId, $ws, $absorbeeId],
        ), 'company_id');

        $deplacements['activities'] = $this->ids(DB::select(
            "UPDATE activities SET subject_id = ? WHERE workspace_id = ? AND subject_type = 'company' AND subject_id = ? RETURNING id",
            [$gardeId, $ws, $absorbeeId],
        ), 'id');
        // `resource_id` est du texte (VARCHAR) : l'identifiant s'y écrit en clair.
        $deplacements['business_events'] = $this->ids(DB::select(
            "UPDATE business_events SET resource_id = ? WHERE workspace_id = ? AND resource_type = 'company' AND resource_id = ? RETURNING id",
            [(string) $gardeId, $ws, (string) $absorbeeId],
        ), 'id');

        // ── Recopier les coordonnées manquantes ─────────────────────────────
        // Le journal ne garde que la valeur d'avant (VIDE par construction :
        // NULL ou '') et l'EMPREINTE SALÉE de la valeur recopiée, relue sur la
        // colonne écrite — jamais la valeur.
        $valeurs = [];
        $avants = [];
        foreach (self::CHAMPS_FICHE as $col) {
            $avant = $garde->{$col};
            $apres = $absorbee->{$col};
            if (self::vide($avant) && ! self::vide($apres)) {
                $valeurs[$col] = $apres;
                $avants[$col] = $avant === null ? null : '';
            }
        }
        $candidats = $valeurs;
        $valeurs = self::sansOpposes($valeurs, $permis);
        $champs = [];
        if ($valeurs !== []) {
            $sets = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($valeurs)));
            DB::update(
                "UPDATE companies SET {$sets} WHERE workspace_id = ? AND id = ?",
                array_merge(array_values($valeurs), [$ws, $gardeId]),
            );
            // Les empreintes sont posées par la base après l'insertion du journal
            // (`doublons_journaliser`, dans `fusions_empreintes`) : le rôle
            // applicatif n'en calcule ni n'en lit aucune.
            foreach (array_keys($valeurs) as $col) {
                $champs[$col] = ['avant' => $avants[$col] ?? null] + self::reporterMarques($ws, $gardeId, $col, $garde, $absorbee);
            }
        }

        // ── Reporter les métadonnées de la presse ───────────────────────────
        $metaEcartees = 0;
        $metadonnees = $this->reporterMetadonnees($ws, $gardeId, $absorbeeId, $garde->metadata, $absorbee->metadata, $permis, $metaEcartees);

        // ── La corbeille, jamais plus loin ──────────────────────────────────
        $corbeille = DB::selectOne(
            'UPDATE companies SET deleted_at = now() WHERE workspace_id = ? AND id = ? AND deleted_at IS NULL RETURNING deleted_at',
            [$ws, $absorbeeId],
        );
        if (! $corbeille instanceof stdClass) {
            throw new RefusFusion('fiche_a_la_corbeille');
        }
        RecalculCible::fiches([$gardeId, $absorbeeId], $ws); // l'absorbée pour ses adresses, que d'autres fiches peuvent porter

        if ($etaitProtegee && ! $this->estProtegee($ws, $gardeId)) {
            throw new RefusFusion('protection_perdue');
        }

        $fusionId = (int) DB::table('fusions_fiches')->insertGetId([
            'workspace_id' => $ws,
            'flag_id' => $flagId,
            'garde_id' => $gardeId,
            'absorbee_id' => $absorbeeId,
            'motif' => $motif,
            'mode' => $mode,
            'journal' => json_encode([
                'deplacements' => $deplacements,
                'champs' => $champs,
                'jumeaux' => $jumeauxJournal,
            ] + ($metadonnees === [] ? [] : ['metadonnees' => $metadonnees]), JSON_THROW_ON_ERROR),
            'absorbee_supprimee_le' => $corbeille->deleted_at,
            'fait_par' => $userId,
            'operateur' => $operateur,
            'created_at' => now(),
        ]);

        DB::select('SELECT public.doublons_journaliser(?::uuid, ?)', [$ws, $fusionId]);

        if ($flagId !== null) {
            DB::update(
                "UPDATE duplicate_flags SET reviewed_at = now(), reviewed_by = ?, resolution = 'merge' WHERE workspace_id = ? AND id = ?",
                [$userId, $ws, $flagId],
            );
        }

        $this->auditer($ws, $userId, $operateur, 'FUSION_FICHES', [
            'fusion' => $fusionId, 'garde' => $gardeId, 'absorbee' => $absorbeeId, 'motif' => $motif, 'mode' => $mode,
            'deplacements' => $deplacements, 'champs' => array_keys($champs), 'jumeaux' => count($jumeauxJournal),
            'metadonnees' => array_keys($metadonnees), 'non_recopies_opposition' => [
                'champs' => array_keys(array_diff_key($candidats, $valeurs)),
                'homonymes' => self::coordonnees($jumeaux) - self::coordonnees($jumeauxPermis),
                'metadonnees' => $metaEcartees,
            ],
        ], "fusion {$fusionId} : fiche {$absorbeeId} dans {$gardeId}");

        return $fusionId;
    }

    /**
     * Ce qui peut être recopié sur la fiche gardée, lu UNE fois pour toutes les recopies (fiche, métadonnées de presse, homonymes).
     * Sans SIREN sur la gardée, celui de l'absorbée compte : c'est la même organisation.
     *
     * @param  list<array{absorbee_contact: int, garde_contact: int, champs: array<string, mixed>}>  $jumeaux
     * @return array{opposee: bool, adresses: list<string>, numeros: list<string>, profils: list<string>}
     */
    private function permis(string $ws, stdClass $garde, stdClass $absorbee, array $jumeaux): array
    {
        $champs = array_column($jumeaux, 'champs');
        $liste = self::objetJson($absorbee->metadata)[AdressePresseFiable::CLE_EMAILS_LISTE] ?? [];
        $adresses = [$absorbee->email_generic, ...array_column($champs, 'email'), ...(is_array($liste) ? array_values($liste) : [])];
        $numeros = [$absorbee->phone, ...array_column($champs, 'phone')];
        $textes = static fn (array $v): array => array_values(array_unique(array_filter($v, static fn (mixed $x): bool => is_string($x) && ! self::vide($x))));
        try {
            $permis = GardeCoordonnees::filtrer($ws, $textes($adresses), $textes($numeros), self::texte($garde->siren) ?? self::texte($absorbee->siren), self::texte($garde->email_generic), (int) $garde->id);
            if (! $permis['opposee']) {
                // Un homonyme RESTE sur la fiche absorbée, son refus aussi (marque seule, rien au registre : un standard). Fusions en chaîne :
                // il peut être resté plus haut, et la marque portée par son jumeau n'a pas de numéro. On écarte le NUMÉRO, sans marquer personne.
                // La gardée et ce qu'elle a absorbé viennent d'être lus par `filtrer`.
                $refuses = ValeurOpposee::refusesParContacts($ws, [(int) $absorbee->id], $permis['numeros']);
                $permis['numeros'] = array_values(array_diff($permis['numeros'], $refuses));
            }
            // Un profil illisible n'est pas une opposition : seuls les profils reconnus sont demandés.
            $profils = array_values(array_filter($textes(array_column($champs, 'linkedin_url')), static fn (string $p): bool => LinkedinSlug::normalize($p) !== null));

            return $permis + ['profils' => array_map('strval', array_keys(array_filter((new StatutOpposition)->profilsOpposes($ws, $profils))))];
        } catch (RuntimeException $e) { // `OppositionsIllisibles` et les erreurs PDO en sont : jamais de fusion sans cette lecture, mais le vrai motif
            throw self::refusDeLaBase($e, 'oppositions_illisibles');
        }
    }

    /**
     * Les homonymes au journal des fusions en cours qui touchent ces fiches, de proche en proche, au-dessous comme au-dessus.
     * `OFFSET 0` impose une recherche par fiche dans l'index, jamais la lecture de toutes les fusions en cours.
     *
     * @param  list<int>  $fiches
     * @return list<array{absorbee_contact: int, garde_contact: int}>
     */
    private static function jumeauxEnCours(string $ws, array $fiches): array
    {
        return array_map(static fn (stdClass $l): array => ['absorbee_contact' => (int) $l->absorbe, 'garde_contact' => (int) $l->garde], array_values(DB::select(
            "WITH RECURSIVE ch(fiche) AS (SELECT unnest(?::bigint[])
                UNION SELECT v.fiche FROM ch CROSS JOIN LATERAL (
                    SELECT absorbee_id AS fiche FROM fusions_fiches WHERE garde_id = ch.fiche AND workspace_id = ? AND annulee_at IS NULL
                    UNION ALL SELECT garde_id FROM fusions_fiches WHERE absorbee_id = ch.fiche AND workspace_id = ? AND annulee_at IS NULL OFFSET 0) v)
             SELECT j ->> 'absorbee_contact' AS absorbe, j ->> 'garde_contact' AS garde
               FROM ch CROSS JOIN LATERAL (SELECT journal FROM fusions_fiches WHERE garde_id = ch.fiche AND workspace_id = ? AND annulee_at IS NULL OFFSET 0) ff
              CROSS JOIN LATERAL jsonb_array_elements(ff.journal -> 'jumeaux') j",
            [self::tableau($fiches), $ws, $ws, $ws],
        )));
    }

    /**
     * Relie les homonymes d'une fusion ({@see self::CLE_HOMONYMES}), déjà verrouillés. Rejouable : un lien déjà là n'est pas réécrit.
     *
     * @param  list<array{absorbee_contact: int, garde_contact: int, ...}>  $jumeaux
     */
    private static function lierHomonymes(string $ws, array $jumeaux): void
    {
        $absorbes = array_column($jumeaux, 'absorbee_contact');
        $gardes = array_column($jumeaux, 'garde_contact');
        if ($absorbes === []) {
            return;
        }
        $de = self::tableau([...$absorbes, ...$gardes]);
        $cle = self::CLE_HOMONYMES;
        DB::update(
            "UPDATE contacts SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END
                    || jsonb_build_object('{$cle}', COALESCE(metadata -> '{$cle}', '[]'::jsonb) || l.ajout)
               FROM (SELECT de, jsonb_agg(DISTINCT vers) AS ajout FROM unnest(?::bigint[], ?::bigint[]) AS u(de, vers) GROUP BY de) l
              WHERE workspace_id = ? AND id = l.de AND NOT COALESCE(metadata -> '{$cle}' @> l.ajout, false)",
            [$de, self::tableau([...$gardes, ...$absorbes]), $ws],
        );
    }

    /**
     * Après avoir rendu les contacts : ceux qui sont repartis plus haut (une fusion suivante, pas encore annulée) sont retenus par la fiche.
     *
     * @param  list<int>  $contacts  déplacés par la fusion
     */
    private static function retenirNonRendus(string $ws, int $absorbeeId, array $contacts): void
    {
        if ($contacts === []) {
            return; // rien à retenir ; et jamais de recherche sur un tableau vide, voir `verrouillerFiches`
        }
        $cle = self::CLE_NON_RENDUS;
        DB::update(
            "UPDATE companies SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END
                    || jsonb_build_object('{$cle}', COALESCE(metadata -> '{$cle}', '[]'::jsonb) || p.ids)
               FROM (SELECT jsonb_agg(c.id) AS ids FROM contacts c WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[]) AND c.company_id IS DISTINCT FROM ?) p
              WHERE workspace_id = ? AND id = ? AND p.ids IS NOT NULL",
            [$ws, self::tableau($contacts), $absorbeeId, $ws, $absorbeeId],
        );
    }

    /**
     * Coordonnées à recopier sur les homonymes (le statut d'une adresse n'en est pas une).
     *
     * @param  list<array{absorbee_contact: int, garde_contact: int, champs: array<string, mixed>}>  $jumeaux
     */
    private static function coordonnees(array $jumeaux): int
    {
        return array_sum(array_map(static fn (array $j): int => count(array_diff_key($j['champs'], ['email_status' => true, 'email_pattern' => true])), $jumeaux));
    }

    /**
     * Les champs sans leurs coordonnées opposées : elles restent sur la fiche absorbée. `first_info_at` n'est pas une coordonnée.
     *
     * @param  array<string, mixed>  $champs  d'une fiche ou d'une personne
     * @param  array{opposee: bool, adresses: list<string>, numeros: list<string>, profils: list<string>}  $permis
     * @return array<string, mixed>
     */
    private static function sansOpposes(array $champs, array $permis): array
    {
        if ($permis['opposee']) {
            return array_intersect_key($champs, ['first_info_at' => true]);
        }
        if (isset($champs['linkedin_url']) && in_array($champs['linkedin_url'], $permis['profils'], true)) {
            unset($champs['linkedin_url']);
        }
        foreach (['email_generic' => 'adresses', 'email' => 'adresses', 'phone' => 'numeros'] as $champ => $permises) {
            if (isset($champs[$champ]) && ! in_array($champs[$champ], $permis[$permises], true)) {
                unset($champs[$champ]);
                if ($champ === 'email') {
                    unset($champs['email_status'], $champs['email_pattern']); // jamais un statut sans son adresse
                }
            }
        }

        return $champs;
    }

    /**
     * @param  list<int>  $contacts  leurs fiches du moment sont prises aussi
     * @return array<int, stdClass> identifiant => fiche
     */
    private function verrouillerFiches(string $ws, int $a, int $b, array $contacts = []): array
    {
        $cols = implode(', ', array_merge(
            ['id', 'siren', 'country_code', 'foreign_id', 'denomination_normalized', 'postcode', 'website', 'discovery_source', 'deleted_at', 'metadata', 'field_origins', 'field_origins_at'],
            array_diff(self::CHAMPS_FICHE, ['website']),
        ));
        // Sans contact, pas de sous-requête : pour `id = ANY('{}')`, PostgreSQL juge tout index partiel utilisable, et son choix varie.
        [$deLeursContacts, $valeurs] = $contacts === [] ? ['', []]
            : [' || ARRAY(SELECT company_id FROM contacts WHERE workspace_id = ? AND id = ANY(?::bigint[]))', [$ws, self::tableau($contacts)]];
        $lignes = DB::select(
            "SELECT {$cols} FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[]{$deLeursContacts}) ORDER BY id FOR UPDATE",
            [$ws, self::tableau([$a, $b]), ...$valeurs],
        );
        $fiches = [];
        foreach ($lignes as $l) {
            if ($l instanceof stdClass) {
                $fiches[(int) $l->id] = $l;
            }
        }

        return $fiches;
    }

    /**
     * Les contacts qu'une fusion ou son annulation va écrire, pris EN UNE FOIS par identifiant croissant, APRÈS les fiches. Toute autre
     * prise suivrait l'ordre physique de la table : deux opérations simultanées pourraient s'attendre l'une l'autre.
     *
     * @param  list<int|string>  $valeurs
     */
    private function verrouillerContacts(string $ws, string $ids, array $valeurs): void
    {
        DB::select("SELECT id FROM contacts WHERE workspace_id = ? AND id = ANY(ARRAY({$ids})) ORDER BY id FOR NO KEY UPDATE", [$ws, ...$valeurs]);
    }

    private function verrouillerPaire(string $ws, int $flagId, int $gardeId, int $absorbeeId): void
    {
        $paire = DB::selectOne(
            "SELECT entity_a_id, entity_b_id, reviewed_at FROM duplicate_flags
             WHERE workspace_id = ? AND id = ? AND entity_type = 'company' FOR UPDATE",
            [$ws, $flagId],
        );
        if (! $paire instanceof stdClass) {
            throw new RefusFusion('paire_inconnue');
        }
        $membres = [(int) $paire->entity_a_id, (int) $paire->entity_b_id];
        sort($membres);
        $demandes = [$gardeId, $absorbeeId];
        sort($demandes);
        if ($membres !== $demandes) {
            throw new RefusFusion('paire_inconnue');
        }
        if ($paire->reviewed_at !== null) {
            throw new RefusFusion('deja_traitee');
        }
    }

    /**
     * Deux fédérations, ou une fiche tête de réseau de l'autre : jamais
     * fusionnées d'office.
     */
    private function refuserLiensDeReseau(string $ws, int $gardeId, int $absorbeeId): void
    {
        $lignes = DB::select(
            'SELECT company_id, parent_company_id FROM federations WHERE workspace_id = ? AND company_id IN (?, ?)',
            [$ws, $gardeId, $absorbeeId],
        );
        if (count($lignes) > 1) {
            throw new RefusFusion('deux_federations');
        }
        foreach ($lignes as $l) {
            if (! $l instanceof stdClass || $l->parent_company_id === null) {
                continue;
            }
            $parent = (int) $l->parent_company_id;
            if ($parent === $gardeId || $parent === $absorbeeId) {
                throw new RefusFusion('lien_de_reseau_entre_les_deux');
            }
        }
    }

    /**
     * Les personnes de la fiche absorbée qui ont un homonyme sur la fiche
     * gardée (même clé `normalized_hash` une fois rattachées) — lue par
     * l'index unique (`workspace_id`, `normalized_hash`). Refuse si leurs
     * coordonnées se contredisent.
     *
     * @return list<array{absorbee_contact: int, garde_contact: int, champs: array<string, mixed>}>
     */
    private function jumeaux(string $ws, int $gardeId, int $absorbeeId): array
    {
        $cols = ['ct_abs.deleted_at AS abs_supprime', 'ct_gar.deleted_at AS gar_supprime',
            GardePresse::estContactPresseSql('ct_abs') . ' AS abs_presse',
            GardePresse::estContactPresseSql('ct_gar') . ' AS gar_presse'];
        foreach (self::CHAMPS_PERSONNE as $c) {
            $cols[] = "ct_abs.{$c} AS abs_{$c}";
            $cols[] = "ct_gar.{$c} AS gar_{$c}";
        }
        $cols[] = 'ct_abs.email_pattern AS abs_email_pattern';
        $cols[] = AdresseConstruite::sql('ct_abs') . ' AS abs_construite';
        $cols[] = "COALESCE(ct_gar.field_origins ->> 'email', '') IN ('" . implode("', '", Taxonomy::FIELD_ORIGINS_PROTEGEES) . "') AS gar_email_protege";
        $lignes = DB::select(
            'SELECT ct_abs.id AS absorbee_contact, ct_gar.id AS garde_contact, ' . implode(', ', $cols) . ' ' . self::HOMONYMES_SQL . ' ORDER BY ct_abs.id',
            [$gardeId, $ws, $absorbeeId],
        );

        $jumeaux = [];
        foreach ($lignes as $l) {
            if (! $l instanceof stdClass) {
                continue;
            }
            // Supprimée de la fiche absorbée : elle y reste, ne transmet rien,
            // ne bloque rien.
            if ($l->abs_supprime !== null) {
                $jumeaux[] = ['absorbee_contact' => (int) $l->absorbee_contact, 'garde_contact' => (int) $l->garde_contact, 'champs' => []];

                continue;
            }
            // Vivante, mais son homonyme de la fiche gardée est supprimé : elle
            // disparaîtrait de la vue. À régler à la main.
            if ($l->gar_supprime !== null) {
                throw new RefusFusion('homonyme_supprime_sur_la_fiche_gardee');
            }
            // Un JOURNALISTE (contact presse) de la fiche absorbée, homonyme
            // d'une personne hors presse de la fiche gardée : ses coordonnées
            // y seraient recopiées sans la marque presse, et partiraient par un
            // autre segment. Refusé : un humain règle l'homonyme d'abord
            // (relecture sécurité de #264, B1).
            if ((bool) $l->abs_presse && ! (bool) $l->gar_presse) {
                throw new RefusFusion('journaliste_homonyme_sur_la_fiche_gardee');
            }
            $abs = self::texte($l->abs_email);
            $gar = self::texte($l->gar_email);
            if ($abs !== null && $gar !== null && mb_strtolower($abs) !== mb_strtolower($gar)) {
                throw new RefusFusion('personnes_homonymes_en_conflit');
            }
            $telAbs = preg_replace('/\D/', '', (string) $l->abs_phone);
            $telGar = preg_replace('/\D/', '', (string) $l->gar_phone);
            if ($telAbs !== '' && $telGar !== '' && $telAbs !== $telGar) {
                throw new RefusFusion('personnes_homonymes_en_conflit');
            }

            $champs = [];
            foreach (self::CHAMPS_PERSONNE as $c) {
                // Le statut suit l'e-mail : jamais un statut sans son adresse.
                if ($c === 'email_status') {
                    continue;
                }
                // Case vidée à la main sur la gardée : une adresse construite y passerait pour déclarée. Elle reste sur l'absorbée.
                if ($c === 'email' && $l->abs_construite && $l->gar_email_protege) {
                    continue;
                }
                if (self::vide($l->{"gar_{$c}"}) && ! self::vide($l->{"abs_{$c}"})) {
                    $champs[$c] = $l->{"abs_{$c}"};
                    if ($c === 'email') {
                        $champs['email_status'] = $l->abs_email_status;
                        if ($l->abs_construite) {
                            $champs['email_pattern'] = $l->abs_email_pattern; // sinon, recopiée, elle passerait pour lue (`AdresseConstruite`)
                        }
                    }
                }
            }
            $jumeaux[] = ['absorbee_contact' => (int) $l->absorbee_contact, 'garde_contact' => (int) $l->garde_contact, 'champs' => $champs];
        }

        return $jumeaux;
    }

    /**
     * Recopie sur l'homonyme de la fiche gardée les coordonnées qu'il n'a pas.
     *
     * @param  list<array{absorbee_contact: int, garde_contact: int, champs: array<string, mixed>}>  $jumeaux
     * @return list<array{absorbee_contact: int, garde_contact: int, champs: array<string, array{avant: ?string}>}>
     */
    private function completerJumeaux(string $ws, array $jumeaux): array
    {
        $journal = [];
        foreach ($jumeaux as $j) {
            $champs = [];
            if ($j['champs'] !== []) {
                $avant = DB::selectOne(
                    'SELECT ' . implode(', ', array_keys($j['champs'])) . ' FROM contacts WHERE workspace_id = ? AND id = ?',
                    [$ws, $j['garde_contact']],
                );
                $sets = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($j['champs'])));
                DB::update(
                    "UPDATE contacts SET {$sets} WHERE workspace_id = ? AND id = ?",
                    array_merge(array_values($j['champs']), [$ws, $j['garde_contact']]),
                );
                // `email_pattern` n'est pas au journal (liste fermée en base) : l'annulation retire l'adresse, il reste sans effet.
                foreach (array_keys(array_diff_key($j['champs'], ['email_pattern' => true])) as $c) {
                    $ancienne = $avant instanceof stdClass ? $avant->{$c} : null;
                    $champs[$c] = ['avant' => $ancienne === null ? null : ''];
                }
            }
            // V4-15 : le refus d'être appelé suit la personne. L'annulation ne le retire pas : une opposition ne se lève jamais.
            if (EcartTelephone::marquee($ws, $j['absorbee_contact'])) {
                EcartTelephone::marquerFiche($ws, $j['garde_contact']);
            }
            $journal[] = ['absorbee_contact' => $j['absorbee_contact'], 'garde_contact' => $j['garde_contact'], 'champs' => $champs];
        }

        return $journal;
    }

    // ── L'annulation ────────────────────────────────────────────────────────

    /**
     * La marque de provenance (et sa date) suit la valeur recopiée : une saisie à la main reste protégée après la fusion.
     * Le journal garde la marque d'avant et celle posée, jamais une valeur.
     *
     * @return array<string, array{avant: ?string, posee: string}>
     */
    private static function reporterMarques(string $ws, int $gardeId, string $col, stdClass $garde, stdClass $absorbee): array
    {
        $journal = [];
        foreach (['field_origins', 'field_origins_at'] as $marques) {
            $posee = OriginesDesChamps::decoder($absorbee->{$marques} ?? null)[$col] ?? null;
            // Un numéro FINESS n'est noté que dans `metadata`, qui ne suit pas la recopie : la marque le dit.
            if ($posee === null && $col === 'phone' && $marques === 'field_origins'
                && str_starts_with((string) (json_decode((string) ($absorbee->metadata ?? ''), true)['telephone_source'] ?? ''), TelephonesFiness::SOURCE)) {
                $posee = TelephonesFiness::SOURCE;
            }
            if ($posee === null) {
                continue;
            }
            DB::update(
                "UPDATE companies SET {$marques} = COALESCE({$marques}, '{}'::jsonb) || jsonb_build_object(?::text, ?::text) WHERE workspace_id = ? AND id = ?",
                [$col, $posee, $ws, $gardeId],
            );
            $journal[$marques] = ['avant' => OriginesDesChamps::decoder($garde->{$marques} ?? null)[$col] ?? null, 'posee' => $posee];
        }

        return $journal;
    }

    /** @param  array<array-key, mixed>  $v  l'entrée du journal pour ce champ ; une marque changée depuis est laissée */
    private static function reprendreMarques(string $ws, int $gardeId, string $col, array $v): void
    {
        foreach (['field_origins', 'field_origins_at'] as $marques) {
            if (! is_array($v[$marques] ?? null)) {
                continue;
            }
            $avant = $v[$marques]['avant'] ?? null;
            DB::update(
                "UPDATE companies SET {$marques} = CASE WHEN ?::text IS NULL THEN {$marques} - ?::text ELSE {$marques} || jsonb_build_object(?::text, ?::text) END
                  WHERE workspace_id = ? AND id = ? AND {$marques} ->> ?::text = ?",
                [$avant, $col, $col, $avant, $ws, $gardeId, $col, (string) ($v[$marques]['posee'] ?? '')],
            );
        }
    }

    /** @return array<string, int> */
    private function defaire(string $ws, int $fusionId, string $operateur, ?string $userId): array
    {
        $lire = 'SELECT * FROM fusions_fiches WHERE workspace_id = ? AND id = ?';
        $fusion = DB::selectOne($lire, [$ws, $fusionId]);
        if (! $fusion instanceof stdClass) {
            throw new RefusFusion('fusion_introuvable');
        }
        $gardeId = (int) $fusion->garde_id;
        $absorbeeId = (int) $fusion->absorbee_id;
        // Reprendre une adresse recopiée recalcule le score de la fiche où l'homonyme se trouve MAINTENANT : prise ici, avec les deux autres.
        $aReprendre = array_filter((array) (json_decode((string) $fusion->journal, true)['jumeaux'] ?? []), static fn (mixed $j): bool => isset($j['champs']['email_status']));
        $fiches = $this->verrouillerFiches($ws, $gardeId, $absorbeeId, array_map('intval', array_column($aReprendre, 'garde_contact')));
        // Relue APRÈS les fiches : un import tient la fiche avant d'écrire au journal (`noterRattachement`).
        $fusion = DB::selectOne("{$lire} FOR UPDATE", [$ws, $fusionId]);
        if (! $fusion instanceof stdClass) {
            throw new RefusFusion('fusion_introuvable');
        }
        if ($fusion->annulee_at !== null) {
            throw new RefusFusion('deja_annulee');
        }
        if (! isset($fiches[$gardeId])) {
            throw new RefusFusion('gardee_introuvable');
        }
        $absorbee = $fiches[$absorbeeId] ?? null;
        // Deux `timestamptz` lus par la même session : même écriture textuelle.
        if ($absorbee === null || $absorbee->deleted_at === null
            || (string) $absorbee->deleted_at !== (string) $fusion->absorbee_supprimee_le) {
            throw new RefusFusion('absorbee_modifiee');
        }
        $auDessus = self::auDessus($ws, $gardeId);
        $refuserSiOpposee = static function () use ($ws, $fiches, $gardeId, $fusion, $auDessus, $absorbee): void {
            foreach ([['siren' => $fiches[$gardeId]->siren, 'supprimee_le' => (string) $fusion->absorbee_supprimee_le], ...$auDessus] as $plusHaut) {
                if (self::opposeeDepuis($ws, $plusHaut['siren'], $absorbee->siren, $plusHaut['supprimee_le'])) {
                    throw new RefusFusion('opposition_depuis');
                }
            }
        };
        $refuserSiOpposee();

        $journal = json_decode((string) $fusion->journal, true, 512, JSON_THROW_ON_ERROR);
        $journal = is_array($journal) ? $journal : [];
        $deplacements = is_array($journal['deplacements'] ?? null) ? $journal['deplacements'] : [];
        $bilan = ['remis' => 0, 'non_retrouves' => 0, 'champs_remis' => 0, 'champs_modifies_depuis' => 0, 'taches_suivies' => 0, 'refus_suivis' => 0, 'adresses_partagees' => 0, 'personnes_retirees' => 0];
        $compter = static function (int $remis, int $attendus) use (&$bilan): void {
            $bilan['remis'] += $remis;
            $bilan['non_retrouves'] += max(0, $attendus - $remis);
        };

        // Une fusion d'avant `CLE_HOMONYMES` n'a pas relié ses homonymes : fait ici, pour celle-ci et toutes celles en cours qui la touchent.
        $jumeaux = self::jumeauxEnCours($ws, [$gardeId, $absorbeeId]);
        $this->verrouillerContacts($ws, 'SELECT unnest(?::bigint[])', [self::tableau([
            ...self::liste($deplacements['contacts'] ?? []), ...array_column($jumeaux, 'absorbee_contact'), ...array_column($jumeaux, 'garde_contact'),
        ])]);
        self::lierHomonymes($ws, $jumeaux);
        $suivreLesRefus = static fn (): array => self::suivreLesRefus($ws, self::paires($journal['jumeaux'] ?? []), self::liste($deplacements['contacts'] ?? []), (string) $fusion->absorbee_supprimee_le, $auDessus);
        ['suivis' => $suivis, 'adresses' => $fermees, 'personnes' => $suivies] = $suivreLesRefus();

        // La fiche absorbée sort de la corbeille EN PREMIER : ses lignes y
        // reviennent ensuite.
        DB::update('UPDATE companies SET deleted_at = NULL WHERE workspace_id = ? AND id = ?', [$ws, $absorbeeId]);
        RecalculCible::fiches([$gardeId, $absorbeeId], $ws);

        // Les antennes reviennent à la fiche absorbée (sortie de la corbeille :
        // le déclencheur anti-boucle refuse une tête à la corbeille), puis la
        // ligne fédération elle-même.
        $antennes = self::liste($deplacements['federations_antennes'] ?? []);
        if ($antennes !== []) {
            $compter(DB::update(
                'UPDATE federations SET parent_company_id = ? WHERE workspace_id = ? AND parent_company_id = ? AND company_id = ANY(?::bigint[])',
                [$absorbeeId, $ws, $gardeId, self::tableau($antennes)],
            ), count($antennes));
        }
        if (($deplacements['federations'] ?? false) === true) {
            $compter(DB::update(
                'UPDATE federations SET company_id = ? WHERE workspace_id = ? AND company_id = ?',
                [$absorbeeId, $ws, $gardeId],
            ), 1);
        }

        $parCle = [
            'contacts' => 'id', 'audience_members' => 'id', 'listes_manuelles_membres' => 'id', 'deals' => 'id', 'scraper_runs' => 'id',
            'finess_etablissements' => 'id', 'health_practitioners' => 'id', 'media' => 'id', 'journalists' => 'id', 'personnes' => 'id', 'companies_opco' => 'id',
            'company_tag' => 'tag_id', 'event_organizers' => 'event_id',
        ];
        foreach ($parCle as $table => $cle) {
            $ids = self::liste($deplacements[$table] ?? []);
            if ($ids === []) {
                continue;
            }
            $compter(DB::update(
                "UPDATE {$table} SET company_id = ? WHERE workspace_id = ? AND company_id = ? AND {$cle} = ANY(?::bigint[])",
                [$absorbeeId, $ws, $gardeId, self::tableau($ids)],
            ), count($ids));
        }
        self::retenirNonRendus($ws, $absorbeeId, self::liste($deplacements['contacts'] ?? []));
        // IDCC / OPCO échangés (priorité saisie > siro) : l'échange est refait,
        // si aucune des deux lignes n'a bougé depuis la fusion.
        foreach ((array) ($deplacements['companies_opco_echanges'] ?? []) as $e) {
            if (! is_array($e)) {
                continue;
            }
            $idGarde = (int) ($e['garde'] ?? 0);
            $idAbsorbee = (int) ($e['absorbee'] ?? 0);
            $le = (string) ($e['le'] ?? '');
            if ($le === '') {
                $compter(0, 2);

                continue;
            }
            $compter(count(DB::select(
                'UPDATE companies_opco co SET siret = autre.siret, idcc = autre.idcc, opco = autre.opco,
                        opco_gestion = autre.opco_gestion, source = autre.source, releve_le = autre.releve_le, updated_at = now()
                   FROM companies_opco autre
                  WHERE co.workspace_id = ? AND autre.workspace_id = co.workspace_id
                    AND co.id IN (?, ?) AND autre.id IN (?, ?) AND autre.id <> co.id
                    AND co.updated_at = CAST(? AS timestamptz) AND autre.updated_at = CAST(? AS timestamptz)
                    AND EXISTS (SELECT 1 FROM companies_opco g WHERE g.workspace_id = co.workspace_id AND g.id = ? AND g.company_id = ?)
                    AND EXISTS (SELECT 1 FROM companies_opco a WHERE a.workspace_id = co.workspace_id AND a.id = ? AND a.company_id = ?)
              RETURNING co.id',
                [$ws, $idGarde, $idAbsorbee, $idGarde, $idAbsorbee, $le, $le,
                    $idGarde, $gardeId, $idAbsorbee, $absorbeeId],
            )), 2);
        }
        // Les appartenances des homonymes reviennent à la personne absorbée,
        // si elles n'ont pas bougé depuis.
        foreach ((array) ($deplacements['listes_manuelles_personnes'] ?? []) as $p) {
            if (! is_array($p)) {
                continue;
            }
            $compter(DB::update(
                'UPDATE listes_manuelles_membres SET contact_id = ? WHERE workspace_id = ? AND id = ? AND contact_id = ?',
                [(int) ($p['de'] ?? 0), $ws, (int) ($p['id'] ?? 0), (int) ($p['vers'] ?? 0)],
            ), 1);
        }
        // Une appartenance réactivée par la fusion redevient retirée — sauf si
        // quelqu'un l'a retirée de nouveau depuis (elle l'est déjà).
        foreach ((array) ($deplacements['listes_manuelles_reactivees'] ?? []) as $r) {
            if (! is_array($r) || ($r['retire_le'] ?? null) === null) {
                continue;
            }
            $compter(DB::update(
                'UPDATE listes_manuelles_membres SET retire_le = CAST(? AS timestamptz), retire_par = CAST(? AS uuid)
                 WHERE workspace_id = ? AND id = ? AND retire_le IS NULL',
                [(string) $r['retire_le'], $r['retire_par'] ?? null, $ws, (int) ($r['id'] ?? 0)],
            ), 1);
        }

        $activites = self::liste($deplacements['activities'] ?? []);
        if ($activites !== []) {
            $compter(DB::update(
                "UPDATE activities SET subject_id = ? WHERE workspace_id = ? AND subject_type = 'company' AND subject_id = ? AND id = ANY(?::bigint[])",
                [$absorbeeId, $ws, $gardeId, self::tableau($activites)],
            ), count($activites));
        }
        $bilan['taches_suivies'] = self::suivreLesTaches($ws, $gardeId, $absorbeeId, (string) $fusion->created_at);
        $evenementsMetier = self::liste($deplacements['business_events'] ?? []);
        if ($evenementsMetier !== []) {
            $compter(DB::update(
                "UPDATE business_events SET resource_id = ? WHERE workspace_id = ? AND resource_type = 'company' AND resource_id = ? AND id = ANY(?::bigint[])",
                [(string) $absorbeeId, $ws, (string) $gardeId, self::tableau($evenementsMetier)],
            ), count($evenementsMetier));
        }

        // Une valeur recopiée n'est retirée que si elle n'a pas bougé depuis :
        // la BASE compare son empreinte à celle de `fusions_empreintes`
        // (`doublons_valeur_inchangee`, oui/non, chemin en liste fermée). Une
        // empreinte retirée par un effacement (art. 17) n'y est plus : rien à
        // remettre, la valeur effacée reste effacée.
        $remettre = function (string $table, string $col, int $id, mixed $v, string $chemin) use ($ws, $fusionId, &$bilan): void {
            $v = is_array($v) ? $v : [];
            $r = DB::selectOne(
                'SELECT public.doublons_valeur_inchangee(?::uuid, ?, ?) AS ok',
                [$ws, $fusionId, $chemin],
            );
            $n = 0;
            if ($r instanceof stdClass && (bool) $r->ok) {
                $n = DB::update(
                    "UPDATE {$table} SET {$col} = ? WHERE workspace_id = ? AND id = ?",
                    [($v['avant'] ?? null) === '' ? '' : null, $ws, $id],
                );
            }
            $bilan[$n > 0 ? 'champs_remis' : 'champs_modifies_depuis']++;
        };
        foreach ((array) ($journal['champs'] ?? []) as $col => $v) {
            if (in_array($col, self::CHAMPS_FICHE, true)) {
                $remis = $bilan['champs_remis'];
                $remettre('companies', (string) $col, $gardeId, $v, 'champs.' . $col);
                if ($bilan['champs_remis'] > $remis && is_array($v)) {
                    self::reprendreMarques($ws, $gardeId, (string) $col, $v);
                }
            }
        }
        // Un profil LinkedIn refusé vaut pour toute la personne : le retirer de la gardée rouvrirait son adresse et son numéro. Il y reste, corbeille comprise.
        $refuses = self::profilsRefuses($ws, array_column(DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', array_values(self::paires($journal['jumeaux'] ?? [])))->get(['id', 'linkedin_url', 'deleted_at'])->all(), 'linkedin_url', 'id'));
        foreach (array_values((array) ($journal['jumeaux'] ?? [])) as $rang => $j) {
            if (! is_array($j)) {
                continue;
            }
            foreach ((array) ($j['champs'] ?? []) as $col => $v) {
                if (in_array($col, self::CHAMPS_PERSONNE, true) && ! ($col === 'linkedin_url' && isset($refuses[(int) ($j['garde_contact'] ?? 0)]))) {
                    $remettre('contacts', (string) $col, (int) ($j['garde_contact'] ?? 0), $v, 'jumeaux.' . $rang . '.' . $col);
                }
            }
        }

        $this->defaireMetadonnees(
            $ws,
            $gardeId,
            $absorbeeId,
            $absorbee->metadata,
            is_array($journal['metadonnees'] ?? null) ? $journal['metadonnees'] : [],
            $bilan,
        );
        // Un refus enregistré PENDANT l'annulation compte aussi : tout est relu juste avant de valider.
        $refuserSiOpposee();
        $relus = $suivreLesRefus();
        $bilan['refus_suivis'] = count(array_unique([...$suivis, ...$relus['suivis']]));
        $bilan['adresses_partagees'] = self::autresPorteurs($ws, array_values(array_unique([...$fermees, ...$relus['adresses']])), $suivies); // chacun a repris ses coordonnées
        $bilan['personnes_retirees'] = self::retireesQuiReviennent($ws, self::paires($journal['jumeaux'] ?? []));

        if ($fusion->flag_id !== null) {
            // La paire revient dans la file — et n'en repartira jamais seule :
            // la fusion automatique écarte toute paire dont une fusion a été
            // annulée.
            DB::update(
                'UPDATE duplicate_flags SET reviewed_at = NULL, reviewed_by = NULL, resolution = NULL WHERE workspace_id = ? AND id = ?',
                [$ws, (int) $fusion->flag_id],
            );
        }
        DB::update(
            'UPDATE fusions_fiches SET annulee_at = now(), annulee_par = ? WHERE workspace_id = ? AND id = ?',
            [$operateur, $ws, $fusionId],
        );

        $this->auditer($ws, $userId, $operateur, 'FUSION_FICHES_ANNULEE', ['fusion' => $fusionId, 'bilan' => $bilan], "annulation de la fusion {$fusionId}");

        return $bilan;
    }

    /**
     * Les fusions en cours au-dessus de cette fiche, de proche en proche : ce qu'une fiche plus haute a refusé vaut pour celle qui revient.
     *
     * @return list<array{garde: int, siren: mixed, supprimee_le: string, jumeaux: array<int, int>}> `jumeaux` : absorbé => gardé
     *
     * @throws RefusFusion
     */
    private static function auDessus(string $ws, int $gardeId): array
    {
        $chaine = self::gardeDe($ws, $gardeId);
        if ($chaine === null) {
            return [];
        }
        if (self::gardeDe($ws, $chaine['garde']) !== null) { // `gardeDe` s'arrête à 16 niveaux
            throw new RefusFusion('chaine_trop_longue');
        }

        return array_map(static fn (stdClass $l): array => [
            'garde' => (int) $l->garde_id, 'siren' => $l->siren, 'supprimee_le' => (string) $l->absorbee_supprimee_le,
            'jumeaux' => self::paires(json_decode((string) $l->journal, true)['jumeaux'] ?? []),
        ], array_values(DB::select(
            'SELECT ff.garde_id, ff.absorbee_supprimee_le, ff.journal, c.siren FROM unnest(?::bigint[]) WITH ORDINALITY AS o(id, rang)
               JOIN fusions_fiches ff ON ff.id = o.id AND ff.workspace_id = ? LEFT JOIN companies c ON c.id = ff.garde_id AND c.workspace_id = ff.workspace_id ORDER BY o.rang',
            [self::tableau($chaine['fusions']), $ws],
        )));
    }

    /** @return array<int, int> homonyme absorbé => homonyme gardé */
    private static function paires(mixed $jumeaux): array
    {
        $jumeaux = is_array($jumeaux) ? $jumeaux : [];

        return array_combine(array_map(intval(...), array_column($jumeaux, 'absorbee_contact')), array_map(intval(...), array_column($jumeaux, 'garde_contact')));
    }

    /**
     * Un refus reçu par la personne gardée vaut aussi pour celle qui revient : pendant la fusion, elle seule était visible. La personne est suivie jusqu'en
     * haut de la chaîne.
     *
     *  - Une MARQUE (téléphone, presse, mise à l'écart) suit si elle date de la fusion ou d'après. Elle n'a qu'un jour : celui de
     *    la fusion compte (dans le doute, on ferme). Une marque déjà là n'est jamais réécrite.
     *  - Un refus par ADRESSE ne vit que sur l'adresse. Il suit s'il date de la fusion ou d'après, et s'il est arrivé alors que la personne gardée portait déjà
     *    cette adresse ({@see self::CLE_REFUS_DEJA_LA}) ; corrigée depuis, sa date est dans {@see self::CLE_REFUS_ADRESSE}. L'adresse qui revient entre alors au
     *    registre. Sans date lisible, il suit. Un rebond ne suit pas, il ne dit rien de la personne.
     *  - Un refus par PROFIL LinkedIn, de la fusion ou d'après, vaut pour toute la personne ({@see StatutOpposition::liensRefuses()}) : son adresse entre au registre et son propre
     *    profil aussi ; sans profil, elle reçoit celui qui a refusé, seul moyen de fermer aussi son numéro sans toucher au standard.
     *
     * @param  array<int, int>  $jumeaux  absorbé => gardé, dans cette fusion
     * @param  list<int>  $deplaces  personnes que cette fusion a passées sur la fiche gardée
     * @param  string  $depuis  l'heure de la fusion, prise par la base comme celle des refus
     * @param  list<array{garde: int, siren: mixed, supprimee_le: string, jumeaux: array<int, int>}>  $auDessus
     * @return array{suivis: list<int>, adresses: list<string>, personnes: list<int>} personnes que ce refus vient de fermer ; adresses entrées au registre ; toutes
     *                                                                                les fiches de ces personnes, d'un bout à l'autre de la chaîne
     *
     * @throws RefusFusion
     */
    private static function suivreLesRefus(string $ws, array $jumeaux, array $deplaces, string $depuis, array $auDessus): array
    {
        $absorbes = $personnes = $dates = [];
        $suivre = static function (int $absorbe, int $personne, string $date) use (&$absorbes, &$personnes, &$dates): void {
            [$absorbes[], $personnes[], $dates[]] = [$absorbe, $personne, $date];
        };
        foreach ($jumeaux + array_combine($deplaces, $deplaces) as $absorbe => $personne) {
            if ($personne !== $absorbe) {
                $suivre($absorbe, $personne, $depuis);
            }
            foreach ($auDessus as $fusion) {
                $plusHaut = $fusion['jumeaux'][$personne] ?? $personne;
                if ($plusHaut !== $personne) {
                    $suivre($absorbe, $personne = $plusHaut, $fusion['supprimee_le']);
                }
            }
        }
        if ($absorbes === []) {
            return ['suivis' => [], 'adresses' => [], 'personnes' => []];
        }

        $adresses = [];
        $objet = static fn (string $colonne): string => "CASE WHEN jsonb_typeof({$colonne}) = 'object' THEN {$colonne} ELSE '{}'::jsonb END";
        $adresse = self::CLE_REFUS_ADRESSE;
        $fermes = array_column(DB::select(
            "UPDATE contacts a SET deleted_at = CASE WHEN r.marques ->> 'mis_a_l_ecart_le' IS NULL THEN a.deleted_at ELSE COALESCE(a.deleted_at, now()) END,
                    metadata = r.marques || {$objet('a.metadata')}
               FROM (SELECT j.absorbe, jsonb_object_agg(m.cle, m.valeur ORDER BY m.valeur DESC)
                            || COALESCE(jsonb_object_agg('motif', g.metadata ->> 'motif') FILTER (WHERE m.cle = 'mis_a_l_ecart_le' AND g.metadata ->> 'motif' IS NOT NULL), '{}'::jsonb) AS marques
                       FROM unnest(?::bigint[], ?::bigint[], ?::timestamptz[]) AS j(absorbe, personne, depuis)
                       JOIN contacts g ON g.id = j.personne AND g.workspace_id = ?
                      CROSS JOIN LATERAL jsonb_each_text({$objet('g.metadata')}) AS m(cle, valeur)
                      WHERE m.cle IN ('telephone_ecarte_le', 'opposition_presse_le', 'mis_a_l_ecart_le')
                        AND m.valeur >= to_char(j.depuis AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD')
                      GROUP BY j.absorbe) r
              WHERE a.workspace_id = ? AND a.id = r.absorbe AND NOT jsonb_exists_all({$objet('a.metadata')}, ARRAY(SELECT jsonb_object_keys(r.marques)))
              RETURNING a.id",
            [self::tableau($absorbes), self::tableau($personnes), '{"' . implode('","', $dates) . '"}', $ws, $ws],
        ), 'id');

        try {
            // Corbeille comprise (`deleted_at` nommé, jamais filtré) : le refus d'une personne retirée depuis compte aussi.
            $lignes = DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', [...$absorbes, ...$personnes])
                ->get(['id', 'email', 'linkedin_url', 'deleted_at', DB::raw("metadata ->> '{$adresse}' AS marque"), DB::raw("metadata ->> '" . self::CLE_REFUS_DEJA_LA . "' AS deja_la")])->keyBy('id');
            $opposees = (new StatutOpposition)->pourLignes($ws, $lignes->map(static fn (stdClass $c): array => ['email' => self::texte($c->email), 'siren' => null])->all(), sansRebondsDurs: true);
            $profils = self::profilsRefuses($ws, $lignes->map(static fn (stdClass $c): mixed => $c->linkedin_url)->all());
            $refus = (new StatutOpposition)->derniersRefus($ws, $lignes->map(static fn (stdClass $c): ?string => self::texte($c->email))->all(), $lignes->map(static fn (stdClass $c): ?string => self::texte($c->linkedin_url))->all());
            $maintenant = now('UTC')->format('Y-m-d\TH:i:s.u'); // un refus que rien ne date suit
            $aFermer = $parProfil = [];
            foreach ($absorbes as $i => $absorbe) {
                $id = $personnes[$i];
                $suit = array_filter([
                    'marque' => $lignes[$id]->marque ?? null,
                    'adresse' => ($opposees[$id]['opposee'] ?? false) && (($le = $refus['adresses'][$id] ?? null) === null || $le > ($lignes[$id]->deja_la ?? null)) ? $le ?? $maintenant : null,
                    'profil' => isset($profils[$id]) ? $refus['liens'][$id] ?? $maintenant : null,
                ], static fn (?string $le): bool => $le !== null && self::dateDepuis($le, $dates[$i]));
                if ($suit === [] || ! isset($lignes[$absorbe])) {
                    continue;
                }
                $aFermer[$absorbe] = max($aFermer[$absorbe] ?? '', ...array_values($suit));
                // Marquée depuis la fusion, avec un profil refusé même avant : son dernier refus a pu venir d'un profil, il en ferme autant.
                if (isset($profils[$id]) && (isset($suit['profil']) || isset($suit['marque'])) && ! isset($profils[$absorbe])) {
                    $parProfil[$absorbe] = [self::texte($lignes[$absorbe]->linkedin_url), $lignes[$id]->linkedin_url ?? null];
                }
            }
            foreach ($parProfil as $id => [$sien, $refuse]) {
                $fermes[] = $id;
                if ($sien === null) {
                    DB::update('UPDATE contacts SET linkedin_url = ? WHERE workspace_id = ? AND id = ?', [$refuse, $ws, $id]);
                } elseif (LinkedinSlug::normalize($sien) !== null) { // une page d'entreprise n'est à personne
                    (new RegistreOppositionLinkedin)->inscrire($ws, $sien, 'Refus reçu sous un autre profil pendant une fusion', 'annulation_fusion', 'manuel');
                }
            }
            foreach ($aFermer as $id => $le) {
                // Même déjà fermée : une fusion plus basse, annulée ensuite, lira cette date. La plus récente reste.
                DB::update(
                    "UPDATE contacts SET metadata = {$objet('metadata')} || jsonb_build_object('{$adresse}', ?::text) WHERE workspace_id = ? AND id = ? AND COALESCE(metadata ->> '{$adresse}', '') COLLATE \"C\" < ?",
                    [$le, $ws, $id, $le],
                );
                if ($opposees[$id]['opposee']) {
                    continue;
                }
                $fermes[] = $id;
                $email = self::texte($lignes->get($id)?->email);
                if ($email !== null && filter_var(mb_strtolower($email), FILTER_VALIDATE_EMAIL) !== false) { // une adresse invalide ne reçoit rien
                    (new RegistreOppositionManuel)->inscrire($ws, 'adresse', $email, 'Refus reçu sous une autre adresse pendant une fusion', 'annulation_fusion');
                    $adresses[] = $email;
                }
            }
        } catch (RuntimeException $e) { // les erreurs PDO en sont : jamais d'annulation sans cette lecture
            throw self::refusDeLaBase($e, 'oppositions_illisibles');
        }

        return ['suivis' => array_values(array_unique(array_map(intval(...), $fermes))), 'adresses' => $adresses, 'personnes' => array_values(array_unique([...$absorbes, ...$personnes]))];
    }

    /** Cette date (UTC, ou le seul jour de Paris) est-elle celle de la fusion, ou d'après ? À la seconde, la précision du moins fin des registres. */
    private static function dateDepuis(string $le, string $fusion): bool
    {
        $f = CarbonImmutable::parse($fusion);

        return $le >= (strlen($le) === 10 ? $f->setTimezone('Europe/Paris')->toDateString() : $f->utc()->format('Y-m-d\TH:i:s'));
    }

    /**
     * Combien de personnes retirées à la main de la fiche gardée reviennent par leur homonyme, toujours visible sur l'absorbée. Retirer n'est pas refuser :
     * rien n'est fermé, l'écran le dit.
     *
     * @param  array<int, int>  $jumeaux  absorbé => gardé
     */
    private static function retireesQuiReviennent(string $ws, array $jumeaux): int
    {
        return $jumeaux === [] ? 0 : (int) DB::scalar(
            "SELECT count(*) FROM unnest(?::bigint[], ?::bigint[]) AS j(absorbe, garde)
               JOIN contacts a ON a.id = j.absorbe AND a.workspace_id = ? AND a.deleted_at IS NULL
               JOIN contacts g ON g.id = j.garde AND g.workspace_id = a.workspace_id AND g.deleted_at IS NOT NULL
                AND jsonb_exists(g.metadata, 'retire_console_le')",
            [self::tableau(array_keys($jumeaux)), self::tableau(array_values($jumeaux)), $ws],
        );
    }

    /**
     * Ceux de ces profils qui ont refusé. Registre illisible : l'annulation est refusée.
     *
     * @param  array<int, mixed>  $liens
     * @return array<int, true>
     *
     * @throws RefusFusion
     */
    private static function profilsRefuses(string $ws, array $liens): array
    {
        try {
            return (new StatutOpposition)->liensRefuses($ws, $liens);
        } catch (RuntimeException $e) {
            throw self::refusDeLaBase($e, 'oppositions_illisibles');
        }
    }

    /**
     * Combien d'AUTRES fiches de l'espace (personnes, journalistes, organisations) portent ces adresses qui viennent de se fermer : un nombre, jamais
     * qui. Un journaliste relié à une personne déjà comptée ne compte pas deux fois. Compte toute écriture que le registre ferme avec elles (alias, point
     * final, espace, {@see FormesAdresse::variantes()}).
     *
     * @param  list<string>  $adresses
     * @param  list<int>  $personnes  celles que le refus concerne
     */
    private static function autresPorteurs(string $ws, array $adresses, array $personnes): int
    {
        if ($adresses === []) {
            return 0;
        }
        $fermees = array_map(static fn (string $a): string => mb_strtolower(trim($a)), $adresses);
        $formes = array_values(array_unique(array_merge(...array_map(FormesAdresse::sansAlias(...), $adresses))));
        $motifs = array_map(static fn (string $f): string => '%' . implode('%', array_map(static fn (string $c): string => addcslashes($c, '%_\\'), mb_str_split($f))) . '%', $formes);
        // Le motif d'abord : simple, il écarte presque toutes les lignes avant la mise en forme.
        $relire = static fn (Builder $q, string $colonne): Builder => $q->where(static function (Builder $q) use ($motifs, $colonne): void {
            foreach ($motifs as $motif) {
                $q->orWhereRaw("lower({$colonne}::text) LIKE ?", [$motif]);
            }
        })->whereIn(DB::raw(FormesAdresse::sansAliasSql($colonne)), $formes);
        // Contacts et organisations : par l'index, que la RLS interdit à une requête ordinaire ; leurs lignes sont relues ici, sous elle. Le code est en service AVANT la
        // fin de la migration `000873` : sans sa fonction, l'ancienne lecture, lente mais juste. Demandé au catalogue : une erreur SQL annulerait toute la transaction.
        $trouvees = null;
        if ((bool) DB::selectOne("SELECT to_regprocedure('public.fiches_a_l_adresse(uuid,text[])') IS NOT NULL AS p")?->p) {
            $places = implode(', ', array_fill(0, count($formes), '?'));
            $trouvees = ['contacts' => [], 'companies' => []];
            foreach (WorkspaceContext::run($ws, static fn (): array => DB::select("SELECT genre, id FROM public.fiches_a_l_adresse(?::uuid, ARRAY[{$places}]::text[])", [$ws, ...$formes])) as $f) {
                $trouvees[$f->genre][] = (int) $f->id;
            }
        }
        $porteurs = static fn (Builder $q, string $genre, string $colonne): Builder => $trouvees === null ? $relire($q, $colonne) : $q->whereIntegerInRaw('id', $trouvees[$genre]);
        /** @var \Closure(Builder, string, string=): Collection<int, stdClass> $lire */
        $lire = static fn (Builder $q, string $colonne, string $personne = 'id'): Collection => $q->where('workspace_id', $ws)->get(["{$personne} as personne", "{$colonne} as adresse"])
            ->filter(static fn (stdClass $l): bool => array_intersect(FormesAdresse::variantes((string) $l->adresse), $fermees) !== []);
        $contacts = $lire($porteurs(DB::table('contacts')->whereNull('deleted_at'), 'contacts', 'email'), 'email')->pluck('personne')->diff($personnes);
        $journalistes = $lire($relire(DB::table('journalists')->whereNull('deleted_at'), 'email'), 'email', 'contact_id')->pluck('personne');

        return $contacts->count() + $journalistes->diff([...$contacts, ...$personnes])->count()
            + $lire($porteurs(DB::table('companies')->whereNull('deleted_at'), 'companies', 'email_generic'), 'email_generic')->count();
    }

    /**
     * Une tâche créée depuis la fusion reste sur la fiche où elle a été créée : rien ne dit qu'elle concerne l'absorbée. Sauf si elle vise une
     * personne qui se retrouve sous l'absorbée (rendue, ou homonyme jamais parti) : elle la suit. La personne est lue dans `contact_id`, ou
     * dans le contenu de la tâche (réponse classée). Fusions en chaîne : la tâche a été créée sur la fiche du haut, et la personne peut être
     * restée plus bas. Une tâche qui a la personne pour sujet la suit d'elle-même. `OFFSET 0` : l'index par fiche, jamais toutes les tâches de l'espace.
     */
    private static function suivreLesTaches(string $ws, int $gardeId, int $absorbeeId, string $depuis): int
    {
        return DB::update(
            "WITH RECURSIVE sous(fiche) AS (SELECT ?::bigint
                UNION SELECT ff.absorbee_id FROM fusions_fiches ff JOIN sous ON ff.garde_id = sous.fiche WHERE ff.workspace_id = ? AND ff.annulee_at IS NULL),
             haut(fiche) AS (SELECT ?::bigint
                UNION SELECT ff.garde_id FROM fusions_fiches ff JOIN haut ON ff.absorbee_id = haut.fiche WHERE ff.workspace_id = ? AND ff.annulee_at IS NULL)
             UPDATE activities a SET subject_id = ?
               FROM haut CROSS JOIN LATERAL (SELECT id, kind, created_at, contact_id, payload FROM activities
                                              WHERE workspace_id = ? AND subject_type = 'company' AND subject_id = haut.fiche OFFSET 0) t
               JOIN contacts c ON c.id = COALESCE(t.contact_id, CASE WHEN t.payload ->> 'contact_id' ~ '^[0-9]{1,18}$' THEN CAST(t.payload ->> 'contact_id' AS bigint) END)
              WHERE a.workspace_id = ? AND a.id = t.id AND t.kind = 'task' AND t.created_at >= CAST(? AS timestamptz)
                AND c.workspace_id = a.workspace_id AND c.company_id IN (SELECT fiche FROM sous)",
            [$absorbeeId, $ws, $gardeId, $ws, $absorbeeId, $ws, $ws, $depuis],
        );
    }

    /**
     * La paire a-t-elle déjà une ligne dans la file (quel que soit son état :
     * en attente, écartée, fusionnée), ou une fusion entre les deux (annulée
     * comprise), dans un sens ou dans l'autre ?
     */
    private function paireConnueDUnHumain(string $ws, int $a, int $b): bool
    {
        $r = DB::selectOne(
            "SELECT EXISTS (SELECT 1 FROM duplicate_flags pc_d WHERE pc_d.workspace_id = ? AND pc_d.entity_type = 'company'
                              AND ((pc_d.entity_a_id = ? AND pc_d.entity_b_id = ?) OR (pc_d.entity_a_id = ? AND pc_d.entity_b_id = ?)))
                 OR EXISTS (SELECT 1 FROM fusions_fiches pc_f WHERE pc_f.workspace_id = ?
                              AND ((pc_f.garde_id = ? AND pc_f.absorbee_id = ?) OR (pc_f.garde_id = ? AND pc_f.absorbee_id = ?))) AS connue",
            [$ws, $a, $b, $b, $a, $ws, $a, $b, $b, $a],
        );

        return $r instanceof stdClass && (bool) $r->connue;
    }

    // ── Les métadonnées de la presse ────────────────────────────────────────

    /**
     * Reporte sur la fiche gardée les métadonnées de la presse de la fiche
     * absorbée (`CLES_METADONNEES`). Rend le journal : la clé recopiée
     * (`recopiee`), ou les rangs des adresses ajoutées — jamais une valeur.
     * Fiche opposée : ni site ni adresse ; sinon les seules adresses permises. `$ecartees` : combien ne le sont pas.
     *
     * @param  array{opposee: bool, adresses: list<string>, numeros: list<string>, profils: list<string>}  $permis
     * @return array<string, mixed>
     */
    private function reporterMetadonnees(string $ws, int $gardeId, int $absorbeeId, mixed $metaGarde, mixed $metaAbsorbee, array $permis, int &$ecartees): array
    {
        $g = self::objetJson($metaGarde);
        $a = self::objetJson($metaAbsorbee);
        // Une métadonnée qui n'est pas un objet JSON : on n'y touche pas.
        if ($g === null || $a === null || $a === []) {
            return [];
        }
        $journal = [];
        foreach ([SiteMedia::CLE, ClassementMedia::CLE] as $cle) {
            if (array_key_exists($cle, $g) || ($a[$cle] ?? null) === null) {
                continue;
            }
            if ($permis['opposee'] && $cle === SiteMedia::CLE) {
                $ecartees++;

                continue;
            }
            // Recopiée par la base, octet pour octet (un objet vide reste un objet).
            $n = DB::update(
                "UPDATE companies g SET metadata = jsonb_set(COALESCE(g.metadata, '{}'::jsonb), ARRAY[?]::text[], a.metadata -> ?)
                 FROM companies a
                 WHERE g.workspace_id = ? AND g.id = ? AND a.workspace_id = ? AND a.id = ?
                   AND jsonb_typeof(COALESCE(g.metadata, '{}'::jsonb)) = 'object'
                   AND NOT jsonb_exists(COALESCE(g.metadata, '{}'::jsonb), ?)",
                [$cle, $cle, $ws, $gardeId, $ws, $absorbeeId, $cle],
            );
            if ($n === 1) {
                $journal[$cle] = 'recopiee';
            }
        }

        $cle = AdressePresseFiable::CLE_EMAILS_LISTE;
        $listeA = is_array($a[$cle] ?? null) ? array_values($a[$cle]) : [];
        $listeG = is_array($g[$cle] ?? null) ? array_values($g[$cle]) : [];
        $rangs = [];
        foreach ($listeA as $rang => $e) {
            if (! is_string($e) || $e === '' || in_array($e, $listeG, true)) {
                continue;
            }
            if (! in_array($e, $permis['adresses'], true)) {
                $ecartees++;

                continue;
            }
            $listeG[] = $e;
            $rangs[] = $rang;
        }
        if ($rangs !== []) {
            $n = DB::update(
                "UPDATE companies SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), ARRAY[?]::text[], ?::jsonb)
                 WHERE workspace_id = ? AND id = ? AND jsonb_typeof(COALESCE(metadata, '{}'::jsonb)) = 'object'",
                [$cle, json_encode($listeG, JSON_THROW_ON_ERROR), $ws, $gardeId],
            );
            if ($n === 1) {
                $journal[$cle] = ['rangs' => $rangs, 'cle_creee' => ! array_key_exists($cle, $g)];
            }
        }

        return $journal;
    }

    /**
     * Retire de la fiche gardée ce que la fusion y a reporté — seulement si
     * la valeur n'a pas bougé depuis (comparée à celle de la fiche absorbée,
     * restée telle quelle à la corbeille).
     *
     * @param  array<string, mixed>  $journal
     * @param  array<string, int>  $bilan
     */
    private function defaireMetadonnees(string $ws, int $gardeId, int $absorbeeId, mixed $metaAbsorbee, array $journal, array &$bilan): void
    {
        foreach ([SiteMedia::CLE, ClassementMedia::CLE] as $cle) {
            if (($journal[$cle] ?? null) !== 'recopiee') {
                continue;
            }
            $n = DB::update(
                'UPDATE companies g SET metadata = g.metadata - ?
                 FROM companies a
                 WHERE g.workspace_id = ? AND g.id = ? AND a.workspace_id = ? AND a.id = ?
                   AND (g.metadata -> ?) = (a.metadata -> ?)',
                [$cle, $ws, $gardeId, $ws, $absorbeeId, $cle, $cle],
            );
            $bilan[$n > 0 ? 'champs_remis' : 'champs_modifies_depuis']++;
        }

        $cle = AdressePresseFiable::CLE_EMAILS_LISTE;
        $entree = $journal[$cle] ?? null;
        if (! is_array($entree)) {
            return;
        }
        $a = self::objetJson($metaAbsorbee) ?? [];
        $listeA = is_array($a[$cle] ?? null) ? array_values($a[$cle]) : [];
        $actuelle = DB::selectOne('SELECT metadata FROM companies WHERE workspace_id = ? AND id = ?', [$ws, $gardeId]);
        $g = self::objetJson($actuelle instanceof stdClass ? $actuelle->metadata : null) ?? [];
        $listeG = is_array($g[$cle] ?? null) ? array_values($g[$cle]) : [];
        foreach (self::liste($entree['rangs'] ?? []) as $rang) {
            $e = $listeA[$rang] ?? null;
            $position = is_string($e) ? array_search($e, $listeG, true) : false;
            if ($position === false) {
                $bilan['champs_modifies_depuis']++;

                continue;
            }
            array_splice($listeG, (int) $position, 1);
            $bilan['champs_remis']++;
        }
        if ($listeG === [] && ($entree['cle_creee'] ?? false) === true) {
            DB::update('UPDATE companies SET metadata = metadata - ? WHERE workspace_id = ? AND id = ?', [$cle, $ws, $gardeId]);
        } else {
            DB::update(
                "UPDATE companies SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), ARRAY[?]::text[], ?::jsonb) WHERE workspace_id = ? AND id = ?",
                [$cle, json_encode($listeG, JSON_THROW_ON_ERROR), $ws, $gardeId],
            );
        }
    }

    /**
     * Une colonne `metadata` lue en base : un objet JSON (tableau associatif,
     * vide si NULL), ou null si ce n'en est pas un.
     *
     * @return array<string, mixed>|null
     */
    private static function objetJson(mixed $v): ?array
    {
        if ($v === null) {
            return [];
        }
        $d = is_string($v) ? json_decode($v, true) : $v;
        if ($d instanceof stdClass) {
            $d = (array) $d;
        }
        if (! is_array($d) || ($d !== [] && array_is_list($d))) {
            return null;
        }

        return $d;
    }

    // ── Outils ──────────────────────────────────────────────────────────────

    /**
     * Réactive, sur la fiche (ou la personne) gardée, les lignes RETIRÉES des
     * listes où la fiche absorbée est ACTIVE. Rend, pour l'annulation, la
     * ligne réactivée et son retrait d'avant (qui, quand).
     *
     * @param  'company_id'|'contact_id'  $colonne
     * @param  list<array{absorbee: int, garde: int}>  $paires
     * @return list<array{id: int, retire_le: string, retire_par: ?string}>
     */
    private function reactiverAppartenances(string $ws, string $colonne, array $paires): array
    {
        $vivante = $colonne === 'contact_id'
            ? ' AND EXISTS (SELECT 1 FROM contacts ra_ct WHERE ra_ct.id = lmm_abs.contact_id AND ra_ct.deleted_at IS NULL)'
            : '';
        $journal = [];
        foreach ($paires as $p) {
            $lignes = DB::select(
                "SELECT lmm_gar.id, CAST(lmm_gar.retire_le AS TEXT) AS retire_le, CAST(lmm_gar.retire_par AS TEXT) AS retire_par
                 FROM listes_manuelles_membres lmm_gar
                 WHERE lmm_gar.workspace_id = ? AND lmm_gar.{$colonne} = ? AND lmm_gar.retire_le IS NOT NULL
                   AND EXISTS (SELECT 1 FROM listes_manuelles_membres lmm_abs
                               WHERE lmm_abs.workspace_id = lmm_gar.workspace_id AND lmm_abs.{$colonne} = ?
                                 AND lmm_abs.liste_id = lmm_gar.liste_id AND lmm_abs.retire_le IS NULL{$vivante})
                 ORDER BY lmm_gar.id
                 FOR UPDATE OF lmm_gar",
                [$ws, $p['garde'], $p['absorbee']],
            );
            foreach ($lignes as $l) {
                if (! $l instanceof stdClass) {
                    continue;
                }
                DB::update(
                    'UPDATE listes_manuelles_membres SET retire_le = NULL, retire_par = NULL WHERE workspace_id = ? AND id = ?',
                    [$ws, (int) $l->id],
                );
                $journal[] = [
                    'id' => (int) $l->id,
                    'retire_le' => (string) $l->retire_le,
                    'retire_par' => $l->retire_par === null ? null : (string) $l->retire_par,
                ];
            }
        }

        return $journal;
    }

    /**
     * Déplace sur l'homonyme de la fiche gardée les appartenances d'une
     * personne VIVANTE de la fiche absorbée, dans les listes où l'homonyme
     * n'a aucune ligne.
     *
     * @param  list<array{absorbee: int, garde: int}>  $paires
     * @return list<array{id: int, de: int, vers: int}>
     */
    private function reporterPersonnes(string $ws, array $paires): array
    {
        $journal = [];
        foreach ($paires as $p) {
            $lignes = DB::select(
                'UPDATE listes_manuelles_membres lmm_abs SET contact_id = ?
                 WHERE lmm_abs.workspace_id = ? AND lmm_abs.contact_id = ?
                   AND EXISTS (SELECT 1 FROM contacts rp_ct WHERE rp_ct.id = lmm_abs.contact_id AND rp_ct.deleted_at IS NULL)
                   AND NOT EXISTS (SELECT 1 FROM listes_manuelles_membres lmm_gar WHERE lmm_gar.contact_id = ?
                                   AND lmm_gar.liste_id = lmm_abs.liste_id)
                 RETURNING lmm_abs.id',
                [$p['garde'], $ws, $p['absorbee'], $p['garde']],
            );
            foreach ($this->ids($lignes, 'id') as $id) {
                $journal[] = ['id' => $id, 'de' => $p['absorbee'], 'vers' => $p['garde']];
            }
        }

        return $journal;
    }

    /**
     * La fiche porte-t-elle le tag de provenance de la presse ? (corbeille comprise)
     *
     * ⚠️ Ce n'est PAS `QualificationPresse::estFichePresse`, et c'est voulu
     * (relecture A09 de #268) : celle-ci ignore la corbeille (une fiche
     * absorbée y est) et répond « presse » dès qu'une ligne `media` est
     * rattachée — elle bloquerait la fusion automatique de ~30 000 fiches Sirene
     * (productions audiovisuelles, extractions NAF) que rien ne protège. Ici, la
     * question est la PROTECTION posée par l'harmonisation : le tag, seul.
     */
    private function estFichePresse(string $ws, int $companyId): bool
    {
        return DB::table('company_tag')->join('tags', 'tags.id', '=', 'company_tag.tag_id')
            ->where('company_tag.workspace_id', $ws)->where('company_tag.company_id', $companyId)
            ->where('tags.slug', FichesProtegees::TAG_PRESSE)->exists();
    }

    private function estProtegee(string $ws, int $companyId): bool
    {
        // Corbeille comprise, volontairement : la question porte sur les
        // étiquettes de la fiche, pas sur sa visibilité.
        $r = DB::selectOne(
            'SELECT NOT ' . FichesProtegees::conditionSql('pr_c.id') . ' AS protegee
             FROM companies pr_c WHERE pr_c.workspace_id = ? AND pr_c.id = ?',
            [$ws, $companyId],
        );

        return $r instanceof stdClass && (bool) $r->protegee;
    }

    /** La source est-elle une source de collecte du registre, autre que l'INSEE ? */
    public function vientDUneCollecte(?string $source): bool
    {
        if ($source === null || $source === 'insee') {
            return false;
        }
        if ($this->sourcesCollecte === null) {
            $this->sourcesCollecte = [];
            foreach (DB::table('scraping_sources')->pluck('slug') as $slug) {
                $this->sourcesCollecte[(string) $slug] = true;
            }
        }

        return isset($this->sourcesCollecte[$source]);
    }

    /**
     * @return array{siren: ?string, country_code: ?string, foreign_id: ?string, nom: ?string, cp: ?string, domaine: ?string, source: ?string}
     */
    public static function pourPreuve(stdClass $fiche): array
    {
        return [
            'siren' => self::texte($fiche->siren ?? null),
            'country_code' => self::texte($fiche->country_code ?? null),
            'foreign_id' => self::texte($fiche->foreign_id ?? null),
            'nom' => self::texte($fiche->denomination_normalized ?? null),
            'cp' => Rapprochement::codePostal(self::texte($fiche->postcode ?? null)),
            'domaine' => Rapprochement::domaineSite(self::texte($fiche->website ?? null)),
            'source' => self::texte($fiche->discovery_source ?? null),
        ];
    }

    private function mesurerVerrous(): void
    {
        $v = DB::selectOne(
            "SELECT count(*) AS n, count(*) FILTER (WHERE locktype = 'transactionid') AS tx FROM pg_locks WHERE pid = pg_backend_pid()",
        );
        if ($v instanceof stdClass) {
            $this->verrousMax = max($this->verrousMax, (int) $v->n);
            $this->verrousTxMax = max($this->verrousTxMax, (int) $v->tx);
        }
    }

    /** @param  array<string, mixed>  $details */
    private function auditer(string $ws, ?string $userId, string $operateur, string $evenement, array $details, string $resume): void
    {
        $this->audit->record([
            'workspace_id' => $ws,
            'user_id' => $userId,
            'method' => $evenement,
            'path' => 'doublons — ' . $resume,
            'status' => 200,
            'ip' => null,
            'user_agent' => 'doublons ' . $operateur,
            'payload_hash' => hash('sha256', json_encode($details, JSON_THROW_ON_ERROR)),
        ]);
    }

    /**
     * @param  array<int, mixed>  $lignes
     * @return list<int>
     */
    private function ids(array $lignes, string $colonne): array
    {
        $ids = [];
        foreach ($lignes as $l) {
            if ($l instanceof stdClass) {
                $ids[] = (int) $l->{$colonne};
            }
        }
        sort($ids);

        return $ids;
    }

    /** @return list<int> */
    private static function liste(mixed $valeur): array
    {
        return is_array($valeur) ? array_values(array_map(static fn (mixed $v): int => (int) $v, $valeur)) : [];
    }

    /** @param  list<int>  $ids */
    private static function tableau(array $ids): string
    {
        return '{' . implode(',', $ids) . '}';
    }

    private static function texte(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    /**
     * E1 — la preuve « nom, code postal et site » ne vaut que si elle désigne
     * UNE seule fiche : une autre fiche à SIREN qui la satisferait aussi rend
     * la fusion ambiguë (lue par `idx_companies_denom_btree`).
     */
    private function autreCandidatCertain(string $ws, string $motif, int $gardeId, stdClass $absorbee): bool
    {
        if ($motif !== Rapprochement::NOM_CP_SITE) {
            return false;
        }
        $autres = DB::select(
            'SELECT ac.id, ac.siren, ac.country_code, ac.foreign_id, ac.denomination_normalized, ac.postcode, ac.website, ac.discovery_source
             FROM companies ac
             WHERE ac.workspace_id = ? AND ac.denomination_normalized = ? AND ac.id NOT IN (?, ?)
               AND ac.deleted_at IS NULL AND ac.siren IS NOT NULL
             ORDER BY ac.id
             LIMIT 51',
            [$ws, (string) $absorbee->denomination_normalized, $gardeId, (int) $absorbee->id],
        );
        // Plus de 50 homonymes : l'unicité ne se vérifie pas — ambigu, jamais
        // « pas d'autre candidat ».
        if (count($autres) > 50) {
            return true;
        }
        $preuveAbsorbee = self::pourPreuve($absorbee);
        foreach ($autres as $autre) {
            if ($autre instanceof stdClass && Rapprochement::preuveCertaine($motif, self::pourPreuve($autre), $preuveAbsorbee, true)) {
                return true;
            }
        }

        return false;
    }

    private static function vide(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }
}
