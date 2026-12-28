<?php

use App\Exceptions\DelaiRequeteDepassee;
use App\Exceptions\Gestionnaire;
use App\Http\Controllers\Api\Crm\ReseauApporteursController;
use App\Http\Middleware\AuditHashChainLogger;
use App\Http\Middleware\EnforceFirstLoginSetup;
use App\Http\Middleware\EnsureCrmConsoleV2;
use App\Http\Middleware\EnsureProduitEnvoi;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Http\Middleware\EspaceApporteurEteint;
use App\Http\Middleware\ExigerConfirmationForte;
use App\Http\Middleware\LimiteDureeRequetesSql;
use App\Http\Middleware\RefuserCaractereNul;
use App\Http\Middleware\SessionsRevoquees;
use App\Http\Middleware\SetCurrentWorkspace;
use App\Http\Middleware\TrimStringsSaufImportOpposition;
use App\Services\Auth\AuthService;
use App\Support\DelaiRequeteSql;
use App\Support\Pannes\RapportPanne;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$application = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    // Canaux de diffusion : `withRouting(channels:)` poserait `/broadcasting/auth` avec le seul groupe
    // `web`, sans la garde de révocation (L8-05). On l'enregistre donc ici, avec la garde.
    ->withBroadcasting(
        __DIR__ . '/../routes/channels.php',
        ['middleware' => ['web', 'auth:sanctum', SessionsRevoquees::class]],
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Import des listes de refus : le champ `contenu` n'est jamais rogné (voir la classe).
        $middleware->replace(TrimStrings::class, TrimStringsSaufImportOpposition::class);

        // V4-02 : canal « espace apporteur » éteint = 404 vide, avant la maintenance, le CORS et le routeur.
        $middleware->prepend(EspaceApporteurEteint::class);

        // (A) CETTE API N'A PAS D'ECRAN DE CONNEXION COTE SERVEUR.
        //
        // Laravel 12 pose LUI-MEME, dans ApplicationBuilder::withMiddleware(),
        // un `redirectGuestsTo(fn () => route('login'))` inconditionnel, AVANT
        // d'executer ce rappel. Aucune route nommee `login` n'existe ici
        // (routes/web.php ne declare que `/`), si bien que toute requete non
        // authentifiee qui n'annonce pas attendre du JSON partait en
        // `RouteNotFoundException: Route [login] not defined` -> HTTP 500, en
        // production comprise, avec 8 475 octets de trace par requete.
        // Mesure : 500 pour navigateur/curl/sans Accept, 401 pour le SPA
        // (audit 360, A-001 / F35-001). Rendre `null` supprime la redirection ;
        // la redirection vers /login est portee par le SPA, pas par l'API.
        $middleware->redirectGuestsTo(fn () => null);

        // (A bis) LA VRAIE IP DU VISITEUR — mesure du 2026-08-27.
        //
        // Sans cette declaration, Laravel retenait comme IP client celle du
        // reseau Docker : `172.18.0.8`, `172.18.0.12`. Mesure dans `audit_logs`
        // avant correctif : 84 entrees sur 92 portaient une adresse interne.
        //
        // Ce n'est pas cosmetique. `RouteServiceProvider` limite la connexion a
        // cinq tentatives par minute PAR IP (`->by($r->ip())`). Toutes les
        // requetes portant la meme adresse, le seau etait COMMUN : un attaquant
        // epuisait le quota et verrouillait les utilisateurs legitimes, sans
        // etre lui-meme limite. La garde comptait, mais pas ce qu'il fallait.
        //
        // Caddy pose directement l'adresse du visiteur dans
        // `REMOTE_ADDR` (`env REMOTE_ADDR {client_ip}`) ; le schema vient de
        // `HTTPS`, l'hote de l'en-tete `Host`. Les en-tetes `X-Forwarded-*` ne sont
        // donc lus que pour un appel venu du reseau interne.
        //
        // On ne fait confiance qu'au reseau Docker : le conteneur n'est
        // joignable QUE par Caddy, qui est desormais seul a fixer l'IP reelle a
        // partir de `CF-Connecting-IP` (cf. `infra/caddy/Caddyfile`).
        // ⚠️ Ne PAS elargir a `*` : cela laisserait n'importe qui declarer son
        // adresse par un simple en-tete.
        $middleware->trustProxies(
            at: ['172.16.0.0/12', '192.168.0.0/16', '10.0.0.0/8'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // statefulApi() prepend EnsureFrontendRequestsAreStateful sur les routes api/* déjà.
        // Ne pas le réajouter manuellement sur web (double-bind = double-exec).
        $middleware->statefulApi();

        // (C) L'ORDRE DE CES MIDDLEWARES N'EST PAS COSMETIQUE.
        //
        // Le groupe `api` de Laravel 12 vaut, par defaut :
        //   EnsureFrontendRequestsAreStateful -> throttle -> SubstituteBindings
        //
        // En `append:` seul, `SetCurrentWorkspace` atterrissait APRES
        // `SubstituteBindings`. La resolution implicite des modeles
        // (`show(Media $media)` -> `findOrFail`) interrogeait donc Postgres
        // AVANT que la session var `app.current_workspace_id` ne soit posee.
        // Or la policy RLS echoue FERMEE :
        //   workspace_id::text = NULLIF(current_setting('app.…', true), '')
        // variable absente -> NULLIF rend NULL -> `colonne = NULL` rend NULL ->
        // zero ligne -> `ModelNotFoundException` -> 404.
        //
        // Effet mesure en production le 2026-08-26 : TOUTES les fiches de
        // detail repondaient 404 (medias, journalistes) ou 500 (entreprises),
        // et ce depuis le 2026-08-14 — date a laquelle la migration
        // `harden_workspace_isolation` a rendu la RLS reellement contraignante.
        // Les listes survivaient parce que leur requete part du CORPS du
        // controleur, donc apres toute la chaine. Invisible en local, ou la RLS
        // est inerte : c'est la prod qui porte le drapeau.
        //
        // ❌ NE PAS « corriger » avec `prepend:` : cela placerait
        // `SetCurrentWorkspace` avant `EnsureFrontendRequestsAreStateful`,
        // `$request->user()` rendrait null, et le middleware sortirait en
        // silence sur son propre garde-fou. Le defaut survivrait a l'identique
        // — SANS que rien ne rougisse. Il faut la position EXACTE ci-dessous :
        // apres l'authentification, avant le binding.
        //
        // Verrouille par tests/Unit/Http/ContexteWorkspaceAvantBindingTest.php.
        //
        // (D) FILET DE SECURITE : aucune requete SQL d'ecran au-dela de 15 s
        // (constat prod 2026-10-02 : `statement_timeout = 0`, liste Contacts a
        // plus de 100 s, requetes empilees). EN TETE du groupe : il ne lit ni
        // l'utilisateur ni l'espace, et doit couvrir les requetes de session et
        // d'authentification elles-memes. Cf. `App\Support\DelaiRequeteSql`,
        // garde : tests/Feature/Infra/DelaiRequetesWebTest.php.
        $middleware->api(
            prepend: [LimiteDureeRequetesSql::class, RefuserCaractereNul::class],
            remove: [SubstituteBindings::class],
            append: [
                SetCurrentWorkspace::class,
                SessionsRevoquees::class,
                SubstituteBindings::class,
                EnforceFirstLoginSetup::class,
                EnsureTwoFactorPassed::class,
                AuditHashChainLogger::class,
            ],
        );

        $middleware->alias([
            'workspace' => SetCurrentWorkspace::class,
            'first-login' => EnforceFirstLoginSetup::class,
            // §F35-003 — la double authentification doit etre EXIGEE, pas seulement
            // proposee par l'ecran. Cf. EnsureTwoFactorPassed.
            'two-factor' => EnsureTwoFactorPassed::class,
            'audit' => AuditHashChainLogger::class,
            // Lot L6 : drapeau de la console CRM v2 (404 tant qu'il est fermé).
            'crm-console' => EnsureCrmConsoleV2::class,
            // Lot R00 : 404 si l'espace n'a pas le produit Envoi (source : ProduitsEspace).
            'produit-envoi' => EnsureProduitEnvoi::class,
            // ENV-L4B : droit fin + code de double authentification propre au geste (`confirmation-forte:envoi.lancer`).
            'confirmation-forte' => ExigerConfirmationForte::class,
            // Delai SQL elargi pour une route qui en a besoin (exports en flux) :
            // `delai-sql:300`, en secondes.
            'delai-sql' => LimiteDureeRequetesSql::class,
            // §2.10 du plan — les exports de données sont réservés aux
            // détenteurs de la permission `data.export` (owner, admin,
            // opérateur ; PAS viewer). Sans cette garde, n'importe quel compte
            // authentifié pouvait exporter les 4,29 M de fiches en CSV.
            'permission' => PermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // (I) Le rapport global, pour le web, l'API, les commandes, la file et le planificateur : un repère sobre à la place du message.
        // `false` arrête là l'écriture par défaut ; `journaliser` ne lève jamais et a sa propre voie de secours.
        $exceptions->report(function (Throwable $e): bool {
            RapportPanne::journaliser($e);

            return false;
        });

        // (B) TOUT CE QUI VIT SOUS /api REPOND EN JSON, quel que soit l'en-tete
        // `Accept` du client.
        //
        // Sans cela, le gestionnaire d'exceptions de Laravel repond a une requete
        // non-JSON par `redirect()->guest($e->redirectTo() ?? route('login'))` --
        // et rappelle donc `route('login')`, qui n'existe pas. Corriger (A) sans
        // (B) ne suffit PAS : mesure a quatre etats, seule la combinaison des deux
        // fait passer la reponse de 500 a 401 (audit 360, F35-001).
        //
        // Un 401 est un contrat. Un 500 dit « le serveur est casse » a un client
        // qui a simplement oublie de se connecter.
        $exceptions->shouldRenderJsonWhen(
            fn ($request, $e) => $request->is('api/*') || $request->expectsJson(),
        );

        // (B bis) HORS /api, SANS SESSION, UN NAVIGATEUR REÇOIT 403 : l'écran de connexion est porté par le SPA (cf. (A)).
        // Les requêtes JSON gardent leur 401.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return app(ExceptionHandler::class)->render($request, new AccessDeniedHttpException);
        });

        // (F) DIAGNOSTIC — un 419 sur la CONNEXION (jeton CSRF absent ou périmé,
        // session non transmise) n'atteint jamais le contrôleur : sans cette
        // ligne, l'échec ne laissait aucune trace (constat prod du 2026-10-02).
        // On journalise, puis on laisse le rendu par défaut répondre.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() === 419 && $request->is('api/v1/auth/login')) {
                AuthService::journaliserEchec('session_absente_419', $request);
            }

            return null;
        });

        // (G) 403 des routes d'envoi : forme du contrat commun.yaml#Erreur ({error, message}, en français).
        // Limité à /api/*/envoi/* : les autres routes gardent le rendu par défaut de Spatie.
        $exceptions->render(function (UnauthorizedException $e, Request $request) {
            // V2-31b : le lien du réseau ne dit jamais si une fiche existe, même sans droit.
            if ($request->routeIs('crm.reseau.lien')) {
                return ReseauApporteursController::introuvable();
            }
            if (! $request->is('api/*/envoi/*')) {
                return null;
            }

            return response()->json([
                'error' => 'interdit',
                'message' => 'Vous n’avez pas la permission d’effectuer cette action.',
            ], 403);
        });

        // (E) UNE REQUETE TROP LONGUE N'EST PAS UNE PANNE. Le filet (D) annule
        // la requete SQL (SQLSTATE 57014) : on le dit a l'ecran, en francais,
        // en 503 — pas un 500 « le serveur est casse ». L'exception reste
        // journalisee (`report` par defaut) : un depassement est un signal.
        // Exception dédiée (import d'oppositions) : message fixe, aucune QueryException précédente, donc aucun SQL ni valeur liée au journal.
        $exceptions->render(function (DelaiRequeteDepassee $e, Request $request) {
            return response()->json([
                'error' => 'requete_trop_longue',
                'message' => $e->messageEcran ?? DelaiRequeteSql::MESSAGE,
            ], 503);
        });
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! DelaiRequeteSql::estDepassement($e)) {
                return null;
            }

            return response()->json([
                'error' => 'requete_trop_longue',
                'message' => DelaiRequeteSql::MESSAGE,
            ], 503);
        });

        // (H) UN IDENTIFIANT IMPOSSIBLE N'EST PAS UNE PANNE. `/companies/abc` ou un nombre trop grand : PostgreSQL refuse la
        // conversion (22P02, 22003). 404, mais SEULEMENT si la valeur refusée est un paramètre de l'adresse.
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! $request->is('api/*') || ! in_array((string) $e->getCode(), ['22P02', '22003'], true)) {
                return null;
            }
            foreach ($request->route()?->originalParameters() ?? [] as $valeur) {
                if ($valeur !== '' && str_contains((string) $e->getPrevious()?->getMessage(), '"' . $valeur . '"')) {
                    return response()->json(['error' => 'introuvable', 'message' => 'Ressource introuvable.'], 404);
                }
            }

            return null;
        });
    })->create();

// Avant tout fournisseur : l'habillage de développement des commandes enveloppe le gestionnaire déjà en place.
$application->singleton(ExceptionHandler::class, Gestionnaire::class);

return $application;
