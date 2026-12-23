<?php

namespace Tests\Feature\Envoi\Conformite;

use App\Crm\Collecte\OppositionParCanal;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Models\User;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;

/**
 * Le registre affiché et l'export « preuve » portent AUSSI les inscriptions manuelles et importées
 * (`envoi_oppositions_registre`), pas seulement les désinscriptions par lien. Données fictives.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->espace = $this->espace(true);
    $this->proprio = $this->compte($this->espace, 'owner');
    $registre = app(RegistreOppositionManuel::class);
    $registre->inscrire($this->espace->id, 'adresse', 'paul@zz-man.example.invalid', 'Demande RGPD', 'test');
    $registre->inscrire($this->espace->id, 'domaine', 'zz-refus.example.invalid', 'Courrier reçu', 'test');
    $autre = $this->espace(true);
    $registre->inscrire($autre->id, 'domaine', 'zz-autre-espace.example.invalid', 'Courrier reçu', 'test');
});

test('une inscription manuelle apparaît dans le registre, masquée pour une adresse, et compte au résumé', function () {
    $json = $this->actingAs($this->proprio)->getJson('/api/v1/envoi/opposition')->assertOk()->json();

    expect($json['resume'])->toMatchArray(['total' => 2, 'ce_mois' => 2, 'ce_mois_par_lien' => 0, 'domaines_entiers' => 1])
        ->and($json['meta']['total'])->toBe(2)
        ->and(array_column($json['data'], 'source'))->toBe(['manuel', 'manuel'])
        ->and(array_column($json['data'], 'portee'))->toEqualCanonicalizing(['adresse', 'domaine']);
    foreach ($json['data'] as $ligne) {
        expect(ContratOpenApiEnvoi::ecarts('commun.yaml', 'Opposition', $ligne))->toBe([]);
    }
    expect(json_encode($json))->toContain('zz-refus.example.invalid')
        ->not->toContain('paul@')->not->toContain('zz-autre-espace');
});

test('recherche : adresse entière ou domaine ; sans le droit de voir les coordonnées, aucun résultat', function () {
    $q = fn (string $r) => $this->actingAs($this->proprio)->getJson('/api/v1/envoi/opposition?q=' . $r)->assertOk()->json('meta.total');
    expect($q('paul@zz-man.example.invalid'))->toBe(1)->and($q('zz-refus'))->toBe(1)->and($q('inconnu'))->toBe(0);

    $restreint = $this->compte($this->espace, 'viewer');
    setPermissionsTeamId($this->espace->id);
    $restreint->givePermissionTo('users.manage');
    $this->actingAs($restreint)->getJson('/api/v1/envoi/opposition?q=paul@zz-man.example.invalid')->assertOk()->assertJsonPath('meta.total', 0);
});

test('pagination : lien et manuel dans une seule suite', function () {
    $p2 = $this->actingAs($this->proprio)->getJson('/api/v1/envoi/opposition?par_page=1&page=2')->assertOk()->json();
    expect($p2['data'])->toHaveCount(1)->and($p2['meta'])->toMatchArray(['total' => 2, 'pages' => 2]);
});

test('l’export « preuve » porte les inscriptions manuelles de SON espace', function () {
    $corps = $this->actingAs($this->proprio)->get('/api/v1/envoi/opposition/export')->assertOk()->streamedContent();

    expect($corps)->toContain('paul@zz-man.example.invalid')->toContain('zz-refus.example.invalid')
        ->toContain('manuel')->not->toContain('zz-autre-espace');
});

test('le compteur des réglages compte aussi les inscriptions manuelles', function () {
    $this->actingAs($this->proprio)->getJson('/api/v1/envoi/reglages/apercu')->assertOk()->assertJsonPath('oppositions', 2);
});

/** Une ligne de portée « téléphone », comme l'écrit la mise à l'écart d'un numéro depuis une fiche. */
function numeroOppose(string $espace, string $numero = '+33612345678'): void
{
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 32));
    app(OppositionParCanal::class)->inscrireTelephone($espace, $numero, 'Demande par téléphone', 'test');
}

