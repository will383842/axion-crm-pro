<?php

use App\Envoi\Chauffe\DecisionFrein;
use App\Envoi\Chauffe\FreinsDomaine;
use App\Envoi\Chauffe\Seuils;

/** ENV-FREINS — règles pures par domaine et en taux. Aucune base, aucun envoi. */
function mesuresDomaine(array $m = []): array
{
    return $m + ['envoyes7j' => 2000, 'plaintes7j' => 0, 'rebonds7j' => 0, 'rebondsJour' => 0, 'refus57x24h' => 0, 'stop7j' => 0, 'temoin' => false];
}

test('domaine sain : aucune pause', function () {
    expect(FreinsDomaine::decider(mesuresDomaine()))->toBeNull();
});

test('plaintes : au-delà de 0,1 % dès 500 envois, pause ; 0,1 % pile ou sous 500 envois, rien', function () {
    expect(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 2000, 'plaintes7j' => 3])))->toBe(DecisionFrein::DOMAINE_PLAINTES)
        ->and(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 2000, 'plaintes7j' => 2])))->toBeNull()
        ->and(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 499, 'plaintes7j' => 3])))->toBeNull();
});

test('rebonds durs : taux > 2 % dès 100 envois, ou 3 dans la journée', function () {
    expect(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 1000, 'rebonds7j' => 21])))->toBe(DecisionFrein::DOMAINE_REBONDS)
        ->and(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 1000, 'rebonds7j' => 20])))->toBeNull()
        ->and(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 5000, 'rebondsJour' => 3])))->toBe(DecisionFrein::DOMAINE_REBONDS);
});

test('refus 5.7.x répétés : pause à partir de 3', function () {
    expect(FreinsDomaine::decider(mesuresDomaine(['refus57x24h' => Seuils::DOMAINE_REFUS_57X_MAX])))->toBe(DecisionFrein::DOMAINE_REFUS_57X)
        ->and(FreinsDomaine::decider(mesuresDomaine(['refus57x24h' => Seuils::DOMAINE_REFUS_57X_MAX - 1])))->toBeNull();
});

test('réponses STOP : > 1 % dès 100 envois', function () {
    expect(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 1000, 'stop7j' => 11])))->toBe(DecisionFrein::DOMAINE_STOP)
        ->and(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 1000, 'stop7j' => 10])))->toBeNull()
        ->and(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 99, 'stop7j' => 99])))->toBeNull();
});

test('témoin en indésirables : pause immédiate, quel que soit le volume', function () {
    expect(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 0, 'temoin' => true])))->toBe(DecisionFrein::DOMAINE_TEMOIN);
});

test('le taux est celui du domaine : 3 plaintes sur 50 000 envois d\'un autre domaine ne touchent pas celui-ci', function () {
    expect(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 50000, 'plaintes7j' => 3])))->toBeNull()
        ->and(FreinsDomaine::decider(mesuresDomaine(['envoyes7j' => 600, 'plaintes7j' => 3])))->toBe(DecisionFrein::DOMAINE_PLAINTES);
});

test('le frein global reste intact : mêmes seuils absolus qu\'avant', function () {
    expect(Seuils::PLAINTES_ARRET)->toBe(2)->and(Seuils::REBONDS_DURS_JOUR_MAX)->toBe(3)->and(Seuils::REBONDS_DURS_TAUX_MAX)->toBe(0.02);
});
