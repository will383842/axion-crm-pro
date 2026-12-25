<?php

use App\Crm\SuiviBoites\DemandeReleve;
use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Envoi\Campagnes\GestesCampagne;
use App\Http\Controllers\Api\EnvoiCampagnesController;
use App\Jobs\ReleverBoiteSuivieJob;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\BoiteReliee;
use Tests\Support\FauxServeurImap;

/* EM-16 — « Ma boîte e-mail » : chacun la sienne. Faux serveur IMAP, données fictives. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const BRR_URL = '/api/v1/compte/boite';

beforeEach(function () {
    BoiteReliee::allumer();
    $this->ws = $this->espace(false); // aucun lien avec le produit Envoi
    $this->moi = $this->compte($this->ws, 'operator');
    $this->corps = ['hote' => 'imap.zoho.eu', 'adresse' => 'Moi@zz-boite.test', 'mot_de_passe' => BoiteReliee::MOT_DE_PASSE, 'avec_texte' => false];
    $this->table = fn (string $t) => WorkspaceContext::run($this->ws->id, fn () => DB::table($t)->get());
});

test('brancher, voir, débrancher : le mot de passe n’est jamais rendu ni journalisé', function () {
    $r = $this->actingAs($this->moi)->postJson(BRR_URL, $this->corps)->assertOk()
        ->assertJsonPath('data.boite.adresse', 'moi@zz-boite.test')->assertJsonPath('data.boite.etat', 'branchee')->assertJsonPath('data.boite.point_rouge', false);
    $lu = $this->getJson(BRR_URL)->assertOk();
    expect($r->getContent() . $lu->getContent())->not->toContain(BoiteReliee::MOT_DE_PASSE)->not->toContain('secret')
        ->and(array_keys($lu->json('data.boite')))->toBe(['adresse', 'hote', 'avec_texte', 'etat', 'point_rouge', 'branchee_le', 'derniere_lecture_le'])
        ->and($lu->json('data.boite.derniere_lecture_le'))->not->toBeNull();
    $traces = json_encode([($this->table)('business_events'), ($this->table)('audit_logs'), ($this->table)('suivi_boites_acces')]);
    $empreintes = collect(($this->table)('audit_logs'))->pluck('payload_hash')->all();
    expect($traces)->not->toContain(BoiteReliee::MOT_DE_PASSE)->and($empreintes)->not->toContain(hash('sha256', (string) json_encode($this->corps)));
    $this->deleteJson(BRR_URL)->assertOk()->assertJsonPath('data.boite', null);
    expect(($this->table)('suivi_boites')->pluck('etat')->all())->toBe(['debranchee']);
});

test('deux utilisateurs du même espace : aucun ne voit, ne relit ni ne débranche la boîte de l’autre, pas même le propriétaire', function (string $role) {
    $this->actingAs($this->moi)->postJson(BRR_URL, $this->corps)->assertOk();
    $autre = $this->compte($this->ws, $role);
    $this->actingAs($autre)->getJson(BRR_URL)->assertOk()->assertJsonPath('data.boite', null);
    $this->postJson(BRR_URL . '/lire')->assertNotFound();
    // Nommer l'autre compte ne sert à rien : aucun paramètre n'est lu.
    $this->deleteJson(BRR_URL . '?user_id=' . $this->moi->id, ['user_id' => $this->moi->id])->assertOk();
    $this->postJson(BRR_URL, ['adresse' => 'autre@zz-boite.test', 'user_id' => $this->moi->id] + $this->corps)->assertOk()->assertJsonPath('data.boite.adresse', 'autre@zz-boite.test');
    $this->actingAs($this->moi)->getJson(BRR_URL)->assertJsonPath('data.boite.adresse', 'moi@zz-boite.test');
    $depot = app(DepotSuiviBoites::class);
    $boite = $depot->lire($this->ws->id, $this->moi->id)->id;
    expect($depot->ouvrir($this->ws->id, $autre->id, $boite))->toBeNull()->and(BoiteReliee::releve()->relever($this->ws->id, $autre->id, $boite))->toBe('fermee');
})->with(['operator', 'admin', 'owner']);

test('refus : hôte hors liste, champ manquant, seconde boîte, sans droit', function () {
    $this->postJson(BRR_URL, $this->corps)->assertUnauthorized();
    $this->actingAs($this->moi)->postJson(BRR_URL, ['hote' => 'imap.zz-pirate.test'] + $this->corps)->assertStatus(422);
    $this->postJson(BRR_URL, ['adresse' => 'pas une adresse'] + $this->corps)->assertStatus(422);
    $r = $this->postJson(BRR_URL, ['mot_de_passe' => "a\r\nA1 DELETE INBOX"] + $this->corps)->assertStatus(422);
    expect($r->getContent())->not->toContain('DELETE')->and(FauxServeurImap::commandes())->toBe([]);
    $this->postJson(BRR_URL, $this->corps)->assertOk();
    $this->postJson(BRR_URL, ['adresse' => 'seconde@zz-boite.test'] + $this->corps)->assertStatus(409)->assertJsonPath('error', 'deja_branchee');
    $sansRole = User::create(['id' => (string) Str::uuid(), 'email' => 'sans-role@exemple.test', 'name' => 'Sans rôle', 'password_hash' => 'x', 'current_workspace_id' => $this->ws->id, 'first_login_completed_at' => now()]);
    $this->actingAs($sansRole)->getJson(BRR_URL)->assertForbidden();
});

test('éteint : rien ne se branche ni ne se lit, mais on débranche toujours', function () {
    $this->actingAs($this->moi)->postJson(BRR_URL, $this->corps)->assertOk();
    config(['crm.suivi_boites.actif' => false]);
    $this->getJson(BRR_URL)->assertOk()->assertJsonPath('data.disponible', false);
    $this->postJson(BRR_URL, $this->corps)->assertStatus(503);
    $this->postJson(BRR_URL . '/lire')->assertStatus(503);
    $this->deleteJson(BRR_URL)->assertOk()->assertJsonPath('data.boite', null);
});

test('mot de passe refusé : point rouge pour son propriétaire, « Réessayer » refusé, nouvelle saisie acceptée', function () {
    FauxServeurImap::$refusConnexion = 'NO [AUTHENTICATIONFAILED] non';
    $this->actingAs($this->moi)->postJson(BRR_URL, $this->corps)->assertOk()->assertJsonPath('data.boite.etat', 'mot_de_passe_refuse')->assertJsonPath('data.boite.point_rouge', true);
    FauxServeurImap::$commandes = [];
    $this->postJson(BRR_URL . '/lire')->assertStatus(409);
    expect(FauxServeurImap::commandes())->toBe([]);
    FauxServeurImap::$refusConnexion = null;
    $this->postJson(BRR_URL, $this->corps)->assertOk()->assertJsonPath('data.boite.etat', 'branchee');
});

test('Gmail : les espaces du mot de passe d’application sont retirés ; la file ne porte que des identifiants', function () {
    Bus::fake();
    $this->actingAs($this->moi)->postJson(BRR_URL, ['hote' => 'imap.gmail.com', 'mot_de_passe' => 'abcd efgh ijkl mnop'] + $this->corps)->assertOk();
    Bus::assertDispatchedTimes(ReleverBoiteSuivieJob::class, 1);
    $depot = app(DepotSuiviBoites::class);
    $boite = $depot->lire($this->ws->id, $this->moi->id)->id;
    expect($depot->ouvrir($this->ws->id, $this->moi->id, $boite)?->motDePasse)->toBe('abcdefghijklmnop');
    Bus::assertDispatched(ReleverBoiteSuivieJob::class, fn ($j): bool => $j->tries === 1 && $j->espaceCible === $this->ws->id && ! str_contains(serialize($j), 'zz-boite') && ! str_contains(serialize($j), 'abcd'));
});

test('avant un lancement de campagne : la lecture est demandée, et sa panne ne change rien au lancement', function () {
    $this->actingAs($this->moi)->postJson(BRR_URL, $this->corps)->assertOk();
    WorkspaceContext::set($this->ws->id);
    $lancer = function (): array {
        $r = app()->call([app(EnvoiCampagnesController::class), 'lancer'], ['request' => Request::create('/x', 'POST'), 'id' => (string) Str::uuid(), 'gestes' => app(GestesCampagne::class)]);

        return [$r->getStatusCode(), $r->getContent()];
    };
    Bus::fake();
    config(['crm.suivi_boites.actif' => false]);
    $eteint = $lancer();
    Bus::assertNothingDispatched();
    config(['crm.suivi_boites.actif' => true]);
    expect($lancer())->toBe($eteint)->and($eteint[0])->toBe(404);
    Bus::assertDispatchedTimes(ReleverBoiteSuivieJob::class, 1);

    DB::unprepared('ALTER TABLE suivi_boites RENAME TO suivi_boites_absente'); // la pire panne : la lecture de la base échoue
    app(DemandeReleve::class)->avantCampagne($this->ws->id);
    expect($lancer())->toBe($eteint);
    DB::unprepared('ALTER TABLE suivi_boites_absente RENAME TO suivi_boites');
    WorkspaceContext::clear();
});
