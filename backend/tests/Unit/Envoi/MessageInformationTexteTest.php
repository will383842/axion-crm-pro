<?php

use App\Envoi\Information\MessageInformation;

/** Le texte lui-même : aucune des sources connues n'introduit un mot interdit, une adresse de site ou une variable. */
test('chaque source connue est écrite en clair, sans mot interdit ni nom de domaine', function () {
    expect(MessageInformation::SOURCES)->not->toBeEmpty();
    foreach (['corps' => MessageInformation::GABARIT, 'objet' => MessageInformation::OBJET, ...MessageInformation::SOURCES] as $texte) {
        expect(preg_match('/v[ée]rif|ind[ée]pendant|freelance|apporteur|grenoble|https?:|www\.|\.(com|fr|net)\b|\{\{/iu', $texte))->toBe(0, $texte);
    }
});

test('la séquence d\'information est propre à chaque espace et reconnue', function () {
    [$a, $b] = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'];
    expect(MessageInformation::sequence($a))->toBe(MessageInformation::sequence(strtoupper($a)))->not->toBe(MessageInformation::sequence($b))
        ->and(MessageInformation::estSequence($a, MessageInformation::sequence($a)))->toBeTrue()
        ->and(MessageInformation::estSequence($b, MessageInformation::sequence($a)))->toBeFalse();
});
