<?php

/**
 * Le numéro d'une personne qui s'oppose, quand un candidat ou un média porte le même. Une règle, sur tous les croisements :
 *  - lu sur une fiche à elle, n'importe où (vivier et corbeille compris) : il est opposé, partout ;
 *  - connu d'une transmission seule : opposé si personne d'autre ne le porte ; sinon laissé ouvert et compté.
 *
 * Joué sous les deux rôles : sous celui de l'application, une lecture faite hors de l'espace ne voit que l'espace courant. Données fictives.
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Taxonomy;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\CasNombreux;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

const NPT_ADRESSE = 'zoe@example.test';
const NPT_ZOE = ['prenom' => 'Zoe', 'nom' => 'Exemple', 'email' => NPT_ADRESSE, 'fonction' => null];

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $espace = static fn (string $slug): string => (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => $slug, 'name' => $slug, 'settings' => []])->id;
    $this->vivier = (string) (DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id') ?? $espace(Taxonomy::VIVIER_WORKSPACE_SLUG));
    $this->espaces = ['courant' => $espace('axion-ia'), 'autre' => $espace('autre'), 'vivier' => $this->vivier];
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->par = B::compte($this->espaces['courant']);
    $this->actingAs($this->par);
});

/** Un candidat (la base ne les admet qu'au vivier) ou un média (de l'espace donné) porte ce numéro. */
function nptPorteur(string $porteur, string $tel, string $espace): void
{
    $quand = ['created_at' => now(), 'updated_at' => now()];
    $porteur === 'candidat' && B::dans(test()->vivier, fn () => DB::table('candidates')->insert(['workspace_id' => test()->vivier, 'first_name' => 'Paul', 'last_name' => 'Voisin', 'phone' => $tel, 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau'] + $quand));
    $porteur === 'média' && B::dans($espace, fn () => DB::table('media')->insert(['workspace_id' => $espace, 'name' => 'Média exemple', 'media_type' => 'presse_hebdo', 'phone' => $tel] + $quand));
}

/** @return array{demande: int, ligne: ?int} */
function nptPoser(string $lieu, string $ou, bool $corbeille, bool $transmise, string $tel): array
{
    $ws = test()->espaces[$ou];
    $fiche = fn (string $email): int => B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'phone' => $tel, 'email' => $email, 'person_key' => CleDePersonne::pour($email), 'deleted_at' => $corbeille ? now() : null]);
    $ligne = null;
    match ($lieu) {
        'fiche par l’adresse' => $fiche(NPT_ADRESSE),
        // Validée sous une adresse corrigée : la fiche ne porte que la nouvelle.
        'fiche reliée' => B::file($ws, ['statut' => 'validee', 'cible_contact_id' => $fiche('nouvelle@example.test'), 'decidee_le' => now(), 'decidee_par' => (string) test()->par->id, 'lot_id' => (string) Str::uuid()], ['telephone' => $tel] + NPT_ZOE),
        'personnes' => B::dans($ws, fn () => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => CleDePersonne::pour(NPT_ADRESSE), 'email' => NPT_ADRESSE, 'email_hash' => ListeSuppression::empreinte(NPT_ADRESSE), 'first_name' => 'Zoe', 'last_name' => 'Exemple', 'phone' => $tel,
            'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent'])),
        'transmission seule' => $ligne = B::file($ws, [], ['telephone' => $tel] + NPT_ZOE),
    };
    $transmise && $ligne = B::file(test()->espaces['courant'], [], ['telephone' => $tel] + NPT_ZOE);

    return ['ligne' => $ligne, 'demande' => (int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => test()->espaces['courant'], 'type' => 'opposition', 'status' => 'pending', 'subject_email' => NPT_ADRESSE, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()])];
}

