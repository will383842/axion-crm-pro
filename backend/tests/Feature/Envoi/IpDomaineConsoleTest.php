<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Serveur\Acces\ChangementIpDomaine;
use App\Socle\Alertes\CourrielTransactionnel;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\AccordFeuVert;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\EspaceValide;

/** EM-12 : IP d'envoi, IP d'un domaine et adaptateur réglés dans la console. Domaines fictifs, aucun réseau, aucun envoi. */
uses(BaseRoutesEnvoi::class)->group('envoi');

const IDC_ROUTE = '/api/v1/envoi/reglages/ip-domaines';
/** Adresses publiques de la plage d'exemple.com : jamais jointes, seulement inscrites en base de test. */
const IDC_IP1 = '93.184.216.34';
const IDC_IP2 = '93.184.216.35';

beforeEach(function () {
    Mail::fake();
    Http::preventStrayRequests();
    $this->espaceA = $this->espace(true);
    $this->ws = (string) $this->espaceA->id;
    $this->proprio = $this->compte($this->espaceA, 'owner');
    idcDomaine($this->ws, 'a.example.test');
    idcDomaine($this->ws, 'b.example.test');
    $this->actingAs($this->proprio, 'sanctum');
});

function idcDomaine(string $ws, string $nom, ?string $flux = 'prospection'): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => $flux]));
}

function idcCode(): string
{
    preg_match('/ : (\d{6})\n/', Mail::sent(CourrielTransactionnel::class)->last()->corps, $m);

    return $m[1];
}

/** Demande un changement et rend son identifiant. La limite de trois codes n'est pas l'objet de ces tests : les anciens sont vieillis. */
function idcDemander($t, array $c): string
{
    DB::statement('ALTER TABLE envoi_serveurs_acces DISABLE TRIGGER USER');
    DB::table('envoi_serveurs_acces')->update(['cree_le' => DB::raw("cree_le - interval '1 hour'")]);
    DB::statement('ALTER TABLE envoi_serveurs_acces ENABLE TRIGGER USER');

    return (string) $t->postJson(IDC_ROUTE . '/code', $c)->assertStatus(202)->json('demande_id');
}

function idcChanger($t, array $c)
{
    $id = idcDemander($t, $c);

    return $t->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => idcCode()])->assertOk();
}

function idcDomaineLu(string $ws, string $nom): object
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines as d')->leftJoin('envoi_ips as i', 'i.id', '=', 'd.ip_id')->where('d.workspace_id', $ws)->where('d.nom', $nom)->first(['d.adaptateur', 'i.ref', 'i.retiree_le']));
}

function idcDecision(string $ws): ?string
{
    return app(ListeFeuVert::class)->derniereDecision($ws)['decision'] ?? null;
}

/** Les quatre gestes, chacun possible depuis l'état que pose sa préparation. */
dataset('gestes', [
    'adaptateur' => [['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo'], fn (string $ws) => null, fn (string $ws) => idcDomaineLu($ws, 'a.example.test')->adaptateur === 'kumo'],
    'lien' => [['geste' => 'lien', 'domaine' => 'a.example.test', 'ip' => IDC_IP1], fn (string $ws) => (new DepotIps)->ajouter($ws, IDC_IP1, 'prospection', 'test'), fn (string $ws) => idcDomaineLu($ws, 'a.example.test')->ref === IDC_IP1],
    'ip ajoutée' => [['geste' => 'ip_ajoutee', 'ip' => IDC_IP1, 'flux' => 'prospection'], fn (string $ws) => null, fn (string $ws) => (new DepotIps)->ipsParFlux($ws)['prospection'] === [IDC_IP1]],
    'ip retirée' => [['geste' => 'ip_retiree', 'ip' => IDC_IP1], fn (string $ws) => (new DepotIps)->ajouter($ws, IDC_IP1, 'prospection', 'test'), fn (string $ws) => (new DepotIps)->ipsParFlux($ws)['prospection'] === []],
]);

// ───────────────────────── Droits et code ─────────────────────────

