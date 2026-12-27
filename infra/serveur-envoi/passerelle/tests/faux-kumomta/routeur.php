<?php

declare(strict_types=1);

// Faux KumoMTA HTTP (tests seulement) : `php -S 127.0.0.1:<port> routeur.php`. Écrit chaque requête reçue
// (une ligne JSON) dans le fichier FAUX_KUMO_JOURNAL ; FAUX_KUMO_MODE : ok | 500 | 400 | lent | echec_partiel |
// refus_delete_ip1 (500 sur la levée de la suspension de ip-1) | levee_sans_effet (200, mais la suspension reste) | illisible (200 qui n'est pas du JSON) | liste:<corps rendu par la liste>.
// Comme KumoMTA : une levée réussie répond 200 avec un texte qui n'est pas du JSON (« removed <id> »).
// Comme KumoMTA : une suspension par tenant (la nouvelle REMPLACE l'ancienne) ; DELETE d'un id inconnu = 404.
$journal = (string) getenv('FAUX_KUMO_JOURNAL');
$mode = (string) getenv('FAUX_KUMO_MODE') ?: 'ok';
$chemin = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$corps = (string) file_get_contents('php://input');
if ($journal !== '') {
    file_put_contents($journal, json_encode([
        'methode' => $_SERVER['REQUEST_METHOD'], 'chemin' => $chemin, 'corps' => json_decode($corps, true) ?? $corps,
    ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
}
header('Content-Type: application/json');
if ($mode === 'lent') {
    sleep(8);
}
if ($mode === '500') {
    http_response_code(500);
    echo '{}';

    return;
}
if ($mode === 'illisible') {
    echo '<html>';

    return;
}
if ($mode === '400') {
    http_response_code(400);
    echo '{}';

    return;
}
if ($mode === 'echec_partiel') {
    echo '{"success_count":0,"fail_count":1}';

    return;
}
if ($chemin === '/api/inject/v1') {
    // Comme KumoMTA : `recipients` est une liste d'objets {email} ; une chaîne nue = 422.
    foreach ((array) (json_decode($corps, true)['recipients'] ?? null) as $r) {
        if (! is_array($r) || ! is_string($r['email'] ?? null)) {
            http_response_code(422);
            echo '{}';

            return;
        }
    }
}
if ($chemin === '/api/admin/suspend/v1') {
    $fichier = $journal.'.susp';
    $susp = is_file($fichier) ? (array) json_decode((string) file_get_contents($fichier), true) : []; // tenant => id
    $d = (array) json_decode($corps, true);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $susp[(string) ($d['tenant'] ?? '')] = $id = 'susp-'.substr((string) strrchr((string) ($d['tenant'] ?? ''), '.'), 1).'-'.bin2hex(random_bytes(4)); // triés par source
        file_put_contents($fichier, json_encode($susp), LOCK_EX);
        echo json_encode(['id' => $id]);

        return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && str_starts_with($mode, 'liste:')) {
        echo substr($mode, 6);

        return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(array_map(static fn (string $t, string $id): array => ['id' => $id, 'tenant' => $t, 'reason' => 'essai', 'duration' => '30d'], array_keys($susp), $susp));

        return;
    }
    $tenant = array_search($d['id'] ?? null, $susp, true);
    if ($tenant === false) {
        http_response_code(404);
        echo 'suspend entry not found';
    } elseif ($mode === 'refus_delete_ip1' && str_contains((string) $tenant, '.ip-1.')) {
        http_response_code(500);
    } else {
        if ($mode !== 'levee_sans_effet') {
            unset($susp[$tenant]);
        }
        file_put_contents($fichier, json_encode($susp), LOCK_EX);
        echo 'removed '.$d['id'];
    }

    return;
}
echo '{}';
