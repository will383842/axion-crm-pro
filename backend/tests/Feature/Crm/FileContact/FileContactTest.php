<?php

use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** V4-15 — lecture des affaires, réglages par rôle. Données inventées (exemple.test, numéros fictifs). */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC')); // mardi 11:00 à Paris
});
afterEach(fn () => Carbon\Carbon::setTestNow());

function v415Espace(bool $actif = true): Workspace
{
    return Workspace::create([
        'id' => (string) Str::uuid(), 'slug' => 'v415-' . Str::random(8), 'name' => 'Espace V4-15',
        'settings' => $actif ? ['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])] : [],
    ]);
}

function v415Membre(Workspace $espace, string $role): User
{
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => $role . '-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $user->assignRole($role);

    return $user;
}

/** @return int identifiant de l'affaire */
function v415Affaire(Workspace $espace, string $telephone, array $contact = [], array $affaire = [], array $societe = []): int
{
    $cie = DB::table('companies')->insertGetId(array_merge([
        'workspace_id' => $espace->id, 'denomination' => 'Société fictive ' . Str::random(5), 'siren' => (string) random_int(100000000, 999999999),
        'legal_form' => '5710',
    ], $societe));
    $personne = DB::table('contacts')->insertGetId(array_merge([
        'workspace_id' => $espace->id, 'company_id' => $cie, 'last_name' => 'Fictif' . Str::random(5),
        'phone' => $telephone, 'email' => Str::random(6) . '@exemple.test', 'legal_basis' => 'legitimate_interest_b2b',
    ], $contact));

    return DB::table('deals')->insertGetId(array_merge([
        'workspace_id' => $espace->id, 'company_id' => $cie, 'primary_contact_id' => $personne,
    ], $affaire));
}

test('propose l’affaire saine ; écarte opposition au téléphone, à l’adresse et refus ancien', function () {
    $espace = v415Espace();
    $saine = v415Affaire($espace, '+33199000001');
    $tel = v415Affaire($espace, '+33199000002');
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => '+33199000002', 'reason' => 'gdpr_art21']);
    $mail = v415Affaire($espace, '+33199000003', ['email' => 'refus@exemple.test']);
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => ListeSuppression::empreinte('refus@exemple.test'), 'reason' => 'gdpr_art21']);
    $refus = v415Affaire($espace, '+33199000004', [], ['derniere_tentative_resultat' => 'refus', 'derniere_tentative_le' => now()->subYear(), 'status' => 'lost']);
    $encore = v415Affaire($espace, '+33199000004'); // même numéro : le refus suit la personne

    $r = (new FileContact)->construire((string) $espace->id);

    expect($r['proposables'])->toBe([$saine])
        ->and($r['ecartes'][$tel])->toContain('opposition')
        ->and($r['ecartes'][$mail])->toContain('opposition')
        ->and($r['ecartes'][$encore])->toContain('refus')
        ->and($r['ecartes'])->not->toHaveKey($refus);
});

test('plafond sur 30 jours par personne, toutes affaires confondues', function () {
    $espace = v415Espace();
    v415Affaire($espace, '+33199000005', [], ['nb_tentatives_contact' => 3, 'derniere_tentative_le' => now()->subDays(10), 'status' => 'lost']);
    v415Affaire($espace, '+33199000005', [], ['nb_tentatives_contact' => 1, 'derniere_tentative_le' => now()->subDays(29), 'status' => 'lost']);
    $courante = v415Affaire($espace, '+33199000005');

    expect((new FileContact)->construire((string) $espace->id)['ecartes'][$courante])->toContain('plafond_personne');
});

test('cloisonnement : les affaires et les tentatives d’un autre espace ne comptent pas', function () {
    $a = v415Espace();
    $b = v415Espace();
    $deA = v415Affaire($a, '+33199000006');
    v415Affaire($b, '+33199000006', [], ['nb_tentatives_contact' => 9, 'derniere_tentative_le' => now()]);
    v415Affaire($b, '+33199000007');

    $r = (new FileContact)->construire((string) $a->id);
    expect($r['proposables'])->toBe([$deA])->and($r['ecartes'])->toBe([]);
});

