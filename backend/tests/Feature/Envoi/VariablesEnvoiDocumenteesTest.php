<?php

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\StringInput;
use Tests\TestCase;

uses(TestCase::class); // démarre l'application (Artisan::all()) ; aucune base n'est ouverte.

// X9-A : chaque variable ENVOI_* lue par config/envoi.php est documentée dans .env.example ET dans
// docs/envoi/JOUR-J.md. Test de fichiers seulement : aucune base, aucun réseau (donc pas de double passage
// pgsql_app / propriétaire : rien n'est lu ni écrit en base).

function x9Racine(): string
{
    return dirname(__DIR__, 4);
}

/** @return list<string> */
function x9VariablesConfig(): array
{
    $source = (string) file_get_contents(dirname(__DIR__, 3) . '/config/envoi.php');
    preg_match_all("/env\\(\\s*'(ENVOI_[A-Z0-9_]+)'/", $source, $m);

    return array_values(array_unique($m[1]));
}

/** @return list<string> lignes du bloc envoi de .env.example (hors commentaires) */
function x9LignesEnvoi(): array
{
    $lignes = file(x9Racine() . '/.env.example', FILE_IGNORE_NEW_LINES) ?: [];

    return array_values(array_filter($lignes, fn (string $l) => str_starts_with($l, 'ENVOI_')));
}

it('lit bien des variables ENVOI_ dans la config (garde contre une regex vide)', function () {
    expect(count(x9VariablesConfig()))->toBeGreaterThanOrEqual(29);
});

it('documente chaque variable ENVOI_ de config/envoi.php dans .env.example', function () {
    $texte = (string) file_get_contents(x9Racine() . '/.env.example');
    $absentes = array_values(array_filter(
        x9VariablesConfig(),
        fn (string $v) => preg_match('/^' . preg_quote($v, '/') . '=/m', $texte) !== 1,
    ));

    expect($absentes)->toBe([]);
});

it('documente chaque variable ENVOI_ de config/envoi.php dans docs/envoi/JOUR-J.md', function () {
    $texte = (string) @file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    $absentes = array_values(array_filter(
        x9VariablesConfig(),
        fn (string $v) => preg_match('/(?<![A-Z0-9_])' . preg_quote($v, '/') . '(?![A-Z0-9_])/', $texte) !== 1,
    ));

    expect($texte)->not->toBe('')->and($absentes)->toBe([]);
});

it('ne recommande pas de vider ENVOI_LISTES_IPS comme retour arrière (cela ouvre la garde)', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');

    expect(preg_match('/Retour arrière\s*:\s*vider/u', $texte))->toBe(0)
        ->and($texte)->toContain('envoi:tout-arreter')
        ->and($texte)->toContain('Ne PAS vider `ENVOI_LISTES_IPS`');
});

it('garde ENVOI_REEL_ACTIF=false dans .env.example', function () {
    $texte = (string) file_get_contents(x9Racine() . '/.env.example');

    expect(preg_match_all('/^ENVOI_REEL_ACTIF=(.*)$/m', $texte, $m))->toBe(1)
        ->and($m[1][0])->toBe('false');
});

it('ne met dans le bloc envoi aucune IP publique, aucun domaine réel, aucune longue clé', function () {
    foreach (x9LignesEnvoi() as $ligne) {
        $valeur = trim(explode('=', $ligne, 2)[1] ?? '');

        if (preg_match_all('/\b(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})\b/', $valeur, $ips, PREG_SET_ORDER)) {
            foreach ($ips as $ip) {
                $ok = str_starts_with($ip[0], '192.0.2.') || str_starts_with($ip[0], '198.51.100.');
                expect($ok)->toBeTrue("IP non RFC 5737 dans : {$ligne}");
            }
        }
        if (preg_match_all('/(?:[a-z0-9-]+\.)+[a-z]{2,}/i', $valeur, $hotes)) {
            foreach ($hotes[0] as $hote) {
                if (preg_match('/\.(pem|key|crt)$/i', $hote)) {
                    continue;
                }
                expect(str_ends_with(strtolower($hote), 'example.test'))->toBeTrue("domaine réel dans : {$ligne}");
            }
        }
        // Une valeur sans marqueur <…> ne doit pas ressembler à une clé de plus de 16 caractères.
        $sansMarqueur = preg_replace('/<[^>]*>/', '', $valeur) ?? '';
        expect(preg_match('/[A-Za-z0-9+\/_=-]{17,}/', $sansMarqueur))->toBe(0, "clé suspecte dans : {$ligne}");
    }
});

