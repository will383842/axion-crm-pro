<?php

use App\Console\Commands\EnvoiTemoinsReleve;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\ArretParEntreprise;
use App\Envoi\Desinscription\ArretParEntrepriseAbsent;
use App\Envoi\Desinscription\RetraitEnvoisEnFile;
use App\Envoi\Desinscription\RetraitEnvoisEnFileAbsent;
use App\Envoi\FeuVert\CatalogueManuels;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\FeuVert\PointFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\HotesTemoins;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

/** R07 : points automatiques dont la source n'existe pas encore (toujours faux). X5 : les freins ont une source structurelle ; X5-B : la séparation lit l'inventaire des IP (voir FeuVertSeparationIpTest). */
const FV_AUTO_SANS_SOURCE = [];
function espaceFeuVert(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Test', 'slug' => 'fv-' . substr($id, 0, 8), 'settings' => json_encode(['produits' => ['envoi' => 'actif']]), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** Pose tous les verrous automatiques au vert (réglages de test, aucune valeur réelle). */
function toutVert(string $ws): void
{
    config([
        'envoi.cle_desinscription' => str_repeat('a', 40),
        'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.exemple.test', 'api' => 'https://api.exemple.test'],
        'envoi.releve_actif' => true,
        'envoi.sante.actif' => true,
        // X5 : signaux structurels des deux freins (détail : FeuVertFreinsSignauxTest).
        'envoi.temoins_releve_actif' => true,
        'envoi.cle_empreinte' => 'cle-de-test-seulement',
    ]);
    $planning = new Schedule;
    $planning->command('envoi:evaluer-freins')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
    $planning->command(EnvoiTemoinsReleve::SIGNATURE_PLANIFIEE)->everyFifteenMinutes();
    app()->instance(Schedule::class, $planning);
    DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'evaluation_freins', 'auteur' => 'freins', 'details' => '{}', 'jour' => JourEnvoi::de()->format('Y-m-d')]);
    foreach (array_keys(HotesTemoins::LISTE) as $i => $f) {
        app(DepotAccesTemoins::class)->poser($ws, $f, 'temoin' . $i . '@exemple.test', 'mot-de-passe-de-test-' . $i);
    }
    app()->instance(RetraitEnvoisEnFile::class, Mockery::mock(RetraitEnvoisEnFile::class));
    DB::table('envoi_drapeaux')->updateOrInsert(['workspace_id' => $ws], ['mode_temoins' => true, 'feu_vert_signature' => null]);
    WorkspaceContext::run($ws, function () use ($ws) {
        // K17-FV (v5) : un essai à blanc réussi de moins de 7 jours (point auto.essai_a_blanc_recent).
        DB::table('envoi_essais_blanc')->insert(['workspace_id' => $ws, 'auteur' => 'test', 'debut' => now()->subHour(), 'fin' => now()->subMinutes(30), 'reussi' => true, 'etapes' => '[]']);
        // X5-B : un domaine de prospection relié à son IP (inventaire envoi_ips ; IP de documentation RFC 5737).
        $ip = (string) Str::uuid();
        DB::table('envoi_ips')->insert(['id' => $ip, 'workspace_id' => $ws, 'ref' => '192.0.2.10', 'flux' => 'prospection', 'auteur' => 'test']);
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'a.exemple.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
        DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => 'a.exemple.test', 'controle_le' => now(), 'pret' => true, 'pause' => false]);
        DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => 'domaine', 'ressource' => 'a.exemple.test', 'statut' => 'non_liste', 'zone' => 'z.test', 'pause' => false]);
        foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $i => $f) {
            DB::table('envoi_temoins')->insert(['workspace_id' => $ws, 'empreinte' => str_repeat(dechex($i + 1), 64), 'fournisseur' => $f]);
            // F15 : 3 jours verts chez chaque fournisseur (point auto.temoins_3_jours).
            foreach ([0, 1, 2] as $recul) {
                DB::table('envoi_temoins_journees')->insert(['workspace_id' => $ws, 'jour' => JourEnvoi::de()->modify("-{$recul} days")->format('Y-m-d'), 'fournisseur' => $f, 'reception' => 'inbox', 'auth_alignee' => true, 'bouton_vu' => true, 'post_effectif' => true, 'auteur' => 'test']);
            }
        }
    });
    AccordFeuVert::lierEtProuver($ws);
}