test('éteint par défaut, hors horaires, ou espace inconnu : rien', function () {
    $eteint = v415Espace(false);
    v415Affaire($eteint, '+33199000008');
    expect((new FileContact)->construire((string) $eteint->id)['proposables'])->toBe([]);

    $allume = v415Espace();
    v415Affaire($allume, '+33199000009');
    $nuit = (new FileContact)->construire((string) $allume->id, CarbonImmutable::parse('2026-12-22 22:00', 'UTC'));
    expect($nuit['proposables'])->toBe([])->and($nuit['fermeture'])->toBe('hors_horaire');
});

test('réglages : seul le propriétaire lit et écrit', function (string $role) {
    $espace = v415Espace(false);
    $this->actingAs(v415Membre($espace, $role))->getJson('/api/v1/reglages/file-contact')->assertForbidden();
    $this->putJson('/api/v1/reglages/file-contact', ReglagesFileContact::DEFAUTS)->assertForbidden();
})->with(['admin', 'operator', 'viewer']);

test('propriétaire : écrit, chaque changement au journal avec avant et après ; rejeu identique muet', function () {
    $espace = v415Espace(false);
    $this->actingAs(v415Membre($espace, 'owner'));
    $voulus = array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true, 'plafond_jour' => 5]);

    $this->getJson('/api/v1/reglages/file-contact')->assertOk()->assertJsonPath('actif', false);
    $this->putJson('/api/v1/reglages/file-contact', $voulus)->assertOk()->assertJsonPath('plafond_jour', 5);
    $this->putJson('/api/v1/reglages/file-contact', $voulus)->assertOk();

    $lignes = DB::table('business_events')->where('workspace_id', $espace->id)->where('action', 'file_contact.reglages_modifies')->get();
    expect($lignes)->toHaveCount(1);
    $contexte = json_decode((string) $lignes[0]->context, true);
    expect($contexte['avant']['actif'])->toBeFalse()->and($contexte['apres']['plafond_jour'])->toBe(5);
});

test('réglages hors bornes refusés (422) ; PUT /workspace ne les écrit ni ne les efface', function () {
    $espace = v415Espace();
    $this->actingAs(v415Membre($espace, 'owner'));

    $this->putJson('/api/v1/reglages/file-contact', array_merge(ReglagesFileContact::DEFAUTS, ['jours' => [7]]))->assertStatus(422);
    $this->putJson('/api/v1/workspace', ['settings' => ['file_contact' => ['actif' => true]]])->assertStatus(422);
    $this->putJson('/api/v1/workspace', ['settings' => ['autre' => 1]])->assertOk();

    expect(ReglagesFileContact::lire((string) $espace->id)['actif'])->toBeTrue();
});

/** La file de l'espace, à l'heure figée. */
function v415File(Workspace $espace): array
{
    return (new FileContact)->construire((string) $espace->id);
}

test('deux fiches d’une même personne : refus, plafond et « une seule fois » suivent la personne', function () {
    $espace = v415Espace();
    $cle = ['person_key' => 'personne-fictive-1'];
    v415Affaire($espace, '+33199000010', $cle, ['derniere_tentative_resultat' => 'refus', 'nb_tentatives_contact' => 4, 'derniere_tentative_le' => now()->subDays(2), 'status' => 'lost']);
    $deux = v415Affaire($espace, '+33199000011', $cle);
    $trois = v415Affaire($espace, '+33199000012', $cle);
    $autre = ['person_key' => 'personne-fictive-2'];
    $a = v415Affaire($espace, '+33199000013', $autre);
    $b = v415Affaire($espace, '+33199000014', $autre);

    $r = v415File($espace);
    expect($r['proposables'])->toBe([$a])
        ->and($r['ecartes'][$deux])->toContain('refus', 'plafond_personne')
        ->and($r['ecartes'][$trois])->toContain('refus')
        ->and($r['ecartes'][$b])->toBe(['doublon_personne']);
});

