<?php

/** Lot 4c — les journalistes avec `vue=fiches` : coordonnées de la page, filtres téléphone et LinkedIn, nombres des cases. Données FICTIVES. */

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'UTC'));
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-pj', 'name' => 'Espace', 'settings' => []])->id;
    $this->actingAs(pjActeur($this->espace, 'admin'));
});

afterEach(fn () => Carbon::setTestNow());

function pjActeur(string $espace, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => password_hash('MotDePasseDeTest2027!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

/** @param array<string, mixed> $champs */
function pjPersonne(string $espace, string $nom, array $champs = []): int
{
    return (int) DB::table('journalists')->insertGetId($champs + ['workspace_id' => $espace, 'first_name' => 'Camille', 'last_name' => $nom,
        'source' => 'saisie', 'created_at' => now(), 'updated_at' => now()]);
}

function pjOpposer(string $adresse): void
{
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', $adresse), 'scope' => 'business', 'source' => 'site', 'created_at' => now()]);
}

/** @return array<string, array<string, mixed>> */
function pjListe(string $suite = ''): array
{
    return collect(test()->getJson("/api/v1/journalists?vue=fiches&per_page=100{$suite}")->assertOk()->json('data'))->keyBy('last_name')->all();
}

it('sans « vue=fiches », la réponse est la même qu’avant', function () {
    pjPersonne($this->espace, 'Exemple', ['email' => 'camille@zz.example.test']);
    $reponse = $this->getJson('/api/v1/journalists')->assertOk()->assertJsonMissingPath('meta.stats.cas');
    expect($reponse->json('data.0'))->not->toHaveKeys(['canaux', 'contact_pris'])->and($reponse->json('data.0.email'))->toBe('camille@zz.example.test');
});

it('rend téléphone, LinkedIn et e-mail dans « canaux » seulement, le média compris', function () {
    $media = (int) DB::table('media')->insertGetId(['workspace_id' => $this->espace, 'name' => 'ZZ Radio', 'media_type' => 'radio',
        'email' => 'redaction@zz.example.test', 'created_at' => now(), 'updated_at' => now()]);
    $id = pjPersonne($this->espace, 'Exemple', ['media_id' => $media, 'email' => 'camille@zz.example.test', 'phone' => '01 99 00 00 01', 'linkedin_slug' => 'zz-camille']);
    $this->postJson('/api/v1/crm/contacts-pris', ['sujet' => 'journaliste', 'id' => $id])->assertStatus(201);
    $reponse = $this->getJson('/api/v1/journalists?vue=fiches&include=media')->assertOk();
    expect($reponse->json('data.0.canaux'))->toBe([
        'telephone' => ['etat' => 'ouvert', 'valeur' => '01 99 00 00 01'],
        'linkedin' => ['etat' => 'ouvert', 'valeur' => 'https://www.linkedin.com/in/zz-camille'],
        'email' => ['etat' => 'ouvert', 'valeur' => 'camille@zz.example.test'],
    ])->and($reponse->json('data.0'))->not->toHaveKeys(['email', 'phone', 'socials', 'linkedin_slug'])
        ->and($reponse->json('data.0.media.name'))->toBe('ZZ Radio')
        ->and($reponse->json('data.0.contact_pris.par_moi'))->toBeTrue()
        ->and($reponse->getContent())->not->toContain('redaction@zz');
});

it('ne met nulle part les coordonnées d’une personne opposée, par sa fiche, son adresse ou son profil', function () {
    pjPersonne($this->espace, 'Fiche', ['opt_out' => true, 'email' => 'fiche@zz.example.test', 'phone' => '01 99 00 00 02']);
    pjPersonne($this->espace, 'Adresse', ['email' => 'stop@zz.example.test', 'phone' => '01 99 00 00 03', 'linkedin_slug' => 'zz-adresse']);
    pjPersonne($this->espace, 'Profil', ['email' => 'profil@zz.example.test', 'linkedin_slug' => 'zz-profil']);
    pjOpposer('stop@zz.example.test');
    app(RegistreOppositionLinkedin::class)->inscrire($this->espace, 'https://www.linkedin.com/in/zz-profil', 'refus fictif', 'essai', 'manuel');
    $reponse = $this->getJson('/api/v1/journalists?vue=fiches')->assertOk();
    foreach (['fiche@zz', 'stop@zz', 'profil@zz', 'zz-adresse', 'zz-profil', '99 00 00'] as $valeur) {
        expect($reponse->getContent())->not->toContain($valeur);
    }
    foreach ($reponse->json('data') as $ligne) {
        expect(array_unique(array_column($ligne['canaux'], 'etat')))->toBe(['oppose']);
    }
});

it('« a un téléphone » et « a un LinkedIn » : la liste et l’export retirent les mêmes personnes fermées', function () {
    pjPersonne($this->espace, 'Libre', ['phone' => '01 99 00 00 01', 'linkedin_slug' => 'zz-libre']);
    pjPersonne($this->espace, 'Refus', ['email' => 'stop@zz.example.test', 'phone' => '01 99 00 00 02', 'linkedin_slug' => 'zz-refus']);
    pjPersonne($this->espace, 'Sans');
    pjOpposer('stop@zz.example.test');
    foreach (['a_telephone', 'a_linkedin'] as $filtre) {
        expect(array_keys(pjListe("&filter[{$filtre}]=1")))->toBe(['Libre']);
        $csv = $this->get("/api/v1/journalists/export?filter[{$filtre}]=1")->assertOk()->streamedContent();
        expect($csv)->toContain('Libre')->not->toContain('Refus')->not->toContain('Sans');
    }
});

it('refuse à un compte limité les filtres de coordonnées, sur la liste et l’export', function (string $filtre) {
    pjPersonne($this->espace, 'Exemple', ['phone' => '01 99 00 00 01', 'linkedin_slug' => 'zz-camille']);
    $limite = pjActeur($this->espace, 'viewer');
    $limite->givePermissionTo('data.export');
    $this->actingAs($limite);
    $this->getJson("/api/v1/journalists?vue=fiches&{$filtre}")->assertOk()->assertJsonPath('indice', 'filtre_refuse')->assertJsonPath('meta.total', null);
    $this->getJson("/api/v1/journalists/export?{$filtre}")->assertStatus(422)->assertJsonPath('indice', 'filtre_refuse');
    $reponse = $this->getJson('/api/v1/journalists?vue=fiches')->assertOk();
    expect($reponse->json('data.0.canaux.telephone'))->toBe(['etat' => 'masque'])->and($reponse->getContent())->not->toContain('zz-camille');
})->with(['filter[a_telephone]=1', 'filter[a_linkedin]=1']);

it('donne pour chaque case le total de la liste ouverte sur cette case', function () {
    pjPersonne($this->espace, 'Avec', ['email' => 'a@zz.example.test']);
    pjPersonne($this->espace, 'Sans');
    pjPersonne($this->espace, 'Non', ['opt_out' => true, 'email' => 'n@zz.example.test']);
    pjPersonne($this->espace, 'Divers (feuilleton)', ['first_name' => 'France', 'last_name' => '3']);
    $cases = [
        'avec_email' => '&filter[has_email]=1', 'sans_email' => '&filter[has_email]=0&filter[opt_out]=0',
        'opposes' => '&filter[opt_out]=1', 'a_verifier' => '&filter[personne_reelle]=0', 'tous' => '',
    ];
    // Les nombres portent sur toute la base, quel que soit le filtre posé.
    $cas = $this->getJson('/api/v1/journalists?vue=fiches&filter[opt_out]=1')->assertOk()->json('meta.stats.cas');
    expect($cas)->toBe(['avec_email' => 2, 'sans_email' => 1, 'opposes' => 1, 'a_verifier' => 1, 'tous' => 3]);
    foreach ($cases as $case => $filtres) {
        expect($this->getJson("/api/v1/journalists?vue=fiches{$filtres}")->json('meta.total'))->toBe($cas[$case], $case);
    }
});

it('fait le même nombre de requêtes pour 1 et pour 50 personnes', function () {
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->getJson('/api/v1/journalists?vue=fiches&per_page=100')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $champs = fn (int $i): array => ['email' => "a{$i}@zz.example.test", 'phone' => sprintf('01 99 00 01 %02d', $i), 'linkedin_slug' => "zz-{$i}"];
    pjPersonne($this->espace, 'Personne', $champs(0));
    $compter();
    $un = $compter();
    for ($i = 1; $i < 50; $i++) {
        pjPersonne($this->espace, 'Personne', $champs($i));
    }
    expect($compter())->toBe($un);
});
