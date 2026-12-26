<?php

/**
 * Un VRAI petit serveur HTTP local (127.0.0.1, port libre), lancé par `SiteLocal` : les octets passent par curl et par le tampon.
 * Rend les octets BRUTS écrits dans <dossier>/pages.json : « hôte/chemin » => {morceaux: [base64], fermer: bool} ; inconnu : « * », sinon 404.
 * Note chaque demande dans <dossier>/demandes.log : « n° de connexion <tab> hôte/chemin ».
 */
$dossier = $argv[1];
$ecoute = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $dossier . '/tls.pem']]));
$nom = (string) stream_socket_get_name($ecoute, false);
file_put_contents($dossier . '/port.tmp', substr($nom, (int) strrpos($nom, ':') + 1));
rename($dossier . '/port.tmp', $dossier . '/port');
$clients = $tampons = [];
$n = 0;
while (is_dir($dossier)) {
    $lire = [$ecoute, ...$clients];
    $rien = null;
    if (@stream_select($lire, $rien, $rien, 1) < 1) {
        continue;
    }
    foreach ($lire as $flux) {
        if ($flux === $ecoute) {
            $clients[++$n] = stream_socket_accept($ecoute);
            $tampons[$n] = '';
            // Premier octet 0x16 : le client parle TLS (https).
            if (stream_socket_recvfrom($clients[$n], 1, STREAM_PEEK) === "\x16") {
                stream_socket_enable_crypto($clients[$n], true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            }

            continue;
        }
        $i = array_search($flux, $clients, true);
        $recu = fread($flux, 65536);
        $tampons[$i] .= (string) $recu;
        $fermer = $recu === '' || $recu === false;
        while (! $fermer && ($fin = strpos($tampons[$i], "\r\n\r\n")) !== false) {
            $tete = substr($tampons[$i], 0, $fin);
            $tampons[$i] = substr($tampons[$i], $fin + 4);
            preg_match('/^GET (\S+)/', $tete, $c);
            preg_match('/^Host: ([^\s:]+)/mi', $tete, $h);
            $cible = ($h[1] ?? '') . ($c[1] ?? '');
            file_put_contents($dossier . '/demandes.log', $i . "\t" . $cible . "\n", FILE_APPEND);
            $pages = json_decode((string) file_get_contents($dossier . '/pages.json'), true);
            $page = $pages[$cible] ?? $pages['*']
                ?? ['morceaux' => [base64_encode("HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n")], 'fermer' => false];
            foreach ($page['morceaux'] as $morceau) {
                @fwrite($flux, base64_decode($morceau));
                usleep(2000); // morceaux envoyés séparément : la réponse arrive en plusieurs fois
            }
            $fermer = $page['fermer'];
        }
        if ($fermer) {
            fclose($flux);
            unset($clients[$i], $tampons[$i]);
        }
    }
}
