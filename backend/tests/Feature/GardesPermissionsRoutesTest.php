<?php

/**
 * V1-10 — TOUTES les routes portent `permission:`, ou sont nommées ici AVEC LEUR RAISON.
 *
 * F36-001 (`Rgpd/CoucheAutorisationBrancheeTest`) couvre les écritures authentifiées ;
 * ce fichier couvre tout le reste. Recensement par le ROUTEUR : une route neuve sans
 * garde rougit. Une entrée devenue inutile rougit aussi : la liste ne pourrit pas.
 */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDef;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const V110_PUBLIQUES = [
    // Portes d'entrée : on ne peut pas exiger une session pour en ouvrir une.
    'GET sanctum/csrf-cookie' => 'Jeton CSRF de la SPA, préalable à toute connexion.',
    'POST api/v1/auth/login' => 'Connexion ; limitée par throttle:login.',
    'POST api/v1/auth/2fa/verify' => 'Second facteur avant toute session ; throttle:login.',
    'POST api/v1/auth/magic-link' => 'Demande de lien de connexion ; throttle:magic-link.',
    'POST api/v1/auth/magic-link/verify' => 'Le jeton du lien EST la preuve ; throttle:magic-link.',
    'POST api/v1/auth/password/forgot' => 'Mot de passe oublié : le compte n est pas connecté.',
    'POST api/v1/auth/password/reset' => 'Le jeton de réinitialisation EST la preuve.',
    // Jeton à usage unique dans l'URL.
    'GET api/v1/rgpd/export/{token}' => 'Export RGPD remis par lien à jeton, throttle + délai SQL.',
    'GET notice-collecte' => 'Notice d information RGPD (art. 14) des personnes collectées : page publique, sans session, aucune donnée de compte.',
    'GET desinscription/{jeton}' => 'Désinscription d un destinataire, qui n a pas de compte : jeton signé.',
    'POST desinscription/{jeton}' => 'Confirmation de la même désinscription : même jeton signé.',
    // Canaux machine à machine : signature vérifiée dans le contrôleur ou le middleware.
    'POST api/internal/scraper-result' => 'Workers de collecte : HMAC (HmacSignature), secret vide = refus.',
    'POST api/internal/site-sync' => 'Site vitrine : HMAC, 503 tant que CRM_INGEST_ENABLED est faux.',
    'POST api/internal/site-sync/gdpr' => 'Volet RGPD du même canal : même HMAC, même drapeau.',
    'POST api/internal/ne-pas-demarcher' => 'Liste des entreprises à ne pas démarcher (SIREN/SIRET seulement) : même HMAC que site-sync, drapeau CRM_NE_PAS_DEMARCHER_ENABLED fermé par défaut (503).',
    'POST api/internal/email/zeptomail' => 'Webhook de rebonds : jeton partagé, 503 sans MAIL_WEBHOOK_TOKEN.',
    'POST api/internal/partners/v1/ping' => 'Canal partenaires : VerificateurCanalPartners, fermé par défaut.',
    'POST api/internal/collecte/v1/tirer' => 'Canal collecte/v1 (exécuteur) : VerificateurCanalCollecte, HMAC + nonce, fermé par défaut.',
    'POST api/internal/collecte/v1/resultat' => 'Même canal collecte/v1 : même signature, même drapeau.',
    'POST api/internal/partners/v1/reseau-apporteur-synchro' => 'Canal partenaires : VerificateurCanalPartners (HMAC, anti-rejeu), drapeau fermé par défaut (503).',
    'POST api/internal/partners/v1/reseau-complement-entreprise' => 'Canal partenaires (V3-08a) : VerificateurCanalPartners (HMAC, anti-rejeu), drapeau fermé par défaut = 503.',
    'POST api/internal/partners/v1/reseau-enrichissement-contact' => 'Canal partenaires (MC-03) : VerificateurCanalPartners, drapeau fermé = 503.',
    'POST api/internal/partners/v1/reseau-apporteur-dementi' => 'Canal partenaires (V3-05) : VerificateurCanalPartners, drapeau fermé = 503.',
    'POST api/internal/partners/v1/reseau-apporteur-declaration' => 'Canal partenaires (V3-06) : VerificateurCanalPartners, drapeau fermé = 503.',
    'POST api/internal/espace-apporteur/v1/ping' => 'Canal espace apporteur (V4-02) : VerificateurCanalEspace, HMAC + nonce, éteint par défaut (404).',
    'POST api/internal/espace-apporteur/v1/entreprises/recherche' => 'Même canal (V4-03) : lecture de l annuaire, aucune donnée de personne.',
    'POST api/internal/espace-apporteur/v1/entreprises/fiche' => 'Même canal (V4-03).',
    'GET|POST|PUT|PATCH|DELETE|OPTIONS api/internal/espace-apporteur/v1/{reste?}' => 'Même canal : attrape-tout, 404 vide derrière le même vérificateur.',
    'POST api/internal/partners/v1/reseau-apporteur-indicateurs' => 'Canal partenaires (V2-36c) : VerificateurCanalPartners (HMAC, anti-rejeu), drapeau fermé par défaut = 503.',
    // Fichiers privés : Laravel refuse toute URL sans signature valide (ServeFile / ReceiveFile).
    'GET storage/{path}' => 'URL temporaire signée exigée (404 en production sans signature).',
    'PUT storage/{path}' => 'Dépôt par URL temporaire signée exigée, même contrôle.',
    // Diffusion temps réel : chaque canal porte son autorisation (routes/channels.php).
    'GET|POST broadcasting/auth' => 'Autorisation par canal dans routes/channels.php, session web exigée.',
    // Sans donnée.
    'GET up' => 'Sonde de santé : rend un état, aucune donnée.',
    'GET /' => 'Nom de l application et lien vers la documentation : aucune donnée.',
    'GET docs' => 'Documentation de l API : décrit le code du dépôt, qui est public ; aucune donnée.',
    'GET docs.json' => 'Même documentation au format JSON.',
    'GET docs.json/asset/{asset}' => 'Feuilles de style et scripts de l interface de documentation.',
    'GET api/oauth2-callback' => 'Page de retour OAuth de l interface de documentation ; aucune donnée.',
];