/** Une vraie désinscription par le lien d'un message, sans fiche au CRM. */
function desinscritParLien(string $espace): void
{
    config(['envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789', 'envoi.desinscription_validite_jours' => 30]);
    app(EnregistrerOpposition::class)->executer($espace, InscriptionsEnvoi::creer($espace, 'lien@zz-lien.example.invalid', 'business', null), 'page');
}

test('GET /envoi/desinscriptions ne rend QUE les désinscriptions par lien, jamais une inscription manuelle ni un numéro', function () {
    numeroOppose($this->espace->id);
    $lire = fn (string $q = '') => $this->actingAs($this->proprio)->getJson('/api/v1/envoi/desinscriptions' . $q)->assertOk()->json();
    expect($lire())->toMatchArray(['data' => [], 'meta' => ['page' => 1, 'par_page' => 25, 'total' => 0, 'pages' => 0]])
        ->and($lire('?q=paul@zz-man.example.invalid')['data'])->toBe([]);

    desinscritParLien($this->espace->id);
    $json = $lire();
    expect($json['meta']['total'])->toBe(1)->and($json['data'][0])->toMatchArray(['source' => 'lien', 'adresse' => null])
        ->and(ContratOpenApiEnvoi::ecarts('commun.yaml', 'Desinscription', $json['data'][0]))->toBe([])
        ->and(json_encode($json))->not->toContain('zz-man')->not->toContain('612345678');
    // Le registre, lui, porte les quatre, en une seule suite paginée.
    $this->getJson('/api/v1/envoi/opposition?par_page=3&page=2')->assertOk()->assertJsonPath('meta.total', 4)->assertJsonCount(1, 'data');
});

test('portée téléphone : conforme au contrat, numéro masqué comme un numéro, retrouvée par le numéro entier', function () {
    numeroOppose($this->espace->id);
    $ligne = collect($this->actingAs($this->proprio)->getJson('/api/v1/envoi/opposition')->assertOk()->json('data'))->firstWhere('portee', 'telephone');
    expect($ligne['valeur'])->toBe('+336******78')->and($ligne['motif'])->toBe('Demande par téléphone')
        ->and(ContratOpenApiEnvoi::ecarts('commun.yaml', 'Opposition', $ligne))->toBe([]);

    $q = fn (string $r) => $this->getJson('/api/v1/envoi/opposition?q=' . urlencode($r))->assertOk()->json('meta.total');
    expect($q('06 12 34 56 78'))->toBe(1)->and($q('+33612345678'))->toBe(1)->and($q('0699999999'))->toBe(0);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', null);
    expect($q('0612345678'))->toBe(0); // sans clé d'empreinte : pas de résultat, pas de panne
});

test('export : un numéro n\'est jamais dans la colonne Adresse ; masqué, il reste une preuve ; sans le droit, aucune adresse en clair', function () {
    numeroOppose($this->espace->id);
    $lignes = function (User $u): array {
        $csv = $this->actingAs($u)->get('/api/v1/envoi/opposition/export')->assertOk()->streamedContent();
        expect($csv)->not->toContain('612345678');

        return collect(explode("\n", trim($csv)))->map(fn (string $l): array => str_getcsv($l, escape: '\\'))->keyBy(1)->all();
    };
    $tout = $lignes($this->proprio);
    // « + » est préfixé par l'export : une cellule ne se lit jamais comme une formule.
    expect($tout['telephone'][2])->toBe('')->and(ltrim($tout['telephone'][3], "'"))->toBe('+336******78')->and($tout['adresse'][2])->toBe('paul@zz-man.example.invalid')
        ->and($tout['telephone'][0])->toStartWith('manuel-');

    $restreint = $this->compte($this->espace, 'viewer');
    setPermissionsTeamId($this->espace->id);
    $restreint->givePermissionTo('workspaces.manage', 'data.export');
    expect($lignes($restreint)['adresse'][2])->toBe('');
});
