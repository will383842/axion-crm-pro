<?php

/**
 * Recette V1-V2 du 27/12, F2 et F9 : un refus se voit sur chaque écran, et l'état enregistré suit le geste. Données FICTIVES.
 */

use App\Crm\Contacts\GestesContact;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Exceptions\ErreurDeLaBase;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

// ── F9, relecture du 27/12 : import de domaines, reprises, adresses partagées ───────────────────────────────

/** Des fiches en nombre, une adresse chacune (`%d` : le rang), déjà calculées. @return list<int> */
function rvpFiches(string $ws, int $nombre, string $adresse): array
{
    return array_column(DB::select("INSERT INTO companies (workspace_id, denomination, siren, discovery_source, email_generic, joignabilite, created_at, updated_at)
        SELECT ?::uuid, 'ZZ LOT ' || n, (950000000 + n)::text, 'insee', replace(?, '%d', n::text), 'email_non_verifie', now(), now() FROM generate_series(1, ?::int) n RETURNING id", [$ws, $adresse, $nombre]), 'id');
}

test('F9 — import de 600 domaines : une tâche, une lecture par table, sous-domaines compris, sans fiche de trop ni d’un autre espace', function () {
    $touchees = [
        rvpFiche($this->ws, 'ZZ EXACT', ['email_generic' => 'Contact@ZZ-D7.example.test']),
        rvpFiche($this->ws, 'ZZ SOUS', ['email_generic' => 'contact@a.b.zz-d599.example.test']),
        rvpFiche($this->ws, 'ZZ POINT', ['email_generic' => 'contact@zz-d8.example.test.']),
        rvpFiche($this->ws, 'ZZ ACCENT', ['email_generic' => 'contact@zz-société.example.test']),
        $parPersonne = F::fiche($this->ws, 'ZZ PERSONNE', ['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]),
    ];
    F::contact($this->ws, $parPersonne, 'Ada', 'A', ['email' => 'ada@mail.zz-d300.example.test']);
    $autres = [
        rvpFiche($this->ws, 'ZZ VOISINE', ['email_generic' => 'contact@pas-zz-d7.example.test', 'joignabilite' => Joignabilite::EMAIL_PARTAGE]), // état volontairement périmé
        rvpFiche($this->ws, 'ZZ PARENT', ['email_generic' => 'contact@example.test', 'joignabilite' => Joignabilite::EMAIL_PARTAGE]),
        rvpFiche(F::espace('zz-ailleurs'), 'ZZ AILLEURS', ['email_generic' => 'contact@zz-d7.example.test']),
    ];
    $entrees = array_map(static fn (string $d): array => ['portee' => 'domaine', 'valeur' => $d], [...array_map(static fn (int $n): string => "zz-d{$n}.example.test", range(1, 599)), (string) idn_to_ascii('zz-société.example.test')]);
    $import = (string) Str::uuid();
    DB::table('envoi_oppositions_imports')->insert(['id' => $import, 'workspace_id' => $this->ws, 'auteur' => 'test', 'empreinte_fichier' => str_repeat('0', 64),
        'jeton_simulation' => (string) Str::uuid(), 'nb_lignes' => 600, 'nb_adresses' => 0, 'nb_domaines' => 600, 'nb_organisations' => 0, 'nb_ignorees' => 0]);
    Queue::fake();
    WorkspaceContext::run($this->ws, fn () => (new RegistreOppositionManuel)->inscrireLot($this->ws, $import, $entrees, 'test', 'test'));
    $taches = Queue::pushed(RecalculerJoignabiliteJob::class);
    expect($taches)->toHaveCount(1);

    DB::enableQueryLog();
    $trouvees = WorkspaceContext::run($this->ws, fn (): array => RecalculCible::trouver($this->ws, 'domaines', $taches[0]->valeurs));
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $q): bool => str_contains($q, 'email')))->toHaveCount(2)->and($trouvees)->toEqualCanonicalizing($touchees);
    $taches[0]->handle();
    expect(array_map(rvpEtat(...), $touchees))->toBe(array_fill(0, 5, Joignabilite::EMAIL_INTERDIT))
        ->and(array_map(rvpEtat(...), $autres))->toBe([Joignabilite::EMAIL_PARTAGE, Joignabilite::EMAIL_PARTAGE, Joignabilite::EMAIL_NON_VERIFIE]);
});

test('F9 — beaucoup de fiches : une tâche par lot, dans l’espace du geste', function () {
    rvpFiches($this->ws, 401, 'contact%d@zz-lots.example.test');
    F::opposerDomaine($this->ws, 'zz-lots.example.test');
    Queue::fake();
    (new RecalculerJoignabiliteJob('domaines', ['zz-lots.example.test']))->pourEspace($this->ws)->handle();
    $lots = Queue::pushed(RecalculerJoignabiliteJob::class);
    expect($lots->map(fn ($t) => count($t->valeurs))->all())->toBe([200, 200, 1])->and($lots->pluck('espaceCible')->unique()->all())->toBe([$this->ws]);
});

test('F9 — un lot en échec, même impossible à fermer, n’arrête pas les suivants', function () {
    $ids = rvpFiches($this->ws, 401, 'contact%d@zz-lots.example.test');
    F::opposerDomaine($this->ws, 'zz-lots.example.test');
    DB::unprepared("CREATE FUNCTION zz_refuse() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''zz''; END';
        CREATE TRIGGER zz_refuse BEFORE UPDATE ON companies FOR EACH ROW WHEN (OLD.id = {$ids[0]}) EXECUTE FUNCTION zz_refuse()");
    expect(fn () => (new RecalculerJoignabiliteJob('domaines', ['zz-lots.example.test']))->pourEspace($this->ws)->handle())->toThrow(ErreurDeLaBase::class);
    expect(rvpEtat($ids[0]))->toBe(Joignabilite::EMAIL_NON_VERIFIE)->and(rvpEtat($ids[200]))->toBe(Joignabilite::EMAIL_INTERDIT)->and(rvpEtat($ids[400]))->toBe(Joignabilite::EMAIL_INTERDIT);
});

test('F9 — une adresse partagée : le refus de l’organisation, du profil, ou la corbeille d’une personne atteint les autres fiches qui la portent', function () {
    $porteuse = function (string $nom, string $email, array $contact = [], array $fiche = []): array {
        $id = F::fiche($this->ws, $nom, $fiche + ['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);

        return [$id, F::contact($this->ws, $id, 'Ada', 'A', ['email' => $email] + $contact)];
    };
    $porteuse('ZZ ORGA', 'ada@zz-orga.example.test', [], ['siren' => '732829320']);
    [$parOrga] = $porteuse('ZZ ORGA BIS', 'ada@zz-orga.example.test');
    $porteuse('ZZ PROFIL', 'ada@zz-profil.example.test', ['linkedin_url' => 'https://www.linkedin.com/in/zz-ada-fictive/']);
    [$parProfil] = $porteuse('ZZ PROFIL BIS', 'ada@zz-profil.example.test');
    [, $condamnee] = $porteuse('ZZ RETIREE', 'ada@zz-retiree.example.test', ['email_status' => 'invalid']);
    [$parCorbeille] = $porteuse('ZZ RETIREE BIS', 'ada@zz-retiree.example.test', [], ['joignabilite' => Joignabilite::EMAIL_INVALIDE]);

    WorkspaceContext::run($this->ws, function () use ($condamnee): void {
        (new RegistreOppositionManuel)->inscrire($this->ws, 'organisation', '732829320', 'test', 'test');
        (new RegistreOppositionLinkedin)->inscrire($this->ws, 'https://www.linkedin.com/in/zz-ada-fictive', 'test', 'test', 'manuel');
        (new GestesContact)->retirer($this->ws, $condamnee, (string) $this->user->id);
    });
    $lus = [rvpEtat($parOrga), rvpEtat($parProfil), rvpEtat($parCorbeille)];
    expect($lus)->toBe([Joignabilite::EMAIL_INTERDIT, Joignabilite::EMAIL_INTERDIT, Joignabilite::EMAIL_NON_VERIFIE]);
    $this->artisan('crm:joignabilite:calculer', ['--workspace' => $this->ws])->assertSuccessful();
    expect([rvpEtat($parOrga), rvpEtat($parProfil), rvpEtat($parCorbeille)])->toBe($lus); // même réponse que la commande
});

test('F9 — une adresse partagée par trop de fiches : la fiche du geste est toujours recalculée, le reste est plafonné et dit', function () {
    rvpFiches($this->ws, Joignabilite::EXTENSION_MAX + 1, 'contact@zz-masse.example.test');
    $id = rvpFiche($this->ws, 'ZZ MASSE', ['email_generic' => 'contact@zz-masse.example.test']);
    Log::spy();
    $trouvees = WorkspaceContext::run($this->ws, fn (): array => RecalculCible::trouver($this->ws, 'fiches', [(string) $id]));

    expect($trouvees)->toHaveCount(Joignabilite::EXTENSION_MAX + 1)->and($trouvees[0])->toBe($id);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $m, array $c): bool => $c === ['fiches' => 1, 'autres' => Joignabilite::EXTENSION_MAX + 1, 'plafond' => Joignabilite::EXTENSION_MAX]);
});

test('F9 — mise à l’écart d’une personne : rien n’est lu pour le recalcul pendant le geste, et l’état suit', function () {
    $id = rvpFiche($this->ws, 'ZZ ECART');
    $ada = F::contact($this->ws, $id, 'Ada', 'A', ['email' => 'ada@zz-ecart.example.test']);
    $personne = DB::table('personnes')->insertGetId(['workspace_id' => $this->ws, 'person_key' => 'zz-ecart', 'email' => 'contact@zz-ecart.example.test',
        'email_hash' => ListeSuppression::empreinte('contact@zz-ecart.example.test'), 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b']);
    $lues = [];
    DB::transaction(function () use ($ada, $personne, &$lues): void {
        DB::enableQueryLog();
        WorkspaceContext::run($this->ws, fn () => MiseAEcart::personnes([$personne], 'test'));
        WorkspaceContext::run($this->ws, fn () => MiseAEcart::contacts([$ada], 'test'));
        $lues = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
    });

    expect(array_filter($lues, static fn (string $q): bool => str_starts_with($q, 'select "') && preg_match('/from "(contacts|personnes)"/', $q) === 1))->toBe([])
        ->and(rvpEtat($id))->toBe(Joignabilite::EMAIL_INTERDIT);
});
