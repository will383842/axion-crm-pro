<?php

/**
 * EFFACEMENT (art. 17) — LES FICHES D'ORGANISATION (relecture sécurité de la
 * PR #255, 2026-09-29).
 *
 * L'adresse et le mobile d'une personne vivent aussi sur la fiche de son
 * organisation : e-mail générique, téléphone, canaux collectés (et leur fiche
 * de vérification), fiches personnes qui portent son numéro sans son adresse.
 * Les deux portes d'effacement ne les touchaient pas. Chaque garde est prouvée
 * face à un TÉMOIN (une autre organisation, d'autres coordonnées) qui, lui,
 * ne doit pas bouger. Fixtures FICTIVES (dépôt public).
 */

use App\Crm\FichesProtegees;
use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Crm\Rgpd\SiteGdprService;
use App\Jobs\VerifierEffacementRgpd;
use App\Models\User;
use App\Services\Rgpd\GdprErasureService;
use App\Services\Rgpd\GdprPortabilityService;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const EFO_EMAIL = 'zoe.zzpresidente@zz-fede.example.invalid';
const EFO_MOBILE = '06 00 00 00 42';
const EFO_MOBILE_AUTRE_FORME = '+33 6 00 00 00 42';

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

    // Une fédération PROTÉGÉE qui porte l'adresse et le mobile de sa
    // présidente aux TROIS emplacements : e-mail générique / téléphone, canaux,
    // et fiche personne (le mobile y est écrit autrement).
    $this->fede = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000501', 'entity_nature' => 'federation',
        'denomination' => 'ZZ Fede effacement', 'email_generic' => EFO_EMAIL, 'phone' => EFO_MOBILE,
        'signals' => json_encode([
            'contact_channels' => [
                'emails' => [strtoupper(EFO_EMAIL), 'secretariat@zz-fede.example.invalid'],
                'phones' => [EFO_MOBILE_AUTRE_FORME, '01 00 00 00 10'],
                'details' => [
                    EFO_EMAIL => ['type' => 'nominatif', 'verifie_le' => '2026-09-28'],
                    'secretariat@zz-fede.example.invalid' => ['type' => 'generique', 'verifie_le' => '2026-09-28'],
                ],
            ],
            'email_generic_verification' => ['type' => 'generique', 'verifie_le' => '2026-09-28'],
        ]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $tag = (int) DB::table('tags')->insertGetId([
        'workspace_id' => $this->espace, 'slug' => FichesProtegees::TAG_FEDERATIONS, 'name' => 'Fédérations',
        'category' => 'intent', 'kind' => 'auto', 'rules' => '{}', 'is_locked' => true,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('company_tag')->insert([
        'company_id' => $this->fede, 'tag_id' => $tag, 'workspace_id' => $this->espace,
        'assigned_at' => now(), 'assigned_by' => 'auto-rule',
    ]);
    $this->presidente = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $this->espace, 'company_id' => $this->fede, 'first_name' => 'Zoe', 'last_name' => 'ZZPRESIDENTE',
        'email' => EFO_EMAIL, 'phone' => EFO_MOBILE_AUTRE_FORME, 'created_at' => now(), 'updated_at' => now(),
    ]);
    // Un DOUBLON de la même personne, sans l'adresse, avec le même mobile —
    // sur la fiche de l'ANTENNE (une personne n'a qu'une fiche par organisme).
    $this->antenne = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000503', 'denomination' => 'ZZ Antenne',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->doublon = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $this->espace, 'company_id' => $this->antenne, 'first_name' => 'Zoe', 'last_name' => 'ZZPRESIDENTE',
        'phone' => '0033600000042', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // TÉMOIN : une autre organisation, d'autres coordonnées.
    $this->temoin = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000502', 'denomination' => 'ZZ Temoin',
        'email_generic' => 'accueil@zz-temoin.example.invalid', 'phone' => '06 00 00 00 99',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->contactTemoin = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $this->espace, 'company_id' => $this->temoin, 'last_name' => 'ZZTEMOIN',
        'email' => 'temoin@zz-temoin.example.invalid', 'phone' => '06 00 00 00 98', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

function efoFiche(int $id): object
{
    return DB::table('companies')->where('id', $id)->first();
}

/** @return array<string, mixed> */
function efoSignals(int $id): array
{
    return (array) json_decode((string) efoFiche($id)->signals, true);
}

/**
 * Le verdict de la preuve DIFFÉRÉE d'un effacement console (relecture P1) :
 * ce que `VerifierEffacementRgpd` constatera dans la file. Vide : complet.
 *
 * @param  array<string, mixed>  $resultat
 * @return array<string, int>
 */
function efoVerdict(array $resultat, string $email = EFO_EMAIL): array
{
    /** @var list<string> $personnels */
    $personnels = $resultat['personnels'];

    return VerifierEffacementRgpd::constater($email, $personnels);
}

/** La demande que la porte du site inscrit (P2). */
function efoDemandeSite(): object
{
    $ligne = DB::table('rgpd_requests')->whereRaw("metadata->>'origin' = 'site-sync-gdpr'")->orderByDesc('id')->first();
    expect($ligne)->not->toBeNull();

    return $ligne;
}

function efoConnecterAdmin(string $espace): User
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'admin-' . Str::random(6) . '@example.invalid', 'name' => 'ZZ admin',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $espace,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace);
    $user->assignRole('owner');
    test()->actingAs($user);

    return $user;
}