/** Test seulement : fabrique un état en court-circuitant les déclencheurs (la garde elle-même n'est pas modifiée). */
function sansDeclencheur(Closure $f): void
{
    DB::statement("SET session_replication_role = 'replica'");
    try {
        $f();
    } finally {
        DB::statement("SET session_replication_role = 'origin'");
    }
}

function point(string $ws, string $code): PointFeuVert
{
    foreach (app(ListeFeuVert::class)->points($ws) as $p) {
        if ($p->code === $code) {
            return $p;
        }
    }
    throw new RuntimeException($code);
}

test('chaque verrou faux rend son point non fait', function (string $code, Closure $casse) {
    $ws = espaceFeuVert();
    toutVert($ws);
    $casse($ws);
    expect(point($ws, $code)->fait)->toBeFalse()->and(point($ws, $code)->detail)->not->toBe('');
})->with([
    'envoi réel' => ['auto.reel_actif_faux', fn () => config(['envoi.reel_actif' => true])],
    'mode témoins' => ['auto.mode_temoins_vrai', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->update(['mode_temoins' => false]))],
    'signature présente' => ['auto.signature_absente', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->update(['feu_vert_signature' => 'x']))],
    'arrêt entreprise absent' => ['auto.arret_entreprise', fn () => app()->bind(ArretParEntreprise::class, ArretParEntrepriseAbsent::class)],
    'retrait file absent' => ['auto.retrait_file', fn () => app()->bind(RetraitEnvoisEnFile::class, RetraitEnvoisEnFileAbsent::class)],
    'clé trop courte' => ['auto.cle_desinscription', fn () => config(['envoi.cle_desinscription' => 'courte'])],
    'hôte manquant' => ['auto.hotes_desinscription', fn () => config(['envoi.desinscription_hotes' => ['app' => '', 'api' => '']])],
    'relève éteinte' => ['auto.releve_imap', fn () => config(['envoi.releve_actif' => false])],
    'domaine pas prêt' => ['auto.domaines_prets', fn ($ws) => DB::table('envoi_controles_dns')->where('workspace_id', $ws)->update(['pret' => false])],
    'domaine listé' => ['auto.listes_noires', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_controles_listes')->where('workspace_id', $ws)->update(['statut' => 'liste']))],
    'clé de 31 caractères' => ['auto.cle_desinscription', fn () => config(['envoi.cle_desinscription' => str_repeat('a', 31)])],
    'domaine en pause' => ['auto.domaines_prets', fn ($ws) => DB::table('envoi_controles_dns')->where('workspace_id', $ws)->update(['pause' => true])],
    'liste noire en pause' => ['auto.listes_noires', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_controles_listes')->where('workspace_id', $ws)->update(['pause' => true]))],
    'drapeaux absents (mode témoins)' => ['auto.mode_temoins_vrai', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->delete())],
    'drapeaux absents (signature)' => ['auto.signature_absente', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->delete())],
    'un fournisseur sans témoin' => ['auto.temoins_fournisseurs', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', 'orange')->delete())],
    'clé de 29 caractères + 3 espaces de bord' => ['auto.cle_desinscription', fn () => config(['envoi.cle_desinscription' => '  ' . str_repeat('a', 29) . ' '])],
    'hôte inconnu' => ['auto.hotes_desinscription', fn () => config(['envoi.desinscription_hote' => 'apii'])],
    'adresse égale à un espace' => ['auto.hotes_desinscription', fn () => config(['envoi.desinscription_hotes' => ['app' => ' ', 'api' => 'https://api.exemple.test']])],
    'adresse avec chemin' => ['auto.hotes_desinscription', fn () => config(['envoi.desinscription_hotes' => ['app' => 'https://app.exemple.test/chemin', 'api' => 'https://api.exemple.test']])],
    'une seule adresse vide (api)' => ['auto.hotes_desinscription', fn () => config(['envoi.desinscription_hotes' => ['app' => 'https://app.exemple.test', 'api' => '']])],
    'une seule adresse vide (app)' => ['auto.hotes_desinscription', fn () => config(['envoi.desinscription_hotes' => ['app' => '', 'api' => 'https://api.exemple.test']])],
    'http en production' => ['auto.hotes_desinscription', function () {
        app()->detectEnvironment(fn () => 'production');
        config(['envoi.desinscription_hotes' => ['app' => 'http://app.exemple.test', 'api' => 'https://api.exemple.test']]);
    }],
    'liste noire non fiable' => ['auto.listes_noires', fn ($ws) => sansDeclencheur(fn () => DB::table('envoi_controles_listes')->where('workspace_id', $ws)->update(['statut' => 'non_fiable']))],
    'supervision éteinte' => ['auto.supervision_k15', fn () => config(['envoi.sante.actif' => false])],
]);

