<?php

use App\Console\Commands\CrmImportFederations;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Contacts\MetadonneesContact;
use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\ContactUpserter;
use App\Crm\Ingest\SiteSyncEvent;
use App\Crm\Ingest\SiteSyncIngestService;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Presse\LienJournalisteContact;
use App\Crm\Presse\QualificationPresse;
use App\Crm\Propositions\Propositions;
use App\Crm\Scraping\ScrapedRecord;
use App\Crm\Scraping\ScrapedRecordIngestService;
use App\Models\User;
use App\Services\Dedup\DeduplicationService;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** V4-15, suites — le refus d'être appelé survit aux imports, suit le numéro corrigé par une ingestion, et se voit dans les listes. Données fictives. */
beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.person_key.secret' => 'secret-de-test', 'crm.console_v2' => true,
        'crm.ingest.enabled' => true, 'crm.ingest.dossier_enabled' => true, 'crm.ingest.business_workspace' => 'axion-ia', 'crm.scrape_funnel.enabled' => true, 'crm.scrape_funnel.validate_mx' => false]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC')); // mardi 11:00 à Paris
    $this->ws = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    DB::table('workspaces')->updateOrInsert(['slug' => 'axion-ia'], ['id' => $this->ws, 'name' => 'Espace V4-15',
        'settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])])]);
    $this->cie = DB::table('companies')->insertGetId(['workspace_id' => $this->ws, 'denomination' => 'Fictive', 'siren' => '900000202', 'legal_form' => '5710']);
});
afterEach(fn () => Carbon\Carbon::setTestNow());

function rhbFiche(array $contact = []): int
{
    return DB::table('contacts')->insertGetId($contact + ['workspace_id' => test()->ws, 'company_id' => test()->cie, 'last_name' => 'Fictif' . Str::random(5),
        'phone' => '01 99 00 00 70', 'person_key' => 'p-refus', 'legal_basis' => 'legitimate_interest_b2b']);
}

function rhbMeta(int $id): array
{
    return json_decode((string) DB::table('contacts')->where('id', $id)->value('metadata'), true);
}

function rhbMarquee(int $id): bool
{
    return isset(rhbMeta($id)['telephone_ecarte_le']);
}

function rhbAuRegistre(string $numero): bool
{
    return (new OppositionParCanal)->canauxOpposes(test()->ws, null, $numero) === ['appel', 'sms'];
}

/** Une opposition arrive juste après que le traitement a lu la fiche (la lecture qui la trouve : `$lecture`). */
function rhbOppositionPendant(int $id, string $lecture, Closure $traitement): void
{
    $faite = false;
    DB::listen(function (QueryExecuted $q) use ($id, $lecture, &$faite): void {
        if (! $faite && preg_match('/^select .*"contacts".*' . $lecture . '/i', $q->sql) === 1) {
            $faite = true;
            DB::update("UPDATE contacts SET metadata = metadata || '{\"telephone_ecarte_le\":\"2026-12-22\"}' WHERE id = ?", [$id]);
        }
    });
    WorkspaceContext::run(test()->ws, $traitement);
    expect($faite)->toBeTrue();
}

function rhbMedia(): int
{
    return DB::table('media')->insertGetId(['workspace_id' => test()->ws, 'name' => 'Media fictif', 'media_type' => 'presse_quotidien', 'media_family' => 'editorial', 'source' => 'cppap', 'enrich_status' => 'pending']);
}

/** @return list<string> requêtes jouées */
function rhbRequetes(Closure $traitement): array
{
    $sql = [];
    $actif = true;
    DB::listen(function (QueryExecuted $q) use (&$sql, &$actif): void {
        if ($actif) {
            $sql[] = $q->sql;
        }
    });
    $traitement();
    $actif = false;

    return $sql;
}

function rhbSite(int $companyId, string $cle, ?string $ref, ?string $email, ?string $telephone, ?string $nom = 'Fictif'): ?array
{
    return WorkspaceContext::run(test()->ws, fn (): ?array => DB::transaction(fn (): ?array => app(ContactUpserter::class)->upsert(test()->ws, $companyId, $cle, $ref, $email, 'Zoe', $nom, $telephone, 'legitimate_interest_b2b')));
}

