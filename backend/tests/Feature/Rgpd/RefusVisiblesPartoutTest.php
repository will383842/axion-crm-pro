<?php

/**
 * Recette V1-V2 du 27/12, F2 et F9 : un refus se voit sur chaque écran, et l'état enregistré suit le geste. Données FICTIVES.
 */

use App\Crm\Contacts\GestesContact;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-refus');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    $this->user = User::create(['id' => (string) Str::uuid(), 'email' => 'rvp-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $this->user->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $this->user->assignRole('owner');
    Sanctum::actingAs($this->user);
});

/** Une fiche à une seule adresse, non vérifiée, déjà calculée. */
function rvpFiche(string $ws, string $nom, array $attrs = []): int
{
    return F::fiche($ws, $nom, $attrs + ['email_generic' => 'contact@' . Str::slug($nom) . '.example.test', 'joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
}

/** Écrit au registre sans passer par un geste : seule la LECTURE est jugée. */
function rvpOppose(string $email): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($email), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
}

function rvpEtat(int $id): ?string
{
    return DB::table('companies')->where('id', $id)->value('joignabilite');
}

// ── F2 ──────────────────────────────────────────────────────────────────────

test('F2 — Contacts : l’e-mail n’est dit ouvert que si une adresse n’est pas opposée', function () {
    rvpFiche($this->ws, 'ZZ LIBRE');
    rvpFiche($this->ws, 'ZZ OPPOSEE');
    rvpFiche($this->ws, 'ZZ EXCLUE', ['siren' => '941000901']);
    F::fiche($this->ws, 'ZZ SANS');
    $autre = rvpFiche($this->ws, 'ZZ AUTRE');
    F::contact($this->ws, $autre, 'Ada', 'A', ['email' => 'ada@zz-autre.example.test']);
    foreach (['contact@zz-opposee.example.test', 'contact@zz-autre.example.test'] as $e) {
        rvpOppose($e);
    }
    WorkspaceContext::run($this->ws, fn () => DB::insert(
        'INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, empreinte, origine) VALUES (?, ?, ?, ?)',
        [$this->ws, '941000901', NePasDemarcher::empreinte('941000901', null, null), 'stop'],
    ));

    $lues = fn (): array => array_column($this->getJson('/api/v1/crm/contacts-hub?temperature=tous')->assertOk()->json('data'), 'etat_email', 'denomination');
    expect($lues())->toEqual(['ZZ LIBRE' => 'ouvert', 'ZZ OPPOSEE' => 'oppose', 'ZZ EXCLUE' => 'oppose', 'ZZ SANS' => null, 'ZZ AUTRE' => 'ouvert']);

    DB::statement('ALTER TABLE envoi_oppositions_registre RENAME TO zz_registre');
    expect($lues()['ZZ LIBRE'])->toBe('inconnu');
});

test('F2 — Contacts : le nombre de requêtes ne grandit pas avec la page', function () {
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/crm/contacts-hub?temperature=tous&per_page=50')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $poser = function (int $de, int $a): void {
        foreach (range($de, $a) as $i) {
            F::contact($this->ws, rvpFiche($this->ws, "ZZ N{$i}"), 'Ada', "A{$i}", ['email' => "ada{$i}@example.test", 'phone' => '+3319900' . (1000 + $i)]);
        }
    };
    $poser(1, 2);
    $compter();
    $deux = $compter();
    $poser(3, 20);

    expect($compter())->toBe($deux);
});

