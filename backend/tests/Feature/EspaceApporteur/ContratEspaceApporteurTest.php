<?php

/*
 * V4-04 — le contrat `docs/contrats/espace-apporteur-v1.json` et les VRAIES réponses de l'annuaire. Données fictives.
 */

use App\Crm\EspaceApporteur\Annuaire;
use App\Crm\EspaceApporteur\DemandeRecherche;
use App\Crm\EspaceApporteur\NomsDePersonnes;
use App\Support\EspaceApporteur\VoisinsDepartements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ValidateurSchema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const V404_RACINE = '/api/internal/espace-apporteur/v1/entreprises/';

afterEach(fn () => Carbon::setTestNow());

beforeEach(function () {
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'V404', 'slug' => 'v404-' . substr($ws, 0, 8)]);
    config([
        'crm.espace_apporteur.mode' => 'actif',
        'crm.espace_apporteur.entrant_secrets' => 'k1:' . hash('sha256', 'v404'),
        'crm.ingest.business_workspace' => 'v404-' . substr($ws, 0, 8),
        'crm.ingest.replay_store' => 'array',
        'crm.provenance_tiers.cle_empreinte_telephone' => hash('sha256', 'v404-telephone'),
    ]);
    $commun = ['workspace_id' => $ws, 'legal_form' => '5710', 'naf' => '62.01Z'];
    DB::table('companies')->insert($commun + ['siren' => '100000009', 'siret' => '10000000900017', 'denomination' => 'SOCIETE FICTIVE', 'enseigne' => 'Fictive',
        'department_code' => '38', 'insee' => '38185', 'city' => 'Grenoble', 'sector_main' => 'numerique_telecoms', 'effectif_range' => '11',
        'website' => 'https://www.societe.example', 'metadata' => '{"date_creation":"2015-03-02"}']);
    DB::table('companies')->insert($commun + ['siren' => '200000008', 'denomination' => 'PRESQUE VIDE FICTIVE']);
});

function v404Contrat(): stdClass
{
    $brut = file_get_contents(base_path('../docs/contrats/espace-apporteur-v1.json'));

    return json_decode((string) $brut, false, 64, JSON_THROW_ON_ERROR);
}

/** @return list<string> */
function v404Ecarts(string $definition, mixed $valeur): array
{
    $v = new ValidateurSchema(v404Contrat());

    return $v->ecarts($valeur, $v->definition('#/$defs/' . $definition));
}

function v404Appeler(string $geste, mixed $corps): TestResponse
{
    $corps = (string) json_encode($corps);
    [$ts, $nonce, $chemin] = [(string) time(), (string) Str::uuid(), V404_RACINE . $geste];

    return test()->call('POST', $chemin, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_ESPACE_KID' => 'k1', 'HTTP_X_ESPACE_TIMESTAMP' => $ts, 'HTTP_X_ESPACE_NONCE' => $nonce,
        'HTTP_X_ESPACE_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST {$chemin}.{$nonce}.{$corps}", hash('sha256', 'v404')),
    ], $corps);
}

test('V4-04 — tous les exemples du contrat passent leur schéma', function () {
    $exemples = v404Contrat()->exemples;
    expect($exemples)->not->toBeEmpty();
    foreach ($exemples as $e) {
        expect(v404Ecarts($e->definition, $e->corps))->toBe([], $e->titre);
    }
    expect(array_unique(array_column($exemples, 'definition')))->toEqualCanonicalizing(array_values(array_diff(array_keys(get_object_vars(v404Contrat()->{'$defs'})), ['entreprise'])));
});

test('V4-04 — chaque demande d’exemple est acceptée par l’API, et sa vraie réponse passe le schéma', function () {
    foreach (v404Contrat()->exemples as $e) {
        if (! str_ends_with($e->definition, '_demande')) {
            continue;
        }
        $geste = str_replace('_demande', '', $e->definition);
        $r = v404Appeler($geste, $e->corps);
        expect($r->status())->toBe(200, $e->titre)
            ->and(v404Ecarts($geste . '_reponse', json_decode((string) $r->getContent())))->toBe([], $e->titre);
    }
});

test('V4-04 — fiche complète, fiche presque vide et dernière page passent le schéma', function () {
    $r = json_decode((string) v404Appeler('recherche', ['filtres' => ['naf' => ['62.01Z']]])->getContent());
    expect($r->entreprises)->toHaveCount(2)->and($r->entreprises[0]->siret)->toBeNull()
        ->and(v404Ecarts('recherche_reponse', $r))->toBe([])
        ->and(v404Ecarts('recherche_reponse', json_decode((string) v404Appeler('recherche', ['filtres' => ['naf' => ['62.01Z']], 'page' => 25])->getContent())))->toBe([]);
});

