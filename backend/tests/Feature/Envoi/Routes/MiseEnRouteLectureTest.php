<?php

namespace Tests\Feature\Envoi\Routes;

use App\Envoi\Dns\ResolveurDns as ResolveurDnsEnvoi;
use App\Envoi\ListesNoires\ResolveurDns as ResolveurListes;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\TestCase;

uses(BaseRoutesEnvoi::class)->group('envoi');

/** Marqueurs « secrets » : aucun ne doit ressortir. Données fictives seulement (`*.example`, `*.test`). */
const SECRETS_MER = ['secret-de-test', 'srv.example', 'IDENTIFIANT-CHIFFRE-XYZ', 'HOTE-SMTP-SECRET'];

function sansSecretMiseEnRoute(string $json): void
{
    foreach (SECRETS_MER as $secret) {
        expect($json)->not->toContain($secret);
    }
    expect(preg_match('/\b(10|127)\.\d+\.\d+\.\d+\b|\b192\.168\.|\b172\.(1[6-9]|2\d|3[01])\.|hmac|identifiants?_chiffres|url_base|BEGIN [A-Z ]*KEY|dkim_prive|"port"\s*:|"hote"|tunnel/i', $json))->toBe(0);
}

/**
 * Domaine prospection-a.example, prêt partout sauf le serveur (adaptateur `faux`) et la chauffe (aucun envoi).
 *
 * @param  array<string, mixed>  $domaine  surcharge des colonnes de envoi_domaines
 * @return array{id: int, nom: string}
 */
function semerDomainePret(Workspace $ws, string $nom = 'prospection-a.example', array $domaine = [], bool $dnsPret = true, string $controle = '2026-12-20 08:00:00+00', ?string $essai = '2026-12-19 09:00:00+00'): array
{
    return WorkspaceContext::run($ws->id, function () use ($ws, $nom, $domaine, $dnsPret, $controle, $essai) {
        $id = (int) DB::table('envoi_domaines')->insertGetId(['workspace_id' => $ws->id, 'nom' => $nom, 'achete_le' => '2026-10-01',
            'spf_verifie_le' => '2026-12-01 08:00:00+00', 'dkim_verifie_le' => '2026-12-01 08:00:00+00', 'dmarc_verifie_le' => '2026-12-01 08:00:00+00'] + $domaine);
        $boite = (string) DB::table('envoi_boites')->insertGetId(['workspace_id' => $ws->id, 'adresse' => 'boite@' . $nom, 'hote' => 'HOTE-SMTP-SECRET.example.invalid',
            'port' => 587, 'identifiants_chiffres' => 'IDENTIFIANT-CHIFFRE-XYZ'], 'id');
        DB::table('envoi_boites_acces_imap')->insert(['workspace_id' => $ws->id, 'boite_id' => $boite, 'hote' => 'imap.gmail.com', 'port' => 993,
            'dossier' => 'INBOX', 'identifiant_chiffre' => 'IDENTIFIANT-CHIFFRE-XYZ', 'actif' => true]);
        DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws->id, 'domaine' => $nom, 'controle_le' => $controle, 'pret' => $dnsPret, 'pause' => false, 'resultats' => json_encode(['spf_present' => 'ok'])]);
        if ($essai !== null) {
            DB::table('envoi_essais_blanc')->insert(['workspace_id' => $ws->id, 'auteur' => 'proprietaire', 'debut' => $essai, 'fin' => $essai, 'reussi' => true]);
        }

        return ['id' => $id, 'nom' => $nom];
    });
}

/** @return array<string, array<string, mixed>> étapes indexées par code */
function etapesMiseEnRoute(array $j): array
{
    expect($j['etapes'])->toHaveCount(7)->and(array_column($j['etapes'], 'code'))->toBe(['domaine', 'dns', 'signature', 'boite', 'serveur', 'chauffe', 'test']);

    return array_column($j['etapes'], null, 'code');
}

function lireMiseEnRoute(TestCase $t, User $compte, string $query = ''): TestResponse
{
    return $t->actingAs($compte)->getJson('/api/v1/envoi/mise-en-route' . $query);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 10:00:00 UTC');
    Http::preventStrayRequests();
    $this->app->bind(ResolveurListes::class, fn () => throw new RuntimeException('Réseau interdit.'));
    $this->app->bind(ResolveurDnsEnvoi::class, fn () => throw new RuntimeException('Réseau interdit.'));
});

afterEach(function () {
    Carbon::setTestNow();
    config(['envoi.reel_actif' => false]);
});

test('1. espace vide : 200, aucun domaine, sept étapes, le contrat tient', function () {
    $r = lireMiseEnRoute($this, $this->compte($this->espace(true), 'admin'))->assertOk();
    $j = $r->json();
    expect($j['domaines'])->toBe([])->and($j['domaine_id'])->toBeNull();
    expect(etapesMiseEnRoute($j)['domaine'])->toMatchArray(['etat' => 'a_faire', 'lien' => ['libelle' => 'Ajouter un domaine', 'vers' => '/envoi/domaines']]);
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/mise-en-route', 'get', 200, $j))->toBe([]);
});

