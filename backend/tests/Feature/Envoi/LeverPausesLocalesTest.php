<?php

/**
 * `envoi:domaine-lever-pause` et `envoi:boite-lever-pause` : levées humaines, locales, journalisées, refusées tant que la cause
 * est présente OU inconnue. Jouées sous le rôle applicatif (RLS réelle). Aucun réseau, aucun envoi. Données fictives.
 */

use App\Envoi\Chauffe\DecisionFrein;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\PreuveLecture;
use App\Envoi\Imap\DepotAccesImap;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\MessageOrigine;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RecepteurRetoursCrm;
use App\Envoi\Imap\RegistreMessagesEnvoyesMemoire;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Imap\ReleveIncomplete;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const LPL_MOTIF = 'Liste nettoyée et textes relus, réf. exemple-01.';

beforeEach(function () {
    Http::preventStrayRequests();
    config(['envoi.listes_noires.ips' => []]);
    $this->ws = lplEspace();
    $this->domaine = lplDomaine($this->ws);
    $this->boite = lplBoite($this->ws, $this->domaine);
});

function lplEspace(): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Lpl', 'slug' => 'lpl-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $ws;
}

/** Domaine sain : inscrit, contrôle DNS vert et contrôle de listes « non listé », tous deux récents. */
function lplDomaine(string $ws): string
{
    $d = 'd-' . Str::lower(Str::random(8)) . '.example.test';
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $d, 'achete_le' => '2026-01-01']);
    lplDns($ws, $d);
    lplListe($ws, $d);

    return $d;
}

function lplDns(string $ws, string $d, bool $pret = true, bool $pause = false, string $age = '-1 minute'): void
{
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => $d, 'controle_le' => now()->modify($age)->format('c'), 'pret' => $pret, 'pause' => $pause]);
}

function lplListe(string $ws, string $ressource, string $statut = 'non_liste', string $age = '-1 minute', string $type = 'domaine', bool $pause = false): void
{
    DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => $type, 'ressource' => $ressource, 'statut' => $statut, 'zone' => 'zone.example.test', 'pause' => $pause, 'controle_le' => now()->modify($age)->format('c')]);
}

function lplBoite(string $ws, string $domaine, string $motif = 'auto_3x5xx_10min'): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => 'b-' . substr($id, 0, 6) . '@' . $domaine, 'hote' => 'smtp.example.test', 'port' => 587,
        'chiffrement' => 'starttls', 'identifiants_chiffres' => 'fictif', 'etat' => 'en_pause', 'pause_motif' => $motif, 'pause_le' => now()->modify('-1 hour')]);

    return $id;
}

function lplPauser(string $ws, string $domaine, string $motif = DecisionFrein::DOMAINE_REBONDS): void
{
    expect(app(DepotChauffe::class)->pauseDomaine($ws, $domaine, $motif, 'freins', JourEnvoi::de()))->toBeTrue();
}

function lplRebonds(string $ws, string $domaine, int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        app(DepotChauffe::class)->compterRetour($ws, 'evt-' . Str::random(12), 'rebonds_durs', JourEnvoi::de(), 'gmail', $domaine);
    }
}

/** Serveur actif ; `$lu` : ses événements viennent d'être lus jusqu'au bout. */
function lplServeur(string $ws, bool $lu): void
{
    DB::table('envoi_serveurs')->insert(['workspace_id' => $ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);
    $lu && lplLu($ws, '1 minute');
}

function lplLu(string $ws, string $age, bool $aJour = true): void
{
    DB::insert(
        'INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, cree_le) VALUES (?, ?, ?, ?, clock_timestamp() - ?::interval)',
        [$ws, PreuveLecture::EVENEMENTS, 'lecture', json_encode(['cle' => 'srv1', 'a_jour' => $aJour]), $age],
    );
}

/** Rebonds reçus il y a `$age`, datés de l'avant-veille civile : seule l'heure réelle de réception peut les retenir. */
function lplRebondsIlYa(string $ws, string $domaine, int $n, string $age, string $colonne = 'rebonds_durs'): void
{
    for ($i = 0; $i < $n; $i++) {
        DB::insert(
            "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cle_idempotence, cree_le) VALUES (?, 'retour_applique', 'retours', ?, CURRENT_DATE - 2, ?, now() - ?::interval)",
            [$ws, json_encode(['colonne' => $colonne, 'domaine' => $domaine]), 'evt-' . Str::random(12), $age],
        );
    }
}

/** Sous le rôle applicatif et sans contexte d'espace, comme en service. @return array{0: int, 1: string} */
function lplLancer(string $commande, array $args): array
{
    WorkspaceContext::clear();
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        $code = Artisan::call($commande, $args + ['--auteur' => 'testeur', '--motif' => LPL_MOTIF]);
    } finally {
        DB::statement('RESET ROLE');
    }

    return [$code, Artisan::output()];
}

