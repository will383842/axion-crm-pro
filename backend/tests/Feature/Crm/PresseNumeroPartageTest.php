<?php

use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\Presse\TelephonePresse;
use App\Crm\Taxonomy;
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

/** L'autre espace de travail, avec son média. */
function pnpAutreEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'slug' => 'pnp-autre', 'name' => 'Pnp autre', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return ['workspace_id' => $ws, 'media_id' => null];
}

test('après son refus, une fiche de la même personne à ce numéro est marquée, à la création comme à la correction ; un confrère jamais', function (string $refus, string $arrivee, string $ou, string $role) {
    pnpConsole($this);
    $a = pnpJournaliste('Ada');
    $champs = $ou === 'autre espace' ? pnpAutreEspace() : ['media_id' => null];
    // Déjà là avant le refus, mais rien ne les relie à elle : autre numéro, ou nom incomplet.
    $avant = static fn (string $prenom): int => pnpJournaliste($arrivee === 'nom corrigé' ? $prenom[0] . '.' : $prenom, $champs + ['email' => strtolower($prenom) . '.bis@redaction.example.test'] + ($arrivee === 'numéro corrigé' ? ['phone' => '01 99 00 00 78'] : []));
    $deja = $arrivee === 'création' ? [] : ['Ada' => $avant('Ada'), 'Bob' => $avant('Bob')];

    pnpSous($role, fn () => $refus === 'refus à l’écran' ? $this->postJson("/api/v1/journalists/{$a}/opt-out")->assertOk() : $this->deleteJson("/api/v1/journalists/{$a}")->assertNoContent());
    expect(array_map(pnpMarquee(...), array_values($deja)))->toBe($deja === [] ? [] : [false, false]);

    $marques = WorkspaceContext::run($champs['workspace_id'] ?? $this->ws, static function () use ($role, $arrivee, $champs, $deja): array {
        $role === 'applicatif' && DB::statement('SET LOCAL ROLE axion_app');
        foreach ($deja as $prenom => $id) {
            DB::table('journalists')->where('id', $id)->update($arrivee === 'numéro corrigé' ? ['phone' => '+33 1 99 00 00 70'] : ['first_name' => $prenom]);
        }
        $creer = static fn (string $prenom): int => pnpJournaliste($prenom, $champs + ['email' => strtolower($prenom) . '.bis@redaction.example.test']);
        $ids = $deja ?: ['Ada' => $creer('Ada'), 'Bob' => $creer('Bob')];
        DB::statement('RESET ROLE');

        return $ids;
    });

    expect(array_map(pnpMarquee(...), $marques))->toBe(['Ada' => true, 'Bob' => false])
        ->and(TelephonePresse::etats($champs['workspace_id'] ?? $this->ws, DB::table('journalists')->whereIn('id', $marques)->get()))->toEqual([$marques['Ada'] => 'oppose', $marques['Bob'] => 'oppose']);
})->with(['refus à l’écran', 'suppression'])->with(['création', 'numéro corrigé', 'nom corrigé'])->with(['même espace', 'autre espace'])->with('roles');

test('par les routes de la console : la fiche recréée d’une personne opposée ne sort plus dans l’export, celles des confrères y restent sans numéro', function (string $role) {
    pnpConsole($this);
    $a = pnpJournaliste('Ada');
    $creer = fn (string $prenom, string $tel) => (int) $this->postJson('/api/v1/journalists', ['first_name' => $prenom, 'last_name' => 'Fictif', 'phone' => $tel, 'email' => strtolower($prenom) . '.bis@redaction.example.test', 'media_raw' => 'Autre titre'])->assertCreated()->json('data.id');
    [$nouvelle, $corrigee, $confrere] = pnpSous($role, function () use ($a, $creer): array {
        $this->deleteJson("/api/v1/journalists/{$a}")->assertNoContent();
        $ids = [$creer('Ada', '01.99.00.00.70'), $creer('Eve', '01 99 00 00 78'), $creer('Bob', PNP_FIXE)];
        // Eve n'a rien refusé : son numéro devient celui, opposé, de la rédaction.
        $this->patchJson("/api/v1/journalists/{$ids[1]}", ['phone' => PNP_FIXE])->assertOk();

        return $ids;
    });

    expect(array_map(pnpMarquee(...), [$nouvelle, $corrigee, $confrere]))->toBe([true, false, false])->and(pnpExport($this))->toEqual(['Bob' => '', 'Eve' => '']);
})->with('roles');

