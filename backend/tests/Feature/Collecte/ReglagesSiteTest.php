<?php

use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\ReglagesSite;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-40 — réglages PAR SITE sur collecte_sites (V1-35). Données inventées (exemple.test).
 * Les écritures sont rejouées sous le rôle applicatif (RLS) ET sous le propriétaire.
 */
uses(TestCase::class, RefreshDatabase::class);

afterEach(function () {
    WorkspaceContext::clear();
    config(['collecte.sites_reel_enabled' => false]);
});

function rsEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Rs', 'slug' => 'rs-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function rsSite(string $ws): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $ws, 'domaine' => 'site-' . Str::lower(Str::random(8)) . '.exemple.test']);

    return $id;
}

/** Utilisateur inventé, membre de l'espace avec le rôle donné (owner, admin, operator, viewer). */
function rsUser(string $ws, string $role = 'owner'): string
{
    $id = (string) Str::uuid();
    DB::table('users')->insert(['id' => $id, 'email' => 'u-' . substr($id, 0, 8) . '@exemple.test', 'name' => 'Utilisateur test']);
    DB::table('user_workspaces')->insert(['user_id' => $id, 'workspace_id' => $ws, 'role_slug' => $role]);

    return $id;
}

/** Exécute $f sous le rôle applicatif (mode `app`) ou propriétaire, dans une transaction validée. */
function rsSous(string $mode, string $ws, Closure $f): mixed
{
    return DB::transaction(function () use ($mode, $ws, $f) {
        if ($mode === 'app') {
            WorkspaceContext::set($ws);
            DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        }

        try {
            return $f();
        } finally {
            WorkspaceContext::clear();
            // RefreshDatabase garde tout dans une transaction : SET LOCAL ROLE survivrait au point de sauvegarde.
            DB::statement('RESET ROLE');
        }
    });
}

test('1 un site neuf respecte robots.txt par défaut, sans clic', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $r = (new ReglagesSite)->lire($ws, $site);

    expect($r['respect_robots'])->toBeTrue()
        ->and($r['clic_autorise'])->toBeFalse()
        ->and($r['jours'])->toBe([1, 2, 3, 4, 5])
        ->and(ReglagesSite::DEFAUTS['respect_robots'])->toBeTrue();
    foreach (ReglagesSite::DEFAUTS as $champ => $valeur) {
        expect($r[$champ])->toBe($valeur, $champ);
    }
});

test('2 un changement écrit le réglage ET une ligne audit_logs avec avant/après', function (string $mode) {
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws);
    $avantAudit = DB::table('audit_logs')->count();

    $res = rsSous($mode, $ws, fn () => (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false, 'delai_ms' => 5000, 'jours' => [6, 1]], $u));

    expect($res['statut'])->toBe('modifie')
        ->and($res['avant'])->toBe(['respect_robots' => true, 'delai_ms' => 3000, 'jours' => [1, 2, 3, 4, 5]])
        ->and($res['apres'])->toBe(['respect_robots' => false, 'delai_ms' => 5000, 'jours' => [1, 6]])
        ->and(DB::table('audit_logs')->count())->toBe($avantAudit + 1);

    $ligne = DB::table('audit_logs')->where('id', $res['audit_id'])->first();
    expect($ligne->workspace_id)->toBe($ws)
        ->and($ligne->event_type)->toBe('REGLAGES_SITE')
        ->and($ligne->path)->toContain('collecte/sites/' . $site . '/reglages')
        ->and($ligne->path)->toContain('respect_robots: true -> false')
        ->and($ligne->path)->toContain('delai_ms: 3000 -> 5000')
        ->and($ligne->payload_hash)->toMatch('/^[0-9a-f]{64}$/');

    $relu = (new ReglagesSite)->lire($ws, $site);
    expect($relu['respect_robots'])->toBeFalse()->and($relu['delai_ms'])->toBe(5000)->and($relu['jours'])->toBe([1, 6]);
})->with(['app', 'proprio']);

