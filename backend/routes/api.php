<?php

use App\Http\Controllers\Api\AiActRegisterController;
use App\Http\Controllers\Api\AudiencesController;
use App\Http\Controllers\Api\AuditLogsController;
use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\Auth\CodeEmailController;
use App\Http\Controllers\Api\Auth\MagicLinkController;
use App\Http\Controllers\Api\Auth\PasswordChangeController;
use App\Http\Controllers\Api\Auth\PasswordResetController;
use App\Http\Controllers\Api\Auth\SessionsController;
use App\Http\Controllers\Api\Auth\TwoFactorController;
use App\Http\Controllers\Api\CollecteAssistanceController;
use App\Http\Controllers\Api\CollecteController;
use App\Http\Controllers\Api\CollectePassagesController;
use App\Http\Controllers\Api\CollecteRecettesController;
use App\Http\Controllers\Api\CollecteSitesController;
use App\Http\Controllers\Api\CompaniesController;
use App\Http\Controllers\Api\CompanyRelationController;
use App\Http\Controllers\Api\CompanyTachesController;
use App\Http\Controllers\Api\CompanyTagsBulkController;
use App\Http\Controllers\Api\Compte\BoiteRelieeController;
use App\Http\Controllers\Api\Compte\SecuriteCompteController;
use App\Http\Controllers\Api\ContactsController;
use App\Http\Controllers\Api\CoverageController;
use App\Http\Controllers\Api\Crm\AffairesController;
use App\Http\Controllers\Api\Crm\ArbitrageController;
use App\Http\Controllers\Api\Crm\ATraiterController;
use App\Http\Controllers\Api\Crm\BulkController;
use App\Http\Controllers\Api\Crm\CandidatesController;
use App\Http\Controllers\Api\Crm\ChoixEntrepriseController;
use App\Http\Controllers\Api\Crm\ContactPrisController;
use App\Http\Controllers\Api\Crm\ContactsGestesController;
use App\Http\Controllers\Api\Crm\ContactsHubController;
use App\Http\Controllers\Api\Crm\DroitsController;
use App\Http\Controllers\Api\Crm\FicheCanauxController;
use App\Http\Controllers\Api\Crm\FicheChronologieController;
use App\Http\Controllers\Api\Crm\FicheTexteController;
use App\Http\Controllers\Api\Crm\HistoriqueApporteursController;
use App\Http\Controllers\Api\Crm\JournalController;
use App\Http\Controllers\Api\Crm\OriginesController;
use App\Http\Controllers\Api\Crm\PersonnesController;
use App\Http\Controllers\Api\Crm\PersonTimelineController;
use App\Http\Controllers\Api\Crm\PropositionsController;
use App\Http\Controllers\Api\Crm\ProvenancesTiersController;
use App\Http\Controllers\Api\Crm\RelationsLinkedinController;
use App\Http\Controllers\Api\Crm\ReseauApporteursController;
use App\Http\Controllers\Api\Crm\ReseauAValiderController;
use App\Http\Controllers\Api\Crm\ReseauSegmentsController;
use App\Http\Controllers\Api\Crm\TachesController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DepensesEnrichissementController;
use App\Http\Controllers\Api\DoublonsController;
use App\Http\Controllers\Api\EvenementsController;
use App\Http\Controllers\Api\FeaturesController;
use App\Http\Controllers\Api\FederationsController;
use App\Http\Controllers\Api\FileContactReglagesController;
use App\Http\Controllers\Api\GlobalSearchController;
use App\Http\Controllers\Api\JournalistAttachmentController;
use App\Http\Controllers\Api\JournalistsController;
use App\Http\Controllers\Api\ListesManuellesController;
use App\Http\Controllers\Api\ListeTroisAnsController;
use App\Http\Controllers\Api\LlmUsageController;
use App\Http\Controllers\Api\LlmUseCasesController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\NotificationsController;
use App\Http\Controllers\Api\ObservabilityController;
use App\Http\Controllers\Api\Phase2\ColdEmailController;
use App\Http\Controllers\Api\Phase2\LinkedInController;
use App\Http\Controllers\Api\PresseEnvoisController;
use App\Http\Controllers\Api\ProspectsApporteursController;
use App\Http\Controllers\Api\ProspectsPropositionsController;
use App\Http\Controllers\Api\ProspectsSegmentsController;
use App\Http\Controllers\Api\ProxyProvidersController;
use App\Http\Controllers\Api\ReferentielsGeoController;
use App\Http\Controllers\Api\RgpdRequestsController;
use App\Http\Controllers\Api\RotationsController;
use App\Http\Controllers\Api\SavedViewsController;
use App\Http\Controllers\Api\ScraperRunsController;
use App\Http\Controllers\Api\ScrapingCampaignsController;
use App\Http\Controllers\Api\SecteursController;
use App\Http\Controllers\Api\TagsController;
use App\Http\Controllers\Api\UsersController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Http\Controllers\Internal\CollecteCanalController;
use App\Http\Controllers\Internal\EspaceAnnuaireController;
use App\Http\Controllers\Internal\EspaceApporteurController;
use App\Http\Controllers\Internal\NePasDemarcherController;
use App\Http\Controllers\Internal\PartnersPingController;
use App\Http\Controllers\Internal\ReseauApporteurDeclarationController;
use App\Http\Controllers\Internal\ReseauApporteurDementiController;
use App\Http\Controllers\Internal\ReseauApporteurIndicateursController;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Http\Controllers\Internal\ReseauComplementEntrepriseController;
use App\Http\Controllers\Internal\ReseauEnrichissementContactController;
use App\Http\Controllers\Internal\ScraperResultController;
use App\Http\Controllers\Internal\SiteGdprController;
use App\Http\Controllers\Internal\SiteSyncController;
use App\Http\Controllers\Internal\ZeptoMailWebhookController;
use App\Http\Middleware\LimiteCanalEspace;
use App\Http\Middleware\LimiteLectureTexte;
use App\Http\Middleware\VerificateurCanalCollecte;
use App\Http\Middleware\VerificateurCanalEspace;
use App\Http\Middleware\VerificateurCanalPartners;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 routes (Sanctum SPA cookie-based)
|--------------------------------------------------------------------------
*/

