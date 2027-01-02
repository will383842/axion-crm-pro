<?php

/**
 * `crm:presse:importer` : le téléphone publié d'un journaliste (`journaliste.telephone`) et la fonction confirmée
 * (`journaliste.fonction_confirmee`). Données FICTIVES (dépôt public).
 */

use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const PTJ_NUMERO = '01 99 00 00 42';
const PTJ_E164 = '+33199000042';
const PTJ_AVANT = 'Journaliste (à vérifier)';

beforeEach(function () {
    config(['crm.scrape_funnel.validate_mx' => false, 'crm.ingest.business_workspace' => 'axion-ia']);
    $this->espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    if (! DB::table('workspaces')->where('id', $this->espace)->exists()) {
        DB::table('workspaces')->insert([
            'id' => $this->espace, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}',
            'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $this->seed(ScrapingSourcesSeeder::class);
});

/**
 * @param  array<string, mixed>  $journaliste
 * @param  array<string, mixed>  $ligne
 * @param  array<string, mixed>  $options
 */
function ptjImporter(array $journaliste = [], array $ligne = [], array $options = []): string
{
    $chemin = (string) tempnam(sys_get_temp_dir(), 'zz-ptj-');
    file_put_contents($chemin, json_encode($ligne + [
        'identifiant' => 'presse:zz:tel-1', 'nom' => 'ZZ Gazette fictive', 'type' => 'presse_quotidien', 'departement' => '69',
        'journaliste' => $journaliste + [
            'prenom' => 'Zoe', 'nom' => 'ZZTELEPHONE', 'fonction' => 'Rédactrice', 'acces' => 'email_redaction',
        ],
    ], JSON_UNESCAPED_UNICODE) . "\n");
    Artisan::call('crm:presse:importer', ['file' => $chemin] + $options);
    $sortie = Artisan::output();
    @unlink($chemin);

    return $sortie;
}

function ptjCompteur(string $sortie, string $cle): int
{
    preg_match('/\|\s*' . preg_quote($cle, '/') . '\s*\|\s*(\d+)\s*\|/', $sortie, $m);
    expect($m)->not->toBeEmpty("Compteur « {$cle} » absent de la sortie.");

    return (int) $m[1];
}

function ptjContact(): ?stdClass
{
    return DB::table('contacts')->where('last_name', 'ZZTELEPHONE')->whereNull('deleted_at')->first();
}

function ptjCompte(TestCase $test, string $espace, string $role): void
{
    $utilisateur = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Console',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    $test->seed(PermissionsAndRolesSeeder::class);
    app(PermissionRegistrar::class)->setPermissionsTeamId($espace);
    $utilisateur->assignRole($role);
    $test->actingAs($utilisateur);
}

/** La fiche et son média existent, avec un journaliste de la console relié à un contact de même nom. */
function ptjRelie(string $espace): int
{
    ptjImporter();
    $contact = ptjContact();

    return (int) DB::table('journalists')->insertGetId([
        'workspace_id' => $espace, 'company_id' => $contact->company_id, 'contact_id' => $contact->id,
        'first_name' => 'Zoe', 'last_name' => 'ZZTELEPHONE', 'source' => 'console', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

// ── Téléphone ───────────────────────────────────────────────────────────

test('le numero publie est pose, normalise, sur le contact et sur le journaliste relie ; un second passage ne change rien', function () {
    $j = ptjRelie($this->espace);

    $sortie = ptjImporter(['telephone' => PTJ_NUMERO]);

    expect(ptjContact()->phone)->toBe(PTJ_E164)
        ->and(DB::table('journalists')->where('id', $j)->value('phone'))->toBe(PTJ_E164)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_poses'))->toBe(1)
        ->and($sortie)->not->toContain('ZZTELEPHONE')->not->toContain('99 00 00')->not->toContain(PTJ_E164);

    $avant = [ptjContact(), DB::table('journalists')->where('id', $j)->first()];
    $encore = ptjImporter(['telephone' => PTJ_NUMERO]);

    expect([ptjContact(), DB::table('journalists')->where('id', $j)->first()])->toEqual($avant)
        ->and(ptjCompteur($encore, 'telephones_journalistes_poses'))->toBe(0);
});

test('sans acces email_redaction, ou illisible, le numero est compte et non ecrit', function (?string $acces, string $numero, string $compteur) {
    $sortie = ptjImporter(['telephone' => $numero, 'acces' => $acces]);

    expect(ptjContact()->phone)->toBeNull()
        ->and(ptjCompteur($sortie, $compteur))->toBe(1);
})->with([
    'sans acces' => [null, PTJ_NUMERO, 'telephones_journalistes_retenus_par_acces'],
    'autre acces' => ['redaction_prod', PTJ_NUMERO, 'telephones_journalistes_retenus_par_acces'],
    'illisible' => ['email_redaction', 'le standard', 'telephones_journalistes_illisibles'],
]);

test('un numero oppose empeche l ecriture', function () {
    DB::table('opt_out')->insert(['phone' => PTJ_E164, 'scope' => 'business', 'source' => 'essai', 'created_at' => now()]);

    $sortie = ptjImporter(['telephone' => PTJ_NUMERO]);

    expect(DB::table('contacts')->whereNotNull('phone')->count())->toBe(0)
        ->and(ptjCompteur($sortie, 'personnes_opposees'))->toBe(1);
});

test('une personne retiree ne revient pas avec son numero', function () {
    ptjImporter();
    DB::table('contacts')->where('id', ptjContact()->id)->delete();

    $sortie = ptjImporter(['telephone' => PTJ_NUMERO]);

    expect(ptjContact())->toBeNull()
        ->and(ptjCompteur($sortie, 'personnes_retirees_ignorees'))->toBe(1);
});

test('un numero present n est jamais remplace', function () {
    ptjImporter(['telephone' => '01 99 00 00 77']);

    $sortie = ptjImporter(['telephone' => PTJ_NUMERO]);

    expect(ptjContact()->phone)->toBe('+33199000077')
        ->and(ptjCompteur($sortie, 'telephones_journalistes_deja_presents'))->toBe(1)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_poses'))->toBe(0);
});

test('un podcast ne recoit jamais le numero : la ligne est rejetee', function () {
    $sortie = ptjImporter(['telephone' => PTJ_NUMERO], ['type' => 'podcast']);

    expect(ptjContact())->toBeNull()
        ->and($sortie)->toContain('journaliste_invalide : 1');

    // La même ligne avec un numéro vide est acceptée : seul le numéro fait rejeter.
    $vide = ptjImporter(['telephone' => null], ['type' => 'podcast']);

    expect($vide)->not->toContain('journaliste_invalide')
        ->and(ptjContact())->not->toBeNull()
        ->and(ptjContact()->phone)->toBeNull();
});

test('le refus d etre appele d une personne ferme l ecriture d un nouveau numero', function (bool $autreFiche) {
    config(['crm.person_key.secret' => 'cle-fictive-de-test-0123456789-abcdef']);
    $email = ['email' => 'zoe@zz-gazette.example.invalid'];
    ptjImporter($email);
    DB::table('contacts')->where('id', ptjContact()->id)->update(['metadata' => json_encode(['telephone_ecarte_le' => '2027-01-01'])]);
    $registre = DB::table('opt_out')->count();

    $sortie = ptjImporter($email + ['telephone' => PTJ_NUMERO], $autreFiche ? ['identifiant' => 'presse:zz:tel-2', 'nom' => 'ZZ Autre Gazette'] : []);

    expect(DB::table('contacts')->whereNotNull('phone')->count())->toBe(0)
        ->and(DB::table('opt_out')->count())->toBe($registre)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_non_poses_refus_appel'))->toBe(1)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_poses'))->toBe(0);
})->with(['contact existant' => [false], 'nouvelle fiche, meme adresse' => [true]]);

test('sans adresse dans la ligne, le numero n est pas ecrit sur un homonyme qui en a une', function (?string $email) {
    ptjImporter(['email' => 'zoe@zz-gazette.example.invalid']);
    DB::table('contacts')->where('id', ptjContact()->id)->update(['external_ref' => 'journaliste:12']);

    $sortie = ptjImporter(['telephone' => PTJ_NUMERO] + ($email === null ? [] : ['email' => $email]));

    expect(DB::table('contacts')->whereNotNull('phone')->count())->toBe(0)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_non_poses_homonyme'))->toBe(1)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_poses'))->toBe(0);
})->with(['sans adresse' => [null], 'adresse illisible' => ['pas-une-adresse']]);

test('le numero n est jamais ecrit sur la fiche d un homonyme ou d une autre personne', function (array $autre) {
    ptjImporter($autre);

    $sortie = ptjImporter(['telephone' => PTJ_NUMERO, 'email' => 'zoe@zz-gazette.example.invalid']);

    expect(DB::table('contacts')->whereNotNull('phone')->count())->toBe(0)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_poses'))->toBe(0);
})->with([
    'homonyme avec une autre adresse' => [['email' => 'autre@zz-gazette.example.invalid']],
    'meme adresse, autre personne' => [['prenom' => 'Ali', 'nom' => 'ZZAUTRE', 'email' => 'zoe@zz-gazette.example.invalid']],
]);

test('le numero est visible sur la fiche et la liste, masque sans le droit', function () {
    $j = ptjRelie($this->espace);
    ptjImporter(['telephone' => PTJ_NUMERO]);
    $urls = ['/api/v1/contacts/' . ptjContact()->id, "/api/v1/journalists/{$j}", '/api/v1/journalists?filter[personne_reelle]=tous'];

    ptjCompte($this, $this->espace, 'owner');
    foreach ($urls as $url) {
        expect($this->getJson($url)->assertOk()->getContent())->toContain(PTJ_E164);
    }

    ptjCompte($this, $this->espace, 'viewer');
    foreach ($urls as $url) {
        expect($this->getJson($url)->assertOk()->getContent())->not->toContain(PTJ_E164);
    }
});

test('--dry-run n ecrit rien', function () {
    ptjImporter(['fonction' => PTJ_AVANT]);
    $avant = [ptjContact(), DB::table('business_events')->count()];

    $sortie = ptjImporter(['telephone' => PTJ_NUMERO, 'fonction_confirmee' => true], options: ['--dry-run' => true]);

    expect([ptjContact(), DB::table('business_events')->count()])->toEqual($avant)
        ->and(ptjCompteur($sortie, 'telephones_journalistes_poses'))->toBe(1)
        ->and(ptjCompteur($sortie, 'fonctions_confirmees'))->toBe(1);
});

// ── Fonction confirmée ──────────────────────────────────────────────────

test('une fonction a verifier venue de l import est remplacee, avec une trace ; un second passage ne change rien', function () {
    ptjImporter(['fonction' => PTJ_AVANT]);

    $sortie = ptjImporter(['fonction' => 'Rédactrice en chef', 'fonction_confirmee' => true]);

    $traces = DB::table('business_events')->where('action', 'contact.fonction_confirmee');
    expect(ptjContact()->role)->toBe('Rédactrice en chef')
        ->and(ptjCompteur($sortie, 'fonctions_confirmees'))->toBe(1)
        ->and($traces->count())->toBe(1)
        ->and((string) json_encode($traces->first()))->not->toContain('ZZTELEPHONE')->not->toContain('chef');

    $encore = ptjImporter(['fonction' => 'Rédactrice en chef', 'fonction_confirmee' => true]);

    expect(ptjCompteur($encore, 'fonctions_confirmees'))->toBe(0)
        ->and(ptjCompteur($encore, 'fonctions_gardees'))->toBe(0)
        ->and(DB::table('business_events')->where('action', 'contact.fonction_confirmee')->count())->toBe(1);
});

test('dans le doute la fonction reste, et c est compte', function (array $colonnes, array $fichier) {
    ptjImporter(['fonction' => PTJ_AVANT]);
    if ($colonnes !== []) {
        DB::table('contacts')->where('id', ptjContact()->id)->update($colonnes);
    }
    $avant = ptjContact()->role;

    $sortie = ptjImporter($fichier + ['fonction' => 'Rédactrice en chef', 'fonction_confirmee' => true]);

    expect(ptjContact()->role)->toBe($avant)
        ->and(ptjCompteur($sortie, 'fonctions_confirmees'))->toBe(0)
        ->and(ptjCompteur($sortie, 'fonctions_gardees'))->toBe(1);
})->with([
    'modifiee a la main' => [['field_origins' => '{"role": "declared"}'], []],
    'sans la mention' => [['role' => 'Journaliste'], []],
    'contact venu d ailleurs' => [['discovery_source' => 'console'], []],
    'journaliste harmonise' => [['external_ref' => 'journaliste:1'], []],
    'fichier lui-meme a verifier' => [[], ['fonction' => 'Rédactrice (à vérifier)']],
]);

test('sans fonction_confirmee la fonction reste, et une valeur non booleenne rejette la ligne', function () {
    ptjImporter(['fonction' => PTJ_AVANT]);

    ptjImporter(['fonction' => 'Rédactrice en chef']);
    $sortie = ptjImporter(['fonction' => 'Rédactrice en chef', 'fonction_confirmee' => 'oui']);

    expect(ptjContact()->role)->toBe(PTJ_AVANT)
        ->and($sortie)->toContain('type_de_valeur_invalide : 1');
});

test('la fonction est lue sous verrou avant d etre confirmee', function () {
    ptjImporter(['fonction' => PTJ_AVANT]);
    $lectures = [];
    DB::listen(static function ($q) use (&$lectures): void {
        if (str_contains($q->sql, '"field_origins"') && str_contains($q->sql, '"discovery_source"') && str_starts_with($q->sql, 'select')) {
            $lectures[] = $q->sql;
        }
    });

    ptjImporter(['fonction' => 'Rédactrice en chef', 'fonction_confirmee' => true]);

    expect(array_values(array_filter($lectures, static fn (string $sql): bool => str_contains($sql, '"role"') && str_ends_with($sql, 'for update'))))->not->toBeEmpty();
});