test('3 sans changement réel : rien écrit, aucun audit', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $n = DB::table('audit_logs')->count();

    $res = (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => true, 'jours' => [5, 4, 3, 2, 1]], rsUser($ws));

    expect($res['statut'])->toBe('inchange')->and(DB::table('audit_logs')->count())->toBe($n);
});

test('4 valeur hors bornes : motif PAR CHAMP, jamais de verdict rouge, rien écrit', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $n = DB::table('audit_logs')->count();

    $res = (new ReglagesSite)->modifier($ws, $site, [
        'delai_ms' => 500, 'concurrence' => 3, 'plage_horaire' => '19:00-09:00', 'jours' => [0, 8],
        'statut' => 'rouge', 'respect_robots' => 'non', 'cgu_lues_le' => '2026-02-30', 'actif' => true, 'decision_ref' => 'D1',
    ], rsUser($ws));

    expect($res['statut'])->toBe('invalide')
        ->and(array_keys($res['erreurs']))->toEqualCanonicalizing(['delai_ms', 'concurrence', 'plage_horaire', 'jours', 'statut', 'respect_robots', 'cgu_lues_le', 'actif', 'decision_ref'])
        ->and(json_encode($res))->not->toContain('"rouge"')
        ->and(ReglagesSite::STATUTS)->not->toContain('rouge')
        ->and(DB::table('audit_logs')->count())->toBe($n)
        ->and((new ReglagesSite)->lire($ws, $site)['delai_ms'])->toBe(3000);
});

test('5 site d\'un autre espace : introuvable, rien écrit', function (string $mode) {
    $ws = rsEspace();
    $autre = rsEspace();
    $site = rsSite($autre);
    $u = rsUser($ws);

    $res = rsSous($mode, $ws, fn () => (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false], $u));

    expect($res['statut'])->toBe('introuvable')
        ->and((new ReglagesSite)->lire($autre, $site)['respect_robots'])->toBeTrue();
})->with(['app', 'proprio']);

test('6 si l\'audit échoue, le changement de réglage est annulé', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws);
    $panne = new class extends AuditHashChain
    {
        public function record(array $row): int
        {
            throw new RuntimeException('audit indisponible');
        }
    };

    expect(fn () => (new ReglagesSite($panne))->modifier($ws, $site, ['respect_robots' => false], $u))
        ->toThrow(RuntimeException::class, 'audit indisponible');
    expect((new ReglagesSite)->lire($ws, $site)['respect_robots'])->toBeTrue();
});

test('7 clic_autorise cite la décision D2 et respect_robots la décision D1 dans la ligne d\'audit', function () {
    $ws = rsEspace();
    $u = rsUser($ws);
    $a = rsSite($ws);
    $b = rsSite($ws);

    $r1 = (new ReglagesSite)->modifier($ws, $a, ['clic_autorise' => true], $u);
    $r2 = (new ReglagesSite)->modifier($ws, $b, ['respect_robots' => false], $u);
    $r3 = (new ReglagesSite)->modifier($ws, $b, ['delai_ms' => 4000], $u);

    $p1 = DB::table('audit_logs')->where('id', $r1['audit_id'])->value('path');
    $p2 = DB::table('audit_logs')->where('id', $r2['audit_id'])->value('path');
    $p3 = DB::table('audit_logs')->where('id', $r3['audit_id'])->value('path');
    expect($p1)->toContain('clic_autorise: false -> true')->toContain('D2')->not->toContain('D1')
        ->and($p2)->toContain('respect_robots: true -> false')->toContain('D1')->not->toContain('D2')
        ->and($p3)->not->toContain('D1')->not->toContain('D2');
});

test('8 $auteur est obligatoire : uuid non vide', function (string $auteur) {
    $ws = rsEspace();
    $site = rsSite($ws);
    $n = DB::table('audit_logs')->count();

    expect(fn () => (new ReglagesSite)->modifier($ws, $site, ['delai_ms' => 4000], $auteur))->toThrow(InvalidArgumentException::class);
    expect(DB::table('audit_logs')->count())->toBe($n)
        ->and((new ReglagesSite)->lire($ws, $site)['delai_ms'])->toBe(3000);
})->with(['vide' => [''], 'espaces' => ['   '], 'pas un uuid' => ['pas-un-uuid']]);

