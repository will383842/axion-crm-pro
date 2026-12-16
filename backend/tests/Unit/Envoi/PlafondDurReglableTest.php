<?php

use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\PasserelleLocale;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use Tests\Unit\Envoi\DepotMemoire;

require_once __DIR__ . '/DepotMemoire.php';

const WS_DUR = '00000000-0000-4000-8000-000000000001';

function msgDur(string $cle = 'c1'): MessageAEnvoyer
{
    return new MessageAEnvoyer(WS_DUR, 'temoin@example.test', 'from@example.test', 'S', 'C', $cle);
}

function passerelleDur(FauxServeurEnvoi $faux, ?DepotMemoire $depot = null, int $plafond = 5): PasserelleLocale
{
    return new PasserelleLocale($faux, $depot ?? new DepotMemoire, true, $plafond, fn () => new DateTimeImmutable('2026-11-10 15:30:00'), WS_DUR);
}

/** ENV-PLAFOND — le plafond dur réglable vit côté dépôt (valeur posée par le responsable) ; le défaut reste 300. Aucun envoi réel. */
test('défaut inchangé : sans plafond dur posé, 301 reste refusé et la borne vaut 300', function () {
    $faux = new FauxServeurEnvoi;
    expect((new DepotMemoire)->plafondDur(WS_DUR))->toBe(300)->and(PasserelleLocale::PLAFOND_MAX)->toBe(300)
        ->and(fn () => passerelleDur($faux, null, 301)->injecter(msgDur()))->toThrow(EnvoiRefuse::class, 'Plafond')
        ->and($faux->appels)->toBe(0);
});

test('plafond dur posé à 1000 : un plafond de 1000 passe, 1001 reste refusé', function () {
    $depot = new DepotMemoire;
    $depot->plafondDur = 1000;
    expect(passerelleDur(new FauxServeurEnvoi, $depot, 1000)->injecter(msgDur())->accepte)->toBeTrue()
        ->and(fn () => passerelleDur(new FauxServeurEnvoi, $depot, 1001)->injecter(msgDur()))->toThrow(EnvoiRefuse::class, 'Plafond');
});

test('même posé très haut, la passerelle ne dépasse jamais 5000', function () {
    $depot = new DepotMemoire;
    $depot->plafondDur = 99999;
    expect(PasserelleLocale::PLAFOND_ABSOLU)->toBe(5000)
        ->and(fn () => passerelleDur(new FauxServeurEnvoi, $depot, 5001)->injecter(msgDur()))->toThrow(EnvoiRefuse::class, 'Plafond');
});

test('le plafond de l\'espace (R14) resserre toujours : 2 sur plafond dur 5000 = 3e message reporté', function () {
    $depot = new DepotMemoire;
    $depot->plafondDur = 5000;
    $depot->plafondEspace = 2;
    $p = passerelleDur(new FauxServeurEnvoi, $depot, 5000);
    expect($p->injecter(msgDur('a'))->accepte)->toBeTrue()->and($p->injecter(msgDur('b'))->accepte)->toBeTrue()
        ->and($p->injecter(msgDur('c'))->accepte)->toBeFalse();
});

test('la valeur du plafond dur n\'est écrite par aucun code applicatif (posée par le responsable seul)', function () {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../app', FilesystemIterator::SKIP_DOTS));
    $ecrivains = [];
    foreach ($it as $f) {
        if ($f->getExtension() === 'php' && str_contains((string) file_get_contents($f->getPathname()), 'CLE_PLAFOND_DUR')) {
            $ecrivains[] = basename($f->getPathname());
        }
    }
    sort($ecrivains);
    // Lecture seule : la passerelle (définition) et le dépôt (lecture). Aucun poser(), aucun durcir() ne la touche.
    expect($ecrivains)->toBe(['DepotSocleDb.php', 'PasserelleLocale.php']);
    expect((string) file_get_contents(__DIR__ . '/../../../app/Envoi/Depot/DepotSocleDb.php'))->not->toMatch('/INSERT[^;]{0,200}CLE_PLAFOND_DUR/s');
});
