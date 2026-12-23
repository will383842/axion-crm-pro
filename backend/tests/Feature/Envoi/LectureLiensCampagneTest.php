<?php

/*
 * ENV-L5B (écran) — lecture des messages retenus par le contrôle des liens et des autorisations passées.
 * Données fictives (example.test). Aucun envoi, aucune écriture.
 */

use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\Message\MessageRefuse;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\ConfirmationForteAccordee;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const LL_DOMAINE = 'envoi.example.test';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = llEspace();
    $this->user = llCompte($this->ws, 'owner');
    WorkspaceContext::set($this->ws);
    [$this->campagne, $this->sequence] = llCampagne($this->ws);
    config([
        'envoi.liens.mode' => 'bloquer', 'envoi.liens.site_principal' => 'principal.example.test',
        'envoi.operateurs_plateforme' => [(string) $this->user->id],
    ]);
});

function llEspace(): string
{
    return Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'll-' . Str::random(8), 'name' => 'Espace', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
}

function llCompte(string $ws, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'll-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
        'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);

    return $u;
}

/** @return array{0: string, 1: string} campagne et séquence */
function llCampagne(string $ws): array
{
    $campagne = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert([
        'id' => $campagne, 'workspace_id' => $ws, 'nom' => 'Campagne test', 'cible' => json_encode(['type' => 'liste', 'reference' => 'r', 'libelle' => 'l']),
        'nb_etapes' => 2, 'cree_par' => 'test',
    ]);
    foreach (['a_valider' => 2, 'programmee' => 3] as $statut => $version) {
        DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'S', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $campagne]);

    return [$campagne, $sequence];
}

/** Inscription retenue : les motifs viennent de la VRAIE porte (ou de `$motifs`), écrits comme le fait le séquenceur. */
function llRetenue($t, string $corps, array $plus = [], ?array $motifs = null): string
{
    $id = (string) Str::uuid();
    if ($motifs === null) {
        try {
            $ins = (object) ['id' => $id, 'sequence_id' => $t->sequence, 'entreprise_id' => 0, 'empreinte_adresse' => hash('sha256', $id)];
            (new GardeLiens)->exiger($t->ws, $ins, $plus['etape_courante'] ?? 1, "Subject: s\r\n\r\n{$corps}", LL_DOMAINE, []);
        } catch (MessageRefuse $e) {
            $motifs = $e->motifs;
        }
    }
    $entreprise = (int) DB::table('companies')->insertGetId(['workspace_id' => $t->ws, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Société fictive']);
    $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $entreprise, 'last_name' => 'Fictif']);
    DB::table('envoi_inscriptions')->insert($plus + [
        'id' => $id, 'workspace_id' => $t->ws, 'sequence_id' => $t->sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
        'empreinte_adresse' => hash('sha256', $id), 'prochaine_echeance' => now()->addHour(), 'echecs' => 1,
        'version_figee' => json_encode(['etapes' => [['sujet' => 's', 'corps' => $corps], ['sujet' => 's', 'corps' => $corps]]]),
        'derniere_erreur' => mb_substr(MessageRefuse::class . ' : ' . implode(' ; ', (array) $motifs), 0, 500), 'derniere_erreur_le' => now(),
    ]);

    return $id;
}