function rhbCollecte(array $personne): void
{
    app(ScrapedRecordIngestService::class)->ingest(ScrapedRecord::fromArray(['schema_version' => 1, 'source' => 'mentions-legales', 'run_id' => (string) Str::uuid(), 'fetched_at' => '2026-12-22T10:00:00+01:00',
        'status' => 'success', 'company' => ['siren' => '900000202', 'fields' => ['denomination' => 'Fictive']], 'persons' => [$personne + ['kind' => 'person']],
        'evidence' => ['url' => 'https://fictive.example.invalid/mentions-legales'], 'confidence' => 90]));
}

function rhbDossier(array $contact, string $siren = '900000202', string $client = '0b5c3a9e-1f2d-4c6b-8a7e-9d0c1b2a3f4e', string $le = '2026-12-22T09:00:00+01:00'): void
{
    app(SiteSyncIngestService::class)->ingest(SiteSyncEvent::fromArray(['schema_version' => 1, 'event_id' => (string) Str::uuid(), 'event_type' => 'dossier_client_synchro', 'occurred_at' => $le,
        'subject_ref' => "site:client:{$client}", 'company' => ['siren' => $siren, 'name' => 'Fictive', 'postcode' => '75011', 'city' => 'Paris'],
        'payload' => ['dossier' => ['version' => strtotime($le), 'statut' => 'prospect', 'facture_emise' => false, 'contacts' => [$contact + ['ref' => 'c-1']]]]]));
}

// ── 1. metadata : jamais réécrit en entier ──────────────────────────────────

test('une opposition posée pendant un traitement n’est pas effacée par lui', function (string $traitement) {
    $id = rhbFiche(['email' => 'zoe@fictive.example.invalid', 'phone' => null, 'first_name' => 'Zoe', 'last_name' => 'Fictif', 'person_key' => CleDePersonne::pour('zoe@fictive.example.invalid'), 'metadata' => '{"kind":"console"}']);
    $attendu = match ($traitement) {
        'federations' => ['email_type' => 'nominatif', 'domaine_verifie' => false, 'domaine_verifie_le' => null],
        'presse, qualification' => ['rubrique' => 'L’"éco" ? \\ été', 'media_id' => 4],
        'presse, opposition' => ['opposition_presse_le' => '2026-12-22'],
        'dossier client' => ['console_ref' => 'site:client:0b5c3a9e-1f2d-4c6b-8a7e-9d0c1b2a3f4e:contact:c-1'],
        default => ['email_nature' => 'perso'],
    };
    if ($traitement === 'collecte') {
        DB::table('contacts')->where('id', $id)->update(['email' => null]);
    }
    $journaliste = $traitement !== 'presse, opposition' ? 0 : DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'last_name' => 'Fictif', 'contact_id' => $id,
        'media_id' => rhbMedia(), 'source' => 'wikidata']);
    $lecture = ['collecte' => 'normalized_hash', 'dossier client' => '"person_key" = .* for update'][$traitement] ?? '';
    rhbOppositionPendant($id, $lecture, fn () => match ($traitement) {
        'federations' => (new ReflectionMethod(CrmImportFederations::class, 'typerContacts'))->invoke(app(CrmImportFederations::class), $this->cie, ['personnes' => [['email' => 'zoe@fictive.example.invalid', 'email_verifie_le' => null]]]),
        'presse, qualification' => QualificationPresse::completerContact($id, null, $attendu + ['kind' => 'jamais réécrit', 'acces' => null, 'vide' => '']),
        'presse, opposition' => LienJournalisteContact::opposer($journaliste),
        'dossier client' => rhbDossier(['prenom' => 'Zoe', 'nom' => 'Fictif', 'email' => 'zoe@fictive.example.invalid', 'person_key' => CleDePersonne::pour('zoe@fictive.example.invalid')]),
        default => rhbCollecte(['first_name' => 'Zoe', 'last_name' => 'Fictif', 'email' => 'zoe.fictif@gmail.com']),
    });

    $lu = rhbMeta($id);
    expect($lu)->toMatchArray($attendu + ['kind' => 'console', 'telephone_ecarte_le' => '2026-12-22'])->not->toHaveKeys(['acces', 'vide']);
})->with(['federations', 'presse, qualification', 'presse, opposition', 'dossier client', 'collecte']);

