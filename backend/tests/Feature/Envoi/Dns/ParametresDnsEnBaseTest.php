<?php

namespace Tests\Feature\Envoi\Dns;

use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Dns\ConfigurationDomaine;
use App\Envoi\Dns\ControleQuotidien;
use App\Envoi\Dns\ControleurDns;
use App\Envoi\Dns\DepotControlesDnsDb;
use App\Envoi\Dns\DepotParametresDns;
use App\Envoi\Dns\PlanDns;
use App\Envoi\Dns\ResolveurDns;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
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
    expect($r->json('pret'))->toBeFalse()->and($r->json('pause'))->toBeFalse()
        ->and($r->json('controle'))->toBe('jamais')->and($r->json('controle_le'))->toBeNull()
        ->and($r->json('message'))->toContain('envoi:controle-dns');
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
    expect($lignes->keys()->sort()->values()->all())->toBe(['bounce_mx', 'bounce_spf', 'dkim', 'dmarc', 'helo', 'mta_sts', 'ptr', 'spf', 'tls_rpt'])
        ->and($lignes['spf']->conforme)->toBeTrue()
        ->and($lignes['spf']->valeur_lue)->toStartWith('v=spf1')
        ->and($lignes['spf']->valeur_attendue)->toBe('v=spf1 ip4:192.0.2.10 -all')
        ->and($lignes['dkim']->selecteur_dkim)->toBe('s1')
        ->and($lignes['spf']->controle_le)->not->toBeNull();

    Http::preventStrayRequests();
    $this->app->instance(ResolveurDns::class, new ResolveurInterditC4);
    $r = $this->actingAs($s['owner'])->postJson('/api/v1/envoi/domaines/' . $s['domaineA'] . '/dns/verifier')->assertOk();
    expect($r->json('pret'))->toBeTrue()->and($r->json('controle'))->toBe('ok')->and($r->json('controle_le'))->not->toBeNull();
    $etats = array_column($r->json('dns'), 'etat', 'role');
    expect($etats['spf'])->toBe('ok')->and($etats['dkim'])->toBe('ok')->and($etats['ptr'])->toBe('ok')->and($etats['helo'])->toBe('ok')->and($etats['bounce_spf'])->toBe('ok');
    expect(json_encode($r->json()))->not->toContain('valeur_lue');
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
});

test('aucun DELETE : ni dans le dépôt, ni dans la migration (REVOKE), ni dans le code qui écrit', function () {
    $depot = (string) file_get_contents(app_path('Envoi/Dns/DepotParametresDns.php'));
    expect(stripos($depot, 'delete'))->toBeFalse()->and(stripos($depot, 'truncate'))->toBeFalse();
    $migration = (string) file_get_contents(database_path('migrations/2026_12_22_000200_envoi_domaines_parametres_dns.php'));
    expect($migration)->toContain('REVOKE DELETE, TRUNCATE')->and($migration)->toContain('FORCE ROW LEVEL SECURITY');
});

/** Résolveur « tout va bien » sauf le PTR (ne correspond pas au HELO). */
final class ResolveurPtrKoC4 implements ResolveurDns
{
    private readonly ResolveurConformeC4 $base;

    public function __construct()
    {
        $this->base = new ResolveurConformeC4;
    }

    public function txt(string $nom): array
    {
        return $this->base->txt($nom);
    }

    public function a(string $nom): array
    {
        return $this->base->a($nom);
    }

    public function aaaa(string $nom): array
    {
        return [];
    }

    public function ptr(string $ip): array
    {
        return ['autre-nom.' . DOM_C4];
    }

    public function mx(string $nom): array
    {
        return $this->base->mx($nom);
    }

    public function politiqueMtaSts(string $domaine): ?string
    {
        return null;
    }
}

/** Compte les interrogations DNS. */
final class ResolveurCompteurC4 implements ResolveurDns
{
    public int $appels = 0;

    public function __construct(private readonly ResolveurDns $base) {}

    public function txt(string $nom): array
    {
        $this->appels++;

        return $this->base->txt($nom);
    }

    public function a(string $nom): array
    {
        $this->appels++;

        return $this->base->a($nom);
    }

    public function aaaa(string $nom): array
    {
        $this->appels++;

        return $this->base->aaaa($nom);
    }

    public function ptr(string $ip): array
    {
        $this->appels++;

        return $this->base->ptr($ip);
    }

    public function mx(string $nom): array
    {
        $this->appels++;

        return $this->base->mx($nom);
    }

    public function politiqueMtaSts(string $domaine): ?string
    {
        $this->appels++;

        return $this->base->politiqueMtaSts($domaine);
    }
}

