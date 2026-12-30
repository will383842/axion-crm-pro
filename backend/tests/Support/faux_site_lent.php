<?php

/**
 * Serveur HTTP local LENT et simultané, lancé par `SiteLent` : chaque réponse part après le délai de <dossier>/reglage.json, sans bloquer
 * les autres. Note dans <dossier>/demandes.log « + hôte » à la demande et « - hôte » à la réponse : le test en tire les simultanéités.
 */
$dossier = $argv[1];
$ecoute = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 512]]));
$nom = (string) stream_socket_get_name($ecoute, false);
file_put_contents($dossier . '/port.tmp', substr($nom, (int) strrpos($nom, ':') + 1));
rename($dossier . '/port.tmp', $dossier . '/port');
$clients = $tampons = $attentes = [];
$n = 0;
while (is_dir($dossier)) {
    $lire = [$ecoute, ...$clients];
    $rien = null;
    if (@stream_select($lire, $rien, $rien, 0, 5000) > 0) {
        foreach ($lire as $flux) {
            if ($flux === $ecoute) {
                $clients[++$n] = stream_socket_accept($ecoute);
                $tampons[$n] = '';

                continue;
            }
            $i = array_search($flux, $clients, true);
            $recu = fread($flux, 65536);
            if ($recu === '' || $recu === false) {
                // Le lecteur a renoncé (délai dépassé) : la demande n'est plus en cours.
                if (isset($attentes[$i])) {
                    file_put_contents($dossier . '/demandes.log', '- ' . $attentes[$i]['hote'] . "\n", FILE_APPEND);
                }
                fclose($flux);
                unset($clients[$i], $tampons[$i], $attentes[$i]);

                continue;
            }
            $tampons[$i] .= $recu;
            if (strpos($tampons[$i], "\r\n\r\n") === false) {
                continue;
            }
            preg_match('/^GET (\S+)/', $tampons[$i], $c);
            preg_match('/^Host: ([^\s:]+)/mi', $tampons[$i], $h);
            $tampons[$i] = '';
            $reglage = json_decode((string) file_get_contents($dossier . '/reglage.json'), true);
            $hote = $h[1] ?? '';
            $robots = ($c[1] ?? '') === '/robots.txt';
            $delai = (int) ($reglage['delais'][$hote] ?? $reglage['delai']);
            if ($reglage['seuil'] > 0 && count($attentes) >= $reglage['seuil']) {
                $delai = 60_000;
            }
            $corps = $robots ? '' : '<html><body><h1>ZZ</h1>' . str_repeat('<p>texte</p>', intdiv((int) $reglage['taille'], 12)) . '</body></html>';
            $attentes[$i] = ['hote' => $hote, 'quand' => microtime(true) + $delai / 1000,
                'reponse' => 'HTTP/1.1 ' . ($robots ? '404 Not Found' : '200 OK') . "\r\nContent-Type: text/html\r\nConnection: close\r\nContent-Length: " . strlen($corps) . "\r\n\r\n" . $corps];
            file_put_contents($dossier . '/demandes.log', '+ ' . $hote . "\n", FILE_APPEND);
        }
    }
    foreach ($attentes as $i => $a) {
        if (microtime(true) >= $a['quand']) {
            file_put_contents($dossier . '/demandes.log', '- ' . $a['hote'] . "\n", FILE_APPEND);
            stream_set_blocking($clients[$i], true);
            @fwrite($clients[$i], $a['reponse']);
            fclose($clients[$i]);
            unset($clients[$i], $tampons[$i], $attentes[$i]);
        }
    }
}
