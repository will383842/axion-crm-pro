<?php

/*
 * ENV-L5B — porte des liens et forçage tracé. Données fictives (example.test). Aucun envoi.
 */

use App\Envoi\Liens\GardeLiens;
use App\Envoi\Message\MessageRefuse;
use App\Models\Company;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\ConfirmationForteAccordee;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const FL_DOMAINE = 'envoi.example.test';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'fl-' . Str::random(8), 'name' => 'Espace L5B', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
    $this->user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'fl-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
        'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $this->user->assignRole('owner');
    WorkspaceContext::set($this->ws);
    $this->campagne = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert([
        'id' => $this->campagne, 'workspace_id' => $this->ws, 'nom' => 'Campagne test', 'cible' => json_encode(['type' => 'liste', 'reference' => 'r', 'libelle' => 'l']),
        'nb_etapes' => 1, 'cree_par' => 'test',
    ]);
    foreach (['a_valider' => 2, 'programmee' => 3] as $statut => $version) {
        DB::table('envoi_campagnes')->where('id', $this->campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $this->sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $this->sequence, 'workspace_id' => $this->ws, 'nom' => 'S', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $this->campagne]);
    config(['envoi.liens.mode' => 'bloquer', 'envoi.operateurs_plateforme' => [(string) $this->user->id]]);
});

/** Seconde campagne du même espace, de même contenu saisi, avec sa séquence : rend l'identifiant de la séquence. */
function flAutreSequence($t): string
{
    $campagne = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert([
        'id' => $campagne, 'workspace_id' => $t->ws, 'nom' => 'Autre campagne', 'cible' => json_encode(['type' => 'liste', 'reference' => 'r', 'libelle' => 'l']),
        'nb_etapes' => 1, 'cree_par' => 'test',
    ]);
    foreach (['a_valider' => 2, 'programmee' => 3] as $statut => $version) {
        DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $t->ws, 'nom' => 'S2', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $campagne]);

    return $sequence;
}

function flEntreprise($t, string $cycle = 'nouveau'): int
{
    $id = (int) Company::create(['workspace_id' => $t->ws, 'siren' => '000000000', 'denomination' => 'Société fictive'])->id;
    DB::table('companies')->where('id', $id)->update(['lifecycle_stage' => $cycle]);

    return $id;
}

function flForcer($t, array $corps = [])
{
    ConfirmationForteAccordee::poser(app());

    return $t->actingAs($t->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/envoi/campagnes/{$t->campagne}/forcer-liens",
        $corps + ['motif' => 'Lien voulu par le responsable', 'hotes' => [FL_DOMAINE]],
        ['Origin' => 'http://localhost'],
    );
}

/** Rend les motifs de refus (vide = le message passe). */
function flPorte($t, string $corps = 'https://envoi.example.test/offre', array $variables = [], int $entreprise = 0): array
{
    $ins = (object) ['id' => (string) Str::uuid(), 'sequence_id' => $t->sequence, 'entreprise_id' => $entreprise, 'empreinte_adresse' => hash('sha256', 'x@cible.example.test')];
    try {
        (new GardeLiens)->exiger($t->ws, $ins, 1, "Subject: s\r\n\r\n{$corps}", FL_DOMAINE, $variables);
    } catch (MessageRefuse $e) {
        return $e->motifs;
    }

    return [];
}

test('ENV-L5B porte : bloque le lien du premier mail à froid ; « avertir » laisse passer', function () {
    expect(flPorte($this))->not->toBe([])->and(flPorte($this, 'Bonjour'))->toBe([]);
    config(['envoi.liens.mode' => 'avertir']);
    expect(flPorte($this))->toBe([]);
});

test('ENV-L5B forçage : tracé, lié aux hôtes et au contenu, revérifié à chaque message', function () {
    flForcer($this)->assertCreated()->assertJsonPath('hotes', [FL_DOMAINE]);
    $trace = DB::table('envoi_liens_forcages')->first();
    expect((string) $trace->force_par)->toBe((string) $this->user->id)->and(flPorte($this))->toBe([])
        ->and(flPorte($this, 'https://autre.example.test'))->not->toBe([])
        ->and(flPorte($this, 'https://envoi.example.test https://bit.ly/x'))->not->toBe([]);

    config(['envoi.operateurs_plateforme' => []]);   // opérateur retiré : le forçage ne vaut plus
    expect(flPorte($this))->not->toBe([]);
    config(['envoi.operateurs_plateforme' => [(string) $this->user->id]]);
    DB::table('envoi_campagnes')->where('id', $this->campagne)->update(['saisie' => json_encode(['objet' => 'réécrit']), 'version' => 4]);
    expect(flPorte($this))->not->toBe([]);
});