test('fusion : une valeur piégée reste intacte, un contenu inattendu ne perd pas la clé, une clé présente garde sa valeur', function () {
    $piege = ['a' => "l'été \"cité\" \\ fin? :x ?| \\", 'b' => [], 'c' => null];
    $id = rhbFiche(['metadata' => '[]']);
    DB::table('contacts')->where('id', $id)->update(['metadata' => MetadonneesContact::fusion($piege)]);
    expect(rhbMeta($id))->toBe($piege);
    MetadonneesContact::poser($id, ['b' => 2]);
    MetadonneesContact::completer($id, ['a' => 'x', 'c' => 'x', 'd' => 4]);
    expect(rhbMeta($id))->toEqual(['b' => 2, 'd' => 4] + $piege);
});

// ── 2. Numéro corrigé par une ingestion ─────────────────────────────────────

test('formulaire du site : le nouveau numéro entre au registre, que la marque soit sur la fiche, l’ancienne ou la nouvelle personne', function (string $marque) {
    $id = rhbFiche(['external_ref' => 'site:1', 'person_key' => 'p-ancienne']);
    $autre = rhbFiche(['person_key' => $marque === 'nouvelle' ? 'p-nouvelle' : 'p-ancienne', 'phone' => null]);
    EcartTelephone::marquerFiche($this->ws, $marque === 'fiche' ? $id : $autre);
    rhbSite($this->cie, 'p-nouvelle', 'site:1', 'zoe@fictive.example.invalid', '01 99 00 00 71');

    expect(DB::table('contacts')->where('id', $id)->value('person_key'))->toBe('p-nouvelle')->and(rhbMarquee($id))->toBeTrue()->and(rhbAuRegistre('01 99 00 00 71'))->toBeTrue();
})->with(['fiche', 'ancienne', 'nouvelle']);

test('formulaire du site : la personne change, pas le numéro ; la marque suit et le numéro entre au registre', function () {
    $id = rhbFiche(['external_ref' => 'site:1', 'person_key' => 'p-ancienne']);
    EcartTelephone::marquerFiche($this->ws, rhbFiche(['person_key' => 'p-nouvelle', 'phone' => null]));
    rhbSite($this->cie, 'p-nouvelle', 'site:1', null, null);

    expect(rhbMarquee($id))->toBeTrue()->and(rhbAuRegistre('01 99 00 00 70'))->toBeTrue();
});

test('dossier client et collecte : le nouveau numéro d’une personne qui refuse entre au registre', function (string $source) {
    $cle = CleDePersonne::pour('zoe@fictive.example.invalid');
    $id = rhbFiche(['first_name' => 'Zoe', 'last_name' => 'Fictif', 'phone' => $source === 'collecte' ? null : '3949', 'person_key' => $source === 'collecte' ? null : $cle, 'email' => $source === 'collecte' ? null : 'zoe@fictive.example.invalid']);
    // La marque est sur une autre fiche de la personne : la collecte vient seulement de donner sa clé à celle-ci.
    EcartTelephone::marquerFiche($this->ws, rhbFiche(['person_key' => $cle, 'phone' => null]));
    $personne = ['email' => 'zoe@fictive.example.invalid'];
    $source === 'collecte' ? rhbCollecte($personne + ['first_name' => 'Zoe', 'last_name' => 'Fictif', 'phone' => '0199000071'])
        : rhbDossier($personne + ['prenom' => 'Zoe', 'nom' => 'Fictif', 'telephone' => '+33199000071']);

    expect((string) DB::table('contacts')->where('id', $id)->value('phone'))->toContain('199000071')->and(rhbMarquee($id))->toBeTrue()->and(rhbAuRegistre('01 99 00 00 71'))->toBeTrue();
})->with(['dossier client', 'collecte']);

