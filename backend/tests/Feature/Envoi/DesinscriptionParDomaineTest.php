<?php

/**
 * ENV-L1-DESINSC (lot 1.c) — liens de désinscription par domaine d'envoi. Données FICTIVES (`*.example.test`).
 * Aucun réseau, aucun envoi réel.
 */

use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const PARDOM_ADRESSE = 'personne@zz-pardom.example.invalid';
const PARDOM_DOMAINE = 'zz-envoi.example.test';

function pardomDomaine(string $ws, string $nom): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01']));
}

function pardomOppositions(string $ws): int
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_oppositions')->count());
}

beforeEach(function () {
    config([
        'envoi.cle_desinscription' => str_repeat('k', 40),
        'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.desinscription_par_domaine' => true,
        'envoi.desinscription_prefixe' => 'lien',
    ]);
    $this->ws = F::espace('zz-pardom');
    pardomDomaine($this->ws, PARDOM_DOMAINE);
    $this->ref = InscriptionsEnvoi::creer($this->ws, PARDOM_ADRESSE);
    $this->chemin = '/desinscription/' . JetonDesinscription::emettre($this->ws, $this->ref);
});

afterEach(fn () => WorkspaceContext::clear());

test('interrupteur faux par défaut : lien inchangé, domaine ignoré, aucun contrôle d’hôte', function () {
    expect((require base_path('config/envoi.php'))['desinscription_par_domaine'])->toBeFalse();

    config(['envoi.desinscription_par_domaine' => false]);
    expect(JetonDesinscription::url($this->ws, $this->ref, PARDOM_DOMAINE))->toStartWith('https://app.example.test/desinscription/v1.')
        ->and(JetonDesinscription::url($this->ws, $this->ref, 'zz-inconnu.example.test'))->toStartWith('https://app.example.test/');
    $this->get('https://zz-autre.example.test' . $this->chemin)->assertOk();
});

test('interrupteur vrai : lien sur <préfixe>.<domaine d’envoi>, domaine hors liste refusé', function () {
    expect(JetonDesinscription::url($this->ws, $this->ref, PARDOM_DOMAINE))->toStartWith('https://lien.' . PARDOM_DOMAINE . '/desinscription/v1.')
        ->and(fn () => JetonDesinscription::url($this->ws, $this->ref, 'zz-inconnu.example.test'))->toThrow(RuntimeException::class)
        // Sans domaine : l'hôte configuré, comme avant.
        ->and(JetonDesinscription::url($this->ws, $this->ref))->toStartWith('https://app.example.test/');
});

test('préfixe invalide : aucun lien émis, les hôtes app et api restent servis', function (string $prefixe) {
    config(['envoi.desinscription_prefixe' => $prefixe]);

    expect(fn () => JetonDesinscription::url($this->ws, $this->ref, PARDOM_DOMAINE))->toThrow(RuntimeException::class);
    $this->get('https://app.example.test' . $this->chemin)->assertOk();
})->with(['', 'a.b', 'lien/', '-lien']);

test('hôtes acceptés : app, api et le domaine listé, en GET comme en POST', function (string $hote) {
    $this->get("https://{$hote}" . $this->chemin)->assertOk();
    $this->post("https://{$hote}" . $this->chemin, ['List-Unsubscribe' => 'One-Click'])->assertOk();

    expect(pardomOppositions($this->ws))->toBe(1);
})->with(['app.example.test', 'api.example.test', 'lien.zz-envoi.example.test', 'LIEN.ZZ-Envoi.example.test']);

test('hôte hors liste : même refus 404 que pour un jeton invalide, aucune écriture', function (string $hote) {
    $autre = F::espace('zz-pardom-b');
    pardomDomaine($autre, 'zz-autre-espace.example.test');
    $reference = $this->get('https://app.example.test/desinscription/n-importe-quoi')->getContent();

    foreach (['get', 'post'] as $methode) {
        $r = $this->{$methode}("https://{$hote}" . $this->chemin);
        $r->assertNotFound();
        expect($r->getContent())->toBe($reference);
    }
    expect(pardomOppositions($this->ws))->toBe(0)
        ->and(ListeSuppression::estSupprimee(PARDOM_ADRESSE))->toBeFalse();
})->with([
    'domaine inconnu' => ['lien.zz-inconnu.example.test'],
    'domaine d’un autre espace' => ['lien.zz-autre-espace.example.test'],
    'domaine nu' => [PARDOM_DOMAINE],
    'autre préfixe' => ['www.zz-envoi.example.test'],
    'sous-niveau' => ['x.lien.zz-envoi.example.test'],
]);

test('l’opposition faite sur un domaine est GLOBALE', function () {
    $this->post('https://lien.' . PARDOM_DOMAINE . $this->chemin)->assertOk();

    expect(ListeSuppression::estSupprimee(PARDOM_ADRESSE))->toBeTrue();
});

test('domaine retiré (liste noire, sans flux) ou interrupteur rééteint : le lien déjà envoyé reste valide', function (bool $interrupteur) {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->where('nom', PARDOM_DOMAINE)->update(['liste_noire' => true, 'flux' => null]));
    config(['envoi.desinscription_par_domaine' => $interrupteur]);

    $this->post('https://lien.' . PARDOM_DOMAINE . $this->chemin)->assertOk();
    expect(pardomOppositions($this->ws))->toBe(1);
})->with([true, false]);

test('la garde d’hôte ne touche aucune autre route', function () {
    $this->get('https://zz-inconnu.example.test/')->assertOk();
    $this->get('https://zz-inconnu.example.test/up')->assertOk();
});

test('le message de séquence porte le lien sur le domaine de l’expéditeur', function () {
    WorkspaceContext::set($this->ws);
    app(DepotReglages::class)->enregistrerIdentite($this->ws, [
        'raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
        'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).',
    ], 'test');
    DB::table('envoi_boites')->insert([
        'workspace_id' => $this->ws, 'adresse' => 'contact@' . PARDOM_DOMAINE, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x',
    ]);

    $brut = app(SourceExpeditionDb::class)->composeurPour($this->ws)->composer(new DemandeComposition(
        $this->ws,
        'dest@client.example.test',
        'contact@' . PARDOM_DOMAINE,
        'Sujet test',
        'Corps test.',
        '<abc@' . PARDOM_DOMAINE . '>',
        null,
        [],
    ));

    expect(preg_replace('/\r\n[ \t]+/', ' ', $brut))->toContain('List-Unsubscribe: <https://lien.' . PARDOM_DOMAINE . '/desinscription/v1.');
});
