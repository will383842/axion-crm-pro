<?php

/**
 * Garde d'environnement des scripts ouvriers (`tests/Support/ouvrier_*.php`) : hors `APP_ENV=testing`, ils s'arrêtent avec un
 * code non nul AVANT toute écriture (le démarrage de l'application, la lecture des arguments et les écritures viennent après).
 * Aucune base, aucun réseau : les arguments sont volontairement absents (la garde passe avant leur lecture).
 */
// Tous les ouvriers présents (y compris un futur) : un ouvrier sans garde fait rougir ce test.
$ouvriers = array_map('basename', glob(dirname(__DIR__, 2) . '/Support/ouvrier_*.php') ?: []);

/** @return array{code: int, sortie: string, erreur: string} */
function ouvrierHorsTest(string $script, string $env): array
{
    $p = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/Support/' . $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3), array_merge(getenv(), ['APP_ENV' => $env, 'ENVOI_REEL_ACTIF' => 'false']));
    expect(is_resource($p))->toBeTrue();
    $sortie = (string) stream_get_contents($pipes[1]);
    $erreur = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($p), 'sortie' => $sortie, 'erreur' => $erreur];
}

test('la liste des scripts ouvriers est EXACTEMENT celle attendue (un ajout ou un retrait doit être décidé ici)', function () use ($ouvriers) {
    $attendus = ['ouvrier_butee.php', 'ouvrier_chauffe.php', 'ouvrier_cycle.php', 'ouvrier_feu_vert.php', 'ouvrier_injection.php', 'ouvrier_prospects.php', 'ouvrier_requete_signee.php', 'ouvrier_saisie.php', 'ouvrier_sequenceur.php'];
    sort($ouvriers);
    expect($ouvriers)->toBe($attendus);
});

test('les sous-processus de concurrence posent la garde en première instruction', function () {
    foreach (['arret-general-concurrent.php', 'lever-tout-arreter-concurrent.php', 'opposition-concurrente.php', 'campagne-code-concurrent.php', 'fusion-concurrente.php', 'reponse-fiche-concurrente.php', 'ouvrier_sequenceur.php', 'signalement-concurrent.php'] as $script) {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/Support/' . $script);
        $apresEntete = preg_replace('~^<\?php\s*(?:/\*.*?\*/\s*)?(?:use [^;]+;\s*)*~s', '', $src);
        expect($apresEntete)->toStartWith("require __DIR__ . '/garde_environnement_ouvrier.php';", "{$script} : la garde doit être la première instruction");
    }
});

foreach ($ouvriers as $script) {
    foreach (['local', 'production', 'staging'] as $env) {
        test("{$script} refuse de tourner en environnement « {$env} » (code non nul, message, aucune sortie de résultat)", function () use ($script, $env) {
            $r = ouvrierHorsTest($script, $env);

            expect($r['code'])->not->toBe(0)
                ->and($r['erreur'])->toContain('APP_ENV=testing')
                ->and(trim($r['sortie']))->toBe('');
        });
    }
}

test('chaque script ouvrier appelle la garde avant de lire ses arguments ou d\'écrire', function () use ($ouvriers) {
    foreach ($ouvriers as $script) {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/Support/' . $script);
        $garde = strpos($src, 'garde_environnement_ouvrier.php');
        expect($garde)->not->toBeFalse("{$script} n'appelle pas la garde");
        foreach (['[, $ws', 'microtime(true) <', 'DB::', '->bootstrap()'] as $apres) {
            $p = strpos($src, $apres);
            if ($p !== false) {
                expect($garde)->toBeLessThan($p, "{$script} : la garde doit précéder « {$apres} »");
            }
        }
    }
});