test('dossier client : une fiche neuve de la même personne, dans une autre entreprise, naît marquée', function () {
    EcartTelephone::marquerFiche($this->ws, rhbFiche(['person_key' => CleDePersonne::pour('zoe@fictive.example.invalid')]));
    rhbDossier(['prenom' => 'Zoe', 'nom' => 'Fictif', 'email' => 'zoe@fictive.example.invalid', 'telephone' => '+33199000071', 'person_key' => CleDePersonne::pour('zoe@fictive.example.invalid')], '900000210');

    $id = (int) DB::table('contacts')->where('company_id', '!=', $this->cie)->value('id');
    expect($id)->toBeGreaterThan(0)->and(rhbMarquee($id))->toBeTrue()->and(rhbAuRegistre('01 99 00 00 71'))->toBeTrue();
});

test('numéro proposé par un tiers et posé sur une fiche vide : il suit aussi le refus', function () {
    $id = rhbFiche(['phone' => null, 'metadata' => '{"telephone_ecarte_le":"2026-12-01"}']);
    expect(app(Propositions::class)->proposer($this->ws, Propositions::PERSONNE, $id, 'phone', '0199000071', Propositions::ORIGINES[0], 'ref-1'))->toBe(Propositions::REMPLI)
        ->and(rhbAuRegistre('01 99 00 00 71'))->toBeTrue();
});

test('sans clé d’empreinte : l’ingestion passe, la marque suit, le journal ne cite aucun numéro', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $id = rhbFiche(['external_ref' => 'site:1', 'person_key' => 'p-ancienne']);
    EcartTelephone::marquerFiche($this->ws, rhbFiche(['person_key' => 'p-nouvelle', 'phone' => null]));
    $journal = '';
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journal): void {
        $journal .= $m->message . json_encode($m->context);
    });
    rhbSite($this->cie, 'p-nouvelle', 'site:1', null, '01 99 00 00 71');

    expect(rhbMarquee($id))->toBeTrue()->and($journal)->toContain('non inscrit')->not->toContain('99 00 00 71')->not->toContain('99000071');
});

test('témoin et coût : personne sans refus, rien au registre ; aucune requête de plus si rien ne change, une seule sinon', function () {
    rhbFiche(['external_ref' => 'site:1', 'person_key' => 'p-libre', 'phone' => '0199000070', 'email' => 'zoe@fictive.example.invalid', 'first_name' => 'Zoe', 'last_name' => 'Fictif']);
    $lecturesDeMarque = fn (Closure $f): int => count(array_filter(rhbRequetes($f), fn (string $s): bool => str_contains($s, 'telephone_ecarte_le')));
    $site = fn (string $tel): Closure => fn () => rhbSite($this->cie, 'p-libre', 'site:1', 'zoe@fictive.example.invalid', $tel);
    $creation = fn () => rhbSite($this->cie, 'p-neuve', 'site:2', null, '0199000075', 'Neuve');

    expect($lecturesDeMarque($site('0199000070')))->toBe(0)->and($lecturesDeMarque($site('0199000071')))->toBe(1)->and($lecturesDeMarque($creation))->toBe(0)
        // Collecte : UNE lecture par message, celle de `GardeCoordonnees` avant l'écriture (numéros refusés par un contact de la fiche) ; aucune par personne.
        ->and($lecturesDeMarque(fn () => rhbCollecte(['first_name' => 'Zoe', 'last_name' => 'Fictif', 'email' => 'zoe@fictive.example.invalid', 'phone' => '0199000079'])))->toBe(1)
        ->and($lecturesDeMarque(fn () => rhbCollecte(['first_name' => 'Ana', 'last_name' => 'Neuve', 'email' => 'ana@fictive.example.invalid', 'phone' => '0199000078'])))->toBe(1)
        ->and(DB::table('envoi_oppositions_registre')->count())->toBe(0);
});

// ── 3. Liste, appel et rappel ───────────────────────────────────────────────