test('F2 — liste des personnes et fédérations : une adresse opposée n’y est plus dite joignable', function () {
    $id = rvpFiche($this->ws, 'ZZ FEDE');
    F::contact($this->ws, $id, 'Ada', 'A', ['email' => 'ada@zz-fede.example.test', 'joignabilite' => Joignabilite::EMAIL_VALIDE]);
    DB::table('federations')->insert(['company_id' => $id, 'workspace_id' => $this->ws, 'famille' => 'ordre', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'email_verifie']);
    $lu = fn (): array => [$this->getJson('/api/v1/contacts')->json('data.0.joignabilite'), $this->getJson('/api/v1/federations')->json('data.0.etat_email'), $this->getJson("/api/v1/federations/{$id}")->json('etat_email')];
    expect($lu())->toBe([Joignabilite::EMAIL_VALIDE, 'ouvert', 'ouvert']);

    rvpOppose('ada@zz-fede.example.test');
    rvpOppose('contact@zz-fede.example.test');
    expect($lu())->toBe([Joignabilite::EMAIL_INTERDIT, 'oppose', 'oppose']);
});

// ── F9 ──────────────────────────────────────────────────────────────────────

test('F9 — demande d’opposition posée à l’écran : l’entreprise entre aussitôt dans « E-mail interdit », les autres ne bougent pas', function () {
    $id = rvpFiche($this->ws, 'ZZ REFUS');
    $temoin = rvpFiche($this->ws, 'ZZ TEMOIN', ['joignabilite' => Joignabilite::EMAIL_PARTAGE]); // état volontairement périmé
    $req = $this->postJson('/api/v1/rgpd/requests', ['type' => 'opposition', 'subject_email' => 'Contact+x@zz-refus.example.test'])->assertCreated()->json('id');
    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_NON_VERIFIE); // un alias opposé ne ferme pas l'adresse sans alias

    $req = $this->postJson('/api/v1/rgpd/requests', ['type' => 'opposition', 'subject_email' => 'contact@zz-refus.example.test'])->assertCreated()->json('id');
    $this->postJson("/api/v1/rgpd/requests/{$req}/process")->assertOk();

    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT)->and(rvpEtat($temoin))->toBe(Joignabilite::EMAIL_PARTAGE)
        ->and(array_column($this->getJson('/api/v1/companies?vue=liste&filter[joignabilite]=email_interdit')->json('data'), 'denomination'))->toBe(['ZZ REFUS']);
    $this->artisan('crm:joignabilite:calculer', ['--workspace' => $this->ws])->assertSuccessful();
    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT); // même réponse que la commande
});

test('F9 — registre (adresse, domaine, organisation), profil LinkedIn : l’état suit', function (string $portee, string $valeur) {
    $id = F::fiche($this->ws, 'ZZ VOIE', ['siren' => '732829320', 'joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    F::contact($this->ws, $id, 'Ada', 'A', ['email' => 'ada@mail.zz-voie.example.test', 'linkedin_url' => 'https://www.linkedin.com/in/zz-ada-fictive/', 'joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    WorkspaceContext::run($this->ws, fn () => $portee === 'profil'
        ? (new RegistreOppositionLinkedin)->inscrire($this->ws, $valeur, 'test', 'test', 'manuel')
        : (new RegistreOppositionManuel)->inscrire($this->ws, $portee, $valeur, 'test', 'test'));

    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT);
})->with([['adresse', 'ada@mail.zz-voie.example.test'], ['domaine', 'zz-voie.example.test'], ['organisation', '732829320'], ['profil', 'https://www.linkedin.com/in/zz-ada-fictive']]);

test('F9 — « ne pas démarcher » posé puis levé : l’état va et revient', function () {
    $id = rvpFiche($this->ws, 'ZZ LEVEE', ['siren' => '941000902']);
    $recevoir = fn (?string $fin) => NePasDemarcher::recevoir($this->ws, [['siren' => '941000902', 'siret' => null, 'fin_le' => $fin]]);
    $recevoir(null);
    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT);
    $recevoir('2020-01-01');
    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_NON_VERIFIE);
});

