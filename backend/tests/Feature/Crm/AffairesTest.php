<?php

/**
 * Lot G2-D — Affaires côté serveur (cahier G1-G2 § 11, PR #619).
 *
 * Le cloisonnement par espace est rejoué SOUS LE RÔLE APPLICATIF (pgsql_app, RLS) ET SOUS LE
 * PROPRIÉTAIRE (qui ignore la RLS : c'est lui qui prouve le filtre explicite).
 * Données fictives seulement (`@example.test`).
 */

use App\Crm\Affaires\Affaires;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 10:00:00', 'UTC'));
    $this->espaceA = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-aff-a', 'name' => 'Espace A', 'settings' => []]);
    $this->espaceB = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-aff-b', 'name' => 'Espace B', 'settings' => []]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function affActeur(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(),
        'email' => Str::uuid() . '@example.test',
        'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'),
        'current_workspace_id' => $espaceId,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espaceId);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore([
        'user_id' => $u->id, 'workspace_id' => $espaceId, 'role_slug' => $role,
        'invited_at' => now(), 'joined_at' => now(),
    ]);

    return $u;
}

function affEntreprise(string $ws, string $siren, string $nom, bool $corbeille = false): int
{
    return (int) DB::table('companies')->insertGetId([
        'workspace_id' => $ws, 'siren' => $siren, 'denomination' => $nom,
        'discovery_source' => 'site', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}',
        'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau',
        'deleted_at' => $corbeille ? now() : null,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @param array<string,mixed> $plus */
function affAffaire(string $ws, int $entreprise, array $plus = []): int
{
    return (int) DB::table('deals')->insertGetId($plus + ['workspace_id' => $ws, 'company_id' => $entreprise]);
}

function affSous(string $mode, string $ws, Closure $f): mixed
{
    if ($mode === 'proprio') {
        return $f();
    }
    WorkspaceContext::set($ws);
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

test('1. un lecteur : GET 200, mais 403 sur POST et PATCH, rien ne bouge ; un opérateur : 201 et 200', function () {
    $lecteur = affActeur($this->espaceA->id, 'viewer');
    $operateur = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $id = affAffaire($this->espaceA->id, $e);

    $this->actingAs($lecteur);
    $this->getJson('/api/v1/crm/affaires')->assertOk();
    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $e])->assertForbidden();
    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'contacte'])->assertForbidden();
    expect(DB::table('deals')->count())->toBe(1)
        ->and(DB::table('deals')->where('id', $id)->value('etape'))->toBe('a_contacter')
        ->and(DB::table('activities')->count())->toBe(0);

    $this->actingAs($operateur);
    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $e, 'titre' => 'Devis fictif', 'montant' => 1200, 'chance' => 40, 'signature_prevue' => '2026-12-31'])
        ->assertCreated()->assertJsonPath('etape', 'a_contacter')->assertJsonPath('montant', 1200);
    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'contacte'])->assertOk()->assertJsonPath('etape', 'contacte');
    expect(DB::table('deals')->count())->toBe(2)
        ->and(DB::table('deals')->where('company_id', $e)->where('titre', 'Devis fictif')->value('status'))->toBe('open');
});

test('2. affaire d’un autre espace : absente de la liste, PATCH 404, intacte (rôle applicatif ET propriétaire)', function (string $mode) {
    $moi = affActeur($this->espaceA->id, 'operator');
    $eA = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $eB = affEntreprise($this->espaceB->id, '222222222', 'Société fictive B');
    $idA = affAffaire($this->espaceA->id, $eA, ['value_eur' => 500, 'probability' => 20]);
    $idB = affAffaire($this->espaceB->id, $eB);

    $liste = affSous($mode, $this->espaceA->id, fn () => Affaires::liste($this->espaceA->id));
    expect(collect($liste)->pluck('id')->all())->toBe([(string) $idA], $mode);

    $this->actingAs($moi);
    $this->patchJson("/api/v1/crm/affaires/{$idB}", ['etape' => 'gagne'])->assertNotFound();
    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $eB])->assertNotFound();
    expect(DB::table('deals')->where('id', $idB)->value('etape'))->toBe('a_contacter')
        ->and(DB::table('deals')->where('id', $idB)->value('status'))->toBe('open')
        ->and(DB::table('deals')->count())->toBe(2)
        ->and(DB::table('activities')->count())->toBe(0);
})->with(['app', 'proprio']);