test('les tentatives s’additionnent entre fiches, même jointes l’une par la clé, l’autre par un numéro à la corbeille', function () {
    $espace = v415Espace();
    $tentees = ['nb_tentatives_contact' => 2, 'derniere_tentative_le' => now()->subDays(5), 'status' => 'lost'];
    v415Affaire($espace, '+33199000015', [], $tentees);                                   // fiche sans clé, même numéro que la corbeille
    v415Affaire($espace, '+33199000015', ['person_key' => 'p-somme', 'deleted_at' => now()], ['status' => 'lost']);
    v415Affaire($espace, '+33199000016', ['person_key' => 'p-somme'], $tentees);
    $courante = v415Affaire($espace, '+33199000017', ['person_key' => 'p-somme']);

    expect(v415File($espace)['ecartes'][$courante])->toBe(['plafond_personne']);
});

test('une tentative du jour sur une fiche ferme les autres fiches de la personne et compte pour une seule place', function () {
    $espace = v415Espace();
    DB::table('workspaces')->where('id', $espace->id)->update(['settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true, 'plafond_jour' => 2])])]);
    $cle = ['person_key' => 'p-jour'];
    $jour = ['nb_tentatives_contact' => 1, 'derniere_tentative_le' => now()->subHour()];
    v415Affaire($espace, '+33199000018', $cle, $jour);
    v415Affaire($espace, '+33199000019', $cle, $jour);
    $soeur = v415Affaire($espace, '+33199000020', $cle);
    $saine = v415Affaire($espace, '+33199000021');

    $r = v415File($espace);
    expect($r['proposables'])->toBe([$saine])->and($r['ecartes'][$soeur])->toContain('deja_tentee_aujourdhui');
});

test('opposition sur une autre fiche de la personne, corbeille comprise', function (array $autre, Closure $opposer) {
    $espace = v415Espace();
    v415Affaire($espace, '+33199000022', $autre + ['person_key' => 'p-opposee'], ['status' => 'lost']);
    $courante = v415Affaire($espace, '+33199000023', ['person_key' => 'p-opposee', 'email' => null]);
    expect(v415File($espace)['proposables'])->toBe(isset($autre['metadata']) ? [] : [$courante]); // témoin

    $opposer((string) $espace->id);
    $r = v415File($espace);
    expect($r['proposables'])->toBe([])->and($r['ecartes'][$courante])->toBe(['opposition']);
})->with([
    'adresse (art. 21)' => [['email' => 'opposee@exemple.test'], fn () => DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => ListeSuppression::empreinte('opposee@exemple.test'), 'reason' => 'gdpr_art21'])],
    'adresse, fiche à la corbeille' => [['email' => 'opposee@exemple.test', 'deleted_at' => '2026-01-01'], fn () => DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => ListeSuppression::empreinte('opposee@exemple.test'), 'reason' => 'gdpr_art21'])],
    'numéro, fiche à la corbeille' => [['deleted_at' => '2026-01-01'], fn () => DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => '+33199000022'])],
    'demande d’effacement' => [['metadata' => '{"motif":"demande_effacement"}', 'deleted_at' => '2026-01-01'], fn () => null],
    'mise à l’écart de la personne' => [[], fn (string $ws) => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => 'p-opposee', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b', 'opposition_at' => now()])],
]);

test('même clé de personne dans un autre espace : ni refus ni opposition ne traversent', function () {
    [$ici, $ailleurs] = [v415Espace(), v415Espace()];
    v415Affaire($ailleurs, '+33199000024', ['person_key' => 'p-commune'], ['derniere_tentative_resultat' => 'refus', 'derniere_tentative_le' => now()]);
    $mienne = v415Affaire($ici, '+33199000025', ['person_key' => 'p-commune']);

    expect(v415File($ici)['proposables'])->toBe([$mienne]);
});

