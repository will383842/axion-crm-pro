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

test('le plafond GLOBAL n\'est jamais borné par le réglage d\'un espace : seule sa borne propre compte', function () {
    $maintenant = fn () => new DateTimeImmutable('2026-11-10 15:30:00');
    // Borne globale propre relevée à 1000 : un global de 1000 passe même pour un espace resté au défaut (dur 300).
    $p = new PasserelleLocale(new FauxServeurEnvoi, new DepotMemoire, true, 5, $maintenant, WS_DUR, 1000, null, null, null, null, 1000);
    expect($p->injecter(msgDur())->accepte)->toBeTrue();
    // Un espace à dur 5000 ne relève PAS la borne du global : borne globale 300 => un global de 301 reste refusé.
    $depot = new DepotMemoire;
    $depot->plafondDur = 5000;
    $p2 = new PasserelleLocale(new FauxServeurEnvoi, $depot, true, 5, $maintenant, WS_DUR, 301);
    expect(fn () => $p2->injecter(msgDur()))->toThrow(EnvoiRefuse::class, 'Plafond');
    // Même une borne globale démesurée est ramenée à 5000.
    $p3 = new PasserelleLocale(new FauxServeurEnvoi, new DepotMemoire, true, 5, $maintenant, WS_DUR, 5001, null, null, null, null, 99999);
    expect(fn () => $p3->injecter(msgDur()))->toThrow(EnvoiRefuse::class, 'Plafond');
});

test('une injection qui atteint la butée ne plante pas (le dur est bien capturé par la closure sous verrou)', function () {
    $depot = new DepotMemoire;
    $depot->plafondDur = 2;
    $depot->plafondEspace = 2;
    $p = passerelleDur(new FauxServeurEnvoi, $depot, 2);
    expect($p->injecter(msgDur('a'))->accepte)->toBeTrue()->and($p->injecter(msgDur('b'))->accepte)->toBeTrue()
        ->and($p->injecter(msgDur('c'))->accepte)->toBeFalse();
});

test('le nom de la clé n\'est écrit en dur nulle part ailleurs que dans sa constante (aucun contournement par littéral)', function () {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../app', FilesystemIterator::SKIP_DOTS));
    $litteraux = [];
    foreach ($it as $f) {
        if ($f->getExtension() === 'php' && str_contains((string) file_get_contents($f->getPathname()), 'plafond.dur_max')) {
            $litteraux[] = basename($f->getPathname());
        }
    }
    sort($litteraux);
    expect($litteraux)->toBe(['DepotSocle.php', 'PasserelleLocale.php']); // DepotSocle : commentaire seul
});

test('un plafond dur posé PLUS BAS que le plafond du jour resserre (borné), il ne bloque pas toute injection', function () {
    $depot = new DepotMemoire;
    $depot->plafondDur = 2;
    // Plafond du jour 200 (sous la borne par défaut 300), dur 2 : min(200, 2) = 2 => 2 messages acceptés, le 3e reporté.
    $faux = new FauxServeurEnvoi;
    $p = passerelleDur($faux, $depot, 200);
    expect($p->injecter(msgDur('a'))->accepte)->toBeTrue()->and($p->injecter(msgDur('b'))->accepte)->toBeTrue()
        ->and($p->injecter(msgDur('c'))->accepte)->toBeFalse()
        ->and($faux->appels)->toBe(2);
    // Les bornes restent : négatif refusé, au-delà de la borne (300 par défaut, ou le dur s'il est plus haut) refusé.
    expect(fn () => passerelleDur(new FauxServeurEnvoi, $depot, -1)->injecter(msgDur()))->toThrow(EnvoiRefuse::class, 'Plafond')
        ->and(fn () => passerelleDur(new FauxServeurEnvoi, $depot, 301)->injecter(msgDur()))->toThrow(EnvoiRefuse::class, 'Plafond');
});
