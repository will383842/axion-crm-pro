<?php

/**
 * Lot 3 F3 — chronologie unifiée paginée (`GET /api/v1/crm/persons/{personKey}/chronologie`).
 * Données fictives (example.test). Jamais de texte (compte rendu, note, objet, extrait) dans la sortie.
 */

use App\Crm\Taxonomy;
use App\Models\User;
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

function f3cActeur(string $ws, ?string $role = 'operator', bool $vivier = false): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    if ($role !== null) {
        $u->assignRole($role);
    }
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role ?? 'viewer', 'invited_at' => now(), 'joined_at' => now()]);
    if ($vivier) {
        DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => f3cVivier(), 'role_slug' => 'operator', 'invited_at' => now(), 'joined_at' => now()]);
    }

    return $u;
}

function f3cVivier(): string
{
    return (string) DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id');
}

/** @param  array<string, mixed>  $plus */
function f3cActivite(string $ws, string $cle, string $kind, string $quand, array $plus = []): int
{
    return (int) DB::table('activities')->insertGetId(array_merge([
        'workspace_id' => $ws, 'person_key' => $cle, 'type' => $kind, 'kind' => $kind, 'occurred_at' => $quand, 'payload' => '{}',
        'content' => $kind === 'call' || $kind === 'note' ? 'Secret joignable au 0612345678 ou zoe@example.test' : null,
    ], $plus));
}

function f3cInscription(string $ws, int $contact, int $entreprise, string $statut = 'active'): string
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

    return $id;
}

function f3cGet(object $t, string $cle, string $query = ''): TestResponse
{
    return $t->getJson("/api/v1/crm/persons/{$cle}/chronologie" . $query);
}

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-f3c-a');
    $this->autre = F::espace('zz-f3c-b');
    $this->cle = hash('sha256', 'zz-f3c-' . Str::random(8));
    $this->entreprise = F::fiche($this->ws, 'ZZ Entreprise A');
    $this->contact = F::contact($this->ws, $this->entreprise, 'Zoe', 'Martin', ['person_key' => $this->cle]);
    $this->actingAs(f3cActeur($this->ws));
});

test('tri par instant à travers les genres, dont le 25/10 à 02:30 (D29-008)', function () {
    f3cActivite($this->ws, $this->cle, 'call', '2026-10-25 02:30:00+02');   // 00:30 Z
    f3cActivite($this->ws, $this->cle, 'note', '2026-10-25 02:30:00+01');   // 01:30 Z
    f3cActivite($this->ws, $this->cle, 'stage_changed', '2026-10-26 09:00:00+01', ['title' => 'nouveau → qualifie']);
    f3cInscription($this->ws, $this->contact, $this->entreprise, 'arretee');
    $r = f3cGet($this, $this->cle)->assertOk()->json();
    expect(array_column($r['data'], 'genre'))->toBe(['etat', 'note', 'appel', 'envoi'])
        ->and($r['suivant'])->toBeNull()
        ->and($r['data'][1]['le'])->toBe('2026-10-25T01:30:00Z');
});

test('curseur stable à égalité d\'instant : aucune ligne perdue ni doublée', function () {
    $ids = [];
    foreach (range(1, 5) as $i) {
        $ids[] = f3cActivite($this->ws, $this->cle, $i % 2 === 0 ? 'call' : 'note', '2026-05-05 10:00:00+00');
    }
    $vus = [];
    $query = '?par_page=2';
    for ($tour = 0; $tour < 5; $tour++) {
        $r = f3cGet($this, $this->cle, $query)->assertOk()->json();
        array_push($vus, ...array_column($r['data'], 'id'));
        if ($r['suivant'] === null) {
            break;
        }
        $query = '?par_page=2&avant=' . urlencode($r['suivant']);
    }
    expect($vus)->toHaveCount(5)->and(array_unique($vus))->toHaveCount(5);
});

test('par_page > 100 ou curseur illisible → 422 ; clé de personne invalide → 404', function () {
    f3cGet($this, $this->cle, '?par_page=101')->assertStatus(422);
    f3cGet($this, $this->cle, '?par_page=100')->assertOk();
    f3cGet($this, $this->cle, '?avant=pas-un-curseur')->assertStatus(422);
    f3cGet($this, 'pas-une-cle')->assertNotFound();
});

test('sans companies.view → 403', function () {
    $this->actingAs(f3cActeur($this->ws, null));
    f3cGet($this, $this->cle)->assertForbidden();
});

