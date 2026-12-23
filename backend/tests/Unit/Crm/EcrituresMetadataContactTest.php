<?php

/**
 * V4-15, suites — GARDE : aucune écriture ne remplace `contacts.metadata` en entier. Relire tout le contenu puis le réécrire efface ce qu'un
 * autre traitement vient d'y poser, dont le refus d'être appelé (`telephone_ecarte_le`) et l'opposition presse (`opposition_presse_le`).
 *
 * Écrire par `App\Crm\Contacts\MetadonneesContact`, ou en SQL par `metadata || …`. Une création (`insert`) n'a rien à écraser.
 */

/**
 * Les écritures de `metadata` qui remplacent tout, dans un fichier qui touche aux contacts.
 *
 * @return list<string> l'expression écrite
 */
function emcRemplacements(string $php): array
{
    $code = '';
    foreach (token_get_all($php) as $t) {
        $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t;
    }
    if (preg_match('/[\'"]contacts[\'"]|\b(?:UPDATE|INTO)\s+(?:public\.)?contacts\b|\bContact::/i', $code) !== 1) {
        return [];
    }
    $trouves = [];
    // PHP : `$maj['metadata'] = …`, `'metadata' => …`, `->metadata = …` ; SQL : `SET metadata = …`.
    preg_match_all('/(?:\[\s*[\'"]metadata[\'"]\s*\]\s*=(?![=>])|[\'"]metadata[\'"]\s*=>|->metadata\s*=(?![=>]))\s*(?<v>[^;]{0,400})/s', $code, $m);
    foreach ($m['v'] as $v) {
        if (preg_match('/^(?:MetadonneesContact::fusion\(|\'\{\}\'|\'array\'|\[\'(?:nullable|sometimes)\'|DB::raw\((?=[^;]*\|\|))/', $v) !== 1) {
            $trouves[] = trim((string) preg_replace('/\s+/', ' ', substr($v, 0, 60)));
        }
    }
    preg_match_all('/\bUPDATE\s+(?:public\.)?contacts\b(?<v>.{0,900}?)(?:\bWHERE\b|$)/is', $code, $m);
    foreach ($m['v'] as $v) {
        if (preg_match('/\bmetadata\s*=/i', $v) === 1 && ! str_contains($v, '||')) {
            $trouves[] = trim((string) preg_replace('/\s+/', ' ', substr($v, 0, 60)));
        }
    }

    return $trouves;
}

test('GARDE : aucune nouvelle écriture ne remplace contacts.metadata en entier', function () {
    // Fichier => [nombre, pourquoi ce n'est pas un remplacement du `metadata` d'un contact existant].
    $admis = [
        'app/Console/Commands/CrmPresseHarmoniser.php' => [1, 'paramètre de `QualificationPresse::completerContact()`, qui fusionne'],
        'app/Console/Commands/CrmPresseReparerMediaIncertain.php' => [2, 'table `companies`'],
        // Filet modifié : pourquoi — MC-04, antérieur à cette garde : `opposee()` lit des lignes fictives, `metadata` nul, jamais écrites en base.
        'app/Crm/Ingest/AppliquerEnrichissement.php' => [2, 'lignes fictives lues par le contrôle d’opposition, aucune écriture'],
        'app/Crm/Ingest/DossierClientIngest.php' => [4, 'table `companies` (3) et création d’un contact (1)'],
        'app/Crm/Presse/QualificationPresse.php' => [1, 'table `companies`'],
        'app/Crm/Rgpd/SiteGdprService.php' => [1, 'table `rgpd_requests`'],
        'app/Crm/Scraping/ScrapedRecordIngestService.php' => [1, 'création d’un contact'],
        'app/Services/Legal/MentionsLegalesScraperService.php' => [1, 'création d’un contact (`insertOrIgnore`)'],
        'app/Services/Waterfall/WaterfallOrchestrator.php' => [1, 'création d’un contact (`insertOrIgnore`)'],
    ];
    $vus = [];
    $lus = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app', FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') {
            continue;
        }
        $lus++;
        $n = emcRemplacements((string) file_get_contents($f->getPathname()));
        if ($n !== []) {
            $vus[substr($f->getPathname(), strlen(dirname(__DIR__, 3)) + 1)] = $n;
        }
    }
    expect($lus)->toBeGreaterThan(500);
    ksort($vus);
    expect(array_map(count(...), $vus))->toBe(array_map(static fn (array $a): int => $a[0], $admis), json_encode($vus, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
});

test('témoin : la garde voit chaque forme de remplacement et laisse passer les fusions', function (string $php, int $attendu) {
    expect(emcRemplacements("<?php DB::table('contacts');\n" . $php))->toHaveCount($attendu);
})->with([
    ["DB::table('contacts')->update(['metadata' => json_encode(\$meta)]);", 1],
    ["\$maj['metadata'] = json_encode(\$meta);", 1],
    ['$contact->metadata = $meta;', 1],
    ["DB::update('UPDATE contacts SET metadata = ?::jsonb WHERE id = ?');", 1],
    ["DB::table('contacts')->update(['metadata' => DB::raw(\$tout)]);", 1],
    ["\$maj['metadata'] = MetadonneesContact::fusion(['a' => 1]);", 0],
    ["DB::update('UPDATE contacts SET metadata = metadata || ?::jsonb WHERE id = ?');", 0],
    ["// \$maj['metadata'] = json_encode(\$meta);", 0],
    ["\$lu = \$contact->metadata === null; \$x = \$ligne['metadata'] ?? '{}';", 0],
]);