test('sa fiche opposée porte un second numéro ou un poste : sa nouvelle fiche est quand même marquée et sort de l’export, pas celle d’un confrère', function (string $champ, string $porteur, string $refus, string $role) {
    pnpConsole($this);
    $a = $porteur === 'fiche' ? pnpJournaliste('Ada', ['phone' => $champ]) : pnpJournaliste('Ada', ['phone' => null, 'contact_id' => pnpContact('Ada', ['phone' => $champ])]);
    $creer = fn (string $prenom): int => (int) $this->postJson('/api/v1/journalists', ['first_name' => $prenom, 'last_name' => 'Fictif', 'phone' => PNP_FIXE, 'email' => strtolower($prenom) . '.bis@redaction.example.test', 'media_raw' => 'Autre titre'])->assertCreated()->json('data.id');
    $ids = pnpSous($role, function () use ($a, $refus, $creer): array {
        $refus === 'suppression' ? $this->deleteJson("/api/v1/journalists/{$a}")->assertNoContent() : $this->postJson("/api/v1/journalists/{$a}/opt-out")->assertOk();

        return [$creer('Ada'), $creer('Bob')];
    });

    expect(array_map(pnpMarquee(...), $ids))->toBe([true, false])->and(pnpExport($this))->toBe(['Bob' => '']);
})->with(['01 99 00 00 70 / 06 99 00 00 71', '06 99 00 00 71;+33(0)199000070', '01 99 00 00 70 poste 12'])->with(['fiche', 'contact relié'])->with(['refus à l’écran', 'suppression'])->with('roles');

test('sa fiche opposée porte un numéro étranger accompagné, ou sans son zéro : sa nouvelle fiche est marquée et sort de l’export, pas celle d’un confrère', function (string $champ, string $numero, string $refus, string $role) {
    pnpConsole($this);
    $a = pnpJournaliste('Ada', ['phone' => $champ]);
    $creer = fn (string $prenom): int => (int) $this->postJson('/api/v1/journalists', ['first_name' => $prenom, 'last_name' => 'Fictif', 'phone' => $numero, 'email' => strtolower($prenom) . '.bis@redaction.example.test', 'media_raw' => 'Autre titre'])->assertCreated()->json('data.id');
    $ids = pnpSous($role, function () use ($a, $refus, $creer): array {
        $refus === 'suppression' ? $this->deleteJson("/api/v1/journalists/{$a}")->assertNoContent() : $this->postJson("/api/v1/journalists/{$a}/opt-out")->assertOk();

        return [$creer('Ada'), $creer('Bob')];
    });

    expect(array_map(pnpMarquee(...), $ids))->toBe([true, false])->and(pnpExport($this))->toBe(['Bob' => '']);
})->with([
    'étranger et poste' => ['+32 470 00 00 70 poste 12', '+32 470 00 00 70'],
    'étranger et second numéro' => ['+41791234567 / 0199000070', '+41 79 123 45 67'],
    'étranger avec « (0) » et second numéro' => ['+41 (0)79 123 45 67/0199000070', '+41 79 123 45 67'],
    'étranger avec « (0) » et poste' => ['+44 (0)20 7946 0000 ext 5', '+44 20 7946 0000'],
    'sans zéro de tête' => ['199000070', '01 99 00 00 70'],
])->with(['refus à l’écran', 'suppression'])->with('roles');

test('la personne connue de la seule table personnes : sa fiche presse créée après l’effacement est marquée et sort de l’export, pas celle d’un confrère', function (string $champ, string $role) {
    pnpConsole($this);
    DB::table('personnes')->insert(['workspace_id' => $this->ws, 'person_key' => 'p-Ada', 'email' => 'ada@perso.example.test', 'email_hash' => ListeSuppression::empreinte('ada@perso.example.test'), 'first_name' => 'Ada', 'last_name' => 'Fictif',
        'phone' => $champ, 'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']);
    $ids = pnpSous($role, static function (): array {
        app(GdprErasureService::class)->erase('ada@perso.example.test');

        return [pnpJournaliste('Ada'), pnpJournaliste('Bob')];
    });

    expect(array_map(pnpMarquee(...), $ids))->toBe([true, false])->and(pnpExport($this))->toBe(['Bob' => '']);
})->with(['01 99 00 00 70', '01 99 00 00 70 / 06 99 00 00 71'])->with('roles');

