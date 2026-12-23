<?php

/**
 * Refait tests/ci/durees.json a partir des junit de la CI (artefacts « pest-part-N »), pour garder deux parts equilibrees.
 *
 * Usage (depuis backend/) :  php tests/ci/relever-durees.php junit-1.xml junit-2.xml
 *
 * Seuls les fichiers de 4 s et plus sont ecrits : les autres sont estimes a la taille par decouper-suite.php.
 */
$durees = [];
foreach (array_slice($argv, 1) as $junit) {
    // Lu en texte : les noms de tests (accents coupes, caracteres de controle) rendent souvent le junit illisible en XML.
    preg_match_all('~ file="(tests/(?:Unit|Feature)/[^":]+Test\.php)::[^"]*"[^>]*? time="([\d.]+)"~', (string) file_get_contents($junit), $cas, PREG_SET_ORDER);
    foreach ($cas as [, $fichier, $temps]) {
        $durees[$fichier] = ($durees[$fichier] ?? 0) + (float) $temps;
    }
}
$durees = array_map(fn (float $d): float => round($d, 1), array_filter($durees, fn (float $d): bool => $d >= 4));
ksort($durees, SORT_STRING);
$durees === [] && exit("Aucune duree lue : releve inchange.\n");
file_put_contents(__DIR__ . '/durees.json', json_encode($durees, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo count($durees) . " fichiers releves.\n";
