<?php

/**
 * Nombres et filtres des petites listes : « À valider », apporteurs, prospects apporteurs. Données fictives.
 *
 *  - Les nombres ne sortent qu'avec `vue=fiches` ; sans les nouveaux paramètres, la réponse garde sa forme.
 *  - Le nombre d'une case est le total de la liste ouverte sur cette case.
 *  - La recherche de « À valider » ne retrouve que ce que la liste montre.
 *  - Un compte sans les coordonnées ne devine rien par un nombre.
 */

use App\Crm\ReseauApporteurs\Etape;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const PLN_VALIDER = '/api/v1/crm/reseau/a-valider';
const PLN_APPORTEURS = '/api/v1/crm/reseau-apporteurs';
const PLN_PROSPECTS = '/api/v1/prospects-apporteurs';

beforeEach(function (): void {
    $this->seed(PermissionsAndRolesSeeder::class);
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
});

/** L'espace principal et un compte : la file « À valider ». */
function plnFile(): string
{
    $ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    test()->actingAs(B::compte($ws));

    return $ws;
}

/** @return array<string, mixed> une ligne décidée porte qui et quand */
function plnRefusee(): array
{
    return ['statut' => 'refusee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()];
}

/** Un apporteur par étape donnée ; le compte lit l'espace du réseau. */
function plnApporteurs(string ...$etapes): void
{
    $axion = OriginesJeu::espace('axion-ia');
    $compte = OriginesJeu::utilisateur($axion->id, 'viewer', 'pln.viewer@example.invalid');
    $reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    OriginesJeu::rattacher($compte, $reseau, 'viewer');
    test()->actingAs($compte);
    foreach ($etapes as $i => $etape) {
        $statut = in_array($etape, ['actif', 'suspendu', 'termine'], true) ? $etape : 'en_attente';
        DB::table('reseau_apporteurs')->insert(['workspace_id' => $reseau, 'reference_externe' => 'zz-pln-' . $i, 'type' => 'societe',
            'statut' => $statut, 'etape' => $etape === Etape::NON_PRECISEE ? null : $etape]);
    }
}

/** @return array{0: string, 1: string} les deux sites, chacun avec une fiche encore là ; le premier en a aussi une disparue */
function plnProspects(string $role): array
{
    $ws = B::espace();
    test()->actingAs(B::compte($ws, $role));
    $sites = [(string) Str::uuid(), (string) Str::uuid()];
    foreach ($sites as $i => $site) {
        DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => "pln{$i}.exemple.test"]);
    }
    foreach ([[$sites[0], 'Alpha Test', null], [$sites[0], 'Beta Test', now()], [$sites[1], 'Gamma Test', null]] as $i => [$site, $nom, $absente]) {
        DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'url' => "https://exemple.test/agent/pln{$i}",
            'moteur' => 'http', 'nom' => $nom, 'telephone' => "+3319900003{$i}", 'absente_depuis' => $absente]);
    }

    return $sites;
}

// ── À valider ───────────────────────────────────────────────────────────────

it('à valider : sans vue=fiches la réponse garde sa forme ; avec, un nombre par statut', function (): void {
    $ws = plnFile();
    B::file($ws);
    B::file($ws, ['statut' => 'a_arbitrer']);
    B::file($ws, plnRefusee());

    expect(array_keys($this->getJson(PLN_VALIDER)->assertOk()->json('meta')))->toBe(['total', 'per_page', 'page']);

    $r = $this->getJson(PLN_VALIDER . '?vue=fiches')->assertOk();
    expect($r->json('meta.par_statut'))->toBe(['a_valider' => 1, 'a_arbitrer' => 1, 'validee' => 0, 'refusee' => 1, 'opposee' => 0, 'remplacee' => 0, 'annulee' => 0, 'effacee' => 0])
        ->and($r->json('meta.total'))->toBe(2);
    foreach (['a_arbitrer' => 1, 'refusee' => 1] as $statut => $n) {
        expect($this->getJson(PLN_VALIDER . "?statut={$statut}")->json('meta.total'))->toBe($n);
    }
    $this->getJson(PLN_VALIDER . '?vue=tout')->assertStatus(422);
});

it('à valider : q cherche la personne ou l\'entreprise, dans les lignes en attente seulement', function (): void {
    $ws = plnFile();
    $a = B::file($ws, [], ['prenom' => 'Camille', 'nom' => 'Trouvable']);
    $b = B::file($ws, ['statut' => 'a_arbitrer'], null, ['denomination' => 'Atelier Fictif SAS']);
    B::file($ws, plnRefusee(), ['prenom' => 'Camille', 'nom' => 'Trouvable']);
    B::file($ws);

    $ids = fn (string $requete): array => $this->getJson(PLN_VALIDER . $requete)->assertOk()->json('data.*.id');
    expect($ids('?q=camille%20trouv'))->toBe([$a])
        ->and($ids('?q=atelier%20fictif'))->toBe([$b])
        ->and($ids('?q=trouvable&statut=refusee'))->toBe([])
        ->and($ids('?q=personne-inconnue'))->toBe([])
        ->and($this->getJson(PLN_VALIDER . '?q=trouvable')->json('meta.total'))->toBe(1);
});

it('à valider : q ne retrouve ni une adresse ni un numéro', function (): void {
    $ws = plnFile();
    B::file($ws);

    foreach (['jeanne@exemple.test', '0600000000'] as $coordonnee) {
        expect($this->getJson(PLN_VALIDER . '?q=' . urlencode($coordonnee))->assertOk()->json('meta.total'))->toBe(0);
    }
});

