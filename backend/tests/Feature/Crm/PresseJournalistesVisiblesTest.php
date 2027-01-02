<?php

/**
 * `crm:presse:importer` : le journaliste NOMMÉ entre aussi dans `journalists`, relié à son contact, pour être vu à l'écran
 * Journalistes et sur la fiche du média. Données FICTIVES (dépôt public).
 */

use App\Crm\Emails\VerificationEmail;
use App\Models\User;
use App\Support\ListeSuppression;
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

const PJV_EMAIL = 'zoe@zz-gazette.example.invalid';
const PJV_E164 = '+33199000042';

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
function pjvImporter(array $journaliste = [], array $ligne = [], array $options = []): string
{
    $chemin = (string) tempnam(sys_get_temp_dir(), 'zz-pjv-');
    file_put_contents($chemin, json_encode($ligne + [
        'identifiant' => 'presse:zz:vis-1', 'nom' => 'ZZ Gazette fictive', 'type' => 'presse_quotidien', 'departement' => '69',
        'journaliste' => $journaliste + [
            'prenom' => 'Zoe', 'nom' => 'ZZVISIBLE', 'fonction' => 'Rédactrice', 'rubrique' => 'économie', 'email' => PJV_EMAIL,
            'acces' => 'email_redaction', 'telephone' => '01 99 00 00 42', 'linkedin' => 'https://www.linkedin.com/in/zz-zoe-fictive',
        ],
    ], JSON_UNESCAPED_UNICODE) . "\n");
    Artisan::call('crm:presse:importer', ['file' => $chemin] + $options);
    $sortie = Artisan::output();
    @unlink($chemin);

    return $sortie;
}

/** @return array{creees: int, completees: int, ecartees: int} */
function pjvCompteurs(string $sortie): array
{
    $valeurs = [];
    foreach (['creees', 'completees', 'ecartees'] as $cle) {
        preg_match('/\|\s*journalistes_lignes_' . $cle . '\s*\|\s*(\d+)\s*\|/', $sortie, $m);
        expect($m)->not->toBeEmpty("Compteur « journalistes_lignes_{$cle} » absent de la sortie.");
        $valeurs[$cle] = (int) $m[1];
    }

    return $valeurs;
}

/** @return list<array<string, mixed>> */
function pjvLignes(): array
{
    return DB::table('journalists')->orderBy('id')->get()->map(static fn (stdClass $l): array => (array) $l)->all();
}

/** L'état d'un import d'AVANT cette règle : le contact existe, aucune ligne `journalists`. */
function pjvCommeAvant(): void
{
    DB::table('journalists')->delete();
}

function pjvCompte(TestCase $test, string $espace, string $role): void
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

test('un journaliste nomme a sa ligne, reliee au contact et au media ; rejouer ne change rien et aucun nom ne sort', function () {
    $sortie = pjvImporter();

    $contact = DB::table('contacts')->sole();
    $ligne = DB::table('journalists')->sole();
    expect($ligne->contact_id)->toBe($contact->id)
        ->and($ligne->media_id)->toBe(DB::table('media')->sole()->id)
        ->and([$ligne->first_name, $ligne->last_name, $ligne->role, $ligne->beat])->toBe(['Zoe', 'ZZVISIBLE', 'Rédactrice', 'économie'])
        ->and([$ligne->email, $ligne->phone, $ligne->acces, $ligne->linkedin_slug])->toBe([PJV_EMAIL, PJV_E164, 'email_redaction', 'zz-zoe-fictive'])
        ->and($ligne->harmonise_le)->not->toBeNull()
        ->and($contact->external_ref)->toBeNull()
        ->and(pjvCompteurs($sortie))->toBe(['creees' => 1, 'completees' => 0, 'ecartees' => 0])
        ->and($sortie)->not->toContain('ZZVISIBLE')->not->toContain(PJV_EMAIL);

    $avant = pjvLignes();

    expect(pjvCompteurs(pjvImporter()))->toBe(['creees' => 0, 'completees' => 0, 'ecartees' => 0])
        ->and(pjvLignes())->toBe($avant);
});

test('une coordonnee que le contact ne porte pas n est pas sur la ligne', function () {
    pjvImporter(['acces' => null]);

    $ligne = DB::table('journalists')->sole();
    expect([$ligne->email, $ligne->phone])->toBe([null, null]);
});

test('une ligne existante est completee, jamais remplacee', function () {
    pjvImporter(['telephone' => null]);
    DB::table('journalists')->update(['role' => 'Fonction saisie', 'beat' => null]);

    $sortie = pjvImporter();

    $ligne = DB::table('journalists')->sole();
    expect([$ligne->role, $ligne->beat, $ligne->phone])->toBe(['Fonction saisie', 'économie', PJV_E164])
        ->and(pjvCompteurs($sortie)['creees'])->toBe(0);
});