/** Une opposition GLOBALE existe-t-elle sur ce numéro (ses 9 chiffres d'abonné) ? */
function efoOppose(string $abonne): bool
{
    return DB::table('opt_out')->whereNotNull('phone')
        ->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') LIKE ?", ['%' . $abonne])
        ->exists();
}

test('L3c-0 : le traitement console MASQUE les contacts de la personne et GARDE les fiches d organisation intactes', function () {
    $avant = efoFiche($this->fede);
    $signalsAvant = efoSignals($this->fede);

    $resultat = app(GdprErasureService::class)->erase(EFO_EMAIL);

    $fiche = efoFiche($this->fede);
    // Contacts de la personne : corbeille douce, lignes gardées.
    expect(DB::table('contacts')->whereNull('deleted_at')->where('id', $this->presidente)->count())->toBe(0)
        ->and(DB::table('contacts')->where('id', $this->presidente)->count())->toBe(1)
        // Fiche d'organisation : adresse, mobile et canaux NON touchés.
        ->and($fiche->email_generic)->toBe($avant->email_generic)
        ->and($fiche->phone)->toBe($avant->phone)
        ->and(efoSignals($this->fede))->toBe($signalsAvant)
        // Témoin intact.
        ->and(efoFiche($this->temoin)->email_generic)->toBe('accueil@zz-temoin.example.invalid')
        ->and(DB::table('contacts')->whereNull('deleted_at')->where('id', $this->contactTemoin)->exists())->toBeTrue()
        ->and($resultat['verification'])->toBe('aucune');
});

test('le traitement console pose l opposition sur l adresse ET le mobile (anti-reinsertion)', function () {
    app(GdprErasureService::class)->erase(EFO_EMAIL);

    expect(DB::table('opt_out')->where('scope', 'business')->where('email_hash', hash('sha256', EFO_EMAIL))->exists())->toBeTrue()
        ->and(DB::table('opt_out')->where('scope', 'business')->whereNotNull('phone')->exists())->toBeTrue();
});

test('le journal du traitement ne porte JAMAIS l adresse en clair', function () {
    $messages = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$messages): void {
        $messages[] = $m->message . ' ' . json_encode($m->context);
    });

    app(GdprErasureService::class)->erase(EFO_EMAIL);

    expect(implode("\n", $messages))->toContain('GDPR erasure request executed');
    foreach ($messages as $ligne) {
        expect(mb_strtolower($ligne))->not->toContain(EFO_EMAIL);
    }
});

