<?php

/**
 * Refait tests/ci/durees.json a partir des junit de TOUTES les parts, pour garder des parts equilibrees.
 *
 * Usage (depuis backend/) :  php tests/ci/relever-durees.php junit-1.xml junit-2.xml junit-3.xml junit-4.xml
 *
 * Les fichiers de 4 s et plus sont ecrits un par un ; la duree moyenne de tous les autres tient sur une ligne, et
 * decouper-suite.php la donne aussi aux fichiers nouveaux.
 */
require_once __DIR__ . '/decouper-suite.php';

$durees = [];
foreach (array_slice($argv, 1) as $junit) {
    // Lu en texte : les noms de tests (accents coupes, caracteres de controle) rendent souvent le junit illisible en XML.
    preg_match_all('~ file="(tests/(?:Unit|Feature)/[^":]+Test\.php)::[^"]*"[^>]*? time="([\d.]+)"~', (string) file_get_contents($junit), $cas, PREG_SET_ORDER);
    foreach ($cas as [, $fichier, $temps]) {
        $durees[$fichier] = ($durees[$fichier] ?? 0) + (float) $temps;
    }
}
$longs = array_filter($durees, fn (float $d): bool => $d >= DECOUPAGE_SEUIL_SECONDES);
$courts = array_diff_key($durees, $longs);
($longs === [] || $courts === []) && exit("Aucune duree lue : releve inchange.\n");
$releve = array_map(fn (float $d): float => round($d, 1), $longs);
$releve[DECOUPAGE_CLE_MOYENNE] = round(array_sum($courts) / count($courts), 2);
ksort($releve, SORT_STRING);
file_put_contents(__DIR__ . '/durees.json', json_encode($releve, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo count($longs) . ' fichiers releves, ' . count($courts) . " a la moyenne.\n";