const V110_COMPTE_SEUL = [
    // Exiger une permission d'espace ici enfermerait dehors un compte neuf ou sans rôle.
    'GET api/v1/auth/me' => 'Son propre profil : nécessaire pour savoir quels droits on a.',
    'POST api/v1/auth/logout' => 'Se déconnecter.',
    'POST api/v1/auth/onboarding/complete' => 'Finir sa propre première connexion.',
    'POST api/v1/auth/2fa/setup' => 'Poser sa propre double authentification.',
    'POST api/v1/auth/2fa/confirm' => 'Confirmer sa propre double authentification.',
    'POST api/v1/auth/code-email/verifier' => 'Franchir son second facteur par code courriel.',
    'POST api/v1/auth/code-email/renvoyer' => 'Redemander ce code.',
    'GET api/v1/auth/password/change' => 'État de son propre mot de passe.',
    'POST api/v1/auth/password/change' => 'Changer son propre mot de passe, quel que soit son rôle.',
    'POST api/v1/auth/sessions/fermer-toutes' => 'Fermer SES autres sessions et jetons : cible = compte connecté, aucun paramètre de compte (preuve : DeconnexionPartoutTest).',
    'GET api/v1/compte/appareils' => 'Ses propres appareils de confiance (filtré sur user_id).',
    'POST api/v1/compte/appareils/{id}/retirer' => 'Retirer l un de SES appareils (404 sur celui d un autre).',
    'POST api/v1/compte/code' => 'Recevoir un code pour un geste sur son compte.',
    'GET api/v1/compte/codes-secours' => 'État de ses propres codes de secours.',
    'POST api/v1/compte/codes-secours/regenerer' => 'Régénérer ses codes, protégé par un code de geste.',
    'GET api/v1/notifications' => 'Ses propres notifications.',
    'POST api/v1/notifications/{n}/read' => 'Marquer l une de ses notifications comme lue.',
    'POST api/v1/notifications/read-all' => 'Marquer toutes ses notifications comme lues.',
    'GET api/v1/workspace' => 'Son espace courant, lu au démarrage de l interface (nom, réglages).',
    'GET api/v1/config/features' => 'Drapeaux d affichage lus au démarrage, aucune donnée métier.',
    'GET api/v1/dashboard/stats' => 'Accueil : 409 lisible si le compte n a aucun espace ; chiffres agrégés seulement.',
    'GET api/v1/secteurs' => 'Secteurs actifs pour les filtres : référentiel global, aucune donnée d espace.',
    // Stubs Phase 2 : le contrôleur entier rend 501 (déjà nommés par F36-001).
    'GET|POST|PUT|PATCH|DELETE|OPTIONS api/v1/cold-email{any?}' => 'Stub : 501 sur toute méthode.',
    'GET|POST|PUT|PATCH|DELETE|OPTIONS api/v1/linkedin{any?}' => 'Stub : 501 sur toute méthode.',
];

