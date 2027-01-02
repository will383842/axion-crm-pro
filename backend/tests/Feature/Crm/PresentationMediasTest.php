<?php

/** Lot 4a — la liste des médias avec `vue=fiches` : coordonnées de la page seulement, refus des filtres sans le droit. Données FICTIVES. */

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Sites\SiteFiable;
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
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-pm', 'name' => 'Espace', 'settings' => []])->id;
    $this->actingAs(pmActeur($this->espace, 'admin'));
});

afterEach(fn () => Carbon::setTestNow());

function pmActeur(string $espace, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => password_hash('MotDePasseDeTest2027!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

/** @param array<string, mixed> $champs */
function pmMedia(string $espace, string $nom, array $champs = []): int
{
    return (int) DB::table('media')->insertGetId($champs + ['workspace_id' => $espace, 'name' => $nom, 'media_type' => 'radio',
        'source' => 'saisie', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
}

function pmOpposerAdresse(string $adresse): void
{
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', $adresse), 'scope' => 'business', 'source' => 'site', 'created_at' => now()]);
}

function pmOpposerNumero(string $numero): void
{
    DB::table('opt_out')->insert(['phone' => $numero, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
}

/** @return array<string, array<string, mixed>> les lignes de la liste, par nom */
function pmListe(string $requete = 'vue=fiches'): array
{
    return collect(test()->getJson("/api/v1/media?{$requete}")->assertOk()->json('data'))->keyBy('name')->all();
}

it('sans « vue=fiches », la ligne est la même qu’avant', function () {
    pmMedia($this->espace, 'ZZ Radio', ['email' => 'redaction@zz.example.test', 'phone' => '01 99 00 00 01']);
    $ligne = pmListe('per_page=25')['ZZ Radio'];
    expect($ligne)->not->toHaveKeys(['canaux', 'principal', 'contact_pris', 'animateur'])
        ->and($ligne['email'])->toBe('redaction@zz.example.test')->and($ligne['phone'])->toBe('01 99 00 00 01');
});

it('rend les coordonnées de la page dans « canaux » seulement, avec le contact pris', function () {
    $id = pmMedia($this->espace, 'ZZ Radio', ['email' => 'redaction@zz.example.test', 'phone' => '01 99 00 00 01', 'website' => 'https://zz.example.test']);
    pmMedia($this->espace, 'ZZ Vide');
    $this->postJson('/api/v1/crm/contacts-pris', ['sujet' => 'media', 'id' => $id])->assertStatus(201);
    $lignes = pmListe();
    expect($lignes['ZZ Radio']['canaux'])->toBe([
        'site' => ['etat' => 'ouvert', 'valeur' => 'https://zz.example.test', 'a_verifier' => true],
        'telephone' => ['etat' => 'ouvert', 'valeur' => '01 99 00 00 01'],
        'email' => ['etat' => 'ouvert', 'valeur' => 'redaction@zz.example.test'],
    ])->and($lignes['ZZ Radio'])->not->toHaveKeys(['email', 'phone', 'socials'])
        ->and($lignes['ZZ Radio']['principal'])->toBeNull()
        ->and($lignes['ZZ Radio']['contact_pris']['par_moi'])->toBeTrue()
        ->and($lignes['ZZ Vide']['contact_pris'])->toBeNull()
        ->and($lignes['ZZ Vide']['canaux']['email'])->toBe(['etat' => 'absent']);
});

it('ne met nulle part dans la réponse une coordonnée opposée', function () {
    pmMedia($this->espace, 'ZZ Opposé', ['email' => 'stop@zz.example.test', 'socials' => json_encode(['x' => 'stop@zz.example.test'])]);
    pmMedia($this->espace, 'ZZ Numéro', ['phone' => '+33199000002', 'email' => 'libre@zz.example.test']);
    pmOpposerAdresse('stop@zz.example.test');
    pmOpposerNumero('+33199000002');
    $reponse = $this->getJson('/api/v1/media?vue=fiches')->assertOk();
    expect($reponse->getContent())->not->toContain('stop@zz.example.test')->not->toContain('199000002');
    $lignes = collect($reponse->json('data'))->keyBy('name');
    expect($lignes['ZZ Opposé']['canaux']['email'])->toBe(['etat' => 'oppose'])
        ->and($lignes['ZZ Numéro']['canaux']['telephone'])->toBe(['etat' => 'oppose'])
        ->and($lignes['ZZ Numéro']['canaux']['email']['etat'])->toBe('ouvert');
});

it('dit « inconnu », sans valeur, quand les oppositions sont illisibles', function () {
    pmMedia($this->espace, 'ZZ Radio', ['email' => 'redaction@zz.example.test']);
    DB::statement('ALTER TABLE envoi_oppositions RENAME TO envoi_oppositions_absente');
    $reponse = $this->getJson('/api/v1/media?vue=fiches')->assertOk();
    expect($reponse->json('data.0.canaux.email'))->toBe(['etat' => 'inconnu'])->and($reponse->getContent())->not->toContain('redaction@zz');
});

it('pour un compte limité : « masque », aucune valeur, même absente', function () {
    pmMedia($this->espace, 'ZZ Radio', ['email' => 'redaction@zz.example.test', 'phone' => '01 99 00 00 01']);
    $this->actingAs(pmActeur($this->espace, 'viewer'));
    $reponse = $this->getJson('/api/v1/media?vue=fiches')->assertOk();
    expect($reponse->json('data.0.canaux.email'))->toBe(['etat' => 'masque'])
        ->and($reponse->json('data.0.canaux.telephone'))->toBe(['etat' => 'masque'])
        ->and($reponse->json('data.0.canaux.site'))->toBe(['etat' => 'absent'])
        ->and($reponse->getContent())->not->toContain('@zz.example.test')->not->toContain('99 00');
});

it('refuse à un compte limité les filtres de coordonnées, sur la liste, l’export et les nombres', function (string $filtre) {
    pmMedia($this->espace, 'ZZ Radio', ['email' => 'redaction@zz.example.test']);
    $this->actingAs(pmActeur($this->espace, 'viewer'));
    $this->getJson("/api/v1/media?vue=fiches&{$filtre}")->assertOk()->assertJsonPath('indice', 'filtre_refuse')
        ->assertJsonPath('data', [])->assertJsonPath('meta.total', null);
    $this->getJson("/api/v1/media/stats?vue=fiches&{$filtre}")->assertOk()->assertJsonPath('indice', 'filtre_refuse')->assertJsonPath('total', null);
    $this->actingAs(pmActeur($this->espace, 'operator'));
    $this->getJson("/api/v1/media?vue=fiches&{$filtre}")->assertOk()->assertJsonMissingPath('indice');
})->with(['filter[a_email]=1', 'filter[a_telephone]=1', 'filter[youtube]=1', 'filter[linkedin]=1', 'filter[coordonnee]=1']);

it('refuse aussi l’export filtré sur une coordonnée (422), et garde l’ancien filtre sans « vue »', function () {
    $u = pmActeur($this->espace, 'viewer');
    $u->givePermissionTo('data.export');
    $this->actingAs($u);
    $this->getJson('/api/v1/media/export?filter[a_email]=1')->assertStatus(422)->assertJsonPath('indice', 'filtre_refuse');
    $this->getJson('/api/v1/media?filter[youtube]=1')->assertOk()->assertJsonMissingPath('indice')->assertJsonPath('meta.total', 0);
});

it('« a un e-mail » et « a un téléphone » : la liste et l’export retirent les mêmes lignes fermées', function () {
    pmMedia($this->espace, 'ZZ Libre', ['email' => 'libre@zz.example.test', 'phone' => '01 99 00 00 01']);
    pmMedia($this->espace, 'ZZ Opposé', ['email' => 'stop@zz.example.test', 'phone' => '+33199000002']);
    pmMedia($this->espace, 'ZZ Vide');
    pmOpposerAdresse('stop@zz.example.test');
    pmOpposerNumero('+33199000002');
    expect(array_keys(pmListe('vue=fiches&filter[a_email]=1')))->toBe(['ZZ Libre'])
        ->and(array_keys(pmListe('filter[a_telephone]=1')))->toBe(['ZZ Libre']);
    foreach (['a_email', 'a_telephone'] as $filtre) {
        $csv = $this->get("/api/v1/media/export?filter[{$filtre}]=1")->assertOk()->streamedContent();
        expect($csv)->toContain('ZZ Libre')->not->toContain('ZZ Opposé')->not->toContain('ZZ Vide');
    }
});

it('fait le même nombre de requêtes pour 1 et pour 50 lignes', function () {
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->getJson('/api/v1/media?vue=fiches&per_page=100')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    pmMedia($this->espace, 'ZZ 0', ['email' => 'a0@zz.example.test', 'phone' => '01 99 00 01 00']);
    $compter(); // premier appel : droits et réglages mis en mémoire
    $un = $compter();
    for ($i = 1; $i < 50; $i++) {
        pmMedia($this->espace, "ZZ {$i}", ['email' => "a{$i}@zz.example.test", 'phone' => sprintf('01 99 00 01 %02d', $i)]);
    }
    expect($compter())->toBe($un);
});

it('avec « vue=fiches », la ligne ne porte pas la note de l’e-mail, qui dirait qu’une adresse existe', function () {
    pmMedia($this->espace, 'ZZ Radio', ['email' => 'stop@zz.example.test', 'email_confidence' => 'A']);
    $this->actingAs(pmActeur($this->espace, 'viewer'));
    expect(pmListe()['ZZ Radio'])->not->toHaveKey('email_confidence');
    pmOpposerAdresse('stop@zz.example.test');
    $this->actingAs(pmActeur($this->espace, 'admin'));
    expect(pmListe()['ZZ Radio'])->not->toHaveKey('email_confidence')
        ->and(pmListe()['ZZ Radio']['canaux']['email'])->toBe(['etat' => 'oppose'])
        // Sans « vue=fiches », la ligne est inchangée.
        ->and(pmListe('per_page=25')['ZZ Radio']['email_confidence'])->toBe('A');
});

it('avec « vue=fiches », refuse à un compte limité les filtres qui trahissent un e-mail', function (string $filtre) {
    pmMedia($this->espace, 'ZZ Radio', ['email' => 'redaction@zz.example.test', 'email_confidence' => 'A']);
    $u = pmActeur($this->espace, 'viewer');
    $u->givePermissionTo('data.export');
    $this->actingAs($u);
    $this->getJson("/api/v1/media?vue=fiches&{$filtre}")->assertOk()->assertJsonPath('indice', 'filtre_refuse')->assertJsonPath('meta.total', null);
    $this->getJson("/api/v1/media/stats?vue=fiches&{$filtre}")->assertOk()->assertJsonPath('indice', 'filtre_refuse')->assertJsonPath('total', null);
    $this->getJson("/api/v1/media/export?vue=fiches&{$filtre}")->assertStatus(422)->assertJsonPath('indice', 'filtre_refuse');
    $this->getJson("/api/v1/media?{$filtre}")->assertOk()->assertJsonMissingPath('indice');
    $this->getJson("/api/v1/media/stats?{$filtre}")->assertOk()->assertJsonMissingPath('indice');
    $this->actingAs(pmActeur($this->espace, 'operator'));
    $this->getJson("/api/v1/media?vue=fiches&{$filtre}")->assertOk()->assertJsonMissingPath('indice');
})->with(['filter[has_email]=1', 'filter[has_email]=0', 'filter[email_confidence]=A']);

it('avec « vue=fiches », ne dit pas à un compte limité combien de médias ont un e-mail', function () {
    pmMedia($this->espace, 'ZZ Radio', ['email' => 'redaction@zz.example.test']);
    $this->getJson('/api/v1/media/stats?vue=fiches')->assertOk()->assertJsonPath('avec_email', 1);
    $this->actingAs(pmActeur($this->espace, 'viewer'));
    $this->getJson('/api/v1/media/stats?vue=fiches')->assertOk()->assertJsonPath('avec_email', null)->assertJsonPath('total', 1);
    $this->getJson('/api/v1/media/stats')->assertOk()->assertJsonPath('avec_email', 1);
});

it('garde chaque espace chez lui, même quand un média pointe la fiche d’un autre', function () {
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-pm-2', 'name' => 'Autre', 'settings' => []])->id;
    $ailleurs = (int) DB::table('companies')->insertGetId(['workspace_id' => $autre, 'siren' => '999000111', 'denomination' => 'ZZ Ailleurs']);
    pmMedia($this->espace, 'ZZ Ici', ['email' => 'redaction@zz.example.test', 'company_id' => $ailleurs]);
    pmMedia($autre, 'ZZ Là-bas', ['email' => 'autre@zz.example.test']);
    $lignes = pmListe();
    expect(array_keys($lignes))->toBe(['ZZ Ici'])->and($lignes['ZZ Ici']['canaux']['email']['etat'])->toBe('ouvert');
});

it('ferme l’e-mail d’un site deviné non vérifié, et tout un média dont la fiche liée est « ne pas démarcher »', function () {
    $fiche = (int) DB::table('companies')->insertGetId(['workspace_id' => $this->espace, 'siren' => '999000222', 'denomination' => 'ZZ Éditeur']);
    pmMedia($this->espace, 'ZZ Lié', ['email' => 'lie@zz.example.test', 'phone' => '01 99 00 00 01', 'company_id' => $fiche]);
    pmMedia($this->espace, 'ZZ Deviné', ['email' => 'devine@zz.example.test', 'website' => 'https://devine.example.test',
        'website_method' => SiteFiable::PREFIXE_DEVINE]);
    NePasDemarcher::recevoir($this->espace, [['siren' => '999000222', 'siret' => null, 'fin_le' => null]]);
    $lignes = pmListe();
    expect($lignes['ZZ Lié']['canaux']['email'])->toBe(['etat' => 'oppose'])
        ->and($lignes['ZZ Lié']['canaux']['telephone'])->toBe(['etat' => 'oppose'])
        ->and($lignes['ZZ Deviné']['canaux']['email'])->toBe(['etat' => 'inconnu']);
});
