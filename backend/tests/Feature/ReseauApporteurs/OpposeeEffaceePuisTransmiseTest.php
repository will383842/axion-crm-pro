<?php

/**
 * Une personne s'oppose, demande ENSUITE son effacement, puis un apporteur transmet son adresse avec un numéro : ce numéro est opposé, comme si elle
 * n'avait jamais demandé l'effacement. Une personne seulement effacée, elle, ne ferme pas les numéros des autres fiches (décision du 24/12/2026).
 * Joué par les vrais services, sous le rôle applicatif (RLS). Données fictives.
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Rgpd\SiteGdprService;
use App\Models\Workspace;
use App\Services\Rgpd\GdprErasureService;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const OET_ADRESSE = 'zoe@example.test';
const OET_TEL = '+33600000010';

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
});

/** La fiche `personnes` de la demandeuse, et son AUTRE fiche, vivante : même nom, autre adresse, un numéro. @return int l'autre fiche */
function oetMonter(string $ws, bool $opposee, ?string $motif = null): int
{
    B::dans($ws, fn () => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => CleDePersonne::pour(OET_ADRESSE), 'email' => OET_ADRESSE, 'email_hash' => ListeSuppression::empreinte(OET_ADRESSE),
        'first_name' => 'Zoe', 'last_name' => 'Exemple', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => $opposee ? now()->subDay() : null, 'opposition_motif' => $motif]));

    return B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'last_name' => 'Exemple', 'email' => 'autre@example.test', 'phone' => OET_TEL, 'person_key' => CleDePersonne::pour('autre@example.test')]);
}

function oetEffacer(string $par): void
{
    B::sousRls(fn () => $par === 'console' ? app(GdprErasureService::class)->erase(OET_ADRESSE) : app(SiteGdprService::class)->erase('cle-inconnue', OET_ADRESSE));
}

function oetTransmettre(string $ws): void
{
    $e = (string) Str::uuid();
    B::sousRls(fn () => B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, ['event_id' => $e, 'subject_ref' => 'site:transmission:' . $e, 'carnet_ref' => 'site:carnet-interlocuteur:' . $e,
        'apporteur_ref' => B::APPORTEUR, 'sequence' => 1768903200001, 'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false],
        'personne' => ['prenom' => 'Zoe', 'nom' => 'Exemple', 'email' => OET_ADRESSE, 'telephone' => OET_TEL, 'fonction' => null], 'information_art14' => ['version' => 'information-article-14/v5']])));
}

function oetTelephone(string $ws, int $contact): string
{
    return B::sousRls(fn () => B::dans($ws, fn () => (new StatutTelephone)->pourContact($ws, $contact)))['etat'];
}

test('opposée, effacée, puis transmise par un apporteur : son numéro est opposé, sa fiche marquée, le registre le garde', function (string $par, ?string $motif, bool $refus) {
    $fiche = oetMonter($this->ws, true, $motif);
    $refus && DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(OET_ADRESSE), 'scope' => 'business', 'source' => 'site', 'reason' => 'gdpr_art21', 'created_at' => now()->subDay()]);
    oetEffacer($par);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT);
    oetTransmettre($this->ws);

    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE)
        ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->toContain('telephone_ecarte_le')
        ->and(DB::table('envoi_oppositions_registre')->where('workspace_id', $this->ws)->where('portee', 'telephone')->count())->toBe(1)
        ->and(DB::table('reseau_enrichissements')->where('workspace_id', $this->ws)->pluck('statut')->all())->toBe(['opposee']);
})->with(['par la console' => ['console'], 'depuis le site' => ['site']])
    ->with(['sans motif' => [null], 'avec un motif' => ['opposition']])->with(['sans ligne de refus' => [false], 'avec une ligne de refus' => [true]]);

test('effacée deux fois, puis transmise : l’opposition d’origine n’est toujours pas oubliée', function () {
    $fiche = oetMonter($this->ws, true);
    oetEffacer('console');
    oetEffacer('site');
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE);
});

test('seulement effacée, puis transmise : l’autre fiche reste appelable, comme décidé', function (string $par) {
    $fiche = oetMonter($this->ws, false);
    oetEffacer($par);
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT)
        ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->not->toContain('telephone_ecarte_le');
})->with(['console', 'site']);