function llLire($t, ?User $u = null)
{
    app('auth')->forgetGuards();   // plusieurs comptes dans un même test
    $t->flushSession();

    return $t->actingAs($u ?? $t->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->getJson("/api/v1/envoi/campagnes/{$t->campagne}/liens", ['Origin' => 'http://localhost']);
}

test('ENV-L5B lecture : campagne sans message retenu, forme du contrat', function () {
    $r = llLire($this)->assertOk()->assertJsonPath('retenus', [])->assertJsonPath('autorisations', [])->assertJsonPath('total_retenus', 0)
        ->assertJsonPath('mode', 'bloquer')->assertJsonPath('peut_autoriser', true)->assertJsonPath('site_principal', 'principal.example.test');
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/liens', 'get', 200, $r->json()))->toBe([]);
});

test('ENV-L5B lecture : regroupe par ensemble d\'hôtes, avec les hôtes EXACTS qu\'attend le forçage', function () {
    llRetenue($this, 'Voir https://envoi.example.test/offre');
    llRetenue($this, 'Voir https://envoi.example.test/offre');
    llRetenue($this, 'Voir https://partenaire.example.test/a et https://envoi.example.test/b');
    $r = llLire($this)->assertOk()->assertJsonPath('total_retenus', 3)->assertJsonCount(2, 'retenus');
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/liens', 'get', 200, $r->json()))->toBe([]);

    [$a, $b] = $r->json('retenus');
    expect($a['messages'])->toBe(2)->and($a['etape'])->toBe(1)->and($a['hotes'])->toBe([LL_DOMAINE])
        ->and($a['motifs'])->toBe([['code' => 'premier_message', 'hote' => null]])
        ->and($a['autorisable'])->toBeTrue()->and($a['autorise'])->toBeFalse()->and($a['raison_refus'])->toBeNull()
        ->and($b['hotes'])->toBe([LL_DOMAINE, 'partenaire.example.test'])
        ->and($b['motifs'])->toContain(['code' => 'hors_domaine', 'hote' => 'partenaire.example.test']);

    // Le geste avec ces hôtes : la porte s'ouvre vraiment, et la lecture le dit.
    ConfirmationForteAccordee::poser(app());
    $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/envoi/campagnes/{$this->campagne}/forcer-liens",
        ['motif' => 'Lien voulu par le responsable', 'hotes' => $b['hotes']],
        ['Origin' => 'http://localhost'],
    )->assertCreated();
    $apres = llLire($this)->assertOk();
    expect($apres->json('retenus.0.autorise'))->toBeFalse()->and($apres->json('retenus.1.autorise'))->toBeTrue();
    $apres->assertJsonPath('autorisations.0.hotes', $b['hotes'])->assertJsonPath('autorisations.0.motif', 'Lien voulu par le responsable')
        ->assertJsonPath('autorisations.0.par', 'Compte Test')->assertJsonPath('autorisations.0.en_vigueur', true);
    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/{id}/liens', 'get', 200, $apres->json()))->toBe([]);

    // Contenu réécrit : l'autorisation reste tracée mais ne vaut plus.
    DB::table('envoi_campagnes')->where('id', $this->campagne)->update(['saisie' => json_encode(['objet' => 'réécrit']), 'version' => 4]);
    llLire($this)->assertJsonPath('autorisations.0.en_vigueur', false)->assertJsonPath('retenus.1.autorise', false);
});

test('ENV-L5B lecture : jamais autorisable (raccourcisseur, site principal, hôte variable)', function (string $corps, string $raison, ?array $motifs) {
    llRetenue($this, $corps, [], $motifs);
    llLire($this)->assertOk()->assertJsonPath('retenus.0.autorisable', false)->assertJsonPath('retenus.0.raison_refus', $raison);
})->with([
    'raccourcisseur' => ['https://bit.ly/x', 'motif_interdit', null],
    'site principal' => ['https://principal.example.test/x', 'site_principal', null],
    'site principal, refusé par le contrôle du contenu' => ['https://principal.example.test/x', 'site_principal', ['Lien ou adresse vers axion-ia.com (domaine principal) interdit : utiliser le domaine d\'envoi.']],
    'hôte bâti avec une variable' => ['https://{{ville|paris}}.envoi.example.test/x', 'hotes_incertains', ['Lien dans le premier message à froid.']],
]);

