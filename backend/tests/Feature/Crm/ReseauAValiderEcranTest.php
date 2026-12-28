<?php

/**
 * MC-07 — ce que l'écran « Contacts à valider » (E-34, E-34b) demande de plus à l'API. Données fictives.
 *
 *  - Menu : annoncé seulement si le module est allumé et le droit présent, et l'annonce ne contredit jamais la route.
 *  - Journal et annulation : le nom des fiches, lu à l'affichage, masqué si la personne a été effacée.
 *  - Coordonnée fermée : dite AVANT de créer, sans dire qui s'est opposé ; aussi pour une valeur corrigée.
 *  - Effacement : les lignes à vérifier, pour y aller directement ; jamais celles d'un autre espace.
 *  - « Transmis par » : jamais la référence technique.
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\NomApporteur;
use App\Crm\Opposition\EcartTelephone;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MC07 = '/api/v1/crm/reseau/a-valider';
const MC07_EMAIL = 'jeanne@example.test';
const MC07_TEL = '+33199000010';
const MC07_TEL_REFUS = '+33199000020';

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->owner = B::compte($this->ws);
    $this->actingAs($this->owner);
});

/** @param array<string, mixed> $corps */
function mc07Valider(int $id, array $corps = []): TestResponse
{
    $empreinte = test()->getJson(MC07 . "/{$id}")->assertOk()->json('data.empreinte');

    return test()->postJson(MC07 . "/{$id}/valider", $corps + ['action' => 'creer', 'empreinte' => $empreinte]);
}

/** @param array<string, mixed> $plus */
function mc07Personne(array $plus = []): array
{
    return $plus + ['email' => MC07_EMAIL, 'telephone' => MC07_TEL];
}

/** Un rebond : l'adresse est fermée, la personne n'est pas opposée. */
function mc07FermerAdresse(string $email): void
{
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte($email), 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test', 'occurrences' => 1]);
}

/** Un collègue de cette entreprise refuse les appels à ce numéro. */
function mc07Collegue(int $entreprise, string $numero): int
{
    $id = B::contact(test()->ws, $entreprise, ['first_name' => 'Paul', 'last_name' => 'Voisin', 'phone' => $numero]);
    B::dans(test()->ws, fn () => EcartTelephone::marquerFiche(test()->ws, $id));

    return $id;
}

/** @return array<string, mixed> */
function mc07Effacer(string $email): array
{
    $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => test()->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => $email, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return test()->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk()->json();
}

// ── Le menu ─────────────────────────────────────────────────────────────────

it('/config/features annonce l\'écran exactement quand sa route répond', function (string $role, bool $allume, bool $console, bool $attendu): void {
    config(['crm.ingest.reseau_enrichissements_enabled' => $allume, 'crm.console_v2' => $console]);
    $this->actingAs(B::compte($this->ws, $role));
    expect($this->getJson('/api/v1/config/features')->assertOk()->json('lectures.a_valider'))->toBe($attendu)
        ->and($this->getJson(MC07)->status() === 200)->toBe($attendu);
})->with([
    'allumé, propriétaire' => ['owner', true, true, true],
    'éteint' => ['owner', false, true, false],
    'console fermée' => ['owner', true, false, false],
    'administrateur' => ['admin', true, true, false],
    'lecteur' => ['viewer', true, true, false],
]);

// ── Transmis par ────────────────────────────────────────────────────────────

it('« Transmis par » ne montre jamais la référence technique, que la fiche de l\'apporteur existe ou non', function (bool $connu): void {
    $connu && B::apporteur();
    $r = $this->getJson(MC07 . '/' . B::file($this->ws))->assertOk()->assertJsonPath('data.transmis_par', NomApporteur::INCONNU);
    expect(NomApporteur::INCONNU)->toBe('Apporteur inconnu')->and($r->getContent())->not->toContain('site:apporteur');
})->with([true, false]);

// ── Le journal et l'annulation : des noms ───────────────────────────────────

