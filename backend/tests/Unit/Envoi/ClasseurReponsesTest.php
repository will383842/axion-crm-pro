<?php

use App\Envoi\Chauffe\Freins;
use App\Envoi\Reponses\ClasseurReponses;

/** ENV-REPONSES : classement par règles. Textes inventés. Le doute ne classe JAMAIS : la personne décide. */
test('absence : réponse d’absence claire, classée et écartée', function (string $texte) {
    $r = ClasseurReponses::classer('Réponse automatique', $texte, 'reponse_humaine');
    expect($r?->classement)->toBe('absence')->and($r?->auto)->toBeTrue();
})->with([
    'Je suis absent du bureau jusqu’au 5 janvier. Je répondrai à mon retour.',
    'Out of office until Monday. I will reply when I am back.',
    'Actuellement en congés, de retour le 12.',
]);

test('une auto-réponse de l’en-tête sans contradiction est une absence', function () {
    expect(ClasseurReponses::classer('Re: offre', 'Bonne journée.', 'auto_reponse')?->classement)->toBe('absence');
});

test('refus clair : classé refus et écarté', function (string $texte) {
    $r = ClasseurReponses::classer('Re: offre', $texte, 'reponse_humaine');
    expect($r?->classement)->toBe('refus')->and($r?->auto)->toBeTrue();
})->with([
    'Nous ne sommes pas intéressés, merci.',
    'Pas intéressé.',
    'No thanks, not interested.',
]);

test('STOP strict : classé stop et écarté ; une phrase longue reste une suggestion', function () {
    foreach (['STOP', 'stop.', 'Unsubscribe', 'Désabonnement', 'Merci de me désinscrire'] as $t) {
        $r = ClasseurReponses::classer('Re: offre', $t, 'reponse_humaine');
        expect($r?->classement)->toBe('stop', $t)->and($r?->auto)->toBeTrue($t);
    }
    $long = ClasseurReponses::classer('Re: offre', 'Merci de ne plus me contacter, STOP.', 'reponse_humaine');
    expect($long?->classement)->toBe('stop')->and($long?->auto)->toBeFalse();
});

test('intérêt : suggestion seulement, jamais écartée du frein', function () {
    $r = ClasseurReponses::classer('Re: offre', 'Oui, intéressé, pouvez-vous m’appeler cette semaine ?', 'reponse_humaine');
    expect($r?->classement)->toBe('interesse')->and($r?->auto)->toBeFalse();
});

test('le doute ne classe pas', function (string $texte) {
    expect(ClasseurReponses::classer('Re: offre', $texte, 'reponse_humaine'))->toBeNull();
})->with([
    'Je suis absent du bureau mais intéressé, rappelez-moi.',
    'Pas intéressé pour le moment, rappelez-moi dans trois mois.',
    'Pas intéressé ? Pourquoi me demander ?',
    'Bonjour, merci pour votre message.',
    '',
]);

test('un texte cité n’influence pas le classement', function () {
    $texte = "Merci, bien reçu.\n> Pas intéressé\n> STOP";
    expect(ClasseurReponses::classer('Re: offre', $texte, 'reponse_humaine'))->toBeNull();
});

test('frein humain proportionnel au volume : monte avec les envois, plafonné, jamais plus lâche qu’un réglage strict', function () {
    expect(Freins::seuilsHumains(0, 15))->toBe(['ralentir' => 10, 'pause' => 15])
        ->and(Freins::seuilsHumains(100, 15))->toBe(['ralentir' => 10, 'pause' => 15])
        ->and(Freins::seuilsHumains(160, 15))->toBe(['ralentir' => 16, 'pause' => 24])
        ->and(Freins::seuilsHumains(5000, 15))->toBe(['ralentir' => 20, 'pause' => 30])
        ->and(Freins::seuilsHumains(5000, 8))->toBe(['ralentir' => 6, 'pause' => 8]);
    expect(Freins::freinHumain(24, 24, 16))->toBe(Freins::PAUSE)
        ->and(Freins::freinHumain(17, 24, 16))->toBe(Freins::RALENTI)
        ->and(Freins::freinHumain(16, 24, 16))->toBe(Freins::NORMAL)
        ->and(Freins::freinHumain(14))->toBe(Freins::RALENTI);
});
