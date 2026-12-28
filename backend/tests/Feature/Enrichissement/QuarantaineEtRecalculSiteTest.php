<?php

/**
 * L'enrichissement et le site deviné. Deux promesses :
 *  - une personne en quarantaine (`QuarantaineSite`) le reste : jamais inscrite dans une audience, jamais recréée à côté ;
 *  - un site réellement écrit demande UN recalcul de la joignabilité de la seule fiche touchée, après la validation, groupé par lot.
 *
 * Données FICTIVES : « ZZ », SIREN 94xxxxxxx, `.example.test`.
 */

use App\Crm\Sites\QuarantaineSite;
use App\Exceptions\OppositionsIllisibles;
use App\Jobs\EnrichCompanyJob;
use App\Jobs\EnrichirSiteOfficineJob;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Models\Company;
use App\Models\EmailAudience;
use App\Services\Domain\DomainFinderService;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Services\Waterfall\WaterfallOrchestrator;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4), 'crm.enrichissement.payant_actif' => false]);
    Queue::fake([RecalculerJoignabiliteJob::class]);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response('', 404)]);
    $this->ws = F::espace('zz-qrs');
});

/** Le site que la recherche rend pour chaque fiche (null : rien trouvé). */
function qrsSite(?string $url, string $methode = 'guess'): void
{
    $m = test()->mock(DomainFinderService::class);
    $m->shouldReceive('findAvecMethode')->andReturn($url === null ? null : ['url' => $url, 'methode' => $methode]);
    $m->shouldReceive('guessDomainsBatch')->andReturnUsing(
        static fn (iterable $fiches): array => collect($fiches)->mapWithKeys(static fn ($c): array => [$c->id => $url])->all(),
    );
}

function qrsEnrichir(string $ws, int $id): void
{
    (new EnrichCompanyJob($id))->pourEspace($ws)->handle(app(WaterfallOrchestrator::class));
}

function qrsOfficine(string $ws, int $id): void
{
    (new EnrichirSiteOfficineJob($id))->pourEspace($ws)->handle(app(DomainFinderService::class), app(MentionsLegalesScraperService::class));
}

function qrsChercherSites(string $ws): void
{
    config(['queue.default' => 'redis']); // une vraie file, comme sur le serveur (interceptée par `Queue::fake`)
    WorkspaceContext::run($ws, static fn (): int => Artisan::call('prospection:find-websites', ['--limit' => 10]));
}

/** @return list<array{0: ?string, 1: string, 2: list<string>}> espace, genre, fiches de chaque recalcul demandé */
function qrsRecalculs(): array
{
    return Queue::pushed(RecalculerJoignabiliteJob::class)
        ->map(static fn (RecalculerJoignabiliteJob $j): array => [$j->espaceCible, $j->genre, $j->valeurs])->values()->all();
}

/** @return list<int> les personnes que la règle dit en quarantaine */
function qrsEnQuarantaine(int $fiche): array
{
    return DB::table('contacts')->join('companies', 'companies.id', '=', 'contacts.company_id')->where('companies.id', $fiche)
        ->whereNull('contacts.deleted_at')->whereRaw(QuarantaineSite::personneSql('contacts', 'companies'))
        ->orderBy('contacts.id')->pluck('contacts.id')->map(static fn ($id): int => (int) $id)->all();
}

// ── 1. La quarantaine ───────────────────────────────────────────────────────

