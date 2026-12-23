<?php

/*
 * ENV-L5B — porte des liens et forçage tracé. Données fictives (example.test). Aucun envoi.
 */

use App\Envoi\Liens\GardeLiens;
use App\Envoi\Message\MessageRefuse;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\ConfirmationForteAccordee;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const FL_DOMAINE = 'envoi.example.test';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'fl-' . Str::random(8), 'name' => 'Espace L5B', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
    $this->user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'fl-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
        'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $this->user->assignRole('owner');
    WorkspaceContext::set($this->ws);
    $this->campagne = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert([
        'id' => $this->campagne, 'workspace_id' => $this->ws, 'nom' => 'Campagne test', 'cible' => json_encode(['type' => 'liste', 'reference' => 'r', 'libelle' => 'l']),
        'nb_etapes' => 1, 'cree_par' => 'test',
    ]);
    foreach (['a_valider' => 2, 'programmee' => 3] as $statut => $version) {
        DB::table('envoi_campagnes')->where('id', $this->campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $this->sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $this->sequence, 'workspace_id' => $this->ws, 'nom' => 'S', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $this->campagne]);
    config(['envoi.liens.mode' => 'bloquer', 'envoi.operateurs_plateforme' => [(string) $this->user->id]]);
});

function flForcer($t, array $corps = [])
{
    ConfirmationForteAccordee::poser(app());

    return $t->actingAs($t->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/envoi/campagnes/{$t->campagne}/forcer-liens",
        $corps + ['motif' => 'Lien voulu par le responsable', 'hotes' => [FL_DOMAINE]],
        ['Origin' => 'http://localhost'],
    );
}

/** Rend les motifs de refus (vide = le message passe). */
function flPorte($t, string $corps = 'https://envoi.example.test/offre', array $variables = []): array
{
    $ins = (object) ['id' => (string) Str::uuid(), 'sequence_id' => $t->sequence, 'entreprise_id' => 0, 'empreinte_adresse' => hash('sha256', 'x@cible.example.test')];
    try {
        (new GardeLiens)->exiger($t->ws, $ins, 1, "Subject: s\r\n\r\n{$corps}", FL_DOMAINE, $variables);
    } catch (MessageRefuse $e) {
        return $e->motifs;
    }

    return [];
}

test('ENV-L5B porte : bloque le lien du premier mail à froid ; « avertir » laisse passer', function () {
    expect(flPorte($this))->not->toBe([])->and(flPorte($this, 'Bonjour'))->toBe([]);
    config(['envoi.liens.mode' => 'avertir']);
    expect(flPorte($this))->toBe([]);
});

test('ENV-L5B forçage : tracé, lié aux hôtes et au contenu, revérifié à chaque message', function () {
    flForcer($this)->assertCreated()->assertJsonPath('hotes', [FL_DOMAINE]);
    $trace = DB::table('envoi_liens_forcages')->first();
    expect((string) $trace->force_par)->toBe((string) $this->user->id)->and(flPorte($this))->toBe([])
        ->and(flPorte($this, 'https://autre.example.test'))->not->toBe([])
        ->and(flPorte($this, 'https://envoi.example.test https://bit.ly/x'))->not->toBe([]);

    config(['envoi.operateurs_plateforme' => []]);   // opérateur retiré : le forçage ne vaut plus
    expect(flPorte($this))->not->toBe([]);
    config(['envoi.operateurs_plateforme' => [(string) $this->user->id]]);
    DB::table('envoi_campagnes')->where('id', $this->campagne)->update(['saisie' => json_encode(['objet' => 'réécrit']), 'version' => 4]);
    expect(flPorte($this))->not->toBe([]);
});

test('ENV-L5B forçage : ajout seul, retour de migration refusé tant qu\'une trace existe', function () {
    flForcer($this)->assertCreated();
    $migration = require database_path('migrations/2026_12_22_000770_envoi_liens_forcages.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('envoi_liens_forcages')->delete()))->toThrow(QueryException::class)
        ->and(DB::table('envoi_liens_forcages')->count())->toBe(1);
});

test('ENV-L5B forçage refusé : non opérateur (même propriétaire), jeton d\'API, saisie invalide, sans code', function () {
    config(['envoi.operateurs_plateforme' => []]);
    flForcer($this)->assertForbidden()->assertJsonPath('error', 'operateur_requis');
    config(['envoi.operateurs_plateforme' => [(string) $this->user->id]]);
    flForcer($this, ['motif' => 'court'])->assertStatus(422);
    flForcer($this, ['hotes' => ['https://x.example.test']])->assertStatus(422);

    $jeton = $this->user->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($jeton)->postJson("/api/v1/envoi/campagnes/{$this->campagne}/forcer-liens", ['motif' => 'Lien voulu par le responsable', 'hotes' => [FL_DOMAINE]])
        ->assertForbidden();
    expect(DB::table('envoi_liens_forcages')->count())->toBe(0);
});

test('ENV-L5B forçage sans code de confirmation : 403 et rien d\'écrit', function () {
    $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/envoi/campagnes/{$this->campagne}/forcer-liens",
        ['motif' => 'Lien voulu par le responsable', 'hotes' => [FL_DOMAINE]],
        ['Origin' => 'http://localhost'],
    )->assertForbidden()->assertJsonPath('error', 'confirmation_requise');
    expect(DB::table('envoi_liens_forcages')->count())->toBe(0);
});