// X9-B : la procédure du jour J ne cite que des commandes qui existent vraiment.
it('ne cite dans docs/envoi/JOUR-J.md que des commandes envoi:* qui existent (Artisan::all())', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    preg_match_all('/(?<![A-Za-z0-9_:-])(envoi:[a-z0-9][a-z0-9:-]*)/', $texte, $m);
    $citees = array_values(array_unique($m[1]));
    $existantes = Artisan::all();
    $inconnues = array_values(array_filter(
        $citees,
        fn (string $c) => ! array_key_exists($c, $existantes),
    ));

    expect(count($citees))->toBeGreaterThanOrEqual(10)->and($inconnues)->toBe([]);
});

it('ne laisse aucune marque « (lot X… » dans docs/envoi/JOUR-J.md', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');

    expect(preg_match('/\(lot X/u', $texte))->toBe(0);
});

it('documente PASSERELLE_KUMO_URL en marqueur dans RUNBOOK.md, sans vraie valeur', function () {
    $texte = (string) file_get_contents(x9Racine() . '/infra/serveur-envoi/RUNBOOK.md');

    expect($texte)->toContain('PASSERELLE_KUMO_URL=<')
        ->and(preg_match('/PASSERELLE_KUMO_URL=(?!<)\S/', $texte))->toBe(0);
});

// ENV-JOURJ-N : procédure pour 10 domaines (7 entreprises, 2 réseau, 1 secours) et 3 IP, en lot, avec un modèle de
// tableau de suivi (sans valeur réelle). Le lot ne relie que les 8 domaines de l'espace de prospection.
it('couvre 10 domaines et 3 IP avec les commandes en lot et le tableau de suivi', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');

    foreach (range(1, 10) as $n) {
        expect(substr_count($texte, "| {$n} | `<DOMAINE_ENVOI_{$n}>`"))->toBe(1, "ligne de suivi du domaine {$n}");
    }
    foreach (range(1, 8) as $n) {
        $ip = $n <= 4 ? 1 : 2;
        expect(preg_match_all("/^<DOMAINE_ENVOI_{$n}> <IP_ENVOI_{$ip}>$/m", $texte))->toBe(1, "paire du domaine {$n}");
    }
    // Les domaines du réseau (9 et 10) ne sont jamais reliés par le lot de la prospection ; il n'y a ni 11e ni 12e.
    expect($texte)->not->toMatch('/^<DOMAINE_ENVOI_(9|10)> <IP_ENVOI_/m')
        ->not->toMatch('/<DOMAINE_ENVOI_1[12]>/')
        ->toContain('v=spf1 -all')->toContain('p=reject');
    foreach (['envoi:ip-inventaire', 'envoi:domaine-ip', 'envoi:domaine-adaptateur', '## Commandes en lot', '## Tableau de suivi'] as $morceau) {
        expect($texte)->toContain($morceau);
    }
    expect(array_keys(Artisan::all()))->toContain('envoi:ip-inventaire', 'envoi:domaine-ip', 'envoi:domaine-adaptateur');
});

// D1 : les réglages d'alerte se vérifient avant d'ouvrir ; ils sont documentés comme ceux de l'envoi.
it('documente les réglages d’alerte dans .env.example (éteints) et dans JOUR-J.md', function () {
    $config = (string) file_get_contents(dirname(__DIR__, 3) . '/config/alertes.php');
    preg_match_all("/env\(\s*'(ALERTES_[A-Z0-9_]+)'/", $config, $m);
    $exemple = (string) file_get_contents(x9Racine() . '/.env.example');
    $jourj = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');

    expect(count($m[1]))->toBeGreaterThanOrEqual(4);
    foreach ($m[1] as $variable) {
        expect($exemple)->toMatch('/^' . $variable . '=/m')
            ->and($jourj)->toContain($variable);
    }
    expect($exemple)->toMatch('/^ALERTES_CONSOLE_EMAIL_ACTIVES=false$/m');
});

