<?php

/**
 * V1-38 — extraction (JSON-LD, microdonnées, CSS, attribut, regex, décodeurs, api_json) et normalisation
 * (contact obligatoire, CP → département → région, BAN en cache, ambigu = vide). Fixtures inventées.
 */

use App\Contracts\BanGeocoder;
use App\Crm\Collecte\Moteur\Extraction;
use App\Crm\Collecte\Moteur\NormaliseFiche;
use App\Data\Sources\GeocodeResult;

const CHAMPS_FICHE = [
    'nom' => [['jsonld' => 'name'], ['css' => 'h1.nom']],
    'telephone' => [['microdata' => 'telephone'], ['regex' => '0[1-9](?:[ .]?\d{2}){4}']],
    'email' => [['attr' => 'a.cache@data-cfemail', 'decodeur' => 'cfemail'], ['css' => '.mel', 'decodeur' => 'at_texte']],
    'code_postal' => [['jsonld' => 'address.postalCode'], ['microdata' => 'address.postalCode']],
    'ville' => [['css' => 'table td.ville']],
];

// Page STATIQUE (telle que servie) et la MÊME page RENDUE par un navigateur : tbody ajouté, espaces écrasés,
// attributs réordonnés, script ajouté, adresse protégée décodée en clair.
const PAGE_STATIQUE = <<<'HTML'
<html><head><script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"WebSite","name":""},
{"@type":"LocalBusiness","name":"Atelier   Exemple","address":{"postalCode":"69003"}}]}</script></head>
<body><h1 class="nom">Autre nom</h1>
<div itemscope itemtype="https://schema.org/LocalBusiness"><span itemprop="telephone">04 00
 00 00 01</span></div>
<a class="cache" data-cfemail="2b4f4e5b6b4e534e465b474e055f4e585f">[email protected]</a>
<table><tr><td class="ville">
   Lyon
</td></tr></table></body></html>
HTML;

const PAGE_RENDUE = <<<'HTML'
<html><head><script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"WebSite","name":""},{"@type":"LocalBusiness","name":"Atelier Exemple","address":{"postalCode":"69003"}}]}</script><script>window.x=1</script></head><body><h1 class="nom">Autre nom</h1><div itemtype="https://schema.org/LocalBusiness" itemscope=""><span itemprop="telephone">04 00 00 00 01</span></div><a data-cfemail="2b4f4e5b6b4e534e465b474e055f4e585f" class="cache" href="mailto:dep@exemple.test">dep@exemple.test</a><table><tbody><tr><td class="ville">Lyon</td></tr></tbody></table></body></html>
HTML;

test('même résultat sur HTML statique et HTML rendu (JSON-LD @graph, microdonnées, attribut cfemail, CSS)', function () {
    $attendu = ['nom' => 'Atelier Exemple', 'telephone' => '04 00 00 00 01', 'email' => 'dep@exemple.test', 'code_postal' => '69003', 'ville' => 'Lyon'];

    expect((new Extraction(PAGE_STATIQUE))->extraire(CHAMPS_FICHE))->toBe($attendu)
        ->and((new Extraction(PAGE_RENDUE))->extraire(CHAMPS_FICHE))->toBe($attendu);
});

test('extracteurs dans l’ordre : le suivant prend le relais ; regex texte par texte ; décodeurs', function () {
    $html = '<h1 class="nom">Cabinet Exemple</h1><p>Tél. 05.00.00.00.02</p><p class="mel">contact [at] exemple [dot] test</p>'
        . '<span class="rev">tset.elpmexe@ofni</span>';
    $champs = CHAMPS_FICHE + ['prenom' => [['css' => '.rev', 'decodeur' => 'inverse']]];

    expect((new Extraction($html))->extraire($champs))->toBe([
        'nom' => 'Cabinet Exemple', 'telephone' => '05.00.00.00.02', 'email' => 'contact@exemple.test', 'prenom' => 'info@exemple.test',
    ])->and(Extraction::decoder('a&amp;b &eacute;', 'entites'))->toBe('a&b é')
        ->and(Extraction::decoder('jean (arobase) exemple (point) test', 'at_texte'))->toBe('jean@exemple.test');
});

