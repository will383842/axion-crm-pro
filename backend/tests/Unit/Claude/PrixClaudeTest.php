<?php

use App\Crm\Claude\PrixClaude;

// Tarif officiel relevé le 09/12/2026 sur https://platform.claude.com/docs/en/about-claude/pricing
// Haiku 5.5 (prompt <= 100 000 jetons) : entrée 0,10 $ ; sortie 0,50 $ ; écriture cache 5 min 0,125 $ ; lecture cache 0,01 $ par million.
// Haiku 5.5 (prompt > 100 000 jetons, cache compris) : 0,50 $ ; 2,50 $ ; 0,625 $ ; 0,05 $.
// Sonnet 5.5 (un seul tarif) : 2 $ ; 10 $ ; 2,50 $ ; 0,10 $. Recherche web : 10 $ les 1 000.

it('calcule le coût exact de Haiku 5.5 en micro-dollars sur un usage fixé', function () {
    $r = PrixClaude::cout('claude-haiku-5-5', [
        'input_tokens' => 2000,
        'output_tokens' => 100,
        'cache_creation_input_tokens' => 1000,
        'cache_read_input_tokens' => 10000,
        'server_tool_use' => ['web_search_requests' => 1],
    ]);

    // 2000 x 0,1 + 100 x 0,5 + 1000 x 0,125 + 10000 x 0,01 + 1 recherche.
    expect($r['micro'])->toBe(200 + 50 + 125 + 100 + 10_000)
        ->and($r['anomalie'])->toBeFalse();
});

it('applique le tarif fort de Haiku et lève le drapeau au-delà de 100 000 jetons de prompt', function () {
    $normal = PrixClaude::cout('claude-haiku-5-5', ['input_tokens' => 100_000, 'output_tokens' => 0]);
    $fort = PrixClaude::cout('claude-haiku-5-5', ['input_tokens' => 100_001, 'output_tokens' => 0]);

    expect($normal['micro'])->toBe(10_000)->and($normal['anomalie'])->toBeFalse()
        ->and($fort['anomalie'])->toBeTrue()
        ->and($fort['micro'])->toBe(50_001);
});

it('compte le cache dans la longueur du prompt de Haiku', function () {
    $r = PrixClaude::cout('claude-haiku-5-5', ['input_tokens' => 1000, 'cache_read_input_tokens' => 100_000, 'output_tokens' => 1000]);

    // Prompt de 101 000 jetons : tarif fort partout (0,5 / 2,5 / 0,05).
    expect($r['anomalie'])->toBeTrue()
        ->and($r['micro'])->toBe(500 + 5_000 + 2_500);
});

it('calcule le coût exact de Sonnet 5.5, sans tarif fort', function () {
    $r = PrixClaude::cout('claude-sonnet-5-5', [
        'input_tokens' => 2000,
        'output_tokens' => 100,
        'cache_creation_input_tokens' => 1000,
        'cache_read_input_tokens' => 10000,
        'server_tool_use' => ['web_search_requests' => 1],
    ]);
    $long = PrixClaude::cout('claude-sonnet-5-5', ['input_tokens' => 500_000, 'output_tokens' => 0]);

    // 2000 x 2 + 100 x 10 + 1000 x 2,5 + 10000 x 0,1 + 1 recherche.
    expect($r['micro'])->toBe(4000 + 1000 + 2500 + 1000 + 10_000)
        ->and($long['micro'])->toBe(1_000_000);
});

it('refuse tout modèle absent de la table (jamais un prix à 0)', function (string $modele) {
    PrixClaude::cout($modele, ['input_tokens' => 10, 'output_tokens' => 1]);
})->with(['claude-opus-5-5', 'claude-haiku-4-5', 'claude-sonnet-5', 'inconnu', ''])->throws(InvalidArgumentException::class);

it('accepte exactement Haiku 5.5 et Sonnet 5.5', function () {
    PrixClaude::verifierModele('claude-haiku-5-5');
    PrixClaude::verifierModele('claude-sonnet-5-5');
    expect(PrixClaude::MODELES)->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5']);
});

it('réserve le coût maximal au prix du modèle demandé', function () {
    $haiku = PrixClaude::coutMaximal(1000, 100, 1, 'claude-haiku-5-5');
    $sonnet = PrixClaude::coutMaximal(1000, 100, 1, 'claude-sonnet-5-5');

    expect($haiku)->toBe(100 + 50 + 10_000)->and($sonnet)->toBe(2000 + 1000 + 10_000);
});

it('plafonne le total du chantier par la constante, la config ne peut que le baisser', function () {
    expect(PrixClaude::PLAFOND_TOTAL_MICRO)->toBe(200_000_000)
        ->and(PrixClaude::plafondTotalMicro(null))->toBe(PrixClaude::PLAFOND_TOTAL_MICRO)
        ->and(PrixClaude::plafondTotalMicro(50.0))->toBe(50_000_000)
        ->and(PrixClaude::plafondTotalMicro(9999.0))->toBe(PrixClaude::PLAFOND_TOTAL_MICRO)
        ->and(PrixClaude::plafondTotalMicro(0.0))->toBe(0)
        ->and(PrixClaude::plafondTotalMicro(-1.0))->toBe(0);
});

it('a un plafond « recettes » séparé de 20 $ par mois, que seule la config du responsable relève', function () {
    expect(PrixClaude::PLAFOND_RECETTES_MOIS_MICRO)->toBe(20_000_000)
        ->and(PrixClaude::plafondRecettesMicro(null))->toBe(20_000_000)
        ->and(PrixClaude::plafondRecettesMicro(30.0))->toBe(30_000_000)
        ->and(PrixClaude::plafondRecettesMicro(5.0))->toBe(5_000_000);
});

it('plafond recettes : valeur nulle ou négative coupe le poste, valeur énorme bornée à 100 $, séparé du plafond total', function () {
    expect(PrixClaude::plafondRecettesMicro(0.0))->toBe(0)
        ->and(PrixClaude::plafondRecettesMicro(-5.0))->toBe(0)
        ->and(PrixClaude::plafondRecettesMicro(100.0))->toBe(100_000_000)
        ->and(PrixClaude::plafondRecettesMicro(9999.0))->toBe(PrixClaude::PLAFOND_RECETTES_MAX_MICRO)
        // Séparation : le plafond total est borné à 200 $, le plafond recettes à 100 $.
        ->and(PrixClaude::plafondTotalMicro(150.0))->toBe(150_000_000)
        ->and(PrixClaude::plafondRecettesMicro(150.0))->toBe(100_000_000)
        ->and(PrixClaude::plafondRecettesMicro(null))->toBe(PrixClaude::PLAFOND_RECETTES_MOIS_MICRO)
        ->and(PrixClaude::plafondTotalMicro(null))->toBe(PrixClaude::PLAFOND_TOTAL_MICRO);
});