test('3. perdu sans raison : 422 ; avec raison : lost ; gagne : won et une activité stage_changed ; raison interdite hors perdu', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $id = affAffaire($this->espaceA->id, $e);
    $this->actingAs($moi);

    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'perdu'])->assertUnprocessable();
    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'contacte', 'raison_perte' => 'Pas de budget'])->assertUnprocessable();
    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'inconnue'])->assertUnprocessable();
    expect(DB::table('deals')->where('id', $id)->value('etape'))->toBe('a_contacter')
        ->and(DB::table('activities')->count())->toBe(0);

    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'gagne'])->assertOk()->assertJsonPath('etape', 'gagne');
    $deal = DB::table('deals')->where('id', $id)->first();
    $act = DB::table('activities')->where('kind', 'stage_changed')->get();
    expect($deal->status)->toBe('won')
        ->and($act)->toHaveCount(1)
        ->and($act[0]->subject_type)->toBe('deal')
        ->and((int) $act[0]->subject_id)->toBe($id)
        ->and((int) $act[0]->deal_id)->toBe($id)
        ->and(json_decode($act[0]->payload, true))->toMatchArray(['de' => 'a_contacter', 'vers' => 'gagne']);

    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'perdu', 'raison_perte' => 'Pas de budget'])->assertOk();
    $deal = DB::table('deals')->where('id', $id)->first();
    expect($deal->status)->toBe('lost')->and($deal->raison_perte)->toBe('Pas de budget');

    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'devis'])->assertOk();
    $deal = DB::table('deals')->where('id', $id)->first();
    expect($deal->status)->toBe('open')->and($deal->raison_perte)->toBeNull()
        ->and(DB::table('deal_history')->count())->toBe(0);
});

test('4. entreprise en corbeille : affaire absente de la liste ; POST sur elle : 404', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $vivante = affEntreprise($this->espaceA->id, '111111111', 'Société vivante');
    $retiree = affEntreprise($this->espaceA->id, '333333333', 'Société retirée', true);
    $idVivante = affAffaire($this->espaceA->id, $vivante);
    affAffaire($this->espaceA->id, $retiree);
    $this->actingAs($moi);

    $r = $this->getJson('/api/v1/crm/affaires')->assertOk();
    expect(collect($r->json('data'))->pluck('id')->all())->toBe([(string) $idVivante])
        ->and($r->json('aujourdhui'))->toBe('2026-12-10')
        ->and($r->json('data.0.entreprise'))->toBe('Société vivante');
    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $retiree])->assertNotFound();
    expect(DB::table('deals')->count())->toBe(2);
});

test('4 bis. POST : validations et projection (signature à Paris)', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $this->actingAs($moi);

    $this->postJson('/api/v1/crm/affaires', [])->assertUnprocessable();
    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $e, 'montant' => -1])->assertUnprocessable();
    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $e, 'chance' => 101])->assertUnprocessable();
    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $e, 'signature_prevue' => 'demain'])->assertUnprocessable();
    expect(DB::table('deals')->count())->toBe(0);

    $this->postJson('/api/v1/crm/affaires', ['entreprise_id' => $e, 'signature_prevue' => '2026-12-31', 'chance' => 0])->assertCreated();
    $liste = $this->getJson('/api/v1/crm/affaires')->json('data');
    expect($liste[0]['signature_prevue'])->toBe('2026-12-31')->and($liste[0]['chance'])->toBe(0)->and($liste[0]['entreprise_id'])->toBe($e);
});

test('5. fusion de fiches : l’affaire suit l’entreprise conservée', function () {
    $garde = affEntreprise($this->espaceA->id, '111111111', 'Société gardée');
    $absorbee = affEntreprise($this->espaceA->id, '444444444', 'Société absorbée');
    DB::table('companies')->where('id', $absorbee)->update(['siren' => null, 'foreign_id' => 'evt:zz-affaires-1']);
    $id = affAffaire($this->espaceA->id, $absorbee);

    $fusion = WorkspaceContext::run($this->espaceA->id, fn () => app(FusionFiches::class)
        ->fusionner($this->espaceA->id, $garde, $absorbee, Rapprochement::NOM_CP_SITE, FusionFiches::MODE_MANUEL, null, null, 'test'));

    expect($fusion)->toBeGreaterThan(0)
        ->and((int) DB::table('deals')->where('id', $id)->value('company_id'))->toBe($garde)
        ->and(collect(Affaires::liste($this->espaceA->id))->pluck('entreprise_id')->all())->toBe([$garde]);
});

