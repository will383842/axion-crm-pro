<?php

use App\Crm\FileContact\ReglagesFileContact;
use App\Crm\FileContact\RegleContact;
use Carbon\CarbonImmutable;

/** V4-15 — règle PURE : ni base ni réseau. Les instants sont donnés en UTC, jugés à Paris. */
function v415Reglages(array $autres = []): array
{
    return array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true], $autres);
}

function v415Candidat(int $id, array $autres = []): array
{
    return array_merge([
        'id' => $id, 'cles' => ["p{$id}"], 'telephone' => '+33199000000', 'base_legale' => 'legitimate_interest_b2b',
        'comme_personne' => false, 'opposee' => false, 'exclusions' => [], 'tentatives_30j' => 0,
        'tentee_aujourdhui' => false, 'dernier_resultat' => null, 'relance_le' => null,
    ], $autres);
}

function v415Utc(string $instant): CarbonImmutable
{
    return CarbonImmutable::parse($instant, 'UTC');
}

test('interrupteur éteint par défaut : aucun prospect, même en pleine plage', function () {
    $r = (new RegleContact)->evaluer(ReglagesFileContact::DEFAUTS, v415Utc('2026-12-22 10:00'), [v415Candidat(1)], 0);

    expect(ReglagesFileContact::DEFAUTS['actif'])->toBeFalse()
        ->and($r['fermeture'])->toBe('interrupteur_eteint')
        ->and($r['proposables'])->toBe([])
        ->and($r['ecartes'])->toBe([1 => ['interrupteur_eteint']]);
});

test('bornes d’horaires à Paris : 10h ouvre, 13h ferme, 14h rouvre, 20h ferme', function (string $utc, ?string $attendu) {
    // Décembre : Paris = UTC+1. Le 22/12/2026 est un mardi.
    expect((new RegleContact)->fermeture(v415Reglages(), v415Utc("2026-12-22 {$utc}")))->toBe($attendu);
})->with([
    ['08:59:59', 'hors_horaire'], ['09:00:00', null], ['11:59:59', null], ['12:00:00', 'hors_horaire'],
    ['12:59:59', 'hors_horaire'], ['13:00:00', null], ['18:59:59', null], ['19:00:00', 'hors_horaire'],
]);

test('changement d’heure : 08:30 UTC est fermé l’hiver et ouvert l’été (lundis autour du passage)', function () {
    $regle = new RegleContact;
    expect($regle->fermeture(v415Reglages(), v415Utc('2027-03-22 08:30')))->toBe('hors_horaire')   // 09:30 à Paris
        ->and($regle->fermeture(v415Reglages(), v415Utc('2027-03-30 08:30')))->toBeNull()           // 10:30
        ->and($regle->fermeture(v415Reglages(), v415Utc('2027-10-29 08:30')))->toBeNull()           // encore UTC+2 : 10:30
        ->and($regle->fermeture(v415Reglages(), v415Utc('2027-11-02 08:30')))->toBe('hors_horaire'); // retour à UTC+1 : 09:30
});

test('week-end, jours fériés légaux (dont mobiles) et fériés ajoutés par l’espace', function (string $jour, ?string $attendu) {
    $reglages = v415Reglages(['feries_supplementaires' => ['2027-01-04']]);
    expect((new RegleContact)->fermeture($reglages, v415Utc("{$jour} 10:00")))->toBe($attendu);
})->with([
    'samedi' => ['2026-12-26', 'jour_non_permis'], 'noël' => ['2026-12-25', 'jour_ferie'],
    'lundi de Pâques' => ['2027-03-29', 'jour_ferie'], 'ajouté par l’espace' => ['2027-01-04', 'jour_ferie'],
    'mardi ordinaire' => ['2026-12-22', null],
]);

