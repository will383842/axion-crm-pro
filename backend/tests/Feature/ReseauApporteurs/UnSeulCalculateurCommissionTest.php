<?php

/**
 * V2-19 — garde « un seul calculateur de commission » (ADR V2-18).
 *
 * Le CRM ne calcule AUCUNE commission : le calcul vit chez Axion Partners. Cette garde lit le code
 * (app/, routes/, database/migrations/, config/) SANS commentaires et refuse :
 *   - une fonction, méthode ou classe dont le nom parle de commission ;
 *   - une colonne SQL « commission » ou « montant_commission » ;
 *   - un taux ou barème de commission posé en configuration.
 * Témoin : la même lecture, sur un faux code qui calcule une commission, la voit.
 * Pas de base de données : lecture de fichiers seulement.
 */

/** @return list<string> */
function usc_fichiers(): array
{
    $fichiers = [];
    foreach (['app', 'routes', 'database/migrations', 'config'] as $dossier) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/' . $dossier, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f instanceof SplFileInfo && $f->getExtension() === 'php') {
                $fichiers[] = $f->getPathname();
            }
        }
    }
    sort($fichiers);

    return $fichiers;
}

function usc_sans_commentaires(string $code): string
{
    $propre = '';
    foreach (token_get_all($code) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $propre .= is_array($t) ? $t[1] : $t;
    }

    return $propre;
}

/** @return list<string> motifs trouvés dans le code (hors commentaires) */
function usc_calculs_de_commission(string $code): array
{
    $trouves = [];
    $motifs = [
        'fonction ou classe' => '/\b(function|class|interface|trait|enum)\s+\w*commission\w*/i',
        'appel' => '/\b\w*(calcul|bareme|taux)\w*commission\w*\s*\(/i',
        'colonne SQL' => '/\b(montant_)?commission(_\w+)?\s+(NUMERIC|DECIMAL|INTEGER|BIGINT|MONEY|FLOAT|DOUBLE)\b/i',
        'configuration' => "/['\"]\w*(commission|bareme)\w*['\"]\s*=>/i",
    ];
    foreach ($motifs as $nom => $motif) {
        if (preg_match($motif, $code) === 1) {
            $trouves[] = $nom;
        }
    }

    return $trouves;
}

test('V2-19 le CRM ne calcule aucune commission (un seul calculateur : Axion Partners)', function () {
    $fautes = [];
    foreach (usc_fichiers() as $fichier) {
        $trouves = usc_calculs_de_commission(usc_sans_commentaires((string) file_get_contents($fichier)));
        if ($trouves !== []) {
            $fautes[] = str_replace(dirname(__DIR__, 3) . '/', '', $fichier) . ' : ' . implode(', ', $trouves);
        }
    }

    expect($fautes)->toBe([]);
});

test('V2-19 témoin : la garde voit un faux calculateur de commission', function () {
    $faux = '<?php class CalculateurCommission { public function calculerCommission(int $ventes): int { return $ventes * 10; } }';
    expect(usc_calculs_de_commission(usc_sans_commentaires($faux)))->not->toBe([]);

    $faux_sql = "<?php DB::statement('CREATE TABLE t (montant_commission NUMERIC(10,2))');";
    expect(usc_calculs_de_commission(usc_sans_commentaires($faux_sql)))->toBe(['colonne SQL']);

    $commentaire = "<?php // le barème de commission vit chez Partners\nfunction calculer_prix() {}";
    expect(usc_calculs_de_commission(usc_sans_commentaires($commentaire)))->toBe([]);
});