test('sans `workspaces.manage` : 403, rien n’est écrit ; la lecture reste permise à l’administrateur', function () {
    $c = ['geste' => 'ip_ajoutee', 'ip' => IDC_IP1, 'flux' => 'prospection'];
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs($this->compte($this->espaceA, $role), 'sanctum');
        $this->postJson(IDC_ROUTE . '/code', $c)->assertForbidden();
        $this->postJson(IDC_ROUTE . '/' . Str::uuid() . '/confirmer', $c + ['code' => '123456'])->assertForbidden();
        $this->getJson(IDC_ROUTE)->assertStatus($role === 'admin' ? 200 : 403);
    }
    expect(DB::table('envoi_serveurs_acces')->count())->toBe(0);
    Mail::assertNothingSent();
});

test('chaque geste : rien ne change à la demande ni sur un code faux ; le bon code change et retire le feu vert', function (array $c, \Closure $preparer, \Closure $fait) {
    $preparer($this->ws);
    AccordFeuVert::poser($this->ws);
    $id = idcDemander($this, $c);
    $code = idcCode();
    expect($fait($this->ws))->toBeFalse()->and(idcDecision($this->ws))->toBe('accorde');
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code === '000000' ? '000001' : '000000'])->assertStatus(409)->assertJsonPath('error', 'code_invalide');
    expect($fait($this->ws))->toBeFalse()->and(idcDecision($this->ws))->toBe('accorde');

    $r = $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code])->assertOk();
    expect($fait($this->ws))->toBeTrue()->and(idcDecision($this->ws))->toBe('retire')
        ->and(ContratOpenApiEnvoi::ecartsReponse('conformite.yaml', '/envoi/reglages/ip-domaines/{id}/confirmer', 'post', 200, $r->json()))->toBe([]);
    // Un code ne sert qu'une fois.
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code])->assertStatus(409)->assertJsonPath('error', 'code_invalide');
})->with('gestes');

test('chaque geste s’inscrit au journal des actions, avec son auteur, et à l’audit sans le code', function (array $c, \Closure $preparer, \Closure $fait) {
    $preparer($this->ws);
    $avant = DB::table('audit_logs')->max('id') ?? 0;
    idcChanger($this, $c);
    $l = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'console_' . $c['geste'])->get();
    unset($c['geste']);
    expect($fait($this->ws))->toBeTrue()->and($l)->toHaveCount(1)->and($l[0]->auteur)->toBe((string) $this->proprio->id)->and(json_decode($l[0]->details, true))->toEqual($c);
    $audit = DB::table('audit_logs')->where('id', '>', $avant)->get();
    expect($audit)->toHaveCount(2)->and($audit->pluck('payload_hash')->unique()->all())->toBe([hash('sha256', '[]')])
        ->and($audit->pluck('path')->every(fn ($p) => str_starts_with($p, 'api/v1/envoi/reglages/ip-domaines/')))->toBeTrue();
})->with('gestes');

test('le code ne vaut que pour le changement demandé, et pour aucun autre', function () {
    $c = ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo'];
    $id = idcDemander($this, $c);
    $code = idcCode();
    foreach ([['domaine' => 'b.example.test'] + $c, ['geste' => 'ip_ajoutee', 'ip' => IDC_IP1, 'flux' => 'prospection']] as $autre) {
        $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $autre + ['code' => $code])->assertStatus(409)->assertJsonPath('error', 'code_invalide');
    }
    // Ni l'accès au serveur d'envoi (même table de codes).
    $this->postJson("/api/v1/envoi/reglages/serveur-acces/{$id}/confirmer", ['code' => $code])->assertStatus(409);
    expect(idcDomaineLu($this->ws, 'b.example.test')->adaptateur)->toBe('faux')->and((new DepotIps)->plusieursIps($this->ws))->toBeFalse();
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code])->assertOk();
});