function rhbConnecte(): void
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice', 'password_hash' => Hash::make('MotDePasseDeTest12345!'),
        'current_workspace_id' => test()->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId(test()->ws);
    $u->assignRole('operator');
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => test()->ws, 'role_slug' => 'operator', 'invited_at' => now(), 'joined_at' => now()]);
    test()->actingAs($u);
}

test('liste des contacts : l’état du téléphone suit la personne, en un nombre fixe de requêtes', function () {
    rhbConnecte();
    $attendus = [
        rhbFiche(['person_key' => 'p-1', 'metadata' => '{"telephone_ecarte_le":"2026-12-01"}']) => 'oppose',
        rhbFiche(['person_key' => 'p-1', 'phone' => '01 99 00 00 71']) => 'oppose',
        rhbFiche(['person_key' => 'p-2', 'phone' => '01 99 00 00 72', 'metadata' => '{"opposition_presse_le":"2026-12-01"}']) => 'oppose',
        rhbFiche(['person_key' => 'p-3', 'phone' => '+33 1 99 00 00 73']) => 'oppose',
        rhbFiche(['person_key' => null, 'phone' => '01 99 00 00 74']) => 'ouvert',
        rhbFiche(['person_key' => null, 'phone' => null]) => 'ouvert',
        rhbFiche(['person_key' => 'p-4', 'phone' => '3949']) => 'ouvert',
    ];
    DB::table('opt_out')->insert(['phone' => '0199000073', 'scope' => 'lettre', 'source' => 'test', 'created_at' => now()]);
    $lire = fn (): array => $this->getJson('/api/v1/contacts?per_page=100')->assertOk()->json('data');
    $lire(); // droits et schéma gardés en mémoire à la première lecture
    $peu = count(rhbRequetes(function () use ($lire, $attendus): void {
        expect(collect($lire())->pluck('etat_telephone', 'id')->sortKeys()->all())->toBe($attendus);
    }));
    foreach (range(10, 49) as $n) {
        rhbFiche(['person_key' => "p-{$n}", 'phone' => "01 99 00 01 {$n}"]);
    }
    $lire(); // les 40 fiches de plus contredisent le total gardé en cache : il se recompte une fois, après cette réponse

    expect(count(rhbRequetes(fn () => expect($lire())->toHaveCount(47))))->toBe($peu);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]); // registres illisibles : jamais « ouvert », et la liste reste
    $etats = collect($lire())->pluck('etat_telephone', 'id');
    expect($etats[array_key_first($attendus)])->toBe('oppose')->and($etats[array_keys($attendus)[4]])->toBe('inconnu')->and($etats[array_keys($attendus)[5]])->toBe('ouvert');
});

test('appel et rappel refusés avec un message clair ; note et modification restent possibles', function (string $cas) {
    rhbConnecte();
    $cle = hash('sha256', 'personne');
    $id = rhbFiche(['person_key' => $cle]);
    match ($cas) {
        'marque sur une fiche à la corbeille' => rhbFiche(['person_key' => $cle, 'phone' => null, 'deleted_at' => now(), 'metadata' => '{"telephone_ecarte_le":"2026-12-01"}']),
        'numéro au registre' => (new OppositionParCanal)->inscrireChamp($this->ws, '01 99 00 00 70', 'test', 'test'),
        default => config(['crm.provenance_tiers.cle_empreinte_telephone' => null]),
    };
    $code = $cas === 'registre illisible' ? 'telephone_inconnu' : 'telephone_oppose';
    foreach (['appels' => ['compte_rendu' => 'Appel'], 'rappel' => ['le' => '2027-01-12']] as $geste => $corps) {
        $r = $this->postJson("/api/v1/crm/persons/{$cle}/{$geste}", $corps)->assertStatus(409)->assertJsonPath('error', $code);
        expect($r->json('message'))->toContain('aucun appel ni rappel');
        // Le numéro seul est opposé : on ne dit pas que la personne a refusé.
        expect($r->json('message'))->toContain(['marque sur une fiche à la corbeille' => 'Cette personne refuse d’être appelée', 'numéro au registre' => 'Ce numéro ne doit pas être appelé'][$cas] ?? 'illisibles');
    }
    // La fiche dit la même chose AVANT le geste : l'écran ne le propose pas.
    $this->getJson("/api/v1/crm/persons/{$cle}/timeline")->assertOk()->assertJsonPath('fiche.etat_telephone', $code === 'telephone_inconnu' ? 'inconnu' : 'oppose')
        ->assertJsonPath('fiche.motif_telephone', ['marque sur une fiche à la corbeille' => 'personne', 'numéro au registre' => 'numero'][$cas] ?? null);
    expect(DB::table('activities')->count())->toBe(0);
    $this->postJson("/api/v1/crm/persons/{$cle}/notes", ['texte' => 'Préfère un courrier'])->assertStatus(201);
    $this->patchJson("/api/v1/crm/contacts/{$id}", ['fonction' => 'Gérante'])->assertOk();
})->with(['marque sur une fiche à la corbeille', 'numéro au registre', 'registre illisible']);

