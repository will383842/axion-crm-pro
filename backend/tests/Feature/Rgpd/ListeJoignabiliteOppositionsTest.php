<?php

/**
 * R11 bis : la liste des entreprises filtrée par joignabilité tient compte des oppositions arrivées depuis le dernier calcul. Fixtures FICTIVES.
 */

use App\Crm\Emails\VerificationEmail;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-joignables');
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'ljo-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
});

function ljoOppose(string $email): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($email), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
}

/** @return array<string, string> */
function ljoVerifiee(string $e): array
{
    return ['statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte($e), 'type' => 'generique'];
}

/** @param  array<string, mixed>  $attrs  Fiche « e-mail vérifié valide » à boîte générale vérifiée. */
function ljoFiche(string $ws, string $nom, array $attrs = []): int
{
    $e = 'contact@' . Str::slug($nom) . '.example.test';

    return F::fiche($ws, $nom, $attrs + ['email_generic' => $e, 'joignabilite' => Joignabilite::EMAIL_VALIDE,
        'signals' => json_encode(['email_generic_verification' => ljoVerifiee($e)])]);
}

/** @return list<string> */
function ljoNoms(object $t, string $etats): array
{
    $noms = array_column($t->getJson("/api/v1/companies?vue=liste&filter[joignabilite]={$etats}&per_page=100")->assertOk()->json('data'), 'denomination');
    sort($noms);

    return $noms;
}

test('adresse opposée depuis le calcul : la fiche sort du filtre « e-mail valide », une autre adresse valide la garde', function () {
    ljoFiche($this->ws, 'ZZ LIBRE');
    ljoFiche($this->ws, 'ZZ OPPOSEE');
    ljoFiche($this->ws, 'ZZ EXCLUE', ['siren' => '941000201']);
    $autre = ljoFiche($this->ws, 'ZZ AUTRE');
    F::contact($this->ws, $autre, 'Ada', 'A', ['email' => 'ada@zz-autre.example.test', 'joignabilite' => Joignabilite::EMAIL_VALIDE,
        'metadata' => json_encode(['email_verification' => ljoVerifiee('ada@zz-autre.example.test')])]);
    $personne = F::fiche($this->ws, 'ZZ PERSONNE', ['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    F::contact($this->ws, $personne, 'Bob', 'B', ['email' => 'bob@zz-personne.example.test', 'joignabilite' => Joignabilite::EMAIL_VALIDE]);
    foreach (['contact@zz-opposee.example.test', 'contact@zz-autre.example.test', 'bob@zz-personne.example.test'] as $e) {
        ljoOppose($e);
    }
    WorkspaceContext::run($this->ws, fn () => NePasDemarcher::exclureSansFin($this->ws, '941000201'));

    expect(ljoNoms($this, 'email_valide'))->toBe(['ZZ AUTRE', 'ZZ LIBRE'])
        ->and(ljoNoms($this, 'email_valide,sans_contact'))->toBe(['ZZ AUTRE', 'ZZ LIBRE'])
        ->and(DB::table('companies')->where('id', $personne)->value('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE)
        ->and($this->getJson('/api/v1/companies?vue=liste')->assertOk()->json('data'))->toHaveCount(5);
});

test('numéro opposé : la fiche sort du filtre « avec téléphone », un autre numéro libre la garde', function () {
    $n = static fn (int $i): string => '+3319900' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
    $sans = ['joignabilite' => Joignabilite::SANS_EMAIL_AVEC_TELEPHONE];
    F::fiche($this->ws, 'ZZ LIBRE', $sans + ['phone' => $n(1)]);
    F::fiche($this->ws, 'ZZ OPPOSE', $sans + ['phone' => $n(2)]);
    $deux = F::fiche($this->ws, 'ZZ DEUX', $sans + ['phone' => $n(3)]);
    F::contact($this->ws, $deux, 'Ada', 'A', ['phone' => $n(4)]);
    F::opposerNumero($this->ws, $n(2));
    F::opposerNumero($this->ws, $n(3));

    expect(ljoNoms($this, 'sans_email_avec_telephone'))->toBe(['ZZ DEUX', 'ZZ LIBRE']);
});

test('le nombre de requêtes ne grandit pas avec le nombre de lignes', function () {
    $compter = function (): int {
        Cache::flush(); // le total de la liste est mis en cache : les deux mesures le recomptent
        DB::flushQueryLog();
        DB::enableQueryLog();
        ljoNoms($this, 'email_valide');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    ljoFiche($this->ws, 'ZZ UNE');
    ljoOppose('contact@zz-une.example.test');
    $compter(); // premier appel : permissions mises en cache
    $un = $compter();
    foreach (range(1, 30) as $i) {
        ljoFiche($this->ws, "ZZ F{$i}");
    }
    expect($compter())->toBeLessThanOrEqual($un + 1);
});

test('oppositions illisibles : aucune fiche n’est dite joignable', function () {
    ljoFiche($this->ws, 'ZZ LIBRE');
    DB::statement('ALTER TABLE envoi_oppositions_registre RENAME TO zz_registre');

    $r = $this->getJson('/api/v1/companies?vue=liste&filter[joignabilite]=email_valide')->assertOk();
    expect($r->json('data'))->toBe([])->and($r->json('degraded'))->toBeTrue();
});
