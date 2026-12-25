<?php

use App\Models\EmailAudience;
use App\Models\User;
use App\Support\AuditLogger;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * Ce que le serveur dit d'un segment sans date : un calcul en cours, sinon la dernière mise à jour connue du journal, sinon
 * rien. Au-delà de 5 000 fiches, `refreshed_at` est vidé AVANT le calcul : ce vide ne veut pas dire « jamais ». Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = F::espace('zz-suivi-calcul');
    $this->seed(PermissionsAndRolesSeeder::class);
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'suivi@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('operator');
    $this->actingAs($u);

    F::fiche($this->ws, 'ZZ un', ['sector_main' => 'industrie']);
    F::fiche($this->ws, 'ZZ deux', ['sector_main' => 'industrie']);
    config(['crm.audiences.seuil_lot' => 1, 'crm.audiences.taille_lot' => 1]);
});

function segmentSuivi(string $ws): EmailAudience
{
    return EmailAudience::create([
        'workspace_id' => $ws, 'name' => 'ZZ grand', 'is_active' => true, 'auto_refresh' => true,
        'criteria' => ['all' => [['field' => 'sector_main', 'op' => 'eq', 'value' => 'industrie']]],
    ]);
}

/** Une mise à jour finie, telle que le journal la garde. */
function journalSuivi(EmailAudience $s, int $heures, string $action = 'audience.refreshed'): void
{
    test()->travel(-$heures)->hours();
    AuditLogger::log($action, ['workspace_id' => $s->workspace_id, 'resource_type' => 'audience', 'resource_id' => (string) $s->id]);
    test()->travelBack();
}

/** @return array<string, mixed> la même réponse dans la liste et sur la fiche */
function suiviLu(EmailAudience $s): array
{
    $cles = array_flip(['refreshed_at', 'calcul_en_cours_depuis', 'derniere_mise_a_jour_connue']);
    $fiche = array_intersect_key(test()->getJson("/api/v1/audiences/{$s->id}")->assertOk()->json('data'), $cles);
    $liste = collect(test()->getJson('/api/v1/audiences')->assertOk()->json('data'))->firstWhere('id', $s->id);
    expect($fiche)->toHaveCount(3)->and(array_intersect_key($liste, $cles))->toEqual($fiche);

    return $fiche;
}

function ilYaHeures(?string $iso): ?int
{
    return $iso === null ? null : (int) round(now()->diffInMinutes($iso, true) / 60);
}

test('grand segment, clic sur « Actualiser » : calcul en cours, et la date d\'avant reste connue', function () {
    $s = segmentSuivi($this->ws);
    journalSuivi($s, 60);
    journalSuivi($s, 5);
    // Une vraie file dont personne ne prend les tâches : le lot est créé, rien n'est calculé.
    config(['queue.connections.zz_arretee' => ['driver' => 'null'], 'queue.default' => 'zz_arretee']);

    $reponse = $this->postJson("/api/v1/audiences/{$s->id}/refresh")->assertOk()->json('data');
    $lu = suiviLu($s);

    expect($reponse['refreshed_at'])->toBeNull()
        ->and(ilYaHeures($reponse['calcul_en_cours_depuis']))->toBe(0)
        ->and(ilYaHeures($lu['calcul_en_cours_depuis']))->toBe(0)
        ->and(ilYaHeures($lu['derniere_mise_a_jour_connue']))->toBe(5);
});

test('calcul coupé (lot abandonné, ou coupure avant le lot) : plus « en cours », la date vient du journal', function (bool $avecLot) {
    $s = segmentSuivi($this->ws);
    journalSuivi($s, 30);
    if ($avecLot) {
        DB::table('job_batches')->insert([
            'id' => (string) Str::uuid(), 'name' => 'audience-refresh-' . $s->id, 'total_jobs' => 2, 'pending_jobs' => 1,
            'failed_jobs' => 0, 'failed_job_ids' => '[]', 'created_at' => now()->subHours(21)->getTimestamp(),
        ]);
    }

    $lu = suiviLu($s);

    expect($lu['calcul_en_cours_depuis'])->toBeNull()->and(ilYaHeures($lu['derniere_mise_a_jour_connue']))->toBe(30);
})->with(['lot abandonné' => [true], 'sans lot' => [false]]);

test('rien au journal : la date reste inconnue ; ni un échec ni un autre segment n\'en tiennent lieu', function () {
    $s = segmentSuivi($this->ws);
    journalSuivi(segmentSuivi($this->ws), 5);
    journalSuivi($s, 5, 'audience.refresh.failed');

    expect(suiviLu($s))->toEqual(['refreshed_at' => null, 'calcul_en_cours_depuis' => null, 'derniere_mise_a_jour_connue' => null]);
});

test('calcul fini : la date est celle du segment', function () {
    $s = segmentSuivi($this->ws);
    $this->postJson("/api/v1/audiences/{$s->id}/refresh")->assertOk();

    $lu = suiviLu($s);

    expect($lu['calcul_en_cours_depuis'])->toBeNull()
        ->and($lu['refreshed_at'])->not->toBeNull()
        ->and($lu['derniere_mise_a_jour_connue'])->toBe($lu['refreshed_at']);
});