function lplDomaineEnPause(string $ws, string $domaine): ?string
{
    return app(DepotChauffe::class)->domaineEnPause($ws, $domaine);
}

function lplBoiteEtat(string $id): array
{
    $b = DB::table('envoi_boites')->where('id', $id)->first(['etat', 'pause_motif']);

    return [$b->etat, $b->pause_motif];
}

function lplJournal(string $ws, string $commande): array
{
    return DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', $commande)->orderBy('id')->get()->all();
}

/** Pose la cause nommée sur le domaine. */
function lplCause(string $cas, string $ws, string $d): void
{
    match ($cas) {
        'liste' => lplListe($ws, $d, 'liste', 'now', 'domaine', true),
        'non_fiable' => lplListe($ws, $d, 'non_fiable', 'now'),
        'ip_listee' => [config(['envoi.listes_noires.ips' => ['192.0.2.10@' . $ws]]), lplListe($ws, '192.0.2.10', 'liste', 'now', 'ip', true)],
        'ip_jamais_controlee' => config(['envoi.listes_noires.ips' => ['192.0.2.11@' . strtoupper($ws)]]),
        'rebonds' => lplRebonds($ws, $d, 3),
        'dns' => lplDns($ws, $d, false, false, 'now'),
        'dns_pause' => lplDns($ws, $d, true, true, 'now'),
        'evenements_arretes' => [lplServeur($ws, true), DB::table('envoi_serveurs')->where('workspace_id', $ws)->update(['tirage_bloque_le' => now()->modify('-3 days')])],
        'evenements_jamais_lus' => lplServeur($ws, false),
        'evenements_vieux' => [lplServeur($ws, false), lplLu($ws, '46 minutes')],
        'evenements_du_futur' => [lplServeur($ws, true), lplLu($ws, '-1 hour')],
        'evenements_en_retard' => [lplServeur($ws, true), lplLu($ws, '10 seconds', false)],
        'sans_serveur' => WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $d, 'kumo', 'test'])),
        'refus_hier_soir' => lplRebondsIlYa($ws, $d, 3, '23 hours', 'refus_5_7x'),
        'rebonds_hier_soir' => lplRebondsIlYa($ws, $d, 5, '23 hours'),
        'arret_general' => app(DepotSocle::class)->armerToutArreter($ws, 'test'),
    };
}

dataset('causes', [
    'domaine listé' => ['liste', 'listage'], 'contrôle de liste non fiable' => ['non_fiable', 'pas de contrôle récent et fiable'],
    'IP de l’espace listée' => ['ip_listee', '192.0.2.10'], 'IP jamais contrôlée' => ['ip_jamais_controlee', '192.0.2.11'],
    'rebonds du jour' => ['rebonds', DecisionFrein::DOMAINE_REBONDS], 'DNS pas prêt' => ['dns', 'envoi:controle-dns'], 'DNS en pause' => ['dns_pause', 'envoi:controle-dns'],
    'événements arrêtés depuis trois jours' => ['evenements_arretes', 'est arrêtée'], 'événements jamais lus' => ['evenements_jamais_lus', 'n’ont pas été lus'], 'événements lus il y a trop longtemps' => ['evenements_vieux', 'n’ont pas été lus'],
    'preuve datée du futur' => ['evenements_du_futur', 'n’ont pas été lus'], 'lecture commencée, pas finie, après une preuve récente' => ['evenements_en_retard', 'retard en cours de lecture'],
    'domaine relié sans serveur actif' => ['sans_serveur', 'aucun serveur n’est actif'], 'rebonds de moins de 24 heures' => ['rebonds_hier_soir', DecisionFrein::DOMAINE_REBONDS],
    'refus 5.7 de moins de 24 heures' => ['refus_hier_soir', DecisionFrein::DOMAINE_REFUS_57X],
    '« Tout arrêter » armé' => ['arret_general', 'Tout arrêter'],
]);

