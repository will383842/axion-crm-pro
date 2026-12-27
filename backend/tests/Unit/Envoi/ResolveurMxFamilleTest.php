<?php

/** Famille de messagerie reconnue au NOM du serveur de réception. Noms fictifs devant des suffixes de fournisseurs, aucun DNS. */

use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Chauffe\ResolveurMx;

test('serveurs de réception en *.mx.microsoft : famille Microsoft', function (string $hote) {
    expect(ResolveurMx::famille([$hote]))->toBe(Fournisseur::MICROSOFT);
})->with(['client-example.a-v1.mx.microsoft', 'CLIENT-EXAMPLE.B-V1.MX.Microsoft.', 'mx.microsoft']);

test('ces mots ailleurs dans le nom ne font pas la famille Microsoft', function (string $hote) {
    expect(ResolveurMx::famille([$hote]))->toBe(Fournisseur::AUTRE);
})->with(['mx.microsoft.example.test', 'fauxmx.microsoft', 'mx.fauxmicrosoft', 'mx-microsoft.example.test']);