test('deux contacts de même clé (deux entreprises) agrégés ; l\'autre espace jamais vu', function () {
    $e2 = F::fiche($this->ws, 'ZZ Entreprise B');
    $c2 = F::contact($this->ws, $e2, 'Zoe', 'Martin', ['person_key' => $this->cle]);
    f3cInscription($this->ws, $this->contact, $this->entreprise, 'arretee');
    f3cInscription($this->ws, $c2, $e2, 'arretee');
    f3cActivite($this->autre, $this->cle, 'call', '2026-05-05 10:00:00+00');
    $r = f3cGet($this, $this->cle)->assertOk()->json();
    expect(array_column($r['data'], 'genre'))->toBe(['envoi', 'envoi']);
});

test('réponse (par id d\'injection), rebond et opposition ; jamais le texte', function () {
    $ins = f3cInscription($this->ws, $this->contact, $this->entreprise);
    $inj = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $this->ws, 'cle_idempotence' => 'zz-f3c-' . Str::uuid(), 'adaptateur' => 'faux'], 'id_injection');
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<' . Str::uuid() . '@example.test>', 'id_injection' => $inj, 'maj_le' => '2026-06-01 09:00:00+00']);
    $evt = DB::table('envoi_evenements')->insertGetId([
        'workspace_id' => $this->ws, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => 7, 'empreinte_message' => hash('sha256', 'x'), 'classe' => 'reponse_humaine',
        'statut' => 'rattache', 'id_injection' => $inj, 'empreinte_expediteur' => ListeSuppression::empreinte('zoe@example.test'), 'recu_le' => now(),
    ]);
    $rep = DB::table('envoi_reponses')->insertGetId([
        'workspace_id' => $this->ws, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet secret'), 'extrait_chiffre' => Crypt::encryptString('Texte secret'),
        'expediteur_chiffre' => Crypt::encryptString('zoe@example.test'), 'empreinte_expediteur' => ListeSuppression::empreinte('zoe@example.test'),
        'recue_le' => '2026-06-02 09:00:00+00', 'conserver_jusqu_au' => now()->addYear()->toDateString(),
    ]);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws, 'reponse_id' => $rep, 'geste' => 'classement', 'classement' => 'interesse', 'auteur' => 'classificateur', 'confiance' => 90]);
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'entreprise_id' => $this->entreprise, 'empreinte_adresse' => ListeSuppression::empreinte('zoe@example.test'), 'evenement' => 'rebond_dur', 'recu_le' => '2026-06-03 09:00:00+00']);
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'entreprise_id' => $this->entreprise, 'empreinte_adresse' => ListeSuppression::empreinte('zoe@example.test'), 'evenement' => 'stop', 'recu_le' => '2026-06-04 09:00:00+00']);
    f3cActivite($this->ws, $this->cle, 'call', '2026-06-05 09:00:00+00');

    $r = f3cGet($this, $this->cle)->assertOk()->json();
    expect(array_column($r['data'], 'genre'))->toBe(['appel', 'opposition', 'rebond', 'reponse', 'envoi'])
        ->and($r['data'][3])->toMatchArray(['reponse_id' => $rep, 'etat' => 'interesse', 'texte_disponible' => true])
        ->and($r['data'][4])->toMatchArray(['etat' => 'parti', 'campagne' => 'Sequence ZZ']);
    $brut = json_encode($r);
    expect($brut)->not->toContain('secret')->not->toContain('@')->not->toContain('0612345678');
});

test('le vivier n\'est lu que pour un membre du vivier', function () {
    f3cActivite(f3cVivier(), $this->cle, 'call', '2026-05-05 10:00:00+00');
    f3cActivite($this->ws, $this->cle, 'note', '2026-05-04 10:00:00+00');
    expect(array_column(f3cGet($this, $this->cle)->assertOk()->json('data'), 'genre'))->toBe(['note']);

    $this->actingAs(f3cActeur($this->ws, 'operator', true));
    $r = f3cGet($this, $this->cle)->assertOk()->json('data');
    expect(array_column($r, 'genre'))->toBe(['appel', 'note'])->and(array_column($r, 'univers'))->toBe(['vivier', 'business']);
});

/** @param  array<string, mixed>  $evt  @param  array<string, mixed>  $rep */
function f3cReponse(string $ws, array $evt = [], array $rep = []): int
{
    static $uid = 100;
    $evenement = DB::table('envoi_evenements')->insertGetId(array_merge([
        'workspace_id' => $ws, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => ++$uid, 'empreinte_message' => hash('sha256', 'x' . $uid), 'classe' => 'reponse_humaine',
        'statut' => 'rattache', 'id_injection' => null, 'empreinte_expediteur' => ListeSuppression::empreinte('zoe@example.test'), 'recu_le' => now(),
    ], $evt));

    return (int) DB::table('envoi_reponses')->insertGetId(array_merge([
        'workspace_id' => $ws, 'evenement_id' => $evenement, 'objet_chiffre' => Crypt::encryptString('Objet secret'), 'extrait_chiffre' => Crypt::encryptString('Texte secret'),
        'expediteur_chiffre' => Crypt::encryptString('zoe@example.test'), 'empreinte_expediteur' => ListeSuppression::empreinte('zoe@example.test'),
        'recue_le' => '2026-06-02 09:00:00+00', 'conserver_jusqu_au' => now()->addYear()->toDateString(),
    ], $rep));
}

