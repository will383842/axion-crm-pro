<?php

/**
 * U5 — la même réponse envoyée par plusieurs VRAIS processus (auto-commit, rôle applicatif, RLS réelle, donc pas de RefreshDatabase) : jamais deux
 * messages, et un STOP arrivé avant l'appel gagne. Passerelle distante simulée, aucun réseau, données fictives.
 */

use App\Envoi\Reponses\EnvoiReponse;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EspaceReponse as E;
use Tests\Support\EspaceTemoins;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

beforeEach(function () {
    mkdir($this->dossier = sys_get_temp_dir() . '/reponse-envoi-' . Str::random(12));
    EspaceTemoins::reglages($this->dossier . '/pki');
    $this->precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = E::creer();
    Artisan::call('envoi:sante');
    $this->owner = E::compte($this->ws, 'owner');
    $this->reponse = E::repond($this->ws, E::ecrite($this->ws)['message_id']);
    $this->cle = (string) Str::uuid();
    $this->procs = [];
});

afterEach(function () {
    touch($this->dossier . '/continuer');
    array_map(recFinir(...), $this->procs);
    WorkspaceContext::clear();
    DB::table('email_suppressions')->where('email_hash', ListeSuppression::empreinte(E::PERSONNE))->delete();
    DB::table('model_has_roles')->where('model_id', $this->owner->id)->delete();
    EspaceTemoins::retirer($this->ws);
    DB::table('users')->where('id', $this->owner->id)->delete();
    DB::setDefaultConnection($this->precedente);
    Carbon::setTestNow();
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    rmdir($this->dossier);
});