test('SPF, DKIM et DMARC conformes mais PTR en échec : pret faux, la ligne ptr est « different »', function () {
    $s = semerC4($this);
    $this->app->instance(ResolveurDns::class, new ResolveurPtrKoC4);
    $this->artisan('envoi:controle-dns');
    $this->app->instance(ResolveurDns::class, new ResolveurInterditC4);
    $r = $this->actingAs($s['owner'])->postJson('/api/v1/envoi/domaines/' . $s['domaineA'] . '/dns/verifier')->assertOk();
    $etats = array_column($r->json('dns'), 'etat', 'role');
    expect($r->json('pret'))->toBeFalse()->and($r->json('controle'))->toBe('ko')
        ->and($etats['spf'])->toBe('ok')->and($etats['dkim'])->toBe('ok')->and($etats['dmarc'])->toBe('ok')
        ->and($etats['ptr'])->toBe('different');
});

test('tous les points du rapport sont rangés dans un rôle stocké (aucun point jeté)', function () {
    $codes = array_merge(...array_values(DepotParametresDns::POINTS));
    expect(array_diff(PlanDns::codesPointsDeControle(), $codes))->toBe([])->and(array_diff($codes, PlanDns::codesPointsDeControle()))->toBe([])
        ->and(array_keys(DepotParametresDns::POINTS))->toBe(array_keys(DepotParametresDns::ROLES));
});

test('fraîcheur : un résultat de plus de 48 h n’est pas « prêt » ; controle_le est renvoyé', function () {
    $s = semerC4($this);
    Carbon::setTestNow(Carbon::parse('2026-12-22 06:00:00', 'UTC'));
    $this->app->instance(ResolveurDns::class, new ResolveurConformeC4);
    $this->artisan('envoi:controle-dns');
    $this->app->instance(ResolveurDns::class, new ResolveurInterditC4);
    $url = '/api/v1/envoi/domaines/' . $s['domaineA'] . '/dns/verifier';

    Carbon::setTestNow(Carbon::parse('2026-12-24 05:00:00', 'UTC')); // 47 h
    $frais = $this->actingAs($s['owner'])->postJson($url)->assertOk();
    expect($frais->json('pret'))->toBeTrue()->and((new \DateTimeImmutable($frais->json('controle_le')))->getTimestamp())->toBe(strtotime('2026-12-22 06:00:00 UTC'));

    Carbon::setTestNow(Carbon::parse('2026-12-24 07:00:00', 'UTC')); // 49 h
    $vieux = $this->actingAs($s['owner'])->postJson($url)->assertOk();
    expect($vieux->json('pret'))->toBeFalse()->and($vieux->json('controle'))->toBe('perime')
        ->and((new \DateTimeImmutable($vieux->json('controle_le')))->getTimestamp())->toBe(strtotime('2026-12-22 06:00:00 UTC'))->and($vieux->json('message'))->toContain('48 h');
    Carbon::setTestNow();
});

test('le contrôle quotidien ne refait aucune requête DNS pour les valeurs lues', function () {
    $s = semerC4($this);
    $c = new ConfigurationDomaine(DOM_C4, 's1', 'mail.' . DOM_C4, '192.0.2.10');
    $seul = new ResolveurCompteurC4(new ResolveurConformeC4);
    (new ControleurDns($seul))->controler($c);
    $lot = new ResolveurCompteurC4(new ResolveurConformeC4);
    (new ControleQuotidien($lot, new DepotControlesDnsDb, new DepotSocleDb, fn () => new \DateTimeImmutable('now'), new DepotParametresDns))->controler($s['a']->id, $c);
    expect($lot->appels)->toBe($seul->appels);
});

test('si l’écriture des paramètres échoue, le contrôle quotidien continue : le domaine est quand même marqué vérifié', function () {
    $s = semerC4($this);
    DB::statement('ALTER TABLE envoi_domaines_parametres_dns RENAME TO envoi_domaines_parametres_dns_hs');
    $c = new ConfigurationDomaine(DOM_C4, 's1', 'mail.' . DOM_C4, '192.0.2.10');
    $rapport = (new ControleQuotidien(new ResolveurConformeC4, new DepotControlesDnsDb, new DepotSocleDb, fn () => new \DateTimeImmutable('now'), new DepotParametresDns))->controler($s['a']->id, $c);
    expect($rapport->pret())->toBeTrue()
        ->and(WorkspaceContext::run($s['a']->id, fn () => DB::table('envoi_controles_dns')->where('domaine', DOM_C4)->count()))->toBe(1)
        ->and(WorkspaceContext::run($s['a']->id, fn () => DB::table('envoi_domaines')->where('id', $s['domaineA'])->value('spf_verifie_le')))->not->toBeNull();
});

test('la colonne cle_publique, jamais écrite, n’existe plus ; la migration porte le numéro 000200', function () {
    expect(Schema::hasColumn('envoi_domaines_parametres_dns', 'cle_publique'))->toBeFalse()
        ->and(file_exists(database_path('migrations/2026_12_22_000100_envoi_domaines_parametres_dns.php')))->toBeFalse();
});
