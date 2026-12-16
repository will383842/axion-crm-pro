<?php

use App\Crm\Collecte\RegistreCollectes;
use App\Crm\Collecte\VueSystemes;
use Illuminate\Console\Scheduling\Schedule;

/*
 * V1-27 — calcul du prochain passage (sans base : planificateur factice, horloge fixe en UTC).
 */

/** Le planificateur vient du conteneur : on y met un planificateur factice. */
function vueAvecPlanning(Schedule $planning): VueSystemes
{
    app()->instance(Schedule::class, $planning);

    return new VueSystemes(new RegistreCollectes);
}

it('calcule le prochain passage depuis le planificateur, le plus proche des commandes du système', function () {
    $planning = new Schedule('UTC');
    $planning->command('signals:nightly-scan')->dailyAt('02:00');
    $vue = vueAvecPlanning($planning);

    expect($vue->prochainPassage('signaux', new DateTimeImmutable('2026-12-16T12:00:00+00:00')))->toBe('2026-12-17T02:00:00+00:00')
        ->and($vue->prochainPassage('signaux', new DateTimeImmutable('2026-12-16T01:00:00+00:00')))->toBe('2026-12-16T02:00:00+00:00');
});

it('rend null quand rien n’est planifié pour le système', function () {
    $vue = vueAvecPlanning(new Schedule('UTC'));

    expect($vue->prochainPassage('signaux', new DateTimeImmutable('2026-12-16T12:00:00+00:00')))->toBeNull()
        ->and($vue->prochainPassage('voie_manuelle', new DateTimeImmutable('2026-12-16T12:00:00+00:00')))->toBeNull();
});

it('ne confond pas deux commandes au préfixe commun', function () {
    $planning = new Schedule('UTC');
    $planning->command('media:enrich-autre --limit=5')->hourly();
    $vue = vueAvecPlanning($planning);

    expect($vue->prochainPassage('presse', new DateTimeImmutable('2026-12-16T12:00:00+00:00')))->toBeNull();
});

it('les drapeaux ne visent que des systèmes du registre', function () {
    foreach (array_keys(VueSystemes::DRAPEAUX) as $cle) {
        expect(RegistreCollectes::existe($cle))->toBeTrue();
    }
});