test('2. domaine prêt : domaine, signature, boîte et test prêts ; serveur à faire (faux serveur) ; résumé juste ; aucun réseau', function () {
    $espace = $this->espace(true);
    $d = semerDomainePret($espace);
    $r = lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk();
    $j = $r->json();
    $e = etapesMiseEnRoute($j);
    expect($j['domaine_id'])->toBe((string) $d['id'])->and($j['domaines'])->toBe([['id' => (string) $d['id'], 'nom' => 'prospection-a.example']]);
    foreach (['domaine', 'dns', 'signature', 'boite', 'test'] as $code) {
        expect($e[$code]['etat'])->toBe('pret');
    }
    expect($e['serveur'])->toMatchArray(['etat' => 'a_faire', 'que_faire' => 'Brancher le serveur d’envoi', 'lien' => ['libelle' => 'Saisir le code', 'vers' => '/envoi/serveurs']]);
    expect($e['chauffe']['etat'])->toBe('a_verifier');
    expect($j['resume'])->toBe(['prets' => 5, 'a_faire' => 1, 'a_verifier' => 1]);
    expect(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/mise-en-route', 'get', 200, $j))->toBe([]);
    expect($this->resolutions)->toBe(0); // 10. aucun ServeurEnvoi, aucun réseau (preventStrayRequests, résolveurs qui lèvent)
});

test('3. signature non vérifiée : à faire, avec le lien vers la fiche du domaine', function () {
    $espace = $this->espace(true);
    $d = semerDomainePret($espace, domaine: ['dkim_verifie_le' => null]);
    $e = etapesMiseEnRoute(lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk()->json());
    expect($e['signature'])->toMatchArray(['etat' => 'a_faire', 'lien' => ['libelle' => 'Créer la signature', 'vers' => '/envoi/domaines/' . $d['id']]]);
});

test('4. essai à blanc de 8 jours : à vérifier, lien vers le feu vert', function () {
    $espace = $this->espace(true);
    semerDomainePret($espace, essai: '2026-12-13 09:00:00+00');
    $e = etapesMiseEnRoute(lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk()->json());
    expect($e['test'])->toMatchArray(['etat' => 'a_verifier', 'lien' => ['libelle' => 'Préparer l’essai', 'vers' => '/envoi/sante/feu-vert']]);
});

test('5. contrôle DNS : jamais fait ou ancien = à vérifier ; fait mais pas prêt = à faire', function () {
    $sans = $this->espace(true);
    WorkspaceContext::run($sans->id, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $sans->id, 'nom' => 'prospection-b.example', 'achete_le' => '2026-10-01']));
    expect(etapesMiseEnRoute(lireMiseEnRoute($this, $this->compte($sans, 'admin'))->assertOk()->json())['dns']['etat'])->toBe('a_verifier');

    $vieux = $this->espace(true);
    semerDomainePret($vieux, controle: '2026-12-10 08:00:00+00');
    expect(etapesMiseEnRoute(lireMiseEnRoute($this, $this->compte($vieux, 'admin'))->assertOk()->json())['dns']['etat'])->toBe('a_verifier');

    $pasPret = $this->espace(true);
    semerDomainePret($pasPret, dnsPret: false);
    expect(etapesMiseEnRoute(lireMiseEnRoute($this, $this->compte($pasPret, 'admin'))->assertOk()->json())['dns']['etat'])->toBe('a_faire');
});

test('6. envois_reels_actifs suit config envoi.reel_actif', function () {
    $espace = $this->espace(true);
    config(['envoi.reel_actif' => false]);
    expect(lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk()->json('envois_reels_actifs'))->toBeFalse();
    config(['envoi.reel_actif' => true]);
    expect(lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk()->json('envois_reels_actifs'))->toBeTrue();
    config(['envoi.reel_actif' => false]);
});

test('7. la configuration du serveur ne sort jamais : ni adresse, ni secret', function () {
    config(['envoi.serveur.urls' => ['x' => 'https://srv.example'], 'envoi.serveur.secrets' => ['x' => 'secret-de-test']]);
    $espace = $this->espace(true);
    semerDomainePret($espace);
    $r = lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk();
    expect($r->getContent())->not->toContain('srv.example')->not->toContain('secret-de-test');
    sansSecretMiseEnRoute($r->getContent());
});

test('8. isolement : un domaine d’un autre espace ou un id mal formé donne 404, la liste ne montre que son espace', function () {
    $espace = $this->espace(true);
    $autre = $this->espace(true);
    semerDomainePret($espace);
    $dAutre = semerDomainePret($autre, 'prospection-z.example');
    $j = lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk()->json();
    expect(array_column($j['domaines'], 'nom'))->toBe(['prospection-a.example']);
    lireMiseEnRoute($this, $this->compte($espace, 'admin'), '?domaine_id=' . $dAutre['id'])->assertNotFound();
    lireMiseEnRoute($this, $this->compte($espace, 'admin'), '?domaine_id=pas-un-id')->assertNotFound();
});

test('9. rôles : operator et viewer 403, sans produit envoi 404, sans session 401, POST 405', function () {
    $espace = $this->espace(true);
    foreach (['operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($espace, $role))->getJson('/api/v1/envoi/mise-en-route')->assertForbidden();
    }
    $this->actingAs($this->compte($this->espace(false), 'owner'))->getJson('/api/v1/envoi/mise-en-route')->assertNotFound();
    $this->actingAs($this->compte($espace, 'owner'))->postJson('/api/v1/envoi/mise-en-route', [])->assertStatus(405);
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/envoi/mise-en-route')->assertUnauthorized();
});

test('11. lecture seule : aucune ligne ajoutée ni retirée dans les tables envoi_*', function () {
    $espace = $this->espace(true);
    semerDomainePret($espace);
    $compter = function (): array {
        $n = [];
        foreach (DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_name LIKE 'envoi\\_%' ORDER BY 1") as $t) {
            $n[$t->table_name] = DB::table($t->table_name)->count();
        }

        return $n;
    };
    $avant = $compter();
    lireMiseEnRoute($this, $this->compte($espace, 'admin'))->assertOk();
    expect($compter())->toBe($avant);
});