test('tout vert : tous les points automatiques sont faits, clé de 32 caractères acceptée', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    config(['envoi.cle_desinscription' => str_repeat('a', 32)]);
    foreach (app(ListeFeuVert::class)->points($ws) as $p) {
        // R07 : ces points n'ont pas encore de source (R16, IP) : FAUX par construction, jamais « vrai par défaut ».
        if ($p->automatique && ! in_array($p->code, FV_AUTO_SANS_SOURCE, true)) {
            expect($p->fait)->toBeTrue($p->code);
            expect($p->manuel)->toBeFalse()->and($p->bloquant)->toBeFalse();
        }
    }
});

test('les détails et sources ne révèlent aucune valeur secrète', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    $cle = (string) config('envoi.cle_desinscription');
    foreach (app(ListeFeuVert::class)->points($ws) as $p) {
        expect($p->detail . $p->source)->not->toContain($cle)->not->toContain('exemple.test');
    }
});

test('catalogue versionné unique : codes uniques, préfixe obligatoire, 64 caractères au plus, 29 manuels', function () {
    $codes = CatalogueManuels::codes();
    expect(CatalogueManuels::VERSION)->toBeInt()->and(array_unique($codes))->toHaveCount(count($codes));
    foreach ($codes as $c) {
        expect(mb_strlen($c))->toBeLessThanOrEqual(64)->and(str_starts_with($c, 'auto.') || str_starts_with($c, 'manuel.'))->toBeTrue($c);
        expect(CatalogueManuels::GROUPES)->toContain(CatalogueManuels::POINTS[$c]['groupe']);
    }
    $manuels = CatalogueManuels::codesManuels();
    expect($manuels)->toHaveCount(29)->and($manuels[0])->toBe('manuel.port25')->and($manuels)->not->toContain('manuel.inscriptions')->not->toContain('m8_13_inscriptions');
    expect(count($manuels))->toBe(29)->and(count($codes) - 29)->toBe(20);
    foreach ($codes as $c) {
        if (str_starts_with($c, 'auto.')) {
            expect(fn () => app(DepotPreuves::class)->ajouter(espaceFeuVert(), $c, 'Preuve de test, réf. exemple-01', 'auteur'))->toThrow(InvalidArgumentException::class);
        }
    }
});