it('le journal nomme les fiches, au nom qu\'elles portent AUJOURD\'HUI, et n\'en recopie aucun', function (): void {
    $enr = B::file($this->ws, [], mc07Personne());
    $lot = mc07Valider($enr)->assertOk()->json('lot_id');
    $contact = (int) B::lire($this->ws, 'reseau_enrichissements', ['id' => $enr])->cible_contact_id;
    B::dans($this->ws, fn () => DB::table('contacts')->where('id', $contact)->update(['last_name' => 'Renommée']));

    $d = $this->getJson(MC07 . '/journal')->assertOk()->json('data.0');
    expect([$d['entreprise_nom'], $d['contact_nom'], $d['intitule']])->toBe(['Exemple SAS', 'Jeanne Renommée', 'Jeanne Exemple'])
        ->and(collect($d['gestes'])->where('entite', 'personne')->pluck('nom')->unique()->all())->toBe(['Jeanne Renommée'])
        ->and(collect($d['gestes'])->where('entite', 'entreprise')->pluck('nom')->unique()->all())->toBe(['Exemple SAS'])
        ->and(json_encode(B::journal($this->ws, $lot)))->not->toContain('Renommée');

    $r = $this->postJson(MC07 . "/lots/{$lot}/annuler", ['apercu' => true])->assertOk();
    // Renommée depuis, la personne reste en place : elle et son entreprise sont « laissées », avec leur nom.
    expect(collect([...$r->json('corbeille'), ...$r->json('laissees')])->pluck('nom', 'entite')->sortKeys()->all())->toBe(['entreprise' => 'Exemple SAS', 'personne' => 'Jeanne Renommée']);
});

it('une transmission refusée garde son intitulé au journal', function (): void {
    $enr = B::file($this->ws, [], mc07Personne());
    $this->postJson(MC07 . "/{$enr}/refuser")->assertOk();
    $this->getJson(MC07 . '/journal')->assertOk()->assertJsonPath('data.0.intitule', 'Jeanne Exemple')->assertJsonPath('data.0.contact_nom', null);
});

it('personne effacée : son nom ne sort plus, ni au journal ni à l\'aperçu d\'une annulation ; l\'entreprise reste nommée', function (): void {
    $lot = mc07Valider(B::file($this->ws, [], mc07Personne(['nom' => 'Reconnaissable'])))->assertOk()->json('lot_id');
    expect($this->getJson(MC07 . '/journal')->getContent())->toContain('Reconnaissable'); // témoin
    mc07Effacer(MC07_EMAIL);
    $j = $this->getJson(MC07 . '/journal')->assertOk()->assertJsonPath('data.0.contact_nom', null)->assertJsonPath('data.0.intitule', null)->assertJsonPath('data.0.entreprise_nom', 'Exemple SAS');
    $a = $this->postJson(MC07 . "/lots/{$lot}/annuler", ['apercu' => true])->assertOk();
    expect($j->getContent() . $a->getContent())->not->toContain('Reconnaissable')
        ->and(collect($a->json('laissees'))->where('entite', 'personne')->pluck('nom')->unique()->all())->toBe([null]);
});

it('renommée et changée d\'adresse après validation, puis effacée : le nom transmis au départ ne sort plus du journal non plus', function (): void {
    $enr = B::file($this->ws, [], mc07Personne(['nom' => 'Reconnaissable']));
    mc07Valider($enr)->assertOk();
    B::dans($this->ws, fn () => DB::table('contacts')->update(['first_name' => 'Anne', 'last_name' => 'Autrement', 'email' => 'nouvelle@example.test', 'person_key' => CleDePersonne::pour('nouvelle@example.test'), 'phone' => null]));
    expect($this->getJson(MC07 . '/journal')->getContent())->toContain('Reconnaissable')->toContain('Autrement'); // témoin
    mc07Effacer('nouvelle@example.test');
    expect(B::dans($this->ws, fn () => DB::table('contacts')->whereNotNull('deleted_at')->count()))->toBe(1);
    $j = $this->getJson(MC07 . '/journal')->assertOk()->assertJsonPath('data.0.contact_nom', null)->assertJsonPath('data.0.intitule', null)->assertJsonPath('data.0.entreprise_nom', 'Exemple SAS');
    expect($j->json('data.0.intitule'))->toBeNull()->and($j->getContent())->not->toContain('Autrement');
});

it('mise à la corbeille à la main, une personne garde son nom au journal', function (): void {
    $enr = B::file($this->ws, [], mc07Personne());
    mc07Valider($enr)->assertOk();
    B::dans($this->ws, fn () => DB::table('contacts')->update(['deleted_at' => now()]));
    $this->getJson(MC07 . '/journal')->assertOk()->assertJsonPath('data.0.contact_nom', 'Jeanne Exemple');
});

// ── Coordonnée fermée : dite avant ──────────────────────────────────────────

it('avant de créer, l\'écran sait que l\'adresse ne sera pas écrite ; et elle ne l\'est pas', function (): void {
    mc07FermerAdresse(MC07_EMAIL);
    $enr = B::file($this->ws, [], mc07Personne());
    $r = $this->getJson(MC07 . "/{$enr}")->assertOk()->assertJsonPath('data.coordonnees_fermees', ['email']);
    expect($r->getContent())->not->toContain('rebond')->not->toContain('oppos');
    mc07Valider($enr)->assertOk();
    $c = B::lire($this->ws, 'contacts', ['last_name' => 'Exemple']);
    expect([$c->email, $c->phone])->toBe([null, MC07_TEL]);
});