test('cinq essais au plus, dix minutes, autre compte refusé : le bon code ne passe plus ensuite', function () {
    $c = ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo'];
    $id = idcDemander($this, $c);
    $code = idcCode();
    expect((int) DB::selectOne('SELECT round(extract(epoch FROM (expire_le - cree_le))) AS s FROM envoi_serveurs_acces WHERE id = ?', [$id])->s)->toBe(600);
    $this->actingAs($this->compte($this->espaceA, 'owner'), 'sanctum');
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code])->assertStatus(409);
    $this->actingAs($this->proprio, 'sanctum');
    for ($i = 0; $i < 5; $i++) {
        $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code === '000000' ? '000001' : '000000'])->assertStatus(409);
    }
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code])->assertStatus(409);

    $id = idcDemander($this, $c);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs_acces')->where('id', $id)->update(['expire_le' => DB::raw("now() - interval '1 second'")]));
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => idcCode()])->assertStatus(409);
    expect(idcDomaineLu($this->ws, 'a.example.test')->adaptateur)->toBe('faux');
});

test('le code part au propriétaire et dit ce qu’il autorise ; trois demandes au plus par quart d’heure', function () {
    $autre = $this->compte($this->espaceA, 'admin');
    $autre->givePermissionTo(Permission::findByName('workspaces.manage', 'web'));
    DB::table('user_workspaces')->insert(['user_id' => $this->proprio->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner', 'joined_at' => now()]);
    $this->actingAs($autre->fresh(), 'sanctum');
    for ($i = 0; $i < 3; $i++) {
        $r = $this->postJson(IDC_ROUTE . '/code', ['geste' => 'adaptateur', 'domaine' => 'A.example.test ', 'adaptateur' => 'kumo'])->assertStatus(202);
        expect(ContratOpenApiEnvoi::ecartsReponse('conformite.yaml', '/envoi/reglages/ip-domaines/code', 'post', 202, $r->json()))->toBe([]);
    }
    $this->postJson(IDC_ROUTE . '/code', ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo'])->assertStatus(429)->assertJsonPath('error', 'code_trop_frequent');
    Mail::assertSent(CourrielTransactionnel::class, 3);
    Mail::assertSent(CourrielTransactionnel::class, fn ($m) => $m->hasTo($this->proprio->email) && ! $m->hasTo($autre->email) && str_contains($m->corps, 'a.example.test'));
});

// ───────────────────────── Adaptateur ─────────────────────────

test('adaptateur `smtp` refusé (422) à la demande et à la confirmation ; la commande locale reste valable', function () {
    $c = ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'smtp'];
    $this->postJson(IDC_ROUTE . '/code', $c)->assertStatus(422)->assertJsonPath('error', 'adaptateur_refuse');
    $id = idcDemander($this, ['adaptateur' => 'kumo'] + $c);
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => idcCode()])->assertStatus(422)->assertJsonPath('error', 'adaptateur_refuse');
    expect(idcDomaineLu($this->ws, 'a.example.test')->adaptateur)->toBe('faux');

    expect(Artisan::call('envoi:domaine-adaptateur', ['workspace' => $this->ws, 'domaine' => 'a.example.test', 'adaptateur' => 'smtp', '--auteur' => 'test']))->toBe(0)
        ->and(idcDomaineLu($this->ws, 'a.example.test')->adaptateur)->toBe('smtp');
    idcChanger($this, ['adaptateur' => 'faux'] + $c); // en sortir reste permis
    expect(idcDomaineLu($this->ws, 'a.example.test')->adaptateur)->toBe('faux');
});

test('l’adaptateur passe par la fonction journalisée ; un changement direct reste refusé par la base', function () {
    idcChanger($this, ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo']);
    $l = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'domaine-adaptateur')->get();
    expect($l)->toHaveCount(1)->and(json_decode($l[0]->details, true))->toBe(['domaine' => 'a.example.test', 'avant' => 'faux', 'apres' => 'kumo']);
    expect(fn () => WorkspaceContext::run($this->ws, fn () => DB::transaction(fn () => DB::table('envoi_domaines')->where('nom', 'a.example.test')->update(['adaptateur' => 'faux']))))
        ->toThrow(QueryException::class, 'envoi_domaine_adaptateur_changer');
});

// ───────────────────────── Feu vert ─────────────────────────