test('9 un non-propriétaire qui change un réglage réservé reçoit « interdit » par champ, sans écriture ni audit', function (string $role) {
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws, $role);
    $n = DB::table('audit_logs')->count();

    $res = (new ReglagesSite)->modifier($ws, $site, ['clic_autorise' => true, 'respect_robots' => false, 'plafond_jour' => 50, 'plafond_passage' => 100, 'delai_ms' => 4000], $u);

    // Un lecteur (viewer) n'a aucun droit d'écriture : le réglage ordinaire est interdit lui aussi.
    $attendus = $role === 'viewer' ? [...ReglagesSite::REGLAGES_PROPRIETAIRE, 'delai_ms'] : ReglagesSite::REGLAGES_PROPRIETAIRE;
    expect($res['statut'])->toBe('interdit')
        ->and(array_keys($res['erreurs']))->toEqualCanonicalizing($attendus)
        ->and(ReglagesSite::REGLAGES_PROPRIETAIRE)->toEqualCanonicalizing(['clic_autorise', 'respect_robots', 'plafond_jour', 'plafond_passage'])
        ->and(DB::table('audit_logs')->count())->toBe($n);
    $relu = (new ReglagesSite)->lire($ws, $site);
    expect($relu['clic_autorise'])->toBeFalse()->and($relu['respect_robots'])->toBeTrue()->and($relu['delai_ms'])->toBe(3000);
})->with(['admin', 'operator', 'viewer']);

test('10 un non-propriétaire peut changer un réglage ordinaire ; un inconnu de l\'espace est interdit', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $admin = rsUser($ws, 'admin');
    $etranger = (string) Str::uuid();

    expect((new ReglagesSite)->modifier($ws, $site, ['delai_ms' => 4000], $admin)['statut'])->toBe('modifie')
        ->and((new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false], $etranger)['statut'])->toBe('interdit')
        ->and((new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false], rsUser($ws))['statut'])->toBe('modifie');
});

test('11 une valeur inchangée d\'un réglage réservé n\'est pas interdite à un non-propriétaire', function () {
    $ws = rsEspace();
    $site = rsSite($ws);

    $res = (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => true, 'delai_ms' => 4000], rsUser($ws, 'operator'));

    expect($res['statut'])->toBe('modifie')->and($res['apres'])->toBe(['delai_ms' => 4000]);
});

test('12 lire() et modifier() refusent un contexte d\'espace différent de l\'espace demandé', function () {
    $a = rsEspace();
    $b = rsEspace();
    $siteB = rsSite($b);
    $u = rsUser($b);
    $n = DB::table('audit_logs')->count();

    WorkspaceContext::set($a);
    expect(fn () => (new ReglagesSite)->lire($b, $siteB))->toThrow(LogicException::class);
    expect(fn () => (new ReglagesSite)->modifier($b, $siteB, ['delai_ms' => 4000], $u))->toThrow(LogicException::class);
    WorkspaceContext::clear();

    expect(DB::table('audit_logs')->count())->toBe($n)
        ->and((new ReglagesSite)->lire($b, $siteB)['delai_ms'])->toBe(3000);
    WorkspaceContext::set($b);
    expect((new ReglagesSite)->lire($b, $siteB))->not->toBeNull();
});

