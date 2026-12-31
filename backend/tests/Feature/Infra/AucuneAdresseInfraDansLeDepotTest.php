<?php

/*
 * GARDE — le dépôt est PUBLIC : aucune adresse IP publique ni nom d'hôte
 * d'infrastructure n'y est écrit en clair. Les adresses vivent dans le `.env`
 * du serveur ou dans les secrets de l'atelier.
 *
 * Sont admises : les plages privées, réservées et de documentation, et la liste
 * EXPLICITE ci-dessous (services publics de tiers, adresses d'essai). Ajouter
 * une ligne à cette liste est une décision, à justifier en relecture. Une
 * adresse d'un serveur du projet n'y a jamais sa place.
 */

/** Réseaux non publics ou réservés à la documentation. */
const E7_RESEAUX_ADMIS = [
    '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
    '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16',
    '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3',
    '::/32', '64:ff9b::/32', '64:ff9c::/32', '100::/64', '2001::/23',
    '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8',
];

/** Adresses publiques de TIERS, admises une par une. */
const E7_ADRESSES_ADMISES = [
    // Résolveurs DNS publics
    '1.0.0.1', '1.1.1.1', '8.8.4.4', '8.8.8.8', '9.9.9.9', '149.112.112.112',
    '94.140.14.14', '208.67.220.220', '208.67.222.222',
    '2001:4860:4860::8888', '2606:4700:4700::1111',
    // Plages publiées par Cloudflare (mandataires de confiance, garde SSRF)
    '103.21.244.0', '103.22.200.0', '103.31.4.0', '104.16.0.0', '104.24.0.0',
    '108.162.192.0', '131.0.72.0', '141.101.64.0', '162.158.0.0', '172.64.0.0',
    '173.245.48.0', '188.114.96.0', '190.93.240.0', '197.234.240.0', '198.41.128.0',
    '2400:cb00::', '2405:8100::', '2405:b500::', '2606:4700::', '2803:f800::',
    '2a06:98c0::', '2c0f:f248::',
    // Adresses d'essai (domaine d'exemple, bornes de plages, valeurs factices)
    '1.1.1.9', '1.2.3.4', '32.0.2.10', '64.0.0.0', '128.0.0.0', '129.0.0.0',
    '172.32.0.1', '93.184.215.14', '93.184.216.34', '93.184.216.35',
    '93.184.216.36', '93.184.216.37', '93.184.216.99',
    '2001:4860::1', '2606:2800:220:1::1', '2606:2800:220:1:248:1893:25c8:1946',
    '2606:4700::1', '2606:4700::1111', '2a00:64:ff9b::1',
    // Interrogations de listes noires (octets à l'envers : témoins et documentation)
    '1.0.0.127', '2.0.0.127', '4.3.2.1', '5.113.0.203',
];

/** Noms d'hôte qui désignent une machine ou un compte précis chez un hébergeur. */
const E7_MOTIFS_HOTE = [
    'compte de stockage distant' => '/\bu\d{6}(-sub\d+)?\b/i',
    'hôte de sauvegarde' => '/[a-z0-9-]+\.your-storagebox\.de\b/i',
    'nom d’un serveur loué' => '/[a-z0-9-]+\.your-server\.de\b/i',
    'compartiment de stockage objet' => '/[a-z0-9-]+\.(fsn1|nbg1|hel1)\.your-objectstorage\.com\b/i',
];

function e7DansReseau(string $adresse, string $reseau): bool
{
    [$base, $bits] = explode('/', $reseau);
    $a = (string) inet_pton($adresse);
    $b = (string) inet_pton($base);
    if (strlen($a) !== strlen($b)) {
        return false;
    }
    $octets = intdiv((int) $bits, 8);
    $reste = (int) $bits % 8;
    if (substr($a, 0, $octets) !== substr($b, 0, $octets)) {
        return false;
    }

    return $reste === 0 || (ord($a[$octets]) >> (8 - $reste)) === (ord($b[$octets]) >> (8 - $reste));
}

function e7AdresseAdmise(string $adresse): bool
{
    $binaire = inet_pton($adresse);
    foreach (E7_ADRESSES_ADMISES as $admise) {
        if (inet_pton($admise) === $binaire) {
            return true;
        }
    }
    foreach (E7_RESEAUX_ADMIS as $reseau) {
        if (e7DansReseau($adresse, $reseau)) {
            return true;
        }
    }

    return false;
}