test('écartés pour de bon : jamais proposés, une affaire saine le reste', function (string $telephone, array $contact, array $affaire, array $societe) {
    $espace = v415Espace();
    v415Affaire($espace, $telephone, $contact, $affaire, $societe);
    $saine = v415Affaire($espace, '+33199000027');

    expect(v415File($espace)['proposables'])->toBe([$saine]);
})->with([
    'non diffusible' => ['+33199000026', [], [], ['insee_non_diffusible_le' => '2026-01-01']],
    'entreprise fermée' => ['+33199000026', [], [], ['insee_ferme_le' => '2026-01-01']],
    'entreprise supprimée' => ['+33199000026', [], [], ['deleted_at' => '2026-01-01']],
    'contact supprimé' => ['+33199000026', ['deleted_at' => '2026-01-01'], [], []],
    'sans contact' => ['+33199000026', [], ['primary_contact_id' => null], []],
    'numéro vide' => ['  ', [], [], []],
    'numéro illisible' => ['voir accueil', [], [], []],
    'base légale absente' => ['+33199000026', ['legal_basis' => null], [], []],
    'accord lettre' => ['+33199000026', ['legal_basis' => 'consent'], [], []],
    'relance future' => ['+33199000026', [], ['prochaine_relance_le' => '2026-12-23 09:00+00'], []],
    'déjà tentée aujourd’hui' => ['+33199000026', [], ['derniere_tentative_le' => '2026-12-22 08:00+00', 'nb_tentatives_contact' => 1], []],
    'numéro faux' => ['+33199000026', [], ['derniere_tentative_resultat' => 'coordonnee_invalide', 'derniere_tentative_le' => '2026-01-01'], []],
    'autre étape' => ['+33199000026', [], ['etape' => 'repondu'], []],
]);

test('à ne pas démarcher : écartée, avec son motif', function () {
    $espace = v415Espace();
    $id = v415Affaire($espace, '+33199000028', [], [], ['siren' => '900000001']);
    DB::table('entreprises_ne_pas_demarcher')->insert(['workspace_id' => $espace->id, 'siren' => '900000001', 'empreinte' => hash('sha256', '900000001')]);

    expect(v415File($espace))->toMatchArray(['proposables' => [], 'ecartes' => [$id => ['ne_pas_demarcher']]]);
});

test('forme juridique : une entreprise individuelle, un groupement ou une forme inconnue vaut une personne', function (?string $forme, bool $societe) {
    $espace = v415Espace();
    $interet = v415Affaire($espace, '+33199000029', [], [], ['legal_form' => $forme]);
    $demande = v415Affaire($espace, '+33199000030', ['legal_basis' => 'precontractual'], [], ['legal_form' => $forme]);

    expect(v415File($espace)['proposables'])->toBe($societe ? [$interet, $demande] : [$demande]);
})->with([
    ['5710', true], ['5499', true], ['6540', true], ['9220', true], ['7210', true], ['9900', true],
    ['1000', false], ['2110', false], ['2310', false], [null, false], ['', false], ['SAS', false], ['571', false], ['3999', false], ['8888', false], ['9999', false],
]);

test('les écartés n’occupent pas les places : lecture par lots jusqu’à remplir', function (string $phone, ?string $forme, ?int $derniere) {
    $espace = v415Espace();
    DB::statement("INSERT INTO companies (workspace_id, siren, denomination, legal_form) SELECT ?, (700000000 + g)::text, 'Fictive ' || g, ? FROM generate_series(1, 620) g", [$espace->id, $forme]);
    DB::statement("INSERT INTO contacts (workspace_id, company_id, last_name, phone, legal_basis) SELECT workspace_id, id, 'Fictif', ?, 'legitimate_interest_b2b' FROM companies WHERE workspace_id = ?", [$phone, $espace->id]);
    DB::statement('INSERT INTO deals (workspace_id, company_id, primary_contact_id, derniere_tentative_le, nb_tentatives_contact) SELECT workspace_id, company_id, id, now() - make_interval(days => ?::int), CASE WHEN ?::int IS NULL THEN 0 ELSE 1 END FROM contacts WHERE workspace_id = ?', [$derniere, $derniere, $espace->id]);
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => '+33199000031']);
    $saines = array_map(fn (int $i): int => v415Affaire($espace, "+3319900010{$i}", [], $derniere === null ? [] : ['derniere_tentative_le' => now()->subDay(), 'nb_tentatives_contact' => 1]), range(1, 3));

    expect(v415File($espace)['proposables'])->toBe($saines);
})->with([
    'opposées, jamais tentées' => ['+33199000031', '5710', null],
    'opposées, tentées à la même date' => ['+33199000031', '5710', 60],
    'écartées en SQL' => ['+33199000032', null, null],
]);