test('quarantaine : la personne y reste après l’enrichissement et n’entre dans aucune audience ; le témoin, si', function () {
    $fiche = F::fiche($this->ws, 'ZZ DOUTEUSE', ['website' => 'https://zz-devine.example.test', 'website_method' => 'guess']);
    $douteuse = F::contact($this->ws, $fiche, 'Zoe', 'ZZ-Douteuse', ['email' => 'zoe@zz-devine.example.test', 'email_status' => 'valid', 'discovery_source' => 'mentions-legales']);
    $temoin = F::contact($this->ws, $fiche, 'Zack', 'ZZ-Temoin', ['email' => 'zack@zz-ailleurs.example.test', 'email_status' => 'valid', 'discovery_source' => 'import']);
    $seule = F::fiche($this->ws, 'ZZ SEULE', ['website' => 'https://zz-seul.example.test', 'website_method' => 'guess']);
    F::contact($this->ws, $seule, 'Zia', 'ZZ-Seule', ['email' => 'zia@zz-seul.example.test', 'email_status' => 'valid', 'discovery_source' => 'mentions-legales']);
    $audience = (int) EmailAudience::create(['workspace_id' => $this->ws, 'name' => 'ZZ', 'is_active' => true, 'auto_refresh' => true,
        'criteria' => ['all' => [['field' => 'size_category', 'op' => 'eq', 'value' => 'pme']]]])->id;

    qrsEnrichir($this->ws, $fiche);
    qrsEnrichir($this->ws, $seule);
    // L'étape des audiences rejouée : rien n'est inscrit en double. (Le journal des passages refuse deux lignes dans la même seconde.)
    DB::table('scraper_runs')->delete();
    WorkspaceContext::run($this->ws, static function () use ($seule): void {
        (new ReflectionMethod(WaterfallOrchestrator::class, 'step12_auto_segment'))->invoke(app(WaterfallOrchestrator::class), Company::findOrFail($seule));
    });

    $membres = DB::table('audience_members')->where('audience_id', $audience)->orderBy('id')->get(['company_id', 'contact_id'])
        ->map(static fn (stdClass $m): array => [(int) $m->company_id, $m->contact_id === null ? null : (int) $m->contact_id])->all();
    expect(qrsEnQuarantaine($fiche))->toBe([$douteuse])
        // Une fiche dont la seule personne est en quarantaine reste membre, sans personne : la règle de `lignesMembres()`.
        ->and($membres)->toBe([[$fiche, $temoin], [$seule, null]]);
});

test('quarantaine : l’adresse relue sur le site ne recrée pas la personne à côté, sous un autre nom ; une adresse nouvelle, si', function () {
    $fiche = F::fiche($this->ws, 'ZZ RELUE', ['website' => 'https://zz-devine.example.test', 'website_method' => 'guess']);
    $douteuse = F::contact($this->ws, $fiche, 'Marie-Zed', 'ZZ-Martin', ['email' => 'M.Martin@zz-devine.example.test', 'email_status' => 'unknown', 'discovery_source' => 'mentions-legales']);
    $page = str_repeat('Texte de page ZZ. ', 60) . ' m.martin@zz-devine.example.test devis@zz-devine.example.test fin';
    $this->app->instance(MentionsLegalesScraperService::class, new MentionsLegalesScraperService);
    Http::swap(new Factory);
    Http::fake(static fn ($r) => str_ends_with($r->url(), '/contact') ? Http::response($page) : Http::response('', 404));

    qrsEnrichir($this->ws, $fiche);

    $adresses = DB::table('contacts')->where('company_id', $fiche)->whereNotNull('email')->orderBy('id')->pluck('email', 'id')->all();
    expect(array_map(mb_strtolower(...), array_values($adresses)))->toBe(['m.martin@zz-devine.example.test', 'devis@zz-devine.example.test'])
        ->and(array_key_first($adresses))->toBe($douteuse)
        ->and(qrsEnQuarantaine($fiche))->toBe(array_keys($adresses));
});

test('site vidé, fiche encore marquée devinée : un site trouvé par l’annuaire ne libère pas la personne de l’ancien site', function (Closure $ecrire) {
    qrsSite('https://zz-officiel.example.test', 'annuaire');
    $fiche = F::fiche($this->ws, 'ZZ VIDEE', ['enseigne' => 'ZZ', 'website' => null, 'website_method' => 'guess']);
    $douteuse = F::contact($this->ws, $fiche, 'Zoe', 'ZZ-Ancienne', ['email' => 'zoe@zz-ancien.example.test', 'email_status' => 'valid', 'discovery_source' => 'mentions-legales']);
    $audience = (int) EmailAudience::create(['workspace_id' => $this->ws, 'name' => 'ZZ', 'is_active' => true, 'auto_refresh' => true, 'criteria' => []])->id;

    $ecrire($this->ws, $fiche);

    expect(qrsEnQuarantaine($fiche))->toBe([$douteuse])
        ->and(DB::table('companies')->where('id', $fiche)->value('website'))->toBeNull()
        ->and(DB::table('audience_members')->where('audience_id', $audience)->whereNotNull('contact_id')->exists())->toBeFalse()
        ->and(qrsRecalculs())->toBe([]);
})->with([
    'enrichissement' => [static fn (string $ws, int $id) => qrsEnrichir($ws, $id)],
    'site d’officine' => [static fn (string $ws, int $id) => qrsOfficine($ws, $id)],
]);

