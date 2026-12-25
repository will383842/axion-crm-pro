<?php

/**
 * Faux serveur HTTPS local (127.0.0.1 seulement) qui EXIGE un certificat client signé par l'AC donnée.
 * Usage : php faux_https_mutuel.php <pem certificat + clé du serveur> <pem AC>. Port sur la 1re ligne de stdout, puis une ligne par requête servie.
 * « /redirige » répond 302 vers « /cible » ; tout le reste répond 200 avec le nom du certificat client reçu.
 */
[, $pem, $ac] = $argv;
$ctx = stream_context_create(['ssl' => ['local_cert' => $pem, 'cafile' => $ac, 'verify_peer' => true, 'verify_peer_name' => false, 'capture_peer_cert' => true]]);
$srv = stream_socket_server('tcp://127.0.0.1:0', $n, $e, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
$nom = (string) stream_socket_get_name($srv, false);
fwrite(STDOUT, substr($nom, (int) strrpos($nom, ':') + 1) . "\n");
fflush(STDOUT);
$fin = time() + 30;
while (time() < $fin) {
    $c = @stream_socket_accept($srv, 5);
    if ($c === false) {
        continue;
    }
    stream_set_timeout($c, 3);
    if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($c);

        continue;
    }
    $chemin = explode(' ', (string) fgets($c))[1] ?? '';
    while (! in_array(fgets($c), ["\r\n", false], true)) {
    }
    $cert = stream_context_get_params($c)['options']['ssl']['peer_certificate'] ?? null;
    $cn = $cert === null ? 'aucun' : (openssl_x509_parse($cert)['subject']['CN'] ?? '?');
    $tete = $chemin === '/redirige' ? "HTTP/1.1 302 Found\r\nLocation: /cible" : 'HTTP/1.1 200 OK';
    fwrite($c, "{$tete}\r\nContent-Length: " . strlen($cn) . "\r\nConnection: close\r\n\r\n{$cn}");
    fclose($c);
    fwrite(STDOUT, $chemin . "\n");
    fflush(STDOUT);
}