test('une personne vue dans un lot n’est pas reproposée au lot suivant, et les places restent bornées', function () {
    $espace = v415Espace();
    $premiere = v415Affaire($espace, '+33199000033', ['person_key' => 'p-lots']);
    DB::statement("INSERT INTO companies (workspace_id, siren, denomination, legal_form) SELECT ?, (710000000 + g)::text, 'Fictive ' || g, '5710' FROM generate_series(1, 300) g", [$espace->id]);
    DB::statement("INSERT INTO contacts (workspace_id, company_id, last_name, phone, legal_basis) SELECT workspace_id, id, 'Fictif', '+33199000033', 'legitimate_interest_b2b' FROM companies WHERE workspace_id = ? AND siren >= '710000001' AND siren <= '710000300' AND denomination LIKE 'Fictive %'", [$espace->id]);
    DB::statement('INSERT INTO deals (workspace_id, company_id, primary_contact_id) SELECT workspace_id, company_id, id FROM contacts WHERE workspace_id = ? AND person_key IS NULL', [$espace->id]);
    $memePersonne = v415Affaire($espace, '+33199000034', ['person_key' => 'p-lots']);
    $suivantes = array_map(fn (int $i): int => v415Affaire($espace, '+331990002' . sprintf('%02d', $i)), range(1, 25));

    $r = v415File($espace);
    expect($r['proposables'])->toBe([$premiere, ...array_slice($suivantes, 0, 19)])
        ->and($r['ecartes'][$memePersonne])->toBe(['doublon_personne'])
        ->and($r['ecartes'][$suivantes[19]])->toBe(['plafond_jour']);
});

test('lecture impossible : fermé, rien n’est proposé', function () {
    $espace = v415Espace();
    v415Affaire($espace, '+33199000035');
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    expect(v415File($espace))->toBe(['fermeture' => 'illisible', 'proposables' => [], 'ecartes' => []]);
});

test('réglage enregistré hors bornes : retour aux défauts, donc éteint', function () {
    $espace = v415Espace();
    DB::table('workspaces')->where('id', $espace->id)->update(['settings' => json_encode(['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true, 'plafond_jour' => 21])])]);

    expect(ReglagesFileContact::lire((string) $espace->id))->toBe(ReglagesFileContact::DEFAUTS);
});

test('plafond par jour : 20 accepté, 21 et 500 refusés par l’API', function (int $plafond, int $statut) {
    $espace = v415Espace(false);
    $this->actingAs(v415Membre($espace, 'owner'))
        ->putJson('/api/v1/reglages/file-contact', array_merge(ReglagesFileContact::DEFAUTS, ['plafond_jour' => $plafond]))->assertStatus($statut);
})->with([[20, 200], [21, 422], [500, 422]]);

test('au-delà de 30 jours, les tentatives ne comptent plus ; un refus, si', function () {
    $espace = v415Espace();
    $cle = ['person_key' => 'p-ancienne'];
    v415Affaire($espace, '+33199000036', $cle, ['nb_tentatives_contact' => 9, 'derniere_tentative_le' => now()->subDays(31), 'status' => 'lost']);
    $courante = v415Affaire($espace, '+33199000037', $cle);
    expect(v415File($espace)['proposables'])->toBe([$courante]);

    DB::table('deals')->where('status', 'lost')->update(['derniere_tentative_resultat' => 'refus']);
    expect(v415File($espace)['ecartes'][$courante])->toBe(['refus']);
});