test('envoi : parti, refusé, annulé, en file ; les ids ne se confondent jamais entre message et inscription', function () {
    $parti = f3cInscription($this->ws, $this->contact, $this->entreprise);
    $refuse = f3cInscription($this->ws, $this->contact, $this->entreprise);
    $annule = f3cInscription($this->ws, $this->contact, $this->entreprise, 'arretee');
    $enFile = f3cInscription($this->ws, $this->contact, $this->entreprise);
    foreach ([[$parti, 'envoye', '2026-06-01 09:00:00+00'], [$refuse, 'refuse', '2026-06-02 09:00:00+00']] as [$ins, $statut, $quand]) {
        DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => $statut, 'message_id' => '<' . Str::uuid() . '@example.test>', 'maj_le' => $quand]);
    }
    $r = f3cGet($this, $this->cle)->assertOk()->json('data');
    $envois = array_values(array_filter($r, fn ($e) => $e['genre'] === 'envoi'));
    expect(array_column($envois, 'etat'))->toContain('parti', 'refuse', 'annule', 'en_file')->and($envois)->toHaveCount(4);
    $ids = array_column($envois, 'id');
    expect(array_unique($ids))->toHaveCount(4);
    foreach ($ids as $id) {
        expect($id)->toMatch('/^[mi]-[0-9a-f-]+$/');
    }
    expect(f3cGet($this, $this->cle, '?par_page=1')->assertOk()->json('suivant'))->not->toBeNull();
});

test('tâche à faire / faite et changement d\'état : état, titre saisi libre (déjà exposé par l\'ancienne chronologie)', function () {
    f3cActivite($this->ws, $this->cle, 'task', '2026-06-01 09:00:00+00', ['title' => 'Rappeler jeudi', 'due_at' => '2026-06-10 09:00:00+00']);
    f3cActivite($this->ws, $this->cle, 'task', '2026-06-01 09:00:00+00', ['title' => 'Déjà fait', 'due_at' => '2026-06-09 09:00:00+00', 'done_at' => '2026-06-09 10:00:00+00']);
    $r = f3cGet($this, $this->cle)->assertOk()->json('data');
    expect(array_column($r, 'etat'))->toBe(['a_faire', 'fait'])->and(array_column($r, 'titre'))->toBe(['Rappeler jeudi', 'Déjà fait']);
});

test('contact à la corbeille : son historique reste dans le fil, marqué contact_retire', function () {
    $e2 = F::fiche($this->ws, 'ZZ Entreprise B');
    $retire = F::contact($this->ws, $e2, 'Zoe', 'Martin', ['person_key' => $this->cle]);
    DB::table('contacts')->where('id', $retire)->update(['deleted_at' => now()]);
    $vivant = f3cActivite($this->ws, $this->cle, 'call', '2026-06-01 09:00:00+00', ['contact_id' => $this->contact]);
    $ancien = f3cActivite($this->ws, $this->cle, 'note', '2026-06-02 09:00:00+00', ['contact_id' => $retire]);
    f3cInscription($this->ws, $retire, $e2, 'arretee');
    $r = collect(f3cGet($this, $this->cle)->assertOk()->json('data'));
    expect($r->firstWhere('id', (string) $ancien)['contact_retire'])->toBeTrue()
        ->and($r->firstWhere('id', (string) $vivant)['contact_retire'])->toBeFalse()
        ->and($r->firstWhere('genre', 'envoi')['contact_retire'])->toBeTrue()
        ->and($r)->toHaveCount(3);
});