test('fiche sans refus, même au numéro illisible : le téléphone est ouvert et l’appel accepté', function () {
    rhbConnecte();
    rhbFiche(['person_key' => $cle = hash('sha256', 'personne'), 'phone' => '3949']);
    $this->getJson("/api/v1/crm/persons/{$cle}/timeline")->assertOk()->assertJsonPath('fiche.etat_telephone', 'ouvert');
    $this->postJson("/api/v1/crm/persons/{$cle}/appels", ['compte_rendu' => 'Appel'])->assertStatus(201);
});

// ── 4. Opposition inscrite hors du bouton ───────────────────────────────────

test('une opposition reçue par le numéro marque toutes les fiches de la personne, jamais un homonyme', function (string $voie, string $ecriture) {
    $meme = ['first_name' => 'Zoe', 'last_name' => 'Fictif'];
    $porte = rhbFiche($meme + ['phone' => $ecriture]);
    $ailleurs = rhbFiche(['phone' => null, 'deleted_at' => now()]);
    $autreSociete = fn (string $siren): array => ['company_id' => DB::table('companies')->insertGetId(['workspace_id' => $this->ws, 'denomination' => 'Autre', 'siren' => $siren])];
    // Même nom au même numéro : la même personne. Avec un autre nom, ce serait un standard partagé (RefusNumeroPartageTest).
    $sansCle = rhbFiche($autreSociete('900000244') + $meme + ['person_key' => null, 'phone' => '+33 1 99 00 00 70']);
    $homonyme = rhbFiche(['person_key' => 'p-homonyme', 'phone' => '01 99 00 00 79'] + $autreSociete('900000228') + $meme);
    $inscrire = fn () => $voie === 'registre' ? (new OppositionParCanal)->inscrireTelephone($this->ws, '01.99.00.00.70', 'test', 'test')
        : app(DeduplicationService::class)->addOptOut(null, '01.99.00.00.70', 'test', null, ['business']);
    $inscrire();

    expect(array_map(rhbMarquee(...), [$porte, $ailleurs, $sansCle, $homonyme]))->toBe([true, true, true, false]);
    // Le numéro est ensuite remplacé sans passer par la fiche : la personne reste écartée de la file.
    DB::table('contacts')->where('id', $porte)->update(['phone' => '01 99 00 00 71']);
    $affaire = DB::table('deals')->insertGetId(['workspace_id' => $this->ws, 'company_id' => $this->cie, 'primary_contact_id' => $porte]);
    expect((new FileContact)->construire($this->ws)['ecartes'])->toBe([$affaire => ['opposition']]);
    // Rejouée : la date ne bouge pas, une fiche arrivée depuis est marquée.
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-23 10:00', 'UTC'));
    $neuve = rhbFiche($autreSociete('900000251') + $meme + ['person_key' => 'p-neuve']);
    $inscrire();
    expect(rhbMeta($porte)['telephone_ecarte_le'])->toBe('2026-12-22')->and(rhbMeta($neuve)['telephone_ecarte_le'])->toBe('2026-12-23');
})->with(['registre', 'opt_out'])->with(['01 99 00 00 70', '0033 (0)1 99 00 00 70', '01 99 00 00 69 / 70']);

