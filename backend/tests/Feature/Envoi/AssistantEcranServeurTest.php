<?php

namespace Tests\Feature\Envoi;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;

/**
 * L'assistant entier contre les vraies règles du serveur : les corps rejoués sont ceux que l'écran envoie (fixture partagée avec
 * `frontend/tests/screens/envoi/AssistantDeBoutEnBout.test.tsx`). Aucune saisie ne se perd en silence : relue telle quelle, ou refusée.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const AES = '/api/v1/envoi/brouillons';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-12 09:00:00', 'UTC'));   // le « maintenant » du test d'écran : les dates de la fixture restent à venir
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    $this->actingAs($this->owner);
    $r = $this->postJson(AES, ['nom' => 'Essai'])->assertCreated();
    $this->id = $r->json('id');
});
afterEach(fn () => Carbon::setTestNow());

/** @param array<string, mixed> $corps */
function aesEtape(int $etape, array $corps)
{
    $version = test()->getJson(AES . '/' . test()->id)->assertOk()->json('version');

    return test()->putJson(AES . '/' . test()->id . "/etapes/{$etape}", $corps, ['If-Match' => (string) $version]);
}

/** @return array<string, mixed> */
function aesContenu(): array
{
    $r = test()->getJson(AES . '/' . test()->id)->assertOk();
    expect(ContratOpenApiEnvoi::ecarts('creation.yaml', 'Brouillon', $r->json()))->toBe([]);

    return $r->json('contenu');
}

/** @return array<string, string> état par code de contrôle */
function aesControles(): array
{
    return array_column(test()->getJson(AES . '/' . test()->id . '/controles')->assertOk()->json('controles'), 'etat', 'code');
}

test('chaque étape envoyée par l’écran est acceptée, puis relue telle quelle', function () {
    $jeu = json_decode((string) file_get_contents(base_path('tests/fixtures/envoi/assistant-ecran.json')), true, 512, JSON_THROW_ON_ERROR);
    expect($this->getJson('/api/v1/envoi/creation/contexte')->assertOk()->json('capacites'))->toBe($jeu['capacites']);
    $attendu = [];
    foreach ($jeu['etapes'] as ['etape' => $etape, 'corps' => $corps]) {
        if (isset($corps['nom_campagne'])) {   // clé renommée dans le fichier seulement (voir son `lisez_moi`)
            $corps['nom'] = $corps['nom_campagne'];
            unset($corps['nom_campagne']);
        }
        aesEtape($etape, $corps)->assertOk();
        $attendu = array_filter([...$attendu, ...$corps], static fn ($v): bool => $v !== null);
        $lu = aesContenu();
        expect($this->getJson(AES . "/{$this->id}")->json('etape_courante'))->toBe($etape);   // on rouvre là où l'on était
        unset($lu['cible']['origine']);
        ksort($lu);
        ksort($attendu);
        expect($lu)->toEqual($attendu);
    }
});

test('étape 3 : date et fenêtre relues ; date effacée ou départ immédiat = plus de date gardée en douce', function () {
    $depart = ['depart_immediat' => false, 'debut_le' => '2027-01-20T13:30:00.000Z', 'jours' => ['lun', 'mar'], 'heures' => ['de' => '10:00', 'a' => '16:00']];
    aesEtape(3, $depart)->assertOk();
    expect(array_intersect_key(aesContenu(), $depart))->toEqual($depart)->and(aesControles())->not->toHaveKey('depart_a_choisir');

    aesEtape(3, ['debut_le' => null] + $depart)->assertOk();
    expect(aesContenu())->not->toHaveKey('debut_le')
        ->and(aesControles()['depart_a_choisir'])->toBe('bloquant');   // sinon la préparation prendrait « maintenant »

    aesEtape(3, $depart)->assertOk();
    aesEtape(3, ['depart_immediat' => true])->assertOk();
    expect(aesContenu())->not->toHaveKey('debut_le')->toMatchArray(['depart_immediat' => true])
        ->and(aesControles())->not->toHaveKey('depart_a_choisir');
});

test('étape 3 : programmation invalide refusée, rien n’est écrit', function (array $corps) {
    aesEtape(3, $corps)->assertStatus(422);
    expect(aesContenu())->toBe([]);
})->with([
    'jour inconnu' => [['jours' => ['lundi']]],
    'heure mal écrite' => [['heures' => ['de' => '9h', 'a' => '17:00']]],
    'date illisible' => [['debut_le' => 'bientôt']],
    'départ non booléen' => [['depart_immediat' => 'oui']],
]);

test('un réglage envoyé à une autre étape que la sienne est refusé, jamais ignoré', function (int $etape, array $corps) {
    aesEtape($etape, $corps)->assertStatus(422)->assertJsonPath('error', 'validation');
    expect(aesContenu())->toBe([]);
})->with([
    'date à l’étape 4' => [4, ['debut_le' => '2027-01-20T13:30:00.000Z']],
    'message à l’étape 3' => [3, ['jours' => ['lun'], 'sequence' => []]],
    'clé inconnue' => [2, ['couleur' => 'bleu']],
]);

test('valeurs vides relues comme saisies : repli et période du réseau restent conformes au contrat', function () {
    $sequence = [['etape' => 1, 'message_id' => (string) Str::uuid(), 'delai_jours' => 0]];
    aesEtape(2, ['sequence' => $sequence, 'repli' => ['ville' => '', 'lien_rdv' => 'https://rdv.example.test']])->assertOk();
    expect(aesContenu()['repli'])->toEqual(['ville' => '', 'lien_rdv' => 'https://rdv.example.test']);
    $brut = aesEtape(2, ['sequence' => $sequence, 'repli' => []])->assertOk()->getContent();
    expect($brut)->toContain('"repli":{}');

    aesEtape(1, ['reseau' => ['public' => 'apporteurs', 'criteres' => [], 'periode' => ['du' => '2027-01-01', 'au' => ''], 'texte' => '']])->assertOk();
    expect(aesContenu()['reseau']['periode'])->toEqual(['du' => '2027-01-01', 'au' => '']);
});

test('code : la version lue est vérifiée quand elle est envoyée (409, aucun code, brouillon inchangé)', function () {
    config(['envoi.cles_codes_campagne' => ['1' => 'cle-de-test-seulement-0123456789abcdef'], 'envoi.cle_codes_campagne_version' => 1]);
    aesEtape(3, ['depart_immediat' => true])->assertOk();
    $this->postJson(AES . "/{$this->id}/validation/code", [], ['If-Match' => '1'])->assertStatus(409)->assertJsonPath('error', 'conflit_version');
    expect(DB::table('envoi_campagne_codes')->where('campagne_id', $this->id)->count())->toBe(0)
        ->and(DB::table('envoi_campagnes')->where('id', $this->id)->value('statut'))->toBe('brouillon');
    // À jour : la demande va plus loin (ici, refusée par les contrôles : aucune cible).
    $this->postJson(AES . "/{$this->id}/validation/code", [], ['If-Match' => '2'])->assertStatus(422)->assertJsonPath('error', 'controles_bloquants');
});
