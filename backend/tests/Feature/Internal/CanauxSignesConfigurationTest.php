<?php

/**
 * CANAUX INTERNES SIGNÉS — validation de la fenêtre d'horodatage au démarrage.
 *
 * `CRM_INGEST_MAX_CLOCK_SKEW` absente → 300 ; posée → entier de 1 à 3600, sinon
 * `CanauxSignesServiceProvider::boot()` lève une exception et l'application ne
 * démarre pas.
 */

use App\Providers\CanauxSignesServiceProvider;
use App\Support\FenetreHorodatage;
use App\Support\HmacSignature;
use App\Support\Partners\ConfigurationCanalPartners;
use Tests\TestCase;

uses(TestCase::class);

function demarrerCanauxSignes(): void
{
    (new CanauxSignesServiceProvider(app()))->boot();
}

test('démarrage REFUSÉ pour une fenêtre posée mais invalide', function (mixed $valeur) {
    config(['crm.ingest.max_clock_skew_seconds' => $valeur]);

    expect(fn () => demarrerCanauxSignes())->toThrow(RuntimeException::class, 'CRM_INGEST_MAX_CLOCK_SKEW');
})->with([
    'vide' => [''],
    'non numérique' => ['abc'],
    'zéro' => ['0'],
    'négative' => ['-1'],
    'zéro entier' => [0],
    'négative entière' => [-1],
    'décimale' => ['300.5'],
    'déraisonnable' => ['3601'],
    'nulle' => [null],
]);

test('TÉMOIN : une fenêtre valide démarre et est réécrite en entier', function () {
    config(['crm.ingest.max_clock_skew_seconds' => ' 120 ']);

    demarrerCanauxSignes();

    expect(config('crm.ingest.max_clock_skew_seconds'))->toBe(120);
});

test('TÉMOIN : les bornes 1 et 3600 sont acceptées', function () {
    expect(FenetreHorodatage::valider('1'))->toBe(1)
        ->and(FenetreHorodatage::valider(3600))->toBe(3600);
});

test('variable ABSENTE : la configuration livrée vaut 300, et elle démarre', function () {
    $cle = 'CRM_INGEST_MAX_CLOCK_SKEW';
    $avant = [$_SERVER[$cle] ?? null, $_ENV[$cle] ?? null, getenv($cle)];
    unset($_SERVER[$cle], $_ENV[$cle]);
    putenv($cle);

    try {
        $livree = require config_path('crm.php');

        expect($livree['ingest']['max_clock_skew_seconds'])->toBe(300)
            ->and(FenetreHorodatage::valider($livree['ingest']['max_clock_skew_seconds']))->toBe(300);
    } finally {
        [$serveur, $env, $getenv] = $avant;
        if ($serveur !== null) {
            $_SERVER[$cle] = $serveur;
        }
        if ($env !== null) {
            $_ENV[$cle] = $env;
        }
        if ($getenv !== false) {
            putenv("{$cle}={$getenv}");
        }
    }
});

test('le contrôle de démarrage est bien enregistré parmi les fournisseurs', function () {
    $fournisseurs = require base_path('bootstrap/providers.php');

    expect($fournisseurs)->toContain(CanauxSignesServiceProvider::class);
});

test('une fenêtre nulle ou négative passée au code fait ÉCHOUER la vérification', function () {
    $maintenant = (string) time();

    expect(HmacSignature::timestampWithinWindow($maintenant, 0))->toBeFalse()
        ->and(HmacSignature::timestampWithinWindow($maintenant, -1))->toBeFalse()
        // Témoin : la même valeur passe avec une fenêtre positive.
        ->and(HmacSignature::timestampWithinWindow($maintenant, 300))->toBeTrue();
});

test('horodatage absent ou non entier : hors fenêtre', function () {
    expect(HmacSignature::timestampWithinWindow(null, 300))->toBeFalse()
        ->and(HmacSignature::timestampWithinWindow('', 300))->toBeFalse()
        ->and(HmacSignature::timestampWithinWindow('abc', 300))->toBeFalse()
        ->and(HmacSignature::timestampWithinWindow('12.5', 300))->toBeFalse();
});

/**
 * Exécute le contrôle de démarrage comme hors environnement de test, puis
 * restaure l'environnement réel de l'application.
 */
function demarrerCanauxSignesEn(string $environnement): void
{
    $avant = app()['env'];
    app()['env'] = $environnement;

    try {
        demarrerCanauxSignes();
    } finally {
        app()['env'] = $avant;
    }
}

test('hors test : démarrage REFUSÉ si la mémoire des requêtes n’utilise pas un magasin redis', function (string $magasin) {
    config([
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => $magasin,
    ]);

    expect(fn () => demarrerCanauxSignesEn('production'))
        ->toThrow(RuntimeException::class, 'CRM_INGEST_REPLAY_STORE');
})->with([
    'array' => ['array'],
    'file' => ['file'],
    'vide' => [''],
    'inexistant' => ['magasin-inexistant'],
]);

test('TÉMOIN hors test : le magasin redis démarre', function () {
    config([
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'redis',
        'cache.stores.redis.driver' => 'redis',
    ]);

    demarrerCanauxSignesEn('production');

    expect(config('crm.ingest.max_clock_skew_seconds'))->toBe(300);
});

test('en environnement de test, le magasin array reste permis', function () {
    config([
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'array',
    ]);

    demarrerCanauxSignesEn('testing');

    expect(config('crm.ingest.replay_store'))->toBe('array');
});

test('le message de refus nomme la variable et l’attendu, jamais la valeur saisie', function (Closure $provoquer, string $variable, string $attendu) {
    try {
        $provoquer();
        $message = '';
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toContain($variable)->toContain($attendu)->not->toContain('valeursaisie');
})->with([
    'fenêtre' => [function () {
        FenetreHorodatage::valider('valeursaisie');
    }, 'CRM_INGEST_MAX_CLOCK_SKEW', 'entre 1 et 3600'],
    'magasin' => [function () {
        config(['crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'valeursaisie']);
        demarrerCanauxSignesEn('production');
    }, 'CRM_INGEST_REPLAY_STORE', 'redis'],
    'mode partners' => [function () {
        config(['crm.partners.mode' => 'valeursaisie']);
        ConfigurationCanalPartners::depuisConfig();
    }, 'CRM_PARTNERS_MODE', 'off, essai ou actif'],
]);
