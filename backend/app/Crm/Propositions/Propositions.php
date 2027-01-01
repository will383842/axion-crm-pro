<?php

namespace App\Crm\Propositions;

use App\Crm\FichesProtegees;
use App\Crm\Insee\MiseAJourMensuelle;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\GardeCoordonnees;
use App\Crm\Pharmacies\ContactsOsm;
use App\Crm\Pharmacies\ImportFiness;
use App\Crm\Pharmacies\TelephonesFiness;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\TraceLectureAdresse;
use App\Crm\Taxonomy;
use App\Http\Controllers\Api\Crm\ATraiterController;
use App\Models\Company;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

/**
 * FILE DE PROPOSITIONS (N13, 03/10/2026) — la règle, écrite UNE fois.
 *
 * Une information venue d'un TIERS (`apporteur`, `commercial`, `societe` —
 * `Taxonomy::FIELD_ORIGINS_TIERS`, futur canal Axion Partners) n'écrase
 * JAMAIS une valeur déjà présente sur une fiche :
 *
 *  - information vide → rien (un tiers qui ne dit rien n'efface rien) ;
 *  - valeur identique → rien ;
 *  - champ vide ET non protégé → rempli directement, `field_origins` note
 *    l'origine tiers ;
 *  - sinon → PROPOSITION en attente (`propositions_champs`), la fiche reste
 *    intacte. Le propriétaire (rôle owner) l'accepte ou la refuse.
 *
 * Un champ est PROTÉGÉ quand la personne l'a déclaré elle-même
 * (`field_origins` = `declared` : « le DÉCLARÉ gagne », une valeur tiers n'est
 * jamais une déclaration) ou quand la fiche est protégée
 * (`FichesProtegees` ; pour une personne, son entreprise) : un tel champ
 * n'est JAMAIS rempli par un automatisme, même vide — il devient une
 * proposition, et seul un humain décide.
 *
 * Accepter : la valeur est écrite, `field_origins` prend l'origine tiers, la
 * décision est tracée (proposition figée + journal d'audit chaîné). Refuser :
 * la fiche ne bouge pas, seule la décision est tracée. Le journal ne recopie
 * AUCUNE valeur (ni l'ancienne ni la nouvelle) : seulement le numéro, la
 * fiche et le champ.
 *
 * ACCEPTER EST UN « COMPARER PUIS ÉCRIRE » (relectures #316) : une
 * proposition affirme un état (« la fiche disait X, le tiers dit Y »). L'écran
 * envoie l'EMPREINTE de ce qu'il a montré (`empreinte()` : valeur du champ et
 * origine de cette valeur) ; si la fiche ne la porte plus, rien n'est écrit
 * (`FicheModifiee`, 409 « rechargez »). La valeur RÉELLEMENT remplacée est
 * gardée avec la décision (`valeur_remplacee`). La proposition et la fiche
 * sont verrouillées dans la même transaction : deux décisions simultanées
 * (double clic, deux propositions sur un même champ) se suivent, et la
 * seconde trouve l'état changé.
 *
 * UNE VALEUR OPPOSÉE N'EST JAMAIS ÉCRITE : un téléphone ou une adresse opposés
 * depuis la proposition sont refusés à l'acceptation (`PropositionImpossible`,
 * 409) ; oppositions illisibles : refusés aussi. « Refuser » reste possible.
 * Organisation opposée par son seul SIREN : ni téléphone, ni adresse, ni site,
 * à la proposition (`IGNOREE`) comme à l'acceptation.
 *
 * Une seule voie accepte sans passer par le propriétaire : `appliquerValidee()`,
 * pour un complément d'entreprise déjà validé dans la console du site.
 *
 * ⚠️ HORS DE CETTE FILE, POUR TOUJOURS : ce que Partners DÉCIDE (« ne pas
 * démarcher », « occupée jusqu'au », antériorité). Ces règles s'appliquent
 * telles quelles — Partners décide, le CRM reflète — et ne passent JAMAIS par
 * une acceptation du propriétaire. Cette file ne porte que des VALEURS de
 * fiche. Avant de brancher le canal, `CHAMPS` devra correspondre champ par
 * champ aux clés de `crm-pro.ts` (INT-T68-P).
 */
final class Propositions
{
    public const ENTREPRISE = 'entreprise';

    public const PERSONNE = 'personne';

    /** @var list<string> */
    public const ORIGINES = Taxonomy::FIELD_ORIGINS_TIERS;

    /**
     * Les origines d'un AUTOMATISME du CRM (04/10/2026) : elles n'entrent dans
     * la file que par `proposerAutomatisme()`, jamais par `proposer()`.
     *
     * @var list<string>
     */
    public const ORIGINES_AUTOMATISMES = Taxonomy::FIELD_ORIGINS_AUTOMATISMES;

    /** L'adresse affichée sur un site vérifié (`crm:entreprises:email-site-verifie`). */
    public const ORIGINE_SITE_VERIFIE = 'site-verifie';

    /**
     * L'annuaire officiel de l'administration (Service-public / DILA, licence
     * ouverte) — `crm:public:annuaire-officiel`. Ce n'est PAS un tiers : une
     * source publique OFFICIELLE. Elle n'ouvre une proposition que pour une
     * valeur EN CONFLIT avec la fiche (`proposerSourceOfficielle`), jamais
     * par `proposer()`.
     */
    public const ORIGINE_ANNUAIRE = 'annuaire-service-public';

    /**
     * Toutes les origines admises par le CHECK
     * `propositions_champs_origine_check` : tiers, automatismes du CRM et
     * sources officielles. Source UNIQUE : les migrations posent l'union de
     * ce qui est en base et de leur valeur, le test du socle compare à elle.
     *
     * @var list<string>
     */
    public const ORIGINES_EN_BASE = [...self::ORIGINES, ...self::ORIGINES_AUTOMATISMES, self::ORIGINE_ANNUAIRE];

    /**
     * Champs que SEULE une source officielle peut proposer, en plus de
     * `CHAMPS` : l'adresse générique et le site d'une entreprise. Accepter le
     * site de l'annuaire pose aussi `website_method` = l'origine : un site
     * officiel n'est pas un site deviné (`SiteFiable`). L'adresse, elle, suit
     * le circuit normal d'éligibilité (`EligibiliteAdresse`) : rien ne la
     * marque vérifiée.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    public const CHAMPS_SOURCES_OFFICIELLES = [
        self::ORIGINE_ANNUAIRE => [
            self::ENTREPRISE => [
                'phone' => 'Téléphone',
                'email_generic' => 'E-mail générique',
                'website' => 'Site web',
            ],
        ],
    ];

    /** @var list<string> */
    public const STATUTS = ['en_attente', 'acceptee', 'refusee', 'effacee'];