test('ENV-L5B forçage : ajout seul, retour de migration refusé tant qu\'une trace existe', function () {
    flForcer($this)->assertCreated();
    $migration = require database_path('migrations/2026_12_22_000770_envoi_liens_forcages.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('envoi_liens_forcages')->delete()))->toThrow(QueryException::class)
        ->and(DB::table('envoi_liens_forcages')->count())->toBe(1);
});

test('ENV-L5B forçage refusé : non opérateur (même propriétaire), jeton d\'API, saisie invalide, sans code', function () {
    config(['envoi.operateurs_plateforme' => []]);
    flForcer($this)->assertForbidden()->assertJsonPath('error', 'operateur_requis');
    config(['envoi.operateurs_plateforme' => [(string) $this->user->id]]);
    flForcer($this, ['motif' => 'court'])->assertStatus(422);
    flForcer($this, ['hotes' => ['https://x.example.test']])->assertStatus(422);

    $jeton = $this->user->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($jeton)->postJson("/api/v1/envoi/campagnes/{$this->campagne}/forcer-liens", ['motif' => 'Lien voulu par le responsable', 'hotes' => [FL_DOMAINE]])
        ->assertForbidden();
    expect(DB::table('envoi_liens_forcages')->count())->toBe(0);
});

test('ENV-L5B forçage sans code de confirmation : 403 et rien d\'écrit', function () {
    $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/envoi/campagnes/{$this->campagne}/forcer-liens",
        ['motif' => 'Lien voulu par le responsable', 'hotes' => [FL_DOMAINE]],
        ['Origin' => 'http://localhost'],
    )->assertForbidden()->assertJsonPath('error', 'confirmation_requise');
    expect(DB::table('envoi_liens_forcages')->count())->toBe(0);
});

test('ENV-L5B forçage : ne lève JAMAIS le niveau 1, même sur l\'ensemble exact des hôtes forcés', function () {
    $corps = 'https://envoi.example.test/offre https://bit.ly/x';
    flForcer($this, ['hotes' => ['bit.ly', FL_DOMAINE]])->assertCreated();

    // Le seul motif restant est le raccourcisseur : le forçage s'est bien appliqué au niveau 2.
    expect(flPorte($this, $corps))->toBe(['Raccourcisseur de liens interdit : « bit.ly ».']);
});

test('ENV-L5B forçage : ne vaut que pour SA campagne, à contenu et hôtes égaux', function () {
    flForcer($this)->assertCreated();
    expect(flPorte($this))->toBe([]);
    $this->sequence = flAutreSequence($this);
    expect(flPorte($this))->not->toBe([]);
});

test('ENV-L5B porte : chaque lecture filtre l\'espace (la RLS est contournée sous le propriétaire)', function () {
    flForcer($this)->assertCreated();
    config(['envoi.liens.domaines_clients' => [FL_DOMAINE]]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    flPorte($this);
    $requetes = DB::getQueryLog();
    DB::disableQueryLog();

    $tables = [];
    foreach ($requetes as $q) {
        if (preg_match('/^select .* from "([a-z_]+)"/s', $q['query'], $m) === 1) {
            $tables[] = $m[1];
            expect($q['query'])->toContain('"workspace_id" = ?')->and($q['bindings'])->toContain($this->ws);
        }
    }
    expect($tables)->toContain('envoi_inscriptions_evenements', 'companies', 'envoi_sequences', 'envoi_campagnes', 'envoi_liens_forcages');
});

test('ENV-L5B forçage : journalisé, et la réponse dit que le domaine principal reste refusé', function () {
    config(['envoi.liens.site_principal' => 'principal.example.test']);
    $r = flForcer($this)->assertCreated();
    expect($r->json('avertissement'))->toContain('principal.example.test')->toContain('reste refusé, même forcé')
        ->and(DB::table('business_events')->where('workspace_id', $this->ws)->where('action', 'envoi.liens.force')->count())->toBe(1);
});

test('ENV-L5B porte : une réponse humaine de CETTE adresse fait une relance', function () {
    $entreprise = flEntreprise($this);
    $repondre = function (string $adresse) use ($entreprise) {
        $contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => $entreprise, 'last_name' => 'Fictif ' . $adresse]);
        $inscription = (string) Str::uuid();
        DB::table('envoi_inscriptions')->insert([
            'id' => $inscription, 'workspace_id' => $this->ws, 'sequence_id' => $this->sequence, 'contact_id' => $contact, 'entreprise_id' => $entreprise,
            'empreinte_adresse' => hash('sha256', $adresse), 'prochaine_echeance' => now(), 'version_figee' => '{}', 'statut' => 'terminee',
        ]);
        DB::table('envoi_inscriptions_evenements')->insert([
            'workspace_id' => $this->ws, 'inscription_id' => $inscription, 'entreprise_id' => $entreprise,
            'empreinte_adresse' => hash('sha256', $adresse), 'evenement' => 'reponse',
        ]);
    };
    $repondre('y@cible.example.test');
    expect(flPorte($this))->not->toBe([]);
    $repondre('x@cible.example.test');
    expect(flPorte($this))->toBe([]);
});