// Identifiants à numéro : `[0-9]{1,18}`, jamais `whereNumber`. Au-delà, le nombre dépasse l'entier de PHP et de la base :
// 500 au lieu de 404. Garde : tests/Feature/Api/IdentifiantMalFormeTest.php.
Route::prefix('v1')->group(function () {

    // --- Auth (non protégé, throttle anti brute-force) ----------------------
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    Route::get('/auth/me', [AuthController::class, 'me'])->middleware('auth:sanctum');
    Route::post('/auth/sessions/fermer-toutes', [SessionsController::class, 'fermerToutes'])->middleware('auth:sanctum');
    Route::post('/auth/onboarding/complete', [AuthController::class, 'completeOnboardingTour'])->middleware('auth:sanctum');
    Route::post('/auth/2fa/verify', [TwoFactorController::class, 'verify'])->middleware('throttle:login');
    Route::post('/auth/code-email/verifier', [CodeEmailController::class, 'verifier'])->middleware(['auth:sanctum', 'throttle:login']);
    Route::post('/auth/code-email/renvoyer', [CodeEmailController::class, 'renvoyer'])->middleware(['auth:sanctum', 'throttle:login']);
    Route::post('/auth/2fa/setup', [TwoFactorController::class, 'setup'])->middleware('auth:sanctum');
    Route::post('/auth/2fa/confirm', [TwoFactorController::class, 'confirm'])->middleware('auth:sanctum');
    Route::post('/auth/magic-link', [MagicLinkController::class, 'request'])->middleware('throttle:magic-link');
    Route::post('/auth/magic-link/verify', [MagicLinkController::class, 'verify'])->middleware('throttle:magic-link');
    Route::post('/auth/password/forgot', [PasswordResetController::class, 'forgot'])->middleware('throttle:magic-link');
    Route::post('/auth/password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:magic-link');

    // ── PORTABILITÉ RGPD (article 20) ────────────────────────────────────
    // Lien de TÉLÉCHARGEMENT remis à la PERSONNE CONCERNÉE, qui n'a par
    // définition aucun compte dans le CRM. Cette route vivait dans le groupe
    // authentifié : la portabilité était donc inutilisable par son unique
    // destinataire, et le jeton ne servait à rien puisqu'il fallait déjà une
    // session pour l'employer.
    //
    // Le modèle de sécurité est la POSSESSION du jeton, et il tient : 48
    // caractères aléatoires (~285 bits), stocké HACHÉ en base, expiration à
    // 7 jours, et un jeton inconnu rend 404 — jamais 401, qui révélerait
    // l'existence de la ressource. Throttle posé : un secret ne se devine pas,
    // mais on ne laisse pas non plus marteler la porte.
    // Délai SQL par route (cf. `App\Support\DelaiRequeteSql`) : 300 s pour
    // les traitements de fond lancés par un écran (exports, rafraîchissements,
    // imports, actions de masse, synchro machine) — une coupure y laisserait
    // un travail à moitié fait ; 120 s pour les aperçus et comptages qu'un
    // opérateur attend ; 30 s pour la recherche globale ; 15 s partout ailleurs.
    Route::get('/rgpd/export/{token}', [RgpdRequestsController::class, 'export'])
        ->middleware(['throttle:magic-link', 'delai-sql:300']);

    // --- Routes protégées -------------------------------------------------
    Route::middleware(['auth:sanctum', 'workspace', 'first-login'])->group(function () {

        // Dashboard (stub MVP — endpoints détaillés Sprint 19)
        // 🔴 CES DEUX ROUTES ETAIENT DES CLOSURES A ZEROS EN DUR.
        //
        // `/dashboard/stats` rendait des zeros, et `DashboardPage.tsx` teste
        // `companies_total === 0` pour afficher son etat vide : l'ecran
        // d'accueil du CRM annoncait donc en permanence « Lance ton premier
        // scrape — aucune entreprise collectee », sur une base de 4 295 349
        // fiches. Constat P6-UI-001 (S0).
        //
        // `/search` rendait trois tableaux vides : la palette ⌘K, presente sur
        // TOUS les ecrans et vantee par la visite guidee, ne pouvait rien
        // trouver. Et le test e2e MOCKE l'endpoint, donc il restait vert.
        // Constat P6-UI-002 (S0).
        //
        // Les deux ont ete trouves par la passe P6 « regard neuf », apres avoir
        // survecu a un audit de 46 agents -- parce que le mandat exigeait
        // d'ouvrir chaque ecran a la main et que la console ne tourne pas.
        Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

        // R00 : toutes les routes /envoi/* vivent dans routes/envoi.php (un fichier par domaine dans routes/envoi/),
        // sous la garde serveur `produit-envoi` (404 si l'espace n'a pas le produit). Mêmes middlewares de groupe qu'ici.
        require __DIR__ . '/envoi.php';

        // V4-18 : collectes GitHub Actions (module séparé, propriétaire seul).
        require __DIR__ . '/collecte-github.php';

        // PONT-LINKEDIN LI-C : API de la file « prêt à cliquer » (drapeau éteint ⇒ 404 ; propriétaire seul).
        require __DIR__ . '/prospection-linkedin.php';

        // « Mon compte → Changer mon mot de passe » (constat prod du 2026-10-02 :
        // aucun écran ne le permettait une fois connecté). L'ancien mot de passe
        // est exigé, sauf session ouverte par lien magique il y a moins de 30 min.
        Route::get('/auth/password/change', [PasswordChangeController::class, 'status']);
        Route::post('/auth/password/change', [PasswordChangeController::class, 'change'])
            ->middleware('throttle:password-change');
        // G3-C : appareils de confiance et code reçu pour un geste sensible (écran « Mon compte et sécurité »).
        Route::get('/compte/appareils', [SecuriteCompteController::class, 'appareils'])->middleware('throttle:password-change');
        Route::post('/compte/appareils/{id}/retirer', [SecuriteCompteController::class, 'retirerAppareil'])->middleware('throttle:password-change');
        Route::post('/compte/code', [SecuriteCompteController::class, 'envoyerCode'])->middleware('throttle:password-change');
        // G3-D : codes de secours (un seul jeu par compte, quelle que soit la méthode).
        Route::get('/compte/codes-secours', [SecuriteCompteController::class, 'codesSecours'])->middleware('throttle:password-change');
        Route::post('/compte/codes-secours/regenerer', [SecuriteCompteController::class, 'regenererCodesSecours'])->middleware('throttle:password-change');
        // EM-16 : la boîte e-mail reliée du compte connecté (jamais celle d'un autre), éteinte par défaut (crm.suivi_boites.actif).
        Route::middleware('permission:companies.view')->group(function () {
            Route::get('/compte/boite', [BoiteRelieeController::class, 'lire']);
            Route::post('/compte/boite', [BoiteRelieeController::class, 'brancher'])->middleware('throttle:password-change');
            Route::post('/compte/boite/lire', [BoiteRelieeController::class, 'relever'])->middleware('throttle:password-change');
            Route::delete('/compte/boite', [BoiteRelieeController::class, 'debrancher'])->middleware('throttle:password-change');
        });
        // `/search` est declaree PLUS BAS, sur `GlobalSearchController`. Elle
        // l'etait deja : la closure supprimee ici la MASQUAIT, la premiere route
        // qui correspond l'emportant. Deux implementations vides du meme point
        // d'entree, dont une invisible -- on n'en garde qu'une, la vraie.

        // V1-42 — sites de collecte. Lecture : companies.view ; réglages, ajout, archivage : scraping.config ;
        // essai (opérateur) : scraping.run ; dépense Claude : llm.view_usage.
        Route::get('/collecte/depense-claude', [CollecteSitesController::class, 'depenseClaude'])->middleware('permission:llm.view_usage');
        Route::get('/collecte/sites', [CollecteSitesController::class, 'index'])->middleware('permission:companies.view');
        Route::post('/collecte/sites', [CollecteSitesController::class, 'store'])->middleware(['throttle:scraper-launch', 'permission:scraping.config']);
        Route::get('/collecte/sites/{site}', [CollecteSitesController::class, 'show'])->whereUuid('site')->middleware('permission:companies.view');
        Route::put('/collecte/sites/{site}/reglages', [CollecteSitesController::class, 'reglages'])->whereUuid('site')->middleware('permission:scraping.config');
        Route::post('/collecte/sites/{site}/archiver', [CollecteSitesController::class, 'archiver'])->whereUuid('site')->middleware('permission:scraping.config');
        Route::post('/collecte/sites/{site}/desarchiver', [CollecteSitesController::class, 'desarchiver'])->whereUuid('site')->middleware('permission:scraping.config');
        Route::get('/collecte/sites/{site}/passages', [CollecteSitesController::class, 'passages'])->whereUuid('site')->middleware('permission:companies.view');
        Route::post('/collecte/sites/{site}/passages', [CollectePassagesController::class, 'lancer'])->whereUuid('site')->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        // V2-15b — pilotage d'un passage réel : pause, reprise, arrêt (le lancement réel est réservé au propriétaire dans le contrôleur).
        Route::post('/collecte/passages/{passage}/pause', [CollectePassagesController::class, 'pause'])->whereUuid('passage')->middleware('permission:scraping.run');
        Route::post('/collecte/passages/{passage}/reprise', [CollectePassagesController::class, 'reprise'])->whereUuid('passage')->middleware('permission:scraping.run');
        Route::post('/collecte/passages/{passage}/arret', [CollectePassagesController::class, 'arret'])->whereUuid('passage')->middleware('permission:scraping.run');
        // V1-43b — analyse automatique d'un site (lectures sortantes : scraping.run, au plus 10 par minute).
        Route::post('/collecte/sites/{site}/analyse', [CollecteAssistanceController::class, 'analyser'])->whereUuid('site')->middleware(['permission:scraping.run', 'throttle:10,1']);
        // V1-43c — création assistée par Claude (dépense : scraping.assist, propriétaire seulement, au plus 5 par minute ; plafond mensuel = 409).
        Route::post('/collecte/sites/{site}/recette-assistee', [CollecteAssistanceController::class, 'creer'])->whereUuid('site')->middleware(['permission:scraping.assist', 'throttle:5,1']);
        // V2-16b — réparation assistée : même droit et même rythme que la création ; validation humaine après essai réussi.
        Route::get('/collecte/recettes/{recette}/reparation', [CollecteAssistanceController::class, 'reparation'])->whereUuid('recette')->middleware('permission:companies.view');
        Route::post('/collecte/recettes/{recette}/reparer-avec-claude', [CollecteAssistanceController::class, 'reparer'])->whereUuid('recette')->middleware(['permission:scraping.assist', 'throttle:5,1']);
        Route::post('/collecte/recettes/{recette}/valider-reparation', [CollecteAssistanceController::class, 'validerReparation'])->whereUuid('recette')->middleware(['permission:scraping.assist', 'throttle:5,1']);
        // V1-44 — recette courante, versions, import par l'écran (lecture : companies.view ; import : scraping.config).
        Route::get('/collecte/sites/{site}/recette', [CollecteRecettesController::class, 'courante'])->whereUuid('site')->middleware('permission:companies.view');
        Route::get('/collecte/sites/{site}/recettes', [CollecteRecettesController::class, 'versions'])->whereUuid('site')->middleware('permission:companies.view');
        Route::post('/collecte/sites/{site}/recettes', [CollecteRecettesController::class, 'importer'])->whereUuid('site')->middleware(['throttle:scraper-launch', 'permission:scraping.config']);
        // V2-14 — segments de contacts par canal (E-16) : aperçu et création, `companies.update`, aucune action d'envoi.
        Route::post('/prospects-segments/apercu', [ProspectsSegmentsController::class, 'apercu'])->middleware(['permission:companies.update', 'throttle:60,1']);
        Route::post('/prospects-segments', [ProspectsSegmentsController::class, 'creer'])->middleware(['permission:companies.update', 'throttle:30,1']);

        // Workspace + users
        Route::get('/workspace', [WorkspaceController::class, 'show']);
        Route::put('/workspace', [WorkspaceController::class, 'update'])
            ->middleware('permission:workspaces.manage');
        // 🔴 X39-028 — cette route etait la SEULE des quatre sans garde, et
        // c'est celle qui rend le plus : nom, ADRESSE E-MAIL, roles, etat de la
        // 2FA et derniere connexion de CHAQUE compte de l'espace de travail.
        //
        // Mesure du 2026-08-23 : un compte de role `viewer` — trois permissions,
        // `companies.view` / `llm.view_usage` / `rgpd.view` — obtenait 200 et
        // lisait la liste complete.
        //
        // ⚠️ L'INTERFACE ETAIT DEJA ECRITE POUR LE 403 QUI NE VENAIT JAMAIS.
        // `UsersPage.tsx` le dit dans son propre commentaire : « `/users` est
        // une route ADMIN : un operateur sans le role recoit 403, et c'est le
        // cas NOMINAL, pas l'exception. » Le code defensif ecrit pour ce refus
        // ne s'executait pas une seule fois. Poser la garde ne casse donc rien :
        // elle fait enfin arriver le cas que l'ecran attendait deja.
        //
        // `owner` et `admin` portent `users.manage` ; `operator` et `viewer`
        // non — c'est le partage voulu par `PermissionsAndRolesSeeder`.
        Route::get('/users', [UsersController::class, 'index'])
            ->middleware('permission:users.manage');
        Route::post('/users', [UsersController::class, 'store'])
            ->middleware('permission:users.manage');
        Route::put('/users/{user}', [UsersController::class, 'update'])
            ->middleware('permission:users.manage');
        Route::delete('/users/{user}', [UsersController::class, 'destroy'])
            ->middleware('permission:users.manage');
        Route::post('/users/{user}/sessions/fermer', [SessionsController::class, 'fermerTiers'])
            ->middleware('permission:users.manage');
        // L8-07 : `companies.view` est portée par les quatre rôles ; mes connexions restent les miennes.
        Route::get('/auth/connexions', [SessionsController::class, 'mesConnexions'])->middleware('permission:companies.view');
        Route::get('/users/{user}/connexions', [SessionsController::class, 'connexions'])->whereUuid('user')->middleware('permission:users.manage');

        // V2-05b — secteurs : les filtres lisent les actifs (tout compte connecté) ; l'écran de
        // réglage (référentiel GLOBAL) exige `workspaces.manage`. Aucune route de suppression.
        Route::get('/secteurs', [SecteursController::class, 'actifs']);
        Route::get('/reglages/secteurs', [SecteursController::class, 'index'])->middleware('permission:workspaces.manage');
        Route::post('/reglages/secteurs', [SecteursController::class, 'store'])->middleware('permission:workspaces.manage');
        Route::put('/reglages/secteurs/{code}', [SecteursController::class, 'update'])->middleware('permission:workspaces.manage');

        // V4-15 — réglages de la future file de contact (propriétaire). Aucun appel ni envoi.
        Route::get('/reglages/file-contact', [FileContactReglagesController::class, 'show'])->middleware('permission:workspaces.manage');
        Route::put('/reglages/file-contact', [FileContactReglagesController::class, 'update'])->middleware('permission:workspaces.manage');

        // Companies
        Route::get('/companies', [CompaniesController::class, 'index'])->middleware('permission:companies.view');
        // /companies/export DOIT précéder /companies/{company} (sinon "export" pris pour un id).
        Route::get('/companies/export', [CompaniesController::class, 'export'])
            // §2.10 : un export emporte 4,29 M de fiches nominatives hors du
            // système. Le throttle limitait la CADENCE, pas le DROIT.
            ->middleware(['throttle:scraper-list', 'permission:data.export', 'delai-sql:300']);
        // 🔴 CES ROUTES N'EXIGEAIENT AUCUNE PERMISSION. Mesure le 2026-08-19
        // (audit 360, F36-003, S0) : un compte `viewer` - « lecture seule » -
        // creait, modifiait et SUPPRIMAIT DEFINITIVEMENT entreprises et
        // etiquettes ; le DELETE rendait 204.
        //
        // Le modele de droits etait pourtant deja juste et deja seme :
        //   viewer   -> companies.view seulement
        //   operator -> create + update, PAS delete (« CRUD sans destruction »)
        //   admin/owner -> tout
        // Et le precedent existait a deux pas : `companies/tags/bulk` exige
        // `companies.update` depuis le §2.10, avec le meme raisonnement ecrit.
        // Il n'avait simplement jamais ete etendu aux routes unitaires.
        Route::post('/companies', [CompaniesController::class, 'store'])
            ->middleware('permission:companies.create');
        // Lot 3 : indicateurs sur toute la base — AVANT /companies/{company}.
        Route::get('/companies/stats', [CompaniesController::class, 'stats'])->middleware('permission:companies.view');
        // V1-31 : les pays PRÉSENTS dans l'espace (filtre Pays) — AVANT /companies/{company}.
        Route::get('/companies/pays', [CompaniesController::class, 'pays'])->middleware('permission:companies.view');
        Route::get('/companies/{company}', [CompaniesController::class, 'show'])->middleware('permission:companies.view');
        Route::put('/companies/{company}', [CompaniesController::class, 'update'])
            ->middleware('permission:companies.update');
        // Statut de la relation posé À LA MAIN (chantier B, 2026-10-01) :
        // tracé, et jamais écrasé ensuite par `crm:relations:importer`.
        Route::put('/companies/{company}/relation', [CompanyRelationController::class, 'update'])
            ->middleware('permission:companies.update');
        Route::delete('/companies/{company}', [CompaniesController::class, 'destroy'])
            ->middleware('permission:companies.delete');
        // Enrichir et recalculer ECRIVENT sur la fiche : c'est une modification,
        // meme si l'utilisateur ne saisit rien lui-meme.
        Route::post('/companies/{company}/enrich', [CompaniesController::class, 'enrich'])
            ->middleware('permission:companies.update');
        Route::post('/companies/bulk-enrich', [CompaniesController::class, 'bulkEnrich'])
            ->middleware('permission:companies.update');
        Route::post('/companies/{company}/recompute-score', [CompaniesController::class, 'recomputeScore'])
            ->middleware('permission:companies.update');

        // Événements professionnels et démarche de Will (2026-09-27). Lire
        // suit les droits de lecture des entreprises ; faire avancer la
        // démarche est une modification.
        Route::get('/evenements', [EvenementsController::class, 'index'])->middleware('permission:companies.view');
        Route::get('/evenements/{event}', [EvenementsController::class, 'show'])->where('event', '[0-9]{1,18}')->middleware('permission:companies.view');
        Route::patch('/evenements/{event}/demarche', [EvenementsController::class, 'updateDemarche'])
            ->where('event', '[0-9]{1,18}')
            ->middleware('permission:companies.update');
        Route::get('/companies/{company}/evenements', [EvenementsController::class, 'pourEntreprise'])->middleware('permission:companies.view');

        // V4-13 — historique des apporteurs d'une entreprise : rôle owner SEULEMENT (contrôleur, 403 sinon).
        Route::get('/companies/{company}/historique-apporteurs', [HistoriqueApporteursController::class, 'index'])
            ->where('company', '[0-9]{1,18}')->middleware('permission:companies.view');

        // Lot A4 — tâches propres au CRM sur une entreprise (restent dans le CRM).
        Route::get('/companies/{company}/taches', [CompanyTachesController::class, 'index'])
            ->where('company', '[0-9]{1,18}')->middleware('permission:companies.view');
        Route::post('/companies/{company}/taches', [CompanyTachesController::class, 'store'])
            ->where('company', '[0-9]{1,18}')
            ->middleware('permission:companies.update');
        Route::post('/companies/{company}/taches/{activityId}/terminer', [CompanyTachesController::class, 'terminer'])
            ->where('company', '[0-9]{1,18}')
            ->where('activityId', '[0-9]{1,18}')
            ->middleware('permission:companies.update');

        // Fédérations et organisations professionnelles (chantier 3,
        // 2026-09-29). Mêmes droits que les événements : lire suit la lecture
        // des entreprises ; faire avancer le partenariat est une modification.
        // `{federation}` = l'identifiant de la fiche `companies`.
        Route::get('/federations', [FederationsController::class, 'index'])->middleware('permission:companies.view');
        Route::get('/federations/{federation}', [FederationsController::class, 'show'])->where('federation', '[0-9]{1,18}')->middleware('permission:companies.view');
        Route::patch('/federations/{federation}/demarche', [FederationsController::class, 'updateDemarche'])
            ->where('federation', '[0-9]{1,18}')
            ->middleware('permission:companies.update');

        // Doublons à vérifier (chantier 5). Lire suit la lecture des
        // entreprises ; « ce ne sont pas des doublons » est une modification ;
        // FUSIONNER met une fiche à la corbeille : le droit de supprimer.
        // `{paire}` = l'identifiant de la ligne `duplicate_flags`.
        Route::get('/doublons', [DoublonsController::class, 'index'])->middleware('permission:companies.view');
        Route::post('/doublons/{paire}/fusionner', [DoublonsController::class, 'fusionner'])
            ->where('paire', '[0-9]{1,18}')
            ->middleware('permission:companies.delete');
        Route::post('/doublons/{paire}/ignorer', [DoublonsController::class, 'ignorer'])
            ->where('paire', '[0-9]{1,18}')
            ->middleware('permission:companies.update');
        // Annuler une fusion : le même droit que la faire. `a_blanc` : dire ce qui reviendrait, sans rien écrire.
        Route::post('/doublons/fusions/{fusion}/annuler', [DoublonsController::class, 'annuler'])
            ->where('fusion', '[0-9]{1,18}')
            ->middleware('permission:companies.delete');

        // Contacts
        // Il n'existe pas de permission `contacts.*` dediee (le referentiel n'en
        // seme pas) : les contacts vivent sous l'entreprise, on reprend donc ses
        // droits plutot que d'inventer un referentiel parallele qui divergerait.
        Route::get('/contacts', [ContactsController::class, 'index'])->middleware('permission:companies.view');
        Route::get('/contacts/{contact}', [ContactsController::class, 'show'])->middleware('permission:companies.view');
        Route::put('/contacts/{contact}', [ContactsController::class, 'update'])
            ->middleware('permission:companies.update');
        Route::delete('/contacts/{contact}', [ContactsController::class, 'destroy'])
            ->middleware('permission:companies.delete');

        // V2-07 — prospects apporteurs d'affaires. Lecture : companies.view ; corriger / rattacher : companies.update ;
        // export : data.export. /export AVANT /{prospect}.
        Route::get('/prospects-apporteurs', [ProspectsApporteursController::class, 'index'])->middleware('permission:companies.view');
        Route::get('/prospects-apporteurs/export', [ProspectsApporteursController::class, 'export'])
            ->middleware(['throttle:scraper-list', 'permission:data.export', 'delai-sql:300']);
        // V2-04 — désaccords et doublons à décider : lire = companies.view, décider = companies.update (comme corriger et rattacher).
        Route::get('/prospects-apporteurs/propositions', [ProspectsPropositionsController::class, 'index'])->middleware('permission:companies.view');
        Route::post('/prospects-apporteurs/propositions/{proposition}/decision', [ProspectsPropositionsController::class, 'decider'])->where('proposition', '[0-9]{1,18}')->middleware('permission:companies.update');
        Route::get('/prospects-apporteurs/{prospect}', [ProspectsApporteursController::class, 'show'])->whereUuid('prospect')->middleware('permission:companies.view');
        Route::put('/prospects-apporteurs/{prospect}', [ProspectsApporteursController::class, 'update'])->whereUuid('prospect')->middleware('permission:companies.update');
        Route::post('/prospects-apporteurs/{prospect}/opposition', [ProspectsApporteursController::class, 'opposer'])->whereUuid('prospect')->middleware('permission:companies.update');
        Route::post('/prospects-apporteurs/{prospect}/rattacher', [ProspectsApporteursController::class, 'rattacher'])->whereUuid('prospect')->middleware('permission:companies.update');

        // Médias & Journalistes (chantier base médias)
        // /media/export DOIT précéder /media/{media} (sinon "export" pris pour un id).
        Route::get('/media', [MediaController::class, 'index'])->middleware('permission:companies.view');
        Route::get('/media/export', [MediaController::class, 'export'])
            ->middleware(['throttle:scraper-list', 'permission:data.export', 'delai-sql:300']);
        // Lot 3 : indicateurs sur toute la sélection — AVANT /media/{media}.
        Route::get('/media/stats', [MediaController::class, 'stats'])->middleware('permission:companies.view');
        Route::get('/media/{media}', [MediaController::class, 'show'])->middleware('permission:companies.view');
        // Consignation d'un geste presse sur une RÉDACTION (et non sur une
        // personne) : Le Mémorial de l'Isère se joint à `redaction@…`, sans
        // journaliste nommé. Cf. MediaController::logActivity().
        Route::post('/media/{media}/activities', [MediaController::class, 'logActivity'])
            ->middleware('permission:companies.update');

        // Registre des envois : « à qui a-t-on envoyé quoi, et quand ».
        // AVANT les routes paramétrées ci-dessus dans l'ordre de lecture ? Non —
        // le préfixe `/presse/` ne collisionne avec aucune d'elles.
        Route::get('/presse/envois', [PresseEnvoisController::class, 'index'])->middleware('permission:companies.view');

        Route::get('/journalists', [JournalistsController::class, 'index'])->middleware('permission:companies.view');
        Route::get('/journalists/export', [JournalistsController::class, 'export'])
            ->middleware(['throttle:scraper-list', 'permission:data.export', 'delai-sql:300']);
        // Création / modification manuelles (2026-08-25). Jusqu'ici la table
        // n'était alimentée QUE par le scraping : aucun contact presse ne
        // pouvait être ajouté à la main, ce qui rendait la base inutilisable
        // pour des relations presse.
        Route::post('/journalists', [JournalistsController::class, 'store'])
            ->middleware('permission:companies.create');
        // Rattachement des contacts presse a un media. AVANT /journalists/{journalist},
        // sinon 'rattachement' serait pris pour un identifiant.
        Route::get('/journalists/rattachement', [JournalistAttachmentController::class, 'index'])->middleware('permission:companies.view');
        Route::post('/journalists/rattachement', [JournalistAttachmentController::class, 'store'])
            ->middleware('permission:companies.update');
        // Défaire son dernier rattachement : le jeton rendu par le geste, gardé une heure.
        Route::post('/journalists/rattachement/annuler', [JournalistAttachmentController::class, 'annuler'])
            ->middleware('permission:companies.update');
        Route::get('/journalists/{journalist}', [JournalistsController::class, 'show'])->middleware('permission:companies.view');
        // ⚠️ Rejeu du 2026-08-26 : le lot presse venait d'une branche ANTÉRIEURE
        // au durcissement des permissions de `main` (§2.10). Ses routes
        // d'écriture arrivaient donc nues. Les reprendre telles quelles aurait
        // ouvert des écritures sans garde — on étend au contraire la convention
        // de `main` à toutes les nouvelles routes : une écriture porte toujours
        // une permission.
        Route::patch('/journalists/{journalist}', [JournalistsController::class, 'update'])
            ->middleware('permission:companies.update');
        // Consignation d'un échange (appel, message LinkedIn, communiqué
        // envoyé, réponse, retombée). Rien ne reçoit d'email dans ce système :
        // la saisie manuelle n'est pas un pis-aller, c'est la seule source qui
        // ne se trompe pas sur ce qui s'est réellement dit.
        Route::post('/journalists/{journalist}/activities', [JournalistsController::class, 'logActivity'])
            ->middleware('permission:companies.update');
        Route::post('/journalists/{journalist}/opt-out', [JournalistsController::class, 'optOut'])
            ->middleware('permission:rgpd.handle');
        // L3c-0 : cette route pose désormais une OPPOSITION RGPD (mise à
        // l'écart, plus aucune suppression) : elle exige `rgpd.handle`, comme
        // `opt-out`, et non plus seulement `companies.delete`.
        Route::delete('/journalists/{journalist}', [JournalistsController::class, 'destroy'])
            ->middleware('permission:rgpd.handle');

        // Coverage
        Route::get('/coverage', [CoverageController::class, 'index'])->middleware('permission:companies.view');
        Route::get('/coverage/next-zone', [CoverageController::class, 'nextZone'])->middleware('permission:companies.view');
        Route::post('/coverage/launch', [CoverageController::class, 'launch'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/coverage/enrich', [CoverageController::class, 'enrich'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::get('/coverage/cells/{cell}', [CoverageController::class, 'showCell'])->where('cell', '[0-9]{1,18}')->middleware('permission:companies.view');

        // Scraper runs (Sprint 19.6 : rate limiting per-user)
        Route::get('/scraper-runs', [ScraperRunsController::class, 'index'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');
        // AVANT /scraper-runs/{run}, sinon « export » serait pris pour un numéro.
        Route::get('/scraper-runs/export', [ScraperRunsController::class, 'export'])
            ->middleware(['throttle:scraper-list', 'permission:data.export', 'delai-sql:300']);
        Route::get('/scraper-runs/{run}', [ScraperRunsController::class, 'show'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');
        Route::post('/scraper-runs/{run}/cancel', [ScraperRunsController::class, 'cancel'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/scraper-runs/{run}/retry', [ScraperRunsController::class, 'retry'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);

        // LLM
        Route::get('/llm/use-cases', [LlmUseCasesController::class, 'index'])->middleware('permission:companies.view');
        Route::put('/llm/use-cases/{useCase}', [LlmUseCasesController::class, 'update'])
            ->middleware('permission:llm.config');
        Route::get('/llm/use-cases/{useCase}/prompts', [LlmUseCasesController::class, 'prompts'])->middleware('permission:companies.view');
        Route::put('/llm/use-cases/{useCase}/prompts/{v}', [LlmUseCasesController::class, 'updatePrompt'])
            ->middleware('permission:llm.config');
        Route::get('/llm/usage', [LlmUsageController::class, 'index'])->middleware('permission:llm.view_usage');
        Route::get('/llm/usage/summary', [LlmUsageController::class, 'summary'])->middleware('permission:llm.view_usage');
        // R10 — coûts d'enrichissement (table commune : le contrôleur ne la rend qu'à l'espace business).
        Route::get('/enrichissement/depenses', [DepensesEnrichissementController::class, 'index'])->middleware('permission:llm.view_usage');

        // Proxies + rotations
        Route::get('/proxy-providers', [ProxyProvidersController::class, 'index'])->middleware('permission:companies.view');
        Route::put('/proxy-providers/{p}', [ProxyProvidersController::class, 'update'])
            ->middleware('permission:proxies.config');
        Route::post('/proxy-providers/{p}/test', [ProxyProvidersController::class, 'test'])
            ->middleware('permission:proxies.config');
        Route::get('/rotations', [RotationsController::class, 'index'])->middleware('permission:companies.view');
        Route::put('/rotations/{rotation}', [RotationsController::class, 'update'])->where('rotation', '[0-9]{1,18}')
            ->middleware('permission:llm.config');

        // Tags + saved views + global search + notifications
        Route::get('/tags', [TagsController::class, 'index'])->middleware('permission:companies.view');
        // Memes droits que l'action de masse juste en dessous : creer ou
        // renommer une etiquette modifie le referentiel, la supprimer detruit.
        Route::post('/tags', [TagsController::class, 'store'])
            ->middleware('permission:companies.update');
        Route::put('/tags/{tag}', [TagsController::class, 'update'])
            ->middleware('permission:companies.update');
        Route::delete('/tags/{tag}', [TagsController::class, 'destroy'])
            ->middleware('permission:companies.delete');

        // Action de MASSE : poser ou retirer un tag sur une sélection.
        // `companies.update` exigée — un compte en lecture seule ne modifie
        // rien, et le throttle limite la cadence, pas le droit.
        Route::post('/companies/tags/bulk', CompanyTagsBulkController::class)
            ->middleware(['permission:companies.update', 'delai-sql:300']);
        // Les vues sauvegardees sont des filtres SUR les entreprises : elles
        // suivent donc les droits de `companies`. La destruction reste reservee
        // a l'administration, comme partout ailleurs (« operator = CRUD sans
        // destruction »).
        Route::apiResource('saved-views', SavedViewsController::class)
            ->only(['index', 'show'])->where(['saved_view' => '[0-9]{1,18}'])
            ->middleware('permission:companies.view');
        Route::apiResource('saved-views', SavedViewsController::class)
            ->only(['store', 'update'])->where(['saved_view' => '[0-9]{1,18}'])
            ->middleware('permission:companies.update');
        Route::apiResource('saved-views', SavedViewsController::class)
            ->only(['destroy'])->where(['saved_view' => '[0-9]{1,18}'])
            ->middleware('permission:companies.delete');

        // Audiences (Sprint Pipeline 360°)
        Route::get('/audiences', [AudiencesController::class, 'index'])->middleware('permission:companies.view');
        Route::post('/audiences', [AudiencesController::class, 'store'])
            ->middleware(['permission:companies.update', 'delai-sql:300']);
        // Les deux aperçus de l'écran de création : sous les 30 s du navigateur, qui abandonne alors sans le dire à la base.
        Route::post('/audiences/preview', [AudiencesController::class, 'preview'])
            ->middleware(['permission:companies.update', 'delai-sql:25']);
        Route::get('/audiences/communes', [AudiencesController::class, 'communes'])
            ->middleware(['permission:companies.view', 'delai-sql:25']);
        Route::get('/audiences/{audience}', [AudiencesController::class, 'show'])->middleware('permission:companies.view');
        Route::put('/audiences/{audience}', [AudiencesController::class, 'update'])
            ->middleware('permission:companies.update');
        Route::delete('/audiences/{audience}', [AudiencesController::class, 'destroy'])
            ->middleware('permission:companies.delete');
        Route::post('/audiences/{audience}/refresh', [AudiencesController::class, 'refresh'])
            ->middleware(['permission:companies.update', 'delai-sql:300']);
        Route::get('/audiences/{audience}/members', [AudiencesController::class, 'members'])->middleware('permission:companies.view');
        // 2026-09-30 — à qui l'audience écrirait (aperçu chiffré, rien n'est envoyé).
        Route::get('/audiences/{audience}/destinataires', [AudiencesController::class, 'destinataires'])
            ->middleware('delai-sql:120')->middleware('permission:companies.view');
        Route::post('/audiences/apercu-destinataires', [AudiencesController::class, 'apercuDestinataires'])
            ->middleware(['permission:companies.update', 'delai-sql:25']);

        // Listes manuelles (2026-09-30) : des fiches choisies à la main, sous un
        // nom. Lecture : droits des fiches ; écriture : `companies.update` ;
        // corbeille : `companies.delete`. Rien n'est jamais supprimé.
        Route::get('/listes-manuelles', [ListesManuellesController::class, 'index'])
            ->middleware('permission:companies.view');
        Route::post('/listes-manuelles', [ListesManuellesController::class, 'store'])
            ->middleware('permission:companies.update');
        Route::get('/listes-manuelles/{liste}', [ListesManuellesController::class, 'show'])
            ->middleware('permission:companies.view');
        Route::put('/listes-manuelles/{liste}', [ListesManuellesController::class, 'update'])
            ->middleware('permission:companies.update');
        Route::delete('/listes-manuelles/{liste}', [ListesManuellesController::class, 'destroy'])
            ->middleware('permission:companies.delete');
        Route::post('/listes-manuelles/{liste}/restaurer', [ListesManuellesController::class, 'restaurer'])
            ->withTrashed()
            ->middleware('permission:companies.delete');
        Route::get('/listes-manuelles/{liste}/membres', [ListesManuellesController::class, 'membres'])
            ->middleware('permission:companies.view');
        Route::post('/listes-manuelles/{liste}/membres', [ListesManuellesController::class, 'ajouterMembres'])
            ->middleware('permission:companies.update');
        Route::post('/listes-manuelles/{liste}/membres/retirer', [ListesManuellesController::class, 'retirerMembres'])
            ->middleware('permission:companies.update');
        Route::post('/listes-manuelles/{liste}/import', [ListesManuellesController::class, 'importer'])
            ->middleware(['permission:companies.update', 'delai-sql:300']);

        Route::get('/search', [GlobalSearchController::class, 'index'])->middleware('delai-sql:30')->middleware('permission:companies.view');
        Route::get('/notifications', [NotificationsController::class, 'index']);
        Route::post('/notifications/{n}/read', [NotificationsController::class, 'markRead']);
        Route::post('/notifications/read-all', [NotificationsController::class, 'markAllRead']);
        Route::post('/notifications/test-alerte', [NotificationsController::class, 'testerAlerte'])->middleware(['permission:users.manage', 'throttle:6,1']);

        // RGPD + AI Act + audit
        //
        // 🔴 CES ROUTES N'EXIGEAIENT AUCUNE PERMISSION. N'importe quel compte
        // authentifie - y compris un `viewer`, cense etre en LECTURE SEULE -
        // pouvait deposer une demande d'effacement et la TRAITER, donc effacer
        // ou exporter les donnees de n'importe quelle personne.
        // Mesure le 2026-08-19 (audit 360, B15-010, S0).
        //
        // Les permissions existaient deja et le modele etait juste : `viewer` et
        // `operator` ont `rgpd.view` (consulter) ; depuis L3c-0, SEUL `owner` a
        // `rgpd.handle` (agir) : il est retire du role `admin`. Elles
        // n'etaient simplement jamais exigees.
        // Sans contact depuis plus de 3 ans : propriétaire ou administrateur (`users.manage`) ; une fiche à la fois.
        Route::get('/rgpd/sans-contact', [ListeTroisAnsController::class, 'index'])->middleware('permission:users.manage');
        Route::post('/rgpd/sans-contact/{contact}/garder', [ListeTroisAnsController::class, 'garder'])->where('contact', '[0-9]{1,18}')->middleware('permission:users.manage');
        Route::post('/rgpd/sans-contact/{contact}/marquer', [ListeTroisAnsController::class, 'marquer'])->where('contact', '[0-9]{1,18}')->middleware('permission:users.manage');
        Route::post('/rgpd/sans-contact/{contact}/effacer', [ListeTroisAnsController::class, 'effacer'])->where('contact', '[0-9]{1,18}')->middleware(['permission:users.manage', 'permission:rgpd.handle']);
        Route::get('/rgpd/requests', [RgpdRequestsController::class, 'index'])
            ->middleware('permission:rgpd.view');
        Route::post('/rgpd/requests', [RgpdRequestsController::class, 'store'])
            ->middleware('permission:rgpd.handle');
        // Motif a chiffres : la cle de `rgpd_requests` est un ENTIER. Sans cette
        // contrainte, un identifiant malforme atteint Postgres et rend 500 au
        // lieu de 404 - la route ne doit pas laisser passer ce qu'elle ne sait
        // pas resoudre.
        Route::post('/rgpd/requests/{req}/process', [RgpdRequestsController::class, 'process'])
            ->where('req', '[0-9]{1,18}')
            ->middleware('permission:rgpd.handle');
        // Avant la remise : les fiches à départager quand plusieurs noms partagent l'adresse.
        Route::get('/rgpd/requests/{req}/fiches', [RgpdRequestsController::class, 'fiches'])
            ->where('req', '[0-9]{1,18}')
            ->middleware('permission:rgpd.handle');
        // Lien d'un dossier perdu ou expiré : le propriétaire en refait un.
        Route::post('/rgpd/requests/{req}/lien', [RgpdRequestsController::class, 'lien'])
            ->where('req', '[0-9]{1,18}')
            ->middleware('permission:rgpd.handle');
        Route::get('/ai-act/register', [AiActRegisterController::class, 'index'])->middleware('permission:companies.view');
        Route::post('/ai-act/register', [AiActRegisterController::class, 'store'])
            ->middleware('permission:rgpd.handle');
        // Le journal d'audit est un element de preuve : il se consulte avec
        // `audit.view`, que ni `viewer` ni `operator` ne portent (B16-004).
        Route::get('/audit-logs', [AuditLogsController::class, 'index'])
            ->middleware('permission:audit.view');
        // Meme droit que la lecture du journal : l'etat d'integrite de la chaine
        // est une information d'audit, pas une donnee publique.
        Route::get('/audit-logs/verify-chain', [AuditLogsController::class, 'verifyChain'])
            ->middleware('permission:audit.view');

        // Sprint H4 — Dashboard observabilité (KPI cards + recent events).
        // 2026-10-03 : `delai-sql:20` — aucune requête de la route ne dépasse
        // 20 s ; le calcul lui-même tient dans un budget d'environ 20 s
        // (`ObservabilityController::BUDGET_MS`, plancher 500 ms par requête,
        // au pire ≈ 25 s), le délai SQL valant par requête et non pour la route.
        Route::get('/observability/summary', [ObservabilityController::class, 'summary'])
            ->middleware('delai-sql:20')->middleware('permission:workspaces.manage');

        // --- Scraping Campaigns (Sprint 19.7) ------------------------------
        Route::get('/campaigns', [ScrapingCampaignsController::class, 'index'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');
        Route::post('/campaigns', [ScrapingCampaignsController::class, 'store'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::get('/campaigns/{campaign}', [ScrapingCampaignsController::class, 'show'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');
        Route::put('/campaigns/{campaign}', [ScrapingCampaignsController::class, 'update'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::delete('/campaigns/{campaign}', [ScrapingCampaignsController::class, 'destroy'])
            ->middleware(['throttle:scraper-launch', 'permission:companies.delete']);
        Route::post('/campaigns/{campaign}/start', [ScrapingCampaignsController::class, 'start'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/campaigns/{campaign}/pause', [ScrapingCampaignsController::class, 'pause'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/campaigns/{campaign}/resume', [ScrapingCampaignsController::class, 'resume'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/campaigns/{campaign}/cancel', [ScrapingCampaignsController::class, 'cancel'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        // Lot 3 : archiver = masquer de la vue par défaut, sans rien supprimer.
        Route::post('/campaigns/{campaign}/archive', [ScrapingCampaignsController::class, 'archive'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/campaigns/{campaign}/unarchive', [ScrapingCampaignsController::class, 'unarchive'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::get('/campaigns/{campaign}/stats', [ScrapingCampaignsController::class, 'stats'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');

        // --- V1-27 : systèmes de collecte (registre) et leurs passages, droit « scraping.run » ---
        Route::get('/collecte/systemes', [CollecteController::class, 'systemes'])
            ->middleware(['throttle:scraper-list', 'permission:scraping.run']);
        Route::get('/collecte/systemes/{cle}/passages', [CollecteController::class, 'passages'])
            ->middleware(['throttle:scraper-list', 'permission:scraping.run']);
        // V3-12 — lancer UNE collecte de la liste blanche (jamais une commande libre).
        Route::post('/collecte/systemes/{cle}/lancer', [CollecteController::class, 'lancer'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);

        // --- Collectes (DM0-COL) : alias de /campaigns, même contrôleur, mêmes droits ----
        Route::get('/collectes', [ScrapingCampaignsController::class, 'index'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');
        Route::post('/collectes', [ScrapingCampaignsController::class, 'store'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::get('/collectes/{campaign}', [ScrapingCampaignsController::class, 'show'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');
        Route::put('/collectes/{campaign}', [ScrapingCampaignsController::class, 'update'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::delete('/collectes/{campaign}', [ScrapingCampaignsController::class, 'destroy'])
            ->middleware(['throttle:scraper-launch', 'permission:companies.delete']);
        Route::post('/collectes/{campaign}/start', [ScrapingCampaignsController::class, 'start'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/collectes/{campaign}/pause', [ScrapingCampaignsController::class, 'pause'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/collectes/{campaign}/resume', [ScrapingCampaignsController::class, 'resume'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/collectes/{campaign}/cancel', [ScrapingCampaignsController::class, 'cancel'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/collectes/{campaign}/archive', [ScrapingCampaignsController::class, 'archive'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::post('/collectes/{campaign}/unarchive', [ScrapingCampaignsController::class, 'unarchive'])
            ->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
        Route::get('/collectes/{campaign}/stats', [ScrapingCampaignsController::class, 'stats'])
            ->middleware('throttle:scraper-list')->middleware('permission:companies.view');

        // --- Lot L6 — Console CRM v2 ---------------------------------------
        //
        // Historique : ces routes devaient impérativement précéder le stub
        // Phase 2 `Route::any('/crm{any?}')`, qui capturait tout `/v1/crm/*`
        // et répondait 501. Ce fourre-tout a été RETIRÉ (F7, étape 0) : le
        // groupe ci-dessous est désormais le seul propriétaire de `/v1/crm/*`,
        // et toute sous-route non déclarée répond 404 — plus 501.
        //
        // Drapeau `crm.console_v2` (défaut false) → 404 sur tout ce groupe.
        // `GET /config/features` est délibérément HORS du groupe : c'est lui qui
        // annonce l'état du drapeau, le mettre derrière serait circulaire.
        Route::get('/config/features', [FeaturesController::class, 'index']);

        // Référentiels géographiques (régions, départements) : alimentent les
        // listes déroulantes de filtre. Servis depuis la BASE, pas recopiés
        // dans le frontend — une liste recopiée finit toujours par diverger.
        Route::get('/referentiels/geo', [ReferentielsGeoController::class, 'index'])->middleware('permission:companies.view');

        Route::middleware('crm-console')->prefix('crm')->group(function () {
            Route::get('/journal', [JournalController::class, 'index'])->middleware('permission:audit.view');
            Route::get('/droits', [DroitsController::class, 'index'])->middleware('permission:users.manage');
            Route::get('/contacts-hub', [ContactsHubController::class, 'index'])->middleware('permission:companies.view');
            Route::get('/contacts-hub/counts', [ContactsHubController::class, 'counts'])->middleware('permission:companies.view');
            // G1-B : corbeille douce. `corbeille` AVANT `/contacts/{contactId}` (sinon pris pour un identifiant).
            // G1-C : ajout rapide. Avant `/contacts/{contactId}` (sinon `doublons` serait pris pour un identifiant).
            Route::get('/contacts/doublons', [ContactsGestesController::class, 'doublons'])->middleware(['throttle:scraper-list', 'permission:companies.view']);
            Route::post('/contacts', [ContactsGestesController::class, 'ajouter'])->middleware('permission:companies.create');
            // G1-D : import. Avant `/contacts/{contactId}` ; synchrone (1 000 lignes au plus).
            Route::post('/contacts/import/controle', [ContactsGestesController::class, 'importControle'])->middleware(['permission:companies.create', 'delai-sql:300']);
            Route::post('/contacts/import', [ContactsGestesController::class, 'importer'])->middleware(['throttle:6,1', 'permission:companies.create', 'delai-sql:300']);
            Route::get('/contacts/import/{id}', [ContactsGestesController::class, 'importSuivi'])->whereUuid('id')->middleware(['permission:companies.create', 'delai-sql:300']);
            // Relations LinkedIn (lot A) : propriétaire seul. Le contrôle n'écrit rien ; aucun appel vers LinkedIn.
            Route::get('/relations-linkedin', [RelationsLinkedinController::class, 'index'])->middleware('permission:workspaces.manage');
            Route::post('/relations-linkedin/controle', [RelationsLinkedinController::class, 'controle'])->middleware(['throttle:10,1,relations-linkedin-controle', 'permission:workspaces.manage', 'delai-sql:300']);
            Route::post('/relations-linkedin/importer', [RelationsLinkedinController::class, 'importer'])->middleware(['throttle:6,1', 'permission:workspaces.manage', 'delai-sql:300']);
            Route::get('/relations-linkedin/export', [RelationsLinkedinController::class, 'exporter'])->middleware(['throttle:10,1,relations-linkedin-export', 'permission:workspaces.manage']);
            Route::get('/relations-linkedin/{id}/fiches', [RelationsLinkedinController::class, 'fiches'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
            Route::post('/relations-linkedin/{id}/rattacher', [RelationsLinkedinController::class, 'rattacher'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
            Route::post('/relations-linkedin/{id}/meme-personne', [RelationsLinkedinController::class, 'memePersonne'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
            Route::post('/relations-linkedin/{id}/autre-personne', [RelationsLinkedinController::class, 'autrePersonne'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
            Route::post('/relations-linkedin/{id}/retirer', [RelationsLinkedinController::class, 'retirer'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
            Route::get('/contacts/corbeille', [ContactsGestesController::class, 'corbeille'])->middleware('permission:companies.view');
            Route::post('/contacts/{contactId}/retirer', [ContactsGestesController::class, 'retirer'])->where('contactId', '[0-9]{1,18}')->middleware('permission:companies.delete');
            Route::post('/contacts/{contactId}/restaurer', [ContactsGestesController::class, 'restaurer'])->where('contactId', '[0-9]{1,18}')->middleware('permission:companies.delete');
            Route::patch('/contacts/{contactId}', [ContactsGestesController::class, 'modifier'])->where('contactId', '[0-9]{1,18}')->middleware('permission:companies.update');
            // G1-E : appel, rappel (fiche personne) et export. `export` AVANT `/contacts/{contactId}`.
            Route::post('/contacts/export', [ContactsGestesController::class, 'exporter'])
                ->middleware(['throttle:origines-export', 'permission:data.export', 'permission:contacts.view_pii', 'delai-sql:300']);
            Route::post('/persons/{personKey}/appels', [ContactsGestesController::class, 'appel'])->middleware('permission:companies.update');
            Route::post('/persons/{personKey}/rappel', [ContactsGestesController::class, 'rappel'])->middleware('permission:companies.update');
            Route::post('/persons/{personKey}/notes', [ContactsGestesController::class, 'note'])->middleware('permission:companies.update');
            Route::post('/contacts-pris', [ContactPrisController::class, 'noter'])->middleware(['throttle:120,1', 'permission:companies.update']);
            Route::post('/contacts-pris/{id}/annuler', [ContactPrisController::class, 'annuler'])->where('id', '[0-9]{1,18}')->middleware(['throttle:120,1', 'permission:companies.update']);
            // N12 (03/10/2026) — provenance tiers d'une personne : rôle owner
            // SEULEMENT (contrôlé par le contrôleur, 403 pour tout autre rôle).
            Route::get('/contacts/{contactId}/provenances-tiers', [ProvenancesTiersController::class, 'index'])
                ->where('contactId', '[0-9]{1,18}')->middleware('permission:companies.view');
            // N13 (03/10/2026) — propositions venues d'un tiers : rôle owner
            // SEULEMENT (contrôlé par le contrôleur, 403 pour tout autre rôle).
            // Aucune route ne CRÉE de proposition : rien n'est branché à Partners.
            Route::get('/propositions', [PropositionsController::class, 'index'])->middleware('permission:companies.view');
            // `permission:` (garde F36-001) EN PLUS du contrôle owner du contrôleur.
            Route::post('/propositions/{id}/accepter', [PropositionsController::class, 'accepter'])
                ->where('id', '[0-9]{1,18}')
                ->middleware('permission:companies.update');
            Route::post('/propositions/{id}/refuser', [PropositionsController::class, 'refuser'])
                ->where('id', '[0-9]{1,18}')
                ->middleware('permission:companies.update');

            Route::get('/candidates', [CandidatesController::class, 'index'])->middleware('permission:companies.view');
            Route::get('/candidates/counts', [CandidatesController::class, 'counts'])->middleware('permission:companies.view');

            Route::get('/persons/{personKey}/timeline', [PersonTimelineController::class, 'show'])->middleware('permission:companies.view');
            Route::get('/persons/{personKey}/chronologie', [FicheChronologieController::class, 'index'])->middleware('permission:companies.view');
            Route::get('/persons/{personKey}/textes/reponse/{id}', [FicheTexteController::class, 'reponse'])->where('id', '[0-9]{1,18}')->middleware(['permission:users.manage', 'permission:contacts.view_pii', LimiteLectureTexte::class]);
            Route::get('/persons/{personKey}/textes/{genre}/{id}', [FicheTexteController::class, 'activite'])->whereIn('genre', ['appel', 'note'])->where('id', '[0-9]{1,18}')->middleware(['permission:contacts.view_pii', LimiteLectureTexte::class]);
            Route::get('/persons/{personKey}/canaux', [FicheCanauxController::class, 'index'])->middleware('permission:companies.view');
            Route::post('/persons/{personKey}/canaux/{cible}/ecarter', [FicheCanauxController::class, 'ecarter'])->middleware('permission:workspaces.manage');

            // Lot G2-A — « Mes tâches » (cahier G1-G2 § 8). `rappel-matin`
            // précède `{id}` (contraint aux chiffres) ; le réglage est refusé (409).
            // G2-D : affaires. Aucune route de suppression (test de source).
            Route::get('/affaires', [AffairesController::class, 'index'])->middleware('permission:companies.view');
            Route::post('/affaires', [AffairesController::class, 'store'])->middleware('permission:companies.update');
            Route::patch('/affaires/{id}', [AffairesController::class, 'deplacer'])->where('id', '[0-9]{1,18}')->middleware('permission:companies.update');
            Route::put('/affaires/{id}', [AffairesController::class, 'modifier'])->where('id', '[0-9]{1,18}')->middleware('permission:companies.update');
            Route::get('/taches', [TachesController::class, 'index'])->middleware('permission:companies.view');
            Route::post('/taches', [TachesController::class, 'store'])->middleware('permission:companies.update');
            Route::put('/taches/rappel-matin', [TachesController::class, 'rappelMatin'])->middleware('permission:companies.update');
            Route::patch('/taches/{id}', [TachesController::class, 'marquer'])->where('id', '[0-9]{1,18}')->middleware('permission:companies.update');

            // Lot L4-C — « Personnes (lettre et guide) ». Les segments fixes
            // (`counts`, `export`) précèdent `{id}`, contraint aux chiffres.
            Route::get('/personnes', [PersonnesController::class, 'index'])->middleware('permission:companies.view');
            // V2-31 — apporteurs sous contrat, LECTURE seule (aucune écriture ici).
            Route::get('/reseau-apporteurs', [ReseauApporteursController::class, 'index'])->middleware('permission:companies.view');
            Route::get('/reseau-apporteurs/{id}', [ReseauApporteursController::class, 'show'])->middleware('permission:companies.view');
            // V2-31b — lien « Voir dans le CRM Pro » du site. Le nom sert à `bootstrap/app.php` : sans droit = 404, pas 403.
            Route::get('/reseau/lien/{uuid}', [ReseauApporteursController::class, 'lien'])->middleware(['throttle:60,1,reseau-lien', 'permission:companies.view'])->name('crm.reseau.lien');
            // V2-36c — segments des apporteurs : nombres seulement, validation journalisée, aucun envoi.
            Route::get('/reseau-segments/criteres', [ReseauSegmentsController::class, 'criteres'])->middleware('permission:companies.view');
            Route::post('/reseau-segments/apercu', [ReseauSegmentsController::class, 'apercu'])->middleware(['permission:companies.update', 'throttle:60,1']);
            Route::post('/reseau-segments/controle-contenu', [ReseauSegmentsController::class, 'controle'])->middleware(['permission:companies.update', 'throttle:120,1']);
            Route::post('/reseau-segments/validations', [ReseauSegmentsController::class, 'valider'])->middleware(['permission:workspaces.manage', 'throttle:30,1']);
            // MC-06 — contacts transmis par les apporteurs, « À valider ». Rôle owner SEULEMENT (contrôlé par le contrôleur, 403 sinon) ;
            // 503 tant que la réception est fermée. Aucun filtre ni tri par apporteur (422).
            Route::get('/reseau/a-valider', [ReseauAValiderController::class, 'index'])->middleware('permission:companies.view');
            Route::get('/reseau/a-valider/journal', [ReseauAValiderController::class, 'journal'])->middleware('permission:companies.view');
            Route::get('/reseau/a-valider/{id}', [ReseauAValiderController::class, 'show'])->where('id', '[0-9]{1,18}')->middleware('permission:companies.view');
            Route::post('/reseau/a-valider/{id}/valider', [ReseauAValiderController::class, 'valider'])->where('id', '[0-9]{1,18}')->middleware('permission:companies.update');
            Route::post('/reseau/a-valider/{id}/coordonnees', [ReseauAValiderController::class, 'coordonnees'])->where('id', '[0-9]{1,18}')->middleware(['throttle:60,1,reseau-coordonnees', 'permission:companies.update']);
            Route::post('/reseau/a-valider/{id}/refuser', [ReseauAValiderController::class, 'refuser'])->where('id', '[0-9]{1,18}')->middleware('permission:companies.update');
            Route::post('/reseau/a-valider/lots/{lot}/annuler', [ReseauAValiderController::class, 'annuler'])->whereUuid('lot')->middleware('permission:companies.update');
            Route::get('/personnes/counts', [PersonnesController::class, 'counts'])->middleware('delai-sql:120')->middleware('permission:companies.view');
            Route::get('/personnes/export', [PersonnesController::class, 'export'])
                ->middleware(['throttle:scraper-list', 'permission:data.export', 'delai-sql:300']);
            // PR-A (L2-back) — API de LECTURE des origines. Derrière l'interrupteur
            // `origines.lecture_enabled` (éteint → 404) ET la fonction d'espace
            // `origines.lecture` (L6). Segments fixes AVANT `{personneId}`.
            Route::get('/origines/apercu', [OriginesController::class, 'apercu'])->middleware(['throttle:scraper-list', 'delai-sql:120'])->middleware('permission:companies.view');
            Route::get('/origines/par-reseau', [OriginesController::class, 'parReseau'])->middleware(['throttle:scraper-list', 'delai-sql:120'])->middleware('permission:companies.view');
            Route::get('/origines/par-mot', [OriginesController::class, 'parMot'])->middleware(['throttle:scraper-list', 'delai-sql:120'])->middleware('permission:companies.view');
            Route::get('/origines/par-guide', [OriginesController::class, 'parGuide'])->middleware(['throttle:scraper-list', 'delai-sql:120'])->middleware('permission:companies.view');
            Route::get('/origines/tendance', [OriginesController::class, 'tendance'])->middleware(['throttle:scraper-list', 'delai-sql:120'])->middleware('permission:companies.view');
            Route::get('/origines/personnes', [OriginesController::class, 'personnes'])->middleware(['throttle:scraper-list', 'delai-sql:120'])->middleware('permission:companies.view');
            Route::get('/origines/export', [OriginesController::class, 'export'])
                ->middleware(['throttle:origines-export', 'permission:data.export', 'permission:contacts.view_pii', 'delai-sql:300']);
            Route::get('/personnes/{personneId}/origines', [OriginesController::class, 'historique'])
                ->where('personneId', '[0-9]{1,18}')->middleware(['throttle:origines-historique', 'delai-sql:120'])->middleware('permission:companies.view');
            Route::get('/personnes/{personneId}', [PersonnesController::class, 'show'])->where('personneId', '[0-9]{1,18}')->middleware('permission:companies.view');
            Route::post('/personnes/{personneId}/taches', [PersonnesController::class, 'storeTache'])
                ->where('personneId', '[0-9]{1,18}')
                ->middleware('permission:companies.update');
            Route::post('/personnes/{personneId}/taches/{activityId}/terminer', [PersonnesController::class, 'terminerTache'])
                ->where('personneId', '[0-9]{1,18}')
                ->where('activityId', '[0-9]{1,18}')
                ->middleware('permission:companies.update');
            Route::post('/personnes/{personneId}/rattacher', [PersonnesController::class, 'rattacher'])
                ->where('personneId', '[0-9]{1,18}')
                ->middleware('permission:companies.update');

            // Lot 13 — choisir l'entreprise d'un rattachement en la CHERCHANT
            // (nom, ville, code postal, SIREN, SIRET) au lieu de taper son
            // identifiant interne. Plafond court : une recherche trop large
            // est annulée et l'écran demande de préciser.
            // `throttle:60,1` (par compte) : appelé à la frappe par conception,
            // un mot courant pouvant tenir 8 s, des rafales parallèles
            // affameraient les autres écrans (relecture sécurité de la #287).
            Route::get('/entreprises/choix', [ChoixEntrepriseController::class, 'index'])
                ->middleware(['throttle:60,1', 'delai-sql:8'])->middleware('permission:companies.view');

            // `/arbitrage/{activityId}/…` : les segments fixes précèdent, aucun
            // conflit possible avec un identifiant numérique.
            Route::get('/arbitrage', [ArbitrageController::class, 'index'])->middleware('permission:companies.view');
            Route::post('/arbitrage/{activityId}/attach', [ArbitrageController::class, 'attach'])
                ->where('activityId', '[0-9]{1,18}')
                ->middleware('permission:companies.update');
            Route::post('/arbitrage/{activityId}/dismiss', [ArbitrageController::class, 'dismiss'])
                ->where('activityId', '[0-9]{1,18}')
                ->middleware('permission:companies.update');

            Route::post('/bulk', BulkController::class)->middleware(['permission:companies.update', 'delai-sql:300']);

            // Pastilles « À traiter » du menu (audit UX lot 8) : les totaux des
            // files « Doublons à vérifier » et « Personnes à rattacher », par
            // les MÊMES requêtes que leurs écrans. Appelée par le menu, sur
            // tous les écrans, toutes les 60 s : trois secondes au plus, un
            // compteur qui les dépasse vaut `null` (pas de pastille).
            Route::get('/a-traiter/compteurs', [ATraiterController::class, 'compteurs'])->middleware('delai-sql:3')->middleware('permission:companies.view');
        });

        // --- Phase 2 (stubs, retournent 501 Not Implemented) ---------------
        // Note : /campaigns retiré — implémenté en Sprint 19.7 ci-dessus.
        //
        // 🔴 F7 — `/crm{any?}` et `/analytics{any?}` RETIRÉS (préalable étape 0).
        // Ces deux noms sont ceux du chantier CRM cible : un fourre-tout qui
        // répond « non implémenté » sous le vocabulaire même du chantier à
        // venir est un piège de nommage — il capturait silencieusement toute
        // sous-route `/crm/*` non encore déclarée par la console v2, et un
        // futur endpoint CRM oublié dans le groupe `crm-console` aurait répondu
        // 501 au lieu de 404. Désormais : ce qui n'est pas déclaré est 404.
        // Le groupe `crm-console` ci-dessus reste l'UNIQUE propriétaire de
        // `/v1/crm/*`. Garde : `tests/Feature/PasDeStub501SousCrmEtAnalyticsTest.php`.
        //
        // `/cold-email` et `/linkedin` sont CONSERVÉS à dessein : ces noms
        // n'entrent en collision avec aucun nom du cahier des charges, et le
        // lot campagnes est hors périmètre.
        Route::any('/cold-email{any?}', ColdEmailController::class)->where('any', '.*');
        Route::any('/linkedin{any?}', LinkedInController::class)->where('any', '.*');
    });
});

// --- Internal endpoints (HMAC signed, no Sanctum) ---------------------------
Route::prefix('internal')->group(function () {
    Route::post('/scraper-result', [ScraperResultController::class, 'store'])->name('internal.scraper-result');

    // Lot L2 — ingestion des événements du site axion-ia.com. Signée HMAC par
    // la classe durcie `App\Support\HmacSignature` — secret vide = porte
    // fermée, horodatage DANS le corps signé, comparaison à temps constant —
    // et gatée par CRM_INGEST_ENABLED : tant que le drapeau est à OFF,
    // l'endpoint répond 503 et n'écrit rien.
    //
    // 🔑 C'EST CE CANAL-CI LE PATRON À COPIER, pas `/scraper-result`.
    // Constat P5-HMAC-001 : cette ligne disait « même patron que
    // scraper-result », et c'était à l'envers. `/scraper-result` portait la
    // vérification réimplémentée à la main qui a produit F37-001 (S0) : secret
    // vide = porte OUVERTE, aucun horodatage. Elle est désormais corrigée et
    // passe par la même classe — mais le prochain canal machine-à-machine se
    // copie sur `HmacSignature`, pas sur un contrôleur.
    Route::post('/site-sync', [SiteSyncController::class, 'store'])
        ->middleware(['throttle:internal', 'delai-sql:300'])
        ->name('internal.site-sync');

    // Lot L4 — volet RGPD du même canal : art. 15/17 en une action sur les
    // deux systèmes. Même HMAC, même drapeau (503 tant que fermé).
    Route::post('/site-sync/gdpr', [SiteGdprController::class, 'store'])
        ->middleware(['throttle:internal', 'delai-sql:300'])
        ->name('internal.site-sync.gdpr');

    // V2-39 — liste des entreprises à ne pas démarcher (SIREN/SIRET + date de fin, sans motif). Même signature que `site-sync`,
    // drapeau `CRM_NE_PAS_DEMARCHER_ENABLED` fermé par défaut (503, rien n'est écrit).
    Route::post('/ne-pas-demarcher', [NePasDemarcherController::class, 'store'])
        ->middleware(['throttle:internal', 'delai-sql:300'])
        ->name('internal.ne-pas-demarcher');

    // Étape 0, ligne 3 ter (F18) — rebonds et plaintes du service d'envoi
    // transactionnel → liste de suppression. Jeton partagé dans l'URL (`?t=`),
    // 503 tant que `MAIL_WEBHOOK_TOKEN` est absent, n'envoie rien.
    Route::post('/email/zeptomail', [ZeptoMailWebhookController::class, 'store'])
        ->middleware('throttle:internal')
        ->name('internal.email.zeptomail');

    // V2-17b — canal collecte/v1 : l'exécuteur tire un travail et renvoie son résultat. FERMÉ par défaut
    // (`CRM_COLLECTE_CANAL_ENABLED=false` → 503), signé, nonce à usage unique. N'écrit que dans `collecte_travaux`.
    Route::post('/collecte/v1/tirer', [CollecteCanalController::class, 'tirer'])
        ->middleware(['throttle:internal', VerificateurCanalCollecte::class])
        ->name('internal.collecte.tirer');
    Route::post('/collecte/v1/resultat', [CollecteCanalController::class, 'resultat'])
        ->middleware(['throttle:internal', VerificateurCanalCollecte::class])
        ->name('internal.collecte.resultat');

    // Lot N11 — SOCLE du futur canal Axion Partners, FERMÉ par défaut
    // (`CRM_PARTNERS_MODE=off` → le 404 d'une route absente). Une seule route,
    // TECHNIQUE : signée (`X-Partners-Timestamp` / `-Kid` / `-Signature`, sur
    // « horodatage.MÉTHODE chemin.Idempotency-Key.corps », signature v2),
    // corps borné à 256 Kio, anti-rejeu, idempotente ; elle
    // n'écrit que sa ligne d'idempotence. AUCUNE route métier tant que le
    // contrat n'est pas figé. ⛔ Jamais comme sonde de supervision.
    // Le tri de priorité de Laravel 12 place le limiteur AVANT le
    // vérificateur : `throttle:partners` ne limite donc RIEN en `off`
    // (`RouteServiceProvider`), pour ne poser ni `X-RateLimit-*` ni 429.
    Route::post('/partners/v1/ping', PartnersPingController::class)
        ->middleware(['throttle:partners', VerificateurCanalPartners::class])
        ->name('internal.partners.ping');

    // V2-21 — réception signée d'un apporteur sous contrat (ADR V2-18). Même canal N11 ;
    // drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO` fermé (défaut) = 503.
    Route::post('/partners/v1/reseau-apporteur-synchro', ReseauApporteurSynchroController::class)
        ->middleware(['throttle:partners', VerificateurCanalPartners::class])
        ->name('internal.partners.reseau-apporteur-synchro');

    // V2-36c — indicateurs des apporteurs. Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_INDICATEURS` fermé = 503.
    Route::post('/partners/v1/reseau-apporteur-indicateurs', ReseauApporteurIndicateursController::class)
        ->middleware(['throttle:partners', VerificateurCanalPartners::class])
        ->name('internal.partners.reseau-apporteur-indicateurs');

    // V3-06 — déclarations d'apporteurs (entreprise + contact). Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION` fermé = 503.
    Route::post('/partners/v1/reseau-apporteur-declaration', ReseauApporteurDeclarationController::class)
        ->middleware(['throttle:partners', VerificateurCanalPartners::class])
        ->name('internal.partners.reseau-apporteur-declaration');

    // V3-08a — « Compléter » une entreprise (liste fermée, sans personne). Drapeau `CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE` fermé = 503.
    Route::post('/partners/v1/reseau-complement-entreprise', ReseauComplementEntrepriseController::class)
        ->middleware(['throttle:partners', VerificateurCanalPartners::class])
        ->name('internal.partners.reseau-complement-entreprise');
    // MC-03 — contact transmis par un apporteur (file « À valider »). Drapeau `CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED` fermé = 503.
    Route::post('/partners/v1/reseau-enrichissement-contact', ReseauEnrichissementContactController::class)
        ->middleware(['throttle:partners', VerificateurCanalPartners::class])
        ->name('internal.partners.reseau-enrichissement-contact');

    // V3-05 — présentation démentie. Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_DEMENTI` fermé = 503.
    Route::post('/partners/v1/reseau-apporteur-dementi', ReseauApporteurDementiController::class)
        ->middleware(['throttle:partners', VerificateurCanalPartners::class])
        ->name('internal.partners.reseau-apporteur-dementi');

    // V4-02 — canal « espace apporteur », ÉTEINT par défaut (`CRM_ESPACE_APPORTEUR_MODE=off` → 404 vide).
    Route::middleware([LimiteCanalEspace::class, VerificateurCanalEspace::class])->prefix('espace-apporteur/v1')->group(function () {
        Route::post('/ping', [EspaceApporteurController::class, 'ping'])->name('internal.espace-apporteur.ping');
        // V4-03 — annuaire (lecture), en POST : aucun critère ni SIRET dans l'URL.
        Route::post('/entreprises/recherche', [EspaceAnnuaireController::class, 'recherche'])->middleware('delai-sql:3')
            ->name('internal.espace-apporteur.entreprises.recherche');
        Route::post('/entreprises/fiche', [EspaceAnnuaireController::class, 'fiche'])->middleware('delai-sql:3')
            ->name('internal.espace-apporteur.entreprises.fiche');
        // Attrape-tout : sans lui, le routeur répondrait autrement (405, message) que le canal.
        Route::any('/{reste?}', [EspaceApporteurController::class, 'absente'])->where('reste', '.*')
            ->name('internal.espace-apporteur.absente');
    });
});
