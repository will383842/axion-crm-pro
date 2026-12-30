<?php

/*
|--------------------------------------------------------------------------
| Drapeaux du chantier « centralisation CRM » (autopilot 2026-08-13)
|--------------------------------------------------------------------------
|
| Stratégie git du chantier : fusion progressive derrière drapeaux. Tout le
| code livré avant l'activation finale doit être INERTE — c'est-à-dire que,
| tous drapeaux à OFF, le comportement observable est identique à celui d'avant
| la PR. Le rollback d'un lot est alors « remettre le drapeau à OFF », sans
| revert ni restauration de base.
|
| Référence : _PLANS/2026-08-13_ORDRE-MISSION-AUTOPILOT-CRM.md
|             (§ STRATÉGIE GIT — FUSION PROGRESSIVE DERRIÈRE DRAPEAUX)
|
*/

return [

    /*
    | L0 — isolation.
    |
    | `db_app_role` : quand ce drapeau est à true, l'application se connecte à
    | Postgres avec le rôle NON-PROPRIÉTAIRE `axion_app` au lieu du rôle
    | `axion` (qui est SUPERUSER + BYPASSRLS : vérifié en prod le 2026-08-14,
    | `SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname='axion'` →
    | t / t). C'est CE drapeau qui rend la Row Level Security réellement
    | opérante : tant qu'il est à false, les policies — même en FORCE — sont
    | intégralement contournées par le superutilisateur, donc le durcissement
    | SQL est inerte.
    |
    | Les migrations continuent de tourner avec le rôle propriétaire
    | (connexion `pgsql_owner`, cf. config/database.php).
    */
    'db_app_role' => env('CRM_DB_APP_ROLE_ENABLED', false),

    /*
    | G4-A — garde de démarrage : en production, refuser de démarrer si le rôle
    | applicatif n'est pas en place (voir `GardeRoleApplicatif`). Éteinte par
    | défaut. L'allumer est un geste de production, jamais fait par le code.
    */
    'garde_role_applicatif' => env('CRM_GARDE_ROLE_APPLICATIF', false),

    /*
    | `strict_workspace_scope` : ceinture applicative (la RLS est la bretelle).
    | Quand il est à true :
    |   - les modèles workspace-scopés portent un global scope Eloquent qui
    |     filtre sur le workspace courant ;
    |   - une lecture/écriture SANS contexte workspace lève
    |     MissingWorkspaceContextException au lieu de renvoyer silencieusement
    |     zéro ligne.
    |
    | Ce second point est le cœur du piège identifié à la contre-vérification :
    | avec des policies strictes, un job Horizon ou une commande artisan qui
    | « oublie » de poser le contexte ne voit AUCUNE ligne et ne fait donc RIEN,
    | tout en sortant en succès. Un cron vert qui ne purge rien est le pire des
    | échecs — on exige donc un échec BRUYANT.
    */
    'strict_workspace_scope' => env('CRM_STRICT_WORKSPACE_SCOPE', false),

    /*
    |--------------------------------------------------------------------------
    | Mode simulacre
    |--------------------------------------------------------------------------
    |
    | 🔴 CETTE CLE EXISTE PARCE QUE `env('MOCK_MODE', true)` ETAIT LU AU MOMENT
    | DE LA REQUETE, dans le code applicatif.
    |
    | Quand `php artisan config:cache` a tourne - et l'entrypoint de production
    | le tente a chaque demarrage - Laravel NE CHARGE PLUS le fichier `.env`.
    | `env()` rend alors sa valeur PAR DEFAUT, ici `true` : la production se
    | croyait en mode simulacre, et les courriels d'authentification (lien
    | magique, reinitialisation) n'etaient jamais envoyes, meme avec un SMTP
    | parfaitement configure. `MOCK_MODE=false` etait pourtant bien pose sur le
    | serveur - il n'etait simplement plus lu.
    |
    | C'est la raison pour laquelle on ne lit jamais `env()` ailleurs que dans un
    | fichier de configuration. Mesure le 2026-08-19 (audit 360, F40-002).
    |
    */
    'mock_mode' => env('MOCK_MODE', true),

    /*
    |--------------------------------------------------------------------------
    | 🔑 `mock_mail` — LE COURRIEL SE DEVERROUILLE SEUL
    |--------------------------------------------------------------------------
    |
    | POURQUOI CE DRAPEAU EXISTE. `MOCK_MODE` est un interrupteur GENERAL.
    | Mesure du 2026-08-24 : il commande aussi `BlacklistsCheck` (qui declare
    | toutes les IP saines tant qu'il est vrai), `SignalsNightlyScan` (no-op),
    | et les imports `ImportIgnAdminExpress` / `ImportNaf` / `ImportRpps`, qui
    | lisent des fixtures au lieu des sources reelles.
    |
    | Autrement dit : qui voulait seulement recevoir les invitations par
    | courriel devait, du meme geste, reveiller un scan nocturne et trois
    | imports sur des API externes. Un reglage de production ne doit pas forcer
    | ce marche-la.
    |
    | Le repli sur `MOCK_MODE` garde le comportement existant : rien ne change
    | pour qui ne pose pas `MOCK_MAIL`. C'est le patron DEJA employe dans ce
    | depot par `MOCK_IGN`, `MOCK_RPPS` et `MOCK_INSEE` — on etend, on
    | n'invente pas (§28.5).
    |
    | En production, `MOCK_MAIL=false` suffit a faire partir les liens de
    | reinitialisation et d'invitation, sans toucher au reste.
    |
    | ⚠️ `env()` ICI ET NULLE PART AILLEURS — c'est la lecon F40-002 rappelee
    | juste au-dessus : avec `config:cache`, un `env()` lu hors configuration
    | rend sa valeur par defaut en production.
    |
    | ⚠️ NE PAS CONFONDRE AVEC `MOCK_SMTP`, qui existe deja et ne commande PAS
    | l'envoi. Celui-la choisit l'implementation de `SmtpProber`
    | (`MockServicesProvider`) : il sert a SONDER l'existence d'une adresse chez
    | Hunter, pour la prospection. Deux sujets distincts sous des noms voisins —
    | d'ou cette note, pour que personne ne pose l'un en croyant l'autre.
    |
    */
    'mock_mail' => env('MOCK_MAIL', env('MOCK_MODE', true)),

    /*
    | L2 — ingestion site → CRM (`POST /api/internal/site-sync`).
    |
    | `enabled` : drapeau MAÎTRE. À false (défaut), l'endpoint répond 503
    | `ingest_disabled` et n'écrit RIEN — la route existe, le code est livré,
    | mais la tuyauterie est inerte. Rollback = remettre à false.
    |
    | `candidates_enabled` : second verrou, propre à l'univers VIVIER. Les flux
    | candidats ne s'ouvrent qu'APRÈS que les textes de consentement v2 sont
    | servis en production sur le site (séquencement croisé imposé par l'ordre
    | de mission). Même avec ce drapeau à true, une fiche candidat sans version
    | de consentement v2 est REJETÉE — le drapeau ouvre le flux, il ne dispense
    | jamais de la preuve du consentement.
    |
    | `hmac_secret` : secret partagé du canal site→CRM (64 hex). Absent =
    | aucune requête ne peut être authentifiée (l'endpoint répond 401), ce qui
    | est le bon état par défaut d'un serveur qui n'a pas encore reçu le secret.
    |
    | `business_workspace` : slug du workspace commercial de destination. Le
    | site n'a PAS à connaître les workspaces du CRM : la destination est une
    | décision du CRM, pas une donnée du payload (sinon un appelant compromis
    | choisirait l'univers d'atterrissage de ses fiches, vivier compris).
    */
    'ingest' => [
        'enabled' => env('CRM_INGEST_ENABLED', false),
        'candidates_enabled' => env('CRM_INGEST_CANDIDATES_ENABLED', false),
        // Lot L4-C (2026-09-24) — la LETTRE et le GUIDE vers `personnes`.
        // Fermé (défaut) : `newsletter_optin` / `newsletter_optout` gardent leur
        // chemin historique (arbitrage sans SIREN), et les deux types nés avec
        // ce lot (`lead_magnet_requested`, `email_hard_bounced`) sont refusés
        // en 503 — la ligne reste en attente côté site, rien n'est perdu.
        // Rollback = remettre à false, par un DÉPLOIEMENT (un `restart` ne
        // relit pas l'environnement).
        'personnes_enabled' => env('CRM_INGEST_PERSONNES_ENABLED', false),
        // Fiche demande (04/11/2026, lot C1) : toute demande du site
        // (formulaire, rendez-vous) sans SIREN devient une PERSONNE du CRM, en
        // plus de rester dans la file d'arbitrage. Fermé (défaut) : aucune
        // lecture ni écriture de `personnes` par ce chemin. À ouvrir APRÈS
        // `migrate` (colonnes `phone` et `entreprise_declaree`).
        'demandes_personne_enabled' => env('CRM_INGEST_DEMANDES_PERSONNE_ENABLED', false),
        // Synchro AUTOMATIQUE du dossier client de la console du site
        // (25/10/2026, `DossierClientIngest`). Fermé (défaut) : les messages
        // `dossier_client_synchro` sont refusés en 503 et restent en attente
        // côté site. À ouvrir APRÈS `migrate` (colonnes `console_*`).
        'dossier_enabled' => env('CRM_INGEST_DOSSIER_ENABLED', false),
        // V4-13 — événements du réseau d'apporteurs (`reseau_attribution_historique`, schéma 4). Fermé (défaut) :
        // 503, la ligne reste en attente côté site. À ouvrir APRÈS `migrate` (`reseau_apporteur_historique`).
        'reseau_enabled' => env('CRM_INGEST_RESEAU_ENABLED', false),
        // Le CRM passe la fiche à l'étape « client » quand la console dit que
        // la facture est établie (`facture_emise = true`). Décision recommandée
        // à Will (25/10/2026), fermée par défaut : tant qu'elle l'est, la
        // synchro ne change JAMAIS l'étape d'une fiche.
        'dossier_client_stage' => env('CRM_SYNC_DOSSIER_CLIENT_STAGE', false),
        'hmac_secret' => env('SITE_SYNC_HMAC_SECRET', ''),
        // MC-03 : réception des contacts transmis par les apporteurs. Fermé par défaut (503). Plafond par apporteur sur 24 h (429).
        'reseau_enrichissements_enabled' => env('CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED', false),
        // VERROU RGPD, en toutes lettres et JAMAIS par l'environnement : la réception reste fermée (503), MÊME si le drapeau ci-dessus vaut
        // true, dès que `reseau_enrichissements.charge` n'est pas « couverte ». Elle l'est : la copie et l'effacement y cherchent la personne
        // (`TransmissionsDuDemandeur`, décision du 24/12/2026). Recopie le classement de l'inventaire
        // (`tests/Feature/Rgpd/colonnes-json/`) ; un test exige qu'ils soient égaux. Le drapeau, lui, reste fermé.
        'reseau_enrichissements_charge_classement' => 'couverte',
        // Même verrou pour `reseau_enrichissements_journal` (`valeur_avant`, `valeur_apres` : e-mail et téléphone en texte) ; un test regarde
        // que la copie et l'effacement, par la console comme par le site, le lisent.
        'reseau_enrichissements_journal_classement' => 'couverte',
        'reseau_enrichissements_plafond' => env('CRM_INGEST_RESEAU_ENRICHISSEMENTS_PLAFOND', 100),
        'business_workspace' => env('CRM_INGEST_BUSINESS_WORKSPACE', 'axion-ia'),
        // Fenêtre de tolérance de l'horodatage signé, en secondes. Variable
        // absente → 300. Variable posée → entier de 1 à 3600, sinon
        // l'application refuse de démarrer (`CanauxSignesServiceProvider`,
        // `App\Support\FenetreHorodatage`). La valeur brute est gardée ici
        // SANS conversion : `(int)` changerait une valeur invalide en 0 et
        // effacerait la différence entre « absente » et « mal posée ».
        'max_clock_skew_seconds' => env('CRM_INGEST_MAX_CLOCK_SKEW', 300),
        // Magasin de cache de la mémoire des requêtes signées déjà vues (un
        // magasin `redis` en production ; `array` dans les tests).
        'replay_store' => env('CRM_INGEST_REPLAY_STORE', 'redis'),
    ],

    /*
    |--------------------------------------------------------------------------
    | V2-17b — canal signé collecte/v1 (l'exécuteur de collecte tire, renvoie)
    |--------------------------------------------------------------------------
    | FERMÉ par défaut : drapeau à false = 503, rien n'est lu ni écrit. Signature
    | X-Collecte-Signature = hex(HMAC-SHA256(secret, "<ts>.<MÉTHODE> <chemin>.<nonce>.<corps>")),
    | en-têtes X-Collecte-Timestamp et X-Collecte-Nonce ; nonce rejoué = 401.
    | `workspace_slug` : espace servi (décision du CRM, jamais de l'exécuteur).
    */
    'collecte' => [
        'enabled' => env('CRM_COLLECTE_CANAL_ENABLED', false),
        'hmac_secret' => env('CRM_COLLECTE_HMAC_SECRET', ''),
        'workspace_slug' => env('CRM_COLLECTE_WORKSPACE', 'axion-ia'),
        // Un travail « tire » sans résultat depuis plus de N minutes passe en « echec » (jamais re-servi).
        'expiration_minutes' => (int) env('CRM_COLLECTE_EXPIRATION_MINUTES', 60),
    ],

    /*
    | V2-39 — réception signée de la liste des entreprises à ne pas démarcher
    | (`POST /api/internal/ne-pas-demarcher`, signature du canal site, secret `crm.ingest.hmac_secret`).
    | `enabled` : à false (défaut), l'endpoint répond 503 et n'écrit RIEN.
    */
    'ne_pas_demarcher' => [
        'enabled' => env('CRM_NE_PAS_DEMARCHER_ENABLED', false),
    ],

    /*
    | N11 — SOCLE DU FUTUR CANAL AXION PARTNERS (aucune route métier).
    |
    | `mode` : `off` (défaut) | `essai` | `actif`. En `off`, la seule route du
    | canal (`POST /api/internal/partners/v1/ping`) répond 404 comme une route
    | absente. Toute autre valeur fait REFUSER LE DÉMARRAGE
    | (`App\Providers\CanalPartnersServiceProvider`).
    |
    | Secrets SÉPARÉS PAR SENS et par usage, au format `kid1:secret1,kid2:secret2`
    | (au plus deux clés : l'ancienne et la nouvelle pendant une rotation) :
    |   - `entrant_secrets` : Partners → CRM (vérifiés par
    |     `App\Http\Middleware\VerificateurCanalPartners`) — OBLIGATOIRES hors
    |     `off` ;
    |   - `sortant_secrets` : CRM → Partners (futur, non utilisé) ;
    |   - `api3_tokens`     : jeton que le CRM présentera à Partners (futur).
    | Un `kid` suit `^[a-z0-9-]{1,32}$` et n'est JAMAIS concaténé dans une clé
    | de configuration : il est cherché dans la liste fermée ci-dessus. Kid et
    | secret sont rognés ; un secret fait 32 octets dont 12 caractères
    | distincts, sans virgule (séparateur).
    |
    | Signature attendue de Partners (v2, accord du 03/10/2026) :
    |   X-Partners-Signature = hex(HMAC-SHA256(secret,
    |     "<X-Partners-Timestamp>.<MÉTHODE> <chemin>.<Idempotency-Key>.<corps brut>"))
    |   ex. "1759510000.POST /api/internal/partners/v1/ping.<clé>.<corps>"
    |   (méthode EFFECTIVE en majuscules ; chemin exactement tel qu'envoyé,
    |   barre initiale comprise, sans décodage ni normalisation, sans domaine
    |   ni paramètres de requête ; hexadécimal minuscule ; corps de plus de
    |   256 Kio refusé avant tout calcul, même 401). Détail :
    |   `App\Http\Middleware\VerificateurCanalPartners`.
    |
    | `kid_essai` : identifiant de la clé entrante réservée aux essais. Elle
    | n'est acceptée qu'en mode `essai` ; en `actif`, elle reçoit le même 401
    | qu'une clé inconnue.
    |
    | Clés du SITE (il signe avec les siennes, même contrat) :
    |   - `site_secrets` : même format et mêmes règles, deux places PROPRES au
    |     site (rotation) ; vide (défaut) = aucune clé du site. Ni identifiant ni
    |     secret partagé avec un autre réglage, sinon refus de démarrage ;
    |   - `site_routes` : routes ouvertes à ces clés, séparées par des virgules,
    |     parmi `ConfigurationCanalPartners::ROUTES`. Un nom inconnu fait refuser
    |     le démarrage ; vide = aucune. Ailleurs (ping compris), une clé du site
    |     reçoit le même 401 qu'une clé inconnue.
    | `kid_essai` ne désigne jamais une clé du site.
    |
    | Valeurs BRUTES (aucune conversion ici) : la validation vit dans
    | `App\Support\Partners\ConfigurationCanalPartners`.
    */
    'partners' => [
        'mode' => env('CRM_PARTNERS_MODE', 'off'),
        'entrant_secrets' => env('CRM_PARTNERS_ENTRANT_SECRETS', ''),
        'sortant_secrets' => env('CRM_PARTNERS_SORTANT_SECRETS', ''),
        'api3_tokens' => env('CRM_PARTNERS_API3_TOKENS', ''),
        'kid_essai' => env('CRM_PARTNERS_KID_ESSAI', ''),
        'site_secrets' => env('CRM_PARTNERS_SITE_SECRETS', ''),
        'site_routes' => env('CRM_PARTNERS_SITE_ROUTES', 'reseau-apporteur-synchro'),
        // V2-21 : réception des apporteurs sous contrat. Fermé par défaut (503).
        'reseau_apporteur_synchro' => env('CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO', false),
        // V3-06 : déclarations d'entreprise et de contact par un apporteur. Fermé par défaut (503).
        'reseau_apporteur_declaration' => env('CRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION', false),
        // V3-08a : compléments d'entreprise (« Compléter ») par un apporteur. Fermé par défaut (503).
        'reseau_complement_entreprise' => env('CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE', false),
        // V3-05 : présentation démentie par l'entreprise ou la personne déclarée. Fermé par défaut (503).
        'reseau_apporteur_dementi' => env('CRM_PARTNERS_RESEAU_APPORTEUR_DEMENTI', false),
        // V2-36c : indicateurs des apporteurs (lus par le constructeur de segments). Fermé par défaut (503).
        'reseau_apporteur_indicateurs' => env('CRM_PARTNERS_RESEAU_APPORTEUR_INDICATEURS', false),
    ],

    /*
    | V4-02 — canal signé « espace apporteur » (`/api/internal/espace-apporteur/v1`), ÉTEINT par défaut.
    | `mode` : `off` (404 vide) | `essai` | `actif`. `entrant_secrets` : `kid1:secret1,kid2:secret2`, mêmes
    | règles que Partners, et jamais une valeur présente dans un autre réglage. `kid_essai` désigne une de ces
    | clés, ou reste vide. Mode vide ou mal écrit, clés absentes ou fausses = fermé.
    | `plafond_jour` : appels de l'annuaire par jour UTC, tous apporteurs réunis (valeur de prudence, à confirmer) ; 0 ou faux = tout refusé.
    | `duree_max_ms` : durée d'un appel entier de l'annuaire ; au-delà, 503.
    */
    'espace_apporteur' => [
        'mode' => env('CRM_ESPACE_APPORTEUR_MODE', 'off'),
        'entrant_secrets' => env('CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', ''),
        'kid_essai' => env('CRM_ESPACE_APPORTEUR_KID_ESSAI', ''),
        'plafond_jour' => env('CRM_ESPACE_APPORTEUR_PLAFOND_JOUR', 20000),
        'duree_max_ms' => 10000,
    ],

    /*
    | Journaux applicatifs : clé HMAC des empreintes d'IP (`App\Support\EmpreinteIp`).
    | Jamais d'IP en clair au journal. Vide → clé dérivée de APP_KEY.
    */
    'journaux' => [
        'ip_cle' => env('CRM_JOURNAUX_IP_CLE', ''),
        // L8-07 : mois de conservation de l'empreinte d'IP des connexions, mise à NULL ensuite.
        'empreinte_ip_mois' => env('CRM_JOURNAUX_EMPREINTE_IP_MOIS', 12),
    ],

    /*
    | 🔴 A05-001 (S1) — CLÉ DE RAPPROCHEMENT DES PERSONNES.
    |
    | Mesure du 2026-08-18 en production : 1 319 567 contacts, 410 481 avec
    | e-mail, **0 avec `person_key`**. La fiche 360°
    | (`/console/personnes/$personKey`) et le rapprochement site ↔ CRM étaient
    | donc inatteignables pour 100 % du stock.
    |
    | La clé n'est pas un « sel incalculable » : c'est un HMAC-SHA256 dont la
    | formule est écrite dans `axionia/src/lib/security/email-hash.ts` —
    | `HMAC(PII_ENCRYPTION_KEY, "submission-email-index-v1:" + trim(lower(email)))`.
    | Seul le SECRET vit côté site.
    |
    | ⚠️ `secret` DOIT valoir exactement le `PII_ENCRYPTION_KEY` du site. Une
    | valeur différente fabriquerait des clés d'apparence valide qui ne
    | rapprocheraient RIEN, et rendraient muets l'export art. 15 et
    | l'effacement art. 17 servis par `POST /internal/site-sync/gdpr`.
    |
    | Vide par défaut, et c'est voulu : sans secret, aucune clé n'est écrite et
    | la commande de remplissage refuse. Inventer un sel serait le seul geste
    | irréversible de ce lot.
    */
    'person_key' => [
        'secret' => env('CRM_PERSON_KEY_SECRET', ''),
    ],

    /*
    | N12 — PROVENANCE DES INFORMATIONS VENUES DE TIERS (03/10/2026).
    |
    | Préparation du futur canal Axion Partners : rien n'est branché.
    |
    | `cle_empreinte_telephone` : la clé du HMAC-SHA256 de `opt_out.phone_hash`
    | (`App\Crm\ProvenanceTiers\EmpreinteTelephone`). Au moins 32 caractères,
    | générée une fois (`openssl rand -hex 32`) et JAMAIS changée : la changer
    | rendrait muettes toutes les oppositions déjà enregistrées. Vide par défaut
    | et JAMAIS dans le dépôt : sans clé, aucune empreinte n'est calculée.
    |
    | `actif` : à true, l'application REFUSE DE DÉMARRER sans clé valable
    | (`ProvenanceTiersServiceProvider`). À false (défaut), rien ne change pour
    | l'existant.
    */
    'provenance_tiers' => [
        'actif' => env('CRM_PROVENANCE_TIERS_ENABLED', false),
        'cle_empreinte_telephone' => env('CRM_OPT_OUT_PHONE_HMAC_KEY', ''),
    ],

    /*
    | L3 — funnel d'ingestion de la COLLECTE (schéma pivot ScrapedRecord).
    |
    | `enabled` : à false (défaut), `POST /internal/scraper-result` n'écrit RIEN
    | — le message est journalisé, et la réponse le DIT depuis le 2026-08-20 :
    | `200 {"ingested": false, "raison": "funnel_ferme"}`. Le funnel est livré
    | mais inerte, fusion sans risque.
    |
    | 🔴 CE PARAGRAPHE ÉCRIVAIT « log-only, 200 `ingested: true` », ET C'ÉTAIT LE
    | DÉFAUT LUI-MÊME, DOCUMENTÉ. Constat C18-001 (S1) : l'endpoint confirmait
    | une ingestion qui n'avait pas lieu. La porte fermée est un choix de
    | conception ; l'accusé de réception mensonger n'en était pas un — c'est la
    | leçon IndexNow que ce dépôt cite par ailleurs. Seule la réponse a changé,
    | pas l'inertie. Gardes : `tests/Feature/Internal/ReponseVeridiqueIngestionTest.php`
    | et `workers/tests/reponse-ingestion-veridique.test.ts`.
    |
    | À true, le même endpoint valide le
    | pivot, ingère (registre → idempotence → dédup → backfill-only → tags →
    | timeline) et répond avec l'outcome. Les autres portes (waterfall PHP,
    | `scraping:ingest-file`) ne dépendent PAS de ce drapeau : elles n'ont pas
    | de comportement historique à préserver.
    |
    | `validate_mx` : validation DNS des emails collectés (« jamais confiance
    | au collecteur »). false en tests — aucun appel réseau réel, même règle
    | que les MOCK_*.
    */
    'scrape_funnel' => [
        'enabled' => env('CRM_SCRAPE_FUNNEL_ENABLED', false),
        'validate_mx' => env('CRM_SCRAPE_VALIDATE_MX', true),
    ],

    /*
    | Backfill des tags `src:scraping-*` sur le stock (4,29 M de companies,
    | décision 2 de l'audit scraping). DERNIER acte de la mission (ordre de
    | mission §5) : la commande `scraping:backfill-src-tags` refuse tant que ce
    | drapeau n'est pas à true.
    */
    'backfill_enabled' => env('CRM_BACKFILL_ENABLED', false),

    /*
    | L4 — purges automatiques par univers (plan §2.8.3). À false, les
    | commandes `rgpd:purge-vivier` / `rgpd:purge-business-prospects` refusent
    | et le scheduler les saute : construites, testées, inertes.
    |
    | 🔴 B17-009 (S0), mesuré le 2026-08-20. « Inerte » n'est pas un état
    | transitoire ici : `CRM_PURGE_ENABLED` n'apparaît que DEUX fois dans tout
    | le dépôt — cette ligne, et `.env.example:258` — et vaut `false` aux deux.
    | Aucun `docker-compose*.yml`, aucun fichier d'`infra/`, aucun workflow
    | `.github/` ne le pose. Les deux SEULES purges RGPD correctement écrites du
    | dépôt n'ont donc jamais tourné, et l'échéance CNIL (CVthèque 2 ans,
    | prospection 3 ans) n'est tenue par aucun automatisme.
    |
    | Ce défaut ne se répare PAS en basculant ce défaut à `true` : cela
    | déclencherait en production la suppression mensuelle de fiches candidats
    | réelles. C'est un geste d'exploitant (STOP & ASK), pas un correctif
    | d'audit. Ce qui a été réparé, c'est le SILENCE : le saut se journalise
    | désormais en `warning` à chaque passage (cf. `routes/console.php`, closure
    | `$purgeRgpdRetenue`), de sorte que l'inaction laisse une trace datée.
    |
    | POUR ACTIVER : poser `CRM_PURGE_ENABLED=true` dans l'environnement de
    | production, puis vérifier une première fois à la main avec
    | `artisan rgpd:purge-vivier --dry-run`.
    */
    'purges_enabled' => env('CRM_PURGE_ENABLED', false),

    /*
    | Brave Search — le crédit GRATUIT mensuel, et lui seul (Will, 2026-09-29).
    |
    | `quota_mensuel` : plafond GLOBAL et STRICT de requêtes par mois civil
    | (UTC), tous usages confondus, compté en base (`brave_quota_mensuel`) et
    | réservé AVANT chaque envoi (`App\Crm\Brave\RechercheBrave`, seul
    | émetteur). 900 par défaut : le crédit gratuit en couvre ~1 000, la marge
    | absorbe un écart de décompte côté Brave.
    |
    | `quotas` : les sous-quotas mensuels par usage, sous ce plafond global
    | (leur total ne le dépasse jamais) :
    |   - `federations`    : `crm:federations:trouver-sites` (900) ;
    |   - `enrichissement` : `DomainFinderService::find()`, donc tout
    |     `EnrichCompanyJob` (re-scrape des archives, Google Places…). 0 par
    |     DÉFAUT : l'enrichissement saute Brave, comme avant que la clé soit
    |     posée en production (29/09). L'ouvrir, c'est partager le crédit.
    |
    | `federations_planifiee` : à false (défaut), le planificateur SAUTE le
    | passage mensuel. À true, il consomme le quota du mois le 3 à 05:30.
    */
    'brave' => [
        'quota_mensuel' => (int) env('CRM_BRAVE_QUOTA_MENSUEL', 900),
        'quotas' => [
            'federations' => (int) env('CRM_BRAVE_QUOTA_FEDERATIONS', 900),
            'enrichissement' => (int) env('CRM_BRAVE_QUOTA_ENRICHISSEMENT', 0),
        ],
        'federations_planifiee' => env('CRM_BRAVE_FEDERATIONS_PLANIFIEE', false),
    ],

    /*
    | L5 — mini-outbox CRM → site (convergence BIDIRECTIONNELLE des
    | consentements, plan « Synchro BIDIRECTIONNELLE »).
    |
    | `outbound_enabled` : à false (défaut), `crm:flush-outbound` REFUSE et le
    | scheduler la SAUTE — double verrou, comme les purges de L4. Le producteur
    | (`ConsentOutboundRecorder`), lui, n'est PAS gaté : il remplit un journal
    | local qui ne sort pas du serveur et ne change aucune réponse d'API. Le
    | drapeau garde la seule chose observable de l'extérieur, l'émission HTTP.
    |
    | `site_webhook_url` : endpoint webhook du site (`POST /api/internal/
    | crm-webhook`). Vide = la commande refuse : on ne devine pas une
    | destination.
    |
    | Le secret de signature n'est PAS dupliqué ici : c'est le MÊME
    | `SITE_SYNC_HMAC_SECRET` que le canal site → CRM (cf. `ingest.hmac_secret`).
    | Un seul secret à faire tourner, un seul à ne pas perdre — deux secrets
    | pour un même couple de systèmes finissent toujours par diverger.
    |
    | `max_attempts` : essais CONSOMMÉS avant `gave_up`. Une indisponibilité
    | temporaire du site n'en consomme AUCUN — ni le 503, ni les 408/429/502/504,
    | ni une connexion refusée (constat B14-005, cf. CrmFlushOutbound).
    |
    | ── 🔴 CONSTAT B14-013 (S1) : LES DEUX SENS NE S'OUVRENT PAS PAREIL ────────
    |
    | Ce qui est MESURÉ ici, c'est le code livré ; la production n'est pas
    | observable depuis ce dépôt, et rien dans ce dépôt ne l'ouvre. Relevé le
    | 2026-08-20 sur la branche `fix/a35-authentification` :
    |
    |   - `CRM_INGEST_ENABLED`   : défaut `false` (ligne ~101), `false` dans
    |     `.env.example:86`. Aucun `docker-compose*.yml`, aucun `infra/`, aucun
    |     `.github/` ne le pose.
    |   - `CRM_OUTBOUND_ENABLED` : défaut `false` (ci-dessous), `false` dans
    |     `.env.example:268`. Idem, posé nulle part.
    |
    | Donc, PAR DÉFAUT, les deux sens sont fermés — l'asymétrie annoncée n'est
    | PAS dans les défauts. Elle est dans le NOMBRE DE GESTES qu'il faut pour
    | ouvrir chaque sens :
    |
    |   site → CRM : un drapeau (`CRM_INGEST_ENABLED`) et le secret partagé,
    |                que l'authentification de l'endpoint exige de toute façon.
    |   CRM → site : le drapeau `CRM_OUTBOUND_ENABLED`, le MÊME secret, ET
    |                `SITE_CRM_WEBHOOK_URL` — qui n'a aucun défaut utilisable et
    |                n'est posé dans AUCUN fichier de ce dépôt.
    |
    | Un exploitant qui « ouvre le canal » à la bascule ouvre donc l'ingestion
    | et croit avoir ouvert l'émission. Ce qu'il obtient : `crm:flush-outbound`
    | tourne toutes les 5 minutes, refuse faute de destination, et empile les
    | oppositions décidées dans la console. Ce n'est pas réparable par un défaut
    | — poser une URL de production ici serait deviner. Ce qui EST réparé, c'est
    | le silence : les deux refus se journalisent désormais en `error`
    | (`crm.outbound.destination_absente`, `crm.outbound.secret_absent`).
    |
    | POUR OUVRIR LE SENS CRM → SITE, les trois clés vont ENSEMBLE :
    |   CRM_OUTBOUND_ENABLED=true
    |   SITE_CRM_WEBHOOK_URL=https://<site>/api/internal/crm-webhook
    |   SITE_SYNC_HMAC_SECRET=<le MÊME secret que le sens site → CRM>
    */
    'outbound_enabled' => env('CRM_OUTBOUND_ENABLED', false),

    'outbound' => [
        'site_webhook_url' => env('SITE_CRM_WEBHOOK_URL', ''),
        // V2-29 : destination du SEUL type `reseau_apporteur_changed` (abonnement à la lettre réseau).
        // Vide = refus tracé (la ligne reste en attente, rien ne part).
        'reseau_webhook_url' => env('SITE_CRM_RESEAU_WEBHOOK_URL', ''),
        // MC-08 : opposition ou effacement d'une personne transmise par un apporteur (`site:transmission:<uuid>`), et accusé neutre.
        // Faux : rien n'est cherché, écrit ni émis. À n'ouvrir qu'APRÈS le site, qui refuse encore ces événements.
        'transmissions_enabled' => env('CRM_OUTBOUND_TRANSMISSIONS_ENABLED', false),
        'max_attempts' => (int) env('CRM_OUTBOUND_MAX_ATTEMPTS', 8),
        'timeout_seconds' => (int) env('CRM_OUTBOUND_TIMEOUT', 10),
        'batch_size' => (int) env('CRM_OUTBOUND_BATCH', 100),
    ],

    /*
    | Chantier 5 — doublons. Une adresse de CABINET COMPTABLE ou de
    | DOMICILIATION portée par au moins `seuil_fiches` fiches n'atteint pas le
    | dirigeant : `crm:campagne:destinataires` l'écarte par défaut (option
    | `--avec-adresses-partagees` pour la garder). Lu dans `adresses_partagees`,
    | que remplit `crm:doublons:detecter`.
    */
    'doublons' => [
        'campagne' => [
            'natures_exclues' => ['cabinet_comptable', 'domiciliation'],
            'seuil_fiches' => (int) env('CRM_DOUBLONS_SEUIL_ADRESSE_PARTAGEE', 3),
        ],
    ],

    /*
    | L6 — console CRM v2 (plan §2.11, conception UX v2 « 3 espaces »).
    |
    | À false (défaut), les routes `/v1/crm/*` de la console répondent **404**,
    | et `GET /v1/config/features` annonce `console_v2: false` — le frontend
    | n'affiche alors RIEN de neuf. L'inertie est donc observable des deux
    | côtés, et le rollback est « remettre le drapeau à OFF ».
    |
    | Pourquoi 404 et pas 503 : un 503 dit « réessaie plus tard », ce qui a du
    | sens pour un canal d'ingestion dont l'émetteur doit rejouer sa ligne
    | (L2/L3). La console n'a rien à rejouer : tant que le drapeau est fermé,
    | ces routes n'existent pas — c'est exactement ce que dit un 404, et cela
    | ne divulgue pas l'existence d'une surface non ouverte.
    */
    'console_v2' => env('CRM_CONSOLE_V2_ENABLED', false),

    /*
    | « Mes relations LinkedIn » : l'AJOUT après le contrôle à blanc. Éteint par défaut : le contrôle répond (il n'enregistre
    | rien), l'import est refusé (409) et l'écran le dit. À ouvrir une fois l'information des personnes et les gestes en place.
    */
    'relations_linkedin_import' => filter_var(env('CRM_RELATIONS_LINKEDIN_IMPORT', false), FILTER_VALIDATE_BOOLEAN),

    /*
    | V3-09 — adresse de base (https) de la console du SITE, pour le lien « Voir l'historique des apporteurs » de la
    | fiche entreprise (rôle owner seul, `LienConsoleApporteurs`). Vide = pas de lien. Le CRM ne l'appelle jamais.
    | Cette adresse est interne : elle ne s'écrit que dans le `.env` du serveur, jamais dans ce dépôt PUBLIC.
    */
    'console_site_url' => env('CONSOLE_SITE_URL', ''),

    /*
    | 🔴 C19-011 (S3) — LA SONDE DE SANTE DES MANDATAIRES NE VERIFIAIT AUCUN
    | CERTIFICAT.
    |
    | Mesure du 2026-08-22 : `WebshareProvider.php:70` et `IPRoyalProvider.php:56`
    | ecrivaient tous deux `Http::withOptions(['proxy' => …, 'verify' => false])`
    | avant d'appeler `https://api.ipify.org?format=json`. Un mandataire pouvait
    | donc rendre N'IMPORTE QUELLE reponse pour ce domaine : il suffisait qu'elle
    | contienne une IP bien formee pour que `healthCheck()` declare le point de
    | sortie sain. La seule sonde du sous-systeme etait aveugle a la substitution
    | qu'elle est censee detecter.
    |
    | POURQUOI UNE CLE PAR FOURNISSEUR, ET PAS UN SEUL INTERRUPTEUR. Certains
    | mandataires HTTPS presentent un certificat d'interception ; remettre la
    | verification partout d'un coup ferait passer des points de sortie SAINS pour
    | morts, et `pickEndpoint()` leve une RuntimeException des qu'il n'en reste
    | aucun — c'est-a-dire l'arret de la collecte. On ferme donc l'oeil
    | fournisseur par fournisseur, apres mesure, et jamais globalement.
    |
    | Le defaut est `true` (on verifie). Quand une cle est mise a `false`, la
    | sonde le JOURNALISE a chaque appel : une verification desactivee doit rester
    | visible dans les journaux, sinon elle redevient l'etat par defaut invisible
    | qu'on repare ici.
    */
    'proxies' => [
        'verify_tls' => [
            'webshare' => env('WEBSHARE_PROXY_VERIFY_TLS', true),
            'iproyal' => env('IPROYAL_PROXY_VERIFY_TLS', true),
        ],
    ],

    /*
    | Segments de campagne OUVERTS (`App\Crm\Campagnes\Segments::ouverts()`).
    |
    | Liste séparée par des virgules ; une valeur inconnue est IGNORÉE (jamais
    | « tout ouvrir »). Absente ou vide : les trois segments connus sont
    | ouverts — `presse` l'est depuis la décision de Will du 01/10/2026.
    | REFERMER la presse sans déployer de code :
    |   CRM_SEGMENTS_OUVERTS=organisateurs-evenements,federations
    | puis vider le cache de configuration (`php artisan config:clear` ou
    | redémarrage du conteneur). `aucun` ferme tout. Fermer un segment ne fait que refuser
    | `crm:campagne:destinataires <segment>` : la presse n'entre de toute façon
    | dans AUCUN autre chemin (audiences, listes, export, waterfall —
    | `GardePresse`), ouverte ou non.
    */
    'segments_ouverts' => env('CRM_SEGMENTS_OUVERTS', ''),

    /*
    | Segments réglés PAR ESPACE (lot S6) — ÉTEINT par défaut.
    |
    | Éteint : `segments_ouverts` ci-dessus fait foi, pour tous les espaces
    | (comportement d'avant S6). Allumé : l'ouverture se lit dans la table
    | `fonctions_espace` ; un espace sans réglage a TOUT FERMÉ, l'espace d'Axion
    | garde l'état d'aujourd'hui (posé par la migration de données).
    | Retour arrière : CRM_SEGMENTS_PAR_ESPACE=false (puis `config:clear`).
    */
    'segments_par_espace' => (bool) env('CRM_SEGMENTS_PAR_ESPACE', false),

    /*
    | Vérification des e-mails — `crm:emails:verifier` (2026-09-29).
    |
    | Syntaxe, jetables, webmails, type, partage, et « le domaine reçoit-il du
    | courrier ? » (MX, sinon A/AAAA) — JAMAIS de sondage SMTP. Résultat DNS
    | gardé par domaine dans `email_domaines`.
    |
    | `resolveur` : IP[:port] du résolveur DNS. Vide : le premier `nameserver`
    | de /etc/resolv.conf (dans le conteneur, celui de Docker). On ne devine
    | jamais un résolveur public : s'il n'y en a aucun, la commande refuse.
    | `parallele`, `debit` (requêtes/s), `delai_ms`, `essais` : bornes des
    | requêtes DNS. `revalider_apres_jours` : un domaine résolu il y a moins
    | de N jours n'est pas redemandé.
    |
    | `planifiee` : à false (DÉFAUT), la tâche HEBDOMADAIRE de
    | `routes/console.php` (dimanche 05:00) est SAUTÉE — et le saut se
    | journalise. POUR L'ACTIVER : `CRM_EMAILS_VERIFICATION_PLANIFIEE=true`,
    | APRÈS une première exécution manuelle réussie (procédure dans la PR).
    | En test, le résolveur REFUSE tout réseau (`AppServiceProvider`).
    */
    'emails_verification' => [
        'resolveur' => env('CRM_EMAILS_DNS_RESOLVEUR', ''),
        'parallele' => (int) env('CRM_EMAILS_DNS_PARALLELE', 32),
        'debit' => (int) env('CRM_EMAILS_DNS_DEBIT', 100),
        'delai_ms' => (int) env('CRM_EMAILS_DNS_DELAI_MS', 3000),
        'essais' => (int) env('CRM_EMAILS_DNS_ESSAIS', 2),
        'revalider_apres_jours' => (int) env('CRM_EMAILS_REVALIDER_APRES_JOURS', 30),
        'planifiee' => env('CRM_EMAILS_VERIFICATION_PLANIFIEE', false),
        // Relecture E5 : domaines gardés en mémoire au plus pendant une exécution.
        'memoire_domaines' => (int) env('CRM_EMAILS_MEMOIRE_DOMAINES', 20000),
        // Relecture E6 : un domaine qui reçoit à coup sûr, pour juger le résolveur
        // au démarrage, et à nouveau dans CHAQUE lot qui produit un verdict
        // négatif (inexistant, sans courrier, MX nul), avant de l'enregistrer.
        'domaine_temoin' => env('CRM_EMAILS_DOMAINE_TEMOIN', 'gmail.com'),
        // Relecture S2 : `retention:purge` retire les domaines résolus il y a
        // plus de N jours (ils seraient de toute façon redemandés).
        'purger_domaines_apres_jours' => (int) env('CRM_EMAILS_PURGER_DOMAINES_APRES_JOURS', 180),
    ],

    /*
    | Rafraîchissement des audiences (`AudienceBuilderService::refresh`).
    | Au-delà de `seuil_lot` fiches, le recalcul part en `Bus::batch` (file
    | `audiences-refresh`, table `job_batches`) par lots de `taille_lot`.
    */
    'audiences' => [
        'seuil_lot' => (int) env('CRM_AUDIENCES_SEUIL_LOT', 5000),
        'taille_lot' => (int) env('CRM_AUDIENCES_TAILLE_LOT', 5000),
    ],

    /*
    | Dépense Claude (chantier d'enrichissement) : `App\Crm\Claude\BudgetClaude`.
    | Les plafonds sont CODÉS EN DUR dans la classe ; ces clés (en dollars) ne
    | peuvent que les ABAISSER. Une valeur plus haute est ignorée et signalée au
    | journal. `null` = on garde le plafond codé en dur. Le plafond TOTAL est dans
    | `services.anthropic.plafond_total_usd` (source unique).
    */
    'claude' => [
        'plafond_jour_usd' => env('CRM_CLAUDE_PLAFOND_JOUR_USD'),
        'plafond_execution_usd' => env('CRM_CLAUDE_PLAFOND_EXECUTION_USD'),
        'plafonds_postes_usd' => [
            'recherche-web' => env('CRM_CLAUDE_PLAFOND_RECHERCHE_WEB_USD'),
            'arbitrage' => env('CRM_CLAUDE_PLAFOND_ARBITRAGE_USD'),
            'extraction' => env('CRM_CLAUDE_PLAFOND_EXTRACTION_USD'),
        ],
    ],

    /*
    | PR 0 — dépense dormante. Interrupteurs FERMÉS par défaut (lus par
    | `config()`, jamais par `env()` dans le code).
    |  - payant_actif : étapes payantes du waterfall (Google Places, LLM,
    |    recherche d'e-mails payante). Faux : enrich() saute Places, Hunter, LLM et Brave ; INSEE, triage et auto-segment inchangés.
    |  - annuaires_actifs : Pages Jaunes et google-search (scrapes Node du
    |    waterfall, stratégie Pages Jaunes du DomainFinder). Fermé, il coupe
    |    aussi le scrape « website » gratuit en mode normal (enrich()).
    |  - recherche_site_active (V3-13, V3-16) : écriture par les commandes
    |    GRATUITES `crm:entreprises:chercher-site-sans-site` et
    |    `crm:entreprises:telephone-site-verifie`. Fermé, seul leur --dry-run
    |    est possible. Il n'inscrit rien au planificateur.
    |  - claude_recherche_web_active (V3-17, A) et claude_arbitrage_actif
    |    (V3-17, B et C) : appels PAYANTS à Claude. Chacun exige EN PLUS
    |    payant_actif. Fermé, seul --dry-run est possible (aucun appel).
    |  - medias_region_actif (V3-19) : écriture par la commande GRATUITE
    |    `crm:medias:enrichir-region`. Fermé, seuls son --dry-run et son
    |    --annuler (retour arrière) sont possibles. Rien au planificateur.
    |    Avant d'allumer : `crm:collecte:verifier-avant-allumage`.
    */
    'enrichissement' => [
        'payant_actif' => (bool) env('CRM_ENRICHISSEMENT_PAYANT_ACTIF', false),
        'annuaires_actifs' => (bool) env('CRM_ENRICHISSEMENT_ANNUAIRES_ACTIFS', false),
        'recherche_site_active' => (bool) env('CRM_RECHERCHE_SITE_ACTIVE', false),
        'claude_recherche_web_active' => (bool) env('CRM_CLAUDE_RECHERCHE_WEB_ACTIVE', false),
        'claude_arbitrage_actif' => (bool) env('CRM_CLAUDE_ARBITRAGE_ACTIF', false),
        'medias_region_actif' => (bool) env('CRM_MEDIAS_ENRICHIR_ACTIF', false),
    ],

    /*
    | EM-15 / EM-16 — boîtes e-mail reliées (`App\Crm\SuiviBoites`). ÉTEINT par défaut, aucune planification.
    | `cle` : chiffre les mots de passe d'application, 32 octets (« base64:… »), distincte de APP_KEY. Absente, mal formée ou
    | égale à APP_KEY : rien ne s'enregistre ni ne se lit. Avant d'allumer : docs/envoi/boites-reliees.md.
    */
    'suivi_boites' => [
        'actif' => filter_var(env('CRM_SUIVI_BOITES_ACTIF', false), FILTER_VALIDATE_BOOLEAN) === true,
        'cle' => (string) env('CRM_SUIVI_BOITES_KEY', ''),
    ],

    /*
    | Hub Contacts, mot de plus de 5 000 réponses (`ContactsHubController::page()`) : mêmes résultats, temps différent.
    | `budget_parcours_ms` (0 = sauter), `plafond_large` (fiches choisies d'un coup), `vue_etroite` (0 = jamais), `budget_vue_ms`.
    */
    'recherche_contacts' => [
        'budget_parcours_ms' => (int) env('CRM_CONTACTS_BUDGET_PARCOURS_MS', 500),
        'plafond_large' => max(0, (int) env('CRM_CONTACTS_PLAFOND_LARGE', 100000)),
        'vue_etroite' => (int) env('CRM_CONTACTS_VUE_ETROITE', 5000),
        'budget_vue_ms' => max(1, (int) env('CRM_CONTACTS_BUDGET_VUE_MS', 500)), // 0 lèverait toute limite
    ],

];