test('coupure entre le changement et le retrait du feu vert : rien n’est changé, le code reste valable', function (array $c, \Closure $preparer, \Closure $fait) {
    $preparer($this->ws);
    AccordFeuVert::poser($this->ws);
    $id = idcDemander($this, $c);
    $code = idcCode();
    DB::statement("ALTER TABLE envoi_feu_vert_decisions ADD CONSTRAINT panne_test CHECK (decision <> 'retire') NOT VALID");
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code])->assertStatus(500);
    expect($fait($this->ws))->toBeFalse()->and(idcDecision($this->ws))->toBe('accorde')
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->count())->toBe(0);
    DB::statement('ALTER TABLE envoi_feu_vert_decisions DROP CONSTRAINT panne_test');
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => $code])->assertOk();
    expect($fait($this->ws))->toBeTrue()->and(idcDecision($this->ws))->toBe('retire');
})->with('gestes');

test('le feu vert d’un autre espace ne bouge pas', function () {
    $b = (string) $this->espace(true)->id;
    AccordFeuVert::poser($b);
    idcChanger($this, ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo']);
    expect(idcDecision($b))->toBe('accorde')->and(idcDecision($this->ws))->toBe('retire');
});

// ───────────────────────── Adresses IP ─────────────────────────

test('IP mal écrite, non publique ou IPv6 : 422, rien n’est écrit', function (string $ip, string $erreur) {
    $this->postJson(IDC_ROUTE . '/code', ['geste' => 'ip_ajoutee', 'ip' => $ip, 'flux' => 'prospection'])->assertStatus(422)->assertJsonPath('error', $erreur);
    expect(DB::table('envoi_serveurs_acces')->count())->toBe(0);
    Mail::assertNothingSent();
})->with([
    ['10.0.0.1', 'ip_non_publique'], ['100.64.0.1', 'ip_non_publique'], ['127.0.0.1', 'ip_non_publique'], ['169.254.169.254', 'ip_non_publique'], ['192.0.2.1', 'ip_non_publique'],
    ['224.0.0.1', 'ip_non_publique'], ['255.255.255.255', 'ip_non_publique'],
    ['2606:4700::1111', 'ip_invalide'], ['93.184.216', 'ip_invalide'], ['093.184.216.34', 'ip_invalide'], ['93.184.216.34/32', 'ip_invalide'], ['1572395042', 'ip_invalide'],
]);

test('IP déjà inscrite ici, hors service, ou d’un autre espace : refus, sans dire à qui elle est', function () {
    $ajout = ['geste' => 'ip_ajoutee', 'ip' => IDC_IP1, 'flux' => 'prospection'];
    $b = (string) $this->espace(true)->id;
    (new DepotIps)->ajouter($b, IDC_IP2, 'prospection', 'test');
    $r = $this->postJson(IDC_ROUTE . '/code', ['ip' => IDC_IP2] + $ajout)->assertStatus(409)->assertJsonPath('error', 'ip_indisponible');
    expect($r->getContent())->not->toContain($b);
    (new DepotIps)->retirer($b, IDC_IP2); // même hors service, elle reste à l'autre espace
    $this->postJson(IDC_ROUTE . '/code', ['ip' => IDC_IP2] + $ajout)->assertStatus(409)->assertJsonPath('error', 'ip_indisponible');

    idcChanger($this, $ajout);
    $this->postJson(IDC_ROUTE . '/code', $ajout)->assertStatus(409)->assertJsonPath('error', 'ip_deja_inscrite');
    idcChanger($this, ['geste' => 'ip_retiree', 'ip' => IDC_IP1]);
    $this->postJson(IDC_ROUTE . '/code', $ajout)->assertStatus(409)->assertJsonPath('error', 'ip_deja_inscrite');
    expect(DB::table('envoi_ips')->count())->toBe(2); // retirer n'efface aucune ligne
});

test('IP prise par un autre espace entre la demande et le code : refus à la confirmation', function () {
    $c = ['geste' => 'ip_ajoutee', 'ip' => IDC_IP1, 'flux' => 'prospection'];
    $id = idcDemander($this, $c);
    (new DepotIps)->ajouter((string) $this->espace(true)->id, IDC_IP1, 'prospection', 'test');
    AccordFeuVert::poser($this->ws);
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => idcCode()])->assertStatus(409)->assertJsonPath('error', 'ip_indisponible');
    expect((new DepotIps)->ipsParFlux($this->ws)['prospection'])->toBe([])->and(idcDecision($this->ws))->toBe('accorde');
});

