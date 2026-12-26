<?php

namespace Tests\Unit\Envoi\Creation;

use App\Envoi\Creation\RessemblanceTextes;

/** Lot P-C : la classe pure qui compare deux textes de campagne. Aucune base, aucun réseau. */
const RT_CORPS = 'Bonjour, nous aidons les organisateurs de salons à répondre plus vite aux questions des exposants. Seriez-vous disponible mardi prochain pour en parler dix minutes au téléphone ?';

function rtPart(string $a, string $b, string $objetA = 'Vos exposants', string $objetB = 'Vos exposants'): ?float
{
    return RessemblanceTextes::part(RessemblanceTextes::suites($objetA, $a), RessemblanceTextes::suites($objetB, $b));
}

test('même texte : tout est commun', function () {
    expect(rtPart(RT_CORPS, RT_CORPS))->toBe(1.0);
});

test('majuscules, accents, ponctuation et espaces ne comptent pas', function () {
    $autre = "BONJOUR !\n\nNous aidons les organisateurs de salons — a repondre plus vite aux questions des exposants ;  seriez vous disponible mardi prochain, pour en parler dix minutes au telephone";
    expect(rtPart(RT_CORPS, $autre, 'Vos exposants', 'VOS  EXPOSANTS…'))->toBe(1.0)
        ->and(RessemblanceTextes::mots('L’Œuvre d\'été : ÇA, déjà !'))->toBe(['l', 'oeuvre', 'd', 'ete', 'ca', 'deja']);
});

test('les champs de fusion sont retirés, repli compris', function () {
    expect(RessemblanceTextes::mots('Bonjour {{prenom|Madame, Monsieur}}, chez {{organisation|votre entreprise}} aussi'))->toBe(['bonjour', 'chez', 'aussi'])
        ->and(rtPart('{{prenom|Madame, Monsieur}} ' . RT_CORPS, '{{nom|Cher lecteur}} ' . RT_CORPS . ' {{signature|L’équipe}}'))->toBe(1.0);
});

test('un prénom écrit en dur qui change laisse les textes proches', function () {
    $part = rtPart('Bonjour Paul, ' . RT_CORPS, 'Bonjour Marie, ' . RT_CORPS);
    expect($part)->toBeLessThan(1.0)->and(RessemblanceTextes::proche($part))->toBeTrue();
});

test('le pied, sous la ligne « -- », est retiré ; un tiret dans une phrase ne coupe rien', function () {
    expect(rtPart(RT_CORPS . "\n\n-- \nSociété Exemple, 1 rue de l'Exemple", RT_CORPS . "\r\n--\r\nAutre Société, 2 avenue du Test"))->toBe(1.0)
        ->and(RessemblanceTextes::mots("un -- deux\ntrois"))->toBe(['un', 'deux', 'trois']);
});

test('textes vraiment différents : rien de commun', function () {
    $autre = 'Madame, Monsieur, votre fédération publie chaque automne un guide des bonnes pratiques. Accepteriez-vous de relire notre chapitre consacré à la relation avec les adhérents ?';
    expect(rtPart(RT_CORPS, $autre, 'Vos exposants', 'Votre guide annuel'))->toBe(0.0);
});

test('un paragraphe ajouté ne cache pas la copie : la part se compte sur le texte le plus court', function () {
    expect(rtPart(RT_CORPS, RT_CORPS . ' Nous serons aussi présents au prochain congrès national, avec toute notre équipe et plusieurs démonstrations en direct.'))->toBe(1.0);
});

test('trop court ou illisible : null, jamais zéro', function () {
    $lisible = RessemblanceTextes::suites('Vos exposants', RT_CORPS);
    expect(RessemblanceTextes::suites('Deux mots', 'puis deux'))->toBeNull()                       // 4 mots
        ->and(RessemblanceTextes::suites('Deux mots', 'puis encore trois'))->toHaveCount(1)       // 5 mots : une suite
        ->and(RessemblanceTextes::suites('{{prenom|Madame Monsieur}}', '{{nom|un deux trois quatre cinq}}'))->toBeNull()
        ->and(RessemblanceTextes::suites('Vos exposants', "\xC3\x28 " . RT_CORPS))->toBeNull()     // UTF-8 invalide
        ->and(RessemblanceTextes::suites('', ''))->toBeNull()
        ->and(RessemblanceTextes::part(null, $lisible))->toBeNull()
        ->and(RessemblanceTextes::part($lisible, null))->toBeNull();
});

test('le seuil est atteint à 80 % tout juste, pas en dessous', function () {
    expect(RessemblanceTextes::SEUIL)->toBe(0.8)
        ->and(RessemblanceTextes::proche(0.8))->toBeTrue()->and(RessemblanceTextes::proche(0.79))->toBeFalse()
        // 5 suites, 4 communes : 80 % calculés, et non posés à la main.
        ->and(RessemblanceTextes::proche(RessemblanceTextes::part(array_fill_keys(['a', 'b', 'c', 'd', 'e'], true), array_fill_keys(['a', 'b', 'c', 'd', 'x'], true)) ?? 0.0))->toBeTrue();
});

test('un texte très long est borné : seuls les premiers mots sont comparés', function () {
    $long = implode(' ', array_map(static fn (int $i): string => "mot{$i}", range(1, RessemblanceTextes::MOTS_MAX + 500)));
    expect(RessemblanceTextes::suites('', $long))->toHaveCount(RessemblanceTextes::MOTS_MAX - RessemblanceTextes::MOTS_PAR_SUITE + 1)
        ->and(RessemblanceTextes::suites('', $long))->not->toHaveKey('mot2001 mot2002 mot2003 mot2004 mot2005');
});
