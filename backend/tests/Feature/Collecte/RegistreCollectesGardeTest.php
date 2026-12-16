<?php

use App\Crm\Collecte\RegistreCollectes;
use Tests\TestCase;

/*
 * V1-22 — TEST DE GARDE : toute commande de collecte est au registre.
 * Une commande qui lit un site ou une source tierce (lecteur commun, garde anti-SSRF, entonnoir d'ingestion, client HTTP)
 * doit être dans RegistreCollectes::SYSTEMES, ou dans HORS_COLLECTE avec sa raison. Sans base de données.
 */
uses(TestCase::class);

/** @return array<string, string> signature => fichier */
function gardeCommandes(): array
{
    $trouvees = [];
    foreach (glob(app_path('Console/Commands/*.php')) ?: [] as $fichier) {
        $src = (string) file_get_contents($fichier);
        if (preg_match_all("/(?:\\\$signature\\s*=|const\\s+SIGNATURE[A-Z_]*\\s*=)\\s*'([a-z][a-z0-9:-]*)/", $src, $m)) {
            foreach ($m[1] as $signature) {
                $trouvees[$signature] = basename($fichier);
            }
        }
    }

    return $trouvees;
}

test('toute commande qui touche une source tierce est au registre ou écartée avec sa raison', function () {
    $marqueurs = '/LecteurHonnete|LecturePageAccueil|ScrapedRecordIngestService|SsrfGuard|Http::/';
    $oublis = [];
    foreach (gardeCommandes() as $signature => $fichier) {
        $src = (string) file_get_contents(app_path('Console/Commands/' . $fichier));
        if (preg_match($marqueurs, $src) !== 1) {
            continue;
        }
        if (RegistreCollectes::systemeDeLaCommande($signature) === null && ! isset(RegistreCollectes::HORS_COLLECTE[$signature])) {
            $oublis[] = $signature;
        }
    }
    expect($oublis)->toBe([], 'commande(s) de collecte absente(s) de RegistreCollectes : ' . implode(', ', $oublis));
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