test('la commande locale refuse aussi l’IP d’un autre espace ; la fonction refuse un autre contexte', function () {
    $b = (string) $this->espace(true)->id;
    (new DepotIps)->ajouter($b, IDC_IP1, 'prospection', 'test');
    expect(fn () => (new DepotIps)->ajouterSiLibre($this->ws, IDC_IP1, 'prospection', 'test'))->toThrow(InvalidArgumentException::class, 'autre espace')
        ->and(Artisan::call('envoi:ip-inventaire', ['workspace' => $this->ws, 'action' => 'ajouter', 'ip' => IDC_IP1, '--flux' => 'prospection', '--auteur' => 'test']))->toBe(1)
        ->and(fn () => WorkspaceContext::run($this->ws, fn () => DB::transaction(fn () => DB::selectOne('SELECT envoi_ip_d_un_autre_espace(?, ?)', [$b, IDC_IP1]))))->toThrow(QueryException::class, 'contexte courant');
});

test('IP reliée à un domaine : pas de mise hors service tant que le lien existe', function () {
    (new DepotIps)->ajouter($this->ws, IDC_IP1, 'prospection', 'test');
    (new DepotIps)->ajouter($this->ws, IDC_IP2, 'prospection', 'test');
    $retrait = ['geste' => 'ip_retiree', 'ip' => IDC_IP1];
    $id = idcDemander($this, $retrait);
    $code = idcCode();
    (new DepotIps)->lier($this->ws, 'a.example.test', IDC_IP1, 'test'); // relié APRÈS la demande
    $r = $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $retrait + ['code' => $code])->assertStatus(409)->assertJsonPath('error', 'ip_utilisee');
    expect($r->json('message'))->toContain('a.example.test');
    $this->postJson(IDC_ROUTE . '/code', $retrait)->assertStatus(409)->assertJsonPath('error', 'ip_utilisee');

    idcChanger($this, ['geste' => 'lien', 'domaine' => 'a.example.test', 'ip' => IDC_IP2]);
    idcChanger($this, $retrait);
    expect((new DepotIps)->ipsParFlux($this->ws)['prospection'])->toBe([IDC_IP2])->and(DB::table('envoi_ips')->where('ref', IDC_IP1)->value('retiree_le'))->not->toBeNull();
});

test('lien : IP inconnue, hors service, d’un autre espace ou d’un autre usage, domaine inconnu, rien à changer : refus clair', function () {
    $depot = new DepotIps;
    $depot->ajouter($this->ws, IDC_IP1, 'prospection', 'test');
    $depot->ajouter($this->ws, IDC_IP2, 'lettre', 'test');
    $depot->ajouter($this->ws, '93.184.216.36', 'prospection', 'test');
    $depot->retirer($this->ws, '93.184.216.36');
    $b = $this->espace(true);
    $depot->ajouter((string) $b->id, '93.184.216.37', 'prospection', 'test');
    idcDomaine((string) $b->id, 'autre.example.test');
    $depot->lier($this->ws, 'b.example.test', IDC_IP1, 'test');
    $refus = fn (string $domaine, string $ip): string => (string) $this->postJson(IDC_ROUTE . '/code', ['geste' => 'lien', 'domaine' => $domaine, 'ip' => $ip])->assertStatus(409)->json('error');
    expect($refus('a.example.test', '93.184.216.99'))->toBe('ip_hors_service')
        ->and($refus('a.example.test', '93.184.216.36'))->toBe('ip_hors_service')
        ->and($refus('a.example.test', '93.184.216.37'))->toBe('ip_hors_service')
        ->and($refus('a.example.test', IDC_IP2))->toBe('usage_different')
        ->and($refus('b.example.test', IDC_IP1))->toBe('deja_fait')
        ->and($refus('autre.example.test', IDC_IP1))->toBe('domaine_inconnu');
    expect(DB::table('envoi_serveurs_acces')->count())->toBe(0);
});