// D1 : un réglage cité par la procédure est lu par le CRM (config/) : rien d'inventé.
it('ne cite dans JOUR-J.md que des réglages ENVOI_, ALERTES_, LISTES_ et CRM_ lus par config/', function () {
    $lus = [];
    foreach (glob(dirname(__DIR__, 3) . '/config/*.php') ?: [] as $fichier) {
        preg_match_all("/env\(\s*'([A-Z0-9_]+)'/", (string) file_get_contents($fichier), $m);
        $lus = [...$lus, ...$m[1]];
    }
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    preg_match_all('/(?<![A-Za-z0-9_])((?:ENVOI|ALERTES|LISTES|CRM)_[A-Z0-9_]*[A-Z0-9])(?![A-Za-z0-9_*])/', $texte, $m);
    $cites = array_values(array_unique($m[1]));

    expect(count($cites))->toBeGreaterThanOrEqual(29)->and(array_values(array_diff($cites, $lus)))->toBe([]);
});

it('ne met dans JOUR-J.md aucune IP hors documentation', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');

    preg_match_all('/\b(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})\b/', $texte, $ips);
    foreach ($ips[0] as $ip) {
        expect(str_starts_with($ip, '192.0.2.') || str_starts_with($ip, '198.51.100.') || $ip === '127.0.0.1')->toBeTrue("IP hors RFC 5737 (hors boucle locale) : {$ip}");
    }
});

// Le CRM tourne en conteneurs : `.env` n'est lu qu'à leur création, et seul `storage` survit à un déploiement.
it('ne fait jamais relire .env par config:clear ni queue:restart dans les procédures d’envoi', function (string $fichier) {
    $texte = (string) file_get_contents(x9Racine() . '/' . $fichier);

    expect(preg_match('/php artisan (config:clear|queue:restart)/', $texte))->toBe(0)
        ->and($texte)->toContain('`recreer`');
})->with(['docs/envoi/JOUR-J.md', 'docs/envoi/runbook-serveur-perdu.md']);

it('pose les certificats du CRM dans le seul volume que montent api, horizon et scheduler', function () {
    $jourj = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    $prod = (string) file_get_contents(x9Racine() . '/docker-compose.prod.yml');

    foreach (['CA_PATH=/var/www/html/storage/envoi-serveur/ac.pem', 'CLIENT_CERT_PATH=/var/www/html/storage/envoi-serveur/client.pem', 'CLIENT_KEY_PATH=/var/www/html/storage/envoi-serveur/client.key'] as $chemin) {
        expect($jourj)->toContain('ENVOI_SERVEUR_' . $chemin);
    }
    foreach (['api', 'horizon', 'scheduler'] as $service) {
        expect(preg_match("/^  {$service}:\n(?:(?:    .*| *)\n)*?    volumes: !override\n      - api-storage:\\/var\\/www\\/html\\/storage\n(?!      - )/m", $prod))->toBe(1, $service);
    }
});

it('allume la passerelle avant le CRM au J0, et la coupe après « Tout arrêter »', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    $j0 = (string) strstr((string) strstr($texte, '## J0 '), '## Après la sortie des témoins', true);
    $coupure = (string) strstr((string) strstr($texte, '## Coupure'), '## Lever la pause', true);

    foreach ([$j0, $coupure] as $section) {
        expect($section)->toContain('/etc/passerelle/passerelle.env')->toContain('systemctl restart axion-passerelle')->toContain('`recreer`');
    }
    expect(strpos($j0, '/etc/passerelle/passerelle.env'))->toBeLessThan(strpos($j0, 'ENVOI_K1_ACTIF=true'))
        ->and(strpos($coupure, 'envoi:tout-arreter'))->toBeLessThan(strpos($coupure, '/etc/passerelle/passerelle.env'));
});

it('pose les certificats en 0700 et 0600, contrôle les trois par leur nom et fait effacer toutes les copies de la clé', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    $etape = (string) strstr((string) strstr($texte, '## J-21 — passerelle'), '- Retour arrière', true);

    expect($etape)->toContain('install -d -m 0700 -o www-data -g www-data storage/envoi-serveur')
        ->toContain('sh -c "umask 077; cat >')
        ->toContain('cat ac.pem client.pem client.key >/dev/null')
        ->toContain('poste d\'administration (`client.key` surtout)')
        ->not->toContain('*.pem');
});