test('le registre est celui d’un espace, `opt_out` vaut pour tous', function () {
    $ailleurs = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ailleurs, 'slug' => 'rhb-autre', 'name' => 'Autre espace', 'settings' => '{}']);
    $autre = rhbFiche(['workspace_id' => $ailleurs, 'company_id' => DB::table('companies')->insertGetId(['workspace_id' => $ailleurs, 'denomination' => 'Fictive', 'siren' => '900000236'])]);
    $ici = rhbFiche();
    (new OppositionParCanal)->inscrireTelephone($this->ws, '01 99 00 00 70', 'test', 'test');
    expect(rhbMarquee($ici))->toBeTrue()->and(rhbMarquee($autre))->toBeFalse();
    WorkspaceContext::run($this->ws, function () use ($autre): void {
        app(DeduplicationService::class)->addOptOut(null, '01 99 00 00 70', 'test');
        expect(rhbMarquee($autre))->toBeTrue()->and(WorkspaceContext::current())->toBe($this->ws);
    });
});

test('sous le rôle applicatif, soumis au cloisonnement : la marque est posée et l’état se lit', function () {
    $ici = rhbFiche();
    $corrigee = rhbFiche(['external_ref' => 'site:1', 'person_key' => 'p-autre', 'phone' => null]);
    WorkspaceContext::run($this->ws, function () use ($ici, $corrigee): void {
        DB::statement('SET LOCAL ROLE axion_app');
        app(DeduplicationService::class)->addOptOut(null, '01 99 00 00 70', 'test');
        rhbSite($this->cie, 'p-refus', 'site:1', null, '01 99 00 00 71');
        $etats = (new StatutTelephone)->pourContacts($this->ws, [$ici, $corrigee]);
        DB::statement('RESET ROLE');
        expect($etats)->toBe([$ici => 'oppose', $corrigee => 'oppose']);
    });
    expect(rhbMarquee($ici))->toBeTrue()->and(rhbMarquee($corrigee))->toBeTrue()->and(rhbAuRegistre('01 99 00 00 71'))->toBeTrue();
});

test('opposition donnée à la presse avec un numéro : la fiche au même nom et au même numéro est marquée', function () {
    // Même nom des deux côtés : avec un autre nom, ce serait peut-être une collègue (TableauRefusTelephoneTest).
    $id = rhbFiche(['first_name' => 'Zoe', 'last_name' => 'Fictif']);
    LienJournalisteContact::opposer(DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'first_name' => 'Zoe', 'last_name' => 'Fictif', 'phone' => '01 99 00 00 70',
        'media_id' => rhbMedia(), 'source' => 'wikidata']));
    expect(rhbMarquee($id))->toBeTrue();
});

test('la marque ne peut pas être posée : l’opposition reste inscrite, l’échec est journalisé sans le numéro', function () {
    rhbFiche();
    DB::statement('ALTER TABLE contacts RENAME COLUMN person_key TO illisible');
    $journal = '';
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$journal): void {
        $journal .= $m->message . json_encode($m->context);
    });
    WorkspaceContext::run($this->ws, function (): void {
        app(DeduplicationService::class)->addOptOut(null, '01 99 00 00 70', 'test', null, ['business']);
        expect(WorkspaceContext::current())->toBe($this->ws);
    });
    (new OppositionParCanal)->inscrireTelephone($this->ws, '01 99 00 00 70', 'test', 'test');

    expect(DB::table('opt_out')->where('phone', '0199000070')->count())->toBe(1)->and(DB::table('envoi_oppositions_registre')->where('portee', 'telephone')->count())->toBe(1)
        ->and($journal)->toContain('marque non posée')->toContain('42703')->not->toContain('99000070');
});

test('lecture par lots : une fiche inconnue n’est jamais « ouverte »', function () {
    expect((new StatutTelephone)->pourContacts($this->ws, []))->toBe([])->and((new StatutTelephone)->pourContacts($this->ws, [999999999]))->toBe([999999999 => 'inconnu']);
});
