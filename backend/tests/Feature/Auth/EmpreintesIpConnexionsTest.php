<?php

use App\Models\Workspace;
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

/**
 * Exception PROPOSÉE au déclencheur de L8-01 (§2.2 du plan), posée ici pour la durée du test seulement.
 * Le déclencheur réel ne l'a PAS : voir le test « déclencheur réel » plus bas.
 */
function eicPoserExceptionProposee(): void
{
    $avant = (string) DB::selectOne("SELECT pg_get_functiondef('business_events_ajout_seul()'::regprocedure) AS d")->d;
    $apres = str_replace(
        'AND NEW.context IS NOT DISTINCT FROM OLD.context',
        "AND (NEW.context IS NOT DISTINCT FROM OLD.context
              OR (OLD.action = 'connexion' AND NEW.context = jsonb_set(OLD.context, '{empreinte_ip}', 'null'::jsonb, false)))",
        $avant,
    );
    expect($apres)->not->toBe($avant);
    DB::unprepared($apres);
}

test('au-delà de 12 mois l’empreinte passe à NULL ; la ligne et le reste du contexte demeurent', function () {
    eicPoserExceptionProposee();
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
    eicPoserExceptionProposee();
    expect(config('crm.journaux.empreinte_ip_mois'))->toBe(12);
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

// État RÉEL tant que L8-01 n'a pas l'exception : ce test rougira le jour où elle sera posée. Il faudra
// alors retirer eicPoserExceptionProposee() et jouer les tests ci-dessus sur le déclencheur réel.
test('déclencheur réel de L8-01 : la base refuse, la commande échoue bruyamment et rien ne change', function () {
    $id = eicLigne($this->espace, now()->subMonths(13));
    Log::spy();

    expect(Artisan::call('rgpd:empreintes-ip-connexions'))->toBe(1)
        ->and(eicContexte($id)['empreinte_ip'])->toBe('abcdef0123456789');
    Log::shouldHaveReceived('critical')->once();
});