test('chaque point expose groupe, nature, état et source ; un manuel qui exige le vrai serveur attend K17', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    app(DepotPreuves::class)->ajouter($ws, 'manuel.port25', 'Preuve de test, réf. exemple-01', 'auteur');
    app(DepotPreuves::class)->ajouter($ws, 'manuel.capacite_reponses', 'Preuve de test, réf. exemple-01', 'auteur');
    $liste = app(ListeFeuVert::class)->points($ws);
    expect($liste)->toHaveCount(49);
    foreach ($liste as $p) {
        expect(CatalogueManuels::GROUPES)->toContain($p->groupe);
        expect($p->nature)->toBe($p->automatique ? 'auto' : 'manuel')->and(str_starts_with($p->code, $p->nature . '.'))->toBeTrue()->and($p->source)->not->toBe('');
        expect($p->etat)->toBeIn(['fait', 'a_faire', 'attend_serveur_reel']);
        if ($p->automatique) {
            expect($p->etat)->toBe($p->fait ? 'fait' : 'a_faire');
        }
    }
    expect(point($ws, 'manuel.port25'))->fait->toBeFalse()->bloquant->toBeTrue()->etat->toBe('attend_serveur_reel')->source->toBe('26§8.1')->preuve->not->toBeNull();
    expect(point($ws, 'manuel.ptr_fcrdns'))->fait->toBeFalse()->etat->toBe('attend_serveur_reel');
    expect(point($ws, 'manuel.capacite_reponses'))->fait->toBeTrue()->etat->toBe('fait');
    expect(point($ws, 'manuel.homme_mort')->libelle)->not->toBe('')->and(point($ws, 'manuel.signal_spam')->libelle)->toContain('Signal Spam');
});

test('une ligne AUTOMATIQUE insérée directement (fait = true) ne rend jamais le point fait', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    config(['envoi.reel_actif' => true]);
    WorkspaceContext::run($ws, fn () => DB::table('envoi_feu_vert_preuves')->insert(['workspace_id' => $ws, 'code' => 'auto.reel_actif_faux', 'preuve' => 'forcé', 'auteur' => 'x', 'fait' => true]));
    expect(point($ws, 'auto.reel_actif_faux')->fait)->toBeFalse();
});

test('par défaut (réglages non posés), l’envoi réel est éteint et le point est fait', function () {
    $ws = espaceFeuVert();
    expect(config('envoi.reel_actif'))->toBeFalse()->and(point($ws, 'auto.reel_actif_faux')->fait)->toBeTrue();
});

test('un point automatique n’accepte jamais de preuve', function () {
    $ws = espaceFeuVert();
    expect(fn () => app(DepotPreuves::class)->ajouter($ws, 'auto.reel_actif_faux', 'Preuve de test, réf. exemple-01', 'auteur'))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(DepotPreuves::class)->ajouter($ws, 'code_inconnu', 'Preuve de test, réf. exemple-01', 'auteur'))->toThrow(InvalidArgumentException::class);
});

test('preuve manuelle : acceptée, rend le point fait, reste manuel', function () {
    $ws = espaceFeuVert();
    $code = ListeFeuVert::PREMIER;
    app(DepotPreuves::class)->ajouter($ws, $code, str_repeat('a', 500), 'responsable');
    $p = point($ws, $code);
    // Point qui exige le vrai serveur : la preuve reste affichée mais le point n'est PAS fait.
    expect($p->fait)->toBeFalse()->and($p->bloquant)->toBeTrue()->and($p->etat)->toBe('attend_serveur_reel')
        ->and($p->automatique)->toBeFalse()->and($p->preuve)->toBe(str_repeat('a', 500));
});

test('preuve manuelle d’un point sans serveur réel : le point est fait (fait = etat fait)', function () {
    $ws = espaceFeuVert();
    app(DepotPreuves::class)->ajouter($ws, 'manuel.capacite_reponses', 'Capacité chiffrée : 20 réponses par jour', 'responsable');
    $p = point($ws, 'manuel.capacite_reponses');
    expect($p->fait)->toBeTrue()->and($p->bloquant)->toBeFalse()->and($p->etat)->toBe('fait');
});

test('règle d’architecte : pour tout point, fait === (etat === fait) et bloquant === ! fait, preuve ou non', function () {
    $ws = espaceFeuVert();
    foreach (CatalogueManuels::codesManuels() as $code) {
        app(DepotPreuves::class)->ajouter($ws, $code, 'Preuve de test, réf. exemple-01', 'responsable');
    }
    foreach (app(ListeFeuVert::class)->points($ws) as $p) {
        expect($p->fait)->toBe($p->etat === 'fait', $p->code)->and($p->bloquant)->toBe(! $p->fait, $p->code);
        if ($p->etat === 'attend_serveur_reel') {
            expect($p->fait)->toBeFalse($p->code)->and($p->preuve)->not->toBeNull($p->code);
        }
    }
});