    /** Le marqueur posé par l'effacement RGPD (art. 17) à la place d'une valeur. */
    public const EFFACE = '[effacé]';

    // Résultats de `proposer()`.
    public const IGNOREE = 'ignoree';

    public const IDENTIQUE = 'identique';

    public const REMPLI = 'rempli';

    public const PROPOSEE = 'proposee';

    public const DEJA_PROPOSEE = 'deja_proposee';

    /** Résultat propre à `appliquerValidee()` : la valeur différente a été écrite et la proposition acceptée. */
    public const APPLIQUEE = 'appliquee';

    /**
     * `decidee_par` d'une proposition validée HORS du CRM (console du site) : l'identifiant nul, qui ne désigne AUCUN
     * utilisateur (la colonne n'a pas de clé étrangère et le CHECK la veut remplie). Le journal d'audit, lui, a
     * `user_id` NULL et le motif « validée dans la console du site ».
     */
    public const SANS_PERSONNE = '00000000-0000-0000-0000-000000000000';

    /**
     * Les marques sous lesquelles une ADRESSE en place peut être remplacée. Les officiels en posent aussi sans aucune
     * marque (`FusionFicheInsee`, annuaire du waterfall, FINESS) : sans marque connue, on ne sait pas, on attend.
     *
     * @var list<string>
     */
    private const MARQUES_NON_OFFICIELLES = [
        'collected', 'scraped', 'federations-2026', ContactsOsm::SOURCE, ...Taxonomy::FIELD_ORIGINS_TIERS,
    ];

    /**
     * Origines de champ qu'un complément ne remplace jamais sans regard humain, en plus de `protege()` : le dossier
     * client de la console du site (saisi à la main) et les sources officielles.
     *
     * @var list<string>
     */
    private const ORIGINES_SAISIES_OU_OFFICIELLES = [
        Taxonomy::FIELD_ORIGIN_CONSOLE, MiseAJourMensuelle::ORIGINE, self::ORIGINE_ANNUAIRE, ImportFiness::SOURCE,
    ];

    /** La table de chaque type de fiche. */
    private const TABLES = [
        self::ENTREPRISE => 'companies',
        self::PERSONNE => 'contacts',
    ];

    /**
     * Les champs qu'un tiers peut renseigner, avec leur libellé à l'écran.
     *
     * Volontairement absents : les identifiants (SIREN, nom et prénom d'une
     * personne, qui fondent son empreinte de doublon), l'adresse e-mail d'une
     * personne, l'e-mail générique et le site d'une entreprise — chacun porte
     * sa propre vérification (adresse vérifiée, sites en quarantaine) qu'une
     * écriture ici contournerait.
     *
     * @var array<string, array<string, string>>
     */
    public const CHAMPS = [
        self::ENTREPRISE => [
            'denomination' => 'Nom',
            'address' => 'Adresse',
            'postcode' => 'Code postal',
            'city' => 'Ville',
            'phone' => 'Téléphone',
            'linkedin_url' => 'Page LinkedIn',
        ],
        self::PERSONNE => [
            'title' => 'Fonction',
            'role' => 'Rôle',
            'phone' => 'Téléphone',
            'linkedin_url' => 'Profil LinkedIn',
        ],
    ];

    /**
     * Les champs qu'un AUTOMATISME peut proposer (`proposerAutomatisme()`),
     * jamais un tiers : l'e-mail générique relevé sur un site VÉRIFIÉ (SIREN
     * prouvé) — c'est cette preuve qui manque à un tiers — et, depuis V3-15,
     * le site web et le téléphone. Une proposition de ces champs ne vient que
     * d'une origine de `ORIGINES_AUTOMATISMES`. Accepter un site proposé par un
     * automatisme ne le rend PAS vérifié (`siteAccepteNonVerifie()`).
     *
     * @var array<string, array<string, string>>
     */
    public const CHAMPS_AUTOMATISMES = [
        self::ENTREPRISE => [
            'email_generic' => 'E-mail générique',
            'website' => 'Site web',
            'phone' => 'Téléphone',
        ],
    ];

    /**
     * Champs TOUJOURS proposés, jamais remplis directement, même vides :
     * `contacts.role` choisit les destinataires des campagnes (filtre
     * `fonctions` de `ReglageDestinataires`, REQ-CAM-079) — un tiers ne fait
     * pas entrer ou sortir une personne d'une campagne sans regard humain.
     *
     * @var array<string, list<string>>
     */
    private const TOUJOURS_PROPOSES = [
        self::PERSONNE => ['role'],
    ];

    /** Longueur maximale d'une valeur reçue (le CHECK de la table en borne 2 000). */
    private const LONGUEUR_MAX = 2000;

    /** @var array<string, int> */
    private const LONGUEURS_MAX_CHAMP = [
        'phone' => 40,
        'postcode' => 10,
    ];

    private const LONGUEUR_MAX_REFERENCE = 200;

    public function __construct(private readonly AuditHashChain $audit) {}

    public static function libelleChamp(string $entite, string $champ): string
    {
        foreach (self::CHAMPS_SOURCES_OFFICIELLES as $champs) {
            if (isset($champs[$entite][$champ])) {
                return $champs[$entite][$champ];
            }
        }

        return self::CHAMPS[$entite][$champ] ?? self::CHAMPS_AUTOMATISMES[$entite][$champ] ?? $champ;
    }