test('domaine : cause disparue ⇒ pause levée, auteur et motif au journal ; relancée, la commande dit qu’il n’y a plus rien à lever', function () {
    lplPauser($this->ws, $this->domaine);
    [$code, $sortie] = lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => Str::upper($this->domaine)]);
    expect($code)->toBe(0, $sortie)->and(lplDomaineEnPause($this->ws, $this->domaine))->toBeNull();
    $j = lplJournal($this->ws, 'pause_domaine_levee');
    expect($j)->toHaveCount(1)->and($j[0]->auteur)->toBe('testeur')
        ->and(json_decode($j[0]->details, true))->toBe(['domaine' => $this->domaine, 'motif' => LPL_MOTIF, 'pause_motif' => DecisionFrein::DOMAINE_REBONDS]);

    [$code, $sortie] = lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine]);
    expect($code)->toBe(1)->and($sortie)->toContain('Aucune pause')->and(lplJournal($this->ws, 'pause_domaine_levee'))->toHaveCount(1);
});

test('domaine : cause présente ou inconnue ⇒ refus qui la nomme, pause intacte, rien au journal', function (string $cas, string $attendu) {
    lplPauser($this->ws, $this->domaine);
    lplCause($cas, $this->ws, $this->domaine);
    [$code, $sortie] = lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine]);
    expect($code)->toBe(1)->and($sortie)->toContain($attendu)->and(lplDomaineEnPause($this->ws, $this->domaine))->toBe(DecisionFrein::DOMAINE_REBONDS)
        ->and(lplJournal($this->ws, 'pause_domaine_levee'))->toBe([]);
})->with('causes');

test('boîte : cause présente ou inconnue ⇒ refus qui la nomme, boîte toujours en pause avec son motif', function (string $cas, string $attendu) {
    lplCause($cas, $this->ws, $this->domaine);
    [$code, $sortie] = lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $this->boite]);
    expect($code)->toBe(1)->and($sortie)->toContain($attendu)->not->toContain('@')->and(lplBoiteEtat($this->boite))->toBe(['en_pause', 'auto_3x5xx_10min'])
        ->and(lplJournal($this->ws, 'pause_boite_levee'))->toBe([]);
})->with('causes');

test('contrôle absent, trop vieux ou daté du futur = cause inconnue ⇒ refus (domaine et boîte)', function (string $cas) {
    $d = 'neuf-' . Str::lower(Str::random(6)) . '.example.test';
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => $d, 'achete_le' => '2026-01-01']);
    match ($cas) {
        'dns_absent' => lplListe($this->ws, $d),
        'dns_vieux' => [lplListe($this->ws, $d), lplDns($this->ws, $d, true, false, '-27 hours')],
        'dns_futur' => [lplListe($this->ws, $d), lplDns($this->ws, $d, true, false, '+1 hour')],
        'liste_absente' => lplDns($this->ws, $d),
        'liste_vieille' => [lplDns($this->ws, $d), lplListe($this->ws, $d, 'non_liste', '-76 minutes')],
    };
    lplPauser($this->ws, $d);
    $boite = lplBoite($this->ws, $d);
    expect(lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $d])[0])->toBe(1)
        ->and(lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $boite])[0])->toBe(1)
        ->and(lplDomaineEnPause($this->ws, $d))->not->toBeNull()->and(lplBoiteEtat($boite)[0])->toBe('en_pause');
})->with(['dns_absent', 'dns_vieux', 'dns_futur', 'liste_absente', 'liste_vieille']);

test('boîte : cause disparue ⇒ active, sans motif, levée au journal sans adresse ; une boîte active n’a rien à lever', function (string $motif) {
    $b = lplBoite($this->ws, $this->domaine, $motif);
    [$code, $sortie] = lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $b]);
    expect($code)->toBe(0, $sortie)->and(lplBoiteEtat($b))->toBe(['active', null])->and(lplBoiteEtat($this->boite)[0])->toBe('en_pause');
    $j = lplJournal($this->ws, 'pause_boite_levee');
    expect($j)->toHaveCount(1)->and($j[0]->auteur)->toBe('testeur')->and(json_decode($j[0]->details, true))->toBe(['boite' => $b, 'motif' => LPL_MOTIF, 'pause_motif' => $motif]);
    expect(lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $b])[0])->toBe(1)->and(lplJournal($this->ws, 'pause_boite_levee'))->toHaveCount(1);
})->with(['auto_3x5xx_10min', 'refus_connexion_5xx', 'manuelle']);