test('une personne du même nom qui n’a rien refusé, ou qui a refusé à un autre numéro, ne fait marquer personne', function (array $champs) {
    DB::table('personnes')->insert($champs + ['workspace_id' => $this->ws, 'person_key' => 'p-Ada', 'first_name' => 'Ada', 'last_name' => 'Fictif', 'phone' => PNP_FIXE,
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']);
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    expect(pnpMarquee(pnpJournaliste('Ada')))->toBeFalse();
})->with(['rien refusé' => [[]], 'autre numéro' => [['phone' => '01 99 00 00 78', 'opposition_at' => '2026-12-01']]]);

test('le second numéro du contact marqué, ou du contact relié à la fiche opposée, compte aussi', function (string $porteur) {
    $contact = pnpContact('Ada', ['phone' => '06 99 00 00 71 / 01 99 00 00 70', 'metadata' => json_encode($porteur === 'marqué' ? ['telephone_ecarte_le' => '2026-12-01'] : [])]);
    $porteur === 'relié' && pnpJournaliste('Ada', ['phone' => null, 'contact_id' => $contact, 'opt_out' => true]);
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    expect(array_map(pnpMarquee(...), [pnpJournaliste('Ada', ['media_id' => null]), pnpJournaliste('Bob')]))->toBe([true, false]);
})->with(['marqué', 'relié']);

test('dans un champ, seuls des numéros entiers comptent : jamais la fin de l’un collée au début du suivant', function (string $champ, string $numero, bool $marquee) {
    pnpJournaliste('Ada', ['opt_out' => true, 'phone' => $champ, 'media_id' => null]);
    DB::table('opt_out')->insert(['phone' => $numero, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    expect(pnpMarquee(pnpJournaliste('Ada', ['phone' => $numero])))->toBe($marquee);
})->with([
    'à cheval, barre' => ['01 99 01 00 70 / 06 99 00 00 71', '0100700699', false],
    'à cheval, espaces seuls' => ['01 99 01 00 70 06 99 00 00 71', '0100700699', false],
    'à cheval, sans séparation' => ['01990100700699000071', '0100700699', false],
    'le premier, sans séparation' => ['01990100700699000071', '0199010070', true],
    'le second, sans séparation' => ['01990100700699000071', '+33699000071', true],
    'le second, tiret' => ['01 99 00 00 70 - 06 99 00 00 71', '06.99.00.00.71', true],
    'le second, espaces insécables' => ["01 99 00 00 70/+33\u{00A0}6\u{202F}99\u{00A0}00\u{00A0}00\u{00A0}71", '0699000071', true],
    'outre-mer' => ['0199000070 / +262 639 00 00 71', '+262639000071', true],
    'fin abrégée' => ['01 99 00 00 70 / 71', '0199000071', true],
    'seconde fin abrégée' => ['01.99.00.00.70/71/72', '+33199000072', true],
    'début d’un autre numéro, pas une fin' => ['01 99 00 00 70 / 71 23 45', '0199000071', false],
    'poste, pas une fin' => ['01 99 00 00 70 poste 71', '0199000071', false],
    'étranger, seul' => ['+41 79 123 45 67', '+41791234567', true],
    'étranger, écrit 00, en second' => ['0199000070, 0041 79 123 45 67', '+41791234567', true],
    'étranger à cheval' => ['01 99 00 00 41 79 12 34 56 7', '+41791234567', false],
    'étranger à cheval après 00' => ['01 99 00 00 00 41 79 123 45 67', '+41791234567', false],
    'étranger, début d’un plus long' => ['+41 79 123 45 678 poste 2', '+41791234567', false],
    'sans zéro, en second' => ['06 99 00 00 71 / 1 99 00 00 70', '0199000070', true],
    'sans zéro, à cheval' => ['06 1 99 00 00 70', '0199000070', false],
    'sans zéro, collé à d’autres chiffres' => ['12199000070', '0199000070', false],
    'sans zéro, début d’un plus long' => ['1990000701', '0199000070', false],
    'étranger, même fin' => ['01 99 00 00 70 / 07 91 23 45 67', '+41791234567', false],
    'autre numéro' => ['01 99 00 00 70 / 06 99 00 00 71', '0699000072', false],
]);

test('au numéro opposé, le même nom entier est reconnu quelle que soit son écriture ; un doute ne marque personne', function (array $refuse, array $arrive, bool $marquee) {
    $nom = static fn (array $n): array => ['first_name' => $n[0], 'last_name' => $n[1], 'media_id' => null];
    LienJournalisteContact::opposer(pnpJournaliste('x', $nom($refuse)));

    expect(pnpMarquee(pnpJournaliste('y', $nom($arrive))))->toBe($marquee);
})->with([
    'accents, casse et trait d’union' => [['Jean-Pierre', 'Fictif'], ['JEAN PIERRE', 'Fictïf'], true],
    'nom puis prénom' => [['Jean-Pierre', 'Fictif'], ['Fictif', 'Jean Pierre'], true],
    'tout dans un seul champ' => [['Ada', 'Fictif'], [null, 'Ada Fictif'], true],
    'autre prénom' => [['Ada', 'Fictif'], ['Bob', 'Fictif'], false],
    'mêmes mots, autre suite' => [['Jean Martin', 'Pierre'], ['Pierre Martin', 'Jean'], false],
    'prénom de plus' => [['Ada', 'Fictif'], ['Ada Rose', 'Fictif'], false],
    'nom contenu dans un plus long' => [['Rose', 'Fictif'], ['Ada Rose', 'Fictif'], false],
    'début de mot' => [['Ada', 'Fictif'], ['Ada', 'Fictifs'], false],
    'initiale qui arrive' => [['Ada', 'Fictif'], ['A.', 'Fictif'], false],
    'initiale des deux côtés' => [['A.', 'Fictif'], ['A.', 'Fictif'], false],
    'un seul mot des deux côtés' => [[null, 'Redaction'], [null, 'Redaction'], false],
    'nom vide des deux côtés' => [[null, null], [null, null], false],
    'espaces seuls' => [[' ', ' '], [' ', ' '], false],
]);

test('un contact marqué du même nom au numéro opposé suffit ; sans marque, ou à un numéro que rien n’oppose, non', function (array $contact, bool $oppose, bool $marquee) {
    if ($oppose) {
        DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    }
    pnpContact('Ada', ['metadata' => json_encode($contact), 'phone' => '+33 1 99 00 00 70']);
    [$a, $b] = [pnpJournaliste('Ada'), pnpJournaliste('Bob')];

    expect(array_map(pnpMarquee(...), [$a, $b]))->toBe([$marquee, false]);
})->with([
    'refuse les appels' => [['telephone_ecarte_le' => '2026-12-01'], true, true],
    'opposé dans la presse' => [['opposition_presse_le' => '2026-12-01'], true, true],
    'sans marque' => [[], true, false],
    'numéro non opposé' => [['telephone_ecarte_le' => '2026-12-01'], false, false],
]);

test('le numéro du contact relié compte, si ce contact porte le même nom', function () {
    $opposee = pnpJournaliste('Ada', ['phone' => null, 'contact_id' => pnpContact('Ada')]);
    LienJournalisteContact::opposer($opposee);
    DB::table('contacts')->update(['metadata' => '{}']); // seule la fiche presse opposée le dit
    $relie = static fn (string $prenom, string $contact): int => pnpJournaliste($prenom, ['phone' => null, 'media_id' => null, 'email' => null, 'contact_id' => pnpContact($contact, ['email' => null])]);

    expect(array_map(pnpMarquee(...), [$relie('Ada', 'Ada'), $relie('Ada', 'Bob'), $relie('Bob', 'Ada'), $relie('Bob', 'Bob')]))->toBe([true, false, false, false]);
});

test('une fiche opposée à un autre numéro, un refus d’un autre univers, une fiche non opposée ou la fiche elle-même ne marquent pas', function () {
    pnpJournaliste('Ada', ['opt_out' => true, 'phone' => '01 99 00 00 78', 'media_id' => null]); // opposée, à un autre numéro
    pnpJournaliste('Cleo', ['opt_out' => true, 'media_id' => null]);
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'vivier', 'source' => 'test', 'created_at' => now()]);
    expect(pnpMarquee(pnpJournaliste('Cleo', ['email' => 'c@redaction.example.test'])))->toBeFalse();

    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    $seule = pnpJournaliste('Dan', ['opt_out' => true]);
    DB::table('journalists')->where('id', $seule)->update(['opt_out' => false, 'phone' => PNP_FIXE]);
    pnpJournaliste('Eve', ['media_id' => null]); // même nom, même numéro opposé, mais elle n'a rien refusé
    expect(pnpMarquee(pnpJournaliste('Ada')))->toBeFalse()->and(pnpMarquee($seule))->toBeFalse()->and(pnpMarquee(pnpJournaliste('Eve', ['email' => 'e@redaction.example.test'])))->toBeFalse();
});

test('un refus sans numéro marque aussi sa fiche presse au numéro, déjà opposé, que porte son contact', function () {
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    pnpContact('Ada', ['person_key' => 'p-Ada']);
    $fiches = [pnpJournaliste('Ada'), pnpJournaliste('Bob')];
    expect(array_map(pnpMarquee(...), $fiches))->toBe([false, false]);
    EcartTelephone::marquerPorteurs([], null, PersonneDuRefus::parAdresse(null, 'p-Ada'));

    expect(array_map(pnpMarquee(...), $fiches))->toBe([true, false]);
});

test('sa fiche presse créée dans l’espace du vivier est marquée aussi, pas celle d’un confrère', function (string $role) {
    $vivier = DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id') ?? pnpAutreEspace()['workspace_id'];
    DB::table('workspaces')->where('id', $vivier)->update(['slug' => Taxonomy::VIVIER_WORKSPACE_SLUG]);
    $ici = static fn (string $prenom): int => pnpJournaliste($prenom, ['workspace_id' => $vivier, 'media_id' => null, 'email' => strtolower($prenom) . '.bis@redaction.example.test']);
    [$a, $b] = [$ici('Ada'), $ici('Bob')];
    $refus = pnpJournaliste('Ada');
    pnpSous($role, static fn () => LienJournalisteContact::opposer($refus));

    expect(array_map(pnpMarquee(...), [$a, $b]))->toBe([true, false]);
})->with('roles');

test('le déclencheur compare les noms comme l’application', function () {
    $corps = (string) DB::selectOne("SELECT prosrc FROM pg_proc WHERE proname = 'journalists_opposition_existante'")->prosrc;
    foreach (['NEW', 'j', 'c', 'p'] as $t) {
        expect($corps)->toContain(PersonneDuRefus::nomSql("concat_ws(' ', {$t}.first_name, {$t}.last_name)"));
    }
});

test('un refus dont aucun numéro n’est dans opt_out ne relit pas les fiches presse', function () {
    pnpContact('Ada', ['person_key' => 'p-Ada']);
    $lues = static function (Closure $geste): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $geste();
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [count(preg_grep('/regexp_replace\(o\.phone.*FROM opt_out o/s', $sql) ?: []), count(preg_grep('/AS journaliste/', $sql) ?: [])];
    };
    pnpAutreEspace();
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'vivier', 'source' => 'test', 'created_at' => now()]); // un autre univers ne compte pas
    $refuser = static fn () => EcartTelephone::marquerPorteurs([PNP_FIXE], null, PersonneDuRefus::parAdresse(null, 'p-Ada'));

    expect($lues($refuser))->toBe([1, 0]);
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    expect($lues($refuser))->toBe([1, DB::table('workspaces')->count()]);
});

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
    $colonnes = static fn (): string => (string) DB::selectOne("SELECT pg_get_triggerdef(oid) AS d FROM pg_trigger WHERE tgname = 'journalists_opposition_existante'")->d;
    expect($colonnes())->toContain('UPDATE OF email, phone, contact_id, first_name, last_name ON');
    $migration->down();
    expect($colonnes())->toContain('UPDATE OF email, phone, contact_id ON');
    [$b, $c] = [pnpJournaliste('Bob'), pnpJournaliste('Cleo', ['phone' => '0199000071'])];
    DB::table('opt_out')->insert(['phone' => '0199000070', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    expect(array_map(pnpMarquee(...), [$b, $c, pnpJournaliste('Dan')]))->toBe([true, false, true]);

    $migration->up();
    DB::table('opt_out')->insert(['phone' => '0199000071', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    expect(array_map(pnpMarquee(...), [$ancienne, $b, $c, pnpJournaliste('Fay')]))->toBe([true, true, false, false]);
});
