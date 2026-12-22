<?php

namespace Tests\Feature\Envoi\Dns;

use App\Envoi\Dns\ResolveurDns;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

uses(BaseRoutesEnvoi::class)->group('envoi');

/** C4 / PR-10 : les paramètres DNS vivent en base ; la requête HTTP lit, la tâche planifiée interroge le réseau. Domaines fictifs, IP de documentation. */
const DOM_C4 = 'envoi-fictif-c4.example.test';

/** Résolveur : toute interrogation lève une exception (preuve qu'aucun appel réseau n'a lieu). */
final class ResolveurInterditC4 implements ResolveurDns
{
    private function non(): never
    {
        throw new \RuntimeException('appel réseau interdit dans une requête HTTP');
    }

    public function txt(string $nom): array
    {
        $this->non();
    }

    public function a(string $nom): array
    {
        $this->non();
    }

    public function aaaa(string $nom): array
    {
        $this->non();
    }

    public function ptr(string $ip): array
    {
        $this->non();
    }

    public function mx(string $nom): array
    {
        $this->non();
    }

    public function politiqueMtaSts(string $domaine): ?string
    {
        $this->non();
    }
}

/** Résolveur « tout va bien » pour DOM_C4 (aucun réseau). */
final class ResolveurConformeC4 implements ResolveurDns
{
    public function txt(string $nom): array
    {
        return match ($nom) {
            DOM_C4, 'bounce.' . DOM_C4 => ['v=spf1 ip4:192.0.2.10 -all'],
            's1._domainkey.' . DOM_C4 => ['v=DKIM1; k=rsa; p=' . base64_encode(str_repeat('k', 300))],
            '_dmarc.' . DOM_C4 => ['v=DMARC1; p=none; rua=mailto:rapports@' . DOM_C4],
            default => [],
        };
    }

    public function a(string $nom): array
    {
        return $nom === 'mail.' . DOM_C4 ? ['192.0.2.10'] : [];
    }

    public function aaaa(string $nom): array
    {
        return [];
    }

    public function ptr(string $ip): array
    {
        return $ip === '192.0.2.10' ? ['mail.' . DOM_C4] : [];
    }

    public function mx(string $nom): array
    {
        return $nom === 'bounce.' . DOM_C4 ? ['reception.rebonds.example.test'] : [];
    }

    public function politiqueMtaSts(string $domaine): ?string
    {
        return null;
    }
}

/** @return array{a: Workspace, b: Workspace, owner: User, ownerB: User, domaineA: int, domaineB: int} */
function semerC4(object $t): array
{
    $nouvel = \Closure::bind(fn () => $this->espace(true), $t, BaseRoutesEnvoi::class);
    $a = $nouvel();
    $b = $nouvel();
    $ids = [];
    foreach (['a' => $a, 'b' => $b] as $cle => $ws) {
        // Même nom de domaine dans les deux espaces : l'isolement ne tient qu'à la RLS et au filtre d'espace.
        $ids[$cle] = WorkspaceContext::run($ws->id, fn () => (int) DB::table('envoi_domaines')->insertGetId(['workspace_id' => $ws->id, 'nom' => DOM_C4, 'achete_le' => '2026-10-01', 'flux' => 'prospection']));
    }
    config(['envoi.dns.domaines' => [DOM_C4 => ['selecteur' => 's1', 'helo' => 'mail.' . DOM_C4, 'ip' => '192.0.2.10']]]);
    $compte = fn ($ws) => \Closure::bind(fn () => $this->compte($ws, 'owner'), $t, BaseRoutesEnvoi::class)();

    return ['a' => $a, 'b' => $b, 'owner' => $compte($a), 'ownerB' => $compte($b), 'domaineA' => $ids['a'], 'domaineB' => $ids['b']];
}

