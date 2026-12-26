<?php

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\JourEnvoi;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

/*
 * U1 — le domaine et le public d'une campagne, et la journée d'un domaine. LECTURE seule. Données fictives en `example.test`.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const ED_A = 'zz-ed-a.example.test';
const ED_B = 'zz-ed-b.example.test';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-16 09:00:00', 'UTC')); // lundi, dans la fenêtre d'envoi
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->u = edCompte();
    $this->ws = (string) $this->u->current_workspace_id;
    edDomaine($this->ws, ED_A);
    edDomaine($this->ws, ED_B);
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
});

function edCompte(): User
{
    $ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'u1-' . Str::random(8), 'name' => 'Espace U1', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
    $user = User::create(['id' => (string) Str::uuid(), 'email' => 'u1-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]), 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ws);
    $user->assignRole('owner');

    return $user;
}

function edDomaine(string $ws, string $nom): void
{
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    DB::table('envoi_boites')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'adresse' => 'contact@' . $nom, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
}

function edBoite(string $ws, string $domaine): string
{
    return (string) DB::table('envoi_boites')->where('workspace_id', $ws)->where('adresse', 'contact@' . $domaine)->value('id');
}

/** Campagne par le chemin légal ; `$programmee` pose aussi sa séquence. */
function edCampagne(string $ws, string $nom, array $boites = [], bool $programmee = false): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => $nom, 'cible' => json_encode(['type' => 'liste', 'reference' => 'l', 'libelle' => 'Public ' . $nom]),
        'boites' => '{' . implode(',', $boites) . '}', 'nb_etapes' => 2, 'saisie' => json_encode(['objet' => 'Bonjour']), 'cree_par' => 'responsable']);
    if ($programmee) {
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'a_valider', 'version' => 2]);
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
        LienCampagneSequence::poser(DB::connection(), $ws, $id, 3, 2);
    }

    return $id;
}

function edListe(): array
{
    return collect(test()->actingAs(test()->u)->getJson('/api/v1/envoi/campagnes')->assertOk()->json('data'))->keyBy('nom')->all();
}

function edFiche(string $domaine): array
{
    $id = DB::table('envoi_domaines')->where('workspace_id', test()->ws)->where('nom', $domaine)->value('id');

    return test()->actingAs(test()->u)->getJson("/api/v1/envoi/domaines/{$id}")->assertOk()->json();
}

it('campagne_avec_boites_affiche_son_domaine', function () {
    $id = edCampagne($this->ws, 'Bravo', [edBoite($this->ws, ED_B)]);

    $c = edListe()['Bravo'];
    expect($c['domaine'])->toBe(['nom' => ED_B, 'origine' => 'boites'])
        ->and($c['cible']['libelle'])->toBe('Public Bravo')
        ->and(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $c))->toBe([]);
    expect($this->actingAs($this->u)->getJson("/api/v1/envoi/campagnes/{$id}")->json('campagne.domaine'))->toBe(['nom' => ED_B, 'origine' => 'boites']);
});

it('campagne_sans_boite_affiche_le_repli', function () {
    edCampagne($this->ws, 'Libre');

    expect(edListe()['Libre']['domaine'])->toBe(['nom' => ED_A, 'origine' => 'repli']);
});

it('domaine_liste_ses_campagnes', function () {
    edCampagne($this->ws, 'Sur B', [edBoite($this->ws, ED_B)], true);
    edCampagne($this->ws, 'Libre', [], true);
    edCampagne($this->ws, 'Brouillon sur B', [edBoite($this->ws, ED_B)]);

    $b = edFiche(ED_B);
    expect(array_column($b['campagnes'], 'nom'))->toBe(['Sur B'])
        ->and($b['campagnes'][0])->toMatchArray(['statut' => 'programmee', 'public' => 'Public Sur B', 'repli' => false])
        ->and(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/domaines/{id}', 'get', 200, $b))->toBe([]);
    expect(edFiche(ED_A)['campagnes'])->toHaveCount(1)->and(edFiche(ED_A)['campagnes'][0])->toMatchArray(['nom' => 'Libre', 'repli' => true]);
});

it('quota_du_jour_est_celui_que_la_porte_applique', function () {
    $garde = app(GardeChauffe::class);
    $maintenant = now()->toDateTimeImmutable();
    $garde->battre($maintenant);
    $message = new MessageAEnvoyer(workspaceId: $this->ws, expediteur: 'contact@' . ED_A, destinataire: 'p@prospect.example.test', sujet: 'x', corps: 'x', cleIdempotence: 'u1');
    $porte = fn () => $garde->refus($message, JourEnvoi::de($maintenant), $maintenant, 'autre');
    $avant = edFiche(ED_A)['aujourdhui'];
    expect($avant['envoyes'])->toBe(0)->and($avant['quota'])->toBeGreaterThan(0)->and($avant['en_pause'])->toBeFalse();

    (new DepotChauffe)->incrementer($this->ws, edBoite($this->ws, ED_A), JourEnvoi::de($maintenant), 'autre', 'envoyes', $avant['quota'] - 1);
    expect($porte())->toBeNull();
    (new DepotChauffe)->incrementer($this->ws, edBoite($this->ws, ED_A), JourEnvoi::de($maintenant), 'autre', 'envoyes', 1);
    expect($porte())->not->toBeNull()->and(edFiche(ED_A)['aujourdhui']['envoyes'])->toBe($avant['quota']);
});

it('autre_espace_invisible', function () {
    $autre = (string) edCompte()->current_workspace_id;
    edDomaine($autre, ED_B);
    edCampagne($autre, 'Etrangère', [edBoite($autre, ED_B)], true);
    $idAutre = DB::table('envoi_domaines')->where('workspace_id', $autre)->value('id');

    expect(edListe())->toBe([])->and(edFiche(ED_B)['campagnes'])->toBe([]);
    $this->actingAs($this->u)->getJson("/api/v1/envoi/domaines/{$idAutre}")->assertNotFound();
});
