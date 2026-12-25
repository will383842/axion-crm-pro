<?php

use App\Crm\Collecte\AgentCollecte;
use App\Models\Company;
use App\Services\Domain\DomainFinderService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** V1-17 — la recherche de site dit son vrai nom et obéit à robots.txt : un refus est accepté, jamais contourné. */
const DFR_PAGE = '<html><title>Accueil</title><p>Entreprise fictive, mentions légales et coordonnées. SIREN 941 234 567. Bienvenue sur ce site de démonstration, assez long pour ne pas passer pour une page vide : horaires, plan d’accès, actualités.</p></html>';

function dfrEntreprise(array $champs = []): Company
{
    $c = new Company($champs + ['denomination' => 'Zzrobot', 'siren' => '941234567', 'city_name' => 'Lyon']);
    $c->id = 7;

    return $c;
}

/** @return list<string> les URL demandées */
function dfrDemandees(): array
{
    return collect(Http::recorded())->map(fn (array $r): string => $r[0]->url())->values()->all();
}

/** Un seul domaine existe, `zzrobot.fr` ; robots.txt y rend [statut, corps], ou ne répond pas (null). */
function dfrSite(?array $robots): void
{
    Http::fake(fn ($q) => match (true) {
        $q->url() === 'https://zzrobot.fr/' => Http::response(DFR_PAGE),
        $q->url() === 'https://zzrobot.fr/robots.txt' && $robots !== null => Http::response($robots[1], $robots[0]),
        default => throw new ConnectionException('pas de réponse'),
    });
}

dataset('robots', [
    'absent (404, quel que soit le corps)' => [[404, "User-agent: *\nDisallow: /"], true],
    'permis' => [[200, "User-agent: *\nDisallow: /prive"], true],
    'interdit à tous' => [[200, "User-agent: *\nDisallow: /"], false],
    'interdit à notre nom' => [[200, "User-agent: AxionCRM\nDisallow: /\n\nUser-agent: *\nAllow: /"], false],
    'serveur en erreur' => [[503, ''], false],
    'injoignable' => [null, false],
]);

it('devinette en lot : la page n est demandée que si robots.txt le permet', function (?array $robots, bool $permis) {
    dfrSite($robots);

    expect((new DomainFinderService)->guessDomainsBatch([dfrEntreprise()]))->toBe([7 => $permis ? 'https://zzrobot.fr/' : null])
        ->and(in_array('https://zzrobot.fr/', dfrDemandees(), true))->toBe($permis);
    Http::assertNotSent(fn ($q): bool => $q->header('User-Agent') !== [AgentCollecte::userAgent()]);
})->with('robots');

it('accueil seul (devinette unitaire, fédérations) : même règle', function (?array $robots, bool $permis) {
    dfrSite($robots);

    expect((new DomainFinderService)->recupererAccueil('zzrobot.fr') !== null)->toBe($permis)
        ->and(in_array('https://zzrobot.fr/', dfrDemandees(), true))->toBe($permis);
    Http::assertNotSent(fn ($q): bool => $q->header('User-Agent') !== [AgentCollecte::userAgent()]);
})->with('robots');

it('re-validation : seul robots.txt est demandé, et un site qui refuse les robots reste VIVANT', function () {
    Http::fake(['*' => Http::response("User-agent: *\nDisallow: /")]);

    expect((new DomainFinderService)->revalidateBatch([dfrEntreprise(['website' => 'https://zzrobot.test/accueil?x=1'])]))->toBe([7 => true])
        ->and(dfrDemandees())->toBe(['https://zzrobot.test/robots.txt']);
    Http::assertSent(fn ($q): bool => $q->header('User-Agent') === [AgentCollecte::userAgent()]);
});

it('Pages Jaunes : si robots.txt interdit la recherche, elle n est pas demandée', function (string $regle, ?string $attendu) {
    Http::fake([
        'www.pagesjaunes.fr/robots.txt' => Http::response("User-agent: *\n{$regle}"),
        'www.pagesjaunes.fr/recherche/*' => Http::response('<a class="company-website" href="https://www.zzrobot.test/">site</a>'),
    ]);
    $methode = new ReflectionMethod(DomainFinderService::class, 'searchPagesJaunes');

    expect($methode->invoke(new DomainFinderService, 'Zzrobot', 'Lyon'))->toBe($attendu);
    Http::assertSentCount($attendu === null ? 1 : 2);
    Http::assertNotSent(fn ($q): bool => $q->header('User-Agent') !== [AgentCollecte::userAgent()]);
})->with([['Disallow: /recherche', null], ['Disallow: /prive', 'https://zzrobot.test/']]);