dataset('npt_cas', function (): Generator {
    $lieux = ['fiche par l’adresse' => ['courant', 'autre'], 'fiche reliée' => ['courant', 'autre'], 'personnes' => ['courant', 'autre', 'vivier'], 'transmission seule' => ['courant', 'autre']];
    foreach ($lieux as $lieu => $ous) {
        foreach ($ous as $ou) {
            foreach (str_starts_with($lieu, 'fiche') ? [false, true] : [false] as $corbeille) {
                foreach (['aucun', 'candidat', 'média'] as $porteur) {
                    // `transmise` : une ligne de l'espace courant donne aussi le numéro ; `vidée` : elle est vidée avant le traitement.
                    foreach ($lieu === 'transmission seule' ? ($ou === 'courant' ? ['traitée', 'vidée'] : ['traitée']) : ['traitée', 'transmise', 'vidée'] as $geste) {
                        foreach (['propriétaire', 'applicatif'] as $role) {
                            yield implode(', ', array_filter([$lieu, $ou, $corbeille ? 'corbeille' : '', $porteur, $geste, $role])) => [$lieu, $ou, $corbeille, $porteur, $geste, $role];
                        }
                    }
                }
            }
        }
    }
});

test('numéro lu sur une fiche de la personne : opposé ; connu d’une transmission seule et porté par un autre : compté', function (string $lieu, string $ou, bool $corbeille, string $porteur, string $geste, string $role) {
    $tel = $porteur === 'média' ? '+33199000010' : '+33600000010';
    ['demande' => $demande, 'ligne' => $ligne] = nptPoser($lieu, $ou, $corbeille, $geste !== 'traitée' && $lieu !== 'transmission seule', $tel);
    nptPorteur($porteur, $tel, $this->espaces['autre']);
    $bilan = [];
    $jouer = function () use ($geste, $ligne, $demande, &$bilan): void {
        if ($geste === 'vidée') {
            expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espaces['courant'], (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
            expect(B::lire($this->espaces['courant'], 'reseau_enrichissements', ['id' => $ligne])->charge)->toBe('{}');
        }
        $bilan = $this->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk()->json('result');
    };
    $role === 'applicatif' ? B::sousRls($jouer) : $jouer();
    $ouvert = $lieu === 'transmission seule' && $porteur !== 'aucun';
    expect(DB::table('opt_out')->where('phone', $tel)->distinct()->count('scope'))->toBe($ouvert ? 0 : 2)
        ->and($bilan['transmissions_a_verifier'])->toBe($ouvert && $geste === 'traitée' ? 1 : 0) // vidée : déjà compté, au journal
        ->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(NPT_ADRESSE))->distinct()->count('scope'))->toBe(2);
})->with('npt_cas');

test('ligne vidée, pas encore traitée : le numéro d’une fiche d’un autre espace est déjà opposé', function (string $lieu, string $porteur, string $role) {
    $tel = $porteur === 'média' ? '+33199000010' : '+33600000010';
    ['ligne' => $ligne] = nptPoser($lieu, 'autre', false, true, $tel);
    nptPorteur($porteur, $tel, $this->espaces['courant']);
    $vider = fn () => expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espaces['courant'], (int) $ligne, (string) $this->par->id))->toThrow(EnrichissementRefuse::class);
    $role === 'applicatif' ? B::sousRls($vider) : $vider();
    expect(DB::table('opt_out')->where('phone', $tel)->distinct()->count('scope'))->toBe(2);
})->with(['fiche par l’adresse', 'fiche reliée', 'personnes'])->with(['candidat', 'média'])->with(['propriétaire', 'applicatif']);

test('deux numéros, portés par deux autres dans deux espaces : les deux restent ouverts', function (string $role) {
    foreach (['candidat' => '+33600000010', 'média' => '+33199000010'] as $porteur => $tel) {
        ['demande' => $demande] = nptPoser('transmission seule', 'courant', false, false, $tel);
        nptPorteur($porteur, $tel, $this->espaces['courant']);
    }
    $traiter = fn (): array => $this->postJson("/api/v1/rgpd/requests/{$demande}/process")->assertOk()->json('result');
    $bilan = $role === 'applicatif' ? B::sousRls($traiter) : $traiter();
    expect(DB::table('opt_out')->whereNotNull('phone')->exists())->toBeFalse()->and($bilan['transmissions_a_verifier'])->toBe(2);
})->with(['propriétaire', 'applicatif']);