    /**
     * Une valeur relevée par un AUTOMATISME du CRM, pour un champ de fiche
     * qui porte DÉJÀ une valeur (ou que l'automatisme ne doit pas remplir :
     * champ déclaré, fiche protégée). Elle n'écrit JAMAIS sur la fiche :
     * c'est l'appelant qui décide de remplir un champ vide, avec ses propres
     * gardes ; ici, la valeur n'entre que dans la file, et seul le
     * propriétaire décide.
     *
     * @return self::IGNOREE|self::IDENTIQUE|self::PROPOSEE|self::DEJA_PROPOSEE
     *
     * @throws InvalidArgumentException fiche, champ ou origine inconnus
     */
    public function proposerAutomatisme(
        string $workspaceId,
        string $entite,
        int $entiteId,
        string $champ,
        ?string $valeur,
        string $origine,
        ?string $reference = null,
    ): string {
        $table = self::TABLES[$entite] ?? throw new InvalidArgumentException('Type de fiche inconnu : ' . json_encode($entite));
        if (! in_array($origine, self::ORIGINES_AUTOMATISMES, true) && ! self::siteDUnApporteur($entite, $champ, $origine)) {
            throw new InvalidArgumentException('Origine d\'automatisme inconnue : ' . json_encode($origine));
        }
        if (! array_key_exists($champ, self::CHAMPS_AUTOMATISMES[$entite] ?? [])) {
            throw new InvalidArgumentException('Champ non proposable par un automatisme : ' . json_encode($champ));
        }
        $valeur = $valeur === null ? '' : trim($valeur);
        if ($valeur === '') {
            return self::IGNOREE;
        }
        $max = self::LONGUEURS_MAX_CHAMP[$champ] ?? self::LONGUEUR_MAX;
        if (mb_strlen($valeur) > $max) {
            throw new InvalidArgumentException("Valeur trop longue pour {$champ} (au plus {$max} caractères).");
        }
        // Une référence trop longue (adresse de page) n'empêche pas la
        // proposition : elle n'est simplement pas gardée.
        $reference = $reference === null || trim($reference) === '' || mb_strlen(trim($reference)) > self::LONGUEUR_MAX_REFERENCE ? null : trim($reference);

        $resultat = WorkspaceContext::run($workspaceId, fn (): string => DB::transaction(function () use (
            $workspaceId,
            $entite,
            $table,
            $entiteId,
            $champ,
            $valeur,
            $origine,
            $reference,
        ): string {
            $fiche = DB::table($table)
                ->where('workspace_id', $workspaceId)
                ->where('id', $entiteId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first(['id', $champ, $entite === self::ENTREPRISE ? 'siren' : 'company_id']);
            if (! $fiche instanceof stdClass) {
                throw new InvalidArgumentException("Fiche {$entite} {$entiteId} introuvable dans cet espace.");
            }
            $actuelle = self::texte($fiche->{$champ} ?? null);
            if ($actuelle !== null && self::memeValeur($champ, $actuelle, $valeur)) {
                return self::IDENTIQUE;
            }
            if (self::organisationOpposee($workspaceId, $entite, $fiche, $champ)) {
                return self::IGNOREE;
            }

            $inseree = DB::table('propositions_champs')->insertOrIgnore([
                'workspace_id' => $workspaceId,
                'entite' => $entite,
                'entite_id' => $entiteId,
                'champ' => $champ,
                'valeur_actuelle' => $actuelle,
                'valeur_proposee' => $valeur,
                'origine' => $origine,
                'reference_externe' => $reference,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $inseree > 0 ? self::PROPOSEE : self::DEJA_PROPOSEE;
        }));

        if ($resultat === self::PROPOSEE) {
            self::oublierApresCommit($workspaceId);
        }

        return $resultat;
    }

    /** Une proposition identique (même fiche, champ et valeur) attend-elle déjà ? Lecture seule. */
    public static function dejaEnAttente(string $workspaceId, string $entite, int $entiteId, string $champ, string $valeur): bool
    {
        return DB::table('propositions_champs')
            ->where('workspace_id', $workspaceId)
            ->where('entite', $entite)
            ->where('entite_id', $entiteId)
            ->where('champ', $champ)
            ->where('statut', 'en_attente')
            ->whereRaw('md5(valeur_proposee) = md5(?)', [trim($valeur)])
            ->exists();
    }

    /**
     * Le champ peut-il être écrit par l'acceptation d'une proposition de
     * cette origine ? Trois familles : les champs de tous (`CHAMPS`), ceux
     * d'une source officielle (`CHAMPS_SOURCES_OFFICIELLES[$origine]`) et
     * ceux d'un automatisme du CRM (`CHAMPS_AUTOMATISMES`, origine de
     * `ORIGINES_AUTOMATISMES` seulement).
     */
    public static function champAdmis(string $entite, string $champ, string $origine): bool
    {
        return array_key_exists($champ, self::CHAMPS[$entite] ?? [])
            || array_key_exists($champ, self::CHAMPS_SOURCES_OFFICIELLES[$origine][$entite] ?? [])
            || (in_array($origine, self::ORIGINES_AUTOMATISMES, true)
                && array_key_exists($champ, self::CHAMPS_AUTOMATISMES[$entite] ?? []))
            || self::siteDUnApporteur($entite, $champ, $origine);
    }

    /**
     * Seule exception pour un tiers : le site d'un apporteur que la quarantaine empêche d'écrire (`AppliquerEnrichissement`). Accepté, il
     * suit `siteAccepteNonVerifie()` : il reste non vérifié et ne libère personne.
     */
    private static function siteDUnApporteur(string $entite, string $champ, string $origine): bool
    {
        return $entite === self::ENTREPRISE && $champ === 'website' && $origine === 'apporteur';
    }

    /**
     * Toutes les colonnes qu'une proposition peut viser pour ce type de fiche
     * (tiers, automatismes et sources officielles) — l'écran les lit pour
     * l'empreinte.
     *
     * @return list<string>
     */
    public static function colonnesProposables(string $entite): array
    {
        $colonnes = array_merge(array_keys(self::CHAMPS[$entite] ?? []), array_keys(self::CHAMPS_AUTOMATISMES[$entite] ?? []));
        foreach (self::CHAMPS_SOURCES_OFFICIELLES as $champs) {
            $colonnes = array_merge($colonnes, array_keys($champs[$entite] ?? []));
        }

        return array_values(array_unique($colonnes));
    }

    /**
     * Une valeur d'une SOURCE OFFICIELLE (annuaire de l'administration) EN
     * CONFLIT avec la fiche : jamais écrite, une proposition est ouverte. À
     * appeler dans la transaction (et le contexte d'espace) de l'appelant.
     *
     * Une valeur déjà proposée par la même source pour le même champ — en
     * attente OU déjà refusée par le propriétaire — n'en ouvre pas une
     * nouvelle : un refus n'est pas reposé chaque mois.
     *
     * @return self::PROPOSEE|self::DEJA_PROPOSEE
     *
     * @throws InvalidArgumentException origine ou champ inconnus
     */
    public static function proposerSourceOfficielle(
        string $workspaceId,
        string $entite,
        int $entiteId,
        string $champ,
        ?string $valeurActuelle,
        string $valeurProposee,
        string $origine,
        ?string $referenceExterne = null,
    ): string {
        if (! isset(self::CHAMPS_SOURCES_OFFICIELLES[$origine][$entite][$champ])) {
            throw new InvalidArgumentException('Champ ou origine officielle inconnus : ' . json_encode([$origine, $entite, $champ]));
        }
        $valeurProposee = trim($valeurProposee);
        if ($valeurProposee === '' || mb_strlen($valeurProposee) > (self::LONGUEURS_MAX_CHAMP[$champ] ?? self::LONGUEUR_MAX)) {
            throw new InvalidArgumentException("Valeur proposée vide ou trop longue pour {$champ}.");
        }
        $actuelle = self::texte($valeurActuelle);
        if ($actuelle !== null && mb_strlen($actuelle) > self::LONGUEUR_MAX) {
            $actuelle = mb_substr($actuelle, 0, self::LONGUEUR_MAX);
        }
        $reference = $referenceExterne === null || trim($referenceExterne) === '' ? null : mb_substr(trim($referenceExterne), 0, self::LONGUEUR_MAX_REFERENCE);

        $dejaVue = DB::table('propositions_champs')
            ->where('workspace_id', $workspaceId)
            ->where('entite', $entite)
            ->where('entite_id', $entiteId)
            ->where('champ', $champ)
            ->where('origine', $origine)
            ->whereIn('statut', ['en_attente', 'refusee'])
            ->whereRaw('md5(valeur_proposee) = md5(?)', [$valeurProposee])
            ->exists();
        if ($dejaVue) {
            return self::DEJA_PROPOSEE;
        }

        $inseree = DB::table('propositions_champs')->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'entite' => $entite,
            'entite_id' => $entiteId,
            'champ' => $champ,
            'valeur_actuelle' => $actuelle,
            'valeur_proposee' => $valeurProposee,
            'origine' => $origine,
            'reference_externe' => $reference,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($inseree > 0) {
            self::oublierApresCommit($workspaceId);
        }

        return $inseree > 0 ? self::PROPOSEE : self::DEJA_PROPOSEE;
    }

    /**
     * Une information venue d'un tiers pour un champ d'une fiche.
     *
     * @return self::IGNOREE|self::IDENTIQUE|self::REMPLI|self::PROPOSEE|self::DEJA_PROPOSEE
     *
     * @throws InvalidArgumentException fiche, champ ou origine inconnus
     */
    public function proposer(
        string $workspaceId,
        string $entite,
        int $entiteId,
        string $champ,
        ?string $valeur,
        string $origine,
        ?string $referenceExterne = null,
    ): string {
        $table = self::TABLES[$entite] ?? throw new InvalidArgumentException('Type de fiche inconnu : ' . json_encode($entite));
        if (! array_key_exists($champ, self::CHAMPS[$entite])) {
            throw new InvalidArgumentException('Champ non proposable : ' . json_encode($champ));
        }
        if (! in_array($origine, self::ORIGINES, true)) {
            throw new InvalidArgumentException('Origine tiers inconnue : ' . json_encode($origine));
        }
        $valeur = $valeur === null ? '' : trim($valeur);
        if ($valeur === '') {
            return self::IGNOREE;
        }
        // Bornée dès l'entrée : au-delà, le CHECK de la table lèverait une
        // erreur SQL, et le remplissage écrirait sans borne sur la fiche.
        $max = self::LONGUEURS_MAX_CHAMP[$champ] ?? self::LONGUEUR_MAX;
        if (mb_strlen($valeur) > $max) {
            throw new InvalidArgumentException("Valeur trop longue pour {$champ} (au plus {$max} caractères).");
        }
        $reference = $referenceExterne === null || trim($referenceExterne) === '' ? null : trim($referenceExterne);
        if ($reference !== null && mb_strlen($reference) > self::LONGUEUR_MAX_REFERENCE) {
            throw new InvalidArgumentException('Référence externe trop longue (au plus ' . self::LONGUEUR_MAX_REFERENCE . ' caractères).');
        }

        $resultat = WorkspaceContext::run($workspaceId, fn (): string => DB::transaction(function () use (
            $workspaceId,
            $entite,
            $table,
            $entiteId,
            $champ,
            $valeur,
            $origine,
            $reference,
        ): string {
            $fiche = DB::table($table)
                ->where('workspace_id', $workspaceId)
                ->where('id', $entiteId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();
            if (! $fiche instanceof stdClass) {
                throw new InvalidArgumentException("Fiche {$entite} {$entiteId} introuvable dans cet espace.");
            }

            // La commune affichée est `city_name` d'abord : ville vide, c'est elle la valeur en place.
            $actuelle = self::texte($fiche->{$champ} ?? null) ?? ($champ === 'city' ? self::texte($fiche->city_name ?? null) : null);
            if ($actuelle !== null && self::comparable($champ, $actuelle) === self::comparable($champ, $valeur)) {
                return self::IDENTIQUE;
            }
            if (self::organisationOpposee($workspaceId, $entite, $fiche, $champ)) {
                return self::IGNOREE;
            }

            $origines = self::origines($fiche->field_origins ?? null);
            if ($actuelle === null && ! in_array($champ, self::TOUJOURS_PROPOSES[$entite] ?? [], true) && ! $this->protege($entite, $fiche, $champ, $origines)) {
                // Remplir écrit sans regard humain : le numéro est relu ici. Oppositions illisibles : l'exception remonte, rien n'est écrit.
                $entreprise = $entite === self::ENTREPRISE ? $entiteId : ($fiche->company_id === null ? null : (int) $fiche->company_id);
                if ($champ === 'phone' && GardeCoordonnees::filtrer($workspaceId, [], [$valeur], null, null, $entreprise)['numeros'] === []) {
                    return self::IGNOREE;
                }
                $origines[$champ] = $origine;
                DB::table($table)->where('id', $entiteId)->update([
                    $champ => $valeur,
                    'field_origins' => json_encode($origines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
                self::suivreRefus($workspaceId, $entite, $fiche, [$champ => $valeur]);

                return self::REMPLI;
            }

            $inseree = DB::table('propositions_champs')->insertOrIgnore([
                'workspace_id' => $workspaceId,
                'entite' => $entite,
                'entite_id' => $entiteId,
                'champ' => $champ,
                'valeur_actuelle' => $actuelle,
                'valeur_proposee' => $valeur,
                'origine' => $origine,
                'reference_externe' => $reference,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $inseree > 0 ? self::PROPOSEE : self::DEJA_PROPOSEE;
        }));

        if ($resultat === self::PROPOSEE) {
            self::oublierApresCommit($workspaceId);
        }

        return $resultat;
    }

    /**
     * Un complément d'ENTREPRISE déjà validé par une personne dans la console du site (décision du 27/12/2026) : une
     * seule validation. Champ vide : comme `proposer()`. Valeur différente : proposition écrite (l'ancienne valeur reste
     * lisible) puis acceptée aussitôt par le même chemin que `accepter()`.
     *
     * Restent EN ATTENTE, sans rien écraser : champ protégé (`protege()` : déclaré, corrigé à la main, fiche protégée),
     * saisi dans le dossier client ou venu d'une source officielle (`saisieOuOfficielle()`), organisation opposée,
     * numéro opposé, reçu OU en place. Une valeur déjà refusée pour ce champ n'est ni reproposée ni appliquée ; une
     * référence déjà validée avec cette valeur (renvoi) non plus ; une valeur écartée par une demande d'effacement
     * (`propositions_champs_ecartees`) jamais. La même valeur DÉJÀ en attente, de la même origine, est celle qu'on
     * accepte ; si une garde la retient, `DEJA_PROPOSEE`.
     *
     * @return self::IGNOREE|self::IDENTIQUE|self::REMPLI|self::APPLIQUEE|self::PROPOSEE|self::DEJA_PROPOSEE
     */
    public function appliquerValidee(
        string $workspaceId,
        int $entrepriseId,
        string $champ,
        string $valeur,
        string $origine,
        string $referenceExterne,
        DateTimeImmutable $emisLe,
    ): string {
        $valeur = trim($valeur);

        return WorkspaceContext::run($workspaceId, fn (): string => DB::transaction(function () use (
            $workspaceId,
            $entrepriseId,
            $champ,
            $valeur,
            $origine,
            $referenceExterne,
            $emisLe,
        ): string {
            $lire = static fn (): ?object => DB::table('companies')
                ->where('workspace_id', $workspaceId)
                ->where('id', $entrepriseId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();
            $lire(); // verrou de la fiche avant de lire ses décisions passées
            // Les décisions d'une fiche absorbée suivent la fiche gardée.
            $fiches = self::avecAbsorbees($workspaceId, $entrepriseId);
            $plusAncien = self::noterEmission($workspaceId, $entrepriseId, $fiches, $champ, $emisLe);

            $decidees = DB::table('propositions_champs')
                ->where('workspace_id', $workspaceId)
                ->where('entite', self::ENTREPRISE)
                ->whereIn('entite_id', $fiches)
                ->where('champ', $champ)
                ->whereIn('statut', ['acceptee', 'refusee'])
                ->get(['statut', 'valeur_proposee', 'reference_externe']);
            foreach ($decidees as $d) {
                if (($d->statut === 'refusee' || $d->reference_externe === $referenceExterne)
                    && self::memeValeur($champ, (string) $d->valeur_proposee, $valeur)) {
                    return self::IGNOREE;
                }
            }

            $ecartees = DB::table('propositions_champs as p')
                ->join('propositions_champs_ecartees as e', 'e.proposition_id', '=', 'p.id')
                ->where('p.workspace_id', $workspaceId)
                ->where('p.entite', self::ENTREPRISE)
                ->whereIn('p.entite_id', $fiches)
                ->where('p.champ', $champ)
                ->pluck('p.valeur_proposee');
            foreach ($ecartees as $ecartee) {
                if (self::memeValeur($champ, (string) $ecartee, $valeur)) {
                    return self::DEJA_PROPOSEE;
                }
            }

            $resultat = $this->proposer($workspaceId, self::ENTREPRISE, $entrepriseId, $champ, $valeur, $origine, $referenceExterne);
            if ($resultat !== self::PROPOSEE && $resultat !== self::DEJA_PROPOSEE) {
                return $resultat;
            }

            $fiche = $lire();
            if ($plusAncien || ! $fiche instanceof stdClass
                || $this->protege(self::ENTREPRISE, $fiche, $champ, self::origines($fiche->field_origins ?? null))
                || self::saisieOuOfficielle($fiche, $champ)
                || self::originePerdueParFusion($workspaceId, $fiche, $champ)
                || ValeurOpposee::organisation($workspaceId, self::siren($workspaceId, self::ENTREPRISE, $fiche))) {
                return $resultat;
            }
            try {
                // La valeur reçue, puis celle en place : un numéro opposé ne disparaît pas sans regard humain.
                foreach (array_filter([$valeur, self::texte($fiche->{$champ} ?? null)]) as $numeroOuValeur) {
                    self::refuserSiOpposee($workspaceId, self::ENTREPRISE, $fiche, $champ, $numeroOuValeur);
                }
            } catch (PropositionImpossible) {
                return $resultat;
            }

            $enAttente = DB::table('propositions_champs')
                ->where('workspace_id', $workspaceId)
                ->where('entite', self::ENTREPRISE)
                ->where('entite_id', $entrepriseId)
                ->where('champ', $champ)
                ->where('statut', 'en_attente')
                ->whereRaw('md5(valeur_proposee) = md5(?)', [$valeur])
                ->first(['id', 'origine']);
            // Une autre origine garde sa propre validation.
            if (! $enAttente instanceof stdClass || $enAttente->origine !== $origine) {
                return $resultat;
            }
            $this->decider($workspaceId, (int) $enAttente->id, null, 'acceptee', self::empreinte(self::ENTREPRISE, $fiche, $champ));

            return self::APPLIQUEE;
        }));
    }

    /**
     * La fiche et celles qu'elle a absorbées (fusions en cours, en chaîne).
     *
     * @return list<int>
     */
    private static function avecAbsorbees(string $workspaceId, int $entrepriseId): array
    {
        return array_values(array_map(static fn (object $l): int => (int) ((array) $l)['fiche'], DB::select(
            'WITH RECURSIVE ch(fiche) AS (SELECT ?::bigint
                UNION SELECT ff.absorbee_id FROM fusions_fiches ff JOIN ch ON ff.garde_id = ch.fiche WHERE ff.workspace_id = ? AND ff.annulee_at IS NULL)
             SELECT fiche FROM ch',
            [$entrepriseId, $workspaceId],
        )));
    }

    /**
     * `companies.metadata.complements_emis_le` : par champ, la date d'émission du complément le plus récent reçu.
     *
     * @param  list<int>  $fiches  la fiche et ses absorbées
     * @return bool celui-ci est plus ancien : il ne remplace rien
     */
    private static function noterEmission(string $workspaceId, int $entrepriseId, array $fiches, string $champ, DateTimeImmutable $emisLe): bool
    {
        $emis = $emisLe->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        $connu = DB::table('companies')->where('workspace_id', $workspaceId)->whereIn('id', $fiches)
            ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)') // les absorbées sont à la corbeille
            ->selectRaw("max(metadata -> 'complements_emis_le' ->> ?) AS emis", [$champ])->value('emis');
        if ($connu !== null && strcmp($emis, (string) $connu) < 0) {
            return true;
        }
        DB::update(
            "UPDATE companies SET metadata = COALESCE(metadata, '{}'::jsonb) || jsonb_build_object('complements_emis_le',
                    COALESCE(metadata -> 'complements_emis_le', '{}'::jsonb) || jsonb_build_object(?::text, ?::text))
              WHERE workspace_id = ? AND id = ? AND jsonb_typeof(COALESCE(metadata, '{}'::jsonb)) = 'object'",
            [$champ, $emis, $workspaceId, $entrepriseId],
        );

        return false;
    }

    /**
     * Verrouille les propositions en attente d'une fiche, à appeler AVANT de verrouiller la fiche : même ordre que
     * l'acceptation humaine (`decider()` : proposition puis fiche), donc pas d'interblocage entre les deux.
     */
    public static function verrouillerEnAttente(string $workspaceId, int $entrepriseId): void
    {
        DB::table('propositions_champs')
            ->where('workspace_id', $workspaceId)
            ->where('entite', self::ENTREPRISE)
            ->where('entite_id', $entrepriseId)
            ->where('statut', 'en_attente')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * La valeur en place a été saisie à la main dans le dossier client, vient d'une source officielle, ou ne permet pas
     * de le savoir (adresse sans marque connue ; numéro FINESS, noté dans `metadata`).
     */
    private static function saisieOuOfficielle(stdClass $fiche, string $champ): bool
    {
        if (self::texte($fiche->{$champ} ?? null) === null && ($champ !== 'city' || self::texte($fiche->city_name ?? null) === null)) {
            return false;
        }
        $origine = self::origines($fiche->field_origins ?? null)[$champ] ?? null;
        $metadata = self::origines($fiche->metadata ?? null);
        if (in_array($champ, ['address', 'postcode', 'city'], true)) {
            // `metadata.siret` : l'INSEE a pu réécrire une valeur `collected` / `scraped` sans changer sa marque.
            return ! in_array($origine, self::MARQUES_NON_OFFICIELLES, true)
                || (in_array($origine, ['collected', 'scraped'], true) && array_key_exists('siret', $metadata));
        }
        if ($origine !== null) {
            return in_array($origine, self::ORIGINES_SAISIES_OU_OFFICIELLES, true);
        }

        return $champ === 'phone' && str_starts_with((string) ($metadata['telephone_source'] ?? ''), TelephonesFiness::SOURCE);
    }

    /**
     * Une fusion passée a pu recopier la valeur sans sa marque d'origine (ni `metadata.telephone_source`) : sans marque,
     * une valeur venue d'une fusion n'est jamais tenue pour sûre.
     */
    private static function originePerdueParFusion(string $workspaceId, stdClass $fiche, string $champ): bool
    {
        return self::texte($fiche->{$champ} ?? null) !== null
            && ! isset(self::origines($fiche->field_origins ?? null)[$champ])
            && DB::table('fusions_fiches')->where('workspace_id', $workspaceId)->where('garde_id', (int) $fiche->id)->whereNull('annulee_at')
                ->whereRaw("jsonb_exists(journal -> 'champs', ?)", [$champ])->exists();
    }

    /**
     * Le propriétaire accepte : la valeur proposée est écrite sur la fiche,
     * `field_origins` prend l'origine tiers, la décision est tracée.
     *
     * C'est une décision HUMAINE : elle vaut aussi pour un champ protégé —
     * mais seulement sur l'état que l'humain a VU : `$empreinteVue` est
     * l'`empreinte()` envoyée à l'écran avec la proposition.
     *
     * @throws PropositionIntrouvable
     * @throws FicheModifiee la fiche ne porte plus ce qui a été affiché
     * @throws PropositionImpossible déjà décidée, ou fiche disparue
     */
    public function accepter(string $workspaceId, int $propositionId, User $par, string $empreinteVue): void
    {
        $this->decider($workspaceId, $propositionId, $par, 'acceptee', $empreinteVue);
    }

    /**
     * Le propriétaire refuse : la fiche ne bouge pas, la décision est tracée.
     *
     * @throws PropositionIntrouvable
     * @throws PropositionDejaDecidee
     */
    public function refuser(string $workspaceId, int $propositionId, User $par): void
    {
        $this->decider($workspaceId, $propositionId, $par, 'refusee');
    }

    /**
     * L'empreinte de ce que l'écran montre pour un champ d'une fiche : sa
     * valeur ET l'origine de cette valeur (un champ devenu « déclaré par la
     * personne » change l'empreinte, même à valeur égale). HMAC à la clé de
     * l'application : elle ne laisse pas retrouver un numéro masqué à l'écran.
     */
    public static function empreinte(string $entite, stdClass $fiche, string $champ): string
    {
        $etat = [
            $entite,
            (int) $fiche->id,
            $champ,
            self::texte($fiche->{$champ} ?? null),
            self::origines($fiche->field_origins ?? null)[$champ] ?? null,
        ];

        return hash_hmac('sha256', json_encode($etat, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key'));
    }

    /** Le champ de cette fiche a-t-il été déclaré par la personne elle-même ? */
    public static function declare(stdClass $fiche, string $champ): bool
    {
        return in_array(self::origines($fiche->field_origins ?? null)[$champ] ?? null, Taxonomy::FIELD_ORIGINS_PROTEGEES, true);
    }

    /**
     * La valeur de la fiche n'est plus celle du jour de la proposition (valeur
     * comparée comme `proposer()` la compare).
     */
    public static function modifieeDepuis(stdClass $fiche, string $champ, ?string $valeurAuJourDeLaProposition): bool
    {
        $aujourdhui = self::texte($fiche->{$champ} ?? null);
        $alors = self::texte($valeurAuJourDeLaProposition);
        if ($aujourdhui === null || $alors === null) {
            return $aujourdhui !== $alors;
        }

        return self::comparable($champ, $aujourdhui) !== self::comparable($champ, $alors);
    }

    /** `$par` NULL : validée hors du CRM (`appliquerValidee()`), aucun utilisateur n'est désigné. */
    private function decider(string $workspaceId, int $propositionId, ?User $par, string $statut, ?string $empreinteVue = null): void
    {
        WorkspaceContext::run($workspaceId, fn () => DB::transaction(function () use ($workspaceId, $propositionId, $par, $statut, $empreinteVue): void {
            $p = DB::table('propositions_champs')
                ->where('workspace_id', $workspaceId)
                ->where('id', $propositionId)
                ->lockForUpdate()
                ->first();
            if (! $p instanceof stdClass) {
                throw new PropositionIntrouvable("Proposition {$propositionId} introuvable.");
            }
            if ($p->statut !== 'en_attente') {
                throw new PropositionDejaDecidee('Cette proposition a déjà été traitée.');
            }

            $entite = (string) $p->entite;
            $champ = (string) $p->champ;
            $remplacee = null;
            $originePrecedente = null;
            if ($statut === 'acceptee') {
                $table = self::TABLES[$entite] ?? throw new PropositionImpossible('Type de fiche inconnu.');
                if (! self::champAdmis($entite, $champ, (string) $p->origine)) {
                    throw new PropositionImpossible("Ce champ n'est plus modifiable par une proposition.");
                }
                $fiche = DB::table($table)
                    ->where('workspace_id', $workspaceId)
                    ->where('id', (int) $p->entite_id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();
                if (! $fiche instanceof stdClass) {
                    throw new PropositionImpossible("La fiche visée n'existe plus.");
                }
                // Comparer puis écrire, sous le verrou de la fiche : si elle ne
                // porte plus ce que l'humain a vu, rien n'est écrit.
                if ($empreinteVue === null || ! hash_equals(self::empreinte($entite, $fiche, $champ), $empreinteVue)) {
                    throw new FicheModifiee('La fiche a changé depuis l’affichage : rechargez la page avant de décider.');
                }
                self::refuserSiOpposee($workspaceId, $entite, $fiche, $champ, (string) $p->valeur_proposee);
                $remplacee = self::texte($fiche->{$champ} ?? null) ?? ($champ === 'city' ? self::texte($fiche->city_name ?? null) : null);
                $origines = self::origines($fiche->field_origins ?? null);
                $originePrecedente = isset($origines[$champ]) && is_string($origines[$champ]) ? $origines[$champ] : null;
                // Une adresse générale lue sur une page : « site vérifié » n'est noté que par la règle commune, après l'écriture.
                $pageLue = $entite === self::ENTREPRISE && $champ === 'email_generic' && $p->origine === self::ORIGINE_SITE_VERIFIE;
                $origines[$champ] = $pageLue ? 'collected' : (string) $p->origine;
                $maj = [
                    $champ => (string) $p->valeur_proposee,
                    'field_origins' => json_encode($origines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ];
                // Les écrans lisent `city_name` avant `city` : renseignée, elle suit la ville acceptée.
                if ($champ === 'city' && self::texte($fiche->city_name ?? null) !== null) {
                    $maj['city_name'] = mb_substr((string) $p->valeur_proposee, 0, 120);
                }
                // Le site d'une source officielle accepté n'est pas un site
                // deviné : sa méthode le dit (`SiteFiable`, `QuarantaineSite`).
                // Mais un site rendu fiable sort de quarantaine TOUTES les
                // adresses de la fiche : refusé tant qu'une adresse tirée de
                // l'ancien site deviné n'est pas garantie par le nouveau
                // (relecture #329, défaut 1).
                if ($champ === 'website' && isset(self::CHAMPS_SOURCES_OFFICIELLES[(string) $p->origine])) {
                    if (QuarantaineSite::liberationNonGarantie(
                        (int) $fiche->id,
                        is_string($fiche->website_method ?? null) ? $fiche->website_method : null,
                        $fiche->metadata ?? null,
                        is_string($fiche->email_generic ?? null) ? $fiche->email_generic : null,
                        $fiche->signals ?? null,
                        is_string($fiche->website ?? null) ? $fiche->website : null,
                        (string) $p->valeur_proposee,
                    )) {
                        throw new PropositionImpossible(
                            'La fiche porte des adresses relevées sur son ancien site deviné, hors du domaine du site officiel : '
                            . 'accepter ce site les rendrait envoyables. Corrigez ou retirez-les d’abord, puis acceptez.',
                        );
                    }
                    $maj['website_method'] = (string) $p->origine;
                } elseif ($champ === 'website') {
                    $maj += self::siteAccepteNonVerifie($fiche, (string) $p->valeur_proposee);
                }
                DB::table($table)->where('id', (int) $p->entite_id)->update($maj);
                self::suivreRefus($workspaceId, $entite, $fiche, $maj);
                if ($pageLue) {
                    // La lecture date de la proposition, pas de son acceptation.
                    TraceLectureAdresse::noter($workspaceId, (int) $fiche->id, [(string) $p->valeur_proposee => (string) $p->reference_externe], 'proposition', Carbon::parse((string) $p->created_at));
                }
                // La méthode du site change : la fiche peut devenir douteuse, ou ne plus l'être.
                if ($entite === self::ENTREPRISE && isset($maj['website_method'])) {
                    RecalculCible::fiches([(int) $fiche->id], $workspaceId);
                }
            }

            DB::table('propositions_champs')->where('id', $propositionId)->update([
                'statut' => $statut,
                // La valeur RÉELLEMENT remplacée (owner seul, export art. 15) :
                // jamais dans le journal d'audit.
                'valeur_remplacee' => $remplacee,
                'decidee_par' => $par === null ? self::SANS_PERSONNE : (string) $par->id,
                'decidee_le' => now(),
                'updated_at' => now(),
            ]);

            // La trace : numéro, fiche, champ, origine — jamais une valeur. À
            // l'acceptation, l'origine PRÉCÉDENTE du champ (ex. `declared`) :
            // la fiche, elle, ne la garde pas.
            $details = [
                'proposition' => $propositionId,
                'entite' => $entite,
                'entite_id' => (int) $p->entite_id,
                'champ' => $champ,
                'origine' => (string) $p->origine,
            ];
            $chemin = "propositions — n°{$propositionId} {$entite} {$p->entite_id} {$champ}";
            if ($statut === 'acceptee') {
                $details['origine_precedente'] = $originePrecedente;
                $chemin .= ' (origine précédente : ' . ($originePrecedente ?? 'aucune') . ')';
            }
            if ($par === null) {
                $details['motif'] = 'validee_dans_la_console';
                $chemin .= ' — validée dans la console du site';
            }
            $this->audit->record([
                'workspace_id' => $workspaceId,
                'user_id' => $par === null ? null : (string) $par->id,
                'method' => 'proposition.' . $statut,
                'path' => $chemin,
                'status' => 200,
                'ip' => null,
                'user_agent' => 'propositions',
                'payload_hash' => hash('sha256', json_encode($details, JSON_THROW_ON_ERROR)),
            ]);
            self::oublierApresCommit($workspaceId);
        }));
    }

    /**
     * L'opposition est relue au moment d'écrire : la file peut attendre des semaines.
     *
     * @throws PropositionImpossible
     */
    private static function refuserSiOpposee(string $workspaceId, string $entite, stdClass $fiche, string $champ, string $valeur): void
    {
        if ($champ === 'phone') {
            $entreprise = $entite === self::ENTREPRISE ? (int) $fiche->id : ($fiche->company_id === null ? null : (int) $fiche->company_id);
            try {
                $opposee = ValeurOpposee::telephones($workspaceId, $entreprise, [$valeur], self::siren($workspaceId, $entite, $fiche)) !== [];
            } catch (QueryException $e) {
                throw $e;
            } catch (RuntimeException) {
                // Clé d'empreinte absente : on ne peut pas savoir, donc on n'écrit pas.
                throw new PropositionImpossible('Les oppositions téléphoniques sont illisibles (clé d’empreinte absente) : ce numéro ne peut pas être accepté.');
            }
        } else {
            $opposee = self::organisationOpposee($workspaceId, $entite, $fiche, $champ)
                || ($champ === 'email_generic' && ValeurOpposee::email($workspaceId, $valeur, null));
        }
        if ($opposee) {
            throw new PropositionImpossible('Cette coordonnée est opposée ou sur une liste de refus : elle ne peut pas être écrite. Refusez la proposition.');
        }
    }

    /** Le champ est une coordonnée, et l'organisation de la fiche est opposée par son SIREN. */
    private static function organisationOpposee(string $workspaceId, string $entite, stdClass $fiche, string $champ): bool
    {
        return in_array($champ, ['phone', 'email_generic', 'website'], true) && ValeurOpposee::organisation($workspaceId, self::siren($workspaceId, $entite, $fiche));
    }

    /** Le SIREN de la fiche verrouillée ; pour une personne, celui de son entreprise, même à la corbeille : une opposition n'expire pas. */
    private static function siren(string $workspaceId, string $entite, stdClass $fiche): ?string
    {
        $siren = $entite === self::ENTREPRISE ? ($fiche->siren ?? null)
            : (($fiche->company_id ?? null) === null ? null : Company::withTrashed()->where('workspace_id', $workspaceId)->whereKey((int) $fiche->company_id)->value('siren'));

        return $siren === null ? null : (string) $siren;
    }

    /**
     * La pastille du menu est vidée APRÈS le COMMIT — celui de l'appelant si
     * `proposer()` tourne dans sa transaction (futur canal Partners) : vidée
     * avant, elle serait recalculée sur l'ancien total.
     */
    private static function oublierApresCommit(string $workspaceId): void
    {
        DB::afterCommit(static fn () => ATraiterController::oublier($workspaceId));
    }

    /**
     * Le site d'un AUTOMATISME, accepté : le propriétaire l'a choisi, mais son
     * SIREN n'est pas prouvé. Sans ceci, il hériterait de la confiance de
     * l'ANCIEN site (méthode non devinée, ou marqueur `verifie`) et ses
     * adresses deviendraient envoyables. Il prend donc une méthode « non
     * vérifiée » (`crm:entreprises:verifier-sites` le jugera), et la preuve de
     * l'ancien site est rangée dans `ancien`. Même site (hôte égal) : rien ne
     * change.
     *
     * @return array<string, mixed> colonnes à ajouter à l'écriture
     */
    public static function siteAccepteNonVerifie(stdClass $fiche, string $site): array
    {
        $domaine = QuarantaineSite::domaineSite($site);
        if ($domaine !== '' && $domaine === QuarantaineSite::domaineSite(self::texte($fiche->website ?? null))) {
            return [];
        }
        $maj = ['website_method' => SiteFiable::METHODE_PROPOSEE];
        if (SiteFiable::marqueurVerifie($fiche->metadata ?? null)) {
            // En SQL : le reste de `metadata` n'est ni relu ni réécrit.
            $maj['metadata'] = DB::raw("metadata || jsonb_build_object('" . SiteFiable::CLE . "', jsonb_build_object('statut', '"
                . SiteFiable::STATUT_A_VERIFIER . "', 'url', " . DB::getPdo()->quote($site) . "::text, 'ancien', metadata -> '" . SiteFiable::CLE . "'))");
        }

        return $maj;
    }

    /** @param  array<string, mixed>  $origines */
    private function protege(string $entite, stdClass $fiche, string $champ, array $origines): bool
    {
        if (in_array($origines[$champ] ?? null, Taxonomy::FIELD_ORIGINS_PROTEGEES, true)) {
            return true;
        }
        $entreprise = $entite === self::ENTREPRISE ? (int) $fiche->id : (int) ($fiche->company_id ?? 0);

        return $entreprise > 0 && FichesProtegees::estProtegee($entreprise);
    }

    /** @return array<string, mixed> */
    private static function origines(mixed $brut): array
    {
        $carte = is_string($brut) ? json_decode($brut, true) : $brut;

        return is_array($carte) ? $carte : [];
    }

    private static function texte(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }
        $texte = trim((string) $valeur);

        return $texte === '' ? null : $texte;
    }

    /** Même valeur pour un automatisme : casse ignorée, numéro ou site écrit autrement (schéma, `www.`, barre finale). */
    private static function memeValeur(string $champ, string $a, string $b): bool
    {
        if ($champ === 'website') {
            $forme = static fn (string $s): string => rtrim((string) preg_replace('#^(?:https?://)?(?:www\\.)?#i', '', $s), '/');
            [$a, $b] = [$forme($a), $forme($b)];
        }

        return mb_strtolower(self::comparable($champ, $a)) === mb_strtolower(self::comparable($champ, $b));
    }

    /**
     * Deux écritures d'un même numéro (séparateurs, « +33 » ou « 0 ») sont le
     * même numéro : la forme nationale de `ListeSuppression::variantesTelephone`,
     * la normalisation déjà partagée par les listes d'opposition.
     */
    private static function comparable(string $champ, string $valeur): string
    {
        return $champ === 'phone' ? (ListeSuppression::variantesTelephone($valeur)[0] ?? $valeur) : $valeur;
    }

    /**
     * V4-15 — un numéro posé par un tiers sur la fiche d'une personne qui refuse les appels entre au registre.
     *
     * @param  array<string, mixed>  $maj
     */
    private static function suivreRefus(string $workspaceId, string $entite, stdClass $fiche, array $maj): void
    {
        if ($entite === self::PERSONNE) {
            EcartTelephone::suivreCorrection($workspaceId, (int) $fiche->id, $fiche, $maj, 'proposition');
        }
    }
}
