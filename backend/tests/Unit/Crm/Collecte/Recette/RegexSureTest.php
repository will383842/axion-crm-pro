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
    expect(lireAvecRegexSure('(a|aa)+$', str_repeat('a', 1500) . '!'))->toBeNull()
        ->and(lireAvecRegexSure('a', str_repeat('b', 3_000_000)))->toBeNull()
        ->and(microtime(true) - $debut)->toBeLessThan(1.0);
});

test('RegexSure : motif lourd refusé d’emblée sur un gros texte, même déjà compilé avec JIT (texte <= TEXTE_MAX pour atteindre le moteur)', function () {
    foreach (['\d+\d+\d+[^\d]' => '1', '(b|bb)+$' => 'b'] as $motif => $caractere) {
        preg_match("\x01" . $motif . "\x01u", str_repeat($caractere, 3));
        $texte = str_repeat($caractere, RegexSure::TEXTE_MAX);
        $debut = microtime(true);
        expect(lireAvecRegexSure($motif, $texte))->toBeNull()
            ->and(microtime(true) - $debut)->toBeLessThan(1.0);
    }
});

test('RegexSure : quantificateurs imbriqués en série (limite remise à zéro à chaque position) → < 0,2 s', function () {
    $texte = str_repeat('a', RegexSure::TEXTE_MAX - 1) . '!';
    foreach (['.{0,25}.{0,25}.{0,25}$', '\w{0,25}\w{0,25}\w{0,25}$'] as $motif) {
        $debut = microtime(true);
        lireAvecRegexSure($motif, $texte);
        expect(microtime(true) - $debut)->toBeLessThan(0.2);
    }
});

test('RegexSure : motifs explosifs refusés, motifs sains acceptés (validés au banc d’essai)', function () {
    $texte = str_repeat('a', 30) . '!';
    foreach (['(a|aa)+$', '(a+)+$', '(b|bb)+$'] as $motif) {
        $texte = str_repeat($motif[1] === 'b' ? 'b' : 'a', 40) . '!';
        expect(RegexSure::executer($motif, $texte)['erreur'])->not->toBe(PREG_NO_ERROR);
    }
    expect(RegexSure::executer('0[1-9](?:[ .-]?\d{2}){4}', 'Tel 06 00 00 00 00')['erreur'])->toBe(PREG_NO_ERROR)
        ->and(RegexSure::executer('[a-z0-9._-]+@[a-z0-9.-]+\.[a-z]{2,}', 'a@b.fr')['valeur'])->toBe('a@b.fr');
});

test('RegexSure : limite remise à zéro à chaque position → durée totale bornée (blocs de chiffres)', function () {
    $texte = substr(str_repeat(str_repeat('1', 40) . ' ', 600), 0, RegexSure::TEXTE_MAX);
    $debut = microtime(true);
    expect(strlen($texte))->toBeLessThanOrEqual(RegexSure::TEXTE_MAX)
        ->and(lireAvecRegexSure('\d+\d+\d+\d+x', $texte))->toBeNull()
        ->and(microtime(true) - $debut)->toBeLessThan(1.0);
});

test('RegexSure : texte au-dessus de TEXTE_MAX (2 000 octets) refusé', function () {
    expect(RegexSure::TEXTE_MAX)->toBeLessThanOrEqual(2_000)
        ->and(lireAvecRegexSure('a', str_repeat('b', RegexSure::TEXTE_MAX + 1)))->toBeNull();
});