test('preuve refusée : vide, > 500 caractères, adresse e-mail', function (string $texte) {
    $ws = espaceFeuVert();
    expect(fn () => app(DepotPreuves::class)->ajouter($ws, ListeFeuVert::PREMIER, $texte, 'auteur'))->toThrow(InvalidArgumentException::class);
})->with(['vide' => [''], 'blancs' => ['   '], 'trop longue' => [str_repeat('a', 501)], 'e-mail' => ['voir jean.dupont@exemple.test ok'], 'arobase pleine largeur' => ["voir jean.dupont\u{FF20}exemple.test"], 'caractère de contrôle au milieu' => ["avant\0après"], 'espace insécable seule' => ["\u{00A0}"], 'séparateurs Unicode seuls' => ["\u{2003}\u{202F}\u{3000}"]]);

test('auteur refusé : adresse e-mail, espace insécable seule, trop long', function (string $auteur) {
    $ws = espaceFeuVert();
    expect(fn () => app(DepotPreuves::class)->ajouter($ws, ListeFeuVert::PREMIER, 'Preuve de test, réf. exemple-01', $auteur))->toThrow(InvalidArgumentException::class);
})->with(['e-mail' => ['jean@exemple.test'], 'arobase pleine largeur' => ["jean\u{FF20}exemple.test"], 'contrôle au milieu' => ["jean\0dupont"], 'insécable' => ["\u{00A0}"], 'trop long' => [str_repeat('a', 101)]]);

test('auteur de 100 caractères accepté', function () {
    $ws = espaceFeuVert();
    app(DepotPreuves::class)->ajouter($ws, ListeFeuVert::PREMIER, 'Preuve de test, réf. exemple-01', str_repeat('a', 100));
    expect(point($ws, ListeFeuVert::PREMIER)->preuvePar)->toBe(str_repeat('a', 100));
});

test('cycle fait / défait / refait : la dernière ligne par code fait foi, rien n’est effacé', function () {
    $ws = espaceFeuVert();
    $code = ListeFeuVert::PREMIER;
    $d = app(DepotPreuves::class);
    $d->ajouter($ws, $code, 'Première preuve de test', 'responsable');
    expect(point($ws, $code)->fait)->toBeFalse()->and(point($ws, $code)->preuve)->toBe('Première preuve de test');
    expect(point($ws, $code)->detail)->toContain('revalider avec le vrai serveur');
    $d->defaire($ws, $code, 'Première preuve périmée', 'responsable');
    $p = point($ws, $code);
    expect($p->fait)->toBeFalse()->and($p->bloquant)->toBeTrue()->and($p->preuve)->toBeNull();
    $d->ajouter($ws, $code, 'Seconde preuve de test', 'responsable');
    expect(point($ws, $code)->fait)->toBeFalse()->and(point($ws, $code)->preuve)->toBe('Seconde preuve de test');
    expect(DB::table('envoi_feu_vert_preuves')->where('workspace_id', $ws)->where('code', $code)->count())->toBe(3);
});

test('défaire un point automatique ou inconnu est refusé', function () {
    $ws = espaceFeuVert();
    expect(fn () => app(DepotPreuves::class)->defaire($ws, 'auto.reel_actif_faux', 'Motif de test suffisant', 'auteur'))->toThrow(InvalidArgumentException::class);
});

test('défaire un point qui n’a jamais été fait est refusé', function () {
    $ws = espaceFeuVert();
    expect(fn () => app(DepotPreuves::class)->defaire($ws, ListeFeuVert::PREMIER, 'Motif de test suffisant', 'auteur'))->toThrow(InvalidArgumentException::class);
    expect(DB::table('envoi_feu_vert_preuves')->where('workspace_id', $ws)->count())->toBe(0);
});

test('envoi_drapeaux absent : les points qui en dépendent restent non faits', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    sansDeclencheur(fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->delete());
    expect(point($ws, 'auto.mode_temoins_vrai')->fait)->toBeFalse()->and(point($ws, 'auto.signature_absente')->fait)->toBeFalse();
});

