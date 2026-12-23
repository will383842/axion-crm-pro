<?php

/**
 * L'alerte de coût de `anomaly:detect` regarde la dépense du MOIS, exactement comme `LLMRouterService` qui coupe l'IA :
 * une alerte par espace, par mois, par palier (80 %, 100 %) et par plafond, rejouée tant que le courriel n'est pas parti.
 * Données inventées ; aucun envoi réel (transport `array`, ou port fermé de la machine pour la panne).
 */

use App\Data\LLM\LLMRequestData;
use App\Services\LLM\LLMRouterService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function acmEspace(float $plafond = 10): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Acm', 'slug' => 'acm-' . substr($id, 0, 8), 'cost_cap_eur' => $plafond, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function acmDepense(string $ws, float $eur, ?string $le = null): void
{
    DB::table('llm_usage')->insert(['workspace_id' => $ws, 'use_case_slug' => 'acm', 'provider' => 'test', 'model' => 'test', 'cost_eur' => $eur, 'created_at' => $le ?? now()]);
}

/** Un passage de la commande, sans espace posé ; `app` = rôle de production (RLS forcée). */
function acmPassage(string $role = 'proprio'): int
{
    WorkspaceContext::clear();
    if ($role === 'app') {
        DB::statement('SET LOCAL ROLE "axion_app"');
    }
    try {
        return Artisan::call('anomaly:detect');
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @return list<string> les paliers annoncés par courriel, dans l'ordre */
function acmCourriels(): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($m): string => preg_match('/(80|100) %/', (string) $m->getOriginalMessage()->getSubject(), $r) === 1 ? $r[1] : 'autre')->values()->all();
}

function acmCloches(): int
{
    return DB::table('notifications')->where('title', 'like', '%plafond%')->count();
}

/** L'IA est-elle coupée pour cet espace ? On demande au vrai routeur (fournisseur inconnu : aucun appel réseau). */
function acmIaCoupee(string $ws): bool
{
    DB::table('llm_use_cases')->insert(['workspace_id' => $ws, 'slug' => 'acm-' . $ws, 'primary_provider' => 'inconnu', 'model' => 'test']);
    try {
        app(LLMRouterService::class)->complete(new LLMRequestData('acm-' . $ws));
    } catch (Throwable $e) {
        return str_contains($e->getMessage(), 'monthly cost cap');
    }

    return false;
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'Europe/Paris'));
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'resp@example.test', 'alertes.email.seconde_adresse' => '', 'mail.default' => 'array',
        'mail.mailers.panne' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 2]]);
    DB::table('users')->insert(['id' => (string) Str::uuid(), 'email' => 'resp@example.test', 'name' => 'Acm', 'password_hash' => 'x', 'current_workspace_id' => acmEspace(0), 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(fn () => Carbon::setTestNow());

test('la dépense du mois décide, avec la même borne que la coupure de l’IA', function (float $plafond, array $depenses, array $paliers) {
    $ws = acmEspace($plafond);
    foreach ($depenses as [$eur, $le]) {
        acmDepense($ws, $eur, $le);
    }

    expect(acmPassage())->toBe(0)->and(acmCourriels())->toBe($paliers)->and(acmCloches())->toBe(count($paliers))
        ->and(acmIaCoupee($ws))->toBe($paliers === ['100']);
})->with([
    'étalée sur le mois, presque rien aujourd’hui' => [10, [[5, '2026-12-02 09:00+01'], [3.5, '2026-12-11 09:00+01'], [0.1, '2026-12-20 09:00+01']], ['80']],
    'juste sous 80 %' => [10, [[7.99, '2026-12-02 09:00+01']], []],
    '80 % pile' => [10, [[8, '2026-12-02 09:00+01']], ['80']],
    'juste sous 100 %' => [10, [[9.99, '2026-12-02 09:00+01']], ['80']],
    '100 % pile : l’IA est coupée' => [10, [[10, '2026-12-02 09:00+01']], ['100']],
    'première seconde du mois comptée' => [10, [[9, '2026-12-01 00:00:00+01']], ['80']],
    'dernière seconde du mois d’avant ignorée' => [10, [[9, '2026-11-30 23:59:59+01']], []],
    'plafond 0 = pas de plafond' => [0, [[500, '2026-12-02 09:00+01']], []],
]);

test('une alerte par palier et par mois, jamais répétée, et de nouveau le mois suivant', function (string $role) {
    $ws = acmEspace(10);
    acmDepense($ws, 8);
    foreach ([0, 15, 30, 24 * 60] as $minutes) {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'Europe/Paris')->addMinutes($minutes));
        expect(acmPassage($role))->toBe(0);
    }
    expect(acmCourriels())->toBe(['80'])->and(acmCloches())->toBe(1);

    acmDepense($ws, 2);
    acmPassage($role);
    Carbon::setTestNow(now()->addHour());
    acmPassage($role);
    expect(acmCourriels())->toBe(['80', '100']);

    Carbon::setTestNow(Carbon::parse('2027-01-03 10:00:00', 'Europe/Paris'));
    acmPassage($role);
    expect(acmCourriels())->toBe(['80', '100']);
    acmDepense($ws, 8);
    acmPassage($role);
    expect(acmCourriels())->toBe(['80', '100', '80']);
})->with(['proprio', 'app']);

