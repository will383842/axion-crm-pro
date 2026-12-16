<?php

use App\Crm\Collecte\RegistreCollectes;

/*
 * V1-22 — registre fermé des systèmes de collecte et état de l'exécuteur. Aucune base : lecteur factice.
 */

test('chaque clé a la forme acceptée par le CHECK de collecte_passages.systeme', function () {
    foreach (RegistreCollectes::cles() as $cle) {
        expect($cle)->toMatch('/^[a-z][a-z0-9_]{1,49}$/');
    }
    expect(RegistreCollectes::cles())->not->toBeEmpty();
});

test('registre fermé : clé inconnue refusée', function () {
    expect(RegistreCollectes::existe('presse'))->toBeTrue()->and(RegistreCollectes::existe('inconnu'))->toBeFalse();
    expect(fn () => RegistreCollectes::exiger('inconnu'))->toThrow(InvalidArgumentException::class);
    expect(fn () => (new RegistreCollectes)->etat('inconnu'))->toThrow(InvalidArgumentException::class);
});

test('une commande n appartient qu à un seul système', function () {
    $toutes = RegistreCollectes::commandes();
    expect($toutes)->toBe(array_values(array_unique($toutes)));
    expect(RegistreCollectes::systemeDeLaCommande('crm:presse:importer'))->toBe('presse')->and(RegistreCollectes::systemeDeLaCommande('x:y'))->toBeNull();
});

test('état : en marche, arrêté après silence, arrêté sans contact', function () {
    $maintenant = new DateTimeImmutable('2026-12-01T10:00:00+00:00');
    $lecteur = fn (string $s): ?array => match ($s) {
        'presse' => ['contact' => '2026-12-01T09:55:00+00:00', 'version' => '1.2.3'],
        'federations' => ['contact' => '2026-12-01T09:00:00+00:00', 'version' => null],
        'fichiers' => ['contact' => '2026-12-01T10:30:00+00:00', 'version' => null], // futur : douteux
        default => null,
    };
    $r = new RegistreCollectes($lecteur);

    $presse = $r->etat('presse', $maintenant);
    expect($presse['etat'])->toBe('en_marche')->and($presse['version'])->toBe('1.2.3')->and($presse['dernier_contact'])->toBe('2026-12-01T09:55:00+00:00');
    expect($r->etat('federations', $maintenant)['etat'])->toBe('arrete');
    expect($r->etat('fichiers', $maintenant)['etat'])->toBe('arrete');
    $jamais = $r->etat('sites_entreprises', $maintenant);
    expect($jamais['etat'])->toBe('arrete')->and($jamais['dernier_contact'])->toBeNull()->and($jamais['version'])->toBeNull();
    expect($r->etats($maintenant))->toHaveCount(count(RegistreCollectes::cles()));
});

test('noterContact puis état par le cache (version nettoyée)', function () {
    $maintenant = new DateTimeImmutable('2026-12-01T10:00:00+00:00');
    RegistreCollectes::noterContact('presse', 'v1.0 <script>', $maintenant);
    $e = (new RegistreCollectes)->etat('presse', $maintenant->modify('+60 seconds'));
    expect($e['etat'])->toBe('en_marche')->and($e['version'])->toBe('v1.0script');
    expect((new RegistreCollectes)->etat('presse', $maintenant->modify('+2 hours'))['etat'])->toBe('arrete');
});
