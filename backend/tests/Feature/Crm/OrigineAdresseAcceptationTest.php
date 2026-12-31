<?php

declare(strict_types=1);

use App\Crm\Propositions\Propositions;
use App\Models\User;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * ACCEPTER une adresse générale proposée d'après une page lue passe par LA MÊME RÈGLE que les autres voies : l'origine « site vérifié »
 * n'est notée que si elle l'admet. Aucun réseau, données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = F::espace('zz-accepte');
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
});

afterEach(fn () => Carbon::setTestNow());

function oaaFiche(string $ws, array $marqueur = []): int
{
    return F::fiche($ws, 'ZZ ACCEPTE', ['website' => 'https://zz-accepte.example/', 'email_generic' => null,
        'metadata' => json_encode(['site_entreprise' => $marqueur + ['statut' => 'verifie', 'url' => 'https://zz-accepte.example/', 'preuve' => 'siren-mentions', 'le' => '2026-10-05']])]);
}

/** Propose l'adresse lue sur `$page`, puis l'accepte deux jours plus tard. */
function oaaAccepter(string $ws, int $id, ?string $page): void
{
    $propositions = app(Propositions::class);
    expect($propositions->proposerAutomatisme($ws, Propositions::ENTREPRISE, $id, 'email_generic', 'contact@zz-accepte.example', Propositions::ORIGINE_SITE_VERIFIE, $page))
        ->toBe(Propositions::PROPOSEE);
    Carbon::setTestNow(now()->addDays(2));
    $p = (int) DB::table('propositions_champs')->where('entite_id', $id)->value('id');
    $vue = Propositions::empreinte(Propositions::ENTREPRISE, DB::table('companies')->where('id', $id)->first(), 'email_generic');
    $propositions->accepter($ws, $p, User::create(['id' => (string) Str::uuid(), 'email' => 'zz-accepte@exemple.test', 'name' => 'Compte Test', 'password_hash' => 'x', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]), $vue);
}

/** @return array{email: ?string, origine: ?string, trace: ?array<string, string>} */
function oaaLu(int $id): array
{
    $f = DB::table('companies')->where('id', $id)->first(['email_generic', 'field_origins', 'signals']);

    return ['email' => $f->email_generic, 'origine' => json_decode((string) $f->field_origins, true)['email_generic'] ?? null,
        'trace' => json_decode((string) $f->signals, true)['adresse_lue'] ?? null];
}

it('site prouvé, page de ce site : l’origine est notée, datée de la LECTURE', function () {
    $id = oaaFiche($this->ws);

    oaaAccepter($this->ws, $id, 'https://zz-accepte.example/contact');

    expect(oaaLu($id))->toMatchArray(['email' => 'contact@zz-accepte.example', 'origine' => 'site-verifie'])
        ->and(oaaLu($id)['trace'])->toMatchArray(['page' => 'https://zz-accepte.example/contact', 'le' => '2026-10-06', 'empreinte' => ListeSuppression::empreinte('contact@zz-accepte.example')]);
});

it('la règle dit non : l’adresse est écrite, sans l’origine « site »', function (array $marqueur, ?string $page) {
    $id = oaaFiche($this->ws, $marqueur);

    oaaAccepter($this->ws, $id, $page);

    expect(oaaLu($id))->toMatchArray(['email' => 'contact@zz-accepte.example', 'origine' => 'collected']);
})->with([
    'preuve qui n’est pas le SIREN' => [['preuve' => 'annuaire-service-public'], 'https://zz-accepte.example/contact'],
    'site à revérifier' => [['statut' => 'a-verifier'], 'https://zz-accepte.example/contact'],
    'page d’un autre domaine' => [[], 'https://zz-autre.example/contact'],
    'page non gardée' => [[], null],
]);
