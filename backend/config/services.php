<?php

/*
|--------------------------------------------------------------------------
| Third Party Services — Axion CRM Pro
|--------------------------------------------------------------------------
|
| Created by Sprint Hardening Pipeline 360° (H1-H6, 2026-05-17).
| Auparavant les services lisaient env() directement ; ce fichier les
| consolide pour permettre cache de config en prod + tests injection.
|
*/

return [

    /* ---------------------------------------------------------------------
     | Brave Search API (Sprint H1)
     | https://api.search.brave.com/app/keys — 2000 req/mois free, puis $5/1K
     | --------------------------------------------------------------------- */
    'brave' => [
        'api_key' => env('BRAVE_SEARCH_API_KEY'),
    ],

    /* ---------------------------------------------------------------------
     | Hunter.io email verification (Sprint H2)
     | https://hunter.io/api-keys — 25 vérifs/mois free, $34/mo 1K vérifs
     | --------------------------------------------------------------------- */
    'hunter' => [
        'api_key' => env('HUNTER_API_KEY'),
    ],

    /* ---------------------------------------------------------------------
     | Webshare proxies (Sprint H1 — Phase B Pages Jaunes scraping)
     | Désactivé par défaut. À activer quand Will valide Phase A.
     | --------------------------------------------------------------------- */
    'webshare' => [
        'enabled' => env('WEBSHARE_ENABLED', false),
        'username' => env('WEBSHARE_USERNAME'),
        'password' => env('WEBSHARE_PASSWORD'),
        'endpoint' => env('WEBSHARE_ENDPOINT', 'p.webshare.io:80'),
    ],

    /* ---------------------------------------------------------------------
     | France Travail (déjà utilisé par FranceTravailDiscoveryClient)
     | --------------------------------------------------------------------- */
    'france_travail' => [
        'client_id' => env('FRANCE_TRAVAIL_CLIENT_ID'),
        'client_secret' => env('FRANCE_TRAVAIL_CLIENT_SECRET'),
    ],

    /* ---------------------------------------------------------------------
     | INSEE Sirene
     | --------------------------------------------------------------------- */
    'insee' => [
        'base_url' => env('INSEE_API_BASE_URL', 'https://api.insee.fr'),
        'api_key' => env('INSEE_API_KEY'),
        'client_id' => env('INSEE_CLIENT_ID'),
        'client_secret' => env('INSEE_CLIENT_SECRET'),
    ],

    /* ---------------------------------------------------------------------
     | Flags scrapers (cf .env.example MOCK_SCRAPERS)
     | Quand MOCK_SCRAPERS=true → DomainFinderService skip Pages Jaunes
     | --------------------------------------------------------------------- */
    'scrapers' => [
        'mock' => env('MOCK_SCRAPERS', true),
    ],

    /* ---------------------------------------------------------------------
     | Google Places API (Sprint H9 — 2026-05-18)
     | https://console.cloud.google.com/ → activer "Places API (New)"
     | Pricing : $17/1000 requêtes, $200/mois de crédit gratuit (~12K free)
     | --------------------------------------------------------------------- */
    'google' => [
        'places' => [
            'api_key' => env('GOOGLE_PLACES_API_KEY'),
            'cache_ttl_days' => (int) env('GOOGLE_PLACES_CACHE_TTL_DAYS', 30),
            // Sprint H12 — Quota mensuel max d'appels. PR 0 : le défaut passe à 0
            // (aucun appel) pour couper la dépense dormante ; il faut le monter
            // explicitement dans le .env pour réactiver Google Places. Au-delà,
            // GooglePlacesClient skip + marque signals.google_places_pending=true.
            'monthly_quota_limit' => (int) env('GOOGLE_PLACES_MONTHLY_QUOTA_LIMIT', 0),
            // Sprint H14 — Smart skip : ne pas appeler Google Places si l'entreprise
            // a DÉJÀ email exploitable + phone + website. Économise quota sans
            // perdre de leads exploitables (la note Google + photos sont "nice to
            // have" mais pas critiques). Default true.
            'smart_skip' => filter_var(env('GOOGLE_PLACES_SMART_SKIP', true), FILTER_VALIDATE_BOOL),
            // Sprint H14 — Seuil au-delà duquel on alerte Will sur le backlog pending
            // (KpiCard rouge dans /admin/observability). Default 5000.
            'pending_alert_threshold' => (int) env('GOOGLE_PLACES_PENDING_ALERT_THRESHOLD', 5000),
        ],
    ],

    /* ---------------------------------------------------------------------
     | EmailFinder spéculatif (Sprint H7 — 2026-05-18)
     | Quand FALSE (défaut) : EmailFinderService::find() ne génère plus les 18
     | patterns spéculatifs. Seuls les emails RÉELS scrapés depuis le HTML
     | (mentions-légales) sont stockés, validés via MxEmailValidator.
     |
     | À activer UNIQUEMENT quand un vérificateur SMTP externe (Hunter,
     | ZeroBounce, NeverBounce) est wired pour trancher entre les candidats.
     | --------------------------------------------------------------------- */
    'email_finder' => [
        'speculative_enabled' => env('EMAIL_FINDER_SPECULATIVE_ENABLED', false),
    ],

    /* ---------------------------------------------------------------------
     | Santé / RPPS (Annuaire Santé « PS LibreAccès »)
     | ---------------------------------------------------------------------
     | Verticale santé : apporte la spécialité médicale + tél des pros de
     | santé. Donnée nominative de SANTÉ (RGPD art. 9) → l'import réel
     | (`rpps:import`) est REFUSÉ tant que `ingestion_enabled` est false.
     | N'activer qu'APRÈS validation de l'AIPD dédiée.
     | --------------------------------------------------------------------- */
    'sante' => [
        'ingestion_enabled' => filter_var(env('SANTE_INGESTION_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    /* ---------------------------------------------------------------------
     | Médias / Journalistes
     | ---------------------------------------------------------------------
     | Extraction des contacts rédaction (directeur de publication, etc.)
     | depuis les mentions légales des sites médias. DONNÉE PERSONNELLE (RGPD).
     | Base légale = intérêt légitime B2B relations presse. Le scraping
     | (`journalists:scrape-ours`) est REFUSÉ tant que `journalists_enabled`
     | est false. `source_url` tracé, `opt_out` + effacement disponibles.
     | --------------------------------------------------------------------- */
    'media' => [
        'journalists_enabled' => filter_var(env('MEDIA_JOURNALISTS_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    /* ---------------------------------------------------------------------
     | Canal interne workers -> CRM  (POST /api/internal/scraper-result)
     | ---------------------------------------------------------------------
     | Constat P5-HMAC-002. Ce secret etait le SEUL du depot lu par `env()`
     | brut, sans aucune entree ici. Il fonctionnait par la grace d'un detail
     | de `docker-compose` : `env_file:` injecte la variable dans
     | l'environnement du PROCESSUS, si bien que `env()` la rend encore sous
     | `config:cache` (mesure le 2026-08-19 : variables_order = EGPCS, la
     | variable est dans $_SERVER et dans $_ENV).
     |
     | Ce n'est pas une garantie, c'est une coincidence de configuration. Le
     | jour ou la production passe en `environment:` explicite ou en secrets
     | Docker, `env()` tombe a vide. La porte se ferme alors proprement (503,
     | depuis F37-001) au lieu de s'ouvrir -- mais le canal s'arrete, et on
     | veut que la lecture du secret ne depende plus de ce detail.
     |
     | La signature du canal reste le CORPS BRUT, sans horodatage : le rejeu
     | tardif est ouvert et suivi au registre sous P5-HMAC-003.
     | --------------------------------------------------------------------- */
    'worker_internal' => [
        'hmac_secret' => (string) env('WORKER_INTERNAL_HMAC_SECRET', ''),
    ],

    /* ---------------------------------------------------------------------
     | Chaine de hachage du journal d'audit
     | ---------------------------------------------------------------------
     | Meme motif que `worker_internal` ci-dessus, et deuxieme cas mesure.
     |
     | ⚠️ La contre-verification adversariale (§5 de 08_PASSE-2-ADVERSARIALE)
     | ecrit que WORKER_INTERNAL_HMAC_SECRET est « le SEUL secret du depot sans
     | entree config/ ». Remesure le 2026-08-20 : il y en avait DEUX.
     | `AuditHashChain::__construct()` lisait `env('AUDIT_HASH_CHAIN_SECRET')`
     | directement, sans entree ici non plus.
     |
     | Il n'y a PAS de valeur par defaut, et c'est le correctif B16-001 : une
     | chaine hachee sans secret reste parfaitement coherente avec elle-meme,
     | si bien que la verification repondait `valid: true` sur un journal que
     | n'importe qui pouvait reecrire. Le service refuse desormais de se
     | declarer valide sans secret utilisable, et dit pourquoi.
     | --------------------------------------------------------------------- */
    'audit' => [
        'hash_chain_secret' => (string) env('AUDIT_HASH_CHAIN_SECRET', ''),
    ],

    /* ---------------------------------------------------------------------
     | Claude (enrichissement des sites) : cles choisies par configuration
     | ---------------------------------------------------------------------
     | `cles` : alias vers la valeur de la variable d'environnement du compte.
     | `cles_enrichissement` : liste ORDONNEE des alias a utiliser ; quand un
     | compte n'a plus de credit, on passe au suivant. Seul l'alias est ecrit
     | dans les journaux, jamais la cle. Le modele doit avoir un prix : la table
     | (`PrixClaude`) ne connait que Haiku 5.5 et Sonnet 5.5. Apres modification : `config:cache`.
     | --------------------------------------------------------------------- */
    'anthropic' => [
        'cles' => [
            'compte_a' => (string) env('ANTHROPIC_API_KEY_COMPTE_A', ''),
            'compte_b' => (string) env('ANTHROPIC_API_KEY_COMPTE_B', ''),
            'compte_c' => (string) env('ANTHROPIC_API_KEY_COMPTE_C', ''),
        ],
        'cles_enrichissement' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CRM_CLAUDE_CLES_ENRICHISSEMENT', '')),
        ))),
        'modele' => 'claude-haiku-5-5',
        'version_api' => '2023-06-01',
        // Jamais le site d'une entreprise : annuaires et réseaux sociaux, 30 au plus. La variable, si elle est posée, remplace la liste.
        'domaines_bloques' => array_slice(array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CRM_CLAUDE_DOMAINES_BLOQUES', '')),
        ))) ?: [
            'societe.com', 'pappers.fr', 'verif.com', 'infogreffe.fr', 'manageo.fr', 'annuaire-entreprises.data.gouv.fr', 'bodacc.fr',
            'pagesjaunes.fr', 'kompass.com', 'europages.fr', 'societe.ninja', 'infonet.fr', 'rubypayeur.com', 'corporama.com', 'score3.fr',
            'entreprises.lefigaro.fr', 'northdata.com', 'dnb.com', 'mappy.com', '118000.fr', 'hoodspot.fr', 'cylex-locale.fr',
            'facebook.com', 'linkedin.com', 'instagram.com', 'twitter.com', 'x.com', 'youtube.com', 'tiktok.com', 'pinterest.com',
        ], 0, 30),
        // Plafond total : source unique. 0 ou négatif ferme tout ; vide ou non numérique = plafond codé en dur
        // (une valeur non numérique est signalée au journal par `BudgetClaude`).
        'plafond_total_usd' => is_numeric(env('CRM_CLAUDE_PLAFOND_TOTAL_USD')) ? (float) env('CRM_CLAUDE_PLAFOND_TOTAL_USD') : null,
        'plafond_total_usd_illisible' => ! is_numeric(env('CRM_CLAUDE_PLAFOND_TOTAL_USD')) && (string) env('CRM_CLAUDE_PLAFOND_TOTAL_USD') !== '',
        // Plafond « recettes » (création et réparation), séparé de l'enrichissement : 20 $ par mois par défaut (`PrixClaude`),
        // relevé par le responsable du projet seul, dans le `.env`.
        'plafond_recettes_mois_usd' => env('CRM_CLAUDE_PLAFOND_RECETTES_MOIS_USD') !== null ? (float) env('CRM_CLAUDE_PLAFOND_RECETTES_MOIS_USD') : null,
    ],

];
