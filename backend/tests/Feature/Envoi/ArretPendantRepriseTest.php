<?php

/**
 * Un arrêt demandé APRÈS le début d'une reprise gagne toujours : espace repris lui-même arrêté, ou mis en pause par l'arrêt d'un AUTRE
 * espace (pause globale, son drapeau n'est pas armé). Vrais processus, auto-commit, rôle applicatif : pas de RefreshDatabase.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

beforeEach(function () {
    $this->dossier = sys_get_temp_dir() . '/reprise-' . Str::random(12);
    mkdir($this->dossier);
    [$this->a, $this->b] = [aprEspace(), aprEspace()];
});

afterEach(function () {
    $o = DB::connection('pgsql_owner');
    $o->statement("SET session_replication_role = 'replica'"); // lignes jetables : triggers d'ajout seul coupés sur cette connexion
    foreach (['envoi_journal_commandes', 'envoi_drapeaux', 'envoi_kumo_etat', 'envoi_kumo_5xx', 'envoi_serveurs', 'envoi_controles_dns', 'envoi_domaines'] as $t) {
        $o->table($t)->whereIn('workspace_id', [$this->a, $this->b])->delete();
    }
    $o->table('workspaces')->whereIn('id', [$this->a, $this->b])->delete();
    $o->statement("SET session_replication_role = 'origin'");
    $o->disconnect();
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    rmdir($this->dossier);
});

/** Espace committé, relié au serveur simulé, DNS vert. */
function aprEspace(): string
{
    $o = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $domaine = 'apr-' . substr($ws, 0, 8) . '.example.test';
    $o->table('workspaces')->insert(['id' => $ws, 'name' => 'Apr', 'slug' => 'zz-apr-' . substr($ws, 0, 8), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $o->table('envoi_serveurs')->insert(['workspace_id' => $ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);
    $o->table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $domaine, 'achete_le' => '2026-01-01']);
    $o->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $ws]);
    $o->selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $domaine, 'kumo', 'test']);
    $o->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', '']);
    $o->table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => $domaine, 'controle_le' => now()->format('c'), 'pret' => true, 'pause' => false]);

    return $ws;
}

