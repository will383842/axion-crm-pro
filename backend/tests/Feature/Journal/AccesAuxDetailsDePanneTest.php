<?php

/**
 * Suite de `JournalSansMessageBrutTest` : les AUTRES façons d'atteindre le texte ou les valeurs d'une panne, dans tout le code. Un usage
 * légitime (rejouer une requête, comparer) se déclare ci-dessous avec sa raison ; `errorInfo[0]` (le SQLSTATE) est toujours permis.
 */
const ADP_USAGES_LEGITIMES = [
    'app/Console/Commands/CrmVolumeMesurer.php' => 1, // rejoue la requête sous EXPLAIN
    'app/Services/Audiences/AudienceBuilderService.php' => 1, // rejoue la requête du segment dans une autre
    'app/Support/Pannes/RapportPanne.php' => 1, // message d'une `ErreurDeLaBase`, fixe par construction
    'app/Support/TotalListe.php' => 1, // clé de cache, hachée
    'bootstrap/app.php' => 1, // compare le refus de la base au paramètre de l'adresse, sans le garder
];

function adpAcces(string $source): int
{
    $source = implode('', array_map(static fn (PhpToken $t): string => $t->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $t->text, PhpToken::tokenize($source)));
    $nombre = preg_match_all('/->\s*(?:__toString|getTraceAsString|toRawSql|ddRawSql|dumpRawSql|getRawBindings|getBindings)\s*\(|\berrorInfo\b(?!\s*\[\s*0\s*\])|getPrevious\(\)\s*\??->\s*getMessage\s*\(/', $source);
    // La cause mise dans une variable, puis son message : `for ($c = $e; …; $c = $c->getPrevious()) { $c->getMessage() }`.
    preg_match_all('/(\$\w+)\s*=[^;=]*?getPrevious\(\)/', $source, $causes);
    foreach (array_unique($causes[1]) as $cause) {
        $nombre += preg_match_all('/' . preg_quote($cause, '/') . '\s*\??->\s*getMessage\s*\(/', $source);
    }
    // L'exception attrapée, écrite en texte.
    preg_match_all('/\bcatch\s*\([^)$]*(\$\w+)\s*\)\s*(\{(?:[^{}]++|(?2))*\})/', $source, $blocs, PREG_SET_ORDER);
    foreach ($blocs as [, $e, $corps]) {
        $v = preg_quote($e, '/') . '\b(?!\s*(?:\??->|::|\[))';
        $nombre += preg_match_all("/(?:\(string\)\s*|\bstrval\(\s*|\.\s*){$v}|\"[^\"]*{$v}[^\"]*\"/", $corps);
    }

    return $nombre;
}

test('garde : aucun nouvel accès au texte ni aux valeurs d une panne', function () {
    $trouves = [];
    foreach (['app', 'bootstrap/app.php', 'config', 'routes'] as $racine) {
        $chemin = dirname(__DIR__, 3) . '/' . $racine;
        $fichiers = is_file($chemin) ? [$chemin] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chemin, FilesystemIterator::SKIP_DOTS));
        foreach ($fichiers as $fichier) {
            $n = str_ends_with((string) $fichier, '.php') ? adpAcces((string) file_get_contents((string) $fichier)) : 0;
            $trouves += $n > 0 ? [substr((string) $fichier, strlen(dirname(__DIR__, 3)) + 1) => $n] : [];
        }
    }
    ksort($trouves);

    expect($trouves)->toBe(ADP_USAGES_LEGITIMES);
});

test('la garde voit chaque accès, et laisse passer les façons sûres', function (string $corps, int $acces) {
    expect(adpAcces("<?php try { f(); } catch (\\Throwable \$e) { {$corps} }"))->toBe($acces);
})->with([
    '__toString' => ['g($e->__toString());', 1],
    'conversion' => ['g((string) $e);', 1],
    'texte' => ['g("Panne {$e}");', 1],
    'collage' => ["g('Panne ' . \$e);", 1],
    'trace' => ['g($e->getTraceAsString());', 1],
    'cause' => ['g($e->getPrevious()?->getMessage());', 1],
    'cause en variable' => ['$c = $e->getPrevious(); g($c->getMessage());', 1],
    'boucle' => ['for ($c = $e; $c !== null; $c = $c->getPrevious()) { g($c->getMessage()); }', 1],
    'détail de la base' => ['g($e->errorInfo[2]);', 1],
    'errorInfo entier' => ['g($e->errorInfo);', 1],
    'valeurs liées' => ['g($e->getBindings());', 1],
    'requête remplie' => ['g($requete->toRawSql());', 1],
    'sûr : SQLSTATE' => ['g($e->errorInfo[0] ?? null);', 0],
    'sûr : classe et code' => ["g('x' . \$e::class . \$e->getCode(), \"{\$e->getCode()}\");", 0],
    'sûr : cause parcourue' => ['for ($c = $e; $c !== null; $c = $c->getPrevious()) { g($c::class); }', 0],
    'sûr : commentaire' => ['/* $e->getTraceAsString() */ g(TracePanne::de($e));', 0],
]);