test('boîte : refus définitifs ou connexion refusée dans les dix dernières minutes ⇒ refus ; plus anciens ⇒ levée', function (string $etat, int $n) {
    $poser = fn (string $age) => collect(range(1, $n))->each(fn () => DB::table('envoi_injections_smtp')->insert(['workspace_id' => $this->ws, 'boite_id' => $this->boite,
        'cle_idempotence' => 'k-' . Str::random(10), 'etat' => $etat, 'code_smtp' => 550, 'maj_le' => now()->modify($age)]));
    $poser('-20 minutes');
    $autre = lplBoite($this->ws, $this->domaine);
    expect(lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $this->boite])[0])->toBe(0);
    DB::table('envoi_boites')->where('id', $this->boite)->update(['etat' => 'en_pause', 'pause_motif' => 'auto_3x5xx_10min']);
    $poser('-2 minutes');
    [$code, $sortie] = lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $this->boite]);
    expect($code)->toBe(1)->and($sortie)->toContain('dix dernières minutes')->and(lplBoiteEtat($this->boite)[0])->toBe('en_pause')
        ->and(lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $autre])[0])->toBe(0); // la faute d'une boîte ne retient pas l'autre
})->with(['messages refusés' => ['echec', 3], 'connexion refusée' => ['reporte', 1]]);

test('boîte d’un domaine en pause : refus, lever d’abord le domaine', function () {
    lplPauser($this->ws, $this->domaine, DecisionFrein::DOMAINE_TEMOIN);
    [$code, $sortie] = lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $this->boite]);
    expect($code)->toBe(1)->and($sortie)->toContain('envoi:domaine-lever-pause')->and(lplBoiteEtat($this->boite)[0])->toBe('en_pause');
});

test('auteur et motif obligatoires, motif sans adresse : sinon rien n’est écrit', function (string $commande, array $options) {
    lplPauser($this->ws, $this->domaine);
    $cible = $commande === 'envoi:domaine-lever-pause' ? ['domaine' => $this->domaine] : ['boite' => $this->boite];
    expect(lplLancer($commande, $options + ['workspace' => $this->ws] + $cible)[0])->toBe(1)
        ->and(lplDomaineEnPause($this->ws, $this->domaine))->not->toBeNull()->and(lplBoiteEtat($this->boite)[0])->toBe('en_pause')
        ->and(lplJournal($this->ws, 'pause_domaine_levee'))->toBe([])->and(lplJournal($this->ws, 'pause_boite_levee'))->toBe([]);
})->with(['envoi:domaine-lever-pause', 'envoi:boite-lever-pause'])->with([
    'sans auteur' => [['--auteur' => ' ']], 'auteur trop long' => [['--auteur' => str_repeat('a', 101)]], 'sans motif' => [['--motif' => null]],
    'motif trop court' => [['--motif' => 'ok']], 'motif trop long' => [['--motif' => str_repeat('mot ', 126)]], 'adresse dans le motif' => [['--motif' => 'vu avec personne@client.example.test ce jour']],
]);

test('cloisonnement : ni la pause ni la boîte d’un autre espace ne se lèvent ; identifiants invalides refusés', function () {
    $b = lplEspace();
    lplPauser($this->ws, $this->domaine);
    expect(lplLancer('envoi:domaine-lever-pause', ['workspace' => $b, 'domaine' => $this->domaine])[0])->toBe(1)
        ->and(lplLancer('envoi:boite-lever-pause', ['workspace' => $b, 'boite' => $this->boite])[0])->toBe(1)
        ->and(lplLancer('envoi:domaine-lever-pause', ['workspace' => 'x', 'domaine' => $this->domaine])[0])->toBe(1)
        ->and(lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => 'x'])[0])->toBe(1)
        ->and(lplDomaineEnPause($this->ws, $this->domaine))->not->toBeNull()->and(lplBoiteEtat($this->boite)[0])->toBe('en_pause')
        ->and(lplJournal($b, 'pause_domaine_levee'))->toBe([]);
    // Seconde barrière : le filtre explicite tient aussi sans RLS (propriétaire).
    $cible = ['workspace' => $b, '--auteur' => 'testeur', '--motif' => LPL_MOTIF];
    Artisan::call('envoi:domaine-lever-pause', $cible + ['domaine' => $this->domaine]);
    expect(Artisan::output())->toContain('Aucune pause');
    Artisan::call('envoi:boite-lever-pause', $cible + ['boite' => $this->boite]);
    expect(Artisan::output())->toContain('Aucune pause');
});

