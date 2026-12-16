<?php

/**
 * V1-43c — création assistée : page réduite et masquée, Claude SIMULÉ (`Http::fake`), JSON validé, plafond de dépense.
 * Aucun appel réel, aucune clé réelle, site inventé `exemple.test`.
 */

use App\Crm\Claude\ErreurClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Collecte\Recette\CreationAssistee;
use App\Crm\Collecte\Recette\ErreurCreation;
use App\Crm\Collecte\Recette\ValidateurRecette;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

const CA_API = 'https://api.anthropic.com/v1/messages';
const CA_PAGE = '<html><body><h1 class="nom">Cabinet Exemple</h1><p class="tel">Tél 04 00 00 00 01</p><a href="mailto:secret@exemple.test">mail</a><a href="tel:0400000002">t</a></body></html>';

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    config(['crm.enrichissement.payant_actif' => true, 'services.anthropic.modele' => 'claude-haiku-5-5', 'services.anthropic.version_api' => '2023-06-01',
        'services.anthropic.plafond_recettes_mois_usd' => null]);
});
afterEach(fn () => Carbon::setTestNow());

function caRotation(): RotationCles
{
    return new class(['compte_a'], ['compte_a' => 'sk-test-AAAA-secret']) extends RotationCles
    {
        protected function lireEtats(): array
        {
            return [];
        }

        protected function ecrireEtat(string $alias, string $etat): void {}
    };
}

function caRecette(array $surcharge = []): array
{
    return $surcharge + [
        'format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml', 'filtre_url' => '/agence/[^/]+$'],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1.nom']], 'telephone' => [['attr' => 'a[href^="tel:"]@href']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ];
}

function caFaux(mixed $reponseClaude): void
{
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/agence/1' => Http::response(CA_PAGE, 200, ['Content-Type' => 'text/html']),
        CA_API => $reponseClaude,
    ]);
}

function caClaude(string $texte): Response|PromiseInterface
{
    return Http::response(['content' => [['type' => 'text', 'text' => $texte]], 'usage' => ['input_tokens' => 3000, 'output_tokens' => 400]], 200);
}

function caProposer(int $depense = 0, string $url = 'https://exemple.test/agence/1'): array
{
    return (new CreationAssistee(caRotation()))->proposer('exemple.test', ['delai_ms' => 500], $url, $depense, static function (int $ms): void {});
}

test('nominal : seule la page masquée part chez Claude, le JSON est validé, le coût est rendu', function () {
    caFaux(caClaude(json_encode(['recette' => json_encode(caRecette(['site' => 'autre.test']))])));

    $r = caProposer();

    expect($r['definition']['site'])->toBe('exemple.test')
        ->and($r['cout_micro'])->toBeGreaterThan(0)
        ->and((new ValidateurRecette)->valider($r['definition'], 'exemple.test', false))->toBe([]);
    Http::assertSent(function (Request $q): bool {
        if ($q->url() !== CA_API) {
            return true;
        }
        $corps = $q->body();

        return ! str_contains($corps, '04 00 00 00 01') && ! str_contains($corps, '0400000002') && ! str_contains($corps, 'secret@')
            && str_contains($corps, '[TEL]') && str_contains($corps, 'h1 class=\"nom\"') && $q['max_tokens'] === 4000;
    });
});

test('plafond de dépense du mois atteint : ErreurClaude::BUDGET et aucun appel à Claude', function () {
    caFaux(caClaude('{}'));

    expect(fn () => caProposer(20_000_000))->toThrow(fn (ErreurClaude $e) => expect($e->type)->toBe(ErreurClaude::BUDGET));
    Http::assertNotSent(fn (Request $q): bool => $q->url() === CA_API);

    config(['services.anthropic.plafond_recettes_mois_usd' => 0.0]); // poste coupé
    expect(fn () => caProposer(0))->toThrow(fn (ErreurClaude $e) => expect($e->type)->toBe(ErreurClaude::BUDGET));
});

test('sortie qui n\'est pas du JSON de recette : refusée, rien n\'est gardé', function (string $texte) {
    caFaux(caClaude($texte));

    expect(fn () => caProposer())->toThrow(fn (ErreurClaude $e) => expect($e->type)->toBe(ErreurClaude::SORTIE_INVALIDE));
})->with([
    'pas de JSON' => ['bonjour'],
    'recette non JSON' => ['{"recette":"pas du json"}'],
    'recette liste' => ['{"recette":"[1,2]"}'],
]);

test('recette qui échoue au validateur : ErreurCreation avec les erreurs et le coût déjà dépensé', function () {
    caFaux(caClaude(json_encode(['recette' => json_encode(caRecette(['moteur' => 'inconnu']))])));

    try {
        caProposer();
        $this->fail('ErreurCreation attendue');
    } catch (ErreurCreation $e) {
        expect($e->motif)->toBe('recette_invalide')->and($e->erreurs)->not->toBe([])->and($e->coutMicro)->toBeGreaterThan(0);
    }
});

test('adresse hors du site : refusée avant tout appel ; payant fermé : aucun appel', function () {
    caFaux(caClaude('{}'));
    expect(fn () => caProposer(0, 'https://autre.test/x'))->toThrow(fn (ErreurCreation $e) => expect($e->motif)->toBe('url_hors_site'));
    Http::assertNothingSent();

    config(['crm.enrichissement.payant_actif' => false]);
    expect(fn () => caProposer())->toThrow(fn (ErreurClaude $e) => expect($e->type)->toBe(ErreurClaude::PAYANT_INACTIF));
    Http::assertNotSent(fn (Request $q): bool => $q->url() === CA_API);
});

test('B2 contact réparti sur plusieurs balises : refusé (masque_incomplet), aucun appel à Claude', function (string $contact) {
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/agence/1' => Http::response('<html><body><h1 class="nom">Cabinet</h1>' . $contact . '</body></html>', 200, ['Content-Type' => 'text/html']),
        CA_API => caClaude('{}'),
    ]);

    expect(fn () => caProposer())->toThrow(fn (ErreurCreation $e) => expect($e->motif)->toBe('masque_incomplet'));
    Http::assertNotSent(fn (Request $q): bool => $q->url() === CA_API);
})->with([
    'e-mail' => ['<p><span>contact</span>@<span>x.fr</span></p>'],
    'téléphone' => ['<p><span>06 12 34</span> <span>56 78</span></p>'],
]);
