<?php

use App\Crm\Collecte\AlertesCollecte;
use App\Jobs\PassageRecetteJob;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-16 — alertes des robots de collecte (0 fiche sur 3 passages, refus > 20 %, recette à réparer).
 * Le canal est remplacé par un enregistreur : aucun envoi réel, aucun réseau. Données inventées (exemple.test).
 */
uses(TestCase::class, RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array{0: string, 1: string} */
function acEspaceEtSite(): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ac-' . Str::random(8), 'name' => 'Ac'])->id;
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $e, 'domaine' => 'alerte.exemple.test', 'statut' => 'actif']);

    return [$e, $s];
}

/** Un passage réel clos, `$minute` minutes après le début du jour figé. @param array<string, int> $compteurs */
function acPassage(string $e, string $s, int $minute, string $issue = 'reussi', array $compteurs = [], string $mode = 'reel'): string
{
    $id = (string) Str::uuid();
    $debut = Carbon::parse('2026-12-10 08:00:00', 'UTC')->addMinutes($minute);
    DB::table('collecte_passages')->insert([
        'id' => $id, 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s, 'mode' => $mode, 'declencheur' => 'planifie',
        'debut_le' => $debut, 'fin_le' => $debut->copy()->addMinute(), 'issue' => $issue, 'compteurs' => json_encode($compteurs, JSON_FORCE_OBJECT),
        'motif_arret' => $issue === 'arrete_recette_cassee' ? 'recette_a_reparer' : null,
    ]);

    return $id;
}

/** @return array{0: AlertesCollecte, 1: ArrayObject<int, string>} */
function acAlertes(): array
{
    $vues = new ArrayObject;

    return [new AlertesCollecte(function (string $titre, string $corps) use ($vues): bool {
        $vues[] = $titre . ' | ' . $corps;

        return true;
    }), $vues];
}

test('1 trois passages vides : UNE alerte à la troisième, pas de répétition, une fiche remet le compte à zéro', function () {
    [$e, $s] = acEspaceEtSite();
    [$alertes, $vues] = acAlertes();

    $p1 = acPassage($e, $s, 0, 'reussi', ['requetes' => 4, 'fiches' => 0]);
    expect($alertes->apresPassage($e, $p1))->toBe([]);
    $p2 = acPassage($e, $s, 10, 'echec', ['requetes' => 4, 'fiches' => 0]);
    expect($alertes->apresPassage($e, $p2))->toBe([]);
    $p3 = acPassage($e, $s, 20, 'reussi', ['requetes' => 4, 'fiches' => 0]);
    expect($alertes->apresPassage($e, $p3))->toBe(['Collecte : 0 fiche sur 3 passages — alerte.exemple.test']);
    expect($vues)->toHaveCount(1);

    $p4 = acPassage($e, $s, 30, 'reussi', ['requetes' => 4, 'fiches' => 0]);
    expect($alertes->apresPassage($e, $p4))->toBe([]); // la série dure : pas de nouvelle alerte
    $p5 = acPassage($e, $s, 40, 'reussi', ['requetes' => 4, 'fiches' => 12]);
    expect($alertes->apresPassage($e, $p5))->toBe([]);
    foreach ([50, 60] as $m) {
        expect($alertes->apresPassage($e, acPassage($e, $s, $m, 'reussi', ['fiches' => 0])))->toBe([]);
    }
    expect($alertes->apresPassage($e, acPassage($e, $s, 70, 'reussi', ['fiches' => 0])))->toHaveCount(1); // nouvelle série de trois
    expect($vues)->toHaveCount(2);
});

test('2 deux passages vides seulement, un passage en pause ou un essai : aucune alerte', function () {
    [$e, $s] = acEspaceEtSite();
    [$alertes, $vues] = acAlertes();
    acPassage($e, $s, 0, 'reussi', ['fiches' => 0]);
    acPassage($e, $s, 5, 'reussi', ['fiches' => 0], 'essai'); // un essai ne compte pas
    $p2 = acPassage($e, $s, 10, 'reussi', ['fiches' => 0]);
    expect($alertes->apresPassage($e, $p2))->toBe([]);
    $pause = acPassage($e, $s, 20, 'pause', ['fiches' => 0]);
    expect($alertes->apresPassage($e, $pause))->toBe([])->and($vues)->toHaveCount(0);
});

test('3 refus au-dessus de 20 % : une alerte ; au plus 20 % ou échantillon trop court : rien', function () {
    [$e, $s] = acEspaceEtSite();
    [$alertes, $vues] = acAlertes();
    expect($alertes->apresPassage($e, acPassage($e, $s, 0, 'reussi', ['requetes' => 10, 'refus' => 3, 'fiches' => 5])))->toBe(['Collecte : refus > 20 % — alerte.exemple.test']);
    expect($alertes->apresPassage($e, acPassage($e, $s, 10, 'reussi', ['requetes' => 10, 'refus' => 2, 'fiches' => 5])))->toBe([]);
    expect($alertes->apresPassage($e, acPassage($e, $s, 20, 'arrete_refus_site', ['requetes' => 9, 'refus' => 9, 'fiches' => 1])))->toBe([]);
    expect($vues)->toHaveCount(1);
});

test('4 recette à réparer : une alerte par passage arrêté pour casse', function () {
    [$e, $s] = acEspaceEtSite();
    [$alertes, $vues] = acAlertes();
    $p = acPassage($e, $s, 0, 'arrete_recette_cassee', ['requetes' => 5, 'fiches' => 3]);
    expect($alertes->apresPassage($e, $p))->toBe(['Collecte : recette à réparer — alerte.exemple.test']);
    expect($vues[0])->toContain('recette_a_reparer');
});

test('5 aucune donnée personnelle dans le texte, un autre espace est ignoré, une panne du canal ne casse rien', function () {
    [$e, $s] = acEspaceEtSite();
    [$alertes, $vues] = acAlertes();
    $alertes->apresPassage($e, acPassage($e, $s, 0, 'arrete_recette_cassee', ['requetes' => 10, 'refus' => 9]));
    foreach ($vues as $v) {
        expect($v)->not->toContain('@');
    }
    [$autre] = acEspaceEtSite();
    $p = acPassage($e, $s, 10, 'arrete_recette_cassee');
    expect($alertes->apresPassage($autre, $p))->toBe([]);

    $casse = new AlertesCollecte(static fn () => throw new RuntimeException('canal en panne'));
    expect($casse->apresPassage($e, $p))->toBe([]);
});

test('6 le passage réel qui se clôt en recette cassée déclenche l\'alerte (journal), sans rien casser', function () {
    config(['collecte.sites_reel_enabled' => true, 'alertes.actif' => false]);
    [$e, $s] = acEspaceEtSite(); // aucune recette : le passage s'arrête « recette absente »
    $p = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $p, 'workspace_id' => $e, 'systeme' => 'sites', 'site_id' => $s, 'mode' => 'reel', 'declencheur' => 'ecran']);
    Log::spy();
    (new PassageRecetteJob($s, $p, 'ecran'))->pourEspace($e)->handle();
    expect(DB::table('collecte_passages')->where('id', $p)->value('issue'))->toBe('arrete_recette_cassee');
    Log::shouldHaveReceived('critical')->withArgs(fn ($m) => str_contains((string) $m, 'recette à réparer'))->once();
});