test('6. aucune suppression : ni ->delete( ni DELETE FROM dans le code des affaires, et aucune route DELETE', function () {
    foreach (['app/Crm/Affaires/Affaires.php', 'app/Http/Controllers/Api/Crm/AffairesController.php'] as $f) {
        $src = (string) file_get_contents(base_path($f));
        expect($src)->not->toContain('->delete(')->not->toContain('DELETE FROM')->not->toMatch('/\bDELETE\b\s+FROM/i');
    }
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'crm/affaires'));
    expect($routes)->not->toBeEmpty();
    foreach ($routes as $r) {
        expect($r->methods())->not->toContain('DELETE');
    }
});

test('7. V4-19/22 : la liste donne le titre et le rendez-vous Calendly le plus récent (annulé signalé), sans fuite entre espaces', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $autre = affEntreprise($this->espaceB->id, '222222222', 'Société fictive B');
    affAffaire($this->espaceA->id, $e, ['titre' => 'Premier échange']);
    affAffaire($this->espaceA->id, $e);
    $act = fn (string $ws, int $ent, string $kind, string $quand, array $payload = []) => DB::table('activities')->insert([
        'workspace_id' => $ws, 'type' => $kind, 'kind' => $kind, 'occurred_at' => $quand,
        'subject_type' => 'company', 'subject_id' => $ent, 'title' => $kind, 'payload' => json_encode($payload), 'created_at' => now(),
    ]);
    $act($this->espaceA->id, $e, 'calendly_booked', '2026-12-10 09:00:00+00', ['subject_ref' => 'site:calendly_event:a', 'dateDebut' => '2026-12-20T14:00:00+01:00']);
    $act($this->espaceB->id, $autre, 'calendly_booked', '2026-12-25 09:00:00+00', ['subject_ref' => 'site:calendly_event:z']);
    $this->actingAs($moi);

    $liste = collect($this->getJson('/api/v1/crm/affaires')->json('data'));
    expect($liste->pluck('titre')->filter()->values()->all())->toBe(['Premier échange']);
    expect($liste->first()['rendez_vous'])->toBe(['date' => '2026-12-20', 'reserve_le' => '2026-12-10', 'annule' => false]);

    $act($this->espaceA->id, $e, 'calendly_canceled', '2026-12-11 09:00:00+00', ['subject_ref' => 'site:calendly_event:a']);
    expect($this->getJson('/api/v1/crm/affaires')->json('data.0.rendez_vous'))
        ->toBe(['date' => '2026-12-20', 'reserve_le' => '2026-12-10', 'annule' => true]);
});

test('8. V4-22 : sans date de début dans payload, la date n est pas présentée comme celle du rendez-vous', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    affAffaire($this->espaceA->id, $e);
    DB::table('activities')->insert([
        'workspace_id' => $this->espaceA->id, 'type' => 'calendly_booked', 'kind' => 'calendly_booked', 'occurred_at' => '2026-12-10 09:00:00+00',
        'subject_type' => 'company', 'subject_id' => $e, 'title' => 'x', 'payload' => '{}', 'created_at' => now(),
    ]);
    $this->actingAs($moi);

    expect($this->getJson('/api/v1/crm/affaires')->json('data.0.rendez_vous'))
        ->toBe(['date' => null, 'reserve_le' => '2026-12-10', 'annule' => false]);
});

test('8b. V4-22 : reserve_le est une date Europe/Paris (23h30 UTC = lendemain à Paris)', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    affAffaire($this->espaceA->id, $e);
    DB::table('activities')->insert([
        'workspace_id' => $this->espaceA->id, 'type' => 'calendly_booked', 'kind' => 'calendly_booked', 'occurred_at' => '2026-12-10 23:30:00+00',
        'subject_type' => 'company', 'subject_id' => $e, 'title' => 'x', 'payload' => '{}', 'created_at' => now(),
    ]);
    $this->actingAs($moi);

    expect($this->getJson('/api/v1/crm/affaires')->json('data.0.rendez_vous.reserve_le'))->toBe('2026-12-11');
});

test('9. V4-22 : report — A réservé puis annulé, B réservé : B n est pas annulé (appariement par subject_ref)', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    affAffaire($this->espaceA->id, $e);
    $act = fn (string $kind, string $quand, string $ref, ?string $debut = null) => DB::table('activities')->insert([
        'workspace_id' => $this->espaceA->id, 'type' => $kind, 'kind' => $kind, 'occurred_at' => $quand,
        'subject_type' => 'company', 'subject_id' => $e, 'title' => $kind,
        'payload' => json_encode(['subject_ref' => $ref] + ($debut ? ['dateDebut' => $debut] : [])), 'created_at' => now(),
    ]);
    $act('calendly_booked', '2026-12-01 09:00:00+00', 'site:calendly_event:a', '2026-12-10');
    $act('calendly_booked', '2026-12-02 09:00:00+00', 'site:calendly_event:b', '2026-12-17');
    // L'annulation de A arrive APRÈS la réservation de B : l'ordre des dates ne doit pas annuler B.
    $act('calendly_canceled', '2026-12-03 09:00:00+00', 'site:calendly_event:a');
    $this->actingAs($moi);

    expect($this->getJson('/api/v1/crm/affaires')->json('data.0.rendez_vous'))
        ->toBe(['date' => '2026-12-17', 'reserve_le' => '2026-12-02', 'annule' => false]);
});

