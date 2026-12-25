<?php

use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\Presse\TelephonePresse;
use App\Models\User;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprErasureService;
use App\Support\EligibiliteCampagne;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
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

/**
 * Le fixe d'une rédaction est opposé : fermé pour tous (registre), sans marquer la fiche presse des confrères, dont l'e-mail reste ouvert.
 * Seule la personne qui s'oppose est marquée. Données fictives.
 */
const PNP_FIXE = '01 99 00 00 70';

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.ingest.business_workspace' => 'axion-ia', 'crm.person_key.secret' => 'secret-de-test']);
    $this->ws = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    DB::table('workspaces')->insertOrIgnore(['id' => $this->ws, 'slug' => 'axion-ia', 'name' => 'Pnp', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->media = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'Media fictif', 'media_type' => 'presse_quotidien', 'media_family' => 'editorial', 'source' => 'cppap', 'enrich_status' => 'pending']);
});

function pnpJournaliste(string $prenom, array $champs = []): int
{
    return DB::table('journalists')->insertGetId($champs + ['workspace_id' => test()->ws, 'media_id' => test()->media, 'first_name' => $prenom, 'last_name' => 'Fictif',
        'phone' => PNP_FIXE, 'email' => strtolower($prenom) . '@redaction.example.test', 'source' => 'wikidata']);
}

function pnpContact(string $prenom, array $champs = []): int
{
    return DB::table('contacts')->insertGetId($champs + ['workspace_id' => test()->ws, 'first_name' => $prenom, 'last_name' => 'Fictif', 'phone' => PNP_FIXE,
        'email' => strtolower($prenom) . '@perso.example.test', 'legal_basis' => 'legitimate_interest_b2b',
        'company_id' => DB::table('companies')->insertGetId(['workspace_id' => test()->ws, 'denomination' => 'Fictive', 'siren' => (string) random_int(100000000, 999999999)])]);
}

/** Joué sous le rôle propriétaire, ou sous le rôle applicatif (cloisonné), dans la transaction du test. */
function pnpSous(string $role, Closure $geste): mixed
{
    return WorkspaceContext::run(test()->ws, static function () use ($role, $geste): mixed {
        if ($role === 'applicatif') {
            DB::statement('SET LOCAL ROLE axion_app');
        }
        $r = $geste();
        DB::statement('RESET ROLE');

        return $r;
    });
}

function pnpMarquee(int $id): bool
{
    return (bool) DB::table('journalists')->where('id', $id)->value('opt_out');
}

function pnpConsole(TestCase $test): void
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Console', 'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $test->ws, 'first_login_completed_at' => now()]);
    $test->seed(PermissionsAndRolesSeeder::class);
    app(PermissionRegistrar::class)->setPermissionsTeamId($test->ws);
    $u->assignRole('owner');
    $test->actingAs($u);
}

/** @return array<string, string> prénom => téléphone de l'export */
function pnpExport(TestCase $test): array
{
    $lignes = array_map(static fn (string $l): array => str_getcsv($l), explode("\n", trim(ltrim($test->get('/api/v1/journalists/export')->assertOk()->streamedContent(), "\xEF\xBB\xBF"))));

    return array_column(array_slice($lignes, 1), 5, 0);
}

dataset('roles', ['proprietaire', 'applicatif']);