test('texte_disponible : faux si la conservation est dépassée ; vrai sinon pour appel et note', function () {
    $ins = f3cInscription($this->ws, $this->contact, $this->entreprise);
    $inj = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $this->ws, 'cle_idempotence' => 'zz-f3c-' . Str::uuid(), 'adaptateur' => 'faux'], 'id_injection');
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<' . Str::uuid() . '@example.test>', 'id_injection' => $inj, 'maj_le' => '2026-06-01 09:00:00+00']);
    $perimee = f3cReponse($this->ws, ['id_injection' => $inj], ['conserver_jusqu_au' => now()->subDay()->toDateString()]);
    $valide = f3cReponse($this->ws, ['id_injection' => $inj], ['recue_le' => '2026-06-03 09:00:00+00']);
    f3cActivite($this->ws, $this->cle, 'call', '2026-06-05 09:00:00+00');
    f3cActivite($this->ws, $this->cle, 'call', '2026-06-06 09:00:00+00', ['content' => null]);
    $r = collect(f3cGet($this, $this->cle)->assertOk()->json('data'));
    expect($r->firstWhere('reponse_id', $perimee)['texte_disponible'])->toBeFalse()
        ->and($r->firstWhere('reponse_id', $valide)['texte_disponible'])->toBeTrue()
        ->and($r->where('genre', 'appel')->pluck('texte_disponible')->all())->toBe([false, true]);
});

test('réponse rattachée par la fiche (geste « fiche ») et par envoi_rattachements', function () {
    $ins = f3cInscription($this->ws, $this->contact, $this->entreprise);
    $inj = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $this->ws, 'cle_idempotence' => 'zz-f3c-' . Str::uuid(), 'adaptateur' => 'faux'], 'id_injection');
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<' . Str::uuid() . '@example.test>', 'id_injection' => $inj, 'maj_le' => '2026-06-01 09:00:00+00']);
    $parFiche = f3cReponse($this->ws, ['statut' => 'a_rattacher'], ['recue_le' => '2026-06-04 09:00:00+00']);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws, 'reponse_id' => $parFiche, 'geste' => 'fiche', 'classement' => 'a_rattacher', 'contact_id' => $this->contact, 'auteur' => 'humain', 'confiance' => 100]);
    $parRattachement = f3cReponse($this->ws, ['statut' => 'a_rattacher'], ['recue_le' => '2026-06-05 09:00:00+00']);
    $evt = (int) DB::table('envoi_reponses')->where('id', $parRattachement)->value('evenement_id');
    DB::table('envoi_rattachements')->insert(['workspace_id' => $this->ws, 'evenement_id' => $evt, 'id_injection' => $inj, 'empreinte_destinataire' => hash('sha256', 'd'), 'decide_par' => 'zz']);
    $ailleurs = f3cReponse($this->ws, ['statut' => 'a_rattacher'], ['recue_le' => '2026-06-06 09:00:00+00']);
    $ids = array_column(f3cGet($this, $this->cle)->assertOk()->json('data'), 'reponse_id');
    expect($ids)->toContain($parFiche, $parRattachement)->not->toContain($ailleurs);
});

test('une page qui change d\'univers : business puis vivier, sans perte ni doublon', function () {
    f3cActivite($this->ws, $this->cle, 'call', '2026-05-05 10:00:00+00');
    f3cActivite(f3cVivier(), $this->cle, 'note', '2026-05-05 10:00:00+00');
    f3cActivite($this->ws, $this->cle, 'note', '2026-05-05 10:00:00+00');
    f3cActivite(f3cVivier(), $this->cle, 'call', '2026-05-05 10:00:00+00');
    $this->actingAs(f3cActeur($this->ws, 'operator', true));
    $vus = [];
    $query = '?par_page=1';
    for ($tour = 0; $tour < 6; $tour++) {
        $r = f3cGet($this, $this->cle, $query)->assertOk()->json();
        array_push($vus, ...array_map(fn ($e) => $e['univers'] . '/' . $e['genre'] . '/' . $e['id'], $r['data']));
        if ($r['suivant'] === null) {
            break;
        }
        $query = '?par_page=1&avant=' . urlencode($r['suivant']);
    }
    expect($vus)->toHaveCount(4)->and(array_unique($vus))->toHaveCount(4);
    expect(count(array_filter($vus, fn ($v) => str_starts_with($v, 'vivier/'))))->toBe(2);
});

test('personne effacée ou mise à l\'écart : fil vidé, dans les deux univers, sans rien révéler', function () {
    f3cActivite($this->ws, $this->cle, 'call', '2026-05-05 10:00:00+00');
    f3cActivite(f3cVivier(), $this->cle, 'note', '2026-05-04 10:00:00+00');
    f3cInscription($this->ws, $this->contact, $this->entreprise, 'arretee');
    $this->actingAs(f3cActeur($this->ws, 'operator', true));
    expect(f3cGet($this, $this->cle)->assertOk()->json('data'))->toHaveCount(3);
    foreach (['demande_effacement', 'autre_motif'] as $motif) {
        DB::table('contacts')->where('id', $this->contact)->update(['metadata' => json_encode(['mis_a_l_ecart_le' => '2026-06-01T00:00:00Z', 'motif' => $motif])]);
        f3cGet($this, $this->cle)->assertOk()->assertExactJson(['data' => [], 'suivant' => null]);
    }
});
