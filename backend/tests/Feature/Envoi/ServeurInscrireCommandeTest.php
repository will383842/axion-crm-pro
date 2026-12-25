<?php

use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Serveur\FabriqueServeurKumo;
use App\Envoi\Serveur\ServeurEnvoiKumo;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Dette K16-D5 — commande envoi:serveur (inscrire, lister, desactiver). Jouée sous le rôle applicatif (RLS) ET sous le
 * propriétaire (qui contourne la RLS : le filtre d'espace du code doit suffire). Aucun réseau. Valeurs fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const SRV_URL = 'https://envoi-a.example.test:8443';
const SRV_SECRET = 'secret-hmac-fictif-zz';

beforeEach(function () {
    Http::preventStrayRequests();
    config(['envoi.reel_actif' => false, 'envoi.cle_empreinte' => str_repeat('k', 40), 'envoi.serveur.urls' => ['srv-a' => SRV_URL], 'envoi.serveur.secrets' => ['srv-a' => SRV_SECRET]]);
    // Toute résolution DNS échoue bruyamment : la commande ne doit rien demander au réseau.
    app()->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            throw new RuntimeException('DNS interdit');
        }
    });
});

dataset('roles_srv', ['app', 'proprio']);

function srvEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Srv', 'slug' => 'srv-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $p */
function srvAppeler(string $mode, string $ws, string $action, array $p = [], ?string $auteur = 'operateur'): int
{
    if ($mode === 'app') {
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
    try {
        return Artisan::call('envoi:serveur', ['workspace' => $ws, 'action' => $action] + $p + ($auteur === null ? [] : ['--auteur' => $auteur]) + ['--no-interaction' => true]);
    } finally {
        if ($mode === 'app') {
            DB::statement('RESET ROLE');
        }
    }
}

function srvInscrire(string $mode, string $ws, string $source = 'srv-a', string $url = SRV_URL, ?string $auteur = 'operateur'): int
{
    return srvAppeler($mode, $ws, 'inscrire', ['source' => $source, 'url' => $url], $auteur);
}

/** @return array<string, bool> source => actif */
function srvLignes(string $ws): array
{
    return DB::table('envoi_serveurs')->where('workspace_id', $ws)->orderBy('id')->pluck('actif', 'source')->all();
}

/** @return list<string> gestes journalisés, dans l'ordre */
function srvJournal(string $ws): array
{
    return DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->orderBy('id')->pluck('commande')->all();
}

test('K16-D5 (1) inscrire lève source_ambigue : la fabrique Kumo se construit, le geste est journalisé avec son auteur', function (string $mode) {
    $ws = srvEspace();
    expect(fn () => app(FabriqueServeurKumo::class)($ws, 'd.example.test'))->toThrow(EnvoiRefuse::class, 'source_ambigue');
    expect(srvInscrire($mode, $ws))->toBe(0);
    expect(app(FabriqueServeurKumo::class)($ws, 'd.example.test'))->toBeInstanceOf(ServeurEnvoiKumo::class);
    expect(DB::table('envoi_serveurs')->where('workspace_id', $ws)->value('url_base'))->toBe(SRV_URL);
    $j = DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->sole();
    expect($j->commande)->toBe('serveur_envoi_inscrit')->and($j->auteur)->toBe('operateur')->and(json_decode($j->details, true))->toBe(['source' => 'srv-a']);
    expect(config('envoi.reel_actif'))->toBeFalse();
})->with('roles_srv');

test('K16-D5 (2) rejouable : ni doublon, ni seconde ligne de journal, même avec une URL ou un UUID écrits autrement', function (string $mode) {
    $ws = srvEspace();
    srvInscrire($mode, $ws);
    expect(srvInscrire($mode, $ws))->toBe(0)
        ->and(srvInscrire($mode, strtoupper($ws), 'srv-a', 'HTTPS://ENVOI-A.example.test:8443/'))->toBe(0);
    expect(srvLignes($ws))->toBe(['srv-a' => true])->and(srvJournal($ws))->toBe(['serveur_envoi_inscrit']);
})->with('roles_srv');

test('K16-D5 (3) un second serveur actif est refusé, le premier reste seul actif', function (string $mode) {
    $ws = srvEspace();
    srvInscrire($mode, $ws);
    expect(srvInscrire($mode, $ws, 'srv-b', 'https://envoi-b.example.test'))->toBe(1);
    expect(Artisan::output())->toContain('srv-a');
    expect(srvLignes($ws))->toBe(['srv-a' => true])->and(srvJournal($ws))->toHaveCount(1);
})->with('roles_srv');

test('K16-D5 (4) desactiver garde la ligne et sa mémoire ; le remplacement puis la réactivation restent sans doublon', function (string $mode) {
    $ws = srvEspace();
    srvInscrire($mode, $ws);
    DB::table('envoi_serveurs')->where('workspace_id', $ws)->update(['epoque_passerelle' => '0123456789abcdef', 'tirage_bloque_le' => now(), 'tirage_bloque_motif' => 'essai']);
    expect(srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-a']))->toBe(0)
        ->and(srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-a']))->toBe(0);   // rejoué : rien de plus
    expect(srvLignes($ws))->toBe(['srv-a' => false]);
    expect(srvInscrire($mode, $ws, 'srv-b', 'https://envoi-b.example.test'))->toBe(0);
    expect(srvInscrire($mode, $ws))->toBe(1);                                         // srv-b est actif : ambigu
    expect(srvLignes($ws))->toBe(['srv-a' => false, 'srv-b' => true]);
    srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-b']);
    expect(srvInscrire($mode, $ws))->toBe(0);
    expect(Artisan::output())->toContain('--reprendre');                              // le tirage arrêté le reste
    expect(srvLignes($ws))->toBe(['srv-a' => true, 'srv-b' => false]);
    $a = DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', 'srv-a')->sole();
    expect($a->epoque_passerelle)->toBe('0123456789abcdef')->and($a->tirage_bloque_le)->not->toBeNull();
    expect(srvJournal($ws))->toBe(['serveur_envoi_inscrit', 'serveur_envoi_desactive', 'serveur_envoi_inscrit', 'serveur_envoi_desactive', 'serveur_envoi_reactive']);
})->with('roles_srv');

test('K16-D5 (5) cloisonnement : un espace ne voit, ne bloque ni ne désactive le serveur d’un autre', function (string $mode) {
    [$a, $b] = [srvEspace(), srvEspace()];
    srvInscrire($mode, $b, 'srv-b', 'https://envoi-b.example.test');
    expect(srvAppeler($mode, $a, 'desactiver', ['source' => 'srv-b']))->toBe(1);
    expect(srvLignes($b))->toBe(['srv-b' => true]);
    expect(srvInscrire($mode, $a))->toBe(0);                    // le serveur actif de B ne compte pas pour A
    expect(srvAppeler($mode, $a, 'lister'))->toBe(0);
    expect(Artisan::output())->toContain('srv-a')->not->toContain('srv-b');
    expect(srvInscrire($mode, $b, 'srv-b', 'https://envoi-b.example.test'))->toBe(0);
    expect(srvAppeler($mode, $a, 'desactiver', ['source' => 'srv-a']))->toBe(0);
    expect(srvLignes($b))->toBe(['srv-b' => true])->and(srvJournal($b))->toBe(['serveur_envoi_inscrit']);
    // Même nom de source dans deux espaces : la ligne de l'autre (autre adresse) n'est jamais prise pour la sienne.
    $c = srvEspace();
    config(['envoi.serveur.urls' => []]);
    expect(srvInscrire($mode, $c, 'srv-b', 'https://envoi-c.example.test'))->toBe(0)->and(srvLignes($c))->toBe(['srv-b' => true]);
    expect(WorkspaceContext::current())->toBeNull();
})->with('roles_srv');

test('K16-D5 (6) auteur obligatoire, sans repli sur le compte du système', function (?string $auteur) {
    $ws = srvEspace();
    expect(srvInscrire('proprio', $ws, 'srv-a', SRV_URL, $auteur))->toBe(1)->and(Artisan::output())->toContain('auteur');
    srvInscrire('proprio', $ws);
    expect(srvAppeler('proprio', $ws, 'desactiver', ['source' => 'srv-a'], $auteur))->toBe(1);
    expect(srvLignes($ws))->toBe(['srv-a' => true])->and(srvJournal($ws))->toHaveCount(1);
})->with([[null], [''], ['   '], ['a@societe.example.test'], [str_repeat('a', 101)]]);

test('K16-D5 (7) source ou adresse invalide : refus, rien d’écrit, la valeur refusée n’est jamais réaffichée', function (string $source, string $url) {
    $ws = srvEspace();
    config(['envoi.serveur.urls' => []]);
    expect(srvInscrire('proprio', $ws, $source, $url))->toBe(1);
    $sortie = Artisan::output();
    expect($sortie)->toContain('Refusé')->not->toContain('zz-refuse')->not->toContain('par la base'); // refusé AVANT la base
    expect(srvLignes($ws))->toBe([])->and(srvJournal($ws))->toBe([]);
})->with([
    'source vide' => ['', SRV_URL], 'majuscules' => ['ZZ-REFUSE', SRV_URL], 'espace' => ['zz-refuse x', SRV_URL],
    'saut de ligne final' => ["zz-refuse\n", SRV_URL], 'trop longue' => [str_repeat('a', 65), SRV_URL],
    'adresse vide' => ['srv-a', ''], 'http' => ['srv-a', 'http://zz-refuse.example.test'],
    'identifiants dans l’adresse' => ['srv-a', 'https://u:zz-refuse@envoi-a.example.test'], 'requête' => ['srv-a', 'https://envoi-a.example.test?cle=zz-refuse'],
    'fragment' => ['srv-a', 'https://envoi-a.example.test#zz-refuse'], 'chemin' => ['srv-a', 'https://envoi-a.example.test/zz-refuse'],
    'port' => ['srv-a', 'https://zz-refuse.example.test:22'], 'interne' => ['srv-a', 'https://zz-refuse.internal'], 'IP privée' => ['srv-a', 'https://10.0.0.1'],
]);

test('K16-D5 (8) l’adresse doit être celle de la configuration, et une source inscrite n’en change pas', function () {
    $ws = srvEspace();
    expect(srvInscrire('proprio', $ws, 'srv-a', 'https://autre.example.test'))->toBe(1)->and(srvLignes($ws))->toBe([]);
    expect(srvInscrire('proprio', $ws))->toBe(0);
    config(['envoi.serveur.urls' => ['srv-a' => 'https://autre.example.test']]);
    expect(srvInscrire('proprio', $ws, 'srv-a', 'https://autre.example.test'))->toBe(1);
    expect(DB::table('envoi_serveurs')->where('workspace_id', $ws)->value('url_base'))->toBe(SRV_URL);
});

test('K16-D5 (9) espace invalide, inconnu ou supprimé, action ou source inconnue : refus sans écriture', function (string $mode) {
    $compter = fn (): array => [DB::table('envoi_serveurs')->count(), DB::table('envoi_journal_commandes')->count()]; // d'autres tests y laissent des lignes
    $avant = $compter();
    $efface = srvEspace();
    DB::table('workspaces')->where('id', $efface)->update(['deleted_at' => now()]);
    foreach (['pas-un-uuid', '1', (string) Str::uuid(), $efface] as $ws) {
        expect(srvInscrire($mode, $ws))->toBe(1)->and(srvAppeler($mode, $ws, 'lister'))->toBe(1);
    }
    $ws = srvEspace();
    expect(srvAppeler($mode, $ws, 'supprimer', ['source' => 'srv-a']))->toBe(1)
        ->and(srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-a']))->toBe(1)
        ->and(srvAppeler($mode, $ws, 'desactiver'))->toBe(1);
    expect($compter())->toBe($avant);
})->with('roles_srv');

test('K16-D5 (10) ni secret, ni adresse dans les sorties, le journal ou les logs ; lister dit seulement ce qui manque', function () {
    $ws = srvEspace();
    Log::spy();
    $sorties = '';
    foreach (['inscrire', 'lister', 'desactiver', 'lister'] as $action) {
        srvAppeler('proprio', $ws, $action, $action === 'lister' ? [] : ['source' => 'srv-a'] + ($action === 'inscrire' ? ['url' => SRV_URL] : []));
        $sorties .= Artisan::output();
    }
    config(['envoi.serveur.secrets' => []]);
    srvInscrire('proprio', $ws);
    expect(Artisan::output())->toContain('ENVOI_SERVEUR_SECRETS');
    $sorties .= json_encode(DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->get());
    expect($sorties)->not->toContain(SRV_SECRET)->not->toContain('envoi-a.example.test');
    expect(json_encode(DB::table('envoi_serveurs')->get()))->not->toContain(SRV_SECRET);
    foreach (['error', 'warning', 'info', 'critical'] as $niveau) {
        Log::shouldNotHaveReceived($niveau);
    }
});

test('K16-D5 (11) deux gestes simultanés se suivent : le verrou de l’espace est attendu, rien n’est écrit sans lui', function () {
    $ws = srvEspace();
    $autre = DB::connection('pgsql_owner');
    $autre->beginTransaction();
    try {
        $autre->select("SELECT pg_advisory_xact_lock(hashtextextended('envoi_serveurs|' || ?, 0))", [$ws]);
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        expect(srvInscrire('proprio', $ws))->toBe(1);
        expect(Artisan::output())->not->toContain('SQLSTATE');
    } finally {
        $autre->rollBack();
    }
    expect(srvLignes($ws))->toBe([]);
    expect(srvInscrire('proprio', $ws))->toBe(0);
});

test('K16-D5 (12) si le journal refuse, l’inscription est annulée', function () {
    $ws = srvEspace();
    DB::unprepared("CREATE FUNCTION pg_temp.srv_refus() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''refus''; END'; CREATE TRIGGER srv_refus BEFORE INSERT ON envoi_journal_commandes FOR EACH ROW EXECUTE FUNCTION pg_temp.srv_refus();");
    expect(srvInscrire('proprio', $ws))->toBe(1)->and(srvLignes($ws))->toBe([]);
});

test('K16-D5 (13) garde statique : commande locale seulement, jamais appelée par une route ni un contrôleur', function () {
    $fichiers = [...glob(base_path('routes/*.php')) ?: []];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Http'), FilesystemIterator::SKIP_DOTS)) as $f) {
        $fichiers[] = $f->getPathname();
    }
    expect(count($fichiers))->toBeGreaterThan(50);
    // Sous Pest ce repli rend une chaîne vide : seule la lecture du code voit qu'il n'est pas là.
    expect((string) file_get_contents(app_path('Console/Commands/EnvoiServeur.php')))->not->toContain('get_current_user');
    foreach ($fichiers as $f) {
        expect(preg_match('/DepotServeurs\b|EnvoiServeur\b|envoi:serveur(?![-\w])/', (string) file_get_contents($f)))->toBe(0, $f);
    }
});

function srvRetrait(string $ws, string $statut = 'en_attente'): void
{
    $final = $statut === 'en_attente' ? [] : ['statut' => $statut, 'traite_le' => now()];
    $id = DB::table('envoi_retraits_demandes')->insertGetId(['workspace_id' => $ws, 'empreinte_adresse' => hash('sha256', Str::random())]);
    if ($final !== []) {
        DB::table('envoi_retraits_demandes')->where('id', $id)->update($final);
    }
}

test('K16-D5 (14) desactiver refuse tant que des retraits attendent, sauf option explicite, consignée avec leur nombre', function (string $mode) {
    $ws = srvEspace();
    srvInscrire($mode, $ws);
    srvRetrait($ws);
    srvRetrait($ws);
    srvRetrait($ws, 'envoye'); // déjà parti : ne compte pas
    expect(srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-a']))->toBe(1);
    expect(Artisan::output())->toContain('2 demande(s) de retrait')->toContain('--malgre-retraits')->toContain('envoi:retraits:envoyer');
    expect(srvLignes($ws))->toBe(['srv-a' => true])->and(srvJournal($ws))->toBe(['serveur_envoi_inscrit']);

    expect(srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-a', '--malgre-retraits' => true]))->toBe(0);
    expect(Artisan::output())->toContain('2 demande(s) de retrait')->and(srvLignes($ws))->toBe(['srv-a' => false]);
    $j = DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'serveur_envoi_desactive')->sole();
    expect(json_decode($j->details, true))->toBe(['source' => 'srv-a', 'retraits_en_attente' => 2])
        ->and(DB::table('envoi_retraits_demandes')->where('workspace_id', $ws)->where('statut', 'en_attente')->count())->toBe(2); // rien n'est effacé
    expect(srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-a']))->toBe(0); // déjà inactif : rien à refuser

    // Le serveur suivant recevrait ces retraits : dit à l'inscription. Réinscrire le même serveur ne prévient pas.
    srvInscrire($mode, $ws, 'srv-b', 'https://envoi-b.example.test');
    expect(Artisan::output())->toContain('2 demande(s) de retrait');
})->with('roles_srv');

test('K16-D5 (15) les retraits d’un AUTRE espace, ou déjà traités, ne bloquent rien ; première inscription sans avertissement', function (string $mode) {
    [$ws, $autre] = [srvEspace(), srvEspace()];
    srvRetrait($autre);
    srvRetrait($ws, 'sans_objet');
    srvInscrire($mode, $ws);
    expect(srvAppeler($mode, $ws, 'desactiver', ['source' => 'srv-a']))->toBe(0)->and(Artisan::output())->not->toContain('retrait');
    expect(json_decode(DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'serveur_envoi_desactive')->sole()->details, true))->toBe(['source' => 'srv-a']);
    srvInscrire($mode, $autre);
    expect(Artisan::output())->not->toContain('retrait'); // aucun autre serveur n'a existé : ces retraits sont bien pour celui-ci
})->with('roles_srv');