test('A s’oppose : A seule est marquée ; le numéro des confrères est fermé, leur e-mail reste ouvert', function (string $voie, string $role) {
    [$a, $b] = [pnpJournaliste('Ada'), pnpJournaliste('Bob')];
    $relie = pnpJournaliste('Cleo', ['phone' => null, 'contact_id' => pnpContact('Cleo')]);
    pnpSous($role, static fn () => match ($voie) {
        'opposition' => app(DeduplicationService::class)->addOptOut('ada@redaction.example.test', PNP_FIXE, 'test'),
        'registre' => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('ada@redaction.example.test'), 'phone' => '+33199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]),
    });
    // Arrivent après le refus : par leur propre numéro, ou par celui de leur contact.
    $apres = pnpSous($role, static fn (): int => pnpJournaliste('Dan'));
    $apresRelie = pnpJournaliste('Eli', ['phone' => null, 'contact_id' => pnpContact('Eli')]);

    expect(array_map(pnpMarquee(...), [$a, $b, $relie, $apres, $apresRelie]))->toBe([true, false, false, false, false])
        ->and(pnpSous($role, static fn (): array => TelephonePresse::etats(test()->ws, DB::table('journalists')->orderBy('id')->get())))->toEqual([$a => 'oppose', $b => 'oppose', $relie => 'oppose', $apres => 'oppose', $apresRelie => 'oppose'])
        ->and(EligibiliteCampagne::peutRecevoir('ada@redaction.example.test'))->toBeFalse()->and(EligibiliteCampagne::peutRecevoir('bob@redaction.example.test'))->toBeTrue();
})->with(['opposition', 'registre'])->with('roles');