test('ENV-L5B lecture : tous les motifs du contrôleur ont un code', function () {
    config(['envoi.liens.hotes_listes' => ['liste.example.test']]);
    // Trois messages : le séquenceur coupe la dernière erreur à 500 caractères.
    llRetenue($this, 'https://bit.ly/x https://click.example.test/x');
    llRetenue($this, 'https://liste.example.test/x https://192.0.2.1/x');
    llRetenue($this, 'https://ailleurs.example.test/x https://principal.example.test/x');
    llRetenue($this, 'https://envoi.example.test/x', [], ['La variable « ville » produit un lien : interdit.']);
    $codes = collect(llLire($this)->assertOk()->json('retenus'))->flatMap(fn (array $g) => array_column($g['motifs'], 'code'))->unique()->sort()->values()->all();
    expect($codes)->toBe(['hors_domaine', 'illisible', 'liste_noire', 'premier_message', 'raccourcisseur', 'site_principal', 'traqueur', 'variable']);
});

test('ENV-L5B lecture : ni un refus sans lien, ni un message parti depuis, ni une inscription arrêtée', function () {
    llRetenue($this, 'Bonjour', [], ['Le mot « Grenoble » est interdit dans le message.']);
    llRetenue($this, 'https://envoi.example.test/x', ['statut' => 'arretee', 'motif_arret' => 'opposition']);
    $partie = llRetenue($this, 'https://envoi.example.test/x', ['derniere_erreur_le' => now()->subDay(), 'etape_courante' => 2]);
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $partie, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<a@envoi.example.test>', 'maj_le' => now()]);
    llLire($this)->assertOk()->assertJsonPath('retenus', [])->assertJsonPath('total_retenus', 0);
});

test('ENV-L5B lecture : lien du pied de message compté dans les hôtes', function () {
    DB::table('envoi_identite_versions')->insert([
        'workspace_id' => $this->ws, 'raison_sociale' => 'Société fictive', 'forme' => 'SAS', 'adresse_postale' => '1 rue Fictive', 'signature' => 's',
        'bloc_information' => 'Vos droits : https://droits.example.test/rgpd', 'auteur' => 'test',
    ]);
    llRetenue($this, 'https://envoi.example.test/x', [], ['Hôte hors du domaine d\'envoi : « droits.example.test ».', 'Lien dans le premier message à froid.']);
    llLire($this)->assertJsonPath('retenus.0.hotes', ['droits.example.test', LL_DOMAINE])->assertJsonPath('retenus.0.autorisable', true);
});

test('ENV-L5B lecture : droits et espace', function () {
    llRetenue($this, 'https://envoi.example.test/x');
    config(['envoi.operateurs_plateforme' => []]);
    llLire($this)->assertOk()->assertJsonPath('peut_autoriser', false);      // propriétaire mais pas opérateur
    $admin = llCompte($this->ws, 'admin');
    config(['envoi.operateurs_plateforme' => [(string) $admin->id]]);
    llLire($this, $admin)->assertOk()->assertJsonPath('peut_autoriser', false); // opérateur mais pas propriétaire
    llLire($this, llCompte($this->ws, 'viewer'))->assertForbidden();
    llLire($this, llCompte(llEspace(), 'owner'))->assertNotFound();
});

test('ENV-L5B lecture : aucune écriture, et chaque table filtre l\'espace', function () {
    llRetenue($this, 'https://envoi.example.test/x');
    $source = (string) file_get_contents(base_path('app/Envoi/Liens/LectureLiens.php'));
    expect($source)->not->toContain('->insert(')->not->toContain('->update(')->not->toContain('->delete(')
        ->and(ControleurLiens::empreinteHotes([LL_DOMAINE]))->toHaveLength(64);
    DB::flushQueryLog();
    DB::enableQueryLog();
    llLire($this)->assertOk();
    $lues = array_filter(DB::getQueryLog(), fn (array $q) => preg_match('/from "?envoi_/', $q['query']) === 1);
    DB::disableQueryLog();
    expect($lues)->not->toBe([]);
    foreach ($lues as $q) {
        expect($q['query'])->toContain('workspace_id')->and($q['bindings'])->toContain($this->ws);
    }
});
