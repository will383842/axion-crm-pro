<?php

/**
 * Lot 3 F7 — fiche (`GET /api/v1/crm/persons/{personKey}/timeline`) : état de prospection, canaux, envois,
 * mise à l'écart et effacement. Données fictives (example.test).
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\SiteGdprService;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function f7Acteur(string $ws, string $role = 'operator'): User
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

/** @return array<string, mixed> */
function f7Fiche(object $t, string $cle): array
{
    return $t->getJson("/api/v1/crm/persons/{$cle}/timeline")->assertOk()->json('fiche') ?? [];
}

function f7Inscription(string $ws, int $contact, int $entreprise, string $statut = 'active', ?string $message = null): void
{
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'Sequence ZZ']);
    $id = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert([
        'id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => ListeSuppression::empreinte(Str::random(12) . '@societe-a.example.test'), 'statut' => $statut,
        'prochaine_echeance' => now(), 'version_figee' => json_encode(['etapes' => [1]]), 'inscrite_le' => '2026-03-01 08:00:00+00',
        'motif_arret' => $statut === 'arretee' ? 'zz' : null, 'arretee_le' => $statut === 'arretee' ? '2026-03-02 08:00:00+00' : null,
    ]);
    if ($message !== null) {
        DB::table('envoi_messages')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $ws, 'inscription_id' => $id, 'etape' => 1, 'message_id' => '<' . Str::uuid() . '@example.test>', 'statut' => $message,
            'cree_le' => '2026-03-01 08:00:00+00', 'maj_le' => '2026-03-01 09:00:00+00',
        ]);
    }
}

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-f7-a');
    $this->cle = hash('sha256', 'zz-f7-' . Str::random(8));
    $this->entreprise = F::fiche($this->ws, 'ZZ Entreprise A');
    $this->contact = F::contact($this->ws, $this->entreprise, 'Zoe', 'Martin', ['person_key' => $this->cle, 'email' => 'zoe@societe-a.example.test']);
    $this->actingAs(f7Acteur($this->ws));
});

test('un contact sans histoire est « a_contacter » et la fiche porte les clés du contrat', function () {
    $f = f7Fiche($this, $this->cle);
    expect($f['etat_prospection'])->toBe('a_contacter')
        ->and($f['ecart'])->toBeNull()
        ->and($f['efface'])->toBeFalse()
        ->and(array_column($f['canaux'], 'canal'))->toBe(['email', 'appel', 'sms', 'lettre', 'reseau'])
        ->and($f['envois'])->toBe([]);
});

test('une inscription active → en_file ; un message envoyé → contacte ; envois réels, 5 au plus', function () {
    f7Inscription($this->ws, $this->contact, $this->entreprise);
    expect(f7Fiche($this, $this->cle)['etat_prospection'])->toBe('en_file');
    f7Inscription($this->ws, $this->contact, $this->entreprise, 'arretee', 'envoye');
    $f = f7Fiche($this, $this->cle);
    expect($f['etat_prospection'])->toBe('contacte')->and($f['envois'])->not->toBe([]);
    foreach (range(1, 7) as $_) {
        f7Inscription($this->ws, $this->contact, $this->entreprise);
    }
    expect(count(f7Fiche($this, $this->cle)['envois']))->toBeLessThanOrEqual(5);
});

test('entreprise client → cliente ; jamais de clé montant / value_eur', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['lifecycle_stage' => 'client']);
    $r = $this->getJson("/api/v1/crm/persons/{$this->cle}/timeline")->assertOk();
    expect($r->json('fiche.etat_prospection'))->toBe('cliente')
        ->and($r->getContent())->not->toContain('montant')->not->toContain('value_eur');
});

test('contact mis à l\'écart par MiseAEcart::contacts() → fiche RENDUE avec ecart {le, motif}, droit d\'écrire fermé', function () {
    DB::transaction(fn () => WorkspaceContext::run($this->ws, fn () => MiseAEcart::contacts([$this->contact], 'opposition_telephone')));
    $f = f7Fiche($this, $this->cle);
    expect($f)->not->toBe([])
        ->and($f['ecart']['motif'])->toBe('opposition_telephone')
        ->and($f['ecart']['le'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($f['efface'])->toBeFalse()
        ->and($f['etat_prospection'])->toBe('ecarte')
        ->and($f['droit_ecrire']['verdict'])->toBe('non')
        ->and($f['last_name'])->toBe('Martin');
});

test('motif demande_effacement → efface = true, identité masquée, état efface (l\'effacement l\'emporte)', function () {
    DB::transaction(fn () => WorkspaceContext::run($this->ws, fn () => MiseAEcart::contacts([$this->contact], 'demande_effacement')));
    $r = $this->getJson("/api/v1/crm/persons/{$this->cle}/timeline")->assertOk();
    $f = $r->json('fiche');
    expect($f['efface'])->toBeTrue()
        ->and($f['etat_prospection'])->toBe('efface')
        ->and($f['last_name'])->toBe('Personne effacée')
        ->and($f['first_name'])->toBe('')
        ->and($f['email'])->toBe('')
        ->and($f['canaux'])->toBe([])
        ->and($r->getContent())->not->toContain('zoe@societe-a.example.test');
});

test('MOTIF_EFFACEMENT est égal à la constante du service RGPD du site', function () {
    $site = (new ReflectionClassConstant(SiteGdprService::class, 'MOTIF'))->getValue();
    expect(MiseAEcart::MOTIF_EFFACEMENT)->toBe($site)->and($site)->toBe('demande_effacement');
});

test('opposition sur tous les canaux (e-mail, lettre, réseau, téléphone) → ecarte', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    DB::table('contacts')->where('id', $this->contact)->update(['phone' => '+33100000042']);
    $mail = 'zoe@societe-a.example.test';
    // Un STOP, pas un art. 21 : depuis F5, l'art. 21 ferme tous les canaux d'un coup et le téléphone ne serait plus testé.
    foreach (['business', 'lettre', 'reseau'] as $scope) {
        DB::table('opt_out')->insert(['email' => $mail, 'email_hash' => ListeSuppression::empreinte($mail), 'scope' => $scope, 'source' => 'test', 'reason' => 'stop', 'created_at' => now()]);
    }
    expect(f7Fiche($this, $this->cle)['etat_prospection'])->not->toBe('ecarte');
    app(OppositionParCanal::class)->inscrireTelephone($this->ws, '+33100000042', 'test', 'zz');
    expect(f7Fiche($this, $this->cle)['etat_prospection'])->toBe('ecarte');
});
