<?php

use App\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/* CRM v2 · L8-07 — empreinte d'IP des connexions gardée 12 mois, puis NULL. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'UTC'));
    $this->espace = eicEspace();
});

afterEach(fn () => Carbon::setTestNow());

function eicEspace(): string
{
    $id = (string) Str::uuid();
    Workspace::create(['id' => $id, 'slug' => 'eic-' . substr($id, 0, 8), 'name' => 'WS', 'settings' => []]);

    return $id;
}

function eicLigne(string $espace, Carbon $date, string $action = 'connexion'): int
{
    return (int) DB::table('business_events')->insertGetId([
        'workspace_id' => $espace, 'action' => $action, 'resource_type' => 'user', 'resource_id' => '42', 'created_at' => $date,
        'context' => json_encode(['methode' => 'mot_de_passe', 'appareil' => 'Firefox sur Windows', 'empreinte_ip' => 'abcdef0123456789']),
    ]);
}

/** @return array<string, mixed> */
function eicContexte(int $id): array
{
    return json_decode((string) DB::table('business_events')->where('id', $id)->value('context'), true);
}

/** Vrai si la base refuse l'écriture ; le point de sauvegarde garde la transaction du test utilisable. */
function eicRefuse(int $id, string $set): bool
{
    try {
        DB::transaction(fn () => DB::update("UPDATE business_events SET {$set} WHERE id = ?", [$id]));
    } catch (QueryException) {
        return true;
    }

    return false;
}

test('au-delà de 12 mois l’empreinte passe à NULL ; la ligne et le reste du contexte demeurent', function () {
    $vieille = eicLigne($this->espace, now()->subMonths(12)->subSecond());
    $limite = eicLigne($this->espace, now()->subMonths(12));
    $autreEspace = eicLigne(eicEspace(), now()->subMonths(20));
    $autreAction = eicLigne($this->espace, now()->subMonths(20), 'zz.test');

    // Sous le rôle applicatif (celui de la production) : la RLS s'applique, espace par espace.
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    $code = Artisan::call('rgpd:empreintes-ip-connexions');
    DB::statement('RESET ROLE');

    expect($code)->toBe(0)
        ->and(DB::table('business_events')->count())->toBe(4)
        ->and(eicContexte($vieille))->toEqual(['methode' => 'mot_de_passe', 'appareil' => 'Firefox sur Windows', 'empreinte_ip' => null])
        ->and(eicContexte($autreEspace)['empreinte_ip'])->toBeNull()
        ->and(eicContexte($limite)['empreinte_ip'])->toBe('abcdef0123456789')
        ->and(eicContexte($autreAction)['empreinte_ip'])->toBe('abcdef0123456789');

    // Second passage : plus rien à écrire.
    Artisan::call('rgpd:empreintes-ip-connexions');
    expect(Artisan::output())->toContain(' 0 mises à NULL');
});

test('la durée vient de la configuration ; une durée invalide n’efface rien', function () {
    // Convertie : l'environnement (`.env`) donne le texte '12', le défaut l'entier 12.
    expect((int) config('crm.journaux.empreinte_ip_mois'))->toBe(12);
    $id = eicLigne($this->espace, now()->subMonths(4));

    foreach (['', 'abc', 0, -1] as $invalide) {
        config(['crm.journaux.empreinte_ip_mois' => $invalide]);
        expect(Artisan::call('rgpd:empreintes-ip-connexions'))->toBe(1);
    }
    expect(eicContexte($id)['empreinte_ip'])->toBe('abcdef0123456789');

    config(['crm.journaux.empreinte_ip_mois' => '3']);
    expect(Artisan::call('rgpd:empreintes-ip-connexions'))->toBe(0)
        ->and(eicContexte($id)['empreinte_ip'])->toBeNull();
});

test('l’essai à blanc compte sans rien écrire', function () {
    $id = eicLigne($this->espace, now()->subMonths(13));

    expect(Artisan::call('rgpd:empreintes-ip-connexions', ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain(' 1 à mettre à NULL')
        ->and(eicContexte($id)['empreinte_ip'])->toBe('abcdef0123456789');
});

// Le seul changement de contexte accepté est « empreinte_ip → null », sur une connexion, sans rien d'autre.
const EIC_EFFACER = "context = jsonb_set(context, '{empreinte_ip}', 'null'::jsonb)";

test('le déclencheur accepte la seule mise à NULL de l’empreinte et refuse tout le reste', function () {
    $id = eicLigne($this->espace, now()->subMonths(13));
    $refus = [
        "context = jsonb_set(context, '{empreinte_ip}', '\"autre\"')",
        "context = context - 'empreinte_ip'",
        "context = jsonb_set(context, '{methode}', '\"autre\"')",
        "context = jsonb_set(context, '{empreinte_ip}', 'null'::jsonb) || '{\"methode\":\"autre\"}'",
        "context = jsonb_set(context, '{empreinte_ip}', 'null'::jsonb) || '{\"ajout\":1}'",
        'context = NULL',
        EIC_EFFACER . ", action = 'zz.test'",
        EIC_EFFACER . ", resource_id = '43'",
        EIC_EFFACER . ", created_at = created_at + interval '1 second'",
    ];
    foreach ($refus as $set) {
        expect(eicRefuse($id, $set))->toBeTrue($set);
    }
    expect(eicContexte($id)['empreinte_ip'])->toBe('abcdef0123456789')
        ->and(eicRefuse(eicLigne($this->espace, now(), 'zz.test'), EIC_EFFACER))->toBeTrue();

    // Effacer est accepté ; remettre une empreinte ne l'est plus.
    expect(eicRefuse($id, EIC_EFFACER))->toBeFalse()
        ->and(eicContexte($id))->toEqual(['methode' => 'mot_de_passe', 'appareil' => 'Firefox sur Windows', 'empreinte_ip' => null])
        ->and(eicRefuse($id, "context = jsonb_set(context, '{empreinte_ip}', '\"abcdef0123456789\"')"))->toBeTrue();
});

test('retour de 000750 : la règle de L8-01 revient, la commande échoue bruyamment ; nouvel aller : elle passe', function () {
    $migration = require database_path('migrations/2026_12_22_000750_business_events_empreinte_ip_effacable.php');
    $id = eicLigne($this->espace, now()->subMonths(13));
    Log::spy();

    $migration->down();
    expect(Artisan::call('rgpd:empreintes-ip-connexions'))->toBe(1)
        ->and(eicContexte($id)['empreinte_ip'])->toBe('abcdef0123456789')
        ->and(eicRefuse($id, "resource_id = '43'"))->toBeFalse();
    Log::shouldHaveReceived('critical')->once();

    $migration->up();
    $migration->up();
    expect(Artisan::call('rgpd:empreintes-ip-connexions'))->toBe(0)
        ->and(eicContexte($id)['empreinte_ip'])->toBeNull();
    $conf = DB::selectOne("SELECT array_to_string(proconfig, ',') AS c FROM pg_proc WHERE proname = 'business_events_ajout_seul'")->c;
    expect($conf)->toContain('search_path=pg_catalog, public');
});
