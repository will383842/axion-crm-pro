<?php

/**
 * L'aperçu direct d'un segment dit CE QU'IL COMPTE : « contactables » (une adresse a été trouvée) n'est pas
 * « à qui écrire » (une adresse vérifiée). Données FICTIVES.
 */

use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\ResolveurDestinataires;
use App\Crm\Emails\VerificationEmail;
use App\Crm\Joignabilite\Joignabilite;
use App\Models\Company;
use App\Models\User;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Audit\AuditHashChain;
use App\Services\Triage\TriageAutoService;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const APERCU_DETAIL_PRETS = ['all' => [['field' => 'prospection_status', 'op' => 'in', 'value' => ['ready_for_outreach']]]];

/** Fiche à adresse générale, rangée par le triage puis calculée, comme en exploitation. */
function apercuDetailFiche(string $ws, string $nom, ?string $generique, bool $verifiee): int
{
    $signals = [];
    if ($generique !== null && $verifiee) {
        $signals['email_generic_verification'] = [
            'statut' => VerificationEmail::VALIDE, 'motif' => 'mx', 'verifie_par' => VerificationEmail::SOURCE,
            'empreinte' => VerificationEmail::empreinte($generique),
        ];
    }

    return F::fiche($ws, $nom, ['email_generic' => $generique, 'signals' => json_encode($signals ?: new stdClass)]);
}

function apercuDetailTrier(string $ws, int ...$ids): void
{
    WorkspaceContext::run($ws, function () use ($ws, $ids): void {
        foreach ($ids as $id) {
            app(TriageAutoService::class)->triage(Company::findOrFail($id));
        }
        Joignabilite::recalculer($ws, $ids, 'business');
    });
}

beforeEach(function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->ws = F::espace('zz-apercu-detail');
    $this->service = app(AudienceBuilderService::class);
});

it('huit fiches « contactables » à adresse générale non vérifiée : 8 entreprises, 0 à qui écrire, et l’aperçu le dit', function () {
    $ids = [];
    foreach (range(1, 8) as $n) {
        $ids[] = apercuDetailFiche($this->ws, "ZZ Boulangerie {$n}", "contact@zz-boulangerie-{$n}.example.invalid", false);
    }
    apercuDetailTrier($this->ws, ...$ids);

    // La cause : le statut « contactable » ne demande qu'une adresse TROUVÉE.
    expect(DB::table('companies')->whereIn('id', $ids)->where('prospection_status', 'ready_for_outreach')->count())->toBe(8);

    expect($this->service->preview($this->ws, APERCU_DETAIL_PRETS, detail: true))->toBe([
        'companies' => 8, 'contacts' => 0,
        'personnes' => 0, 'entreprises_avec_personne' => 0, 'adresses_generales_seules' => 0, 'sans_adresse_utilisable' => 8,
    ]);

    // Et la liste vérifiée adresse par adresse dit la même chose, avec son motif.
    $destinataires = app(ResolveurDestinataires::class)->resoudre($this->ws, APERCU_DETAIL_PRETS, ReglageDestinataires::depuisTableau([]));
    expect($destinataires['organisations'])->toBe(8)
        ->and($destinataires['destinataires'])->toBe(0)
        ->and($destinataires['exclues']['non_verifiee'])->toBe(8);
});

it('chaque entreprise est rangée dans une seule case : avec personne, adresse générale seule, ou sans adresse utilisable', function () {
    $personnes = apercuDetailFiche($this->ws, 'ZZ Deux personnes', 'contact@zz-deux.example.invalid', true);
    foreach (['ZZUN' => 'un', 'ZZDEUX' => 'deux'] as $nom => $boite) {
        F::contact($this->ws, $personnes, 'Z', $nom, ['email' => "{$boite}@zz-deux.example.invalid", 'email_status' => 'valid']);
    }
    $generale = apercuDetailFiche($this->ws, 'ZZ Générale seule', 'contact@zz-generale.example.invalid', true);
    $nonVerifiee = apercuDetailFiche($this->ws, 'ZZ Non vérifiée', 'contact@zz-nonverif.example.invalid', false);
    apercuDetailTrier($this->ws, $personnes, $generale, $nonVerifiee);
    // Les personnes : calculées « valides » comme après leur vérification (le détail compte d'après le dernier calcul).
    DB::table('contacts')->where('company_id', $personnes)->update(['joignabilite' => Joignabilite::EMAIL_VALIDE]);

    $apercu = $this->service->preview($this->ws, APERCU_DETAIL_PRETS, detail: true);

    expect($apercu)->toBe([
        'companies' => 3, 'contacts' => 3,
        'personnes' => 2, 'entreprises_avec_personne' => 1, 'adresses_generales_seules' => 1, 'sans_adresse_utilisable' => 1,
    ])->and($apercu['entreprises_avec_personne'] + $apercu['adresses_generales_seules'] + $apercu['sans_adresse_utilisable'])->toBe($apercu['companies']);

    // Le détail ne change ni les nombres d'avant, ni la forme rendue à qui ne le demande pas.
    expect($this->service->preview($this->ws, APERCU_DETAIL_PRETS))->toBe(['companies' => 3, 'contacts' => 3]);
});

it('une personne nommée SANS adresse : la fiche est rangée « adresse générale seulement », l’écran ne doit donc pas dire « aucune personne »', function () {
    $id = apercuDetailFiche($this->ws, 'ZZ Personne sans adresse', 'contact@zz-sans.example.invalid', true);
    F::contact($this->ws, $id, 'Z', 'ZZSANS', ['email' => null]);
    apercuDetailTrier($this->ws, $id);

    expect($this->service->preview($this->ws, APERCU_DETAIL_PRETS, detail: true))->toMatchArray([
        'personnes' => 0, 'entreprises_avec_personne' => 0, 'adresses_generales_seules' => 1,
    ]);
});

it('la route de l’aperçu rend le détail à l’écran', function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $id = apercuDetailFiche($this->ws, 'ZZ Générale', 'contact@zz-route.example.invalid', true);
    apercuDetailTrier($this->ws, $id);
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'apercu-detail@example.invalid', 'name' => 'ZZ aperçu',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $user->assignRole('owner');

    $this->actingAs($user)->postJson('/api/v1/audiences/preview', ['criteria' => APERCU_DETAIL_PRETS])
        ->assertOk()
        ->assertJson(['companies' => 1, 'contacts' => 1, 'adresses_generales_seules' => 1, 'sans_adresse_utilisable' => 0]);
});