test('TÉMOIN, site vidé : l’adresse est sur le domaine du site trouvé, il est écrit', function (Closure $ecrire) {
    qrsSite('https://zz-officiel.example.test', 'annuaire');
    $fiche = F::fiche($this->ws, 'ZZ GARANTIE', ['enseigne' => 'ZZ', 'website' => null, 'website_method' => 'guess']);
    F::contact($this->ws, $fiche, 'Zoe', 'ZZ-Garantie', ['email' => 'zoe@zz-officiel.example.test', 'email_status' => 'valid', 'discovery_source' => 'mentions-legales']);

    $ecrire($this->ws, $fiche);

    expect(DB::table('companies')->where('id', $fiche)->value('website'))->toBe('https://zz-officiel.example.test')
        ->and(qrsRecalculs())->toHaveCount(1);
})->with([
    'enrichissement' => [static fn (string $ws, int $id) => qrsEnrichir($ws, $id)],
    'site d’officine' => [static fn (string $ws, int $id) => qrsOfficine($ws, $id)],
]);

test('site vidé, fiche encore marquée devinée : la recherche en masse ne la reprend pas, marque et quarantaine inchangées', function (?string $trouve, bool $pendant) {
    $fiche = F::fiche($this->ws, 'ZZ VIDEE', ['website' => null, 'website_method' => $pendant ? null : 'guess', 'website_status' => 'pending']);
    $douteuse = F::contact($this->ws, $fiche, 'Zoe', 'ZZ-Ancienne', ['email' => 'zoe@zz-ancien.example.test', 'email_status' => 'valid', 'discovery_source' => 'mentions-legales']);
    $temoin = F::fiche($this->ws, 'ZZ TEMOIN');
    $this->mock(DomainFinderService::class)->shouldReceive('guessDomainsBatch')->andReturnUsing(static function (iterable $fiches) use ($trouve, $pendant, $fiche): array {
        // Un site deviné puis vidé PENDANT la recherche : l'écriture relit la marque.
        $pendant && DB::table('companies')->where('id', $fiche)->update(['website_method' => 'guess']);

        return collect($fiches)->mapWithKeys(static fn ($c): array => [$c->id => $trouve])->all();
    });

    qrsChercherSites($this->ws);

    $f = DB::table('companies')->where('id', $fiche)->first();
    expect([$f->website, $f->website_method, $f->website_status])->toBe([null, 'guess', 'pending'])
        ->and(qrsEnQuarantaine($fiche))->toBe([$douteuse])
        ->and(DB::table('companies')->where('id', $temoin)->value('website_status'))->toBe($trouve === null ? 'not_found' : 'found');
})->with(['site trouvé' => ['https://zz-trouve.example.test'], 'rien trouvé' => [null]])->with(['déjà marquée' => [false], 'marquée pendant la recherche' => [true]]);

// ── 2. Le recalcul ──────────────────────────────────────────────────────────

dataset('ecritures', [
    'enrichissement' => [static fn (string $ws, int $id) => qrsEnrichir($ws, $id)],
    'site d’officine' => [static fn (string $ws, int $id) => qrsOfficine($ws, $id)],
    'recherche de sites en masse' => [static fn (string $ws, int $id) => qrsChercherSites($ws)],
]);

test('recalcul : demandé une seule fois, pour la seule fiche dont le site vient d’être écrit', function (Closure $ecrire) {
    qrsSite('https://zz-trouve.example.test');
    $id = F::fiche($this->ws, 'ZZ SANS SITE', ['enseigne' => 'ZZ']);
    F::fiche($this->ws, 'ZZ DEJA', ['website' => 'https://zz-deja.example.test', 'website_status' => 'found']);

    $ecrire($this->ws, $id);

    expect(DB::table('companies')->where('id', $id)->value('website'))->toBe('https://zz-trouve.example.test')
        ->and(qrsRecalculs())->toBe([[$this->ws, 'fiches', [(string) $id]]]);
})->with('ecritures');

