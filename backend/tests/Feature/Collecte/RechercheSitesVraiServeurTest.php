<?php

/*
 * La recherche de sites (`DomainFinderService`) contre un VRAI serveur local, en HTTPS (certificat d'essai) : le robots.txt de l'arrivée
 * est jugé AVANT chaque redirection. Aucun réseau, sites inventés.
 */

use App\Models\Company;
use App\Services\Domain\DomainFinderService;
use Tests\Support\DnsFictif;
use Tests\Support\SiteLocal;
use Tests\TestCase;

uses(TestCase::class);

const RSV_PAGE = '<html><title>Accueil</title><p>Entreprise fictive, mentions légales et coordonnées. SIREN 941 234 567. Bienvenue sur ce site de démonstration, assez long pour ne pas passer pour une page vide : horaires, plan d’accès, actualités.</p></html>';

beforeEach(function () {
    DnsFictif::muet();
    $this->site = SiteLocal::demarrer(['verify' => false])->page('zzrobot.fr/robots.txt', "User-agent: *\nDisallow: /interdit", 'text/plain');
});
afterEach(function () {
    $this->site->arreter();
    DnsFictif::reel();
});

/** La page d'accueil est-elle lue ? Devinette en lot, ou accueil seul. */
function rsvLue(string $chemin): bool
{
    $c = new Company(['denomination' => 'Zzrobot', 'siren' => '941234567', 'city_name' => 'Lyon']);
    $c->id = 7;

    return $chemin === 'lot'
        ? (new DomainFinderService)->guessDomainsBatch([$c]) === [7 => 'https://zzrobot.fr/']
        : (new DomainFinderService)->recupererAccueil('zzrobot.fr') === RSV_PAGE;
}

/** @return list<string> les pages demandées, robots.txt mis à part */
function rsvPages(SiteLocal $site): array
{
    return array_values(array_filter($site->demandes(), static fn (string $d): bool => str_starts_with($d, 'zzrobot.fr') || str_starts_with($d, 'www.zzrobot.fr') ? ! str_ends_with($d, '/robots.txt') : false));
}
dataset('recherches', ['devinette en lot' => ['lot'], 'accueil seul' => ['seul']]);

test('redirection permise : suivie, même hôte, autre hôte et http, robots.txt de chaque origine lu une fois', function (string $chemin, string $vers, array $pages) {
    $this->site->page('zzrobot.fr/', '', 'text/html', ['Location' => $vers], '301 Moved Permanently')
        ->page('zzrobot.fr/fr', '', 'text/html', ['Location' => '/fr/'], '302 Found')
        ->page('zzrobot.fr/fr/', RSV_PAGE)->page('www.zzrobot.fr/', RSV_PAGE);

    expect(rsvLue($chemin))->toBeTrue()->and(rsvPages($this->site))->toBe(['zzrobot.fr/', ...$pages])
        ->and(array_count_values($this->site->demandes())['zzrobot.fr/robots.txt'])->toBe(1);
})->with('recherches')->with([
    'même hôte, deux sauts' => ['/fr', ['zzrobot.fr/fr', 'zzrobot.fr/fr/']],
    'www' => ['https://www.zzrobot.fr/', ['www.zzrobot.fr/']],
    'http' => ['http://www.zzrobot.fr/', ['www.zzrobot.fr/']],
]);

test('redirection vers une page interdite : jamais demandée', function (string $chemin, string $vers, array $pages) {
    $this->site->page('zzrobot.fr/', '', 'text/html', ['Location' => $vers], '302 Found')
        ->page('zzrobot.fr/saut', '', 'text/html', ['Location' => '/interdit/b'], '307 Temporary Redirect')
        ->page('www.zzrobot.fr/robots.txt', "User-agent: *\nDisallow: /", 'text/plain')
        ->page('panne.zzrobot.fr/robots.txt', '', 'text/plain', [], '503 Service Unavailable')
        ->page('partiel.zzrobot.fr/robots.txt', 'User-agent: *', 'text/plain', [], '206 Partial Content')
        ->defaut(RSV_PAGE);

    expect(rsvLue($chemin))->toBeFalse()->and(rsvPages($this->site))->toBe(['zzrobot.fr/', ...$pages])
        ->and(array_filter($this->site->demandes(), static fn (string $d): bool => preg_match('#^(panne|partiel)\.zzrobot\.fr/(?!robots\.txt)#', $d) === 1))->toBe([]);
})->with('recherches')->with([
    'même hôte' => ['/interdit/a', []],
    'au second saut' => ['/saut', ['zzrobot.fr/saut']],
    'autre hôte' => ['https://www.zzrobot.fr/', []],
    'robots.txt de l’arrivée en panne' => ['https://panne.zzrobot.fr/', []],
    'robots.txt de l’arrivée partiel (206)' => ['https://partiel.zzrobot.fr/', []],
]);

test('redirection vers une adresse interne, illisible ou en boucle : rien d\'autre n\'est demandé', function (string $chemin, string $vers, int $demandes) {
    $this->site->page('zzrobot.fr/', '', 'text/html', ['Location' => $vers], '302 Found')->defaut(RSV_PAGE);

    expect(rsvLue($chemin))->toBeFalse()
        ->and(array_filter($this->site->demandes(), static fn (string $d): bool => ! str_starts_with($d, 'zzrobot.com')))->toHaveCount($demandes);
})->with('recherches')->with(['interne' => ['http://169.254.169.254/latest', 2], 'illisible' => ['http:///x', 2], 'boucle' => ['/', 7]]);

test('robots.txt partiel (206) au départ : la page n\'est pas demandée', function (string $chemin) {
    $this->site->page('zzrobot.fr/robots.txt', 'User-agent: *', 'text/plain', [], '206 Partial Content')->defaut(RSV_PAGE);

    expect(rsvLue($chemin))->toBeFalse()->and(rsvPages($this->site))->toBe([]);
})->with('recherches');

test('Pages Jaunes : une redirection vers une page interdite n\'est pas suivie, une permise l\'est', function (string $vers, ?string $attendu, bool $demandee) {
    $this->site->page('www.pagesjaunes.fr/robots.txt', "User-agent: *\nDisallow: /interdit", 'text/plain')
        ->page('www.pagesjaunes.fr/recherche/lyon/zzrobot', '', 'text/html', ['Location' => $vers], '302 Found')
        ->defaut('<a class="company-website" href="https://www.zzrobot.test/">site</a>');

    expect((new ReflectionMethod(DomainFinderService::class, 'searchPagesJaunes'))->invoke(new DomainFinderService, 'Zzrobot', 'Lyon'))->toBe($attendu)
        ->and(in_array('www.pagesjaunes.fr' . $vers, $this->site->demandes(), true))->toBe($demandee);
})->with([['/interdit/a', null, false], ['/liste', 'https://zzrobot.test/', true]]);