it('garde l’ordre qui protège les vrais destinataires : témoins avant reprise, « Tout arrêter » avant les drapeaux', function () {
    $runbook = (string) file_get_contents(x9Racine() . '/docs/envoi/runbook-serveur-perdu.md');
    $etape5 = (string) strstr((string) strstr($runbook, '### 5. '), '### 6. ', true);
    $coupure = (string) strstr((string) strstr((string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md'), '## Coupure'), '## Lever la pause', true);

    expect($etape5)->toMatch('/^1\. `php artisan envoi:temoins-on .*code 0.*\n(?: .*\n)*2\. .*ENVOI_REEL_ACTIF=true.*\n3\. `php artisan envoi:reprendre /mu')
        ->toContain('envoi:perimer-reservations')
        ->and($coupure)->toMatch('/^1\. .*`php artisan envoi:tout-arreter .*\n(?: .*\n)*2\. .*`ENVOI_REEL_ACTIF=false`/mu');
});

it('contrôle l’envoi réel de la passerelle par --verifier, jamais par /proc (php-fpm l’écrase)', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');

    expect($texte)->not->toContain('/environ')
        ->and((string) strstr((string) strstr($texte, '## J0 '), '## Après', true))->toContain('« envoi reel : ALLUME »')
        ->and((string) strstr((string) strstr($texte, '## Coupure'), '## Lever', true))->toContain('« envoi reel : ETEINT »');
});

it('dit comment poser le résolveur dédié et plusieurs IP, comment sortir d’un envoi tué, et sous quelle forme écrire passerelle.env', function () {
    $jourj = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    $runbook = (string) file_get_contents(x9Racine() . '/infra/serveur-envoi/RUNBOOK.md');
    $perdu = (string) file_get_contents(x9Racine() . '/docs/envoi/runbook-serveur-perdu.md');
    $section = static fn (string $debut, string $fin): string => (string) strstr((string) strstr($jourj, $debut), $fin, true);

    expect($section('## J-21 — IP inscrites', '## Commandes en lot'))->toContain('LISTES_NOIRES_RESOLVEUR=<IP_PRIVEE_RESOLVEUR>')
        ->toContain('nom inverse')->toContain('DQS')->toContain('`non_fiables=0`')
        ->and($section('## Commandes en lot', '## Facultatif'))->toContain('IP_ENVOI=<IP_ENVOI_1>,<IP_ENVOI_2>,<IP_ENVOI_3>')->toContain('sources.json')
        ->and($section('## Revenir aux témoins', '## Coupure'))->toContain('envoi:perimer-reservations')
        ->and($section('## J0 ', '## Après'))->toContain('exactement `ENVOI_REEL_ACTIF=true`')
        ->and($jourj)->not->toMatch('/blocages? connus?/i')
        ->and($runbook)->toContain('2 à 8 séparées par des virgules')->toContain('systemctl reset-failed axion-passerelle')
        ->and($perdu)->toContain('toutes les IP d\'envoi dans `IP_ENVOI`');
});

it('ne cite que des commandes envoi:* dont les arguments et options existent', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    preg_match_all('/php artisan (envoi:[^`\n#&|;]+)/', $texte, $m);
    $fautes = [];
    foreach ($m[1] as $ligne) {
        $ligne = trim((string) preg_replace(['/<\/dev\/null.*/', '/<[^<>]*>/', '/"\$\w+"/'], ['', 'x', 'x'], $ligne));
        $commande = Artisan::all()[explode(' ', $ligne)[0]];
        $commande->mergeApplicationDefinition();
        try {
            (new StringInput($ligne))->bind($commande->getDefinition());
        } catch (ExceptionInterface $e) {
            $fautes[] = $ligne . ' : ' . $e->getMessage();
        }
        // Obligatoires, mais vérifiés par la commande elle-même : sans eux, elle refuse.
        if (preg_match('/^envoi:(serveur-reel-attester|temoins-on|domaine-lever-pause|boite-lever-pause) x/', $ligne) === 1
            && preg_match('/(?=.*--auteur=)(?=.*--motif=)/', $ligne) !== 1) {
            $fautes[] = $ligne . ' : --auteur et --motif obligatoires';
        }
    }

    expect(count($m[1]))->toBeGreaterThan(30)->and($fautes)->toBe([]);
});

it('protège l’entrée des boucles : sans </dev/null, docker compose exec avale les lignes suivantes', function () {
    $texte = (string) file_get_contents(x9Racine() . '/docs/envoi/JOUR-J.md');
    preg_match_all('/^.*\bdo php artisan .*$/m', $texte, $m);

    expect($m[0])->not->toBe([]);
    foreach ($m[0] as $ligne) {
        expect($ligne)->toContain('</dev/null; done');
    }
});
