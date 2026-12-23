<?php

declare(strict_types=1);

// Lève la pause anti-abus d'UN espace. À lancer à la main SUR LE SERVEUR D'ENVOI : aucune route ne le fait.
require __DIR__.'/../vendor/autoload.php';

$ws = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || ! Passerelle\Signature::estUuid($ws)) {
    fwrite(STDERR, "usage : php lever-pause-abus.php <uuid-espace>\n");
    exit(1);
}
$base = getenv('PASSERELLE_BASE') ?: '/var/lib/passerelle/passerelle.sqlite';
echo (new Passerelle\Stockage($base, static fn (): int => time()))->leverPauseAbus($ws)." pause(s) levée(s)\n";