/**
 * Ce qu'un texte contient d'interdit. Rend des couples [ligne, nature] : JAMAIS
 * la valeur, pour qu'un journal public ne la republie pas.
 *
 * @return list<array{int, string}>
 */
function e7Interdits(string $texte): array
{
    $trouves = [];
    foreach (explode("\n", $texte) as $indice => $ligne) {
        // `Chrome/131.0.0.0` est un numéro de version, pas une adresse.
        $ligne = (string) preg_replace('#\b(Chrome|Chromium|CriOS|Edg|OPR|Firefox)/\d+(\.\d+){3}#', '', $ligne);

        preg_match_all('/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w]|\.\d)/', $ligne, $v4);
        preg_match_all('/(?<![\w:.])(?:[0-9a-f]{1,4}:){2,7}:?(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?(?![\w:])/i', $ligne, $v6);
        foreach (array_merge($v4[0], $v6[0]) as $candidat) {
            if (filter_var($candidat, FILTER_VALIDATE_IP) !== false && ! e7AdresseAdmise($candidat)) {
                $trouves[] = [$indice + 1, 'adresse IP publique'];
            }
        }
        foreach (E7_MOTIFS_HOTE as $nature => $motif) {
            if (preg_match($motif, $ligne) === 1) {
                $trouves[] = [$indice + 1, $nature];
            }
        }
    }

    return $trouves;
}

test('E7 — témoin : la garde sait rougir (valeurs fabriquées à la volée)', function () {
    // Assemblées ici pour que ce fichier ne porte lui-même aucune valeur interdite.
    $ip = implode('.', ['45', '12', '34', '56']);
    $ip6 = implode(':', ['2a01', '4f8', '1', '2']) . '::1';
    $compte = 'u' . '123456';

    expect(e7Interdits("ssh root@{$ip}"))->toHaveCount(1)
        ->and(e7Interdits("adresse {$ip6} du serveur"))->toHaveCount(1)
        ->and(e7Interdits("SB_USER={$compte}"))->toHaveCount(1)
        ->and(e7Interdits('SB_HOST=sauvegarde.your-storagebox' . '.de'))->toHaveCount(1)
        ->and(e7Interdits('hote.clients.your-server' . '.de'))->not->toBeEmpty();
});

test('E7 — témoin : la garde laisse passer le privé, la documentation et les versions', function () {
    $texte = implode("\n", [
        '127.0.0.1 10.0.0.5 192.168.1.1 203.0.113.7 2001:db8::1 ::1',
        'Mozilla/5.0 Chrome/131.0.0.0 Safari/537.36',
        'ssh "$SB_USER@$SB_HOST" 8.8.8.8 à 03:00:00',
    ]);

    expect(e7Interdits($texte))->toBe([]);
});

test('E7 — aucune adresse IP publique ni nom d’hôte d’infrastructure dans le dépôt', function () {
    $racine = dirname(__DIR__, 4);
    $sortie = [];
    $code = 0;
    exec(
        'git -c safe.directory=' . escapeshellarg($racine) . ' -C ' . escapeshellarg($racine)
        . ' ls-files --cached --others --exclude-standard 2>&1',
        $sortie,
        $code,
    );
    expect($code)->toBe(0)->and(count($sortie))->toBeGreaterThan(500);

    $fautes = [];
    foreach ($sortie as $chemin) {
        // Les fichiers de verrouillage ne portent que des numéros de version et des paquets.
        if (preg_match('#(^|/)(composer\.lock|pnpm-lock\.yaml|package-lock\.json)$#', $chemin) === 1) {
            continue;
        }
        $contenu = is_file("{$racine}/{$chemin}") ? (string) file_get_contents("{$racine}/{$chemin}") : '';
        if (str_contains($contenu, "\0")) {
            continue;
        }
        foreach (e7Interdits($contenu) as [$ligne, $nature]) {
            $fautes[] = "{$chemin}:{$ligne} ({$nature})";
        }
    }

    expect($fautes)->toBe([], "Dépôt PUBLIC : à remplacer par une variable ou un secret :\n" . implode("\n", $fautes));
});