test('table de preuves : UPDATE, DELETE et TRUNCATE refusés par le déclencheur', function () {
    $ws = espaceFeuVert();
    app(DepotPreuves::class)->ajouter($ws, ListeFeuVert::PREMIER, 'Preuve de test, réf. exemple-01', 'auteur');
    WorkspaceContext::run($ws, function () {
        expect(fn () => DB::transaction(fn () => DB::table('envoi_feu_vert_preuves')->update(['auteur' => 'z'])))->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('envoi_feu_vert_preuves')->delete()))->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::statement('TRUNCATE TABLE envoi_feu_vert_preuves')))->toThrow(QueryException::class);
    });
});

test('isolement entre espaces', function () {
    $a = espaceFeuVert();
    $b = espaceFeuVert();
    $code = ListeFeuVert::PREMIER;
    app(DepotPreuves::class)->ajouter($a, $code, 'Preuve du premier espace', 'auteur');
    expect(point($a, $code)->preuve)->toBe('Preuve du premier espace')->and(point($b, $code)->preuve)->toBeNull();
    expect(app(DepotPreuves::class)->dernieres($b))->toBe([])->and(app(DepotPreuves::class)->dernieres($a))->toHaveCount(1);
});

test('la liste ne signe jamais et n’écrit jamais envoi_drapeaux', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    $avant = DB::table('envoi_drapeaux')->where('workspace_id', $ws)->first();
    app(ListeFeuVert::class)->points($ws);
    app(DepotPreuves::class)->ajouter($ws, ListeFeuVert::PREMIER, 'Preuve de test, réf. exemple-01', 'auteur');
    expect(DB::table('envoi_drapeaux')->where('workspace_id', $ws)->first())->toEqual($avant);
    expect(config('envoi.reel_actif'))->toBeFalse();
});

const FV_CODES_R07 = [
    'A4' => ['auto.frein_temoins_branche', 'auto.frein_reponses_baisse', 'manuel.seuils_a4_banc'],
    'A5' => ['manuel.desinscription_get_sans_effet'],
    'A6' => ['manuel.anti_doublon_redemarrage'],
    'A7' => ['manuel.runbook_serveur_perdu', 'manuel.dkim_secours_publie'],
    'A8' => ['manuel.rattrapage_oppositions'],
    'A9' => ['manuel.message_compose_conforme'],
    'A11' => ['manuel.postmaster_google', 'manuel.snds_jmrp', 'manuel.orange_cfl', 'manuel.signal_spam'],
    'A12' => ['auto.separation_lettre_prospection'],
];

test('R07 : chaque case A4 à A12 est présente une seule fois, source « 30 Ax », codes stables', function () {
    $ws = espaceFeuVert();
    $codes = array_map(fn ($p) => $p->code, app(ListeFeuVert::class)->points($ws));
    foreach (FV_CODES_R07 as $case => $liste) {
        foreach ($liste as $code) {
            expect(array_count_values($codes)[$code] ?? 0)->toBe(1, $code);
            expect(point($ws, $code)->source)->toBe('30 ' . $case);
        }
    }
});

test('R07 : les points automatiques sans source sont FAUX, même avec tout au vert', function () {
    expect(FV_AUTO_SANS_SOURCE)->toBe([]);
    $ws = espaceFeuVert();
    toutVert($ws);
    foreach (FV_AUTO_SANS_SOURCE as $code) {
        expect(point($ws, $code))->fait->toBeFalse()->bloquant->toBeTrue()->etat->toBe('a_faire');
    }
});

test('R07 : un point auto.* refuse toute preuve', function (string $code) {
    expect(fn () => app(DepotPreuves::class)->ajouter(espaceFeuVert(), $code, 'Preuve de test, réf. exemple-01', 'auteur'))->toThrow(InvalidArgumentException::class);
})->with(['auto.separation_lettre_prospection']);

test('R07 : A11 éclaté : quatre inscriptions bloquantes (Signal Spam aussi, par prudence) ; l’ancien point disparaît', function () {
    $ws = espaceFeuVert();
    foreach (['manuel.postmaster_google', 'manuel.snds_jmrp', 'manuel.orange_cfl', 'manuel.signal_spam'] as $c) {
        expect(point($ws, $c)->bloquant)->toBeTrue($c);
    }
    expect(CatalogueManuels::codes())->not->toContain('manuel.inscriptions');
});

