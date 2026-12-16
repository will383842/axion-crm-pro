<?php

use App\Crm\Collecte\RegistreCollectes;
use Tests\TestCase;

/*
 * V1-22 — TEST DE GARDE : on part de TOUTES les signatures de commandes de `app/`. Chacune est soit dans
 * RegistreCollectes::SYSTEMES, soit dans la liste explicite RegistreCollectes::HORS_COLLECTE (avec sa raison).
 * Une commande nouvelle dans aucune des deux fait échouer ce test. Sans base de données.
 */
uses(TestCase::class);

/** @return array<string, string> signature => fichier (TOUTES les commandes de l'application) */
function gardeCommandes(): array
{
    $trouvees = [];
    $parcours = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($parcours as $fichier) {
        if (! str_ends_with((string) $fichier, '.php')) {
            continue;
        }
        $src = (string) file_get_contents((string) $fichier);
        if (preg_match_all("/(?:\\\$signature\\s*=|const\\s+SIGNATURE[A-Z_]*\\s*=)\\s*'([a-z][a-z0-9:-]*)/", $src, $m)) {
            foreach ($m[1] as $signature) {
                $trouvees[$signature] = basename((string) $fichier);
            }
        }
    }

    return $trouvees;
}

test('toute commande est au registre OU dans la liste explicite hors collecte, sinon le test échoue', function () {
    $oublis = [];
    foreach (array_keys(gardeCommandes()) as $signature) {
        if (RegistreCollectes::systemeDeLaCommande($signature) === null && ! isset(RegistreCollectes::HORS_COLLECTE[$signature])) {
            $oublis[] = $signature;
        }
    }
    expect(count(gardeCommandes()))->toBeGreaterThan(100); // la recherche voit bien toutes les commandes
    expect($oublis)->toBe([], 'commande(s) ni au registre ni hors collecte : ' . implode(', ', $oublis));
});

test('toute commande du registre existe réellement', function () {
    $connues = array_keys(gardeCommandes());
    foreach ([...RegistreCollectes::commandes(), ...array_keys(RegistreCollectes::HORS_COLLECTE)] as $commande) {
        expect($connues)->toContain($commande);
    }
});

test('une commande ne peut pas être à la fois collecte et hors collecte, et chaque exception a une raison', function () {
    foreach (RegistreCollectes::HORS_COLLECTE as $commande => $raison) {
        expect(RegistreCollectes::systemeDeLaCommande($commande))->toBeNull()->and(trim($raison))->not->toBe('');
    }
});

test('le registre ne remplace pas scraping_sources', function () {
    $src = (string) file_get_contents(app_path('Crm/Collecte/RegistreCollectes.php'));
    $code = preg_replace('#/\*.*?\*/#s', '', $src);
    expect($code)->not->toContain('scraping_sources');
    expect((string) file_get_contents(app_path('Crm/Doublons/FusionFiches.php')))->toContain("DB::table('scraping_sources')");
});
