<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\ListesNoires\ResolveurDns as ResolveurListes;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\ContratOpenApiEnvoi;

uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 10:00:00 UTC');
    Http::preventStrayRequests();
    $this->app->bind(ResolveurListes::class, fn () => throw new RuntimeException('Réseau interdit.'));
    config(['envoi.reel_actif' => false]);
});

afterEach(function () {
    Carbon::setTestNow();
    config(['envoi.reel_actif' => false]);
});

/** Aucun secret ni valeur de configuration dans la réponse (même esprit que `sansSecret` de InfrastructureLectureTest). */
function mrSansSecret(string $json): void
{
    foreach (['srv.example', 'secret-de-test', 'TUNNEL', 'IDENTIFIANT-CHIFFRE'] as $s) {
        expect($json)->not->toContain($s);
    }
    expect(preg_match('/\b(10|127)\.\d+\.\d+\.\d+\b|\b192\.168\.|hmac|identifiants?_chiffres|url_base|BEGIN [A-Z ]*KEY|dkim_prive|"port"\s*:|"hote"|tunnel/i', $json))->toBe(0);
}

/** @return array{ws: Workspace, id: int, nom: string} un espace avec un domaine (dates DNS posées si $complet). */
function mrSemer(object $t, bool $complet, string $nom = 'prospection-a.example'): array
{
    $ws = \Closure::bind(fn () => $this->espace(true), $t, BaseRoutesEnvoi::class)();
    $id = WorkspaceContext::run($ws->id, function () use ($ws, $nom, $complet) {
        $dates = $complet ? ['spf_verifie_le' => '2026-12-20 08:00:00+00', 'dkim_verifie_le' => '2026-12-20 08:00:00+00', 'dmarc_verifie_le' => '2026-12-20 08:00:00+00'] : [];

        return (int) DB::table('envoi_domaines')->insertGetId(['workspace_id' => $ws->id, 'nom' => $nom, 'achete_le' => '2026-10-01'] + $dates);
    });

    return ['ws' => $ws, 'id' => $id, 'nom' => $nom];
}

function mrBoiteAvecAcces(string $ws, string $nom, bool $acces): void
{
    WorkspaceContext::run($ws, function () use ($ws, $nom, $acces) {
        $b = (string) DB::table('envoi_boites')->insertGetId([
            'workspace_id' => $ws, 'adresse' => 'boite@' . $nom, 'hote' => 'smtp.exemple.test', 'port' => 587, 'identifiants_chiffres' => 'IDENTIFIANT-CHIFFRE-XYZ',
        ], 'id');
        if ($acces) {
            DB::table('envoi_boites_acces_imap')->insert([
                'workspace_id' => $ws, 'boite_id' => $b, 'hote' => 'imap.gmail.com', 'port' => 993, 'dossier' => 'INBOX', 'identifiant_chiffre' => 'IDENTIFIANT-CHIFFRE-XYZ', 'actif' => true,
            ]);
        }
    });
}

function mrDns(string $ws, string $nom, bool $pret, string $quand): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_controles_dns')->insert([
        'workspace_id' => $ws, 'domaine' => $nom, 'controle_le' => $quand, 'pret' => $pret, 'pause' => false, 'resultats' => json_encode([]),
    ]));
}

function mrEssai(string $ws, string $fin, bool $reussi = true): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_essais_blanc')->insert([
        'workspace_id' => $ws, 'auteur' => 'test', 'debut' => $fin, 'fin' => $fin, 'reussi' => $reussi,
    ]));
}

/** @param array<string, mixed> $j @return array<string, mixed> */
function mrEtape(array $j, string $code): array
{
    foreach ($j['etapes'] as $e) {
        if ($e['code'] === $code) {
            return $e;
        }
    }
    throw new RuntimeException("étape absente : $code");
}

function mrCompte(object $t, Workspace $ws, string $role): User
{
    return \Closure::bind(fn () => $this->compte($ws, $role), $t, BaseRoutesEnvoi::class)();
}

function mrLire(object $t, Workspace $ws, string $query = '', string $role = 'admin'): mixed
{
    return $t->actingAs(mrCompte($t, $ws, $role))->getJson('/api/v1/envoi/mise-en-route' . $query);
}

test('1. espace vide : 7 étapes, domaine à faire avec son lien, contrat tenu', function () {
    $ws = $this->espace(true);
    $j = mrLire($this, $ws)->assertOk()->json();
    expect($j['domaines'])->toBe([])->and($j['domaine_id'])->toBeNull()->and($j['etapes'])->toHaveCount(7)
        ->and(array_column($j['etapes'], 'code'))->toBe(['domaine', 'dns', 'signature', 'boite', 'serveur', 'chauffe', 'test']);
    $d = mrEtape($j, 'domaine');
    expect($d['etat'])->toBe('a_faire')->and($d['lien'])->toBe(['libelle' => 'Ajouter un domaine', 'vers' => '/envoi/domaines']);
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/mise-en-route', 'get', 200, $j))->toBe([]);
});