test('jours fériés : Pâques, Ascension, Pentecôte 2027 et l’ajout de l’espace', function (string $jour, bool $ferie) {
    expect(RegleContact::estFerie(v415Utc("{$jour} 10:00"), ['2027-01-04']))->toBe($ferie);
})->with([
    ['2027-03-29', true], ['2027-05-06', true], ['2027-05-17', true], ['2027-07-14', true],
    ['2027-01-04', true], ['2027-03-30', false],
]);

test('chaque motif d’écart, et rien d’autre n’est proposé', function (array $autres, string $motif) {
    $r = (new RegleContact)->evaluer(v415Reglages(), v415Utc('2026-12-22 10:00'), [v415Candidat(1, $autres)], 0);
    expect($r['proposables'])->toBe([])->and($r['ecartes'][1])->toContain($motif);
})->with([
    'opposition' => [['opposee' => true], 'opposition'],
    'sans téléphone' => [['telephone' => null], 'sans_telephone'],
    'base absente' => [['base_legale' => null], 'base_legale_absente'],
    'base inconnue' => [['base_legale' => 'autre'], 'base_legale_non_telephone'],
    'consentement lettre' => [['base_legale' => 'consent'], 'base_legale_non_telephone'],
    'entreprise individuelle' => [['comme_personne' => true], 'consentement_requis_absent'],
    'refus' => [['dernier_resultat' => 'refus'], 'refus'],
    'numéro faux' => [['dernier_resultat' => 'coordonnee_invalide'], 'coordonnee_invalide'],
    'plafond 30 jours' => [['tentatives_30j' => 4], 'plafond_personne'],
    'déjà tentée' => [['tentee_aujourdhui' => true], 'deja_tentee_aujourdhui'],
    'relance future' => [['relance_le' => CarbonImmutable::parse('2026-12-23 09:00', 'UTC')], 'relance_non_echue'],
    'exclusion lue ailleurs' => [['exclusions' => ['ne_pas_demarcher']], 'ne_pas_demarcher'],
]);

test('plafond par jour : les places restantes seulement, et une personne une seule fois', function () {
    $candidats = [v415Candidat(1), v415Candidat(2, ['cles' => ['autre', 'p1']]), v415Candidat(3), v415Candidat(4)];
    $r = (new RegleContact)->evaluer(v415Reglages(['plafond_jour' => 3]), v415Utc('2026-12-22 10:00'), $candidats, 1);

    expect($r['proposables'])->toBe([1, 3])
        ->and($r['ecartes'][2])->toBe(['doublon_personne'])
        ->and($r['ecartes'][4])->toBe(['plafond_jour']);
});

test('réglages : on peut restreindre, jamais dépasser les bornes', function (array $autres) {
    expect(ReglagesFileContact::erreurs(array_merge(ReglagesFileContact::DEFAUTS, $autres)))->not->toBe([]);
})->with([
    'samedi' => [['jours' => [6]]], 'avant 10 h' => [['plages' => [['debut' => '09:00', 'fin' => '12:00']]]],
    'à cheval' => [['plages' => [['debut' => '12:00', 'fin' => '15:00']]]],
    'à l’envers' => [['plages' => [['debut' => '12:00', 'fin' => '11:00']]]],
    '5 en 30 jours' => [['plafond_personne_30j' => 5]], 'jour négatif' => [['plafond_jour' => -1]], '21 par jour' => [['plafond_jour' => 21]],
    'date fausse' => [['feries_supplementaires' => ['2027-02-30']]], 'actif en texte' => [['actif' => 'oui']],
]);

test('les défauts sont valides', function () {
    expect(ReglagesFileContact::erreurs(ReglagesFileContact::DEFAUTS))->toBe([]);
});

test('aucune fonction de l’extension PHP « calendar », absente de l’image de production', function () {
    foreach (glob(dirname(__DIR__, 4) . '/app/Crm/FileContact/*.php') ?: [] as $fichier) {
        expect((string) file_get_contents($fichier))->not->toMatch('/\\b(easter_\\w+|cal_\\w+|jd\\w+|\\w+tojd)\\s*\\(/');
    }
});