test('les rebonds d’un AUTRE domaine ne retiennent pas la levée ; aucune levée n’est automatique', function () {
    $autre = lplDomaine($this->ws);
    lplPauser($this->ws, $this->domaine);
    lplPauser($this->ws, $autre);
    lplRebonds($this->ws, $autre, 3);
    expect(lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine])[0])->toBe(0)
        ->and(lplDomaineEnPause($this->ws, $autre))->toBe(DecisionFrein::DOMAINE_REBONDS)->and(lplBoiteEtat($this->boite)[0])->toBe('en_pause');
    $planifiees = (string) file_get_contents(base_path('routes/console.php')) . implode('', array_map(file_get_contents(...), glob(base_path('routes/console/*.php')) ?: []));
    expect($planifiees)->not->toContain('lever-pause');
    foreach (Route::getRoutes() as $r) {
        expect($r->uri())->not->toContain('lever-pause');
    }
});

test('ce qui bloque encore après la levée est dit : pause de liste noire conservée par le contrôle', function () {
    lplPauser($this->ws, $this->domaine);
    lplListe($this->ws, $this->domaine, 'non_liste', 'now', 'domaine', true); // plus listé, mais la pause de listage est reportée par le contrôle
    [$code, $sortie] = lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine]);
    expect($code)->toBe(0)->and($sortie)->toContain('liste noire')->toContain('RESTE BLOQUÉ');
});

test('la levée et sa trace sont UNE transaction : journal en échec ⇒ boîte toujours en pause', function () {
    DB::unprepared("CREATE FUNCTION test_refuse_levee_boite() RETURNS trigger AS \$f\$ BEGIN
        IF NEW.commande = 'pause_boite_levee' THEN RAISE EXCEPTION 'journal indisponible'; END IF; RETURN NEW; END; \$f\$ LANGUAGE plpgsql");
    DB::unprepared('CREATE TRIGGER test_refuse_levee_boite BEFORE INSERT ON envoi_journal_commandes FOR EACH ROW EXECUTE FUNCTION test_refuse_levee_boite()');
    $args = ['workspace' => $this->ws, 'boite' => $this->boite, '--auteur' => 'testeur', '--motif' => LPL_MOTIF];
    expect(fn () => Artisan::call('envoi:boite-lever-pause', $args))->toThrow(QueryException::class, 'journal indisponible')
        ->and(lplBoiteEtat($this->boite)[0])->toBe('en_pause');
});

test('course (deux connexions) : la levée d’un domaine attend une pause en train de se poser', function () {
    // Écrite sans `pauseDomaine`, qui garderait ici le verrou jusqu'à la fin du test.
    DB::table('envoi_journal_commandes')->insert(['workspace_id' => $this->ws, 'commande' => 'pause_domaine', 'auteur' => 'test', 'details' => json_encode(['domaine' => $this->domaine, 'motif' => 'm'])]);
    lplCause('dns', $this->ws, $this->domaine); // sans verrou PRÉALABLE, la commande répondrait « refusé » sans attendre
    $proprio = DB::connection('pgsql_owner');
    $proprio->beginTransaction();
    $proprio->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['pause_domaine:' . $this->ws . ':' . $this->domaine]);
    try {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => DB::transaction(fn () => Artisan::call('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine, '--auteur' => 'testeur', '--motif' => LPL_MOTIF])))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $proprio->rollBack();
        $proprio->disconnect();
    }
    expect(lplDomaineEnPause($this->ws, $this->domaine))->not->toBeNull();
});

test('course (deux connexions) : la levée d’une boîte attend la mise en pause en cours, AVANT de lire la cause', function () {
    $proprio = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $boite = (string) Str::uuid();
    $proprio->table('workspaces')->insert(['id' => $ws, 'name' => 'Lpl', 'slug' => 'zz-lpl-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $proprio->table('envoi_boites')->insert(['id' => $boite, 'workspace_id' => $ws, 'adresse' => 'b@' . $this->domaine, 'hote' => 'smtp.example.test', 'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'fictif', 'etat' => 'en_pause', 'pause_motif' => 'manuelle']);
    $proprio->beginTransaction();
    $proprio->table('envoi_boites')->where('id', $boite)->update(['pause_motif' => 'refus_connexion_5xx']);
    try {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        // Aucun contrôle n'existe pour cet espace : sans verrou, la commande répondrait « refusé » sans attendre.
        $erreurs = '';
        try {
            DB::transaction(fn () => Artisan::call('envoi:boite-lever-pause', ['workspace' => $ws, 'boite' => $boite, '--auteur' => 'testeur', '--motif' => LPL_MOTIF]));
        } catch (QueryException $e) { // la remise du contexte d'espace, sur transaction avortée, enveloppe l'erreur d'origine
            for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                $erreurs .= $x->getMessage();
            }
        }
        expect($erreurs)->toContain('lock timeout');
    } finally {
        $proprio->rollBack();
        $proprio->statement("SET session_replication_role = 'replica'"); // lignes jetables : triggers d'ajout seul coupés sur cette connexion
        $proprio->table('envoi_boites')->where('id', $boite)->delete();
        $proprio->table('workspaces')->where('id', $ws)->delete();
        $proprio->disconnect();
    }
});

test('mesure à jour ⇒ levée : événements lus récemment, rebonds de plus de 24 heures ; la mesure d’un serveur désactivé ne compte pas', function () {
    lplServeur($this->ws, true);
    DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv0', 'url_base' => 'https://zz.invalid', 'actif' => false, 'tirage_bloque_le' => now()]);
    lplRebondsIlYa($this->ws, $this->domaine, 5, '25 hours');
    lplPauser($this->ws, $this->domaine);
    [$code, $sortie] = lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine]);
    expect($code)->toBe(0, $sortie)->and(lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $this->boite])[0])->toBe(0);
});