test('2. domaine prêt de bout en bout : tout est prêt sauf le serveur (faux serveur)', function () {
    $s = mrSemer($this, true);
    mrBoiteAvecAcces($s['ws']->id, $s['nom'], true);
    mrDns($s['ws']->id, $s['nom'], true, '2026-12-20 08:00:00+00');
    mrEssai($s['ws']->id, '2026-12-19 10:00:00+00');
    $j = mrLire($this, $s['ws'])->assertOk()->json();
    foreach (['domaine', 'dns', 'signature', 'boite', 'test'] as $c) {
        expect(mrEtape($j, $c)['etat'])->toBe('pret', $c);
    }
    $srv = mrEtape($j, 'serveur');
    expect($srv['etat'])->toBe('a_faire')->and($srv['lien'])->toBe(['libelle' => 'Saisir le code', 'vers' => '/envoi/serveurs']);
    expect(mrEtape($j, 'chauffe')['etat'])->toBe('a_verifier');
    expect($j['resume'])->toBe(['prets' => 5, 'a_faire' => 1, 'a_verifier' => 1]);
    expect($j['domaines'])->toBe([['id' => (string) $s['id'], 'nom' => $s['nom']]])->and($j['domaine_id'])->toBe((string) $s['id']);
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/mise-en-route', 'get', 200, $j))->toBe([]);
});

test('3. DKIM non vérifié : signature à faire, lien vers la fiche du domaine', function () {
    $s = mrSemer($this, false);
    $e = mrEtape(mrLire($this, $s['ws'])->assertOk()->json(), 'signature');
    expect($e['etat'])->toBe('a_faire')->and($e['lien'])->toBe(['libelle' => 'Créer la signature', 'vers' => '/envoi/domaines/' . $s['id']]);
});

test('4. essai à blanc de 8 jours : test à vérifier, lien vers le feu vert', function () {
    $s = mrSemer($this, true);
    mrEssai($s['ws']->id, '2026-12-13 10:00:00+00');
    $e = mrEtape(mrLire($this, $s['ws'])->assertOk()->json(), 'test');
    expect($e['etat'])->toBe('a_verifier')->and($e['lien'])->toBe(['libelle' => "Préparer l'essai", 'vers' => '/envoi/sante/feu-vert']);
});

test('5. DNS : jamais contrôlé = à vérifier ; contrôlé mais pas prêt = à faire', function () {
    $s = mrSemer($this, true);
    expect(mrEtape(mrLire($this, $s['ws'])->assertOk()->json(), 'dns')['etat'])->toBe('a_verifier');
    mrDns($s['ws']->id, $s['nom'], false, '2026-12-20 08:00:00+00');
    $e = mrEtape(mrLire($this, $s['ws'])->assertOk()->json(), 'dns');
    expect($e['etat'])->toBe('a_faire')->and($e['lien'])->toBe(['libelle' => 'Voir le domaine', 'vers' => '/envoi/domaines/' . $s['id']]);
});

test('6. envois_reels_actifs suit la configuration', function () {
    $ws = $this->espace(true);
    config(['envoi.reel_actif' => false]);
    expect(mrLire($this, $ws)->assertOk()->json('envois_reels_actifs'))->toBeFalse();
    config(['envoi.reel_actif' => true]);
    expect(mrLire($this, $ws)->assertOk()->json('envois_reels_actifs'))->toBeTrue();
    config(['envoi.reel_actif' => false]);
});

test('7. ni adresse ni secret du serveur dans la réponse, seulement des booléens', function () {
    $s = mrSemer($this, true);
    config(['envoi.serveur.urls' => ['x' => 'https://srv.example'], 'envoi.serveur.secrets' => ['x' => 'secret-de-test']]);
    $r = mrLire($this, $s['ws'])->assertOk();
    mrSansSecret($r->getContent());
});

test('8. isolement : autre espace, id mal formé, liste des domaines', function () {
    $a = mrSemer($this, true, 'prospection-a.example');
    $b = mrSemer($this, true, 'prospection-b.example');
    mrLire($this, $a['ws'], '?domaine_id=' . $b['id'])->assertNotFound();
    mrLire($this, $a['ws'], '?domaine_id=pas-un-id')->assertNotFound();
    $j = mrLire($this, $a['ws'])->assertOk()->json();
    expect(array_column($j['domaines'], 'nom'))->toBe(['prospection-a.example']);
    expect(json_encode($j))->not->toContain('prospection-b');
});

test('9. rôles : 403, 404 sans produit envoi, 401 sans session, 405 en POST', function () {
    $s = mrSemer($this, true);
    foreach (['operator', 'viewer'] as $role) {
        mrLire($this, $s['ws'], '', $role)->assertForbidden();
    }
    $this->actingAs(mrCompte($this, $this->espace(false), 'owner'))->getJson('/api/v1/envoi/mise-en-route')->assertNotFound();
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/envoi/mise-en-route')->assertUnauthorized();
    $this->actingAs(mrCompte($this, $s['ws'], 'owner'))->postJson('/api/v1/envoi/mise-en-route', [])->assertStatus(405);
});

test('10. aucun réseau : la lecture complète passe sans requête sortante ni résolution', function () {
    $s = mrSemer($this, true);
    mrBoiteAvecAcces($s['ws']->id, $s['nom'], true);
    mrLire($this, $s['ws'])->assertOk();
    expect($this->resolutions)->toBe(0);
});

test('11. lecture seule : aucune ligne envoi_* ajoutée ni retirée', function () {
    $s = mrSemer($this, true);
    mrBoiteAvecAcces($s['ws']->id, $s['nom'], true);
    $compter = function (): array {
        $n = [];
        foreach (DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename LIKE 'envoi\\_%' ORDER BY 1") as $t) {
            $n[$t->tablename] = (int) DB::table($t->tablename)->count();
        }

        return $n;
    };
    $avant = $compter();
    mrLire($this, $s['ws'])->assertOk();
    expect($compter())->toBe($avant);
});