it('rien de fermé : liste vide ; sans personne ou déjà décidée : rien à dire', function (): void {
    $this->getJson(MC07 . '/' . B::file($this->ws, [], mc07Personne()))->assertOk()->assertJsonPath('data.coordonnees_fermees', []);
    $this->getJson(MC07 . '/' . B::file($this->ws, [], null))->assertOk()->assertJsonPath('data.coordonnees_fermees', []);
    mc07FermerAdresse(MC07_EMAIL);
    $enr = B::file($this->ws, [], mc07Personne());
    $this->postJson(MC07 . "/{$enr}/refuser")->assertOk();
    $this->getJson(MC07 . "/{$enr}")->assertOk()->assertJsonPath('data.coordonnees_fermees', []);
});

it('numéro refusé par un collègue : fermé dans CETTE entreprise, pas pour une nouvelle ; ni nom ni raison ne sortent', function (): void {
    $e = B::fiche($this->ws, ['siren' => '732829320']);
    mc07Collegue($e, MC07_TEL_REFUS);
    $enr = B::file($this->ws, ['candidats' => json_encode([['entite' => 'entreprise', 'id' => $e, 'motif' => 'nom_ville_fort', 'score' => 0.9, 'a_la_corbeille' => false]]), 'action_proposee' => 'a_arbitrer', 'statut' => 'a_arbitrer'], mc07Personne(['telephone' => MC07_TEL_REFUS]));
    $r = $this->getJson(MC07 . "/{$enr}")->assertOk()->assertJsonPath('data.coordonnees_fermees', [])->assertJsonPath('data.entreprises_candidates.0.coordonnees_fermees', ['telephone']);
    expect($r->getContent())->not->toContain('Voisin')->not->toContain('ne_pas_appeler');
});

it('valeur corrigée : on peut demander si elle est fermée avant de valider ; rien n\'est écrit ni journalisé en clair', function (): void {
    $corrigee = 'corrigee@example.test';
    mc07FermerAdresse($corrigee);
    $enr = B::file($this->ws, [], mc07Personne());
    $avant = B::photo($this->ws);
    $traces = [];
    Log::listen(function (MessageLogged $m) use (&$traces): void {
        $traces[] = $m->message . json_encode($m->context);
    });
    $url = MC07 . "/{$enr}/coordonnees";
    $this->postJson($url, ['valeurs_modifiees' => ['personne' => ['email' => $corrigee]]])->assertOk()->assertExactJson(['data' => ['fermees' => ['email']]]);
    $this->postJson($url, ['valeurs_modifiees' => ['personne' => ['email' => 'libre@example.test']]])->assertOk()->assertExactJson(['data' => ['fermees' => []]]);
    // Retirée : il n'y a plus rien à écrire, donc rien de fermé.
    $this->postJson($url, ['valeurs_modifiees' => ['personne' => ['email' => null]]])->assertOk()->assertExactJson(['data' => ['fermees' => []]]);
    expect(B::photo($this->ws))->toBe($avant)->and(implode("\n", $traces) . json_encode(DB::table('audit_logs')->get()))->not->toContain($corrigee);
});

it('valeur corrigée : l\'entreprise visée compte, et elle doit être une candidate', function (): void {
    $e = B::fiche($this->ws);
    mc07Collegue($e, MC07_TEL_REFUS);
    $enr = B::file($this->ws, ['candidats' => B::candidats($e), 'action_proposee' => 'mettre_a_jour'], mc07Personne());
    $corps = ['valeurs_modifiees' => ['personne' => ['telephone' => MC07_TEL_REFUS]]];
    $this->postJson(MC07 . "/{$enr}/coordonnees", $corps + ['cible_entreprise_id' => $e])->assertOk()->assertJsonPath('data.fermees', ['telephone']);
    $this->postJson(MC07 . "/{$enr}/coordonnees", $corps)->assertOk()->assertJsonPath('data.fermees', []);
    $this->postJson(MC07 . "/{$enr}/coordonnees", $corps + ['cible_entreprise_id' => B::fiche($this->ws, ['siren' => '732829320'])])->assertStatus(422)->assertJsonPath('erreur', 'cible_inconnue');
});