test('api_json : chemins dans l’élément, listes et index', function () {
    $element = ['raison' => 'Exemple SARL', 'contacts' => [['tel' => '0100000003']], 'adresse' => ['cp' => 75011]];
    $champs = ['nom' => [['api_json' => 'raison']], 'telephone' => [['api_json' => 'contacts.0.tel']], 'code_postal' => [['api_json' => 'adresse.cp']], 'ville' => [['api_json' => 'contacts.tel.x']]];

    expect((new Extraction('', $element))->extraire($champs))->toBe(['nom' => 'Exemple SARL', 'telephone' => '0100000003', 'code_postal' => '75011']);
});

test('regex de recette catastrophique : bornée, rien trouvé, en moins d’une seconde', function () {
    $debut = microtime(true);
    $html = '<p>' . str_repeat('a', 5000) . '!</p><p>' . str_repeat('a', 30) . '!</p>';

    expect((new Extraction($html))->extraire(['nom' => [['regex' => '(a|aa)+$']]]))->toBe([])
        ->and(microtime(true) - $debut)->toBeLessThan(1.0);
});

test('budget de temps par page : la regex s’arrête quand il est épuisé (total borné)', function () {
    $html = '<body>' . str_repeat('<p>rien</p>', 200) . '<p>0102030405</p></body>';
    $ns = 0;
    $horloge = function () use (&$ns): int {
        return $ns += 400_000_000; // 0,4 s par lecture de l'horloge
    };
    $champs = ['telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']]];

    expect((new Extraction($html, null, $horloge))->extraire($champs))->toBe([])
        ->and((new Extraction($html))->extraire($champs))->toBe(['telephone' => '0102030405']);
});

function banFixe(?GeocodeResult $r, int &$appels): BanGeocoder
{
    return new class($r, $appels) implements BanGeocoder
    {
        public function __construct(private ?GeocodeResult $r, private int &$appels) {}

        public function geocode(string $address, ?string $postcode = null): ?GeocodeResult
        {
            $this->appels++;

            return $this->r;
        }
    };
}

test('sans téléphone ni e-mail valide : pas de fiche, compteur ; CP → département → région ; formats', function () {
    $appels = 0;
    $n = new NormaliseFiche(banFixe(null, $appels));

    expect($n->normaliser(['nom' => 'Sans contact', 'telephone' => '12', 'email' => 'pas-un-mail']))->toBeNull()
        ->and($n->normaliser(['nom' => '  Exemple   SAS ', 'telephone' => '+33 (0)4 00 00 00 01', 'code_postal' => '20 090']))->toMatchArray([
            'nom' => 'Exemple SAS', 'telephone' => '+33400000001', 'email' => null, 'code_postal' => '20090', 'departement' => '2A', 'region' => '94',
        ])
        ->and($n->normaliser(['email' => 'mailto:Contact@Exemple.TEST?subject=x', 'code_postal' => '69003'])['email'])->toBe('contact@exemple.test')
        ->and($n->compteurs())->toMatchArray(['fiches' => 2, 'sans_contact' => 1])
        ->and($appels)->toBe(0);
});

test('ville seule : BAN en cache (un appel pour deux fiches) ; ville ambiguë ou autre commune = vide', function () {
    $appels = 0;
    $lyon = new GeocodeResult(address: 'Lyon', lat: 45.7, lon: 4.8, insee: '69123', postcode: '69001', city: 'Lyon', confidence: 0.9);
    $n = new NormaliseFiche(banFixe($lyon, $appels));
    $fiche = fn (NormaliseFiche $n, string $ville) => $n->normaliser(['telephone' => '0400000001', 'ville' => $ville]);

    expect($fiche($n, 'Lyon'))->toMatchArray(['departement' => '69', 'region' => '84', 'code_postal' => null])
        ->and($fiche($n, ' lyon ')['departement'])->toBe('69')
        ->and($appels)->toBe(1);

    $autre = 0;
    $faible = new NormaliseFiche(banFixe(new GeocodeResult(address: 'x', lat: 0, lon: 0, insee: '69123', city: 'Lyon', confidence: 0.4), $autre));
    $voisine = new NormaliseFiche(banFixe($lyon, $autre));

    expect($fiche($faible, 'Lyons'))->toMatchArray(['departement' => null, 'region' => null])
        ->and($fiche($voisine, 'Villeurbanne'))->toMatchArray(['departement' => null, 'region' => null])
        ->and($voisine->compteurs()['ville_ambigue'])->toBe(1);
});