test('POST dns/verifier : lit la base, aucun appel réseau (HTTP bloqué, résolveur qui lève)', function () {
    $s = semerC4($this);
    Http::preventStrayRequests();
    $this->app->instance(ResolveurDns::class, new ResolveurInterditC4);
    $r = $this->actingAs($s['owner'])->postJson('/api/v1/envoi/domaines/' . $s['domaineA'] . '/dns/verifier')->assertOk();
    expect($r->json('pret'))->toBeFalse()->and($r->json('pause'))->toBeFalse();
    foreach ($r->json('dns') as $ligne) {
        expect($ligne['etat'])->toBe('absent');
    }
    Http::assertNothingSent();
});

test('la tâche planifiée écrit le résultat ; la requête HTTP le relit sans réseau', function () {
    $s = semerC4($this);
    $this->app->instance(ResolveurDns::class, new ResolveurConformeC4);
    $this->artisan('envoi:controle-dns');

    $lignes = WorkspaceContext::run($s['a']->id, fn () => DB::table('envoi_domaines_parametres_dns')->where('domaine', DOM_C4)->get()->keyBy('role'));
    expect($lignes->keys()->sort()->values()->all())->toBe(['bounce_mx', 'dkim', 'dmarc', 'spf'])
        ->and($lignes['spf']->conforme)->toBeTrue()
        ->and($lignes['spf']->valeur_lue)->toStartWith('v=spf1')
        ->and($lignes['spf']->valeur_attendue)->toBe('v=spf1 ip4:192.0.2.10 -all')
        ->and($lignes['dkim']->selecteur_dkim)->toBe('s1')
        ->and($lignes['spf']->controle_le)->not->toBeNull();

    Http::preventStrayRequests();
    $this->app->instance(ResolveurDns::class, new ResolveurInterditC4);
    $r = $this->actingAs($s['owner'])->postJson('/api/v1/envoi/domaines/' . $s['domaineA'] . '/dns/verifier')->assertOk();
    expect($r->json('pret'))->toBeTrue();
    $etats = array_column($r->json('dns'), 'etat', 'role');
    expect($etats['spf'])->toBe('ok')->and($etats['dkim'])->toBe('ok');
});

test('isolement : le résultat écrit pour un espace n’est ni lu ni visible depuis l’autre', function () {
    $s = semerC4($this);
    $this->app->instance(ResolveurDns::class, new ResolveurConformeC4);
    $this->artisan('envoi:controle-dns');
    // Les deux espaces portent le même nom de domaine : on efface le résultat d'un seul côté (connexion propriétaire, hors RLS) pour les distinguer.
    DB::table('envoi_domaines_parametres_dns')->where('workspace_id', $s['b']->id)->update(['controle_le' => null]);

    $this->app->instance(ResolveurDns::class, new ResolveurInterditC4);
    expect($this->actingAs($s['owner'])->postJson('/api/v1/envoi/domaines/' . $s['domaineA'] . '/dns/verifier')->json('pret'))->toBeTrue();
    expect($this->actingAs($s['ownerB'])->postJson('/api/v1/envoi/domaines/' . $s['domaineB'] . '/dns/verifier')->json('pret'))->toBeFalse();
    $this->actingAs($s['ownerB'])->postJson('/api/v1/envoi/domaines/' . $s['domaineA'] . '/dns/verifier')->assertNotFound();
    expect(WorkspaceContext::run($s['b']->id, fn () => DB::table('envoi_domaines_parametres_dns')->where('workspace_id', $s['a']->id)->count()))->toBe(0);
});

test('aucun DELETE : ni dans le dépôt, ni dans la migration (REVOKE), ni dans le code qui écrit', function () {
    $depot = (string) file_get_contents(app_path('Envoi/Dns/DepotParametresDns.php'));
    expect(stripos($depot, 'delete'))->toBeFalse()->and(stripos($depot, 'truncate'))->toBeFalse();
    $migration = (string) file_get_contents(database_path('migrations/2026_12_22_000100_envoi_domaines_parametres_dns.php'));
    expect($migration)->toContain('REVOKE DELETE, TRUNCATE')->and($migration)->toContain('FORCE ROW LEVEL SECURITY');
});
