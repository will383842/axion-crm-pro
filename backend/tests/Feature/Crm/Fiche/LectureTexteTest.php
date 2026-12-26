<?php

/**
 * Lot 3 F4 — lecture d'un texte depuis la fiche, journalisée et fermée en cas d'échec du journal.
 * Données fictives (example.test).
 */

use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function f4Acteur(string $ws, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now()]);

    return $u;
}

function f4Reponse(string $ws, int $contact, array $plus = []): int
{
    $evenement = DB::table('envoi_evenements')->insertGetId([
        'workspace_id' => $ws, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine', 'statut' => 'a_rattacher',
        'empreinte_expediteur' => ListeSuppression::empreinte('zoe@societe-a.example.test'), 'recu_le' => now(),
    ]);
    $id = (int) DB::table('envoi_reponses')->insertGetId(array_merge([
        'workspace_id' => $ws, 'evenement_id' => $evenement, 'objet_chiffre' => Crypt::encryptString('Objet secret'),
        'extrait_chiffre' => Crypt::encryptString('Texte secret'), 'expediteur_chiffre' => Crypt::encryptString('zoe@societe-a.example.test'),
        'empreinte_expediteur' => ListeSuppression::empreinte('zoe@societe-a.example.test'),
        'recue_le' => '2026-05-05 10:00:00+00', 'conserver_jusqu_au' => now()->addYear()->toDateString(),
    ], $plus));
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws, 'reponse_id' => $id, 'geste' => 'fiche', 'classement' => 'interesse', 'auteur' => 'classificateur', 'confiance' => 90, 'contact_id' => $contact]);

    return $id;
}

function f4Activite(string $ws, string $cle, string $kind, string $texte = 'Compte rendu secret'): int
{
    return (int) DB::table('activities')->insertGetId([
        'workspace_id' => $ws, 'person_key' => $cle, 'type' => $kind, 'kind' => $kind, 'occurred_at' => '2026-05-05 10:00:00+00', 'payload' => '{}', 'content' => $texte,
    ]);
}

function f4Lire(object $t, string $cle, string $chemin): TestResponse
{
    return $t->getJson("/api/v1/crm/persons/{$cle}/textes/{$chemin}");
}

function f4Lignes(): int
{
    return DB::table('audit_logs')->where('event_type', 'fiche.texte_lu')->count();
}

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-f4-a');
    $this->autre = F::espace('zz-f4-b');
    $this->cle = hash('sha256', 'zz-f4-' . Str::random(8));
    $this->entreprise = F::fiche($this->ws, 'ZZ Entreprise A');
    $this->contact = F::contact($this->ws, $this->entreprise, 'Zoe', 'Martin', ['person_key' => $this->cle]);
    $this->actingAs(f4Acteur($this->ws, 'admin'));
});

test('reponse : un opérateur sans users.manage → 403 et aucune ligne de journal', function () {
    $id = f4Reponse($this->ws, $this->contact);
    $operateur = f4Acteur($this->ws, 'operator');
    setPermissionsTeamId($this->ws);
    // Le 403 doit venir de users.manage seul : l'opérateur a bien contacts.view_pii.
    expect($operateur->can('contacts.view_pii'))->toBeTrue()->and($operateur->can('users.manage'))->toBeFalse();
    $this->actingAs($operateur);
    f4Lire($this, $this->cle, "reponse/{$id}")->assertForbidden();
    expect(f4Lignes())->toBe(0);
});

test('appel et note : sans contacts.view_pii → 403 ; avec → texte et exactement une ligne sans le texte', function () {
    $appel = f4Activite($this->ws, $this->cle, 'call');
    $note = f4Activite($this->ws, $this->cle, 'note', 'Note interne secrète');
    $this->actingAs(f4Acteur($this->ws, 'viewer'));
    f4Lire($this, $this->cle, "appel/{$appel}")->assertForbidden();
    expect(f4Lignes())->toBe(0);

    $this->actingAs(f4Acteur($this->ws, 'operator'));
    f4Lire($this, $this->cle, "appel/{$appel}")->assertOk()->assertJsonPath('texte', 'Compte rendu secret');
    expect(f4Lignes())->toBe(1);
    f4Lire($this, $this->cle, "note/{$note}")->assertOk()->assertJsonPath('texte', 'Note interne secrète');
    expect(f4Lignes())->toBe(2)
        ->and(json_encode(DB::table('audit_logs')->where('event_type', 'fiche.texte_lu')->get()))->not->toContain('secr');
});

test('reponse lue par un admin : objet et texte déchiffrés, une ligne de journal sans texte', function () {
    $id = f4Reponse($this->ws, $this->contact);
    f4Lire($this, $this->cle, "reponse/{$id}")->assertOk()->assertJsonPath('objet', 'Objet secret')->assertJsonPath('texte', 'Texte secret')->assertJsonPath('le', '2026-05-05T10:00:00Z');
    expect(f4Lignes())->toBe(1)->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('Texte secret');
});

test('journal en échec (exception) → 503 et aucun texte, pour réponse, appel et note', function (string $genre) {
    $id = $genre === 'reponse' ? f4Reponse($this->ws, $this->contact) : f4Activite($this->ws, $this->cle, $genre === 'appel' ? 'call' : 'note');
    $this->mock(AuditHashChain::class, fn ($m) => $m->shouldReceive('record')->andThrow(new RuntimeException('journal indisponible')));
    $r = f4Lire($this, $this->cle, "{$genre}/{$id}");
    $r->assertStatus(503);
    expect($r->getContent())->not->toContain('Compte rendu secret')->not->toContain('Texte secret')->not->toContain('Objet secret');
})->with(['reponse', 'appel', 'note']);