/** Préfixe d'URI => middleware que CHAQUE route du préfixe doit porter. */
const V110_GARDE_PROPRE = [
    // Gate `viewHorizon` (HorizonServiceProvider) : rôle owner seulement.
    'horizon' => 'Laravel\Horizon\Http\Middleware\Authenticate',
];

function v110Cle(RouteDef $route): string
{
    $methodes = array_values(array_diff($route->methods(), ['HEAD']));

    return implode('|', $methodes) . ' ' . $route->uri();
}

/**
 * @return array{total: int, sans: list<string>, gardePropreManquante: list<string>}
 */
function v110Inventaire(): array
{
    $sans = [];
    $manquante = [];
    $total = 0;

    foreach (Route::getRoutes() as $route) {
        $total++;
        // `gatherMiddleware()` rend les ALIAS (`permission:...`) : voir F36-001.
        $mw = $route->gatherMiddleware();
        $texte = implode(' ', $mw);

        foreach (V110_GARDE_PROPRE as $prefixe => $garde) {
            if ($route->uri() === $prefixe || str_starts_with($route->uri(), $prefixe . '/')) {
                if (! in_array($garde, $mw, true)) {
                    $manquante[] = v110Cle($route);
                }

                continue 2;
            }
        }

        if (! str_contains($texte, 'permission:')) {
            $sans[] = v110Cle($route);
        }
    }

    sort($sans);

    return ['total' => $total, 'sans' => array_values(array_unique($sans)), 'gardePropreManquante' => $manquante];
}

test('V1-10 — RECENSEMENT : toute route porte une permission, ou est nommée et justifiée', function () {
    $inv = v110Inventaire();

    // TÉMOIN DE COUVERTURE : un balayage qui ne voit rien certifierait le vide.
    expect($inv['total'])->toBeGreaterThanOrEqual(300, "Seulement {$inv['total']} routes vues.");

    $attendues = array_merge(array_keys(V110_PUBLIQUES), array_keys(V110_COMPTE_SEUL));
    sort($attendues);

    $nonJustifiees = array_values(array_diff($inv['sans'], $attendues));
    $perimees = array_values(array_diff($attendues, $inv['sans']));

    expect($nonJustifiees)->toBe([], "Routes SANS garde de permission ni justification :\n  "
        . implode("\n  ", $nonJustifiees)
        . "\nAjoutez `permission:` ; si la route est publique ou ne concerne que son propre compte, "
        . 'nommez-la dans ce fichier AVEC SA RAISON.');
    expect($perimees)->toBe([], "Entrées justifiées qui ne correspondent plus à aucune route sans garde :\n  "
        . implode("\n  ", $perimees) . "\nRetirez-les de la liste.");
    expect($inv['gardePropreManquante'])->toBe([], 'Route d un paquet tiers sans sa garde propre.');
});

test('V1-10 — chaque justification est écrite, aucune n est vide', function () {
    foreach (array_merge(V110_PUBLIQUES, V110_COMPTE_SEUL) as $cle => $raison) {
        expect(mb_strlen(trim($raison)))->toBeGreaterThan(10, "Justification absente pour {$cle}.");
    }
});