test('13 l\'audit porte user_id ; la chaîne reste valide ; modifie_le change ; payload_hash se recalcule', function () {
    config(['services.audit.hash_chain_secret' => str_repeat('a1', 32)]);
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws);
    DB::table('collecte_sites')->where('id', $site)->update(['modifie_le' => '2020-01-01 00:00:00+00']);

    $res = (new ReglagesSite)->modifier($ws, $site, ['plafond_jour' => 50, 'concurrence' => 2], $u);

    $ligne = DB::table('audit_logs')->where('id', $res['audit_id'])->first();
    expect($ligne->user_id)->toBe($u)
        ->and((new AuditHashChain)->verifyChain())->toBeTrue()
        ->and(strtotime((string) DB::table('collecte_sites')->where('id', $site)->value('modifie_le')))->toBeGreaterThan(strtotime('2021-01-01'))
        ->and($ligne->payload_hash)->toBe(hash('sha256', json_encode(['site' => $site, 'avant' => ['plafond_jour' => null, 'concurrence' => 1], 'apres' => ['plafond_jour' => 50, 'concurrence' => 2]], JSON_THROW_ON_ERROR)));
});

test('14 le statut « actif » est refusé tant que COLLECTE_SITES_REEL_ENABLED est fermé (défaut)', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws);
    $n = DB::table('audit_logs')->count();

    config(['collecte.sites_reel_enabled' => null]);
    $res = (new ReglagesSite)->modifier($ws, $site, ['statut' => 'actif'], $u);
    expect($res['statut'])->toBe('invalide')->and($res['erreurs'])->toHaveKey('statut')
        ->and(DB::table('audit_logs')->count())->toBe($n)
        ->and((new ReglagesSite)->lire($ws, $site)['statut'])->toBe('brouillon');

    expect((new ReglagesSite)->modifier($ws, $site, ['statut' => 'essai'], $u)['statut'])->toBe('modifie');

    // Interrupteur ouvert : il faut encore un essai réussi de la version courante de la recette (B2).
    config(['collecte.sites_reel_enabled' => true]);
    expect((new ReglagesSite)->modifier($ws, $site, ['statut' => 'actif'], $u)['statut'])->toBe('invalide');
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 1, 'definition' => '{"format":"recette.v2"}', 'empreinte' => str_repeat('a', 64), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);
    DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'recette_version' => 1, 'mode' => 'essai', 'declencheur' => 'ecran', 'issue' => 'reussi']);
    expect((new ReglagesSite)->modifier($ws, $site, ['statut' => 'actif'], $u)['statut'])->toBe('modifie');
});

test('15 sortir de l\'archive est réservé au propriétaire', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $owner = rsUser($ws);
    $admin = rsUser($ws, 'admin');
    DB::table('collecte_sites')->where('id', $site)->update(['statut' => 'archive']);

    $refus = (new ReglagesSite)->modifier($ws, $site, ['statut' => 'brouillon'], $admin);
    expect($refus['statut'])->toBe('interdit')->and($refus['erreurs'])->toHaveKey('statut')
        ->and((new ReglagesSite)->lire($ws, $site)['statut'])->toBe('archive');

    expect((new ReglagesSite)->modifier($ws, $site, ['statut' => 'brouillon'], $owner)['statut'])->toBe('modifie');
    // Entrer dans l'archive reste permis à un non-propriétaire.
    expect((new ReglagesSite)->modifier($ws, $site, ['statut' => 'archive'], $admin)['statut'])->toBe('modifie');
});

test('16 les champs texte libres ne sont jamais écrits dans audit_logs.path : « modifie »', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws);

    $res = (new ReglagesSite)->modifier($ws, $site, ['nom' => 'Nom confidentiel', 'reseau' => 'Reseau secret', 'secteur_defaut' => 'Secteur X', 'cible_defaut' => 'Cible Y', 'qualite_defaut' => 'Qualite Z', 'delai_ms' => 4000], $u);

    $path = (string) DB::table('audit_logs')->where('id', $res['audit_id'])->value('path');
    expect($path)->toContain('nom: modifie')->toContain('reseau: modifie')->toContain('secteur_defaut: modifie')
        ->toContain('cible_defaut: modifie')->toContain('qualite_defaut: modifie')->toContain('delai_ms: 3000 -> 4000')
        ->not->toContain('confidentiel')->not->toContain('secret')->not->toContain('Secteur X')->not->toContain('Cible Y')->not->toContain('Qualite Z');
});

