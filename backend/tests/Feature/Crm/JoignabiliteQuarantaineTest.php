<?php

/**
 * La joignabilité dit ce que dit l'envoi : quarantaine des sites devinés non vérifiés, adresses d'exemple.
 * Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Emails\VerificationEmail;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Sites\CandidatsSite;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-quarantaine');
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'jq-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
});

/** @return array<string, string> */
function jqVerifiee(string $e): array
{
    return ['statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte($e), 'type' => 'generique'];
}

/**
 * Une fiche à boîte générale vérifiée, dite « e-mail valide ».
 *
 * @param  array<string, mixed>  $attrs
 */
function jqFiche(string $ws, string $nom, string $email, array $attrs = []): int
{
    return F::fiche($ws, $nom, $attrs + ['email_generic' => $email, 'joignabilite' => Joignabilite::EMAIL_VALIDE,
        'signals' => json_encode(['email_generic_verification' => jqVerifiee($email)])]);
}

/** @param  array<string, mixed>  $attrs */
function jqPersonne(string $ws, int $fiche, string $email, array $attrs = []): int
{
    return F::contact($ws, $fiche, 'Ada', 'A', $attrs + ['email' => $email, 'joignabilite' => Joignabilite::EMAIL_VALIDE,
        'metadata' => json_encode(['email_verification' => jqVerifiee($email)])]);
}

/** @return array<string, string> un site deviné, non vérifié */
function jqDevine(string $domaine): array
{
    return ['website' => "https://www.{$domaine}", 'website_method' => 'guess_name'];
}

function jqApres(string $ws, int $id): string
{
    return Joignabilite::calculer($ws, [$id], 'business')['entreprises'][$id]['apres'];
}

test('site deviné non vérifié : la boîte générale vérifiée n est pas dite joignable ; vérifié, elle le redevient', function () {
    $devine = jqFiche($this->ws, 'ZZ DEVINE', 'contact@zz-devine.example.test', jqDevine('zz-devine.example.test'));
    $verifie = jqFiche($this->ws, 'ZZ PROUVE', 'contact@zz-prouve.example.test', jqDevine('zz-prouve.example.test')
        + ['metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie']])]);

    expect(jqApres($this->ws, $devine))->toBe(Joignabilite::EMAIL_NON_VERIFIE)
        ->and(jqApres($this->ws, $verifie))->toBe(Joignabilite::EMAIL_VALIDE);
});

test('une autre adresse saine de l entreprise garde l état vérifié ; une personne relevée sur le site ne le donne pas', function () {
    $saine = jqFiche($this->ws, 'ZZ SAINE', 'contact@zz-autre.example.test', jqDevine('zz-autre.example.test'));
    $ada = jqPersonne($this->ws, $saine, 'ada@zz-ailleurs.example.test', ['discovery_source' => 'import']);
    $site = jqFiche($this->ws, 'ZZ SITE', 'contact@zz-releve.example.test', jqDevine('zz-releve.example.test'));
    $bob = jqPersonne($this->ws, $site, 'bob@zz-tiers.example.test', ['discovery_source' => 'mentions-legales']);

    $calcul = Joignabilite::calculer($this->ws, [$saine, $site], 'business');

    expect($calcul['entreprises'][$saine]['apres'])->toBe(Joignabilite::EMAIL_VALIDE)
        ->and($calcul['personnes'][$ada]['apres'])->toBe(Joignabilite::EMAIL_VALIDE)
        ->and($calcul['entreprises'][$site]['apres'])->toBe(Joignabilite::EMAIL_NON_VERIFIE)
        ->and($calcul['personnes'][$bob]['apres'])->toBe(Joignabilite::EMAIL_NON_VERIFIE);
});

test('adresse d exemple : invalide, jamais joignable ; un refus l emporte sur tout', function () {
    $generique = jqFiche($this->ws, 'ZZ EXEMPLE', 'contact@entreprise.fr');
    $personne = F::fiche($this->ws, 'ZZ EXEMPLE P');
    jqPersonne($this->ws, $personne, 'ada@example.com');
    $opposee = jqFiche($this->ws, 'ZZ REFUS', 'contact@votredomaine.fr', jqDevine('zz-refus.example.test'));
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('contact@votredomaine.fr'), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    expect(jqApres($this->ws, $generique))->toBe(Joignabilite::EMAIL_INVALIDE)
        ->and(jqApres($this->ws, $personne))->toBe(Joignabilite::EMAIL_INVALIDE)
        ->and(jqApres($this->ws, $opposee))->toBe(Joignabilite::EMAIL_INTERDIT);
});

