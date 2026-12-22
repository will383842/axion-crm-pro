<?php

/**
 * GARDE L8-13 : le workflow d'essai de volume ne vise jamais la production.
 *
 * Elle LIT les fichiers du dépôt. Elle ne prouve pas ce qu'un exploitant exporte à la main :
 * elle prouve que le dépôt ne le lui demande pas. Le test frère
 * `BancDeChargeNeViseJamaisLaProductionTest` couvre `load-tests/`.
 */
function racineDepotL813(): string
{
    // Pas de TestCase : la garde ne lit que des fichiers (aucune base nécessaire).
    return dirname(__DIR__, 4);
}

function lireL813(string $relatif): string
{
    $chemin = racineDepotL813() . '/' . $relatif;
    expect(is_file($chemin))->toBeTrue('L8-13 : ' . $relatif . ' introuvable, la garde ne lirait rien.');

    return (string) file_get_contents($chemin);
}

/** Le workflow sans ses lignes de commentaire (un commentaire peut nommer ce qu'il interdit). */
function workflowSansCommentairesL813(): string
{
    $lignes = preg_split('/\R/', lireL813('.github/workflows/essai-volume.yml')) ?: [];

    return implode("\n", array_filter($lignes, static fn (string $l): bool => ! str_starts_with(ltrim($l), '#')));
}

test('L8-13 — aucun secret, aucun environnement, aucun ssh, aucun nom de production', function () {
    $w = workflowSansCommentairesL813();

    expect(preg_match('/secrets\s*\./', $w))->toBe(0, 'secrets. interdit');
    expect(preg_match('/^\s*environment\s*:/m', $w))->toBe(0, 'environment: interdit');
    expect(preg_match('/\b(ssh|scp|sftp|rsync)\b/i', $w))->toBe(0, 'accès distant interdit');
    expect(preg_match('/axion-crm-pro\.com|https?:\/\/(?!localhost|127\.0\.0\.1)|production|prod\b|deploy/i', $w))
        ->toBe(0, 'nom, domaine ou URL de production interdits');
    // Témoin de non-vacuité : le fichier est bien lu.
    expect($w)->toContain('crm:volume-fictif')->toContain('crm:volume-mesurer');
});

test('L8-13 — timeout-minutes présent et au plus 90', function () {
    preg_match_all('/^\s*timeout-minutes\s*:\s*(\d+)\s*$/m', workflowSansCommentairesL813(), $m);

    expect($m[1])->not->toBeEmpty();
    foreach ($m[1] as $minutes) {
        expect((int) $minutes)->toBeGreaterThan(0)->toBeLessThanOrEqual(90);
    }
});

test('L8-13 — déclencheurs : schedule et workflow_dispatch seulement', function () {
    $w = workflowSansCommentairesL813();
    preg_match('/^on\s*:\s*\n((?:[ \t]+.*\n|\n)+)/m', $w . "\n", $bloc);
    preg_match_all('/^  ([a-z_]+)\s*:/m', $bloc[1] ?? '', $declencheurs);

    expect($declencheurs[1])->toEqualCanonicalizing(['schedule', 'workflow_dispatch']);
});

test('L8-13 — VOLUME_FICTIF_AUTORISE=1 posé dans le job et nulle part ailleurs', function () {
    $w = workflowSansCommentairesL813();

    expect(substr_count($w, 'VOLUME_FICTIF_AUTORISE'))->toBe(1);
    expect(preg_match('/^\s{6}VOLUME_FICTIF_AUTORISE\s*:\s*[\'"]?1[\'"]?\s*$/m', $w))->toBe(1);
    // Posé sous le bloc `env:` du job (indentation 6), donc après `jobs:`.
    expect(strpos($w, 'VOLUME_FICTIF_AUTORISE'))->toBeGreaterThan(strpos($w, "\njobs:"));

    foreach (['Makefile', 'load-tests/LOAD-TEST-RUNBOOK.md'] as $autre) {
        expect(preg_match('/VOLUME_FICTIF_AUTORISE\s*[:=]\s*[\'"]?1/', lireL813($autre)))
            ->toBe(0, $autre . ' ne doit pas poser VOLUME_FICTIF_AUTORISE=1 en dur');
    }
});

test('L8-13 — le rapport part en artefact, rétention 30 jours', function () {
    $w = workflowSansCommentairesL813();

    expect($w)->toContain('actions/upload-artifact@')->toContain('volume-mesures.json');
    expect(preg_match('/^\s*retention-days\s*:\s*30\s*$/m', $w))->toBe(1);
});

test('L8-13 — le runbook a sa section « essai de volume » et garde son refus', function () {
    $r = lireL813('load-tests/LOAD-TEST-RUNBOOK.md');

    expect($r)->toContain('essai de volume')->toContain('essai-volume.yml')->toContain('make essai-volume')
        ->toContain('REFUS');
});

test('L8-13 — la cible make essai-volume existe et est locale', function () {
    $m = lireL813('Makefile');

    expect($m)->toMatch('/^essai-volume:/m')->and($m)->toContain('crm:volume-mesurer');
});

test('L8-13 — témoin : bootstrap/cache et .env sont préparés AVANT composer install', function () {
    $w = workflowSansCommentairesL813();
    $install = strpos($w, 'composer install');

    expect($install)->not->toBeFalse();
    foreach (['mkdir -p backend/bootstrap/cache', 'backend/storage/logs', 'cp .env.example backend/.env'] as $attendu) {
        $pos = strpos($w, $attendu);
        expect($pos)->not->toBeFalse('L8-13 : « ' . $attendu . ' » absent du workflow.');
        expect($pos)->toBeLessThan($install, 'L8-13 : « ' . $attendu . ' » doit précéder composer install.');
    }
});
