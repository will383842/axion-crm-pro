<?php

/**
 * U5 — la même réponse envoyée par plusieurs VRAIS processus (auto-commit, rôle applicatif, RLS réelle, donc pas de RefreshDatabase) : jamais deux
 * messages, et un STOP arrivé avant l'appel gagne. Passerelle distante simulée, aucun réseau, données fictives.
 */

use App\Envoi\Reponses\DepartReponse;
use App\Envoi\Reponses\EnvoiReponse;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures;
use Tests\Support\EspaceReponse as E;
use Tests\Support\EspaceTemoins;
use Tests\Support\RolesPartages;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

beforeEach(function () {
    mkdir($this->dossier = sys_get_temp_dir() . '/reponse-envoi-' . Str::random(12));
    EspaceTemoins::reglages($this->dossier . '/pki');
    $this->precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    $this->roles = RolesPartages::lire();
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
    RolesPartages::rendre($this->roles);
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

test('le même texte depuis deux messages de la même personne, quatre processus à la fois : un seul arrive au serveur', function (int $essai) {
    $seconde = E::repond($this->ws, (string) DB::table('envoi_messages')->where('workspace_id', $this->ws)->value('message_id'), 'Vous m’avez lu ?');
    $a = microtime(true) + 1.5;
    $procs = [];
    foreach ([$this->reponse, $seconde, $this->reponse, $seconde] as $n => $reponse) {
        $procs[$n] = recLancer($this, ['depart' => $a, 'nom' => "p{$n}", 'point' => 'pendant_appel', 'reponse' => $reponse, 'cle' => (string) Str::uuid()]);
    }
    for ($i = 0; $i < 2000 && glob($this->dossier . '/atteint-*') === []; $i++) {
        usleep(10_000);
    }
    $premier = (int) substr(basename((string) glob($this->dossier . '/atteint-*')[0]), 9);
    $rendus = array_map(recFinir(...), array_diff_key($procs, [$premier => 1]));
    touch($this->dossier . '/continuer');
    expect(recFinir($procs[$premier]))->toBe(EnvoiReponse::PARTI)->and(array_diff($rendus, [EnvoiReponse::INCONNU, 'opposition_illisible']))->toBe([])->and(recRecus($this))->toBe(1);
})->with([1, 2, 3]);

test('processus lent, son départ abandonné entre-temps par un autre envoi : il ne part plus', function (bool $autreMessage) {
    $lent = recLancer($this, ['point' => 'avant_confirmation']);
    recAttendre($this);
    DB::transaction(function (): void {
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        DB::table('envoi_departs')->where('workspace_id', $this->ws)->update(['maj_le' => DB::raw("now() - interval '11 minutes'")]);
    });
    $reponse = $autreMessage ? E::repond($this->ws, (string) DB::table('envoi_messages')->where('workspace_id', $this->ws)->value('message_id'), 'Vous m’avez lu ?') : $this->reponse;
    expect(recFinir(recLancer($this, ['nom' => 'b', 'cle' => (string) Str::uuid(), 'reponse' => $reponse])))->toBe(EnvoiReponse::PARTI);
    touch($this->dossier . '/continuer');
    expect(recFinir($lent))->toBe('opposition_illisible')->and(recRecus($this))->toBe(1);
})->with(['même message' => [false], 'autre message' => [true]]);

test('deux messages de la même personne : pendant qu’un départ se réserve ou se confirme, l’autre attend son tour, puis renonce', function (string $point) {
    $lent = recLancer($this, ['point' => $point]);
    recAttendre($this);
    // Même vieux de onze minutes, un départ en train de se confirmer ne s'abandonne pas.
    DB::transaction(function (): void {
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        DB::table('envoi_departs')->where('workspace_id', $this->ws)->update(['maj_le' => DB::raw("now() - interval '11 minutes'")]);
    });
    $seconde = E::repond($this->ws, (string) DB::table('envoi_messages')->where('workspace_id', $this->ws)->value('message_id'), 'Vous m’avez lu ?');
    expect(recFinir(recLancer($this, ['nom' => 'b', 'cle' => (string) Str::uuid(), 'reponse' => $seconde])))->toBeIn(['opposition_illisible', EnvoiReponse::INCONNU]);
    touch($this->dossier . '/continuer');
    expect(recFinir($lent))->toBe(EnvoiReponse::PARTI)->and(recRecus($this))->toBe(1);
})->with(['dans_reservation', 'dans_confirmation']);

/** Les variantes d'un même texte : casse, espaces, fins de ligne. */
const REC_VARIANTES = ["Bonjour Alex.\nÀ demain.", "BONJOUR alex.\nà demain.", "Bonjour  Alex.\r\nÀ demain.\r\n", "Bonjour\u{a0}Alex. À demain."];

function recSecondMessage(object $t): int
{
    return E::repond($t->ws, (string) DB::table('envoi_messages')->where('workspace_id', $t->ws)->value('message_id'), 'Vous m’avez lu ?');
}

test('processus tué pendant l’appel, puis presque le même texte depuis un autre message : jamais un second message', function () {
    recFinir(recLancer($this, ['point' => 'apres_appel', 'mourir' => true, 'corps' => REC_VARIANTES[0]]));
    recAttendre($this);
    $seconde = recSecondMessage($this);
    $rendus = array_map(recFinir(...), array_map(fn (int $n): array => recLancer($this, ['nom' => "v{$n}", 'reponse' => $seconde, 'cle' => (string) Str::uuid(), 'corps' => REC_VARIANTES[$n]]), [1, 2, 3]));
    expect(array_diff($rendus, [EnvoiReponse::INCONNU, 'opposition_illisible']))->toBe([])->and($rendus)->toContain(EnvoiReponse::INCONNU)->and(recRecus($this))->toBe(1);
    expect(recFinir(recLancer($this, ['nom' => 'w', 'reponse' => $seconde, 'cle' => (string) Str::uuid(), 'corps' => 'Bonjour Alex. À jeudi.'])))->toBe(EnvoiReponse::PARTI);
});

test('presque le même texte depuis deux messages, quatre processus à la fois : un seul arrive au serveur', function (int $essai) {
    $seconde = recSecondMessage($this);
    $a = microtime(true) + 1.5;
    $procs = [];
    foreach ([$this->reponse, $seconde, $this->reponse, $seconde] as $n => $reponse) {
        $procs[$n] = recLancer($this, ['depart' => $a, 'nom' => "p{$n}", 'point' => 'pendant_appel', 'reponse' => $reponse, 'cle' => (string) Str::uuid(), 'corps' => REC_VARIANTES[$n]]);
    }
    for ($i = 0; $i < 2000 && glob($this->dossier . '/atteint-*') === []; $i++) {
        usleep(10_000);
    }
    $premier = (int) substr(basename((string) glob($this->dossier . '/atteint-*')[0]), 9);
    // Un second arrivé chez le serveur attendrait lui aussi : il se compte avant de laisser repartir le premier.
    for ($i = 0; $i < 500 && count(array_filter(array_diff_key($procs, [$premier => 1]), static fn (array $p): bool => proc_get_status($p[0])['running'])) > 0; $i++) {
        usleep(10_000);
        expect(glob($this->dossier . '/atteint-*'))->toHaveCount(1);
    }
    touch($this->dossier . '/continuer');
    $rendus = array_map(recFinir(...), $procs);
    expect($rendus[$premier])->toBe(EnvoiReponse::PARTI)->and(array_diff(array_diff_key($rendus, [$premier => 1]), [EnvoiReponse::INCONNU, 'opposition_illisible']))->toBe([])->and(recRecus($this))->toBe(1);
})->with([1, 2]);

test('conversation trop longue : deux STOP relevés et deux envois à la fois ; les STOP sont écrits, avec les adresses connues, et rien ne part', function (int $essai) {
    $autres = ['alexandra.longue@personne.example.test', 'camille.longue@personne.example.test'];
    foreach ($autres as $n => $adresse) {
        DoublonsFixtures::contact($this->ws, DoublonsFixtures::fiche($this->ws, "ZZ Longue {$n}", ['siren' => ['949999924', '949999940'][$n]]), 'Alex', "ZZLONGUE{$n}", ['email' => $adresse]);
    }
    try {
        $longue = E::allonger($this->ws, $this->owner->id, $this->reponse, 203, $autres);
        $dernier = fn (string $a): string => (string) DB::table('envoi_messages_envoyes')->where('workspace_id', $this->ws)->where('empreinte_destinataire', ListeSuppression::empreinte($a))->orderByDesc('id')->value('id_injection');
        $a = microtime(true) + 1.5;
        $stop = fn (int $n): array => recLancer($this, ['depart' => $a, 'stop' => DepartReponse::messageId($dernier($autres[$n]), EspaceTemoins::domaine($this->ws)), 'de' => $autres[$n], 'boite' => "releve{$n}@" . EspaceTemoins::domaine($this->ws)]);
        $envoi = fn (int $n): array => recLancer($this, ['depart' => $a, 'nom' => "e{$n}", 'reponse' => $longue['reponse'], 'cle' => (string) Str::uuid(), 'corps' => "Texte {$n}."]);
        $rendus = array_map(recFinir(...), [$stop(0), $stop(1), $envoi(0), $envoi(1)]);
        expect($rendus)->toBe(['1 rattaché, 0 échec', '1 rattaché, 0 échec', 'opposition_illisible', 'opposition_illisible'])->and(recRecus($this))->toBe(0)
            ->and(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->pluck('empreinte_adresse')->map(fn ($e): string => trim((string) $e))->unique()->sort()->values()->all())
            ->toBe(collect($autres)->map(ListeSuppression::empreinte(...))->sort()->values()->all())
            ->and(DB::table('business_events')->where('workspace_id', $this->ws)->where('action', 'envoi.conversation_coupee')->count())->toBe(2);
    } finally {
        $empreintes = array_map(ListeSuppression::empreinte(...), $autres);
        DB::table('opt_out')->whereIn('email_hash', $empreintes)->delete();
        DB::table('email_suppressions')->whereIn('email_hash', $empreintes)->delete();
        DB::table('crm_outbound_events')->whereIn('email_hash', $empreintes)->delete();
    }
})->with([1, 2]);
