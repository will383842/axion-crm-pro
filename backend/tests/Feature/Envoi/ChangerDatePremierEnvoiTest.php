<?php

use App\Envoi\Sequence\JoursOuvres;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConfirmationForteAccordee;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/*
 * N9 — « Changer la date » annonce le premier envoi POSSIBLE (jours ouvrés français et fenêtre de la séquence), calculé par le serveur.
 * La règle d'envoi ne change pas : la date demandée est enregistrée telle quelle. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    ConfirmationForteAccordee::poser($this->app);
    $this->seed(PermissionsAndRolesSeeder::class);
});

test('N9 : un dimanche à 3 h est enregistré tel quel et le premier envoi possible est le jour ouvré suivant, à l\'ouverture', function () {
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'n9-' . Str::random(8), 'name' => 'Espace N9', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'owner-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole('owner');

    $id = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => 'Campagne fictive', 'cible' => json_encode(['type' => 'liste', 'reference' => 'liste-fictive', 'libelle' => 'Liste fictive']),
        'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'le fondateur']);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $statut) {
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => $statut, 'version' => ++$v]);
    }
    $sequence = LienCampagneSequence::poser(DB::connection(), $ws, $id, $v, 2)['sequence'];
    $debut = (int) DB::table('envoi_sequences')->where('id', $sequence)->value('fenetre_debut');

    $dimanche = (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->modify('next sunday')->modify('+7 days')->setTime(3, 0);
    $r = $this->actingAs($u)->postJson("/api/v1/envoi/campagnes/{$id}/date", ['le' => $dimanche->format('c')])->assertOk();

    $attendu = JoursOuvres::auPlusTot($dimanche)->setTime($debut, 0);
    expect(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $r->json()))->toBe([])
        ->and((new DateTimeImmutable($r->json('prochain_envoi_le')))->getTimestamp())->toBe($dimanche->getTimestamp())
        ->and($r->json('premier_envoi_possible_le'))->not->toBeNull()
        ->and((new DateTimeImmutable((string) $r->json('premier_envoi_possible_le')))->getTimestamp())->toBe($attendu->getTimestamp());
});