/** Boîte du test avec accès IMAP, domaine en pause ; rend [relever, lever]. `$recepteur` : ce que fait un retour rattaché. */
function lplBoiteRelevee(object $t, LecteurBoiteMemoire $lecteur, ?Closure $recepteur = null): array
{
    app(DepotAccesImap::class)->poser($t->ws, $t->boite, 'imap.gmail.com', 'compte@releve.example.test', 'secret-fictif');
    lplPauser($t->ws, $t->domaine);
    $lecteur->definirUidValidity($t->boite, 1);
    $registre = new RegistreMessagesEnvoyesMemoire;
    $injection = (string) Str::uuid();
    DB::table('envoi_injections_locales')->insert(['workspace_id' => $t->ws, 'id_injection' => $injection, 'cle_idempotence' => 'cle-' . $injection, 'adaptateur' => 'kumo']);
    $registre->noter('envoi-1@zz.example.test', new MessageOrigine($injection, 'dest@client.example.test'));
    $releve = new ReleveImap($lecteur, $registre, new class($recepteur ?? fn () => null) implements RecepteurRetours
    {
        public function __construct(private readonly Closure $f) {}

        public function recevoir(string $workspaceId, RetourDetecte $retour): void
        {
            ($this->f)();
        }
    });

    return [
        function () use ($releve, $t): void {
            try {
                $releve->relever($t->ws, $t->boite);
            } catch (ReleveIncomplete) {
            }
        },
        fn (): array => lplLancer('envoi:domaine-lever-pause', ['workspace' => $t->ws, 'domaine' => $t->domaine]),
    ];
}

function lplMessage(int $uid, string $age = '-1 day'): MessageBrut
{
    return new MessageBrut($uid, "m{$uid}@client.example.test", 'envoi-1@zz.example.test', [], 'dest@client.example.test', now()->modify($age)->toDateTimeImmutable(), 'Re: bonjour', 'Merci.');
}

test('relève en retard de plus d’un lot : « retard en cours de lecture » tant que la boîte n’est pas lue jusqu’au bout ; domaine ET boîte', function () {
    $lecteur = new LecteurBoiteMemoire;
    foreach (range(1, ReleveImap::LIMITE_LOT + 6) as $uid) {
        $lecteur->deposer($this->boite, lplMessage($uid));
    }
    [$relever, $lever] = lplBoiteRelevee($this, $lecteur);
    expect($lever()[1])->toContain('n’a pas été relevée jusqu’au bout'); // jamais relevée

    $relever();
    expect((int) DB::table('envoi_curseurs_imap')->where('boite', $this->boite)->value('dernier_uid'))->toBe(ReleveImap::LIMITE_LOT);
    [$code, $sortie] = $lever();
    expect($code)->toBe(1)->and($sortie)->toContain('retard en cours de lecture sur la boîte')->toContain('envoi:releve-imap')
        ->and(lplLancer('envoi:boite-lever-pause', ['workspace' => $this->ws, 'boite' => $this->boite])[1])->toContain('retard en cours de lecture');

    $relever();
    [$code, $sortie] = $lever();
    expect($code)->toBe(0, $sortie);
});