test('V4-04 — les vraies erreurs passent le schéma', function () {
    Carbon::setTestNow(Carbon::now());
    $erreurs = [v404Appeler('recherche', ['x' => 1]), v404Appeler('recherche', ['filtres' => new stdClass]), v404Appeler('fiche', ['siret' => '1'])];
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    DB::table('companies')->update(['phone' => '0199000001']);
    $erreurs[] = v404Appeler('recherche', ['filtres' => ['naf' => ['62.01Z']]]);
    foreach (range(1, 16) as $i) {
        v404Appeler('fiche', ['siret' => '1']);
    }
    $erreurs[] = v404Appeler('fiche', ['siret' => '1']);

    expect(array_map(fn (TestResponse $r): int => $r->status(), $erreurs))->toBe([400, 400, 400, 503, 429])
        ->and(array_map(fn (TestResponse $r) => $r->json('erreur'), $erreurs))->toBe(['requete_invalide', 'filtre_requis', 'requete_invalide', 'indisponible', 'debit_depasse']);
    foreach ($erreurs as $r) {
        expect(v404Ecarts('erreur', json_decode((string) $r->getContent())))->toBe([]);
    }
});

test('V4-04 — le schéma refuse un champ en trop, un champ manquant et un champ de personne', function () {
    $r = json_decode((string) v404Appeler('fiche', ['siret' => '10000000900017'])->assertOk()->getContent());
    expect(v404Ecarts('fiche_reponse', $r))->toBe([]);
    $trop = clone $r;
    $trop->telephone = '0199000001';
    $manque = clone $r;
    unset($manque->naf);

    expect(v404Ecarts('fiche_reponse', $trop))->not->toBe([])->and(v404Ecarts('fiche_reponse', $manque))->not->toBe([])
        ->and(v404Ecarts('recherche_demande', (object) ['filtres' => new stdClass, 'ref_apporteur' => 'x']))->not->toBe([]);
});

test('V4-04 — les bornes du contrat sont celles du code', function () {
    $d = v404Contrat()->{'$defs'};
    $f = $d->recherche_demande->properties->filtres->properties;
    foreach (DemandeRecherche::LISTES_MAX as $nom => $max) {
        expect($f->{$nom}->maxItems)->toBe($max);
    }
    expect($f->tranches_effectif->items->enum)->toBe(DemandeRecherche::TRANCHES)
        ->and($f->texte->maxLength)->toBe(DemandeRecherche::TEXTE_MAX)
        ->and($d->recherche_demande->properties->page->maximum)->toBe(DemandeRecherche::PAGE_MAX)
        ->and($d->recherche_reponse->properties->par_page->const)->toBe(Annuaire::PAR_PAGE)
        ->and($d->recherche_reponse->properties->total_borne->maximum)->toBe(Annuaire::TOTAL_MAX);
});

test('V4-04 — le contrat admet exactement les départements que l’API connaît', function () {
    $d = v404Contrat()->{'$defs'}->recherche_demande->properties;
    $essais = [...array_map(fn (int $n): string => sprintf('%02d', $n), range(0, 99)), '2A', '2B', '2C', '2a', ...array_map('strval', range(960, 999))];
    foreach ([$d->departement_reference->pattern, $d->filtres->properties->departements->items->pattern] as $motif) {
        expect(array_values(array_filter($essais, fn (string $c): bool => preg_match('/' . $motif . '/D', $c) === 1)))->toEqualCanonicalizing(VoisinsDepartements::codes());
    }
});

test('V4-04 — une dénomination masquée passe le schéma, et son libellé est celui du contrat', function () {
    $fiche = DB::table('companies')->where('siren', '100000009')->sole();
    DB::table('contacts')->insert(['workspace_id' => $fiche->workspace_id, 'company_id' => $fiche->id, 'last_name' => 'Fictive']);
    $r = json_decode((string) v404Appeler('fiche', ['siret' => '10000000900017'])->assertOk()->getContent());

    expect([$r->denomination, $r->enseigne, $r->siren])->toBe([NomsDePersonnes::LIBELLE, null, '100000009'])
        ->and(v404Ecarts('fiche_reponse', $r))->toBe([])
        ->and(v404Contrat()->{'$defs'}->entreprise->properties->denomination->description)->toContain(NomsDePersonnes::LIBELLE);
});