test('10. modifier le montant, la date et la chance : seuls les champs envoyés changent, l’étape reste, le journal garde le geste', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $id = affAffaire($this->espaceA->id, $e, ['titre' => 'Devis fictif', 'value_eur' => 500, 'probability' => 20, 'etape' => 'devis']);
    $this->actingAs($moi);

    $this->putJson("/api/v1/crm/affaires/{$id}", ['montant' => 1250.5, 'chance' => 60, 'signature_prevue' => '2027-01-15'])
        ->assertOk()->assertJsonPath('montant', 1250.5)->assertJsonPath('chance', 60)->assertJsonPath('signature_prevue', '2027-01-15')
        ->assertJsonPath('etape', 'devis')->assertJsonPath('titre', 'Devis fictif');
    // Vider la date ne touche pas au montant.
    $this->putJson("/api/v1/crm/affaires/{$id}", ['signature_prevue' => null])
        ->assertOk()->assertJsonPath('signature_prevue', null)->assertJsonPath('montant', 1250.5);
    expect(DB::table('business_events')->where('action', 'affaire.modifiee')->where('resource_id', (string) $id)->count())->toBe(2);
});

test('11. modifier : 403 pour un lecteur, 404 hors de mon espace ou en corbeille, 422 hors bornes ; rien ne bouge', function () {
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $jetee = affEntreprise($this->espaceA->id, '333333333', 'Société en corbeille', true);
    $eB = affEntreprise($this->espaceB->id, '222222222', 'Société fictive B');
    $id = affAffaire($this->espaceA->id, $e, ['value_eur' => 500]);
    $idJetee = affAffaire($this->espaceA->id, $jetee, ['value_eur' => 500]);
    $idB = affAffaire($this->espaceB->id, $eB, ['value_eur' => 500]);

    $this->actingAs(affActeur($this->espaceA->id, 'viewer'));
    $this->putJson("/api/v1/crm/affaires/{$id}", ['montant' => 1])->assertForbidden();
    $this->actingAs(affActeur($this->espaceA->id, 'operator'));
    $this->putJson("/api/v1/crm/affaires/{$idB}", ['montant' => 1])->assertNotFound();
    $this->putJson("/api/v1/crm/affaires/{$idJetee}", ['montant' => 1])->assertNotFound();
    foreach ([['montant' => -1], ['chance' => 101], ['signature_prevue' => '15/01/2027'], []] as $refuse) {
        $this->putJson("/api/v1/crm/affaires/{$id}", $refuse)->assertUnprocessable();
    }
    expect(DB::table('deals')->where('value_eur', 500)->count())->toBe(3);
});

test('12. modifier avec une version périmée : 409, la saisie de l’autre personne reste', function () {
    $moi = affActeur($this->espaceA->id, 'operator');
    $e = affEntreprise($this->espaceA->id, '111111111', 'Société fictive A');
    $id = affAffaire($this->espaceA->id, $e, ['value_eur' => 500]);
    $this->actingAs($moi);
    $lue = $this->getJson('/api/v1/crm/affaires')->json('data.0.version');

    $this->putJson("/api/v1/crm/affaires/{$id}", ['montant' => 700], ['If-Match' => $lue])->assertOk();
    $this->putJson("/api/v1/crm/affaires/{$id}", ['montant' => 900], ['If-Match' => $lue])
        ->assertConflict()->assertJsonPath('error', 'version_conflict');
    // Changer d'étape ne périme pas la saisie d'un montant.
    $lue = $this->getJson('/api/v1/crm/affaires')->json('data.0.version');
    $this->patchJson("/api/v1/crm/affaires/{$id}", ['etape' => 'devis'])->assertOk();
    $this->putJson("/api/v1/crm/affaires/{$id}", ['chance' => 30], ['If-Match' => $lue])->assertOk();
    expect((float) DB::table('deals')->where('id', $id)->value('value_eur'))->toBe(700.0);
});