test('L3c-0 : la demande d effacement du site NE TOUCHE PAS les fiches d organisation (rien n est efface)', function () {
    $avant = efoFiche($this->fede);
    app(SiteGdprService::class)->erase(hash('sha256', 'zz-efo'), EFO_EMAIL, 'business');

    $fiche = efoFiche($this->fede);
    expect($fiche->email_generic)->toBe($avant->email_generic)
        ->and($fiche->phone)->toBe($avant->phone)
        ->and(efoFiche($this->temoin)->email_generic)->toBe('accueil@zz-temoin.example.invalid');
});

test('ce qu on sait effacer, on sait l exporter : les fiches d organisation qui portent l adresse', function () {
    $fiches = EffacementCoordonneesFiches::fichesPortant(strtoupper(EFO_EMAIL));

    expect(array_column($fiches, 'id'))->toBe([$this->fede]);
});

// ── S3 : le standard n'est pas le numéro de la personne ────────────────────

test('S3 — un standard d organisation ou un numero partage ne quittent que les fiches de la personne ; ils ne sont pas opposes', function () {
    // Le standard d'une organisation, inscrit aussi sur la fiche de la personne.
    $organisation = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000520', 'denomination' => 'ZZ Standard',
        'phone' => '04 72 00 00 10', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('contacts')->insert([
        'workspace_id' => $this->espace, 'company_id' => $organisation, 'first_name' => 'Zia', 'last_name' => 'ZZDEMANDEUSE',
        'email' => 'zia@zz-standard.example.invalid', 'phone' => '04.72.00.00.10', 'created_at' => now(), 'updated_at' => now(),
    ]);
    // Un portable PARTAGÉ avec un collègue (ligne de service).
    $autre = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000521', 'denomination' => 'ZZ Service',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('contacts')->insert([
        'workspace_id' => $this->espace, 'company_id' => $autre, 'first_name' => 'Zia', 'last_name' => 'ZZDEMANDEUSE',
        'email' => 'zia@zz-standard.example.invalid', 'phone' => '06 11 11 11 11', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $collegue = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $this->espace, 'company_id' => $autre, 'first_name' => 'Zed', 'last_name' => 'ZZCOLLEGUE',
        'email' => 'zed@zz-standard.example.invalid', 'phone' => '+33 6 11 11 11 11', 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(GdprErasureService::class)->erase('zia@zz-standard.example.invalid');

    expect(DB::table('contacts')->whereNull('deleted_at')->where('email', 'zia@zz-standard.example.invalid')->count())->toBe(0)
        // Le standard reste à l'organisation, le portable partagé au collègue.
        ->and(efoFiche($organisation)->phone)->toBe('04 72 00 00 10')
        ->and(DB::table('contacts')->where('id', $collegue)->value('phone'))->toBe('+33 6 11 11 11 11')
        // Aucune opposition globale sur ces numéros.
        ->and(efoOppose('472000010'))->toBeFalse()
        ->and(efoOppose('611111111'))->toBeFalse();
});

// ── S4 : la preuve lit plus large que l'effacement ─────────────────────────

test('L3c-0 : la demande du site reste EN ATTENTE de Will (pending), sans preuve différée', function () {
    $resultat = app(SiteGdprService::class)->erase(hash('sha256', 'zz-efo'), EFO_EMAIL, 'business');

    $demande = efoDemandeSite();
    $metadata = (array) json_decode((string) $demande->metadata, true);
    expect($resultat['verification'])->toBe('aucune')
        ->and($resultat)->not->toHaveKey('personnels')
        ->and($demande->status)->toBe('pending')
        ->and($metadata['mise_a_l_ecart'])->toBeTrue()
        ->and($metadata['decision'])->toBe('en_attente_de_will');
});