test('état enregistré avant la règle : la fiche et la liste filtrée disent la vérité sans recalcul', function () {
    $devine = jqFiche($this->ws, 'ZZ DEVINE', 'contact@zz-devine.example.test', jqDevine('zz-devine.example.test'));
    $exemple = jqFiche($this->ws, 'ZZ EXEMPLE', 'contact@entreprise.fr');
    jqFiche($this->ws, 'ZZ LIBRE', 'contact@zz-libre.example.test');
    $saine = jqFiche($this->ws, 'ZZ SAINE', 'contact@zz-autre.example.test', jqDevine('zz-autre.example.test'));
    jqPersonne($this->ws, $saine, 'ada@zz-ailleurs.example.test', ['discovery_source' => 'import']);

    $noms = array_column($this->getJson('/api/v1/companies?vue=liste&filter[joignabilite]=email_valide&per_page=100')->assertOk()->json('data'), 'denomination');
    sort($noms);

    expect($noms)->toBe(['ZZ LIBRE', 'ZZ SAINE'])
        ->and($this->getJson("/api/v1/companies/{$devine}")->assertOk()->json('joignabilite'))->toBe(Joignabilite::EMAIL_NON_VERIFIE)
        ->and($this->getJson("/api/v1/companies/{$exemple}")->assertOk()->json('joignabilite'))->toBe(Joignabilite::EMAIL_INVALIDE)
        ->and($this->getJson("/api/v1/companies/{$saine}")->assertOk()->json('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE)
        ->and(DB::table('companies')->where('id', $devine)->value('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE);
});

test('au doute : une entreprise sans adresse, avec un simple téléphone, n est pas dite « e-mail interdit »', function () {
    $tel = F::fiche($this->ws, 'ZZ TELEPHONE', ['phone' => '+33199000004', 'joignabilite' => Joignabilite::SANS_EMAIL_AVEC_TELEPHONE]);
    $mail = jqFiche($this->ws, 'ZZ MAIL', 'contact@zz-mail.example.test');

    Joignabilite::interdireAuDoute($this->ws, [$tel, $mail]);

    expect(DB::table('companies')->where('id', $tel)->value('joignabilite'))->toBe(Joignabilite::SANS_EMAIL_AVEC_TELEPHONE)
        ->and(DB::table('companies')->where('id', $mail)->value('joignabilite'))->toBe(Joignabilite::EMAIL_INTERDIT);
});

test('site trouvé par candidat : seules les adresses du domaine prouvé sont joignables', function () {
    $marqueur = ['site_entreprise' => ['statut' => 'trouve-verifie', 'origine' => CandidatsSite::ORIGINE, 'ancien' => ['url' => 'https://zz-ancien.example.test/']]];
    $site = ['website' => 'https://zz-neuf.example.test/', 'website_method' => 'guess', 'metadata' => json_encode($marqueur)];
    $prouvee = jqFiche($this->ws, 'ZZ PROUVEE', 'contact@zz-neuf.example.test', $site);
    $ancienne = jqFiche($this->ws, 'ZZ ANCIENNE', 'contact@zz-ancien.example.test', $site);

    expect(jqApres($this->ws, $prouvee))->toBe(Joignabilite::EMAIL_VALIDE)
        ->and(jqApres($this->ws, $ancienne))->toBe(Joignabilite::EMAIL_NON_VERIFIE);
});

test('même adresse, saine sur une fiche et en quarantaine sur une autre : non vérifiée sur les deux', function () {
    $saine = jqFiche($this->ws, 'ZZ SAINE', 'contact@zz-commune.example.test');
    $devine = jqFiche($this->ws, 'ZZ DEVINE', 'contact@zz-commune.example.test', jqDevine('zz-commune.example.test'));

    expect(jqApres($this->ws, $saine))->toBe(Joignabilite::EMAIL_NON_VERIFIE)
        ->and(jqApres($this->ws, $devine))->toBe(Joignabilite::EMAIL_NON_VERIFIE);
});

test('adresse d exemple : levée quand elle est sur le site prouvé de sa fiche', function () {
    $sans = jqFiche($this->ws, 'ZZ SANS SITE', 'contact@entreprise.fr');
    $prouve = jqFiche($this->ws, 'ZZ SON SITE', 'contact@societe.fr', ['website' => 'https://societe.fr/']);

    expect(jqApres($this->ws, $sans))->toBe(Joignabilite::EMAIL_INVALIDE)
        ->and(jqApres($this->ws, $prouve))->toBe(Joignabilite::EMAIL_VALIDE);
});

test('recalculerSeules écrit les fiches données, elles seules', function () {
    $donnee = jqFiche($this->ws, 'ZZ DONNEE', 'contact@zz-donnee.example.test', jqDevine('zz-donnee.example.test'));
    $autre = jqFiche($this->ws, 'ZZ AUTRE', 'contact@zz-autre.example.test', jqDevine('zz-autre.example.test'));

    WorkspaceContext::run($this->ws, fn () => Joignabilite::recalculerSeules($this->ws, [$donnee], 'business'));

    expect(DB::table('companies')->where('id', $donnee)->value('joignabilite'))->toBe(Joignabilite::EMAIL_NON_VERIFIE)
        ->and(DB::table('companies')->where('id', $autre)->value('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE);
});

test('export filtré sur « e-mail vérifié » : sans la fiche au site douteux, même avant recalcul', function () {
    jqFiche($this->ws, 'ZZ DOUTEUSE', 'contact@zz-devine.example.test', jqDevine('zz-devine.example.test'));
    jqFiche($this->ws, 'ZZ LIBRE', 'contact@zz-libre.example.test');

    $csv = $this->get('/api/v1/companies/export?filter[joignabilite]=email_valide')->assertOk()->streamedContent();

    expect($csv)->toContain('ZZ LIBRE')
        ->and($csv)->not->toContain('ZZ DOUTEUSE');
});

test('les libellés disent ce qui part', function () {
    expect(Joignabilite::LIBELLES[Joignabilite::EMAIL_VALIDE])->toBe('E-mail vérifié, site non douteux')
        ->and(Joignabilite::LIBELLES[Joignabilite::EMAIL_NON_VERIFIE])->toBe('Adresse ou site non vérifié : ne part pas');
});
