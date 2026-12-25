<?php

/**
 * Faux résolveur DNS en UDP sur la boucle locale (port libre, écrit sur la sortie). Aucun nom n'est résolu : le PREMIER libellé
 * dicte la réponse. Arguments : `positif=<IP>` et `negatif=<IP>` changent la réponse des points de test des listes.
 */
$options = [];
parse_str(implode('&', array_slice($argv, 1)), $options);
$s = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
if ($s === false) {
    exit(1);
}
echo substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1), "\n";

$a = static fn (string $ip): string => "\xC0\x0C" . pack('nnNn', 1, 1, 60, 4) . inet_pton($ip);
while (true) {
    $q = stream_socket_recvfrom($s, 1500, 0, $client);
    if (! is_string($q) || strlen($q) < 17) {
        continue;
    }
    $question = substr($q, 12);
    $libelles = [];
    for ($p = 0; ($n = ord($question[$p])) > 0; $p += $n + 1) {
        $libelles[] = substr($question, $p + 1, $n);
    }
    $nom = implode('.', $libelles);
    $rep = static fn (int $drapeaux, string $rr = '', ?string $id = null, ?string $quest = null): string => ($id ?? substr($q, 0, 2)) . pack('nnnnn', $drapeaux, 1, $rr === '' ? 0 : 1, 0, 0) . ($quest ?? $question) . $rr;
    $sortie = match (true) {
        str_starts_with($nom, '2.0.0.127.') => $rep(0x8180, $a($options['positif'] ?? '127.0.0.2')),
        str_starts_with($nom, 'dbltest.com.') => $rep(0x8180, $a($options['positif'] ?? '127.0.1.2')),
        isset($options['negatif']) && preg_match('/^(1\.0\.0\.127|invalid)\./', $nom) === 1 => $rep(0x8180, $a($options['negatif'])),
        $libelles[0] === 'liste' => $rep(0x8180, $a('127.0.1.2')),
        $libelles[0] === 'servfail' => $rep(0x8182),
        $libelles[0] === 'refuse' => $rep(0x8185),
        $libelles[0] === 'vide' => $rep(0x8180),
        $libelles[0] === 'tronque' => $rep(0x8383),
        $libelles[0] === 'illisible' => substr($q, 0, 2) . "\x81",
        $libelles[0] === 'autre-id' => $rep(0x8183, '', chr(ord($q[0]) ^ 0xFF) . $q[1]),
        $libelles[0] === 'autre-question' => $rep(0x8183, '', null, "\x05autre\x00" . pack('nn', 1, 1)),
        $libelles[0] === 'autre-classe' => $rep(0x8183, '', null, substr($question, 0, -2) . pack('n', 3)),
        $libelles[0] === 'autre-opcode' => $rep(0x9183),
        $libelles[0] === 'contredit' => $rep(0x8183, $a('127.0.1.2')),
        $libelles[0] === 'alias' => $rep(0x8183, "\xC0\x0C" . pack('nnNn', 5, 1, 60, 2) . "\xC0\x0C"),
        $libelles[0] === 'muet' => null,
        default => $rep(0x8183), // NXDOMAIN
    };
    if ($sortie !== null) {
        stream_socket_sendto($s, $sortie, 0, $client);
    }
}