it('coordonnées : décidée 409, inconnue 404, sans personne 422, corps fermé 422', function (): void {
    $enr = B::file($this->ws, [], mc07Personne());
    $this->postJson(MC07 . "/{$enr}/coordonnees", ['apporteur_ref' => 'x'])->assertStatus(422)->assertJsonPath('erreur', 'parametre_inconnu');
    $this->postJson(MC07 . "/{$enr}/coordonnees", ['valeurs_modifiees' => ['personne' => ['email' => 'pas-une-adresse']]])->assertStatus(422);
    $this->postJson(MC07 . '/' . B::file($this->ws, [], null) . '/coordonnees')->assertStatus(422)->assertJsonPath('erreur', 'personne_absente');
    $this->postJson(MC07 . '/999999/coordonnees')->assertStatus(404);
    $this->postJson(MC07 . "/{$enr}/refuser")->assertOk();
    $this->postJson(MC07 . "/{$enr}/coordonnees")->assertStatus(409)->assertJsonPath('erreur', 'situation_changee');
});

it('coordonnées : 60 demandes par minute, pas une de plus ; les autres routes de l\'écran n\'en sont pas gênées', function (): void {
    $enr = B::file($this->ws, [], mc07Personne());
    foreach (range(1, 60) as $_) {
        $this->postJson(MC07 . "/{$enr}/coordonnees")->assertOk();
    }
    $this->postJson(MC07 . "/{$enr}/coordonnees")->assertStatus(429);
    $this->getJson(MC07 . "/{$enr}")->assertOk();
});

// ── Après un effacement : la ligne à vérifier ───────────────────────────────

it('effacement au doute : la réponse et la demande gardent les numéros des lignes à vérifier, de cet espace seulement', function (): void {
    $elle = B::file($this->ws, [], mc07Personne(['nom' => 'Exemple']));
    $lui = B::file($this->ws, [], mc07Personne(['prenom' => 'Paul', 'nom' => 'Voisin', 'telephone' => MC07_TEL_REFUS]));
    $autre = B::espace();
    $ailleurs = B::file($autre, [], mc07Personne(['prenom' => 'Paul', 'nom' => 'Voisin']));

    $r = mc07Effacer(MC07_EMAIL);
    expect($r['result']['transmissions_a_verifier_ids'])->toEqualCanonicalizing([$elle, $lui])
        ->and($r['result']['deleted']['transmissions_a_verifier'])->toBe(3)
        ->and($r['request']['metadata']['result']['transmissions_a_verifier_ids'])->toEqualCanonicalizing([$elle, $lui])
        ->and(json_encode($r))->not->toContain($autre)->not->toContain('Voisin')
        ->and($ailleurs)->not->toBeIn($r['result']['transmissions_a_verifier_ids']);
    foreach ([$elle, $lui] as $id) { // le lien mène bien à une ligne lisible
        $this->getJson(MC07 . "/{$id}")->assertOk()->assertJsonPath('data.statut', 'a_valider');
    }
});

it('effacement sans doute : aucune ligne à vérifier', function (): void {
    B::file($this->ws, [], mc07Personne());
    expect(mc07Effacer(MC07_EMAIL)['result']['transmissions_a_verifier_ids'])->toBe([]);
});

it('effacement : les numéros de lignes ne partent ni vers le site ni au journal technique', function (): void {
    $id = B::file($this->ws, [], mc07Personne());
    B::file($this->ws, [], mc07Personne(['prenom' => 'Paul', 'nom' => 'Voisin']));
    $traces = '';
    Log::listen(function (MessageLogged $m) use (&$traces): void {
        $traces .= $m->message . json_encode($m->context);
    });
    mc07Effacer(MC07_EMAIL);
    $sortants = json_encode(WorkspaceContext::run($this->ws, fn () => DB::table('crm_outbound_events')->get()));
    expect($traces . $sortants)->not->toContain('a_verifier_ids')->not->toContain(MC07_EMAIL)->not->toContain('Voisin')->and($id)->toBeGreaterThan(0);
});

test('menu : le nombre de contacts à valider est compté pour le propriétaire, module allumé seulement', function () {
    $url = '/api/v1/crm/a-traiter/compteurs';
    B::file($this->ws);
    B::file($this->ws);
    expect($this->getJson($url)->assertOk()->json('contacts_a_valider'))->toBe(2)
        ->and($this->getJson(MC07)->json('meta.total'))->toBe(2); // le chiffre du menu est celui de l'écran

    $this->postJson(MC07 . '/' . $this->getJson(MC07)->json('data.0.id') . '/refuser')->assertOk();
    expect($this->getJson($url)->json('contacts_a_valider'))->toBe(1);

    $this->actingAs(B::compte($this->ws, 'admin'));
    expect($this->getJson($url)->assertOk()->json())->not->toHaveKey('contacts_a_valider');
    $this->actingAs($this->owner);
    config(['crm.ingest.reseau_enrichissements_enabled' => false]);
    expect($this->getJson($url)->assertOk()->json())->not->toHaveKey('contacts_a_valider');
});