test('recalcul : non demandé quand rien n’est trouvé, ni quand la fiche a déjà un site', function (Closure $ecrire, ?string $trouve, ?string $connu) {
    qrsSite($trouve);
    $id = F::fiche($this->ws, 'ZZ INCHANGEE', ['enseigne' => 'ZZ', 'website' => $connu]);

    $ecrire($this->ws, $id);

    expect(DB::table('companies')->where('id', $id)->value('website'))->toBe($connu)->and(qrsRecalculs())->toBe([]);
})->with('ecritures')->with([
    'rien trouvé' => [null, null],
    'site déjà connu' => ['https://zz-trouve.example.test', 'https://zz-connu.example.test'],
]);

test('recalcul : transaction annulée, rien n’est demandé', function (Closure $ecrire) {
    qrsSite('https://zz-trouve.example.test');
    $id = F::fiche($this->ws, 'ZZ ANNULEE', ['enseigne' => 'ZZ']);

    DB::beginTransaction();
    $ecrire($this->ws, $id);
    $ecrit = DB::table('companies')->where('id', $id)->value('website');
    $avant = qrsRecalculs();
    DB::rollBack();

    expect($ecrit)->toBe('https://zz-trouve.example.test')->and($avant)->toBe([])->and(qrsRecalculs())->toBe([])
        ->and(DB::table('companies')->where('id', $id)->value('website'))->toBeNull();
})->with('ecritures');

test('recalcul : une recherche en masse demande un recalcul par lot et par espace, pas un par fiche', function () {
    qrsSite('https://zz-trouve.example.test');
    $autre = F::espace('zz-qrs-autre');
    config(['queue.default' => 'redis']);
    $ici = [F::fiche($this->ws, 'ZZ UN'), F::fiche($this->ws, 'ZZ DEUX'), F::fiche($this->ws, 'ZZ TROIS')];
    $ailleurs = F::fiche($autre, 'ZZ AILLEURS');

    WorkspaceContext::runWithoutScope('essai : la commande lit tous les espaces', static fn (): int => Artisan::call('prospection:find-websites', ['--limit' => 10]));

    $recalculs = qrsRecalculs();
    $parEspace = collect($recalculs)->mapWithKeys(static fn (array $r): array => [(string) $r[0] => collect(array_map(intval(...), $r[2]))->sort()->values()->all()]);
    expect($recalculs)->toHaveCount(2)
        ->and($parEspace->get($this->ws))->toBe($ici)->and($parEspace->get($autre))->toBe([$ailleurs]);
});

test('recalcul : recherche distribuée sans file (`sync`), rien n’est joué sur place et la commande dit quoi lancer', function (?string $trouve, bool $dit) {
    config(['queue.default' => 'sync']);
    qrsSite($trouve);
    $id = F::fiche($this->ws, 'ZZ DISTRIBUEE');

    $sortie = WorkspaceContext::run($this->ws, static function (): string {
        Artisan::call('prospection:find-websites', ['--limit' => 10]);

        return Artisan::output();
    });

    expect(DB::table('companies')->where('id', $id)->value('website'))->toBe($trouve)
        ->and(qrsRecalculs())->toBe([])
        ->and(str_contains($sortie, 'lancer `crm:joignabilite:calculer`'))->toBe($dit);
})->with(['site écrit' => ['https://zz-trouve.example.test', true], 'rien trouvé' => [null, false]]);

test('recalcul : site écrit puis enrichissement arrêté par une panne, le recalcul part quand même', function () {
    qrsSite('https://zz-trouve.example.test');
    $id = F::fiche($this->ws, 'ZZ PANNE');
    $this->mock(MentionsLegalesScraperService::class)->shouldReceive('scrape')->andThrow(new OppositionsIllisibles('panne fictive'));

    expect(fn () => qrsEnrichir($this->ws, $id))->toThrow(OppositionsIllisibles::class);

    expect(qrsRecalculs())->toBe([[$this->ws, 'fiches', [(string) $id]]]);
});