test('domaine sans IP ou relié à une IP hors service : l’envoi est arrêté et l’écran le dit', function () {
    $depot = new DepotIps;
    $arret = 'auto.separation_lettre_prospection';
    foreach (['a', 'b'] as $i => $d) {
        $depot->ajouter($this->ws, [IDC_IP1, IDC_IP2][$i], 'prospection', 'test');
        $depot->lier($this->ws, "{$d}.example.test", [IDC_IP1, IDC_IP2][$i], 'test');
    }
    AccordFeuVert::poser($this->ws);
    $motifs = fn (): array => app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws);
    $blocages = fn (): array => array_column($this->getJson(IDC_ROUTE)->assertOk()->json('domaines'), 'blocage', 'nom');
    expect($motifs())->not->toContain($arret)->and($blocages())->toBe(['a.example.test' => null, 'b.example.test' => null]);
    $depot->retirer($this->ws, IDC_IP2); // par la commande locale, qui ne regarde pas les liens
    expect($motifs())->toContain($arret)->and($blocages()['b.example.test'])->toBe('ip_hors_service');
    $depot->ajouter($this->ws, '93.184.216.36', 'prospection', 'test');
    $depot->lier($this->ws, 'b.example.test', '93.184.216.36', 'test');
    expect($motifs())->not->toContain($arret);
    idcDomaine($this->ws, 'c.example.test');
    expect($motifs())->toContain($arret)->and($blocages()['c.example.test'])->toBe('sans_ip');
});

// ───────────────────────── Lecture et cloisonnement ─────────────────────────

test('lecture conforme au contrat, sans aucun appel réseau ; un autre espace ne voit rien', function () {
    Http::fake();
    $depot = new DepotIps;
    $depot->ajouter($this->ws, IDC_IP2, 'prospection', 'test');
    $depot->ajouter($this->ws, '9.9.9.9', 'lettre', 'test');
    $depot->lier($this->ws, 'a.example.test', IDC_IP2, 'test');
    $r = $this->getJson(IDC_ROUTE)->assertOk();
    expect(ContratOpenApiEnvoi::ecartsReponse('conformite.yaml', '/envoi/reglages/ip-domaines', 'get', 200, $r->json()))->toBe([])
        ->and($r->json('domaines.0'))->toBe(['nom' => 'a.example.test', 'flux' => 'prospection', 'adaptateur' => 'faux', 'ip' => IDC_IP2, 'blocage' => null])
        ->and($r->json('ips'))->toBe([
            ['ip' => '9.9.9.9', 'flux' => 'lettre', 'en_service' => true, 'domaines' => []],
            ['ip' => IDC_IP2, 'flux' => 'prospection', 'en_service' => true, 'domaines' => ['a.example.test']],
        ]);
    Http::assertNothingSent();
    expect($this->resolutions)->toBe(0);

    $c = ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo'];
    $id = idcDemander($this, $c);
    $b = $this->espace(true);
    $this->actingAs($this->compte($b, 'owner'), 'sanctum');
    expect($this->getJson(IDC_ROUTE)->assertOk()->json())->toBe(['domaines' => [], 'ips' => []]);
    $this->postJson(IDC_ROUTE . "/{$id}/confirmer", $c + ['code' => idcCode()])->assertStatus(409);
    $this->postJson(IDC_ROUTE . '/code', $c)->assertStatus(409)->assertJsonPath('error', 'domaine_inconnu');
    expect(idcDomaineLu($this->ws, 'a.example.test')->adaptateur)->toBe('faux');
});