test('13. annuler un déplacement : refusé en 409 si l’étape a changé depuis, sinon revenu à sa place', function () {
    $id = affAffaire($this->espaceA->id, affEntreprise($this->espaceA->id, '111111111', 'Société fictive A'));
    $this->actingAs(affActeur($this->espaceA->id, 'operator'));
    $deplacer = fn (array $corps) => $this->patchJson("/api/v1/crm/affaires/{$id}", $corps);
    $deplacer(['etape' => 'contacte'])->assertOk();
    $deplacer(['etape' => 'devis'])->assertOk(); // quelqu'un d'autre, entre-temps

    $deplacer(['etape' => 'a_contacter', 'etape_attendue' => 'contacte'])->assertStatus(409)->assertJsonPath('error', 'etape_changee');
    expect(DB::table('deals')->where('id', $id)->value('etape'))->toBe('devis')
        ->and(DB::table('activities')->where('kind', 'stage_changed')->count())->toBe(2);
    $deplacer(['etape' => 'contacte', 'etape_attendue' => 'devis'])->assertOk()->assertJsonPath('etape', 'contacte');
    $deplacer(['etape' => 'devis', 'etape_attendue' => 'nawak'])->assertUnprocessable();
});

test('la liste dit le nombre le plus grand qu elle peut rendre', function () {
    $this->actingAs(affActeur($this->espaceA->id, 'operator'));

    $this->getJson('/api/v1/crm/affaires')->assertOk()->assertJsonPath('limite', Affaires::LIMITE);
});

it('14. gagnee_le : jour (à Paris) du dernier passage à « gagné », null tant que l’affaire n’est pas gagnée', function (string $mode) {
    $ws = $this->espaceA->id;
    $ent = affEntreprise($ws, '100000001', 'Exemple gagnée');
    $sansDate = affAffaire($ws, $ent);
    $regagnee = affAffaire($ws, $ent);
    $rouverte = affAffaire($ws, $ent);
    $user = affActeur($ws, 'owner')->id;
    $aller = fn (int $id, string $etape, string $quand) => Affaires::deplacer($ws, $user, $id, $etape, null, CarbonImmutable::parse($quand, 'UTC'));

    // 23 h 30 UTC : déjà le lendemain à Paris.
    $aller($sansDate, 'gagne', '2026-12-09 23:30:00');
    $aller($regagnee, 'gagne', '2026-09-15 10:00:00');
    $aller($regagnee, 'devis', '2026-10-02 10:00:00');
    $aller($regagnee, 'gagne', '2026-11-03 10:00:00');
    $aller($rouverte, 'gagne', '2026-11-03 10:00:00');
    $retour = $aller($rouverte, 'devis', '2026-11-04 10:00:00');

    $liste = collect(affSous($mode, $ws, fn () => Affaires::liste($ws)))->pluck('gagnee_le', 'id')->all();
    expect($liste)->toEqual([(string) $sansDate => '2026-12-10', (string) $regagnee => '2026-11-03', (string) $rouverte => null])
        ->and($retour['gagnee_le'])->toBeNull();
})->with(['app', 'proprio']);

it('15. gagnee_le : le journal est lu en une fois, pas affaire par affaire', function () {
    $ws = $this->espaceA->id;
    $ent = affEntreprise($ws, '100000001', 'Exemple gagnée');
    $user = affActeur($ws, 'owner')->id;
    $gagner = fn () => Affaires::deplacer($ws, $user, affAffaire($ws, $ent), 'gagne', null, CarbonImmutable::now());
    $requetes = function () use ($ws): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Affaires::liste($ws);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $gagner();
    $uneSeule = $requetes();
    $gagner();
    $gagner();
    expect($requetes())->toBe($uneSeule);
});

it('16. gagnee_le : une affaire gagnée sans passage au journal garde sa date de signature prévue', function (string $mode) {
    $ws = $this->espaceA->id;
    $ent = affEntreprise($ws, '100000001', 'Exemple gagnée');
    $user = affActeur($ws, 'owner')->id;
    $cree = fn (string $etape): int => affAffaire($ws, $ent, ['etape' => $etape, 'expected_close' => '2026-10-20 12:00:00+00']);
    $ancienne = $cree('gagne');
    $journalisee = $cree('devis');
    $ouverte = $cree('devis');
    Affaires::deplacer($ws, $user, $journalisee, 'gagne', null, CarbonImmutable::parse('2026-11-03 10:00:00', 'UTC'));

    expect(collect(affSous($mode, $ws, fn () => Affaires::liste($ws)))->pluck('gagnee_le', 'id')->all())
        ->toEqual([(string) $ancienne => '2026-10-20', (string) $journalisee => '2026-11-03', (string) $ouverte => null]);
})->with(['app', 'proprio']);