test('R07 : les points manuels sans serveur réel se valident par preuve, ceux qui l’exigent attendent K17', function () {
    $ws = espaceFeuVert();
    app(DepotPreuves::class)->ajouter($ws, 'manuel.anti_doublon_redemarrage', 'Scénario S21 vert, passage CI réf. exemple-21', 'auteur');
    app(DepotPreuves::class)->ajouter($ws, 'manuel.dkim_secours_publie', 'Sélecteur de secours publié, réf. exemple-07', 'auteur');
    expect(point($ws, 'manuel.anti_doublon_redemarrage'))->fait->toBeTrue();
    expect(point($ws, 'manuel.dkim_secours_publie'))->fait->toBeFalse()->etat->toBe('attend_serveur_reel');
});

test('R07 : le nombre de bloquants et les drapeaux ne bougent que comme attendu', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    $avant = DB::table('envoi_drapeaux')->where('workspace_id', $ws)->first();
    $points = app(ListeFeuVert::class)->points($ws);
    $bloquants = count(array_filter($points, fn ($p) => $p->bloquant));
    // 48 points : 19 auto verts (toutVert pose l'essai à blanc, les signaux des deux freins et, X5-B, l'IP du domaine), aucun auto sans source, 29 manuels non faits.
    expect($bloquants)->toBe(29);
    expect(DB::table('envoi_drapeaux')->where('workspace_id', $ws)->first())->toEqual($avant);
});

test('R07 : envoi_domaines.flux accepte NULL, prospection, lettre et refuse le reste', function () {
    $ws = espaceFeuVert();
    $ajouter = fn (string $nom, ?string $flux) => WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => $flux]));
    $ajouter('a.exemple.test', null);
    $ajouter('b.exemple.test', 'prospection');
    $ajouter('c.exemple.test', 'lettre');
    expect(fn () => $ajouter('d.exemple.test', 'autre'))->toThrow(QueryException::class);
});

test('R07 : A12 reste à faire tant qu’un domaine a flux NULL, et tant que la séparation des IP n’est pas lisible', function () {
    $ws = espaceFeuVert();
    toutVert($ws);
    WorkspaceContext::run($ws, function () use ($ws) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'p.exemple.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'l.exemple.test', 'achete_le' => '2026-01-01', 'flux' => null]);
    });
    // Un domaine bon continue seul : c'est le domaine sans flux qui est arrêté.
    expect(point($ws, 'auto.separation_lettre_prospection')->fait)->toBeTrue()
        ->and(app(ListeFeuVert::class)->motifsDuDomaine($ws, 'l.exemple.test'))->toContain('sans_flux')
        ->and(app(ListeFeuVert::class)->motifsDuDomaine($ws, 'a.exemple.test'))->toBe([]);
    // Plus aucun domaine bon : le point entier redevient rouge.
    WorkspaceContext::run($ws, fn () => DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => 'a.exemple.test', 'controle_le' => now(), 'pret' => false, 'pause' => false]));
    expect(point($ws, 'auto.separation_lettre_prospection'))->fait->toBeFalse()->detail->toContain('flux');
    WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('nom', 'l.exemple.test')->update(['flux' => 'lettre']));
    // Les deux flux sont étiquetés, mais le domaine lettre n'a pas d'IP reliée : toujours faux (voir FeuVertSeparationIpTest).
    expect(point($ws, 'auto.separation_lettre_prospection')->fait)->toBeFalse();
});

test('le détail de chaque point ne montre aucun code interne', function () {
    $ws = espaceFeuVert();
    toutVert($ws);

    $details = array_map(static fn (PointFeuVert $p): string => $p->detail, app(ListeFeuVert::class)->points($ws));

    expect(array_values(preg_grep('/\bK\d{1,2}\b|\bS\d{2}\b|RFC ?\d|ENVOI_|palier \d/iu', $details)))->toBe([]);
});