test('la ligne de journal dit qui, dans quel espace et quel texte (chemin), jamais le texte', function () {
    $acteur = f4Acteur($this->ws, 'admin');
    $this->actingAs($acteur);
    $id = f4Activite($this->ws, $this->cle, 'call');
    f4Lire($this, $this->cle, "appel/{$id}")->assertOk();
    $ligne = DB::table('audit_logs')->where('event_type', 'fiche.texte_lu')->first();
    expect($ligne)->not->toBeNull()
        ->and((string) $ligne->user_id)->toBe((string) $acteur->id)
        ->and((string) $ligne->workspace_id)->toBe($this->ws)
        ->and((string) $ligne->path)->toBe("persons/{$this->cle}/textes/appel/{$id}")
        ->and(json_encode($ligne))->not->toContain('Compte rendu secret');
});

test('id d\'un autre contact ou d\'un autre espace → 404', function () {
    $autreCle = hash('sha256', 'zz-f4-autre');
    $appel = f4Activite($this->ws, $autreCle, 'call');
    $etranger = f4Activite($this->autre, $this->cle, 'call');
    f4Lire($this, $this->cle, "appel/{$appel}")->assertNotFound();
    f4Lire($this, $this->cle, "appel/{$etranger}")->assertNotFound();
    $autreContact = F::contact($this->ws, $this->entreprise, 'Luc', 'Durand', ['person_key' => $autreCle]);
    f4Lire($this, $this->cle, 'reponse/' . f4Reponse($this->ws, $autreContact))->assertNotFound();
    expect(f4Lignes())->toBe(0);
});

test('personne effacée → 410 pour SON texte ; un id étranger reste 404 (on n\'apprend pas qu\'une personne est effacée)', function () {
    $id = f4Activite($this->ws, $this->cle, 'note');
    $etranger = f4Activite($this->ws, hash('sha256', 'zz-f4-autre-personne'), 'note');
    DB::table('contacts')->where('id', $this->contact)->update(['deleted_at' => now(), 'metadata' => json_encode(['mis_a_l_ecart_le' => now()->toIso8601String(), 'motif' => 'demande_effacement'])]);
    f4Lire($this, $this->cle, "note/{$id}")->assertStatus(410);
    f4Lire($this, $this->cle, "note/{$etranger}")->assertNotFound();
    f4Lire($this, $this->cle, 'note/999999999')->assertNotFound();
    expect(f4Lignes())->toBe(0);
});

test('effacée dans la seule table des personnes → 410, opposée auparavant ou non ; seulement opposée → lecture permise', function (?string $motif, int $statut) {
    $id = f4Activite($this->ws, $this->cle, 'note');
    DB::table('personnes')->insert(['workspace_id' => $this->ws, 'person_key' => $this->cle, 'email' => 'zz-f4@exemple.test', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => now(), 'opposition_motif' => $motif]);
    f4Lire($this, $this->cle, "note/{$id}")->assertStatus($statut);
})->with(['effacée' => ['demande_effacement', 410], 'opposée puis effacée' => ['opposition_puis_effacement', 410], 'opposée' => ['opposition', 200], 'opposée sans motif' => [null, 200]]);

test('conservation dépassée ou texte purgé → 410 texte_non_conserve', function () {
    $vieux = f4Reponse($this->ws, $this->contact, ['conserver_jusqu_au' => now()->subDay()->toDateString()]);
    f4Lire($this, $this->cle, "reponse/{$vieux}")->assertStatus(410)->assertJsonPath('raison', 'texte_non_conserve');
    $vide = f4Activite($this->ws, $this->cle, 'note', '');
    f4Lire($this, $this->cle, "note/{$vide}")->assertStatus(410)->assertJsonPath('raison', 'texte_non_conserve');
    expect(f4Lignes())->toBe(0);
});

test('contact mis à l\'écart → lecture permise et journalisée (Q3)', function () {
    $id = f4Activite($this->ws, $this->cle, 'call');
    DB::table('contacts')->where('id', $this->contact)->update(['deleted_at' => now(), 'metadata' => json_encode(['mis_a_l_ecart_le' => now()->toIso8601String(), 'motif' => 'opposition'])]);
    f4Lire($this, $this->cle, "appel/{$id}")->assertOk();
    expect(f4Lignes())->toBe(1);
});

test('31e lecture dans la minute → 429', function () {
    $id = f4Activite($this->ws, $this->cle, 'call');
    foreach (range(1, 30) as $i) {
        f4Lire($this, $this->cle, "appel/{$id}")->assertOk();
    }
    f4Lire($this, $this->cle, "appel/{$id}")->assertStatus(429);
});

test('les refus 403 ne consomment pas le quota : 40 refus sur « reponse », puis 30 lectures permises, la 31e → 429', function () {
    $id = f4Activite($this->ws, $this->cle, 'call');
    $rep = f4Reponse($this->ws, $this->contact);
    $this->actingAs(f4Acteur($this->ws, 'operator'));   // contacts.view_pii oui, users.manage non
    foreach (range(1, 40) as $i) {
        f4Lire($this, $this->cle, "reponse/{$rep}")->assertForbidden();
    }
    foreach (range(1, 30) as $i) {
        f4Lire($this, $this->cle, "appel/{$id}")->assertOk();
    }
    f4Lire($this, $this->cle, "appel/{$id}")->assertStatus(429);
});