test('un nouveau retard annule la preuve récente ; une preuve vieille de 46 minutes ne vaut plus', function () {
    $lecteur = new LecteurBoiteMemoire;
    [$relever, $lever] = lplBoiteRelevee($this, $lecteur);
    $relever();
    $trace = fn (string $age) => DB::insert(
        "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, cree_le) VALUES (?, ?, 'lecture', ?, clock_timestamp() - ?::interval)",
        [$this->ws, PreuveLecture::RELEVE, json_encode(['cle' => $this->boite, 'a_jour' => true]), $age],
    );
    $trace('46 minutes');
    expect($lever()[1])->toContain('n’a pas été relevée jusqu’au bout');
    $trace('1 minute');
    foreach (range(1, ReleveImap::LIMITE_LOT + 1) as $uid) {
        $lecteur->deposer($this->boite, lplMessage($uid));
    }
    $relever();
    expect($lever()[1])->toContain('retard en cours de lecture');
});

test('message qui échoue toujours : refus qui dit quoi faire, puis mis à l’écart au troisième essai, et la boîte ne bloque plus', function () {
    $lecteur = new LecteurBoiteMemoire;
    $lecteur->deposer($this->boite, lplMessage(1));
    [$relever, $lever] = lplBoiteRelevee($this, $lecteur, fn () => throw new RuntimeException('toujours en échec'));
    foreach (range(1, ReleveImap::MAX_TENTATIVES) as $essai) { // le dernier met à l'écart : il compte encore comme un échec
        $relever();
        [$code, $sortie] = $lever();
        expect($code)->toBe(1, "essai {$essai}")->and($sortie)->toContain('un message de la boîte')->toContain('relancer envoi:releve-imap')->toContain('le traiter à la main');
    }
    $relever();
    [$code, $sortie] = $lever();
    expect($code)->toBe(0, $sortie);
});

test('message tout juste arrivé (délai de grâce) : il ne retient pas la levée seul, mais oui s’il cache un message plus ancien', function () {
    $lecteur = new LecteurBoiteMemoire;
    $lecteur->deposer($this->boite, lplMessage(1, '-10 seconds'));
    [$relever, $lever] = lplBoiteRelevee($this, $lecteur);
    $lecteur->deposer($this->boite, lplMessage(2));
    $relever();
    expect($lever()[1])->toContain('retard en cours de lecture');
    $seul = new LecteurBoiteMemoire;
    $seul->definirUidValidity($this->boite, 1);
    $seul->deposer($this->boite, lplMessage(1, '-10 seconds'));
    (new ReleveImap($seul, new RegistreMessagesEnvoyesMemoire, new RecepteurRetoursCrm))->relever($this->ws, $this->boite);
    expect($lever()[0])->toBe(0);
});

test('preuve de lecture : réécrite au plus tous les quarts d’heure, aussitôt si l’état change ou si la dernière est datée du futur', function () {
    $n = fn (): int => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', PreuveLecture::EVENEMENTS)->count();
    $noter = fn (bool $aJour) => PreuveLecture::noter($this->ws, PreuveLecture::EVENEMENTS, 'srv1', $aJour);
    $etat = fn (): string => PreuveLecture::etat($this->ws, PreuveLecture::EVENEMENTS, 'srv1', 45);
    $noter(true);
    $noter(true);
    expect($n())->toBe(1)->and($etat())->toBe('a_jour');
    $noter(false);
    expect($n())->toBe(2)->and($etat())->toBe('en_retard');
    lplLu($this->ws, '16 minutes');
    $noter(true);
    expect($n())->toBe(4);
    lplLu($this->ws, '-1 hour');
    expect($etat())->toBe('inconnue');
    $noter(true);
    expect($n())->toBe(6)->and($etat())->toBe('a_jour')->and(PreuveLecture::etat($this->ws, PreuveLecture::EVENEMENTS, 'srv2', 45))->toBe('inconnue');
});

test('relève : un lot plein annule la preuve précédente AVANT d’être traité', function () {
    $lecteur = new LecteurBoiteMemoire;
    $etats = [];
    [$relever] = lplBoiteRelevee($this, $lecteur, function () use (&$etats): void {
        $etats[] = PreuveLecture::etat($this->ws, PreuveLecture::RELEVE, $this->boite, 45);
    });
    $relever(); // boîte vide : à jour
    foreach (range(1, ReleveImap::LIMITE_LOT + 1) as $uid) {
        $lecteur->deposer($this->boite, lplMessage($uid));
    }
    $relever();
    expect($etats)->toHaveCount(ReleveImap::LIMITE_LOT)->and(array_unique($etats))->toBe(['en_retard']);
    $relever();
    expect(PreuveLecture::etat($this->ws, PreuveLecture::RELEVE, $this->boite, 45))->toBe('a_jour');
    $lecteur->deposer($this->boite, lplMessage(ReleveImap::LIMITE_LOT + 2));
    $relever(); // lot partiel : rien n'est écrit d'avance
    expect(end($etats))->toBe('a_jour');
});