test('plafond relevé en cours de mois : chaque plafond a ses propres alertes, sans répétition', function (string $role) {
    $ws = acmEspace(10);
    $passer = function () use ($role): void {
        acmPassage($role);
        acmPassage($role);
    };
    acmDepense($ws, 10);
    $passer();
    DB::table('workspaces')->where('id', $ws)->update(['cost_cap_eur' => 100]);
    $passer();
    expect(acmCourriels())->toBe(['100']);
    acmDepense($ws, 70);
    $passer();
    acmDepense($ws, 20);
    $passer();

    $titres = DB::table('notifications')->where('title', 'like', '%plafond%')->pluck('title')->implode("\n");
    expect(acmCourriels())->toBe(['100', '80', '100'])->and(acmCloches())->toBe(3)->and(acmIaCoupee($ws))->toBeTrue()
        ->and($titres)->toContain('100 % du plafond de 10,00 €')->toContain('80 % du plafond de 100,00 €')->toContain('100 % du plafond de 100,00 €');
})->with(['proprio', 'app']);

test('minuit le 1er pendant le passage : l’alerte garde le mois de la dépense lue, et janvier garde la sienne', function () {
    $ws = acmEspace(10);
    acmDepense($ws, 8);
    Carbon::setTestNow(Carbon::parse('2026-12-31 23:59:59', 'Europe/Paris'));
    $minuit = false;
    DB::listen(function ($requete) use (&$minuit): void {
        if (! $minuit && str_contains($requete->sql, 'pg_try_advisory_lock')) {
            $minuit = true;
            Carbon::setTestNow(Carbon::parse('2027-01-01 00:00:01', 'Europe/Paris'));
        }
    });
    acmPassage();
    expect($minuit)->toBeTrue()->and(DB::table('audit_logs')->where('event_type', 'llm.alerte_cout')->value('path'))->toStartWith('llm/cout/2026-12/')
        ->and(DB::table('notifications')->where('title', 'like', '%plafond%')->value('title'))->toContain('12/2026');

    acmDepense($ws, 8);
    acmPassage();
    expect(acmCourriels())->toBe(['80', '80']);
});

test('tout calcul de la dépense IA du mois est cité par DepenseMoisLlm', function () {
    $calculs = [];
    foreach (File::allFiles(app_path()) as $fichier) {
        $code = $fichier->getContents();
        if (str_contains($code, "'llm_usage'") && str_contains($code, 'startOfMonth()') && preg_match("/sum\('cost_eur'\)/", $code) === 1) {
            $calculs[] = $fichier->getFilenameWithoutExtension();
        }
    }
    expect($calculs)->toContain('ClassementLlm', 'DepenseMoisLlm');
    $source = (string) file_get_contents(app_path('Services/LLM/DepenseMoisLlm.php'));
    foreach ($calculs as $classe) {
        expect($source)->toContain($classe);
    }
});

test('deux espaces au même palier : chacun son alerte', function () {
    acmDepense(acmEspace(10), 8);
    acmDepense(acmEspace(20), 17);
    acmPassage();
    acmPassage();

    expect(acmCourriels())->toBe(['80', '80']);
});

test('alerte non partie : retentée dès le passage suivant, sans refaire sonner la cloche', function (array $panne, int $cloches) {
    $avant = config()->all();
    acmDepense(acmEspace(10), 8);
    config($panne);
    acmPassage();
    acmPassage();
    expect(acmCourriels())->toBe([])->and(acmCloches())->toBe($cloches);

    config(['mail.default' => $avant['mail']['default'], 'alertes.actif' => true]);
    acmPassage();
    acmPassage();
    expect(acmCourriels())->toBe(['80'])->and(acmCloches())->toBe(1);
})->with([
    'serveur de courriel en panne' => [['mail.default' => 'panne'], 1],
    'transport `log` : rien ne part' => [['mail.default' => 'log'], 1],
    'alertes éteintes' => [['alertes.actif' => false], 0],
]);

test('un autre processus annonce déjà cet espace : rien ne part en double, et le verrou est rendu ensuite', function () {
    $ws = acmEspace(10);
    acmDepense($ws, 8);
    $autre = DB::connection('pgsql_owner');
    $cle = 'llm.alerte_cout:' . $ws;
    $autre->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$cle]);
    try {
        expect(acmPassage())->toBe(0)->and(acmCourriels())->toBe([])->and(acmCloches())->toBe(0);
    } finally {
        $autre->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$cle]);
    }
    acmPassage();
    expect(acmCourriels())->toBe(['80'])
        ->and($autre->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS libre', [$cle])->libre)->toBeTrue();
    $autre->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$cle]);
});
