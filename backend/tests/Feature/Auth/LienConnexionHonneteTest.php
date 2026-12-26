<?php

/** n10 — la réponse dit si le serveur envoie des courriels ; jamais si l'adresse a un compte. Adresses inventées (`.test`). */

use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\BancMicroCrm as Banc;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->connue = Banc::compte(Banc::espace())->email;
});

function lchDemander(string $route, string $adresse): string
{
    RateLimiter::clear('magic-link:127.0.0.1');
    RateLimiter::clear('password-reset:127.0.0.1');

    return (string) Banc::sousRls(fn () => test()->postJson('/api/v1/auth/' . $route, ['email' => $adresse]))->assertOk()->getContent();
}

test('n10 — courriels éteints : la réponse le dit, la même pour une adresse connue et inconnue', function (string $route, array $reglage) {
    config($reglage + ['mail.auth_mailer' => 'array']);

    $connue = lchDemander($route, $this->connue);
    expect($connue)->toBe(lchDemander($route, 'personne@exemple.test'))->and(json_decode($connue, true))->toBe(['sent' => true, 'courriels_actifs' => false]);
})->with([
    'lien, réglage de la recette' => ['magic-link', ['crm.mock_mode' => true, 'crm.mock_mail' => false]],
    'mot de passe oublié' => ['password/forgot', ['crm.mock_mode' => true, 'crm.mock_mail' => true]],
]);

test('n10 — courriels allumés (boîte de test) : même réponse aussi, et le lien part vraiment', function () {
    config(['crm.mock_mode' => false, 'crm.mock_mail' => false, 'mail.auth_mailer' => 'array']);
    Mail::mailer('array')->getSymfonyTransport()->flush();

    $connue = lchDemander('magic-link', $this->connue);
    expect($connue)->toBe(lchDemander('magic-link', 'personne@exemple.test'))->and(json_decode($connue, true)['courriels_actifs'])->toBeTrue()
        ->and(count(Mail::mailer('array')->getSymfonyTransport()->messages()))->toBe(1);
});

test('n10 — envoi en panne : la réponse ne change pas', function () {
    config(['crm.mock_mode' => false, 'crm.mock_mail' => false, 'mail.auth_mailer' => 'transport-absent']);

    expect(lchDemander('magic-link', $this->connue))->toBe(lchDemander('magic-link', 'personne@exemple.test'));
});

test('n10 — demandes trop nombreuses pour un compte : même réponse', function () {
    config(['crm.mock_mode' => true, 'crm.auth_limiteur_compte' => true, 'crm.auth_limite_compte_essais' => 1]);

    expect(lchDemander('magic-link', $this->connue))->toBe(lchDemander('magic-link', $this->connue));
});