test('P1 / L3c-0 — la console solde la demande par une mise a l ecart : done, sans preuve differee, sans erasure vers le site', function () {
    efoConnecterAdmin($this->espace);
    $id = (int) DB::table('rgpd_requests')->insertGetId([
        'workspace_id' => $this->espace, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => EFO_EMAIL,
        'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $reponse = $this->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk();

    $metadata = (array) json_decode((string) DB::table('rgpd_requests')->where('id', $id)->value('metadata'), true);
    expect($reponse->json('request.status'))->toBe('done')
        ->and($metadata['verification'])->toBe('aucune')
        ->and($metadata['mise_a_l_ecart'])->toBeTrue()
        // Les numéros personnels ne sont ni rendus ni archivés.
        ->and($reponse->json('result'))->not->toHaveKey('personnels')
        ->and(json_encode($metadata))->not->toContain('00 00 00 42')
        // Le site n'est jamais invité à effacer.
        ->and(DB::table('crm_outbound_events')->where('event_type', 'erasure')->count())->toBe(0);
});

// ── S5 : la porte du site relève par clé de personne ───────────────────────

test('S5 / L3c-0 — la porte du site met a l ecart par cle de personne, pas seulement par adresse ; la fiche garde son numero', function () {
    $fiche = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000530', 'denomination' => 'ZZ Club PK',
        'phone' => '06 00 00 00 77', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('contacts')->insert([
        'workspace_id' => $this->espace, 'company_id' => $fiche, 'last_name' => 'ZZPK', 'email' => null,
        'phone' => '06 00 00 00 77', 'person_key' => 'zz-pk-s5', 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(SiteGdprService::class)->erase('zz-pk-s5', 'autre-adresse@zz-pk.example.invalid', 'business');

    expect(efoFiche($fiche)->phone)->toBe('06 00 00 00 77')
        ->and(DB::table('contacts')->whereNull('deleted_at')->where('person_key', 'zz-pk-s5')->exists())->toBeFalse()
        ->and(DB::table('contacts')->where('person_key', 'zz-pk-s5')->exists())->toBeTrue();
});

// ── S1 et S6 : l'export ne rend que les valeurs de la personne ─────────────

test('S1 — l export rend les valeurs de la personne et leur emplacement, jamais celles d un tiers', function () {
    // Une fiche trouvée par ses CANAUX : son e-mail générique et son standard
    // sont ceux d'un tiers.
    $tiers = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000540', 'denomination' => 'ZZ Tiers',
        'email_generic' => 'tiers@zz-tiers.example.invalid', 'phone' => '06 99 99 99 01',
        'signals' => json_encode(['contact_channels' => ['emails' => [EFO_EMAIL], 'phones' => ['06 99 99 99 02']]]),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $fiches = EffacementCoordonneesFiches::fichesPortant(EFO_EMAIL, [EFO_MOBILE]);
    $parId = collect($fiches)->keyBy('id');
    $texte = json_encode($fiches);

    expect($parId)->toHaveKey($tiers)
        ->and($parId[$tiers]['emplacements'])->toBe([['emplacement' => 'companies.signals.contact_channels.emails', 'valeur' => EFO_EMAIL]])
        ->and($texte)->not->toContain('tiers@zz-tiers')
        ->and($texte)->not->toContain('99 99 01')
        ->and($texte)->not->toContain('99 99 02')
        // La fiche de la personne elle-même : ses trois emplacements.
        ->and(array_column($parId[$this->fede]['emplacements'], 'emplacement'))
        ->toContain('companies.email_generic', 'companies.phone', 'companies.signals.contact_channels.emails', 'companies.signals.contact_channels.phones');
});

test('V4-15 — un champ qui porte deux numéros n est pas omis de l export ; seul celui de la personne en sort', function (string $champContact, string $champFiche, bool $canaux, bool $liee) {
    $fiche = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000541', 'denomination' => 'ZZ Champ double', 'phone' => $canaux ? null : $champFiche,
        'signals' => json_encode($canaux ? ['contact_channels' => ['phones' => [$champFiche]]] : []), 'created_at' => now(), 'updated_at' => now(),
    ]);
    // Le premier numéro est aussi le standard d'un tiers.
    DB::table('companies')->insert(['workspace_id' => $this->espace, 'siren' => '900000542', 'denomination' => 'ZZ Standard', 'phone' => '01 99 00 00 72', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('contacts')->insert(['workspace_id' => $this->espace, 'company_id' => $liee ? $fiche : $this->antenne, 'first_name' => 'Zoe', 'last_name' => 'ZZDOUBLE',
        'email' => 'double@zz-fede.example.invalid', 'person_key' => str_repeat('d', 64), 'phone' => $champContact, 'created_at' => now(), 'updated_at' => now()]);
    $attendu = ['id' => $fiche, 'denomination' => 'ZZ Champ double', 'emplacements' => [
        ['emplacement' => $canaux ? 'companies.signals.contact_channels.phones' : 'companies.phone', 'valeur' => '+33199000070']]];

    expect(EffacementCoordonneesFiches::fichesPortantPartout('double@zz-fede.example.invalid')['fiches'])->toBe([$attendu])
        ->and(app(SiteGdprService::class)->export(str_repeat('d', 64), 'double@zz-fede.example.invalid')['business']['fiches_organisation'])->toBe([$attendu]);
})->with([
    'même champ, autre entreprise' => ['01 99 00 00 72 - 70', '01 99 00 00 72 - 70', false, false],
    'même champ, canaux' => ['01 99 00 00 72 / 70', '01 99 00 00 72 / 70', true, false],
    'champ double sur sa propre entreprise' => ['01 99 00 00 70', '01 99 00 00 72 / 01 99 00 00 70', false, true],
    'champ double dans les canaux de sa propre entreprise' => ['01 99 00 00 70', '01 99 00 00 72 / 70', true, true],
]);

test('S6 — l export venu du site rend aussi les fiches d organisation, sans valeur d un tiers', function () {
    DB::table('companies')->where('id', $this->fede)->update(['email_generic' => 'standard@zz-fede.example.invalid']);

    $export = app(SiteGdprService::class)->export(hash('sha256', 'zz-efo'), EFO_EMAIL);
    $fiches = collect($export['business']['fiches_organisation'])->keyBy('id');

    expect($fiches)->toHaveKey($this->fede)
        ->and(json_encode($export['business']['fiches_organisation']))->not->toContain('standard@zz-fede')
        ->and(array_column($fiches[$this->fede]['emplacements'], 'valeur'))->toContain(EFO_EMAIL);
});

// ── E1 : un numéro a des frontières ────────────────────────────────────────

// ── E2 : standard des canaux, et opposition jamais par union ───────────────

test('E2 — une ligne fixe des CANAUX d une organisation est un standard : ni effacee de ses canaux, ni opposee', function () {
    // La fédération porte « 01 00 00 00 10 » dans ses canaux ; une personne
    // l'a aussi sur sa fiche. Ce n'est pas son numéro : c'est le standard.
    DB::table('contacts')->insert([
        'workspace_id' => $this->espace, 'company_id' => $this->temoin, 'first_name' => 'Zou', 'last_name' => 'ZZLIGNE',
        'email' => 'zou@zz-ligne.example.invalid', 'phone' => '01.00.00.00.10', 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(GdprErasureService::class)->erase('zou@zz-ligne.example.invalid');

    expect(efoSignals($this->fede)['contact_channels']['phones'])->toContain('01 00 00 00 10')
        ->and(efoOppose('100000010'))->toBeFalse();
});

test('E2 — un numero personnel ici mais porte par un autre dans un autre espace n est PAS oppose', function (string $porte) {
    $autreEspace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $autreEspace, 'slug' => 'zz-efo-autre', 'name' => 'ZZ autre espace', 'settings' => '{}',
        'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $ailleurs = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $autreEspace, 'siren' => '900000550', 'denomination' => 'ZZ Ailleurs',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    // Là-bas, une AUTRE personne porte ce mobile.
    $collegue = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $autreEspace, 'company_id' => $ailleurs, 'first_name' => 'Zed', 'last_name' => 'ZZAILLEURS',
        'email' => 'zed@zz-ailleurs.example.invalid', 'phone' => EFO_MOBILE, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $porte === 'console'
        ? app(GdprErasureService::class)->erase(EFO_EMAIL)
        : app(SiteGdprService::class)->erase(hash('sha256', 'zz-efo'), EFO_EMAIL, 'business');

    // L3c-0 : rien n'est effacé (console comme site). Là-bas, intact ; et AUCUNE opposition globale.
    expect(efoFiche($this->fede)->phone)->not->toBeNull()
        ->and(DB::table('contacts')->where('id', $collegue)->value('phone'))->toBe(EFO_MOBILE)
        ->and(efoOppose('600000042'))->toBeFalse();
})->with(['console', 'site']);

// ── E3 : l'export des articles 15 et 20, par le service ────────────────────

test('E3 — GdprPortabilityService exporte les fiches d organisation de la personne, sans valeur d un tiers', function () {
    $tiers = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000560', 'denomination' => 'ZZ Tiers export',
        'email_generic' => 'tiers@zz-tiers-export.example.invalid', 'phone' => '06 99 99 99 03',
        'signals' => json_encode(['contact_channels' => ['emails' => [EFO_EMAIL], 'phones' => ['06 99 99 99 04']]]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('rgpd_requests')->insert([
        'workspace_id' => $this->espace, 'type' => 'portability', 'status' => 'pending', 'subject_email' => EFO_EMAIL,
        'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $service = app(GdprPortabilityService::class);
    $jeton = $service->export(EFO_EMAIL)['token'];
    $archive = (array) json_decode((string) $service->retrieve($jeton), true);
    $fiches = collect($archive['fiches_organisation'])->keyBy('id');
    $texte = json_encode($archive['fiches_organisation']);

    expect($fiches)->toHaveKey($this->fede)
        ->and($fiches)->toHaveKey($tiers)
        ->and($fiches[$tiers]['emplacements'])->toBe([['emplacement' => 'companies.signals.contact_channels.emails', 'valeur' => EFO_EMAIL]])
        ->and($texte)->not->toContain('tiers@zz-tiers-export')
        ->and($texte)->not->toContain('99 99 03')
        ->and($texte)->not->toContain('99 99 04')
        ->and($archive['fiches_organisation_perimetre'])->toBe('complet');
});

// ── E4 : la timeline, par les numéros personnels ───────────────────────────

// ── R6, R7 : l'échec de la preuve ──────────────────────────────────────────

/** Une demande d'effacement « En traitement », en attente de sa preuve. */
function efoDemandeEnAttente(string $espace, ?string $misAJour = null, string $verification = 'en_attente', string $statut = 'processing'): int
{
    // `updated_at` posé à l'INSERTION : le déclencheur de la table le remet à
    // `now()` à chaque UPDATE.
    return (int) DB::table('rgpd_requests')->insertGetId([
        'workspace_id' => $espace, 'type' => 'erasure', 'status' => $statut, 'subject_email' => EFO_EMAIL,
        'requested_at' => now(), 'processed_at' => now(), 'metadata' => json_encode(['verification' => $verification]),
        'created_at' => now(), 'updated_at' => $misAJour ?? now(),
    ]);
}

test('R6 — une requete en echec dans la preuve ne laisse ni adresse ni numero dans l exception', function () {
    // Une colonne lue par la recherche des résidus disparaît : la requête qui
    // porte l'adresse en paramètre échoue.
    DB::statement('ALTER TABLE federations RENAME COLUMN partenariat_note TO partenariat_note_zz');

    $erreur = null;
    try {
        (new VerifierEffacementRgpd(EFO_EMAIL, [EFO_MOBILE_AUTRE_FORME]))->handle();
    } catch (Throwable $e) {
        $erreur = $e;
    }

    expect($erreur)->toBeInstanceOf(RuntimeException::class)
        ->and($erreur->getPrevious())->toBeNull()
        // Sous `RefreshDatabase`, la première erreur (42703) interrompt la
        // transaction du test, et c'est la requête suivante (remise du
        // contexte d'espace) qui remonte en 25P02 : on exige UN SQLSTATE et un
        // endroit du code, pas lequel.
        ->and($erreur->getMessage())->toMatch('/SQLSTATE [0-9A-Z]{5}\) a [A-Za-z]+\.php:\d+/')
        ->and(mb_strtolower((string) $erreur))->not->toContain(EFO_EMAIL)
        ->and((string) $erreur)->not->toContain('600000042')
        ->and((string) $erreur)->not->toContain('00 00 00 42');
});

test('R7 — une preuve en echec marque la demande « echec », sans donnee personnelle, et la laisse En traitement', function () {
    $id = efoDemandeEnAttente($this->espace);

    (new VerifierEffacementRgpd(EFO_EMAIL, [EFO_MOBILE], $id))->pourEspace($this->espace)->failed(new RuntimeException('délai dépassé'));

    $ligne = DB::table('rgpd_requests')->where('id', $id)->first();
    $metadata = (array) json_decode((string) $ligne->metadata, true);
    expect($ligne->status)->toBe('processing')
        ->and($metadata['verification'])->toBe('echec')
        ->and($metadata['motif'])->toBe(VerifierEffacementRgpd::MOTIF_ECHEC)
        ->and(mb_strtolower((string) $ligne->metadata))->not->toContain(EFO_EMAIL);
});

test('R7 — une demande sans espace, ou introuvable, est refusee bruyamment (jamais un UPDATE a 0 ligne)', function () {
    $id = efoDemandeEnAttente($this->espace);

    // Sans espace porté par la charge.
    expect(fn () => (new VerifierEffacementRgpd(EFO_EMAIL, [], $id))->handle())
        ->toThrow(RuntimeException::class, "n'a pas d'espace");
    // Une demande qui n'existe pas dans l'espace.
    expect(fn () => (new VerifierEffacementRgpd(EFO_EMAIL, [], $id + 1000))->pourEspace($this->espace)->handle())
        ->toThrow(RuntimeException::class, 'introuvable');
    // TÉMOIN : la même demande, avec son espace, est bien inscrite.
    (new VerifierEffacementRgpd(EFO_EMAIL, [], $id))->pourEspace($this->espace)->handle();
    expect(json_decode((string) DB::table('rgpd_requests')->where('id', $id)->value('metadata'), true)['verification'])
        ->not->toBe('en_attente');
});

test('R7 — la commande planifiee signale les verifications en attente ou en echec depuis plus de 24 h', function () {
    $vieille = efoDemandeEnAttente($this->espace, now()->subHours(25)->toDateTimeString());
    $echec = efoDemandeEnAttente($this->espace, now()->subHours(30)->toDateTimeString(), 'echec');
    $recente = efoDemandeEnAttente($this->espace);
    $soldee = efoDemandeEnAttente($this->espace, now()->subHours(40)->toDateTimeString(), 'complete', 'done');

    $code = Artisan::call('rgpd:verifications-en-attente');
    $sortie = Artisan::output();

    expect($code)->toBe(1)
        ->and($sortie)->toContain('#' . $vieille)
        ->and($sortie)->toContain('#' . $echec)
        ->and($sortie)->not->toContain('#' . $recente)
        ->and($sortie)->not->toContain('#' . $soldee)
        ->and(mb_strtolower($sortie))->not->toContain(EFO_EMAIL);

    // TÉMOIN : au-delà de 48 h seulement, rien à signaler.
    expect(Artisan::call('rgpd:verifications-en-attente', ['--heures' => 48]))->toBe(0);
});
