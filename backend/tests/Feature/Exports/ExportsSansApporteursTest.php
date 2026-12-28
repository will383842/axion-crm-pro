<?php

/**
 * L'adresse d'un apporteur du réseau ne part dans AUCUN fichier de démarchage. Données inventées (`*.example.test`), dépôt public.
 */

use App\Crm\Joignabilite\Joignabilite;
use App\Models\User;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('rgpd');

const ESA_APPORTEUR = 'apporteur@esa.example.test';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    OriginesJeu::allumer();
    $this->ws = OriginesJeu::espace('axion-ia')->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    OriginesJeu::ouvrir($this->ws);
    esaCompte($this->ws);
    esaApporteur([ESA_APPORTEUR]);
});

function esaCompte(string $ws): void
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'esa-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
}

/** @param  list<string>  $adresses  aucune : la liste des apporteurs a un trou */
function esaApporteur(array $adresses): void
{
    $id = (string) Str::uuid();
    DB::table('reseau_apporteurs')->insert(['id' => $id, 'workspace_id' => DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id'),
        'reference_externe' => 'esa-ref-' . substr($id, 0, 12), 'type' => 'particulier', 'statut' => 'actif',
        'empreintes' => '{' . implode(',', array_map(ListeSuppression::empreinte(...), $adresses)) . '}']);
}

/** Une fiche à l'adresse générale de l'apporteur, son contact et un voisin. @return array{org: int, apporteur: int, voisin: int} */
function esaFiche(string $ws): array
{
    $org = F::fiche($ws, 'ZZ ESA', ['siren' => '944000001', 'email_generic' => ESA_APPORTEUR]);

    return ['org' => $org, 'apporteur' => F::contact($ws, $org, 'Ada', 'APPORTE', ['email' => ESA_APPORTEUR]),
        'voisin' => F::contact($ws, $org, 'Bob', 'VOISIN', ['email' => 'voisin@esa.example.test'])];
}

/** @return array{liste: int, audience: int} les deux contacts de la fiche, dans une liste et une audience */
function esaListes(string $ws, array $f): array
{
    $liste = DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'ZZ', 'created_at' => now(), 'updated_at' => now()]);
    $audience = DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'ZZ', 'criteria' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    foreach ([$f['apporteur'], $f['voisin']] as $c) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
        DB::table('audience_members')->insert(['workspace_id' => $ws, 'audience_id' => $audience, 'company_id' => $f['org'], 'contact_id' => $c, 'added_at' => now()]);
    }

    return ['liste' => $liste, 'audience' => $audience];
}

function esaPresse(string $ws): void
{
    foreach (['ZZ APPORTEUR' => [ESA_APPORTEUR, 'Apporte'], 'ZZ VOISIN' => ['voisin@esa.example.test', 'Voisin']] as $nom => [$email, $personne]) {
        $m = DB::table('media')->insertGetId(['workspace_id' => $ws, 'name' => $nom, 'media_type' => 'radio', 'email' => $email]);
        DB::table('journalists')->insert(['workspace_id' => $ws, 'media_id' => $m, 'first_name' => 'Jo', 'last_name' => $personne, 'email' => $email]);
    }
}