test('ENV-L5B porte : « clients » exige un domaine d\'envoi réservé, la fiche cliente ne suffit pas', function () {
    config(['envoi.liens.site_principal' => 'principal.example.test', 'envoi.liens.domaines_clients' => ['autre.example.test']]);
    $entreprise = flEntreprise($this, 'client');
    expect(flPorte($this, 'https://principal.example.test', [], $entreprise))->not->toBe([]);
    config(['envoi.liens.domaines_clients' => [FL_DOMAINE]]);
    expect(flPorte($this, 'https://principal.example.test', [], $entreprise))->toBe([]);
    config(['envoi.liens.domaines_clients' => [' ' . strtoupper(FL_DOMAINE)]]); // même lecture que la porte d'envoi
    expect(flPorte($this, 'https://principal.example.test', [], $entreprise))->toBe([]);
});

/** Un hôte et son état de surveillance. */
function flHote($t, string $hote, array $etat): void
{
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $t->ws, 'hote' => $hote, 'vu_le' => now(), 'cree_le' => now()->subDays(5)] + $etat);
}

test('ENV-L5B forçage : 409 et phrase claire si l\'hôte est suspendu, injoignable ou pas encore contrôlé ; rien d\'écrit', function (?array $etat, string $code, string $phrase) {
    config(['envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]);
    flHote($this, 'sain.example.test', ['non_liste_le' => now(), 'joignable_le' => now(), 'sonde_statut' => 'joignable']);
    if ($etat !== null) {
        flHote($this, FL_DOMAINE, array_map(fn ($v) => $v === 'maintenant' ? now() : $v, $etat));
    }
    $r = flForcer($this, ['hotes' => ['sain.example.test', strtoupper(FL_DOMAINE)]])->assertStatus(409)->assertJsonPath('error', $code);
    expect($r->json('message'))->toContain(FL_DOMAINE)->toContain($phrase)->not->toContain('sain.example.test')
        ->and(DB::table('envoi_liens_forcages')->count())->toBe(0)
        ->and(DB::table('business_events')->where('action', 'envoi.liens.force')->count())->toBe(0);
})->with([
    'suspendu' => [['suspendu_le' => 'maintenant', 'non_liste_le' => 'maintenant', 'joignable_le' => 'maintenant', 'sonde_statut' => 'joignable'], 'hote_suspendu', 'liste noire'],
    'injoignable' => [['non_liste_le' => 'maintenant', 'sonde_statut' => 'injoignable'], 'lien_injoignable', 'ne répond pas'],
    'suspendu ET injoignable : la suspension d\'abord' => [['suspendu_le' => 'maintenant', 'sonde_statut' => 'injoignable'], 'hote_suspendu', 'liste noire'],
    'jamais contrôlé' => [null, 'controle_en_attente', 'pas encore'],
    'contrôle trop ancien' => [['non_liste_le' => '2026-01-01 00:00:00+00', 'joignable_le' => 'maintenant', 'sonde_statut' => 'joignable'], 'controle_en_attente', 'pas encore'],
]);

test('ENV-L5B forçage : le 409 tombe AVANT de demander un code ; un parent suspendu compte ; un autre espace ne compte pas', function () {
    flHote($this, 'example.test', ['suspendu_le' => now()]);
    $forcer = fn () => $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson(
        "/api/v1/envoi/campagnes/{$this->campagne}/forcer-liens",
        ['motif' => 'Lien voulu par le responsable', 'hotes' => [FL_DOMAINE]],
        ['Origin' => 'http://localhost'],
    );
    $forcer()->assertStatus(409)->assertJsonPath('error', 'hote_suspendu');
    WorkspaceContext::set($this->ws);
    DB::table('envoi_liens_hotes')->where('hote', 'example.test')->update(['suspendu_le' => null]);
    $autre = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'fl-' . Str::random(8), 'name' => 'Autre espace', 'settings' => []])->id;
    WorkspaceContext::run($autre, fn () => DB::table('envoi_liens_hotes')->insert(['workspace_id' => $autre, 'hote' => FL_DOMAINE, 'suspendu_le' => now(), 'vu_le' => now(), 'cree_le' => now()]));
    $forcer()->assertForbidden()->assertJsonPath('error', 'confirmation_requise');
});

test('ENV-L5B forçage : hôtes contrôlés et sains, surveillance allumée => autorisé', function () {
    config(['envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]);
    flHote($this, FL_DOMAINE, ['non_liste_le' => now(), 'joignable_le' => now(), 'sonde_statut' => 'joignable']);
    flForcer($this)->assertCreated();
});