test('V1-10 — TÉMOIN : une route neuve sans permission est bien vue par le recensement', function () {
    // Sans ce témoin, un recensement cassé (qui ne verrait plus rien) passerait au vert.
    Route::middleware(['api', 'auth:sanctum'])->get('api/v1/temoin-v110-sans-garde', fn () => 'x');
    Route::middleware(['api', 'auth:sanctum', 'permission:companies.view'])
        ->get('api/v1/temoin-v110-gardee', fn () => 'x');
    Route::getRoutes()->refreshNameLookups();

    $sans = v110Inventaire()['sans'];

    expect(in_array('GET api/v1/temoin-v110-sans-garde', $sans, true))->toBeTrue();
    expect(in_array('GET api/v1/temoin-v110-gardee', $sans, true))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Garde ajoutée — comportement, et non seulement présence du middleware.
// ---------------------------------------------------------------------------

function v110Membre(?string $role): User
{
    $espace = Workspace::create([
        'id' => (string) Str::uuid(),
        'slug' => 'v110-' . Str::random(8),
        'name' => 'Espace V1-10',
    ]);

    $user = User::create([
        'id' => (string) Str::uuid(),
        'email' => 'v110-' . Str::random(6) . '@exemple.test',
        'name' => 'Compte inventé',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id,
        'first_login_completed_at' => now(),
    ]);

    if ($role !== null) {
        setPermissionsTeamId($espace->id);
        $user->assignRole($role);
    }

    return $user;
}

test('V1-10 — garde ajoutée : un compte sans rôle dans l espace ne lit pas les entreprises', function () {
    $this->seed(PermissionsAndRolesSeeder::class);

    $this->actingAs(v110Membre(null))->getJson('/api/v1/companies')->assertForbidden();
});

test('V1-10 — TÉMOIN : un compte LECTURE SEULE lit toujours les entreprises', function () {
    $this->seed(PermissionsAndRolesSeeder::class);

    // Les quatre rôles semés portent `companies.view` : la garde ne ferme rien aux rôles réels.
    $this->actingAs(v110Membre('viewer'))->getJson('/api/v1/companies')->assertOk();
});

// ---------------------------------------------------------------------------
// Recette assistée par Claude : dépense, droit DÉDIÉ `scraping.assist` (propriétaire seul).
// ---------------------------------------------------------------------------

test('V1-10 — la recette assistée (dépense Claude) porte la permission dédiée scraping.assist, pas scraping.config', function () {
    $route = collect(Route::getRoutes()->getRoutes())
        ->first(fn (RouteDef $r) => $r->uri() === 'api/v1/collecte/sites/{site}/recette-assistee' && in_array('POST', $r->methods(), true));

    expect($route)->not->toBeNull();
    $mw = $route->gatherMiddleware();
    expect($mw)->toContain('permission:scraping.assist')->not->toContain('permission:scraping.config');
});

test('V1-10 — la recette assistée : l’administrateur et l’opérateur reçoivent 403, le propriétaire passe la garde', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $site = (string) Str::uuid();

    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs(v110Membre($role))->postJson("/api/v1/collecte/sites/{$site}/recette-assistee", ['url' => 'https://exemple.test/a'])
            ->assertForbidden();
    }

    // Le propriétaire passe la garde : site inconnu = 404 (et non 403).
    $this->actingAs(v110Membre('owner'))->postJson("/api/v1/collecte/sites/{$site}/recette-assistee", ['url' => 'https://exemple.test/a'])
        ->assertNotFound();
});

test('V2-16b — réparer et valider une réparation portent la permission de la recette assistée', function () {
    foreach (['reparer-avec-claude', 'valider-reparation'] as $geste) {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn (RouteDef $r) => $r->uri() === 'api/v1/collecte/recettes/{recette}/' . $geste && in_array('POST', $r->methods(), true));

        expect($route)->not->toBeNull();
        expect($route->gatherMiddleware())->toContain('permission:scraping.assist');
    }
});

test('V1-10 — la migration scraping.assist est rejouable et ne donne le droit qu’au propriétaire', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $migration = require database_path('migrations/2026_12_17_120100_permission_scraping_assist.php');
    $migration->up();
    $migration->up();

    $roles = DB::table('role_has_permissions as rp')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->join('roles as r', 'r.id', '=', 'rp.role_id')
        ->where('p.name', 'scraping.assist')->orderBy('r.name')->pluck('r.name')->all();

    expect($roles)->toBe(['owner']);
});

test('V1-10 — V4-18 : les collectes GitHub Actions sont gardées, et seul le propriétaire passe', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    foreach (['GET' => 'api/v1/collecte/github', 'POST' => 'api/v1/collecte/github/{cle}/lancer'] as $methode => $uri) {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDef $r) => $r->uri() === $uri && in_array($methode, $r->methods(), true));
        expect($route)->not->toBeNull();
        expect($route->gatherMiddleware())->toContain('permission:scraping.run');
    }

    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs(v110Membre($role))->getJson('/api/v1/collecte/github')->assertForbidden();
    }
});