test('message daté du futur : la levée est refusée en le nommant, seul ou devant un message plus ancien ; sa date passée, la boîte est à jour', function (bool $seul) {
    $lecteur = new LecteurBoiteMemoire;
    $lecteur->deposer($this->boite, lplMessage(1, '+5 hours'));
    $seul || $lecteur->deposer($this->boite, lplMessage(2));
    [$relever, $lever] = lplBoiteRelevee($this, $lecteur);
    $relever();
    [$code, $sortie] = $lever();
    expect($code)->toBe(1)->and($sortie)->toContain('daté du futur')->toContain($this->boite)->not->toContain('chaque minute')
        ->and(DB::table('envoi_evenements')->where('boite', $this->boite)->count())->toBe(0);

    $this->travel(6)->hours();
    lplDns($this->ws, $this->domaine);
    lplListe($this->ws, $this->domaine);
    $relever();
    expect(PreuveLecture::etat($this->ws, PreuveLecture::RELEVE, $this->boite, 45))->toBe('a_jour')
        ->and(DB::table('envoi_evenements')->where('boite', $this->boite)->count())->toBe($seul ? 1 : 2);
    [$code, $sortie] = $lever();
    expect($code)->toBe(0, $sortie);
})->with(['seul' => [true], 'devant un plus ancien' => [false]]);

test('horloge du serveur de messagerie en avance de deux minutes : un message récent ordinaire, la levée n’est pas retenue', function () {
    $lecteur = new LecteurBoiteMemoire;
    $lecteur->deposer($this->boite, lplMessage(1, '+2 minutes'));
    [$relever, $lever] = lplBoiteRelevee($this, $lecteur);
    $relever();
    expect($lever()[0])->toBe(0);
});

test('plusieurs boîtes sur le domaine : une seule en retard suffit à refuser, et c’est elle qui est nommée', function () {
    $boites = [$this->boite, lplBoite($this->ws, $this->domaine), lplBoite($this->ws, $this->domaine)];
    sort($boites);
    foreach ($boites as $b) {
        app(DepotAccesImap::class)->poser($this->ws, $b, 'imap.gmail.com', 'compte@releve.example.test', 'secret-fictif');
        PreuveLecture::noter($this->ws, PreuveLecture::RELEVE, $b, true);
    }
    lplPauser($this->ws, $this->domaine);
    PreuveLecture::noter($this->ws, PreuveLecture::RELEVE, $boites[2], false); // la dernière lue : les deux premières sont à jour
    [$code, $sortie] = lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine]);
    expect($code)->toBe(1)->and($sortie)->toContain($boites[2])->not->toContain($boites[0])->not->toContain($boites[1]);
    PreuveLecture::noter($this->ws, PreuveLecture::RELEVE, $boites[2], true);
    expect(lplLancer('envoi:domaine-lever-pause', ['workspace' => $this->ws, 'domaine' => $this->domaine])[0])->toBe(0);
});

test('message daté du futur derrière un lot plein : l\'état ne change pas à chaque passage, le journal ne gonfle pas', function () {
    $lecteur = new LecteurBoiteMemoire;
    $lecteur->deposer($this->boite, lplMessage(1, '+5 hours'));
    foreach (range(2, ReleveImap::LIMITE_LOT + 1) as $uid) {
        $lecteur->deposer($this->boite, lplMessage($uid));
    }
    [$relever, $lever] = lplBoiteRelevee($this, $lecteur);
    $lignes = fn (): int => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', PreuveLecture::RELEVE)->count();
    PreuveLecture::noter($this->ws, PreuveLecture::RELEVE, $this->boite, true);
    foreach (range(1, 4) as $passage) {
        $relever();
        expect($lignes())->toBe(2, "passage {$passage}")->and(PreuveLecture::etat($this->ws, PreuveLecture::RELEVE, $this->boite, 45))->toBe('futur');
    }
    expect($lever()[1])->toContain('daté du futur');
});

test('preuve de lecture : passer de « en retard » à « futur », et l\'inverse, s\'écrit aussitôt', function () {
    foreach ([[false, 'en_retard'], [true, 'futur'], [false, 'en_retard']] as $n => [$futur, $etat]) {
        PreuveLecture::noter($this->ws, PreuveLecture::RELEVE, $this->boite, false, $futur);
        expect(PreuveLecture::etat($this->ws, PreuveLecture::RELEVE, $this->boite, 45))->toBe($etat)
            ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', PreuveLecture::RELEVE)->count())->toBe($n + 1);
    }
});