test('les personnes deja importees sont rattrapees en rejouant le meme fichier', function () {
    pjvImporter();
    pjvCommeAvant();
    $contacts = DB::table('contacts')->get()->all();

    expect(pjvCompteurs(pjvImporter()))->toBe(['creees' => 1, 'completees' => 0, 'ecartees' => 0])
        ->and(DB::table('contacts')->get()->all())->toEqual($contacts)
        ->and(pjvCompteurs(pjvImporter()))->toBe(['creees' => 0, 'completees' => 0, 'ecartees' => 0])
        ->and(DB::table('journalists')->count())->toBe(1);
});

test('ni ligne pour une personne opposee, retiree, a la corbeille ou effacee', function (Closure $geste) {
    pjvImporter();
    pjvCommeAvant();
    $geste();
    $avant = pjvLignes();

    $sortie = pjvImporter();

    expect(pjvLignes())->toBe($avant)
        ->and(pjvCompteurs($sortie))->toBe(['creees' => 0, 'completees' => 0, 'ecartees' => 1]);
})->with([
    'adresse opposee' => [fn () => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(PJV_EMAIL), 'scope' => 'business', 'source' => 'essai', 'created_at' => now()])],
    'opposition presse' => [fn () => DB::table('contacts')->update(['metadata' => json_encode(['opposition_presse_le' => '2027-01-01'])])],
    'corbeille' => [fn () => DB::table('contacts')->update(['deleted_at' => now()])],
    'retiree' => [fn () => DB::table('contacts')->delete()],
]);

test('une ligne effacee dans la console ne revient pas', function () {
    pjvImporter();
    DB::table('journalists')->update(['deleted_at' => now(), 'opt_out' => true]);
    $avant = pjvLignes();

    $sortie = pjvImporter();

    expect(pjvLignes())->toBe($avant)->and(pjvCompteurs($sortie)['ecartees'])->toBe(1);
});

test('en cas de doute entre homonymes, rien n est cree ni fusionne', function (Closure $preparer) {
    pjvImporter();
    pjvCommeAvant();
    $preparer($this->espace, (int) DB::table('media')->value('id'));
    $avant = pjvLignes();

    $sortie = pjvImporter();

    expect(pjvLignes())->toBe($avant)
        ->and(pjvCompteurs($sortie))->toBe(['creees' => 0, 'completees' => 0, 'ecartees' => 1]);
})->with([
    'homonyme a une autre adresse' => [fn (string $ws, int $media) => DB::table('journalists')->insert([
        'workspace_id' => $ws, 'media_id' => $media, 'first_name' => 'Zoe', 'last_name' => 'ZZVISIBLE', 'email' => 'autre@zz-gazette.example.invalid', 'source' => 'console',
    ])],
    'deux homonymes' => [fn (string $ws, int $media) => DB::table('journalists')->insert([
        ['workspace_id' => $ws, 'media_id' => $media, 'first_name' => 'Zoe', 'last_name' => 'ZZVISIBLE', 'source' => 'console'],
        ['workspace_id' => $ws, 'media_id' => $media, 'first_name' => 'ZOE', 'last_name' => 'Zzvisible', 'source' => 'console'],
    ])],
    'meme adresse, autre nom' => [fn (string $ws, int $media) => DB::table('journalists')->insert([
        'workspace_id' => $ws, 'media_id' => $media, 'first_name' => 'Ali', 'last_name' => 'ZZAUTRE', 'email' => PJV_EMAIL, 'source' => 'console',
    ])],
]);

test('une ligne unique de meme nom, sans lien ni adresse contraire, est reliee et completee', function () {
    pjvImporter();
    pjvCommeAvant();
    DB::table('journalists')->insert(['workspace_id' => $this->espace, 'media_id' => DB::table('media')->value('id'),
        'first_name' => 'Zoe', 'last_name' => 'ZZVISIBLE', 'source' => 'console']);

    $sortie = pjvImporter();

    $ligne = DB::table('journalists')->sole();
    expect($ligne->contact_id)->toBe(DB::table('contacts')->sole()->id)
        ->and([$ligne->email, $ligne->source])->toBe([PJV_EMAIL, 'console'])
        ->and(pjvCompteurs($sortie))->toBe(['creees' => 0, 'completees' => 1, 'ecartees' => 0]);
});