test('F9 — corbeille et restauration d’une personne, fusion et annulation : l’état suit', function () {
    $id = F::fiche($this->ws, 'ZZ CORBEILLE', ['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    $ada = F::contact($this->ws, $id, 'Ada', 'A', ['email' => 'ada@zz-corbeille.example.test']);
    $gestes = new GestesContact;
    WorkspaceContext::run($this->ws, fn () => $gestes->retirer($this->ws, $ada, (string) $this->user->id));
    expect(rvpEtat($id))->toBe(Joignabilite::SANS_CONTACT);
    WorkspaceContext::run($this->ws, fn () => $gestes->restaurer($this->ws, $ada));
    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_NON_VERIFIE);

    $absorbee = F::fiche($this->ws, 'ZZ CORBEILLE', ['siren' => null, 'joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    F::contact($this->ws, $absorbee, 'Bob', 'B', ['email' => 'bob@zz-absorbee.example.test']);
    WorkspaceContext::run($this->ws, fn () => $gestes->retirer($this->ws, $ada, (string) $this->user->id));
    $fusion = WorkspaceContext::run($this->ws, fn (): int => app(FusionFiches::class)->fusionner($this->ws, $id, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_NON_VERIFIE);
    WorkspaceContext::run($this->ws, fn () => app(FusionFiches::class)->annuler($this->ws, $fusion, 'test'));
    expect([rvpEtat($id), rvpEtat($absorbee)])->toBe([Joignabilite::SANS_CONTACT, Joignabilite::EMAIL_NON_VERIFIE]);
});

test('F9 — lien de désinscription : l’empreinte seule suffit à retrouver l’entreprise', function () {
    $id = F::fiche($this->ws, 'ZZ LIEN', ['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    F::contact($this->ws, $id, 'Ada', 'A', ['email' => 'ada@zz-lien.example.test']);
    WorkspaceContext::run($this->ws, fn () => app(OpposerAdresse::class)->executer($this->ws, ListeSuppression::empreinte('ada@zz-lien.example.test'), EnregistrerOpposition::CANAL_PAGE));

    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT);
});

test('F9 — le calcul échoue : l’opposition reste, l’entreprise est dite interdite ; la file est injoignable : l’opposition reste', function () {
    $id = rvpFiche($this->ws, 'ZZ PANNE');
    DB::statement('ALTER TABLE adresses_partagees RENAME TO zz_partagees');
    $opposer = fn (string $e) => WorkspaceContext::run($this->ws, fn () => (new RegistreOppositionManuel)->inscrire($this->ws, 'adresse', $e, 'test', 'test'));
    $opposer('contact@zz-panne.example.test');
    $inscrite = fn (string $e): bool => DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte($e))->exists();
    expect($inscrite('contact@zz-panne.example.test'))->toBeTrue()->and(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT);

    Queue::shouldReceive('connection')->andThrow(new RuntimeException('file injoignable'));
    $opposer('contact@zz-file.example.test');
    expect($inscrite('contact@zz-file.example.test'))->toBeTrue();
});

test('F9 — geste annulé : aucun calcul ne part ; joué, il ne cherche une adresse que parmi les lignes rendues par l’index', function () {
    Queue::fake();
    try {
        DB::transaction(function (): void {
            WorkspaceContext::run($this->ws, fn () => (new RegistreOppositionManuel)->inscrire($this->ws, 'adresse', 'contact@zz-annule.example.test', 'test', 'test'));
            throw new RuntimeException('annulé');
        });
    } catch (RuntimeException) {
    }
    Queue::assertNotPushed(RecalculerJoignabiliteJob::class);

    $id = rvpFiche($this->ws, 'ZZ INDEX');
    rvpOppose('contact@zz-index.example.test');
    DB::enableQueryLog();
    (new RecalculerJoignabiliteJob('adresses', ['contact@zz-index.example.test']))->pourEspace($this->ws)->handle();
    $requetes = array_column(DB::getQueryLog(), 'query');
    expect(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT)
        // Toute recherche par adresse est bornée aux identifiants rendus par `fiches_a_l_adresse`.
        ->and(array_filter($requetes, fn (string $q): bool => preg_match('/lower\(email_generic\) in|"contacts"\."email" in/i', $q) === 1 && preg_match('/"id" in \(|0 = 1|id = ANY/', $q) !== 1))->toBe([]);
});