/** Lignes du journal d'un site, lues avec le contexte de son espace (RLS forcée). */
function rsJournal(string $ws, string $site): array
{
    WorkspaceContext::set($ws);
    $l = DB::table('collecte_sites_journal')->where('site_id', $site)->orderBy('champ')->get()->map(fn ($r) => (array) $r)->all();
    WorkspaceContext::clear();

    return $l;
}

test('17 tout réglage, même ordinaire, est interdit à un inconnu, un membre révoqué ou un lecteur ; rien écrit', function (string $qui) {
    $ws = rsEspace();
    $site = rsSite($ws);
    $auteur = match ($qui) {
        'inconnu' => (string) Str::uuid(),
        'revoque' => tap(rsUser($ws, 'admin'), fn ($u) => DB::table('user_workspaces')->where('user_id', $u)->update(['revoked_at' => now()])),
        'viewer' => rsUser($ws, 'viewer'),
    };
    $n = DB::table('audit_logs')->count();

    $res = (new ReglagesSite)->modifier($ws, $site, ['delai_ms' => 4000, 'nom' => 'Autre nom'], $auteur);

    expect($res['statut'])->toBe('interdit')
        ->and(array_keys($res['erreurs']))->toEqualCanonicalizing(['delai_ms', 'nom'])
        ->and(DB::table('audit_logs')->count())->toBe($n)
        ->and((new ReglagesSite)->lire($ws, $site)['delai_ms'])->toBe(3000)
        ->and(rsJournal($ws, $site))->toBe([]);
})->with(['inconnu', 'revoque', 'viewer']);

test('18 cloisonnement : le propriétaire d un autre espace ne peut rien régler ici', function (string $mode) {
    $ws = rsEspace();
    $autre = rsEspace();
    $site = rsSite($ws);
    $proprioAutre = rsUser($autre);

    $res = rsSous($mode, $ws, fn () => (new ReglagesSite)->modifier($ws, $site, ['delai_ms' => 4000], $proprioAutre));

    expect($res['statut'])->toBe('interdit')
        ->and((new ReglagesSite)->lire($ws, $site)['delai_ms'])->toBe(3000)
        ->and(rsJournal($ws, $site))->toBe([]);
})->with(['app', 'proprio']);

test('le plafond du jour accepté est celui que le moteur applique, pas une page de plus', function () {
    $applique = (fn (): int => $this->r['plafond_jour'])->call(new Rythme(['plafond_jour' => ReglagesSite::PLAFOND_JOUR_MAX]));

    expect($applique)->toBe(ReglagesSite::PLAFOND_JOUR_MAX)
        ->and(ReglagesSite::valider(['plafond_jour' => 50_000]))->toBe([])
        ->and(ReglagesSite::valider(['plafond_jour' => 50_001]))->toHaveKey('plafond_jour');
});

test('19 plafond_jour et delai_ms ont une borne haute', function () {
    expect(ReglagesSite::valider(['plafond_jour' => ReglagesSite::PLAFOND_JOUR_MAX, 'delai_ms' => ReglagesSite::DELAI_MS_MAX]))->toBe([])
        ->and(array_keys(ReglagesSite::valider(['plafond_jour' => ReglagesSite::PLAFOND_JOUR_MAX + 1, 'delai_ms' => ReglagesSite::DELAI_MS_MAX + 1])))
        ->toEqualCanonicalizing(['plafond_jour', 'delai_ms'])
        ->and(ReglagesSite::valider(['plafond_jour' => PHP_INT_MAX]))->toHaveKey('plafond_jour')
        ->and(ReglagesSite::valider(['delai_ms' => PHP_INT_MAX]))->toHaveKey('delai_ms')
        ->and(ReglagesSite::valider(['plafond_jour' => 0]))->toHaveKey('plafond_jour')
        ->and(ReglagesSite::valider(['delai_ms' => 999]))->toHaveKey('delai_ms');
});