test('ce que la marque fermait reste fermé : toutes les écritures du numéro, dans l’export et sur la fiche', function (string $ecrit, string $oppose) {
    pnpConsole($this);
    $b = pnpJournaliste('Bob', ['phone' => $ecrit]);
    $temoin = pnpJournaliste('Tim', ['phone' => '01 99 00 00 79']);
    DB::table('opt_out')->insert(['phone' => $oppose, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    expect(pnpMarquee($b))->toBeFalse()->and(pnpExport($this))->toBe(['Bob' => '', 'Tim' => '01 99 00 00 79'])
        ->and($this->getJson("/api/v1/journalists/{$b}")->assertOk()->json('data.etat_telephone'))->toBe('oppose')
        ->and($this->getJson("/api/v1/journalists/{$temoin}")->assertOk()->json('data.etat_telephone'))->toBe('ouvert')
        ->and(collect($this->getJson('/api/v1/journalists')->assertOk()->json('data'))->pluck('etat_telephone', 'first_name')->all())->toEqual(['Bob' => 'oppose', 'Tim' => 'ouvert'])
        ->and(collect($this->getJson("/api/v1/media/{$this->media}")->assertOk()->json('data.journalists'))->pluck('etat_telephone', 'first_name')->all())->toEqual(['Bob' => 'oppose', 'Tim' => 'ouvert']);
})->with(['01 99 00 00 70', '+33 1 99 00 00 70', '0033199000070', '+33 (0)1 99 00 00 70', '01.99.00.00.70'])->with(['0199000070', '+33199000070', '00330199000070', '01-99-00-00-70']);

test('ses autres fiches presse sont marquées, celle d’un confrère relié par erreur à son contact ne l’est pas', function (string $voie, string $role) {
    pnpContact('Ada', ['email' => 'ada@redaction.example.test']);
    $perso = pnpContact('Ada'); // son autre adresse, non opposée : seul le numéro la rapproche
    $autreAdresse = pnpJournaliste('Ada', ['email' => 'ada.bis@redaction.example.test', 'media_id' => null]);
    $reliee = pnpJournaliste('Ada', ['phone' => null, 'email' => null, 'contact_id' => $perso, 'media_id' => null]);
    $malReliee = pnpJournaliste('Bob', ['contact_id' => $perso]);
    $ailleurs = pnpJournaliste('Ada', ['email' => 'ada.ter@redaction.example.test', 'phone' => '01 99 00 00 78', 'media_id' => null]); // même nom, autre numéro
    pnpSous($role, static fn () => match ($voie) {
        'opposition' => app(DeduplicationService::class)->addOptOut('ada@redaction.example.test', PNP_FIXE, 'test'),
        'console presse' => LienJournalisteContact::opposer(pnpJournaliste('Ada')),
    });

    expect(array_map(pnpMarquee(...), [$autreAdresse, $reliee, $malReliee, $ailleurs]))->toBe([true, true, false, false]);
})->with(['opposition', 'console presse'])->with('roles');

test('un refus d’appel qui n’entre pas dans opt_out ne ferme pas la fiche presse, donc pas l’e-mail', function () {
    $contact = pnpContact('Ada', ['person_key' => 'p-Ada', 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]);
    $j = pnpJournaliste('Ada', ['contact_id' => $contact]);
    EcartTelephone::marquerPorteurs([], $this->ws, PersonneDuRefus::parAdresse(null, 'p-Ada'));

    expect(pnpMarquee($j))->toBeFalse()->and(TelephonePresse::etats($this->ws, DB::table('journalists')->get()))->toBe([$j => 'oppose']);
});

test('le nouveau numéro presse d’une personne qui refuse les appels reste fermé pour ses fiches', function (string $role) {
    $contact = pnpContact('Ada', ['phone' => '06 99 00 00 71', 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]);
    DB::table('opt_out')->insert(['phone' => '0699000071', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    pnpJournaliste('Ada', ['contact_id' => $contact]); // porte un autre numéro que son contact
    $fiche = pnpContact('Ada', ['email' => null]);

    expect(pnpSous($role, static fn (): array => (new StatutTelephone)->pourContacts(test()->ws, [$fiche])))->toBe([$fiche => 'oppose'])
        ->and(pnpSous($role, static fn (): array => (new OppositionsExport(test()->ws))->numeros([PNP_FIXE])))->toBe([PNP_FIXE => true]);
})->with('roles');

test('la fiche presse opposée, et le numéro que porte qui refuse les appels, ne se proposent pas à l’appel', function () {
    $opposee = pnpJournaliste('Ada', ['phone' => '01 99 00 00 78', 'opt_out' => true]);
    pnpContact('Zoe', ['metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]); // le numéro n'est dans aucune liste
    $b = pnpJournaliste('Bob');

    expect(TelephonePresse::etats($this->ws, DB::table('journalists')->get()))->toEqual([$opposee => 'oppose', $b => 'oppose']);
});

test('registre illisible : jamais « ouvert »', function () {
    $j = pnpJournaliste('Bob');
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    expect(TelephonePresse::etats($this->ws, DB::table('journalists')->get()))->toBe([$j => 'inconnu']);
});

test('un effacement marque la personne, pas ses confrères au même fixe', function () {
    $contact = pnpContact('Ada', ['email' => 'ada@redaction.example.test']);
    [$a, $b] = [pnpJournaliste('Ada', ['contact_id' => $contact]), pnpJournaliste('Bob')];
    app(GdprErasureService::class)->erase('ada@redaction.example.test');

    expect(pnpMarquee($a))->toBeTrue()->and(pnpMarquee($b))->toBeFalse();
});

test('l’harmonisation ne copie pas un numéro opposé sur un contact', function () {
    config(['crm.scrape_funnel.validate_mx' => false]);
    $this->seed(ScrapingSourcesSeeder::class);
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    pnpJournaliste('Bob');
    pnpJournaliste('Tim', ['phone' => '01 99 00 00 79']);
    Artisan::call('crm:presse:harmoniser');

    expect(DB::table('contacts')->pluck('first_name')->all())->toBe(['Tim']);
});

test('les marques déjà posées restent, et le retour arrière repose les deux déclencheurs d’avant', function () {
    $ancienne = pnpJournaliste('Eve', ['opt_out' => true]);
    $migration = require database_path('migrations/2026_12_22_000874_presse_opposition_par_numero_sans_marque.php');
    $migration->down();
    [$b, $c] = [pnpJournaliste('Bob'), pnpJournaliste('Cleo', ['phone' => '0199000071'])];
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    expect(array_map(pnpMarquee(...), [$b, $c, pnpJournaliste('Dan')]))->toBe([true, false, true]);

    $migration->up();
    DB::table('opt_out')->insert(['phone' => '0199000071', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    expect(array_map(pnpMarquee(...), [$ancienne, $b, $c, pnpJournaliste('Fay')]))->toBe([true, true, false, false]);
});
