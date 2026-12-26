<?php

/**
 * ENV-RELEVE-N : relève des boîtes fourre-tout (30 au plus). AUCUN réseau, AUCUNE base : lecteurs en mémoire, données FICTIVES (.invalid).
 * Essai de charge sur le banc : 12 boîtes × 300 messages, relevés par lots, puis REJOUÉS (idempotence : aucun nouveau).
 */

use App\Envoi\Imap\BilanReleve;
use App\Envoi\Imap\BoiteOccupee;
use App\Envoi\Imap\BoitesFourreTout;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\ReleveFourreTout;
use App\Envoi\Imap\ReleveFourreToutCommande;
use App\Envoi\Imap\ReleveImap;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

function configDouze(): array
{
    $c = [];
    for ($i = 1; $i <= 12; $i++) {
        $c[sprintf('d%02d.exemple.invalid', $i)] = (string) Str::uuid();
    }

    return $c;
}

function msgFt(int $uid): MessageBrut
{
    return new MessageBrut(
        $uid,
        "m{$uid}@zz.example.invalid",
        null,
        [],
        'x@zz.example.invalid',
        new DateTimeImmutable('2026-12-02 10:00:00'),
        'Re',
        'Merci.',
        [],
        null,
        null,
        null,
    );
}

/** @return array<string, string> */
function configDeBoites(int $n): array
{
    $c = [];
    for ($i = 1; $i <= $n; $i++) {
        $c[sprintf('d%02d.exemple.invalid', $i)] = (string) Str::uuid();
    }

    return $c;
}

test('treize_et_trente_boites_retenues', function () {
    foreach ([13, 30] as $n) {
        $b = BoitesFourreTout::depuis(configDeBoites($n));

        expect($b->boites)->toHaveCount($n)->and($b->ecartees)->toBe(0);
    }
});

test('trente_et_unieme_ecartee_et_comptee', function () {
    $c = configDeBoites(31);
    $b = BoitesFourreTout::depuis($c);

    expect($b->boites)->toHaveCount(30)->and($b->ecartees)->toBe(1)
        ->and($b->boites)->not->toHaveKey('d31.exemple.invalid');
});

test('une entrée invalide est écartée et comptée, les autres restent', function () {
    $u = (string) Str::uuid();
    $b = BoitesFourreTout::depuis([
        'ok.exemple.invalid' => $u,
        'pas un domaine' => (string) Str::uuid(),
        'sans-uuid.exemple.invalid' => 'abc',
        'copie.exemple.invalid' => $u, // même boîte pour deux domaines
        'OK.exemple.invalid' => (string) Str::uuid(), // même domaine en majuscules
    ]);

    expect(array_keys($b->boites))->toBe(['ok.exemple.invalid'])->and($b->ecartees)->toBe(4);
});

test('la configuration est lue de config(), donc de l\'environnement', function () {
    config(['envoi.fourre_tout.boites' => configDouze()]);

    expect(BoitesFourreTout::depuisConfig()->boites)->toHaveCount(12);
});

test('essai de charge : 12 boîtes × 300 messages, puis rejeu idempotent', function () {
    $boites = BoitesFourreTout::depuis(configDouze());
    $lecteur = new LecteurBoiteMemoire;
    $curseurs = [];
    foreach ($boites->boites as $id) {
        for ($u = 1; $u <= 300; $u++) {
            $lecteur->deposer($id, msgFt($u));
        }
    }
    // Relève de test : lot, curseur persistant par boîte (comme `envoi_curseurs_imap`), rien d'autre.
    $relever = function (string $ws, string $boite) use ($lecteur, &$curseurs): BilanReleve {
        $bilan = new BilanReleve;
        $lot = $lecteur->lire($boite, $curseurs[$boite] ?? 0, null, ReleveImap::LIMITE_LOT);
        $bilan->lus = $bilan->nouveaux = count($lot->messages);
        $curseurs[$boite] = $lot->dernierUid;

        return $bilan;
    };
    $service = new ReleveFourreTout($relever);

    $debut = microtime(true);
    $p1 = $service->relever('ws', $boites);
    $p2 = $service->relever('ws', $boites);
    $p3 = $service->relever('ws', $boites);
    $duree = microtime(true) - $debut;

    expect($p1['relevees'])->toBe(12)->and($p1['nouveaux'])->toBe(12 * 200)
        ->and($p2['nouveaux'])->toBe(12 * 100)
        ->and($p3['nouveaux'])->toBe(0)->and($p3['echecs'])->toBe(0)
        ->and(array_sum($curseurs))->toBe(12 * 300)
        ->and($duree)->toBeLessThan(5.0);
});

test('une boîte en panne ou occupée n\'arrête pas les onze autres', function () {
    $boites = BoitesFourreTout::depuis(configDouze());
    $ids = array_values($boites->boites);
    $relever = function (string $ws, string $boite) use ($ids): BilanReleve {
        if ($boite === $ids[0]) {
            throw new RuntimeException('Connexion impossible à imap.exemple.invalid.');
        }
        if ($boite === $ids[1]) {
            throw new BoiteOccupee;
        }

        return new BilanReleve;
    };
    $b = (new ReleveFourreTout($relever))->relever('ws', $boites);

    expect($b['relevees'])->toBe(10)->and($b['echecs'])->toBe(1)->and($b['occupees'])->toBe(1)
        ->and(json_encode($b))->not->toContain('imap.exemple');
});

test('la borne de temps reporte les boîtes restantes au passage suivant', function () {
    $boites = BoitesFourreTout::depuis(configDouze());
    $n = 0;
    $b = (new ReleveFourreTout(fn () => new BilanReleve))->relever('ws', $boites, function () use (&$n): bool {
        return ++$n > 5;
    });

    expect($b['relevees'])->toBe(5)->and($b['hors_borne'])->toBe(7);
});

test('la commande reste inerte tant que les drapeaux sont éteints (aucune connexion)', function () {
    config(['envoi.reel_actif' => false, 'envoi.releve_actif' => true, 'envoi.fourre_tout.boites' => configDouze(), 'envoi.fourre_tout.espace' => 'ws']);

    expect(Artisan::call(ReleveFourreToutCommande::SIGNATURE))->toBe(0)
        ->and(Artisan::output())->toContain('inerte');
});

test('la commande refuse sans espace configuré', function () {
    config(['envoi.reel_actif' => true, 'envoi.releve_actif' => true, 'envoi.fourre_tout.espace' => '']);

    expect(Artisan::call(ReleveFourreToutCommande::SIGNATURE))->toBe(1);
});
