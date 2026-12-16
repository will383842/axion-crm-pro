<?php

use App\Crm\Collecte\Recette\RegexSure;

function lireAvecRegexSure(string $motif, string $texte): ?string
{
    return RegexSure::executer($motif, $texte)['valeur'];
}

test('RegexSure : regex saine (délimiteur ~ compris) ; réglages PHP rendus après usage', function () {
    $avant = ini_get('pcre.backtrack_limit');
    expect(lireAvecRegexSure('0[1-9](?:[ .-]?\d{2}){4}', 'Tel : 06 00 00 00 00 ici'))->toBe('06 00 00 00 00')
        ->and(lireAvecRegexSure('a~b', 'xa~by'))->toBe('a~b')
        ->and(ini_get('pcre.backtrack_limit'))->toBe($avant);
});

test('RegexSure : regex qui explose ou texte énorme → rien, en moins d’une seconde', function () {
    $debut = microtime(true);
    expect(lireAvecRegexSure('(a|aa)+$', str_repeat('a', 5000) . '!'))->toBeNull()
        ->and(lireAvecRegexSure('a', str_repeat('b', 3_000_000)))->toBeNull()
        ->and(microtime(true) - $debut)->toBeLessThan(1.0);
});

test('RegexSure : motif lourd sur 1 Mo → rien en moins d’une seconde, même déjà compilé avec JIT', function () {
    foreach (['\d+\d+\d+[^\d]' => '1', '(b|bb)+$' => 'b'] as $motif => $caractere) {
        preg_match("\x01" . $motif . "\x01u", str_repeat($caractere, 3));
        $texte = str_repeat($caractere, 1_000_000);
        $debut = microtime(true);
        expect(lireAvecRegexSure($motif, $texte))->toBeNull()
            ->and(microtime(true) - $debut)->toBeLessThan(1.0);
    }
});