test('20 une fin de ligne après la plage ou la date est refusée (modificateur D), rien écrit', function () {
    $ws = rsEspace();
    $site = rsSite($ws);

    expect(ReglagesSite::valider(['plage_horaire' => "09:00-19:00\n"]))->toHaveKey('plage_horaire')
        ->and(ReglagesSite::valider(['cgu_lues_le' => "2026-01-01\n"]))->toHaveKey('cgu_lues_le')
        ->and(ReglagesSite::valider(['plage_horaire' => '09:00-19:00', 'cgu_lues_le' => '2026-01-01']))->toBe([]);
    $res = (new ReglagesSite)->modifier($ws, $site, ['plage_horaire' => "10:00-18:00\n"], rsUser($ws));
    expect($res['statut'])->toBe('invalide')->and((new ReglagesSite)->lire($ws, $site)['plage_horaire'])->toBe('09:00-19:00');
});

test('21 modifier() écrit le journal par site dans la même transaction (avant, après, par, décision)', function (string $mode) {
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws);

    $res = rsSous($mode, $ws, fn () => (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false, 'clic_autorise' => true, 'delai_ms' => 5000, 'nom' => 'Nom confidentiel', 'plafond_jour' => 10], $u));

    expect($res['statut'])->toBe('modifie');
    $j = collect(rsJournal($ws, $site))->keyBy('champ');
    expect($j->keys()->all())->toBe(['clic_autorise', 'delai_ms', 'nom', 'plafond_jour', 'respect_robots']);
    foreach ($j as $l) {
        expect($l['workspace_id'])->toBe($ws)->and($l['par'])->toBe($u)->and($l['le'])->not->toBeNull();
    }
    expect(json_decode($j['respect_robots']['avant']))->toBeTrue()->and(json_decode($j['respect_robots']['apres']))->toBeFalse()
        ->and($j['respect_robots']['decision_ref'])->toBe('D1')
        ->and($j['clic_autorise']['decision_ref'])->toBe('D2')
        ->and(json_decode($j['delai_ms']['avant']))->toBe(3000)->and(json_decode($j['delai_ms']['apres']))->toBe(5000)
        ->and($j['delai_ms']['decision_ref'])->toBeNull()
        ->and(json_decode($j['plafond_jour']['avant']))->toBeNull()->and(json_decode($j['plafond_jour']['apres']))->toBe(10)
        // Texte libre : la valeur n'est jamais recopiée dans le journal.
        ->and($j['nom']['avant'])->toBeNull()->and($j['nom']['apres'])->toBeNull()
        ->and(json_encode($j->all()))->not->toContain('confidentiel');
})->with(['app', 'proprio']);

test('22 sans changement, refusé ou invalide : aucune ligne de journal ; si l audit échoue, le journal est annulé', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $u = rsUser($ws);
    $panne = new class extends AuditHashChain
    {
        public function record(array $row): int
        {
            throw new RuntimeException('audit indisponible');
        }
    };

    (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => true], $u);
    (new ReglagesSite)->modifier($ws, $site, ['delai_ms' => 10], $u);
    (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false], rsUser($ws, 'operator'));
    expect(fn () => (new ReglagesSite($panne))->modifier($ws, $site, ['delai_ms' => 4000], $u))->toThrow(RuntimeException::class);

    expect(rsJournal($ws, $site))->toBe([]);
});

test('23 une plage sans aucune heure pile est refusée avec un message clair, rien écrit', function () {
    foreach (['09:15-09:45', '09:15-10:00', '23:01-23:59'] as $plage) {
        expect(ReglagesSite::valider(['plage_horaire' => $plage]))->toBe(['plage_horaire' => ReglagesSite::PLAGE_SANS_HEURE_PILE]);
    }
    foreach (['09:00-09:30', '09:59-10:01', '00:00-00:01', '23:00-23:59'] as $plage) {
        expect(ReglagesSite::valider(['plage_horaire' => $plage]))->toBe([]);
    }
    expect(ReglagesSite::PLAGE_SANS_HEURE_PILE)->toContain('heure pile')
        ->and(ReglagesSite::valider(['plage_horaire' => '19:00-09:00']))->toBe(['plage_horaire' => 'plage HH:MM-HH:MM, début avant fin']);
});