test('la console ne touche ni ENVOI_REEL_ACTIF ni aucun autre réglage', function () {
    $avant = [config('envoi.reel_actif'), config('envoi.k1_actif')];
    idcChanger($this, ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo', 'reel_actif' => true, 'liste_noire' => false]);
    expect([config('envoi.reel_actif'), config('envoi.k1_actif')])->toBe($avant)->and($avant[0])->toBeFalse()
        ->and(DB::table('envoi_drapeaux')->where('workspace_id', $this->ws)->count())->toBe(0);
});

// ───────────────────────── Vrais processus, vrai rôle applicatif, RLS armée ─────────────────────────

test('en même temps : un code ne sert qu’une fois ; une IP ne va qu’à un seul de deux espaces', function () {
    $owner = DB::connection('pgsql_owner');
    $avant = DB::getDefaultConnection();
    $env = getenv() + [];
    $env['CRM_DB_APP_ROLE_ENABLED'] = 'true';
    [$ws, $ws2, $u, $u2] = array_map(fn () => (string) Str::uuid(), range(1, 4));
    $lancer = function (array $essais) use ($env): array {
        $depart = sprintf('%.4F', microtime(true) + 3);
        $procs = $tubes = [];
        foreach ($essais as $i => [$espace, $compte, $id, $code, $c]) {
            $procs[$i] = proc_open([PHP_BINARY, base_path('tests/Support/ip-domaine-concurrent.php'), $espace, $compte, $id, $code, $depart, $c['geste'], (string) json_encode($c)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes[$i], base_path(), $env);
        }
        $sorties = [];
        foreach ($procs as $i => $p) {
            $texte = stream_get_contents($tubes[$i][1]) . stream_get_contents($tubes[$i][2]);
            $sorties[] = $s = proc_close($p);
            expect($s)->toBeIn([0, 3], $texte);
        }
        sort($sorties);

        return $sorties;
    };
    try {
        foreach ([[$ws, $u], [$ws2, $u2]] as [$w, $compte]) {
            $owner->statement("INSERT INTO workspaces (id, name, slug, settings, created_at, updated_at) VALUES (?, 'IDC', ?, '{}', now(), now())", [$w, 'idc-' . substr($w, 0, 8)]);
            $owner->statement("INSERT INTO users (id, email, name, password_hash, current_workspace_id, created_at, updated_at) VALUES (?, ?, 'Compte', 'x', ?, now(), now())", [$compte, 'idc-' . substr($compte, 0, 8) . '@example.test', $w]);
            $owner->statement("INSERT INTO envoi_domaines (workspace_id, nom, achete_le, flux) VALUES (?, 'a.example.test', '2026-01-01', 'prospection')", [$w]);
        }
        DB::setDefaultConnection('pgsql_app'); // RLS armée, droits réels de l'application
        $service = app(ChangementIpDomaine::class);
        $demander = function (string $w, string $compte, array $c) use ($service): array {
            $id = $service->demander($w, $compte, 'proprio@example.test', $c['geste'], $c)['demande_id'];

            return [$w, $compte, $id, idcCode(), $c];
        };
        $journal = fn (string $w, string $commande): int => $owner->table('envoi_journal_commandes')->where('workspace_id', $w)->where('commande', $commande)->count();
        $retraits = fn (string $w): int => $owner->table('envoi_feu_vert_decisions')->where('workspace_id', $w)->where('decision', 'retire')->count();

        // Trois fois le même bon code : un seul changement, un seul retrait du feu vert.
        $essai = $demander($ws, $u, ['geste' => 'adaptateur', 'domaine' => 'a.example.test', 'adaptateur' => 'kumo']);
        expect($lancer([$essai, $essai, $essai]))->toBe([0, 3, 3])->and($retraits($ws))->toBe(1)->and($journal($ws, 'domaine-adaptateur'))->toBe(1)->and($journal($ws, 'console_adaptateur'))->toBe(1);

        // Deux espaces, deux bons codes, la même IP : un seul l'obtient, l'autre garde son feu vert.
        $ajout = ['geste' => 'ip_ajoutee', 'ip' => IDC_IP1, 'flux' => 'prospection'];
        expect($lancer([$demander($ws, $u, $ajout), $demander($ws2, $u2, $ajout)]))->toBe([0, 3])
            ->and($owner->table('envoi_ips')->where('ref', IDC_IP1)->count())->toBe(1)
            ->and($retraits($ws) + $retraits($ws2))->toBe(2);

        // RLS : l'espace qui n'a pas l'IP ne la voit pas, et ne peut pas changer l'adaptateur sans la fonction.
        $sans = $owner->table('envoi_ips')->where('workspace_id', $ws)->exists() ? $ws2 : $ws;
        expect($service->etat($sans)['ips'])->toBe([])
            ->and(fn () => WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('nom', 'a.example.test')->update(['adaptateur' => 'faux'])))->toThrow(QueryException::class, 'permission denied');
    } finally {
        DB::setDefaultConnection($avant);
        DB::connection('pgsql_app')->disconnect();
        EspaceValide::retirer($ws);
        EspaceValide::retirer($ws2);
        $owner->table('users')->whereIn('id', [$u, $u2])->delete();
        $owner->disconnect();
    }
});

test('mise hors service pendant qu’un domaine se relie à l’IP : jamais une IP hors service et utilisée', function () {
    $owner = DB::connection('pgsql_owner');
    $avant = DB::getDefaultConnection();
    $env = ['CRM_DB_APP_ROLE_ENABLED' => 'true'] + getenv();
    [$ws, $u] = [(string) Str::uuid(), (string) Str::uuid()];
    try {
        $owner->statement("INSERT INTO workspaces (id, name, slug, settings, created_at, updated_at) VALUES (?, 'IDC', ?, '{}', now(), now())", [$ws, 'idc-' . substr($ws, 0, 8)]);
        $owner->statement("INSERT INTO users (id, email, name, password_hash, current_workspace_id, created_at, updated_at) VALUES (?, ?, 'Compte', 'x', ?, now(), now())", [$u, 'idc-' . substr($u, 0, 8) . '@example.test', $ws]);
        $owner->statement("INSERT INTO envoi_domaines (workspace_id, nom, achete_le, flux) VALUES (?, 'a.example.test', '2026-01-01', 'prospection')", [$ws]);
        DB::setDefaultConnection('pgsql_app');
        (new DepotIps)->ajouter($ws, IDC_IP1, 'prospection', 'test');
        $c = ['geste' => 'ip_retiree', 'ip' => IDC_IP1];
        $id = app(ChangementIpDomaine::class)->demander($ws, $u, 'proprio@example.test', $c['geste'], $c)['demande_id'];

        // La commande locale relie le domaine sans avoir encore validé : la mise hors service doit l'attendre, puis refuser.
        $p = null;
        WorkspaceContext::run($ws, function () use ($ws, $u, $id, $c, $env, &$p, &$tubes): void {
            DB::transaction(function () use ($ws, $u, $id, $c, $env, &$p, &$tubes): void {
                (new DepotIps)->lier($ws, 'a.example.test', IDC_IP1, 'test');
                $p = proc_open([PHP_BINARY, base_path('tests/Support/ip-domaine-concurrent.php'), $ws, $u, $id, idcCode(), '0', $c['geste'], (string) json_encode($c)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), $env);
                $fin = microtime(true) + 20;
                do {
                    usleep(50_000);
                    $attend = DB::connection('pgsql_owner')->selectOne("SELECT count(*) AS n FROM pg_stat_activity WHERE wait_event_type = 'Lock' AND query ILIKE '%envoi_ips%for update%'")->n > 0;
                } while (! $attend && microtime(true) < $fin && proc_get_status($p)['running']);
                expect($attend)->toBeTrue();
            });
        });
        $texte = stream_get_contents($tubes[1]) . stream_get_contents($tubes[2]);
        expect(proc_close($p))->toBe(3, $texte)->and($texte)->toBe('ip_utilisee')
            ->and($owner->table('envoi_ips')->where('workspace_id', $ws)->value('retiree_le'))->toBeNull();
    } finally {
        DB::setDefaultConnection($avant);
        DB::connection('pgsql_app')->disconnect();
        EspaceValide::retirer($ws);
        $owner->table('users')->where('id', $u)->delete();
        $owner->disconnect();
    }
});