/** @return array{0: resource, 1: array<int, resource>} */
function recLancer(object $t, array $options = []): array
{
    $o = $options + ['dossier' => $t->dossier, 'ws' => $t->ws, 'user' => $t->owner->id, 'reponse' => $t->reponse, 'cle' => $t->cle, 'corps' => 'Bonjour Alex.'];
    $p = proc_open(
        [PHP_BINARY, base_path('tests/Support/reponse-envoi-concurrent.php'), json_encode($o)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $tubes,
        base_path(),
        array_merge(getenv(), ['APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'ENVOI_K1_ACTIF' => 'false', 'LOG_CHANNEL' => 'null']),
    );

    return $t->procs[] = [$p, $tubes];
}

function recFinir(array $proc): string
{
    if (! is_resource($proc[0])) {
        return '';
    }
    $sortie = trim(stream_get_contents($proc[1][1]) . stream_get_contents($proc[1][2]));
    proc_close($proc[0]);

    return $sortie;
}

/** Retire le collègue : l'espace d'abord, ses départs le citent. */
function recOublier(string $user, string $ws): void
{
    EspaceTemoins::retirer($ws);
    DB::table('model_has_roles')->where('model_id', $user)->delete();
    DB::table('users')->where('id', $user)->delete();
}

function recAttendre(object $t, string $nom = 'a'): void
{
    for ($i = 0; $i < 2000 && ! file_exists("{$t->dossier}/atteint-{$nom}"); $i++) {
        usleep(10_000);
        clearstatcache();
    }
    expect(file_exists("{$t->dossier}/atteint-{$nom}"))->toBeTrue('le processus ne s’est pas arrêté où il faut');
}

function recRecus(object $t): int
{
    return file_exists($t->dossier . '/recus') ? count(file($t->dossier . '/recus')) : 0;
}

test('double clic : six processus à la fois, même clé puis clés différentes, un seul message', function (bool $memeCle) {
    $a = microtime(true) + 1.5;
    $procs = array_map(fn (int $n): array => recLancer($this, ['depart' => $a] + ($memeCle ? [] : ['cle' => (string) Str::uuid()])), range(1, 6));
    $rendus = array_count_values(array_map(recFinir(...), $procs));
    expect(recRecus($this))->toBe(1, json_encode($rendus))->and($rendus[EnvoiReponse::PARTI] ?? 0)->toBe(1)
        ->and(array_diff(array_keys($rendus), [EnvoiReponse::PARTI, EnvoiReponse::INCONNU, 'deja_envoye', 'opposition_illisible']))->toBe([])
        ->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->where('issue', 'parti')->count())->toBe(1)
        ->and(DB::table('envoi_registre_envois')->where('workspace_id', $this->ws)->count())->toBe(1);
})->with(['même clé' => [true], 'clés différentes' => [false]]);

test('second envoi pendant que le premier est chez le serveur : « peut-être parti », un seul message', function () {
    $premier = recLancer($this, ['point' => 'pendant_appel']);
    recAttendre($this);
    expect(recFinir(recLancer($this, ['nom' => 'b'])))->toBe(EnvoiReponse::INCONNU)->and(recFinir(recLancer($this, ['nom' => 'c', 'cle' => (string) Str::uuid()])))->toBe(EnvoiReponse::INCONNU);
    touch($this->dossier . '/continuer');
    expect(recFinir($premier))->toBe(EnvoiReponse::PARTI)->and(recRecus($this))->toBe(1);
});

test('deux personnes répondent en même temps, deux textes : une seule réponse part, l’autre est prévenue', function (int $essai) {
    $collegue = E::compte($this->ws, 'owner');
    try {
        $a = microtime(true) + 1.5;
        $rendus = array_map(recFinir(...), [recLancer($this, ['depart' => $a, 'corps' => 'Bonjour, je m’en occupe.']), recLancer($this, ['depart' => $a, 'corps' => 'Bonjour, voici les détails.', 'user' => $collegue->id, 'cle' => (string) Str::uuid()])]);
        sort($rendus);
        expect(recRecus($this))->toBe(1, json_encode($rendus))->and($rendus)->toContain(EnvoiReponse::PARTI)
            ->and(array_diff($rendus, [EnvoiReponse::PARTI, 'reponse_en_cours', 'collegue_a_repondu', 'opposition_illisible']))->toBe([]);
    } finally {
        recOublier($collegue->id, $this->ws);
    }
})->with([1, 2, 3]);

test('un collègue écrit pendant que la première réponse est chez le serveur : refus, un seul message', function () {
    $collegue = E::compte($this->ws, 'owner');
    try {
        $premier = recLancer($this, ['point' => 'pendant_appel']);
        recAttendre($this);
        $autre = ['user' => $collegue->id, 'cle' => (string) Str::uuid(), 'corps' => 'Un tout autre texte.'];
        expect(recFinir(recLancer($this, ['nom' => 'b'] + $autre)))->toBe('reponse_en_cours');
        touch($this->dossier . '/continuer');
        expect(recFinir($premier))->toBe(EnvoiReponse::PARTI)->and(recFinir(recLancer($this, ['nom' => 'c'] + $autre)))->toBe('collegue_a_repondu')
            ->and(recFinir(recLancer($this, ['nom' => 'd', 'cle' => (string) Str::uuid(), 'corps' => 'Mon complément.'])))->toBe(EnvoiReponse::PARTI)->and(recRecus($this))->toBe(2);
    } finally {
        recOublier($collegue->id, $this->ws);
    }
});

test('STOP écrit entre la réservation et la confirmation : il gagne, rien ne part', function () {
    $envoi = recLancer($this, ['point' => 'avant_confirmation']);
    recAttendre($this);
    expect(DB::table('envoi_departs')->where('workspace_id', $this->ws)->sole()->issue)->toBe('en_cours');
    ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(E::PERSONNE), ListeSuppression::MANUEL, 'test');
    touch($this->dossier . '/continuer');
    expect(recFinir($envoi))->toBe('personne_opposee')->and(recRecus($this))->toBe(0)->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->sole()->issue)->toBe('abandonne');
});

test('processus tué pendant l’appel, message peut-être parti : la même clé ne renvoie jamais', function (string $point, int $recus) {
    recFinir(recLancer($this, ['point' => $point, 'mourir' => true]));
    recAttendre($this);
    expect(recRecus($this))->toBe($recus)->and(recFinir(recLancer($this, ['nom' => 'b'])))->toBe(EnvoiReponse::INCONNU)
        ->and(recFinir(recLancer($this, ['nom' => 'c', 'cle' => (string) Str::uuid()])))->toBe(EnvoiReponse::INCONNU)->and(recRecus($this))->toBe($recus)
        ->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->sole()->issue)->toBe('en_cours');
})->with(['avant la réponse du serveur' => ['pendant_appel', 0], 'juste après la remise' => ['apres_appel', 1]]);