function esaPersonnes(string $ws): void
{
    foreach ([ESA_APPORTEUR, 'voisin@esa.example.test'] as $i => $email) {
        $p = OriginesJeu::personne($ws, $email, [OriginesJeu::entree(['post_ref' => "post_ref_esa_{$i}"])]);
        DB::table('abonnements')->insert(['workspace_id' => $ws, 'personne_id' => $p, 'canal' => 'lettre', 'statut' => 'abonne', 'consent_at' => now(), 'dernier_evenement_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}

test('entreprises : l’adresse générale et la personne de l’apporteur sont fermées comme une adresse opposée ; le voisin reste', function () {
    esaFiche($this->ws);

    $r = $this->get('/api/v1/companies/export')->assertOk();
    expect($r->streamedContent())->toContain('ZZ ESA')->toContain('voisin@esa.example.test')->not->toContain(ESA_APPORTEUR)->not->toContain('APPORTE')
        ->and($r->headers->get('X-Valeurs-Fermees'))->toBe('2')->and($r->headers->get('X-Lignes-Exclues'))->toBe('0');
});

test('contacts choisis, personnes et origines : la ligne de l’apporteur ne sort pas ; le voisin reste', function () {
    $f = esaFiche($this->ws);
    esaPersonnes($this->ws);

    foreach ([
        $this->post('/api/v1/crm/contacts/export', ['contact_ids' => [$f['apporteur'], $f['voisin']]]),
        $this->get('/api/v1/crm/personnes/export?inclure_non_prospectables=oui'),
        $this->get('/api/v1/crm/origines/export'),
    ] as $r) {
        expect($r->assertOk()->streamedContent())->toContain('voisin@esa.example.test')->not->toContain(ESA_APPORTEUR)
            ->and($r->headers->get('X-Lignes-Exclues'))->toBe('1');
    }
});

test('médias et journalistes : la ligne à l’adresse de l’apporteur ne sort pas ; le voisin reste', function () {
    esaPresse($this->ws);

    foreach (['media/export', 'journalists/export'] as $route) {
        $r = $this->get('/api/v1/' . $route)->assertOk();
        expect($r->streamedContent())->toContain('voisin@esa.example.test')->not->toContain(ESA_APPORTEUR)
            ->and($r->headers->get('X-Lignes-Exclues'))->toBe('1');
    }
});

test('liste manuelle : la personne de l’apporteur est retirée du fichier ; l’écran des membres d’une audience ne change pas', function () {
    $ids = esaListes($this->ws, esaFiche($this->ws));

    expect(array_column($this->getJson("/api/v1/listes-manuelles/{$ids['liste']}/membres")->assertOk()->json('data'), 'export', 'last_name'))
        ->toEqual(['APPORTE' => 'retiree', 'VOISIN' => 'ouverte'])
        ->and(array_column($this->getJson("/api/v1/audiences/{$ids['audience']}/members")->assertOk()->json('data'), 'last_name'))->toEqualCanonicalizing(['APPORTE', 'VOISIN']);
});

test('à l’écran, l’apporteur n’est pas une opposition : la fiche garde sa joignabilité', function () {
    $org = F::fiche($this->ws, 'ZZ ECRAN', ['email_generic' => ESA_APPORTEUR, 'joignabilite' => Joignabilite::EMAIL_VALIDE]);

    expect($this->getJson("/api/v1/companies/{$org}")->assertOk()->json('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE);
});

test('liste des apporteurs incomplète : aucun fichier', function () {
    $ids = esaListes($this->ws, esaFiche($this->ws));
    esaPresse($this->ws);
    esaApporteur([]);

    foreach (['companies/export', 'media/export', 'journalists/export'] as $route) {
        expect($this->get('/api/v1/' . $route)->assertStatus(503)->assertJsonPath('error', 'oppositions_illisibles')->json('message'))
            ->toContain('apporteurs est incomplète');
    }
    expect(array_column($this->getJson("/api/v1/listes-manuelles/{$ids['liste']}/membres")->assertOk()->json('data'), 'export'))
        ->toBe(['illisible', 'illisible'])
        ->and($this->getJson("/api/v1/audiences/{$ids['audience']}/members")->assertOk()->json('data'))->toHaveCount(2);
});

test('un autre espace : même fermeture, et le refus ne nomme pas les apporteurs', function () {
    $autre = F::espace('zz-esa-autre');
    esaCompte($autre);
    esaFiche($autre);

    $r = $this->get('/api/v1/companies/export')->assertOk();
    expect($r->streamedContent())->toContain('voisin@esa.example.test')->not->toContain(ESA_APPORTEUR)
        ->and($r->headers->get('X-Valeurs-Fermees'))->toBe('2');

    esaApporteur([]);
    expect($this->get('/api/v1/companies/export')->assertStatus(503)->json('message'))->toContain('incomplète')->not->toContain('apporteur');
});