test('une meme personne dans deux medias : une ligne par media, reliee au contact de ce media', function () {
    pjvImporter();
    $sortie = pjvImporter(ligne: ['identifiant' => 'presse:zz:vis-2', 'nom' => 'ZZ Autre Gazette']);

    $paires = DB::table('journalists as j')->join('media as m', 'm.id', '=', 'j.media_id')
        ->join('contacts as c', 'c.id', '=', 'j.contact_id')->whereColumn('c.company_id', 'm.company_id')->count();
    expect(DB::table('journalists')->count())->toBe(2)
        ->and($paires)->toBe(2)
        ->and(pjvCompteurs($sortie)['creees'])->toBe(1);
});

test('un podcast ne cree aucune ligne, et --dry-run n ecrit rien', function () {
    $sortie = pjvImporter(['telephone' => null], ['type' => 'podcast']);
    expect(DB::table('journalists')->count())->toBe(0)
        ->and(pjvCompteurs($sortie))->toBe(['creees' => 0, 'completees' => 0, 'ecartees' => 0]);

    $blanc = pjvImporter(ligne: ['identifiant' => 'presse:zz:vis-3', 'nom' => 'ZZ Feuille'], options: ['--dry-run' => true]);

    expect(DB::table('journalists')->count())->toBe(0)
        ->and(pjvCompteurs($blanc)['creees'])->toBe(1);
});

test('crm:presse:harmoniser ne cree ensuite aucun second contact', function (?string $acces) {
    pjvImporter(['acces' => $acces]);
    if ($acces === null) {
        // Le contact a reçu une adresse par ailleurs : la ligne la porte sans porte d'accès.
        DB::table('contacts')->update(['email' => PJV_EMAIL]);
    }
    $contacts = DB::table('contacts')->get()->all();
    $fiches = DB::table('companies')->count();

    Artisan::call('crm:presse:harmoniser');
    Artisan::call('crm:presse:harmoniser');

    expect(DB::table('contacts')->get()->all())->toEqual($contacts)
        ->and(DB::table('companies')->count())->toBe($fiches)
        ->and(DB::table('journalists')->count())->toBe(1)
        ->and(pjvCompteurs(pjvImporter(['acces' => $acces]))['creees'])->toBe(0);
})->with(['adresse de redaction' => ['email_redaction'], 'sans porte' => [null]]);

test('la liste et la fiche du media la montrent ; masquage et opposition inchanges', function () {
    pjvImporter();
    $urls = ['/api/v1/journalists?filter[personne_reelle]=tous', '/api/v1/media/' . DB::table('media')->value('id')];

    pjvCompte($this, $this->espace, 'owner');
    foreach ($urls as $url) {
        expect($this->getJson($url)->assertOk()->getContent())->toContain('ZZVISIBLE')->toContain(PJV_EMAIL)->toContain(PJV_E164);
    }

    pjvCompte($this, $this->espace, 'viewer');
    foreach ($urls as $url) {
        expect($this->getJson($url)->assertOk()->getContent())->toContain('ZZVISIBLE')->not->toContain(PJV_EMAIL)->not->toContain(PJV_E164);
    }

    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(PJV_EMAIL), 'scope' => 'business', 'source' => 'essai', 'created_at' => now()]);
    expect((bool) DB::table('journalists')->value('opt_out'))->toBeTrue();
});

test('aucune campagne ni segment ne change : memes destinataires avec et sans les lignes', function () {
    pjvImporter(ligne: ['email_redaction' => 'redaction@zz-gazette.example.invalid']);
    pjvCommeAvant();
    // L'adresse est vérifiée : le témoin doit figurer parmi les destinataires.
    DB::table('contacts')->update(['metadata' => DB::raw('metadata || ' . DB::getPdo()->quote((string) json_encode(['email_verification' => [
        'statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte(PJV_EMAIL), 'type' => 'nominatif',
    ]])) . '::jsonb')]);
    $etat = static function (): array {
        $sortie = (string) tempnam(sys_get_temp_dir(), 'zz-pjv-dest-');
        expect(Artisan::call('crm:campagne:destinataires', ['segment' => 'presse', 'sortie' => $sortie]))->toBe(0);
        $destinataires = (string) file_get_contents($sortie);
        @unlink($sortie);

        return [
            $destinataires,
            DB::table('contacts')->orderBy('id')->get()->all(),
            DB::table('company_tag')->orderBy('company_id')->orderBy('tag_id')->get(['company_id', 'tag_id'])->all(),
        ];
    };
    $avant = $etat();
    expect($avant[0])->toContain(PJV_EMAIL);

    pjvImporter(ligne: ['email_redaction' => 'redaction@zz-gazette.example.invalid']);

    expect(DB::table('journalists')->count())->toBe(1)->and($etat())->toEqual($avant);
});