it('à valider : q ignore accents, ordre des mots et tirets ; une saisie sans lettre ni chiffre ne trouve rien', function (): void {
    $ws = plnFile();
    $a = B::file($ws, [], ['prenom' => 'Hélène', 'nom' => 'Fictive']);
    $b = B::file($ws, [], ['prenom' => 'Jean-Pierre', 'nom' => 'Inventé']);
    $c = B::file($ws, [], null, ['denomination' => 'Société Éclair-Test']);

    $ids = fn (string $mot): array => $this->getJson(PLN_VALIDER . '?q=' . urlencode($mot))->assertOk()->json('data.*.id');
    expect($ids('Helene'))->toBe([$a])
        ->and($ids('fictive helene'))->toBe([$a])
        ->and($ids('Jean Pierre'))->toBe([$b])
        ->and($ids('ECLAIR test societe'))->toBe([$c])
        ->and($ids('helene invente'))->toBe([])
        ->and($ids('-- !'))->toBe([]);
});

it('à valider : par_statut et q ne sortent pas de l\'espace', function (): void {
    $ws = plnFile();
    $a = B::file($ws, [], ['prenom' => 'Camille', 'nom' => 'Cloisonnée']);
    $autre = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'zz-autre', 'name' => 'Autre', 'settings' => []])->id;
    B::file($autre, [], ['prenom' => 'Camille', 'nom' => 'Cloisonnée']);
    B::file($autre, plnRefusee());

    $r = $this->getJson(PLN_VALIDER . '?vue=fiches&q=cloisonnee')->assertOk();
    expect($r->json('data.*.id'))->toBe([$a])
        ->and($r->json('meta.total'))->toBe(1)
        ->and(array_filter($r->json('meta.par_statut')))->toBe(['a_valider' => 1]);
});

it('à valider : une personne écartée à sa demande reste introuvable par q', function (): void {
    $ws = plnFile();
    $id = B::file($ws, [], ['prenom' => 'Camille', 'nom' => 'Ecartée']);
    $total = fn (string $mot): int => $this->getJson(PLN_VALIDER . '?q=' . urlencode($mot))->assertOk()->json('meta.total');
    expect($total('camille ecartee'))->toBe(1);

    $charge = json_decode((string) B::dans($ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->value('charge')), true);
    $charge[TransmissionsDuDemandeur::MARQUE] = ['le' => now()->toDateString(), 'motif' => 'effacement', 'versions' => [0]];
    B::dans($ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update(['charge' => json_encode($charge)]));

    expect($total('camille ecartee'))->toBe(0)
        ->and($total('exemple sas'))->toBe(0);
});

// ── Apporteurs ──────────────────────────────────────────────────────────────

it('apporteurs : chaque groupe rend la somme de ses étapes', function (): void {
    plnApporteurs('actif', 'suspendu', 'termine', 'prospect', 'rendez_vous', Etape::NON_PRECISEE, 'sans_suite');

    $groupes = ['sous_contrat' => ['actif', 'suspendu'], 'termines' => ['termine'], 'pas_signe' => ['prospect', 'rendez_vous', 'contrat_envoye', 'contrat_signe', Etape::NON_PRECISEE]];
    foreach ($groupes as $groupe => $etapes) {
        $r = $this->getJson(PLN_APPORTEURS . "?groupe={$groupe}")->assertOk();
        $attendu = array_sum(array_intersect_key($r->json('meta.par_etape'), array_flip($etapes)));
        expect($r->json('meta.total'))->toBe($attendu)->and($attendu)->toBeGreaterThan(0)
            ->and(array_diff($r->json('data.*.etape'), $etapes))->toBe([])
            // Les nombres des autres cases ne changent pas quand une case est choisie.
            ->and($r->json('meta.par_etape'))->toBe($this->getJson(PLN_APPORTEURS)->json('meta.par_etape'));
    }
    expect($this->getJson(PLN_APPORTEURS)->json('meta.total'))->toBe(7);
    $this->getJson(PLN_APPORTEURS . '?groupe=sans_suite')->assertStatus(422);
});

// ── Prospects apporteurs ────────────────────────────────────────────────────

it('prospects : présents et absents suivent la recherche et le site, jamais la case choisie', function (): void {
    [$premier] = plnProspects('owner');

    expect(array_keys($this->getJson(PLN_PROSPECTS)->assertOk()->json()))->toBe(['data', 'sites', 'page', 'limite', 'total', 'a_decider']);

    $nombres = function (string $requete): array {
        $r = $this->getJson(PLN_PROSPECTS . "?vue=fiches{$requete}")->assertOk();

        return [$r->json('presents'), $r->json('absents'), $r->json('total')];
    };
    expect($nombres(''))->toBe([2, 1, 3])
        ->and($nombres('&presence=absent'))->toBe([2, 1, 1])
        ->and($nombres('&presence=present'))->toBe([2, 1, 2])
        ->and($nombres("&site_id={$premier}"))->toBe([1, 1, 2])
        ->and($nombres('&q=gamma'))->toBe([1, 0, 1]);
});

it('prospects : un compte sans les coordonnées ne devine aucun numéro par un nombre', function (): void {
    plnProspects('viewer');

    $r = $this->getJson(PLN_PROSPECTS . '?vue=fiches&q=' . urlencode('+33199000030'))->assertOk();
    expect([$r->json('presents'), $r->json('absents'), $r->json('total')])->toBe([0, 0, 0]);
});