/** @return array{0: resource, 1: array<int, resource>} */
function aprLancer(string $dossier, string $commande, string $ws = '', array $options = []): array
{
    $args = $ws === '' ? [] : ['workspace' => $ws, '--auteur' => 'testeur'];
    $p = proc_open(
        [PHP_BINARY, base_path('tests/Support/reprise-concurrente.php'), json_encode($options + ['dossier' => $dossier, 'commande' => $commande, 'arguments' => $args])],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $tubes,
        base_path(),
        array_merge(getenv(), ['APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'ENVOI_K1_ACTIF' => 'false']),
    );

    return [$p, $tubes];
}

/** @return array{code: int, sortie: string} */
function aprFinir(array $proc): array
{
    $sortie = stream_get_contents($proc[1][1]);
    $erreur = stream_get_contents($proc[1][2]);
    expect(proc_close($proc[0]))->toBe(0, $sortie . $erreur);
    $lignes = explode("\n", trim((string) $sortie));
    $json = json_decode((string) end($lignes), true);
    expect($json)->toBeArray($sortie . $erreur);

    return $json;
}

function aprJouer(string $dossier, string $commande, string $ws = '', array $options = []): array
{
    return aprFinir(aprLancer($dossier, $commande, $ws, $options));
}

/** Lance la reprise de `$ws`, l'arrête au point demandé, joue `$pendant`, la laisse finir. */
function aprPendantReprise(string $dossier, string $ws, string $point, Closure $pendant): array
{
    $p = aprLancer($dossier, 'envoi:reprendre', $ws, ['point' => $point]);
    for ($i = 0; $i < 3000 && ! file_exists($dossier . '/atteint'); $i++) {
        usleep(10_000);
        clearstatcache();
    }
    expect(file_exists($dossier . '/atteint'))->toBeTrue();
    $pendant();
    touch($dossier . '/continuer');

    return aprFinir($p);
}

function aprServeur(string $dossier, string $ws): string
{
    return (string) @file_get_contents($dossier . '/etat-' . $ws);
}

function aprRegistreEnPause(string $ws): bool
{
    return (bool) DB::connection('pgsql_owner')->table('envoi_kumo_etat')->where('workspace_id', $ws)->value('en_pause');
}

test('témoin : sans arrêt concurrent, la reprise d’un processus aboutit et ne touche pas l’autre espace', function () {
    expect(aprJouer($this->dossier, 'envoi:tout-arreter', $this->a)['code'])->toBe(0)
        ->and(aprServeur($this->dossier, $this->b))->toBe('suspendu')->and(aprRegistreEnPause($this->b))->toBeTrue();
    $r = aprJouer($this->dossier, 'envoi:reprendre', $this->b);
    expect($r['code'])->toBe(0, $r['sortie'])->and(aprServeur($this->dossier, $this->b))->toBe('repris')->and(aprRegistreEnPause($this->b))->toBeFalse()
        ->and(aprServeur($this->dossier, $this->a))->toBe('suspendu')->and(aprRegistreEnPause($this->a))->toBeTrue();
});

test('bloquant 1 : le rejoueur ne relance jamais un espace après un arrêt plus récent, même si la pause n’a pas pu être écrite au journal des commandes', function (string $panne) {
    aprJouer($this->dossier, 'envoi:tout-arreter', $this->a);
    expect(aprJouer($this->dossier, 'envoi:reprendre', $this->b, ['panne' => 'echec'])['code'])->toBe(1);
    // « Tout arrêter » de A échoue avant d'écrire sa pause pour B : seul le registre de B la porte.
    $p = aprLancer($this->dossier, 'envoi:tout-arreter', $this->a, ['panne' => $panne]);
    stream_get_contents($p[1][1]);
    proc_close($p[0]);

    aprJouer($this->dossier, 'envoi:rejouer-commandes');
    expect(aprServeur($this->dossier, $this->b))->toBe('suspendu')->and(aprRegistreEnPause($this->b))->toBeTrue();
    // Une nouvelle demande humaine, elle, aboutit.
    expect(aprJouer($this->dossier, 'envoi:reprendre', $this->b)['code'])->toBe(0)->and(aprRegistreEnPause($this->b))->toBeFalse();
})->with(['hôte non résolu' => 'hote', 'K1 éteint' => 'k1']);

test('témoin du bloquant 1 : sans arrêt plus récent, le rejoueur termine la reprise', function () {
    aprJouer($this->dossier, 'envoi:tout-arreter', $this->a);
    aprJouer($this->dossier, 'envoi:reprendre', $this->b, ['panne' => 'echec']);
    aprJouer($this->dossier, 'envoi:rejouer-commandes');
    expect(aprServeur($this->dossier, $this->b))->toBe('repris')->and(aprRegistreEnPause($this->b))->toBeFalse();
});

test('bloquant 2 : un arrêt posé pendant les contrôles de la reprise n’est pas écrasé, rien n’est envoyé au serveur', function (string $point, bool $memeEspace) {
    aprJouer($this->dossier, 'envoi:tout-arreter', $this->a);
    $r = aprPendantReprise($this->dossier, $this->b, $point, fn () => aprJouer($this->dossier, 'envoi:tout-arreter', $memeEspace ? $this->b : $this->a));
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('rien n’a été envoyé au serveur')->not->toContain('REPRIS —')->not->toContain('Reprise complète')
        ->and(aprServeur($this->dossier, $this->b))->toBe('suspendu')->and(aprRegistreEnPause($this->b))->toBeTrue()
        ->and((string) file_get_contents($this->dossier . '/recus'))->not->toContain($this->b . ' reprise');
})->with(['feu vert' => 'feu_vert', 'résolution de l’hôte' => 'hote'])->with(['arrêt d’un autre espace' => false, 'arrêt du même espace' => true]);

test('suite 1 : la reprise arrive la dernière au serveur après un arrêt ⇒ une pause lui est renvoyée', function (bool $memeEspace) {
    aprJouer($this->dossier, 'envoi:tout-arreter', $this->a);
    $r = aprPendantReprise($this->dossier, $this->b, 'serveur', fn () => aprJouer($this->dossier, 'envoi:tout-arreter', $memeEspace ? $this->b : $this->a));
    $recus = array_values(array_filter(explode("\n", (string) file_get_contents($this->dossier . '/recus')), fn (string $l): bool => str_starts_with($l, $this->b)));
    expect($r['code'])->toBe(1)->and($r['sortie'])->not->toContain('Reprise complète')->toContain('RESTE EN PAUSE — serveur')
        ->and(array_slice($recus, -2))->toBe([$this->b . ' reprise', $this->b . ' pause']) // témoin : la reprise a bien été traitée après l'arrêt
        ->and(aprServeur($this->dossier, $this->b))->toBe('suspendu')->and(aprRegistreEnPause($this->b))->toBeTrue();
})->with(['arrêt d’un autre espace' => false, 'arrêt du même espace' => true]);
