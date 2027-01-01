<?php

/**
 * GARDE DU BOUTON « contrôle d'hygiène du serveur » : à la main seulement, lecture seule, journal public en « bon / expliqué / inexpliqué » (mises à jour : « bon / à faire »).
 *
 * Le script est JOUÉ dans un bac à sable (dossiers factices via CTRL_RACINE, commandes simulées par un PATH d'essai).
 * Aucun serveur, aucune connexion, valeurs inventées.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const HYGIENE_RUBRIQUES = [
    'programmes-temporaires', 'programmes-effaces', 'connexions-sortantes', 'taches-programmees', 'cles-d-acces',
    'comptes', 'ports-ouverts', 'conteneurs', 'executables-recents', 'mises-a-jour', 'chargement-force', 'modules-du-noyau',
    'compte-rendu-protege',
];

const HYGIENE_FUITE = 'zz-secret-du-serveur';

const HYGIENE_LIGNE = '/^(mises-a-jour : (bon|à faire)|connexions-sortantes : partiel|(?!mises-a-jour )[a-z-]+ : (bon|expliqué|inexpliqué))$/u';

function hygieneDepot(): string
{
    return realpath(base_path('..')) ?: base_path('..');
}

function hygieneScript(): string
{
    return hygieneDepot() . '/infra/scripts/controle-serveur.sh';
}

/** @return array<mixed> */
function hygieneWorkflow(): array
{
    return (array) Yaml::parseFile(hygieneDepot() . '/.github/workflows/controle-serveur.yml');
}

function hygienePoser(string $fichier, string $contenu = '', int $droits = 0644): void
{
    is_dir(dirname($fichier)) || mkdir(dirname($fichier), 0755, true);
    hygieneReecrire($fichier, $contenu);
    chmod($fichier, $droits);
}

/**
 * Écrit dans un fichier posé en lecture seule, puis lui rend ses droits d'avant :
 * la CI joue les essais sans droits d'administrateur.
 */
function hygieneReecrire(string $fichier, string $contenu, int $options = 0): void
{
    clearstatcache(true, $fichier);
    $droits = is_file($fichier) ? fileperms($fichier) & 07777 : null;
    $droits === null || chmod($fichier, $droits | 0200);
    file_put_contents($fichier, $contenu, $options);
    $droits === null || chmod($fichier, $droits);
}

/** Un processus factice : liens `exe` et `cwd` comme dans /proc. */
function hygieneProcessus(string $racine, int $pid, string $exe, string $cwd = '/'): void
{
    is_dir("{$racine}/proc/{$pid}") || mkdir("{$racine}/proc/{$pid}", 0755, true);
    symlink($exe, "{$racine}/proc/{$pid}/exe");
    symlink($cwd, "{$racine}/proc/{$pid}/cwd");
}

/** Le programme d'un conteneur : le même fichier, vu par le conteneur et par le lien `exe` du processus factice. */
function hygieneBinaireConteneur(string $racine, int $pid, string $chemin): void
{
    hygienePoser($racine . $chemin, 'x', 0755);
    is_dir(dirname("{$racine}/proc/{$pid}/root{$chemin}")) || mkdir(dirname("{$racine}/proc/{$pid}/root{$chemin}"), 0755, true);
    link($racine . $chemin, "{$racine}/proc/{$pid}/root{$chemin}");
}

/** Une ligne de la liste fournie par l'atelier : empreinte git du contenu, chemin dans le dépôt. */
function hygieneEmpreinte(string $fichier, string $contenu): string
{
    return sha1('blob ' . strlen($contenu) . "\0" . $contenu) . " {$fichier}\n";
}

/** Un fichier livré par un paquet du système : connu de sa liste et de ses empreintes. */
function hygienePaquet(string $racine, string $chemin, string $contenu = 'x'): void
{
    hygienePoser($racine . $chemin, $contenu, 0755);
    file_put_contents("{$racine}/var/lib/dpkg/info/zz.list", "{$chemin}\n", FILE_APPEND);
    file_put_contents("{$racine}/var/lib/dpkg/info/zz.md5sums", md5($contenu) . '  ' . ltrim($chemin, '/') . "\n", FILE_APPEND);
}

/** Une ligne de la table de suivi des connexions, telle que le noyau l'écrit. */
function hygieneSuivi(string $de, string $vers, int $port, string $proto = 'tcp'): string
{
    return "ipv4     2 {$proto}      6 90 ESTABLISHED src={$de} dst={$vers} sport=41000 dport={$port} src={$vers} dst=192.0.2.1 sport={$port} dport=41000 [ASSURED] use=1\n";
}

/** Ajoute une connexion sortante de l'hôte, tenue par un programme. */
function hygieneSortie(string $bac, string $exe, string $vers, bool $paquet = true): void
{
    $r = "{$bac}/racine";
    $paquet ? hygienePaquet($r, $exe) : hygienePoser($r . $exe, 'x', 0755);
    hygieneProcessus($r, 700, $r . $exe);
    hygienePoser("{$r}/proc/700/status", "Name:\tzz\nPPid:\t701\nUid:\t0\t0\t0\t0\n");
    hygieneProcessus($r, 701, '/usr/bin/bash');
    hygienePoser("{$r}/proc/701/status", "Name:\tbash\nPPid:\t1\nUid:\t0\t0\t0\t0\n");
    file_put_contents("{$bac}/reponses/ss-connexions", "tcp ESTAB 0 0 192.0.2.1:42000 {$vers} users:((\"zz\",pid=700,fd=3))\n", FILE_APPEND);
}

/** Un bac PROPRE : toutes les rubriques doivent y valoir « bon ». */
function hygieneBac(): string
{
    $bac = sys_get_temp_dir() . '/controle-' . bin2hex(random_bytes(5));
    $r = "{$bac}/racine";
    hygieneProcessus($r, 1, '/usr/lib/systemd/systemd');
    hygieneProcessus($r, 500, "{$r}/usr/local/sbin/php-fpm", '/var/www/html');
    hygieneBinaireConteneur($r, 500, '/usr/local/sbin/php-fpm');
    hygienePoser("{$r}/etc/passwd", "root:x:0:0::/root:/bin/bash\nwww:x:33:33::/var/www:/usr/sbin/nologin\ndeploiement:x:1000:1000::/home/deploiement:/bin/bash\n");
    hygienePoser("{$r}/etc/shadow", "root:*:1::::::\nwww:*:1::::::\ndeploiement:!:1::::::\n");
    hygienePoser("{$r}/etc/group", "root:x:0:\nsudo:x:27:deploiement\nwww:x:33:\n");
    hygienePoser("{$bac}/empreintes", hygieneEmpreinte('backend/public/index.php', "<?php\n"));
    hygienePoser("{$r}/etc/sudoers", "root ALL=(ALL) ALL\n");
    hygienePoser("{$r}/etc/ssh/sshd_config", "PasswordAuthentication no\n");
    hygienePoser("{$r}/etc/cron.d/rien", "\n");
    mkdir("{$r}/etc/sudoers.d", 0755, true);
    mkdir("{$r}/root", 0700, true);
    mkdir("{$r}/home/deploiement", 0755, true);
    mkdir("{$r}/tmp", 0755, true);
    hygienePoser("{$r}/proc/500/root/var/www/html/public/index.php", "<?php\n");
    mkdir("{$r}/proc/2"); // un fil du noyau : ni programme, ni ligne de commande
    hygienePoser("{$r}/proc/2/cmdline", '');
    foreach ([500, 501, 502] as $pid) {
        mkdir("{$r}/proc/{$pid}/root/etc", 0755, true);
    }
    hygieneProcessus($r, 501, "{$r}/usr/bin/caddy");
    hygieneBinaireConteneur($r, 501, '/usr/bin/caddy');
    hygienePoser("{$r}/etc/resolv.conf", "nameserver 127.0.0.53\n");
    hygienePoser("{$r}/run/systemd/resolve/resolv.conf", "nameserver 192.0.2.53\nnameserver 2001:db8::53\n");
    mkdir("{$r}/var/lib/dpkg/info", 0755, true);
    hygienePaquet($r, '/usr/lib/systemd/system/cron.service');
    hygienePaquet($r, '/lib/modules/6.8.0/kernel/zz-reseau.ko.zst');
    hygienePoser("{$r}/proc/sys/kernel/osrelease", "6.8.0\n");
    hygienePoser("{$r}/proc/sys/kernel/tainted", "0\n");
    hygienePoser("{$r}/proc/modules", "zz_reseau 16384 0 - Live 0x0\n");
    // Entrée, visite de sites par la collecte, résolveur, heure, certificats du proxy : l'ordinaire du serveur.
    hygienePoser("{$r}/proc/net/nf_conntrack", hygieneSuivi('203.0.113.9', '192.0.2.1', 443) . hygieneSuivi('172.18.0.5', '198.51.100.20', 443)
        . hygieneSuivi('172.18.0.5', '198.51.100.21', 80) . hygieneSuivi('172.18.0.5', '172.18.0.9', 5432) . hygieneSuivi('192.0.2.1', '192.0.2.53', 53, 'udp')
        . hygieneSuivi('192.0.2.1', '198.51.100.123', 123, 'udp') . hygieneSuivi('172.18.0.6', '198.51.100.30', 443)
        . hygieneSuivi('2001:0db8:0000:0000:0000:0000:0000:0001', '2001:0db8:0000:0000:0000:0000:0000:0053', 53, 'udp'));
    hygienePoser("{$r}/var/lib/apt/periodic/update-success-stamp", '');

    // Les commandes simulées : chaque appel est noté, les réponses se lisent dans `reponses/`.
    $note = 'echo "$(basename "$0") $*" >> "' . $bac . '/appels"';
    $lire = fn (string $nom): string => "[ -f \"{$bac}/reponses/{$nom}\" ] && cat \"{$bac}/reponses/{$nom}\"; [ ! -f \"{$bac}/reponses/{$nom}.echec\" ]";
    $simus = [
        'id' => 'echo "${FAUX_UID:-0}"',
        'ip' => 'printf "1: lo    inet 127.0.0.1/8 scope host lo\\n2: eth0    inet 192.0.2.1/32 scope global\\n2: eth0    inet6 2001:db8::1/64 scope global\\n"',
        'nsenter' => 'case "$*" in "-t 50"[0-2]" -n ss -Htunap") [ ! -f "' . $bac . '/reponses/ss-$2" ] || cat "' . $bac . '/reponses/ss-$2";; *) exit 1;; esac',
        'ss' => 'case "$*" in *a*) ' . $lire('ss-connexions') . ';; *u*) ' . $lire('ss-udp') . ';; *) ' . $lire('ss-tcp') . ';; esac',
        'docker' => 'case "$1 $*" in diff*) ' . $lire('docker-diff') . ';; ps*Ports*) ' . $lire('docker-ports') . ';; ps*) ' . $lire('docker-ps') . ';; inspect*Privileged*) ' . $lire('docker-inspect') . ';; inspect*State.Pid*) case "${@: -1}" in axion-crm-api) n=0;; axion-crm-caddy) n=1;; *) n=2;; esac; case "$*" in *Networks*) echo "50$n 172.18.0.$((n + 5)) ";; *) echo "50$n";; esac;; esac',
        'apt' => $lire('apt'),
        'conntrack' => $lire('conntrack'),
        // `-ctime` ne se falsifie pas dans un bac : retiré, sauf quand l'essai le demande.
        'find' => 'a=(); while [ $# -gt 0 ]; do if [ -z "${GARDER_CTIME:-}" ] && [ "$1" = -o ] && [ "${2:-}" = -ctime ]; then shift 3; continue; fi; a+=("$1"); shift; done; exec /usr/bin/find "${a[@]}"',
        'stat' => 'if [ "$1" = -L ]; then cat "${@: -1}-etat"; elif [ "$2" = %Z ] && [ -z "${GARDER_CTIME:-}" ]; then exec /usr/bin/stat -c %Y "${@: -1}"; elif [ "$2" = %W ]; then echo "${FAUSSE_NAISSANCE:-1000}"; elif [ "$2" = "%a %u" ] && [ "${@: -1}" = "${FAUX_PROPRIETAIRE:-}" ]; then echo "$(/usr/bin/stat -c %a "${@: -1}") 1000"; elif [ "$2" = "%a %u" ]; then echo "$(/usr/bin/stat -c %a "${@: -1}") ${FAUX_UID:-0}"; else exec /usr/bin/stat "$@"; fi',
        'sudo' => 'exit 1', 'kill' => 'exit 1', 'systemctl' => 'exit 1', 'iptables' => 'exit 1', 'ufw' => 'exit 1', 'apt-get' => 'exit 1',
    ];
    foreach ($simus as $nom => $corps) {
        hygienePoser("{$bac}/bin/{$nom}", "#!/usr/bin/env bash\n{$note}\n{$corps}\n", 0755);
    }
    // Un serveur en place depuis longtemps : rien n'y a changé récemment.
    exec('/usr/bin/find ' . escapeshellarg("{$r}/etc") . ' ' . escapeshellarg("{$r}/home") . ' -exec touch -h -d "400 days ago" {} +');
    hygieneReponse($bac, 'ss-tcp', "LISTEN 0 4096 0.0.0.0:22 0.0.0.0:*\nLISTEN 0 4096 [::]:443 [::]:*\nLISTEN 0 4096 0.0.0.0:80 0.0.0.0:*\nLISTEN 0 4096 127.0.0.1:9090 0.0.0.0:*\nLISTEN 0 4096 172.17.0.1:8081 0.0.0.0:*\n");
    hygieneReponse($bac, 'ss-udp', "UNCONN 0 0 127.0.0.53%lo:53 0.0.0.0:*\nUNCONN 0 0 0.0.0.0%eth0:68 0.0.0.0:*\n");
    hygieneReponse($bac, 'ss-connexions', "tcp LISTEN 0 4096 0.0.0.0:22 0.0.0.0:* users:((\"sshd\",pid=1,fd=3))\ntcp ESTAB 0 0 192.0.2.1:22 203.0.113.9:50000 users:((\"sshd\",pid=1,fd=4))\n");
    hygieneReponse($bac, 'ss-500', "tcp LISTEN 0 511 *:9000 *:*\ntcp ESTAB 0 0 172.18.0.5:40000 198.51.100.20:443 users:((\"php-fpm\",pid=500,fd=9))\ntcp TIME-WAIT 0 0 172.18.0.5:40001 198.51.100.21:80\ntcp ESTAB 0 0 172.18.0.5:9000 172.18.0.6:5000\n");
    hygieneReponse($bac, 'docker-ps', "axion-crm-api\naxion-crm-caddy\naxion-crm-staging-api\n");
    hygieneReponse($bac, 'docker-ports', "0.0.0.0:80->80/tcp, [::]:443->443/tcp\n127.0.0.1:9090->9090/tcp\n9000/tcp\n");
    hygieneReponse($bac, 'docker-inspect', "/axion-crm-api|false|axion-crm||null|\"/var/lib/docker/volumes/s/_data\" \n");
    hygieneReponse($bac, 'apt', "Listing...\nzz-outil/noble-updates 2 amd64 [upgradable from: 1]\n");

    return $bac;
}

function hygieneReponse(string $bac, string $nom, string $contenu): void
{
    hygienePoser("{$bac}/reponses/{$nom}", $contenu);
}

/**
 * @param  array<string, string>  $env
 * @return array{sortie: list<string>, erreur: string, appels: string, rapport: string, rapports: list<string>}
 */
function hygieneJouer(string $bac, array $env = []): array
{
    $env = array_merge([
        'PATH' => "{$bac}/bin:/usr/bin:/bin", 'CTRL_RACINE' => "{$bac}/racine", 'HOME' => "{$bac}/racine/home/deploiement",
        'JOURS' => '14', 'LANG' => 'C.UTF-8', 'EMPREINTES' => (string) file_get_contents("{$bac}/empreintes"),
    ], $env);
    $p = proc_open(['bash', '-s'], [0 => ['file', hygieneScript(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, $bac, $env);
    assert(is_resource($p));
    $sortie = (string) stream_get_contents($tubes[1]);
    $erreur = (string) stream_get_contents($tubes[2]);
    proc_close($p);
    $rapports = glob("{$bac}/racine/{root,home/deploiement}/controle-serveur/*.txt", GLOB_BRACE) ?: [];
    sort($rapports);

    return [
        'sortie' => array_values(array_filter(explode("\n", $sortie))),
        'erreur' => $erreur,
        'appels' => is_file("{$bac}/appels") ? (string) file_get_contents("{$bac}/appels") : '',
        'rapport' => $rapports === [] ? '' : (string) file_get_contents((string) end($rapports)),
        'rapports' => $rapports,
    ];
}

/**
 * @param  array{sortie: list<string>}  $r
 * @return list<string> les rubriques qui demandent une suite (« inexpliqué » ou « à faire »)
 */
function hygieneAVoir(array $r, string $fin = '/ : (inexpliqué|à faire)$/u'): array
{
    return array_values(array_map(static fn (string $l): string => explode(' ', $l)[0], preg_grep($fin, $r['sortie']) ?: []));
}

/**
 * @param  array{sortie: list<string>}  $r
 * @return list<string> les rubriques « expliqué »
 */
function hygieneExpliquees(array $r): array
{
    return hygieneAVoir($r, '/ : expliqué$/u');
}

afterEach(function (): void {
    exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/controle-????????*');
});

it('rend « bon » partout sur un bac propre, au format exact, compte rendu en 700 / 600', function (): void {
    $r = hygieneJouer(hygieneBac());

    expect($r['sortie'])->toBe(array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES))
        ->and($r['erreur'])->toBe('')
        ->and($r['rapports'])->toHaveCount(1)
        ->and(fileperms($r['rapports'][0]) & 0777)->toBe(0600)
        ->and(fileperms(dirname($r['rapports'][0])) & 0777)->toBe(0700);
});

it('rend « inexpliqué » (ou « à faire ») pour la seule rubrique provoquée', function (string $rubrique, Closure $provoquer, array $env = []): void {
    $bac = hygieneBac();
    $provoquer($bac, "{$bac}/racine");

    expect(hygieneAVoir(hygieneJouer($bac, $env)))->toBe([$rubrique]);
})->with([
    'exécutable en dossier temporaire' => ['programmes-temporaires', fn ($b, $r) => hygieneProcessus($r, 9, '/tmp/zz')],
    'dossier courant temporaire' => ['programmes-temporaires', fn ($b, $r) => hygieneProcessus($r, 9, '/bin/sh', '/dev/shm')],
    'programme effacé' => ['programmes-effaces', fn ($b, $r) => hygieneProcessus($r, 9, '/usr/bin/zz (deleted)')],
    'programme illisible' => ['programmes-temporaires', fn ($b, $r) => hygienePoser("{$r}/proc/9/cmdline", "zz\0")],
    'programme dans le dossier inscriptible de l’application' => ['programmes-temporaires', fn ($b, $r) => hygieneProcessus($r, 9, '/var/www/html/storage/zz')],
    'hôte vers un port inhabituel' => ['connexions-sortantes', fn ($b) => hygieneSortie($b, '/usr/bin/dockerd', '198.51.100.7:4444')],
    'hôte, programme hors paquets' => ['connexions-sortantes', fn ($b) => hygieneSortie($b, '/opt/zz', '198.51.100.7:443', false)],
    'hôte, homonyme hors paquets' => ['connexions-sortantes', fn ($b) => hygieneSortie($b, '/usr/bin/dockerd', '198.51.100.7:443', false)],
    'hôte, curl hors sauvegarde' => ['connexions-sortantes', fn ($b) => hygieneSortie($b, '/usr/bin/curl', '198.51.100.7:443')],
    'hôte, programme inconnu' => ['connexions-sortantes', fn ($b, $r) => file_put_contents("{$r}/proc/net/nf_conntrack", hygieneSuivi('192.0.2.1', '198.51.100.7', 443), FILE_APPEND)],
    'collecte vers un port inhabituel' => ['connexions-sortantes', fn ($b, $r) => file_put_contents("{$r}/proc/net/nf_conntrack", hygieneSuivi('172.18.0.5', '198.51.100.7', 25), FILE_APPEND)],
    'collecte en UDP' => ['connexions-sortantes', fn ($b, $r) => file_put_contents("{$r}/proc/net/nf_conntrack", hygieneSuivi('172.18.0.5', '198.51.100.7', 443, 'udp'), FILE_APPEND)],
    'collecte, autre programme que PHP' => ['connexions-sortantes', function ($b, $r) {
        hygieneProcessus($r, 510, '/usr/bin/zz');
        // Un nom de programme piégé qui cite le numéro d'un programme reconnu.
        hygieneReponse($b, 'ss-500', "tcp ESTAB 0 0 172.18.0.5:40000 198.51.100.7:443 users:((\"z\",pid=500,\",pid=510,fd=3))\n");
    }],
    'conteneur sans raison de sortir' => ['connexions-sortantes', fn ($b, $r) => file_put_contents("{$r}/proc/net/nf_conntrack", hygieneSuivi('172.18.0.99', '198.51.100.7', 443), FILE_APPEND)],
    'résolveur non configuré' => ['connexions-sortantes', fn ($b, $r) => file_put_contents("{$r}/proc/net/nf_conntrack", hygieneSuivi('172.18.0.5', '198.51.100.7', 53, 'udp'), FILE_APPEND)],
    'table de suivi vide' => ['connexions-sortantes', fn ($b, $r) => file_put_contents("{$r}/proc/net/nf_conntrack", '')],
    'connexions de l’hôte illisibles' => ['connexions-sortantes', fn ($b) => hygieneReponse($b, 'ss-connexions.echec', '')],
    'tâche programmée récente' => ['taches-programmees', fn ($b, $r) => hygienePoser("{$r}/var/spool/cron/crontabs/root", "* * * * * zz\n")],
    'service hors paquets' => ['taches-programmees', fn ($b, $r) => hygienePoser("{$r}/etc/systemd/system/zz.timer", "[Timer]\n")],
    'service hors paquets parmi ceux du système' => ['taches-programmees', fn ($b, $r) => hygienePoser("{$r}/usr/lib/systemd/system/zz.service", "[Service]\n")],
    'service du système retouché' => ['taches-programmees', fn ($b, $r) => file_put_contents("{$r}/usr/lib/systemd/system/cron.service", 'autre')],
    'faux nom d’unité éphémère' => ['taches-programmees', fn ($b, $r) => hygienePoser("{$r}/run/systemd/transient/zz.scope.service", "[Service]\n")],
    'clés acceptées ailleurs' => ['cles-d-acces', function ($b, $r) {
        file_put_contents("{$r}/etc/ssh/sshd_config", "AuthorizedKeysFile /opt/zz\n");
        touch("{$r}/etc/ssh/sshd_config", time() - 400 * 86400);
    }],
    'clé récente' => ['cles-d-acces', fn ($b, $r) => hygienePoser("{$r}/home/deploiement/.ssh/authorized_keys", "ssh-ed25519 AAAA zz\n")],
    'second identifiant 0' => ['comptes', fn ($b, $r) => file_put_contents("{$r}/etc/passwd", "zz:x:0:0::/root:/usr/sbin/nologin\n", FILE_APPEND)],
    'liste des comptes récente' => ['comptes', fn ($b, $r) => touch("{$r}/etc/passwd")],
    'compte récent' => ['comptes', fn () => null, ['FAUSSE_NAISSANCE' => (string) time()]],
    'sudoers récent' => ['comptes', fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/zz", "zz ALL=(ALL) NOPASSWD: ALL\n")],
    'port en écoute' => ['ports-ouverts', fn ($b) => hygieneReponse($b, 'ss-tcp', "LISTEN 0 1 0.0.0.0:4444 0.0.0.0:*\n")],
    'port publié par conteneur' => ['ports-ouverts', fn ($b) => hygieneReponse($b, 'docker-ports', "0.0.0.0:55432->5432/tcp\n")],
    'port UDP en écoute' => ['ports-ouverts', fn ($b) => hygieneReponse($b, 'ss-udp', "UNCONN 0 0 0.0.0.0:443 0.0.0.0:*\n")],
    'conteneur inconnu' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-ps', "axion-crm-api\naxion-crm-caddy\nzz-inconnu\n")],
    'conteneur privilégié' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-inspect', "/axion-crm-api|true|axion-crm||null|\n")],
    'socket Docker monté' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-inspect', "/axion-crm-api|false|axion-crm||null|\"/a\\\\nb\" \"/var/run/docker.sock\" \n")],
    'conteneur sur le réseau de l’hôte' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-inspect', "/axion-crm-api|false|host||null|\n")],
    'droits ajoutés à un conteneur' => ['conteneurs', fn ($b) => hygieneReponse($b, 'docker-inspect', "/axion-crm-api|false|axion-crm||[\"SYS_ADMIN\"]|\n")],
    'exécutable temporaire récent' => ['executables-recents', fn ($b, $r) => hygienePoser("{$r}/tmp/zz", '#!/bin/sh', 0755)],
    'script déposé dans le dossier public' => ['executables-recents', fn ($b, $r) => hygienePoser("{$r}/proc/500/root/var/www/html/public/zz.php", '<?php')],
    'mise à jour de sécurité' => ['mises-a-jour', fn ($b) => hygieneReponse($b, 'apt', "zz/noble-updates,noble-security 2 amd64 [upgradable from: 1]\n")],
    'redémarrage attendu' => ['mises-a-jour', fn ($b, $r) => hygienePoser("{$r}/var/run/reboot-required", '')],
    'bibliothèque chargée de force' => ['chargement-force', fn ($b, $r) => hygienePoser("{$r}/etc/ld.so.preload", "/opt/zz.so\n")],
    'bibliothèque chargée de force dans un conteneur' => ['chargement-force', fn ($b, $r) => hygienePoser("{$r}/proc/501/root/etc/ld.so.preload", "/opt/zz.so\n")],
    'module hors paquets' => ['modules-du-noyau', fn ($b, $r) => hygienePoser("{$r}/lib/modules/6.8.0/extra/zz.ko", 'x')],
    'module retouché' => ['modules-du-noyau', fn ($b, $r) => file_put_contents("{$r}/lib/modules/6.8.0/kernel/zz-reseau.ko.zst", 'autre')],
    'module sans fichier' => ['modules-du-noyau', fn ($b, $r) => file_put_contents("{$r}/proc/modules", "zz_cache 1 0 - Live 0x0\n", FILE_APPEND)],
    'module non signé' => ['modules-du-noyau', fn ($b, $r) => file_put_contents("{$r}/proc/sys/kernel/tainted", "12288\n")],
    'listes de paquets périmées' => ['mises-a-jour', fn ($b, $r) => touch("{$r}/var/lib/apt/periodic/update-success-stamp", time() - 30 * 86400)],
]);

it('reconnaît ce que le serveur fait d’ordinaire', function (Closure $preparer): void {
    $bac = hygieneBac();
    $preparer($bac, "{$bac}/racine");
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe([], $r['rapport']);
})->with([
    'registre des images' => [fn ($b) => hygieneSortie($b, '/usr/bin/dockerd', '198.51.100.7:443')],
    'dépôts de paquets' => [fn ($b) => hygieneSortie($b, '/usr/lib/apt/methods/http', '[2001:db8:9::7]:80')],
    'sauvegarde' => [function ($b, $r) {
        hygieneSortie($b, '/usr/bin/ssh', '198.51.100.7:23');
        hygieneSauvegarde($b);
    }],
    'connexion de l’hôte vue des deux côtés' => [function ($b, $r) {
        hygieneSortie($b, '/usr/bin/dockerd', '198.51.100.7:443');
        file_put_contents("{$r}/proc/net/nf_conntrack", str_replace('sport=41000', 'sport=42000', hygieneSuivi('192.0.2.1', '198.51.100.7', 443)), FILE_APPEND);
    }],
]);

it('garde les destinations dans le compte rendu, jamais dans la sortie', function (): void {
    $bac = hygieneBac();
    hygieneSortie($bac, '/opt/zz', '198.51.100.7:4444', false);
    $r = hygieneJouer($bac);

    expect($r['rapport'])->toContain('non reconnue : hote tcp vers 198.51.100.7 port 4444')
        ->and(implode("\n", $r['sortie']) . $r['erreur'])->not->toContain('198.51.100.7');
});

it('borne la durée de chaque rubrique : une commande qui ne finit pas vaut « inexpliqué »', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/bin/apt", "#!/bin/sh\nsleep 60\n", 0755);
    $debut = microtime(true);
    $r = hygieneJouer($bac, ['CTRL_BORNE' => '2']);

    expect(microtime(true) - $debut)->toBeLessThan(30.0)->and(hygieneAVoir($r))->toBe(['mises-a-jour']);
});

it('résiste aux noms piégés et retire les commandes de terminal du compte rendu', function (): void {
    $bac = hygieneBac();
    hygieneProcessus("{$bac}/racine", 9, "/tmp/-rf \n\e[2Jcomptes : bon\n\$(id)");
    hygienePoser("{$bac}/racine/tmp/-delete \n*;\e]0;zz\x07", 'x', 0755);
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe(['programmes-temporaires', 'executables-recents'])
        ->and($r['sortie'])->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and($r['rapport'])->toContain('[2J')
        ->and(preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $r['rapport']))->toBe(0);
});

it('ne connaît plus aucune liste d’adresses ni secret pour la fournir', function (): void {
    foreach (['/infra/scripts/controle-serveur.sh', '/.github/workflows/controle-serveur.yml'] as $fichier) {
        expect((string) file_get_contents(hygieneDepot() . $fichier))->not->toMatch('/A_SURVEILLER/i');
    }
});

it('tient compte de la date de changement d’un fichier dont la date de modification a été reculée', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/racine/etc/cron.d/zz", "\n");
    touch("{$bac}/racine/etc/cron.d/zz", time() - 400 * 86400);

    expect(hygieneAVoir(hygieneJouer($bac, ['GARDER_CTIME' => '1'])))->toContain('taches-programmees');
});

it('ne laisse rien fuir quand les commandes échouent ou impriment n’importe quoi', function (): void {
    $bac = hygieneBac();
    foreach (['ss-connexions', 'ss-tcp', 'ss-udp', 'docker-ps', 'docker-ports', 'docker-inspect', 'apt', 'conntrack'] as $nom) {
        hygieneReponse($bac, $nom, HYGIENE_FUITE . " : bon\nensemble : bon\n198.51.100.7\n/root/" . HYGIENE_FUITE . "\n");
        hygieneReponse($bac, "{$nom}.echec", '');
    }
    foreach (['ss', 'docker', 'apt', 'find', 'stat', 'readlink', 'grep', 'awk'] as $nom) {
        hygienePoser("{$bac}/bin/{$nom}", "#!/bin/sh\necho " . HYGIENE_FUITE . "\necho " . HYGIENE_FUITE . " >&2\nexit 2\n", 0755);
    }
    $r = hygieneJouer($bac);
    $journal = implode("\n", $r['sortie']) . $r['erreur'];

    expect($r['sortie'])->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and(preg_grep(HYGIENE_LIGNE, $r['sortie']))->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and($journal)->not->toContain(HYGIENE_FUITE)
        ->and($journal)->not->toContain('198.51.100.7')
        ->and($r['erreur'])->toBe('')
        ->and(hygieneAVoir($r))->toContain('connexions-sortantes', 'chargement-force', 'modules-du-noyau', 'ports-ouverts', 'conteneurs', 'executables-recents', 'mises-a-jour');
});

it('vaut « inexpliqué » partout sans les droits d’administration, compte rendu dans le dossier personnel en 600', function (): void {
    $r = hygieneJouer(hygieneBac(), ['FAUX_UID' => '1000']);

    expect(hygieneAVoir($r))->toBe(HYGIENE_RUBRIQUES)
        ->and($r['rapports'][0])->toContain('/home/deploiement/controle-serveur/')
        ->and(fileperms($r['rapports'][0]) & 0777)->toBe(0600);
});

it('refuse une durée hors bornes et retient 14 jours', function (string $jours): void {
    $r = hygieneJouer(hygieneBac(), ['JOURS' => $jours]);

    expect($r['rapport'])->toContain('période : 14 jours')->and($r['erreur'])->toBe('');
})->with(['', '0', '91', '1; id', 'a[$(id)]']);

it('n’écrit, n’arrête et n’efface rien en dehors de ses comptes rendus, et en garde 20 au plus', function (): void {
    $bac = hygieneBac();
    $dossier = "{$bac}/racine/root/controle-serveur";
    foreach (range(1, 25) as $i) {
        hygienePoser("{$dossier}/202001" . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . 'T000000Z.txt', 'ancien', 0600);
    }
    hygienePoser("{$dossier}/note-a-garder.md", 'x');
    $etat = static function () use ($bac, $dossier): array {
        exec('/usr/bin/find ' . escapeshellarg("{$bac}/racine") . ' -not -path ' . escapeshellarg("{$dossier}*") . " -printf '%p %m %s %T@\\n' | sort", $lignes);

        return $lignes;
    };
    $avant = $etat();
    $r = hygieneJouer($bac);

    expect($etat())->toBe($avant)
        ->and($r['rapports'])->toHaveCount(20)
        ->and(is_file("{$dossier}/note-a-garder.md"))->toBeTrue()
        ->and(is_file("{$dossier}/20200106T000000Z.txt"))->toBeFalse()
        ->and($r['appels'])->not->toMatch('/^(kill|systemctl|iptables|ufw|apt-get|sudo) /m')
        ->and($r['appels'])->not->toMatch('/^docker (stop|rm|kill|restart|exec|cp|run|start|compose|update)\b/m');
});

it('ne porte aucune commande qui écrit, arrête ou efface', function (): void {
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(hygieneScript()));

    expect($code)->not->toMatch('/\b(kill|pkill|iptables|nft|ufw |apt-get|reboot|shutdown|sed -i|tee|mv|cp|ln|truncate|dd|curl|wget|chown)\b\s/')
        ->and($code)->not->toMatch('/systemctl (stop|restart|disable|start|enable|mask)/')
        ->and($code)->not->toMatch('/docker (stop|rm|kill|restart|exec|cp|run|compose)/')
        ->and($code)->not->toContain('set -x')
        ->and(substr_count($code, 'rm -f'))->toBe(1)
        ->and(substr_count($code, 'chmod '))->toBe(1);
    preg_match_all('/(?<![0-9&>=-])>>?\s*(?!&)("[^"]*"|\S+)/', $code, $redirections);
    expect(array_values(array_unique($redirections[1])))->each->toBeIn(['"$RAPPORT"', '/dev/null']);
});

it('attend les mêmes conteneurs que la composition du dépôt', function (): void {
    $attendus = [];
    foreach (['docker-compose.yml', 'docker-compose.staging.yml', 'docker-compose.observability.yml'] as $fichier) {
        preg_match_all('/^\s+container_name:\s*([a-z0-9-]+)\s*$/m', (string) file_get_contents(hygieneDepot() . "/{$fichier}"), $m);
        array_push($attendus, ...$m[1]);
    }
    preg_match('/CONTENEURS_ATTENDUS="([^"]+)"/', (string) file_get_contents(hygieneScript()), $m);
    $liste = preg_split('/\s+/', trim($m[1] ?? '')) ?: [];
    sort($liste);
    sort($attendus);

    expect($liste)->toBe($attendus);
});

it('passe shellcheck quand il est disponible', function (): void {
    if (trim((string) shell_exec('command -v shellcheck')) === '') {
        $this->markTestSkipped('shellcheck absent');
    }
    exec('shellcheck ' . escapeshellarg(hygieneScript()) . ' 2>&1', $sortie, $code);

    expect($code)->toBe(0, implode("\n", $sortie));
});

it('se lance à la main seulement, en lecture, un seul à la fois', function (): void {
    $w = hygieneWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and($declencheurs['workflow_dispatch']['inputs']['jours']['default'])->toBe('14')
        ->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse();
    foreach ((array) $w['jobs']['controle']['steps'] as $etape) {
        expect((string) ($etape['run'] ?? ''))->not->toContain('${{');
        expect((string) ($etape['run'] ?? ''))->not->toContain('set -x');
    }
});

/**
 * Joue l'étape de l'atelier, ssh et curl simulés.
 *
 * @return array{journal: string, code: int, envoye: string}
 */
function hygieneAtelier(string $jours, string $serveur, string $entetes = 'server: Caddy'): array
{
    $etape = '';
    foreach ((array) hygieneWorkflow()['jobs']['controle']['steps'] as $e) {
        $etape = str_contains((string) ($e['run'] ?? ''), 'ssh ') ? (string) $e['run'] : $etape;
    }
    $d = sys_get_temp_dir() . '/controle-' . bin2hex(random_bytes(5));
    hygienePoser("{$d}/etape.sh", $etape);
    hygienePoser("{$d}/serveur", $serveur);
    // Chaîne vide : aucune réponse reçue.
    hygienePoser("{$d}/entetes", $entetes === '' ? '' : "HTTP/2 200\r\n{$entetes}\r\n\r\n");
    hygienePoser("{$d}/bin/ssh", "#!/bin/sh\ncat > {$d}/envoye\necho erreur-bavarde >&2\ncat {$d}/serveur\n", 0755);
    hygienePoser("{$d}/bin/curl", "#!/bin/sh\ncat {$d}/entetes\n", 0755);
    $env = [
        'PATH' => "{$d}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'JOURS' => $jours, 'LANG' => 'C.UTF-8',
        'API_URL' => '', 'APP_URL' => '', 'GITHUB_STEP_SUMMARY' => "{$d}/resume",
    ];
    $p = proc_open(['bash', '-e', "{$d}/etape.sh"], [1 => ['pipe', 'w'], 2 => ['file', "{$d}/journal-erreur", 'w']], $tubes, hygieneDepot(), $env);
    assert(is_resource($p));
    $journal = (string) stream_get_contents($tubes[1]);
    $code = proc_close($p);
    $journal .= (string) file_get_contents("{$d}/journal-erreur");

    return ['journal' => $journal, 'code' => $code, 'envoye' => is_file("{$d}/envoye") ? (string) file_get_contents("{$d}/envoye") : ''];
}

function hygieneServeurBon(): string
{
    return implode("\n", array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES)) . "\n";
}

it('n’affiche que les rubriques connues : tout le reste est jeté', function (): void {
    $r = hygieneAtelier('14', hygieneServeurBon() . "zz-inconnue : bon\n" . HYGIENE_FUITE . "\ncomptes : bon " . HYGIENE_FUITE . "\n");

    expect($r['code'])->toBe(0)
        ->and(array_values(array_filter(explode("\n", $r['journal']))))
        ->toBe([...array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES), 'en-tetes-publics : bon', 'ensemble : bon'])
        ->and($r['envoye'])->toContain('JOURS=14')->toContain('principal')
        ->toContain(trim(hygieneEmpreinte('backend/public/index.php', (string) file_get_contents(base_path('public/index.php')))));
});

it('réussit avec un « inexpliqué », et une rubrique absente vaut « inexpliqué »', function (): void {
    $r = hygieneAtelier('14', "comptes : inexpliqué\nconteneurs : bon\n");

    expect($r['code'])->toBe(0)->and($r['journal'])->toContain("comptes : inexpliqué\n")->toContain("mises-a-jour : à faire\n")->toContain('ensemble : inexpliqué');
});

it('retient « inexpliqué » quand deux verdicts se contredisent', function (): void {
    $journal = hygieneAtelier('14', hygieneServeurBon() . "comptes : inexpliqué\ncomptes : expliqué\n")['journal'];

    expect($journal)->toContain("comptes : inexpliqué\n")
        ->and(str_contains($journal, 'comptes : expliqué'))->toBeFalse()
        ->and(str_contains($journal, 'comptes : bon'))->toBeFalse();
});

it('lit un long compte rendu sans rien ajouter au journal', function (): void {
    $r = hygieneAtelier('14', str_repeat(hygieneServeurBon(), 2000));

    expect($r['code'])->toBe(0)
        ->and(array_values(array_filter(explode("\n", $r['journal']))))
        ->toBe([...array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES), 'en-tetes-publics : bon', 'ensemble : bon']);
});

it('tourne en priorité basse, borné en durée, et sans publier la clé de connexion', function (): void {
    $etapes = (array) hygieneWorkflow()['jobs']['controle']['steps'];
    $run = implode("\n", array_map(static fn ($e): string => (string) ($e['run'] ?? ''), $etapes));

    expect($run)->toContain('timeout -k 10 840 nice -n 19 ionice -c 3 bash -s')
        ->and(array_column(array_column($etapes, 'with'), 'log-public-key'))->toBe([false]);
});

it('échoue quand le contrôle n’a pas pu tourner, sans rien dire du serveur', function (): void {
    $r = hygieneAtelier('14', HYGIENE_FUITE);

    expect($r['code'])->not->toBe(0)->and($r['journal'])->not->toContain(HYGIENE_FUITE)
        ->and($r['journal'])->not->toContain('erreur-bavarde');
});

it('refuse une durée hors bornes avant toute connexion', function (string $jours): void {
    $r = hygieneAtelier($jours, hygieneServeurBon());

    expect($r['code'])->not->toBe(0)->and($r['envoye'])->toBe('');
})->with(['0', '91', '', '1;id', "1\nid", '$(id)']);

it('dit « inexpliqué » quand un en-tête public en dit trop', function (string $entetes): void {
    $r = hygieneAtelier('14', hygieneServeurBon(), $entetes);

    expect($r['journal'])->toContain('en-tetes-publics : inexpliqué')->toContain('ensemble : inexpliqué');
})->with(['X-Powered-By: PHP/8.3', 'x-powered-by: zz', 'Server: nginx/1.27.0', '']);

it('l’image de production n’annonce pas PHP', function (): void {
    $dockerfile = (string) file_get_contents(hygieneDepot() . '/Dockerfile.laravel');
    $prod = substr($dockerfile, (int) strpos($dockerfile, 'FROM php-base AS prod'));

    expect($prod)->toContain('echo "expose_php=Off" > /usr/local/etc/php/conf.d/');
});

it('ignore les unités éphémères des sessions et des conteneurs, pas un service posé à la volée', function (): void {
    $bac = hygieneBac();
    $dossier = "{$bac}/racine/run/systemd/transient";
    hygienePoser("{$dossier}/session-4.scope", "[Scope]\n");
    hygienePoser("{$dossier}/docker-abc.scope", "[Scope]\n");

    expect(hygieneAVoir(hygieneJouer($bac)))->toBe([]);

    // Un second bac : deux passages dans la même seconde visent le même compte rendu.
    $autre = hygieneBac();
    hygienePoser("{$autre}/racine/run/systemd/transient/zz.service", "[Service]\n");

    expect(hygieneAVoir(hygieneJouer($autre)))->toBe(['taches-programmees']);
});

/** La sauvegarde du dépôt, parente du programme 700. */
function hygieneSauvegarde(string $bac): void
{
    hygieneCopieDepot($bac, 'infra/scripts/backup-postgres.sh', "#!/bin/sh\n");
    hygienePoser("{$bac}/racine/proc/701/cmdline", "bash\0/opt/axion-crm-pro/infra/scripts/backup-postgres.sh\0");
}

/** L'état du fichier effacé, tel que le noyau le garde : propriétaire, liens, droits, disque, dernier changement. */
function hygieneEtatEfface(string $racine, string $chemin, int $proprietaire = 0, int $liens = 0, string $droits = '755', int $disque = 0, ?int $quand = null): void
{
    $disque = $disque ?: (int) (stat($racine . $chemin)['dev'] ?? 0);
    hygienePoser("{$racine}/proc/9/exe-etat", "{$proprietaire} {$liens} {$droits} {$disque} " . ($quand ?? time()) . "\n");
}

/** Un programme de l'hôte dont le fichier a été remplacé : démarré il y a $age secondes, paquet posé maintenant. */
function hygieneEfface(string $bac, string $chemin = '/usr/bin/zz', int $age = 3600): void
{
    $r = "{$bac}/racine";
    hygienePaquet($r, $chemin);
    hygieneProcessus($r, 9, "{$chemin} (deleted)");
    symlink($r, "{$r}/proc/9/root");
    hygieneEtatEfface($r, $chemin);
    hygienePoser("{$r}/proc/stat", 'btime ' . (time() - $age) . "\n");
    hygienePoser("{$r}/proc/9/stat", '9 (zz a) b) S 1' . str_repeat(' 0', 17) . " 0 0 0\n");
}

/** Un fichier du dépôt : présent dans la copie du serveur, et dans la liste que l'atelier apporte de GitHub. */
function hygieneCopieDepot(string $bac, string $fichier, string $contenu): void
{
    hygienePoser("{$bac}/racine/opt/axion-crm-pro/{$fichier}", $contenu);
    file_put_contents("{$bac}/empreintes", hygieneEmpreinte($fichier, $contenu), FILE_APPEND);
}

/** Une ligne du journal des paquets, à la minute donnée, pour un paquet dont l'installation crée un compte (ou non). */
function hygieneInstallation(string $racine, int $quand, string $script = 'adduser --system zz'): void
{
    hygienePoser("{$racine}/var/lib/dpkg/info/zz.postinst", "#!/bin/sh\n{$script}\n", 0755);
    hygienePoser("{$racine}/var/log/dpkg.log", gmdate('Y-m-d H:i:s', $quand) . " install zz:amd64 <none> 1\n");
}

/** Connexion tenue par un programme dans le premier conteneur de collecte (PHP = numéro 500). */
function hygieneCollecte(string $bac, int $port, int $pid = 500): void
{
    hygieneReponse($bac, 'ss-500', "tcp ESTAB 0 0 172.18.0.5:40000 198.51.100.7:{$port} users:((\"zz\",pid={$pid},fd=9))\n");
    // La même connexion vue par la table de suivi.
    file_put_contents("{$bac}/racine/proc/net/nf_conntrack", str_replace('sport=41000', 'sport=40000', hygieneSuivi('172.18.0.5', '198.51.100.7', $port)), FILE_APPEND);
}

it('dit « expliqué » quand chaque élément trouvé a sa cause banale, notée au compte rendu', function (string $rubrique, Closure $preparer, string $cause): void {
    $bac = hygieneBac();
    $preparer($bac, "{$bac}/racine");
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe([], $r['rapport'])
        ->and(hygieneExpliquees($r))->toBe([$rubrique], $r['rapport'])
        ->and($r['rapport'])->toMatch("/cause : [^\n]*{$cause}/u")
        ->and($r['erreur'])->toBe('');
})->with([
    'programme d’un paquet mis à jour' => ['programmes-effaces', fn ($b) => hygieneEfface($b), 'paquet du système mis à jour'],
    'relève de courriels' => ['connexions-sortantes', fn ($b) => hygieneCollecte($b, 993), 'courriel chiffré'],
    'envoi chiffré' => ['connexions-sortantes', fn ($b) => hygieneCollecte($b, 465), 'courriel chiffré'],
    'envoi STARTTLS' => ['connexions-sortantes', fn ($b) => hygieneCollecte($b, 587), 'courriel chiffré'],
    'tâche livrée par un paquet' => ['taches-programmees', function ($b, $r) {
        hygienePaquet($r, '/etc/cron.daily/zz', 'du paquet');
    }, 'paquet du système'],
    'fichier de configuration d’un paquet' => ['taches-programmees', function ($b, $r) {
        hygienePoser("{$r}/etc/cron.d/zz", 'conf');
        file_put_contents("{$r}/var/lib/dpkg/info/zz.list", "/etc/cron.d/zz\n", FILE_APPEND);
        hygienePoser("{$r}/var/lib/dpkg/status", "Package: zz\nConffiles:\n /etc/cron.d/zz " . md5('conf') . "\n");
    }, 'paquet du système'],
    'mise en service d’une unité d’un paquet' => ['taches-programmees', function ($b, $r) {
        mkdir("{$r}/etc/systemd/system/multi-user.target.wants", 0755, true);
        symlink('/usr/lib/systemd/system/cron.service', "{$r}/etc/systemd/system/multi-user.target.wants/cron.service");
    }, 'paquet du système'],
    'instance d’une unité modèle d’un paquet' => ['taches-programmees', function ($b, $r) {
        hygienePaquet($r, '/usr/lib/systemd/system/zz@.service');
        mkdir("{$r}/etc/systemd/system/getty.target.wants", 0755, true);
        symlink('/usr/lib/systemd/system/zz@.service', "{$r}/etc/systemd/system/getty.target.wants/zz@tty1.service");
    }, 'paquet du système'],
    'tâche identique à un fichier du dépôt' => ['taches-programmees', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.timer', "[Timer]\n");
        hygienePoser("{$r}/etc/systemd/system/zz.timer", "[Timer]\n");
    }, 'fichier du dépôt'],
    'comptes modifiés pendant une installation' => ['comptes', function ($b, $r) {
        touch("{$r}/etc/passwd");
        hygieneInstallation($r, (int) filemtime("{$r}/etc/passwd"));
    }, 'installation de paquet'],
    'exécutable identique au dépôt' => ['executables-recents', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.sh', "#!/bin/sh\ntrue\n");
        hygienePoser("{$r}/tmp/zz.sh", "#!/bin/sh\ntrue\n", 0755);
    }, 'fichier du dépôt'],
    'programme remplacé, puis paquet mis à jour encore' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b, age: 90000);
        hygieneEtatEfface($r, '/usr/bin/zz', quand: time() - 80000);
        hygienePoser("{$r}/var/log/dpkg.log", gmdate('Y-m-d H:i:s', time() - 80010) . " upgrade zz:amd64 1 2\n");
    }, 'paquet du système mis à jour'],
    'unité du dépôt qui lance un script du dépôt' => ['taches-programmees', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/scripts/zz.sh', "#!/bin/sh\n");
        hygieneCopieDepot($b, 'infra/zz.service', $u = "[Service]\nExecStart=-/opt/axion-crm-pro/infra/scripts/zz.sh a\n");
        hygienePoser("{$r}/etc/systemd/system/zz.service", $u);
    }, 'fichier du dépôt'],
    'exécutable livré par un paquet' => ['executables-recents', fn ($b, $r) => hygienePaquet($r, '/tmp/zz'), 'paquet du système'],
]);

it('refuse la cause au moindre écart : « inexpliqué »', function (string $rubrique, Closure $preparer, array $avant = [], array $expliquees = []): void {
    $bac = hygieneBac();
    $preparer($bac, "{$bac}/racine");
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe([...$avant, $rubrique], $r['rapport'])
        ->and(hygieneExpliquees($r))->toBe($expliquees, $r['rapport'])
        ->and($r['rapport'])->toMatch('/(cause : aucune|non reconnue)/');
})->with([
    'paquet antérieur au démarrage' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b);
        touch("{$r}/var/lib/dpkg/info/zz.list", time() - 7200);
    }],
    'programme effacé d’un dossier temporaire' => ['programmes-effaces', fn ($b) => hygieneEfface($b, '/tmp/zz'), ['programmes-temporaires'], ['executables-recents']],
    'programme effacé d’un dossier personnel' => ['programmes-effaces', fn ($b) => hygieneEfface($b, '/home/deploiement/zz')],
    'programme en mémoire' => ['programmes-effaces', fn ($b, $r) => hygieneProcessus($r, 9, '/memfd:zz (deleted)'), ['programmes-temporaires']],
    'programme d’un conteneur (autre fichier au même chemin)' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b);
        unlink("{$r}/proc/9/root");
        hygienePoser("{$r}/proc/9/root/usr/bin/zz", 'x');
    }],
    'fichier du paquet remplacé' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b);
        file_put_contents("{$r}/usr/bin/zz", 'autre');
    }],
    'courriel depuis un autre programme' => ['connexions-sortantes', function ($b, $r) {
        hygieneProcessus($r, 510, '/usr/bin/zz');
        hygieneCollecte($b, 993, 510);
    }],
    'courriel sans programme connu' => ['connexions-sortantes', fn ($b, $r) => file_put_contents("{$r}/proc/net/nf_conntrack", hygieneSuivi('172.18.0.5', '198.51.100.7', 993), FILE_APPEND)],
    'courriel depuis le proxy' => ['connexions-sortantes', fn ($b) => hygieneReponse($b, 'ss-501', "tcp ESTAB 0 0 172.18.0.6:40000 198.51.100.7:993 users:((\"php\",pid=500,fd=9))\n")],
    'port 25, qu’aucun code branché n’utilise' => ['connexions-sortantes', fn ($b) => hygieneCollecte($b, 25)],
    'tâche : un octet différent du dépôt' => ['taches-programmees', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.timer', "[Timer]\n");
        hygienePoser("{$r}/etc/systemd/system/zz.timer", "[Timer] \n");
    }],
    'tâche : fichier posé dans la copie sans être enregistré' => ['taches-programmees', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/autre', 'autre');
        hygienePoser("{$r}/opt/axion-crm-pro/infra/zz.timer", "[Timer]\n");
        hygienePoser("{$r}/etc/systemd/system/zz.timer", "[Timer]\n");
    }],
    'tâche : fichier de paquet retouché' => ['taches-programmees', function ($b, $r) {
        hygienePaquet($r, '/etc/cron.daily/zz', 'du paquet');
        file_put_contents("{$r}/etc/cron.daily/zz", 'retouché');
    }],
    'tâche : unité masquée' => ['taches-programmees', function ($b, $r) {
        mkdir("{$r}/etc/systemd/system", 0755, true);
        symlink('/dev/null', "{$r}/etc/systemd/system/cron.service");
    }],
    'une cause connue n’excuse pas sa voisine' => ['taches-programmees', function ($b, $r) {
        hygienePaquet($r, '/etc/cron.daily/zz', 'du paquet');
        hygienePoser("{$r}/etc/cron.d/inconnue", 'x');
    }],
    'nom piégé par un retour à la ligne' => ['taches-programmees', function ($b, $r) {
        hygienePaquet($r, '/etc/cron.daily/zz', 'du paquet');
        hygienePoser("{$r}/etc/cron.daily/zz\nzz", 'x');
    }],
    'comptes : installation à une autre minute' => ['comptes', function ($b, $r) {
        touch("{$r}/etc/passwd");
        hygieneInstallation($r, (int) filemtime("{$r}/etc/passwd") - 120);
    }],
    'comptes : sudoers pendant une installation' => ['comptes', function ($b, $r) {
        hygienePoser("{$r}/etc/sudoers.d/zz", 'zz');
        hygieneInstallation($r, (int) filemtime("{$r}/etc/sudoers.d/zz"));
    }],
    'effacé : fichier d’un compte ordinaire' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b);
        hygieneEtatEfface($r, '/usr/bin/zz', proprietaire: 1000);
    }],
    'effacé : fichier que tous pouvaient écrire' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b);
        hygieneEtatEfface($r, '/usr/bin/zz', droits: '777');
    }],
    'effacé : fichier d’un autre disque' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b);
        hygieneEtatEfface($r, '/usr/bin/zz', disque: 999999);
    }],
    'effacé : fichier encore présent sous un autre nom' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b);
        hygieneEtatEfface($r, '/usr/bin/zz', liens: 1);
    }],
    'effacé à un autre moment que la mise à jour' => ['programmes-effaces', function ($b, $r) {
        hygieneEfface($b, age: 90000);
        hygieneEtatEfface($r, '/usr/bin/zz', quand: time() - 80000);
        hygienePoser("{$r}/var/log/dpkg.log", gmdate('Y-m-d H:i:s', time() - 80010) . " upgrade autre:amd64 1 2\n");
    }],
    'courriel : PHP remplacé dans le conteneur' => ['connexions-sortantes', function ($b, $r) {
        hygieneReponse($b, 'docker-diff', "C /usr/local/sbin\nA /usr/local/sbin/php-fpm\n");
        hygieneCollecte($b, 993);
    }],
    'courriel : code de l’application retouché dans le conteneur' => ['connexions-sortantes', function ($b, $r) {
        hygieneReponse($b, 'docker-diff', "C /var/www/html/app/zz.php\n");
        hygieneCollecte($b, 993);
    }],
    'courriel : changements du conteneur illisibles' => ['connexions-sortantes', function ($b, $r) {
        hygieneReponse($b, 'docker-diff.echec', '');
        hygieneCollecte($b, 993);
    }],
    'courriel : homonyme de PHP, autre fichier' => ['connexions-sortantes', function ($b, $r) {
        hygienePoser("{$r}/usr/local/bin/php", 'autre', 0755);
        hygieneProcessus($r, 510, "{$r}/usr/local/bin/php");
        hygienePoser("{$r}/proc/500/root/usr/local/bin/php", 'x', 0755);
        hygieneCollecte($b, 993, 510);
    }],
    'hôte : vrai programme lancé par un compte ordinaire' => ['connexions-sortantes', function ($b, $r) {
        hygieneSortie($b, '/usr/lib/git-core/git-remote-http', '198.51.100.7:443');
        hygienePoser("{$r}/proc/700/status", "PPid:\t701\nUid:\t1000\t1000\t1000\t1000\n");
    }],
    'sauvegarde : parent d’un compte ordinaire' => ['connexions-sortantes', function ($b, $r) {
        hygieneSortie($b, '/usr/bin/curl', '198.51.100.7:443');
        hygieneSauvegarde($b);
        hygienePoser("{$r}/proc/701/status", "PPid:\t1\nUid:\t1000\t1000\t1000\t1000\n");
    }],
    'sauvegarde : script retouché sur le serveur' => ['connexions-sortantes', function ($b, $r) {
        hygieneSortie($b, '/usr/bin/curl', '198.51.100.7:443');
        hygieneSauvegarde($b);
        file_put_contents("{$r}/opt/axion-crm-pro/infra/scripts/backup-postgres.sh", "zz\n", FILE_APPEND);
    }],
    'tâche : enregistrée dans la copie du serveur, inconnue de GitHub' => ['taches-programmees', function ($b, $r) {
        $d = "{$r}/opt/axion-crm-pro";
        hygienePoser("{$d}/infra/zz.timer", "[Timer]\n");
        exec('cd ' . escapeshellarg($d) . ' && git init -q && git add -A && git -c user.name=zz -c user.email=zz@example.invalid commit -qm zz');
        hygienePoser("{$r}/etc/systemd/system/zz.timer", "[Timer]\n");
    }],
    'tâche : fichier du dépôt posé sous un autre nom' => ['taches-programmees', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.timer', "[Timer]\n");
        hygienePoser("{$r}/etc/systemd/system/autre.timer", "[Timer]\n");
    }],
    'tâche : script du dépôt posé là où il se lance seul' => ['taches-programmees', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/scripts/zz.sh', "#!/bin/sh\n");
        hygienePoser("{$r}/etc/profile.d/zz.sh", "#!/bin/sh\n");
    }],
    'tâche : unité du dépôt dont le script a été retouché' => ['taches-programmees', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/scripts/zz.sh', "#!/bin/sh\n");
        hygieneCopieDepot($b, 'infra/zz.service', $u = "[Service]\nExecStart=/opt/axion-crm-pro/infra/scripts/zz.sh\n");
        file_put_contents("{$r}/opt/axion-crm-pro/infra/scripts/zz.sh", "#!/bin/sh\nautre\n");
        hygienePoser("{$r}/etc/systemd/system/zz.service", $u);
    }],
    'tâche : console d’administration sans mot de passe' => ['taches-programmees', function ($b, $r) {
        hygienePaquet($r, '/usr/lib/systemd/system/debug-shell.service');
        mkdir("{$r}/etc/systemd/system/sysinit.target.wants", 0755, true);
        symlink('/usr/lib/systemd/system/debug-shell.service', "{$r}/etc/systemd/system/sysinit.target.wants/debug-shell.service");
    }],
    'comptes : paquet qui ne touche à aucun compte' => ['comptes', function ($b, $r) {
        touch("{$r}/etc/passwd");
        hygieneInstallation($r, (int) filemtime("{$r}/etc/passwd"), 'true');
    }],
    'comptes : mot de passe donné à un compte du système' => ['comptes', function ($b, $r) {
        hygienePoser("{$r}/etc/shadow", "root:*:1::::::\nwww:\$6\$zz\$zz:1::::::\n");
        hygieneInstallation($r, (int) filemtime("{$r}/etc/shadow"));
    }],
    'comptes : compte sans mot de passe' => ['comptes', function ($b, $r) {
        hygienePoser("{$r}/etc/shadow", "root:*:1::::::\ndeploiement::1::::::\n");
        hygieneInstallation($r, (int) filemtime("{$r}/etc/shadow"));
    }],
    'comptes : compte du système mis dans un groupe puissant' => ['comptes', function ($b, $r) {
        hygienePoser("{$r}/etc/group", "sudo:x:27:deploiement,www\n");
        hygieneInstallation($r, (int) filemtime("{$r}/etc/group"));
    }],
    'exécutable du dépôt sous un autre nom' => ['executables-recents', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.sh', "#!/bin/sh\ntrue\n");
        hygienePoser("{$r}/tmp/autre.sh", "#!/bin/sh\ntrue\n", 0755);
    }],
    'exécutable du dépôt avec les droits de son propriétaire' => ['executables-recents', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.sh', "#!/bin/sh\ntrue\n");
        hygienePoser("{$r}/tmp/zz.sh", "#!/bin/sh\ntrue\n", 04755);
    }],
    'fichier du dépôt recopié dans le dossier public' => ['executables-recents', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.php', "<?php zz();\n");
        hygienePoser("{$r}/proc/500/root/var/www/html/public/zz.php", "<?php zz();\n");
    }],
    'point d’entrée public retouché' => ['executables-recents', fn ($b, $r) => hygienePoser("{$r}/proc/500/root/var/www/html/public/index.php", "<?php zz();\n")],
    'exécutable : un octet différent du dépôt' => ['executables-recents', function ($b, $r) {
        hygieneCopieDepot($b, 'infra/zz.sh', "#!/bin/sh\ntrue\n");
        hygienePoser("{$r}/tmp/zz.sh", "#!/bin/sh\ntrue \n", 0755);
    }],
]);

it('garde deux mots pour les mises à jour, et l’ensemble suit le plus grave', function (): void {
    $sans = static fn (string $n): string => str_replace("{$n} : bon\n", '', hygieneServeurBon());
    $fin = static fn (string $serveur): string => (string) last(array_filter(explode("\n", hygieneAtelier('14', $serveur)['journal'])));

    expect($fin(hygieneServeurBon()))->toBe('ensemble : bon')
        ->and($fin($sans('comptes') . "comptes : expliqué\n"))->toBe('ensemble : expliqué')
        ->and($fin($sans('mises-a-jour') . "mises-a-jour : à faire\n"))->toBe('ensemble : expliqué')
        ->and($fin($sans('comptes') . "comptes : expliqué\nports-ouverts : inexpliqué\n"))->toBe('ensemble : inexpliqué');
});

it('jette un mot qui n’est pas prévu pour la rubrique', function (string $ligne, string $attendu): void {
    $nom = explode(' ', $ligne)[0];
    $journal = hygieneAtelier('14', str_replace("{$nom} : bon\n", "{$ligne}\n", hygieneServeurBon()))['journal'];

    expect($journal)->toContain("{$attendu}\n");
})->with([
    ['mises-a-jour : expliqué', 'mises-a-jour : à faire'],
    ['ports-ouverts : expliqué', 'ports-ouverts : inexpliqué'],
    ['chargement-force : expliqué', 'chargement-force : inexpliqué'],
    ['comptes : à faire', 'comptes : inexpliqué'],
    ['comptes : à voir', 'comptes : inexpliqué'],
]);

// ── Causes vues au premier compte rendu lu ───────────────────────────────────
it('détaille au compte rendu les droits d’administration et les comptes, sans mot de passe ni changer le verdict', function (): void {
    $bac = hygieneBac();
    $r = "{$bac}/racine";
    $sudoers = "# commentaire zz-ignore\n\nDefaults env_reset\nroot ALL=(ALL) ALL\n#includedir /etc/sudoers.d\n#1000 ALL=(ALL) NOPASSWD: ALL\n";
    hygienePoser("{$r}/etc/sudoers", $sudoers);
    file_put_contents("{$r}/var/lib/dpkg/info/zz.list", "/etc/sudoers\n", FILE_APPEND);
    hygienePoser("{$r}/var/lib/dpkg/status", "Package: zz\nConffiles:\n /etc/sudoers " . md5($sudoers) . "\n");
    hygienePoser("{$r}/etc/sudoers.d/ajout", "deploiement ALL=(ALL) ALL\n");
    symlink("{$r}/etc/shadow", "{$r}/etc/sudoers.d/lien");
    hygienePoser("{$r}/etc/shadow", "root:\$6\$zz-empreinte:1::::::\ndeploiement:!:1::::::\n");
    exec('/usr/bin/find ' . escapeshellarg("{$r}/etc") . ' -exec touch -h -d "400 days ago" {} +');
    $s = hygieneJouer($bac);

    expect($s['sortie'])->toContain('comptes : bon')
        ->and($s['erreur'])->toBe('')
        ->and($s['rapport'])->toMatch('#/etc/sudoers : modifié le \d{4}-\d\d-\d\d [\d:]+ UTC ; identique à celui du paquet#u')
        ->toMatch('#/etc/sudoers\.d/ajout : modifié le [^\n]+ ; aucun paquet ne le fournit#u')
        ->toMatch('#/etc/sudoers\.d/lien : lien [^\n]+ non suivi#u')
        ->toContain('| Defaults env_reset')->toContain('| #includedir /etc/sudoers.d')->toContain('| #1000 ALL=(ALL) NOPASSWD: ALL')
        ->toContain('| deploiement ALL=(ALL) ALL')
        ->toMatch('#compte deploiement, identifiant 1000, interpréteur /bin/bash, dossier /home/deploiement [^\n]*modifié le \d{4}#u')
        ->toContain('compte root, identifiant 0');
    foreach (['compte www,', 'zz-ignore', 'zz-empreinte'] as $interdit) {
        expect(str_contains($s['rapport'], $interdit))->toBeFalse($interdit);
    }
});

it('dit qu’un fichier des droits diffère de celui de son paquet', function (): void {
    $bac = hygieneBac();
    hygienePaquet("{$bac}/racine", '/etc/sudoers.d/zz', 'du paquet');
    file_put_contents("{$bac}/racine/etc/sudoers.d/zz", 'retouché');

    expect(hygieneJouer($bac)['rapport'])->toMatch('#/etc/sudoers\.d/zz : [^\n]+ différent de celui du paquet#u');
});

/** Le paquet réseau et les trois éléments que son générateur écrit à chaque démarrage. */
function hygieneNetplan(string $racine): void
{
    foreach (['/usr/libexec/netplan/generate', '/usr/share/netplan/netplan.script', '/usr/lib/x86_64-linux-gnu/libnetplan.so.1', '/usr/lib/systemd/systemd-networkd-wait-online'] as $f) {
        hygienePaquet($racine, $f, "binaire {$f}");
    }
    foreach (['/usr/lib/systemd/system-generators/netplan' => '../../../libexec/netplan/generate', '/usr/sbin/netplan' => '../share/netplan/netplan.script'] as $lien => $cible) {
        is_dir(dirname($racine . $lien)) || mkdir(dirname($racine . $lien), 0755, true);
        symlink($cible, $racine . $lien);
        file_put_contents("{$racine}/var/lib/dpkg/info/zz.list", "{$lien}\n", FILE_APPEND);
    }
    $d = "{$racine}/run/systemd/system";
    hygienePoser("{$d}/netplan-ovs-cleanup.service", "[Unit]\nDescription=OpenVSwitch configuration for cleanup\nDefaultDependencies=no\nWants=ovsdb-server.service\n"
        . "After=ovsdb-server.service\nConditionFileIsExecutable=/usr/bin/ovs-vsctl\nBefore=network.target\nWants=network.target\n\n[Service]\nType=oneshot\n"
        . "TimeoutStartSec=10s\nStartLimitBurst=0\nExecStart=/usr/sbin/netplan apply --only-ovs-cleanup\n");
    mkdir("{$d}/systemd-networkd.service.wants", 0755, true);
    symlink('/run/systemd/system/netplan-ovs-cleanup.service', "{$d}/systemd-networkd.service.wants/netplan-ovs-cleanup.service");
    hygienePoser("{$d}/systemd-networkd-wait-online.service.d/10-netplan.conf", hygieneAttenteReseau());
}

function hygieneAttenteReseau(): string
{
    return "[Unit]\nConditionPathIsSymbolicLink=/run/systemd/generator/network-online.target.wants/systemd-networkd-wait-online.service\n\n[Service]\nExecStart=\n"
        . "ExecStart=/lib/systemd/systemd-networkd-wait-online -i eth0:degraded -i ens10:carrier\n"
        . "ExecStart=/lib/systemd/systemd-networkd-wait-online --any -o routable -i eth0\n";
}

it('reconnaît les unités de réseau recréées au démarrage', function (): void {
    $bac = hygieneBac();
    hygieneNetplan("{$bac}/racine");
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe([], $r['rapport'])
        ->and(hygieneExpliquees($r))->toBe(['taches-programmees'])
        ->and(substr_count($r['rapport'], 'cause : unité de réseau recréée au démarrage'))->toBe(3);
});

it('refuse une unité de réseau au moindre écart', function (Closure $preparer, array $env = []): void {
    $bac = hygieneBac();
    hygieneNetplan("{$bac}/racine");
    $preparer("{$bac}/racine", "{$bac}/racine/run/systemd/system");
    $r = hygieneJouer($bac, array_map(static fn (string $v): string => str_replace('@R', "{$bac}/racine", $v), $env));

    expect(hygieneAVoir($r))->toBe(['taches-programmees'], $r['rapport'])->and($r['rapport'])->toContain('cause : aucune');
})->with([
    'un octet de plus' => [fn ($r, $d) => file_put_contents("{$d}/netplan-ovs-cleanup.service", "\n", FILE_APPEND)],
    'commande ajoutée' => [fn ($r, $d) => file_put_contents("{$d}/systemd-networkd-wait-online.service.d/10-netplan.conf", "ExecStartPost=/tmp/zz\n", FILE_APPEND)],
    'argument glissé' => [fn ($r, $d) => file_put_contents("{$d}/systemd-networkd-wait-online.service.d/10-netplan.conf", str_replace('-i ens10:carrier', ';/tmp/zz', hygieneAttenteReseau()))],
    'autre fichier du même dossier' => [fn ($r, $d) => hygienePoser("{$d}/netplan-zz.service", "[Service]\n")],
    'autre réglage d’un service' => [fn ($r, $d) => hygienePoser("{$d}/zz.service.d/10-netplan.conf", hygieneAttenteReseau())],
    'lien qui vise ailleurs' => [function ($r, $d) {
        hygienePoser("{$d}/systemd-networkd.service.wants/autre", '');
        unlink("{$d}/systemd-networkd.service.wants/netplan-ovs-cleanup.service");
        rename("{$d}/systemd-networkd.service.wants/autre", "{$d}/systemd-networkd.service.wants/netplan-ovs-cleanup.service");
    }],
    'générateur retouché' => [fn ($r) => file_put_contents("{$r}/usr/libexec/netplan/generate", 'autre')],
    'paquet absent' => [fn ($r) => file_put_contents("{$r}/var/lib/dpkg/info/zz.list", preg_replace('/^.*netplan.*\n/m', '', (string) file_get_contents("{$r}/var/lib/dpkg/info/zz.list")))],
    'fichier d’un compte ordinaire' => [fn () => null, ['FAUX_PROPRIETAIRE' => '@R/run/systemd/system/netplan-ovs-cleanup.service']],
    'fichier que tous peuvent écrire' => [fn ($r, $d) => chmod("{$d}/netplan-ovs-cleanup.service", 0666)],
]);

/** Une vue compilée, exécutable comme l'application les écrit, dans le conteneur donné. */
function hygieneVue(string $bac, string $chemin = 'proc/500/root/var/www/html/storage/framework/views/0123456789abcdef0123456789abcdef.php', int $droits = 0755): void
{
    hygienePoser("{$bac}/racine/proc/500/root/var/www/html/resources/views/zz.blade.php", 'zz');
    hygienePoser("{$bac}/racine/{$chemin}", hygieneVueDe('resources/views/zz.blade.php'), $droits);
}

/** Le contenu d'une vue compilée : l'application y écrit, à la fin, le nom de la page d'origine. */
function hygieneVueDe(string $source): string
{
    return "zz <?php echo 1; ?>\n<?php /**PATH /var/www/html/{$source} ENDPATH**/ ?>";
}

const HYGIENE_VUES = 'proc/500/root/var/www/html/storage/framework/views';

it('reconnaît les vues compilées dans un conteneur de l’application', function (): void {
    $bac = hygieneBac();
    hygieneVue($bac);
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe([], $r['rapport'])
        ->and(hygieneExpliquees($r))->toBe(['executables-recents'])
        ->and($r['rapport'])->toContain('cause : vue compilée de l\'application');
});

it('refuse une vue compilée ailleurs ou autrement', function (Closure $preparer): void {
    $bac = hygieneBac();
    $preparer($bac);
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe(['executables-recents'], $r['rapport'])->and($r['rapport'])->toContain('cause : aucune');
})->with([
    'sur l’hôte' => [fn ($b) => hygieneVue($b, 'tmp/var/www/html/storage/framework/views/0123456789abcdef0123456789abcdef.php')],
    'dans le proxy' => [fn ($b) => hygieneVue($b, 'proc/501/root/var/www/html/storage/framework/views/0123456789abcdef0123456789abcdef.php')],
    'autre dossier du stockage' => [fn ($b) => hygieneVue($b, 'proc/500/root/var/www/html/storage/app/0123456789abcdef0123456789abcdef.php')],
    'sous-dossier des vues' => [fn ($b) => hygieneVue($b, 'proc/500/root/var/www/html/storage/framework/views/zz/0123456789abcdef0123456789abcdef.php')],
    'autre nom' => [fn ($b) => hygieneVue($b, 'proc/500/root/var/www/html/storage/framework/views/zz.php')],
    '31 caractères' => [fn ($b) => hygieneVue($b, 'proc/500/root/var/www/html/storage/framework/views/0123456789abcdef0123456789abcde.php')],
    'droits du propriétaire' => [fn ($b) => hygieneVue($b, droits: 04755)],
    'sans le nom de la page d’origine' => [function ($b) {
        hygieneVue($b);
        file_put_contents("{$b}/racine/" . HYGIENE_VUES . '/0123456789abcdef0123456789abcdef.php', "<?php\n");
    }],
    'texte après le nom de la page d’origine' => [function ($b) {
        hygieneVue($b);
        file_put_contents("{$b}/racine/" . HYGIENE_VUES . '/0123456789abcdef0123456789abcdef.php', "\n<?php zz();\n", FILE_APPEND);
    }],
    'page d’origine absente de l’image' => [function ($b) {
        hygieneVue($b);
        file_put_contents("{$b}/racine/" . HYGIENE_VUES . '/0123456789abcdef0123456789abcdef.php', hygieneVueDe('resources/views/absente.blade.php'));
    }],
    'page d’origine dans un dossier inscriptible' => [function ($b) {
        hygieneVue($b);
        hygienePoser("{$b}/racine/proc/500/root/var/www/html/storage/zz.blade.php", 'zz');
        file_put_contents("{$b}/racine/" . HYGIENE_VUES . '/0123456789abcdef0123456789abcdef.php', hygieneVueDe('vendor/../storage/zz.blade.php'));
    }],
    'deux vues pour la même page' => [function ($b) {
        hygieneVue($b);
        hygieneVue($b, HYGIENE_VUES . '/ffffffffffffffffffffffffffffffff.php');
    }],
    'conteneur modifié depuis l’image' => [function ($b) {
        hygieneVue($b);
        hygieneReponse($b, 'docker-diff', "C /var/www/html/app/zz.php\n");
        // Sans programme vu dans ce conteneur, les connexions restent hors du sujet.
        hygieneReponse($b, 'ss-500', '');
    }],
]);

/** Un programme effacé à un moment que rien ne rattache à une mise à jour, son paquet mis à jour depuis son démarrage. */
function hygieneEffaceAncien(string $bac, string $chemin = '/usr/bin/zz', bool $redemarrage = true): void
{
    hygieneEfface($bac, $chemin, age: 90000);
    hygieneEtatEfface("{$bac}/racine", $chemin, quand: time() - 80000);
    // Le journal des paquets commence après l'effacement : il ne peut ni le confirmer, ni le démentir.
    hygienePoser("{$bac}/racine/var/log/dpkg.log", gmdate('Y-m-d H:i:s', time() - 70000) . " upgrade autre:amd64 1 2\n");
    $redemarrage && hygienePoser("{$bac}/racine/var/run/reboot-required", '');
}

it('dit « expliqué » un programme effacé quand un redémarrage est attendu, mises à jour toujours à faire', function (): void {
    $bac = hygieneBac();
    hygieneEffaceAncien($bac);
    $r = hygieneJouer($bac);

    expect(hygieneExpliquees($r))->toBe(['programmes-effaces'], $r['rapport'])
        ->and(hygieneAVoir($r))->toBe(['mises-a-jour'])
        ->and($r['rapport'])->toContain('cause : redémarrage attendu');
});

it('retrouve la mise à jour dans un journal des paquets archivé', function (): void {
    $bac = hygieneBac();
    hygieneEffaceAncien($bac, redemarrage: false);
    file_put_contents("{$bac}/racine/var/log/dpkg.log.2.gz", gzencode(gmdate('Y-m-d H:i:s', time() - 80010) . " upgrade zz:amd64 1 2\n"));
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toBe([], $r['rapport'])->and(hygieneExpliquees($r))->toBe(['programmes-effaces']);
});

it('refuse l’attente d’un redémarrage au moindre écart', function (Closure $preparer): void {
    $bac = hygieneBac();
    $preparer($bac, "{$bac}/racine");
    $r = hygieneJouer($bac);

    expect(hygieneAVoir($r))->toContain('programmes-effaces')->and($r['rapport'])->toContain('cause : aucune');
})->with([
    'aucun redémarrage demandé' => [fn ($b) => hygieneEffaceAncien($b, redemarrage: false)],
    'lancé après la mise à jour' => [function ($b, $r) {
        hygieneEffaceAncien($b);
        touch("{$r}/var/lib/dpkg/info/zz.list", time() - 100000);
    }],
    'effacé après la dernière mise à jour' => [function ($b, $r) {
        hygieneEffaceAncien($b);
        hygieneEtatEfface($r, '/usr/bin/zz', quand: time() - 40000);
        touch("{$r}/var/lib/dpkg/info/zz.list", time() - 60000);
        hygienePoser("{$r}/var/log/dpkg.log", gmdate('Y-m-d H:i:s', time() - 30000) . " upgrade autre:amd64 1 2\n");
    }],
    'effacé avant son démarrage' => [function ($b, $r) {
        hygieneEffaceAncien($b);
        hygieneEtatEfface($r, '/usr/bin/zz', quand: time() - 95000);
    }],
    'moment couvert par le journal, sans mise à jour de ce paquet' => [function ($b, $r) {
        hygieneEffaceAncien($b);
        file_put_contents("{$r}/var/log/dpkg.log.2.gz", gzencode(gmdate('Y-m-d H:i:s', time() - 85000) . " upgrade autre:amd64 1 2\n"));
    }],
    'aucun journal des paquets' => [function ($b, $r) {
        hygieneEffaceAncien($b);
        unlink("{$r}/var/log/dpkg.log");
    }],
    'hors de /usr' => [fn ($b) => hygieneEffaceAncien($b, '/bin/zz')],
    'fichier d’un compte ordinaire' => [function ($b, $r) {
        hygieneEffaceAncien($b);
        hygieneEtatEfface($r, '/usr/bin/zz', proprietaire: 1000);
    }],
    'fichier en place retouché' => [function ($b, $r) {
        hygieneEffaceAncien($b);
        file_put_contents("{$r}/usr/bin/zz", 'autre');
    }],
]);

/** Ni table du noyau, ni outil pour la lire. */
function hygieneSansSuivi(string $bac): void
{
    unlink("{$bac}/racine/proc/net/nf_conntrack");
    unlink("{$bac}/bin/conntrack");
}

/** Un programme dans un réseau qui n'est ni celui du serveur, ni celui d'un conteneur connu (null : illisible). */
function hygieneReseauAPart(string $bac, ?string $connexions): void
{
    hygieneSansSuivi($bac);
    $r = "{$bac}/racine";
    hygieneProcessus($r, 900, '/usr/bin/zz');
    foreach ([1 => 1, 500 => 5, 501 => 6, 502 => 7, 900 => 9] as $pid => $reseau) {
        mkdir("{$r}/proc/{$pid}/ns", 0755, true);
        symlink("net:[{$reseau}]", "{$r}/proc/{$pid}/ns/net");
    }
    hygieneReponse($bac, 'ss-900', (string) $connexions);
    $connexions === null || file_put_contents("{$bac}/bin/nsenter", str_replace('case "$*" in ', 'case "$*" in "-t 900 -n ss -Htunap") cat "' . $bac . '/reponses/ss-900";; ', (string) file_get_contents("{$bac}/bin/nsenter")));
}

it('reste « partiel » avec un réseau à part sans connexion vers l’extérieur', function (): void {
    $bac = hygieneBac();
    hygieneReseauAPart($bac, '');
    $r = hygieneJouer($bac);

    expect($r['sortie'])->toContain('connexions-sortantes : partiel');
});

it('n’écrit aucun mot de passe ni empreinte trouvés dans les fichiers des droits', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/racine/etc/sudoers.d/copie.old", "root:\$6\$sel\$zz-fuite1:19000:0:99999:7:::\nvieux:zz-fuite2:19000:0:99999:7:::\n"
        . "zz ALL=(ALL:ALL) NOPASSWD:ALL\nCmnd_Alias PASSWD=/usr/bin/passwd\nzz ALL=/bin/a --password zz-fuite3, /bin/b MDP\\=zz-fuite4\n# \$y\$zz-fuite5\n");
    $s = hygieneJouer($bac);

    expect($s['rapport'])->not->toContain('zz-fuite')
        ->toContain('| zz ALL=(ALL:ALL) NOPASSWD:ALL')->toContain('| Cmnd_Alias PASSWD=/usr/bin/passwd')->toContain('| root:[masqué]:')
        ->and(implode("\n", $s['sortie']))->not->toContain('masqué');
});

it('dit « partiel » quand l’outil de suivi manque et que tout ce qui est vu est reconnu', function (int $port): void {
    $bac = hygieneBac();
    hygieneReponse($bac, 'ss-500', "tcp ESTAB 0 0 172.18.0.5:40000 198.51.100.7:{$port} users:((\"php-fpm\",pid=500,fd=9))\n");
    hygieneSansSuivi($bac);
    $r = hygieneJouer($bac);

    expect($r['sortie'])->toContain('connexions-sortantes : partiel')
        ->and(hygieneAVoir($r))->toBe([])
        ->and($r['rapport'])->toContain('connexions passées non vues')
        ->and($r['erreur'])->toBe('');
})->with([[443], [993]]);

it('reste « inexpliqué » quand le suivi manque autrement, ou qu’une connexion vue n’est pas reconnue', function (Closure $preparer): void {
    $bac = hygieneBac();
    $preparer($bac, "{$bac}/racine");

    expect(hygieneAVoir(hygieneJouer($bac)))->toBe(['connexions-sortantes']);
})->with([
    'destination non reconnue' => [function ($b) {
        hygieneSortie($b, '/usr/bin/dockerd', '198.51.100.7:4444');
        hygieneSansSuivi($b);
    }],
    'outil présent mais en échec' => [function ($b, $r) {
        unlink("{$r}/proc/net/nf_conntrack");
        hygieneReponse($b, 'conntrack.echec', '');
    }],
    'connexion tenue dans un réseau à part' => [fn ($b) => hygieneReseauAPart($b, 'tcp ESTAB 0 0 10.9.0.2:40000 198.51.100.7:443 users:(("zz",pid=900,fd=3))')],
    'réseau à part illisible' => [fn ($b) => hygieneReseauAPart($b, null)],
    'aucune connexion vue' => [function ($b) {
        hygieneSansSuivi($b);
        hygieneReponse($b, 'ss-connexions', '');
        hygieneReponse($b, 'ss-500', '');
    }],
    'connexions d’un conteneur illisibles' => [function ($b) {
        hygieneSansSuivi($b);
        hygienePoser("{$b}/bin/nsenter", "#!/bin/sh\nexit 1\n", 0755);
    }],
]);

it('accepte « partiel » pour les seules connexions, et l’ensemble vaut au mieux « expliqué »', function (): void {
    $sans = static fn (string $n): string => str_replace("{$n} : bon\n", '', hygieneServeurBon());
    $journal = hygieneAtelier('14', $sans('connexions-sortantes') . "connexions-sortantes : partiel\n")['journal'];
    $autre = hygieneAtelier('14', $sans('comptes') . "comptes : partiel\n")['journal'];
    $double = hygieneAtelier('14', hygieneServeurBon() . "connexions-sortantes : partiel\nconnexions-sortantes : inexpliqué\n")['journal'];

    expect($journal)->toContain("connexions-sortantes : partiel\n")->toContain('ensemble : expliqué')
        ->and($autre)->toContain("comptes : inexpliqué\n")
        ->and($double)->toContain("connexions-sortantes : inexpliqué\n");
});

// ── Coffre : le compte rendu chiffré pour le pilotage ────────────────────────

const HYGIENE_CERTIFICAT = 'infra/cles/controle-serveur-certificat.crt';

const HYGIENE_EMPREINTE_CERTIFICAT = 'A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8';

/** @return array{cert: string, cle: string, empreinte: string} une clé d'essai, fabriquée pour l'essai */
function hygieneCle(string $dossier): array
{
    exec('openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=essai -keyout ' . escapeshellarg("{$dossier}/essai.cle")
        . ' -out ' . escapeshellarg("{$dossier}/essai.pem") . ' 2>/dev/null', $rien, $code);
    assert($code === 0);
    $empreinte = trim((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg("{$dossier}/essai.pem")));

    return [
        'cert' => (string) file_get_contents("{$dossier}/essai.pem"),
        'cle' => "{$dossier}/essai.cle",
        'empreinte' => substr($empreinte, (int) strpos($empreinte, '=') + 1),
    ];
}

/**
 * La seconde connexion : ce que le script rend entre les deux repères, décodé.
 *
 * @param  list<string>  $sortie
 */
function hygieneChiffre(array $sortie): string
{
    if ($sortie === []) {
        return '';
    }
    expect($sortie[0])->toBe('-----COFFRE-DEBUT-----')->and(end($sortie))->toBe('-----COFFRE-FIN-----');

    return (string) base64_decode(implode('', array_slice($sortie, 1, -1)), true);
}

/** @return array<string, string> */
function hygieneEnvCoffre(string $bac, string $mode = 'chiffrer'): array
{
    is_file("{$bac}/essai.pem") || hygieneCle($bac);
    $empreinte = trim((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg("{$bac}/essai.pem")));

    return [
        'COFFRE' => $mode, 'JETON' => '123-1', 'CERTIFICAT' => (string) file_get_contents("{$bac}/essai.pem"),
        'CTRL_EMPREINTE_CERT' => substr($empreinte, (int) strpos($empreinte, '=') + 1),
    ];
}

it('porte le certificat public attendu, et aucune clé privée', function (): void {
    $pem = (string) file_get_contents(hygieneDepot() . '/' . HYGIENE_CERTIFICAT);
    $empreinte = (string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg(hygieneDepot() . '/' . HYGIENE_CERTIFICAT));

    expect($empreinte)->toContain(HYGIENE_EMPREINTE_CERTIFICAT)
        ->and(substr_count($pem, '-----BEGIN CERTIFICATE-----'))->toBe(1)
        ->and($pem)->not->toContain('PRIVATE')
        ->and((string) file_get_contents(hygieneScript()))->toContain(HYGIENE_EMPREINTE_CERTIFICAT);
});

it('chiffre le compte rendu : déchiffrable avec la clé d’essai, à taille fixe, jamais en clair sur une sortie', function (): void {
    $bac = hygieneBac();
    hygieneProcessus("{$bac}/racine", 9, '/tmp/' . HYGIENE_FUITE);
    $r = hygieneJouer($bac, hygieneEnvCoffre($bac));
    $fichier = "{$bac}/racine/root/controle-serveur/coffre-123-1.cms";

    expect($r['sortie'])->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and(implode("\n", $r['sortie']) . $r['erreur'])->not->toContain(HYGIENE_FUITE)
        ->and(is_file($fichier))->toBeTrue()
        ->and(fileperms($fichier) & 0777)->toBe(0600);

    $s = hygieneJouer($bac, hygieneEnvCoffre($bac, 'sortir'));
    $chiffre = hygieneChiffre($s['sortie']);
    expect($chiffre)->toBe((string) file_get_contents($fichier))
        ->and($chiffre)->not->toContain(HYGIENE_FUITE)
        ->and($s['erreur'])->toBe('')
        // La seconde connexion ne refait aucun contrôle et n'écrit aucun compte rendu.
        ->and($s['rapports'])->toBe($r['rapports']);

    exec('openssl cms -decrypt -binary -inform DER -in ' . escapeshellarg($fichier) . ' -inkey ' . escapeshellarg("{$bac}/essai.cle")
        . ' -recip ' . escapeshellarg("{$bac}/essai.pem") . ' -out ' . escapeshellarg("{$bac}/clair"), $rien, $code);
    $clair = (string) file_get_contents("{$bac}/clair");

    // Taille fixe : la taille publiée ne dit rien de ce qui a été trouvé.
    expect($code)->toBe(0)
        ->and(strlen($clair))->toBe(4194304)
        ->and(rtrim($clair))->toBe(rtrim($r['rapport']))
        ->and($clair)->toContain(HYGIENE_FUITE);
});

it('ne chiffre rien et ne rend rien au moindre refus', function (Closure $preparer): void {
    $bac = hygieneBac();
    $env = array_merge(hygieneEnvCoffre($bac), $preparer($bac));
    $r = hygieneJouer($bac, $env);

    expect($r['sortie'])->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and($r['erreur'])->toBe('')
        ->and(glob("{$bac}/racine/{root,home/deploiement}/controle-serveur/*.cms*", GLOB_BRACE))->toBe([])
        ->and(hygieneJouer($bac, array_merge($env, ['COFFRE' => 'sortir']))['sortie'])->toBe([]);
})->with([
    'autre certificat que celui attendu' => [function (string $bac): array {
        mkdir("{$bac}/autre");

        return ['CERTIFICAT' => hygieneCle("{$bac}/autre")['cert']];
    }],
    'certificat réel attendu, certificat d’essai reçu' => [fn (): array => ['CTRL_EMPREINTE_CERT' => '']],
    'certificat illisible' => [fn (): array => ['CERTIFICAT' => HYGIENE_FUITE]],
    'aucun certificat' => [fn (): array => ['CERTIFICAT' => '']],
    'jeton piégé' => [fn (): array => ['JETON' => '../../zz']],
    'openssl absent ou en échec' => [function (string $bac): array {
        hygienePoser("{$bac}/bin/openssl", "#!/bin/sh\necho " . HYGIENE_FUITE . "\nexit 127\n", 0755);

        return [];
    }],
    'sans les droits d’administration' => [fn (): array => ['FAUX_UID' => '1000']],
    'coffre non demandé' => [fn (): array => ['COFFRE' => '']],
]);

it('refuse au milieu : un openssl qui échoue au chiffrement ne laisse aucun fichier', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/bin/openssl", "#!/bin/sh\n[ \"\$1\" = cms ] || exec /usr/bin/openssl \"\$@\"\nwhile [ \$# -gt 0 ]; do [ \"\$1\" != -out ] || echo debut > \"\$2\"; shift; done\nexit 1\n", 0755);
    hygieneJouer($bac, hygieneEnvCoffre($bac));

    expect(glob("{$bac}/racine/root/controle-serveur/*.cms*"))->toBe([]);
});

it('garde 20 fichiers chiffrés au plus', function (): void {
    $bac = hygieneBac();
    foreach (range(1, 25) as $i) {
        hygienePoser("{$bac}/racine/root/controle-serveur/coffre-" . (100 + $i) . '-1.cms', 'ancien', 0600);
        touch("{$bac}/racine/root/controle-serveur/coffre-" . (100 + $i) . '-1.cms', 1000 + $i);
    }
    hygieneJouer($bac, hygieneEnvCoffre($bac));
    $restes = glob("{$bac}/racine/root/controle-serveur/*.cms") ?: [];

    expect($restes)->toHaveCount(20)
        ->and($restes)->toContain("{$bac}/racine/root/controle-serveur/coffre-123-1.cms")
        ->and(is_file("{$bac}/racine/root/controle-serveur/coffre-101-1.cms"))->toBeFalse();
});

/**
 * Joue l'étape de l'atelier contre le VRAI script : la connexion est remplacée par le bac à sable.
 *
 * @return array{journal: string, code: int, sorties: string, depose: ?string}
 */
function hygieneAtelierCoffre(string $bac, string $coffre, string $retour = '', string $ref = 'refs/heads/main'): array
{
    $etape = '';
    foreach ((array) hygieneWorkflow()['jobs']['controle']['steps'] as $e) {
        $etape = str_contains((string) ($e['run'] ?? ''), 'ssh ') ? (string) $e['run'] : $etape;
    }
    hygienePoser("{$bac}/etape.sh", $etape);
    // Le préambule vide CTRL_RACINE et CTRL_BORNE (serveur réel) : retiré ici pour rester dans le bac.
    $distant = "sed -e '/^CTRL_RACINE=\$/d' -e '/^CTRL_BORNE=\$/d' \"{$bac}/envoye\" | env -i PATH=\"{$bac}/bin:/usr/bin:/bin\" CTRL_RACINE=\"{$bac}/racine\" HOME=\"{$bac}/racine/root\" bash -s";
    // `$retour` : ce que rend la seconde connexion à la place du serveur.
    $second = $retour === '' ? $distant : 'cat "' . $bac . '/retour"';
    hygienePoser("{$bac}/retour", $retour);
    hygienePoser("{$bac}/bin/ssh", "#!/bin/sh\necho 1 >> \"{$bac}/connexions\"\ncat > \"{$bac}/envoye\"\nif grep -q '^COFFRE=sortir\$' \"{$bac}/envoye\"; then {$second}; else {$distant}; fi\n", 0755);
    hygienePoser("{$bac}/bin/curl", "#!/bin/sh\nprintf 'HTTP/2 200\\r\\n'\n", 0755);
    is_dir("{$bac}/runner") || mkdir("{$bac}/runner");
    $env = [
        'PATH' => "{$bac}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'JOURS' => '14', 'LANG' => 'C.UTF-8', 'COFFRE' => $coffre,
        'API_URL' => '', 'APP_URL' => '', 'GITHUB_STEP_SUMMARY' => "{$bac}/resume", 'GITHUB_OUTPUT' => "{$bac}/sorties",
        'GITHUB_RUN_ID' => '123', 'GITHUB_RUN_ATTEMPT' => '1', 'RUNNER_TEMP' => "{$bac}/runner",
        'GITHUB_REF' => $ref,
    ];
    $p = proc_open(['bash', '-e', "{$bac}/etape.sh"], [1 => ['pipe', 'w'], 2 => ['file', "{$bac}/journal-erreur", 'w']], $tubes, hygieneDepot(), $env);
    assert(is_resource($p));
    $journal = (string) stream_get_contents($tubes[1]);
    $code = proc_close($p);
    $journal .= (string) file_get_contents("{$bac}/journal-erreur");
    $fichier = "{$bac}/runner/compte-rendu-chiffre";

    return [
        'journal' => $journal, 'code' => $code,
        'sorties' => is_file("{$bac}/sorties") ? (string) file_get_contents("{$bac}/sorties") : '',
        'depose' => is_file($fichier) ? (string) file_get_contents($fichier) : null,
    ];
}

it('prépare le fichier chiffré avec le certificat du dépôt, sans rien montrer de plus', function (): void {
    $bac = hygieneBac();
    hygieneProcessus("{$bac}/racine", 9, '/tmp/' . HYGIENE_FUITE);
    $r = hygieneAtelierCoffre($bac, 'true');

    expect($r['code'])->toBe(0)
        ->and($r['sorties'])->toBe("pret=oui\n")
        ->and(strlen((string) $r['depose']))->toBeGreaterThan(4194304)->toBeLessThan(5242880)
        ->and((string) $r['depose'])->not->toContain(HYGIENE_FUITE)
        ->and($r['journal'])->not->toContain(HYGIENE_FUITE)
        ->and($r['journal'])->not->toContain('COFFRE-')
        ->and(array_values(array_filter(explode("\n", $r['journal']), static fn (string $l): bool => $l !== '' && preg_match('/^[a-z-]+ : /', $l) !== 1)))->toBe([]);
});

it('sans le coffre, rien ne sort : comme avant', function (): void {
    $bac = hygieneBac();
    $r = hygieneAtelierCoffre($bac, 'false');

    expect($r['code'])->toBe(0)
        ->and($r['depose'])->toBeNull()
        ->and($r['sorties'])->toBe('')
        ->and((string) file_get_contents("{$bac}/envoye"))->not->toContain("\nCOFFRE=")
        ->and((string) file_get_contents("{$bac}/envoye"))->not->toContain('BEGIN CERTIFICATE')
        ->and(glob("{$bac}/racine/root/controle-serveur/*.cms"))->toBe([]);
});

it('ne dépose que du chiffré : tout autre retour est jeté sans un mot', function (Closure $retour): void {
    $bac = hygieneBac();
    $r = hygieneAtelierCoffre($bac, 'true', $retour($bac));

    expect($r['code'])->toBe(0)
        ->and($r['depose'])->toBeNull()
        ->and($r['sorties'])->toBe('')
        ->and($r['journal'])->not->toContain(HYGIENE_FUITE);
})->with([
    'rien' => [fn (): string => "\n"],
    'texte clair' => [fn (): string => hygieneArmure(str_repeat(HYGIENE_FUITE . ' en clair ', 20))],
    'hors des repères' => [fn (): string => HYGIENE_FUITE . "\n"],
    'repère de fin absent' => [fn (): string => "-----COFFRE-DEBUT-----\n" . base64_encode(HYGIENE_FUITE) . "\n"],
    'chiffré pour une autre clé' => [fn (string $bac): string => hygieneArmure(hygieneCms($bac, hygieneClairEntier()))],
    'chiffré suivi de texte clair' => [fn (string $bac): string => hygieneArmure(hygieneCms($bac, hygieneClairEntier(), true) . HYGIENE_FUITE)],
    'chiffré qui porte un texte lisible' => [function (string $bac): string {
        $cms = hygieneCms($bac, hygieneClairEntier(), true);

        return hygieneArmure(substr_replace($cms, str_repeat('lisible ', 20), strlen($cms) - 400, 160));
    }],
    'signé, donc lisible' => [function (string $bac): string {
        $k = "{$bac}/s";
        mkdir($k);
        hygieneCle($k);
        hygienePoser("{$k}/clair", HYGIENE_FUITE);
        exec('openssl cms -sign -binary -nodetach -outform DER -in ' . escapeshellarg("{$k}/clair") . ' -signer ' . escapeshellarg("{$k}/essai.pem")
            . ' -inkey ' . escapeshellarg("{$k}/essai.cle") . ' -out ' . escapeshellarg("{$k}/signe"));

        return hygieneArmure((string) file_get_contents("{$k}/signe"));
    }],
    'texte clair encodé deux fois' => [fn (): string => hygieneArmure(base64_encode(str_repeat(HYGIENE_FUITE, 20)))],
    'repère imité au milieu' => [fn (string $bac): string => str_replace("-----COFFRE-FIN-----\n", "-----COFFRE-FIN-----\n" . HYGIENE_FUITE . "\n-----COFFRE-FIN-----\n", hygieneArmure(hygieneCms($bac, hygieneClairEntier(), true)))],
    'chiffré sans authentification' => [fn (string $bac): string => hygieneArmure(hygieneCms($bac, hygieneClairEntier(), true, '-aes-256-cbc'))],
    'chiffré avec une clé plus courte' => [fn (string $bac): string => hygieneArmure(hygieneCms($bac, hygieneClairEntier(), true, '-aes-128-gcm'))],
    'autre taille que la taille fixe' => [fn (string $bac): string => hygieneArmure(hygieneCms($bac, 'x', true))],
    'chiffré aussi pour une seconde clé' => [function (string $bac): string {
        mkdir("{$bac}/tiers");
        hygieneCle("{$bac}/tiers");

        return hygieneArmure(hygieneCms($bac, hygieneClairEntier(), true, '-aes-256-gcm -recip ' . escapeshellarg("{$bac}/tiers/essai.pem")));
    }],
    'enveloppe chiffrée, contenu qui ne l’est pas' => [function (string $bac): string {
        $cms = hygieneCms($bac, hygieneClairEntier(), true);
        $clair = substr(str_repeat((string) iconv('UTF-8', 'UTF-16LE', HYGIENE_FUITE), 200000), 0, 4194304 - 100);

        return hygieneArmure(substr_replace($cms, $clair, strlen($cms) - 18 - 4194304, strlen($clair)));
    }],
    'trop gros' => [fn (string $bac): string => hygieneArmure(hygieneCms($bac, str_repeat("\0", 5300000), true))],
]);

it('accepte par la même voie un vrai chiffré : les refus ci-dessus ne viennent pas de l’essai', function (): void {
    $bac = hygieneBac();
    $cms = hygieneCms($bac, hygieneClairEntier(), true);
    $r = hygieneAtelierCoffre($bac, 'true', hygieneArmure($cms));

    expect($r['sorties'])->toBe("pret=oui\n")->and($r['depose'] === $cms)->toBeTrue();
});

it('hors de la branche principale, le coffre reste fermé', function (): void {
    $bac = hygieneBac();
    $r = hygieneAtelierCoffre($bac, 'true', '', 'refs/heads/autre');

    expect($r['code'])->toBe(0)
        ->and($r['depose'])->toBeNull()
        ->and($r['sorties'])->toBe('')
        ->and((string) file_get_contents("{$bac}/envoye"))->not->toContain('BEGIN CERTIFICATE')
        ->and(glob("{$bac}/racine/root/controle-serveur/*.cms"))->toBe([]);
});

it('le journal des rubriques est le même, coffre éteint ou demandé', function (): void {
    $bac = hygieneBac();
    $sans = hygieneAtelierCoffre($bac, 'false');
    expect(substr_count((string) file_get_contents("{$bac}/connexions"), '1'))->toBe(1);
    sleep(1);
    $avec = hygieneAtelierCoffre($bac, 'true');

    expect($avec['journal'])->toBe($sans['journal'])
        ->and($avec['sorties'])->toBe("pret=oui\n");
});

it('un contenu piégé ne casse pas le découpage et ne sort pas en clair', function (): void {
    $bac = hygieneBac();
    hygieneProcessus("{$bac}/racine", 9, "/tmp/x\n-----COFFRE-FIN-----\ncomptes : inexpliqué\n::warning::" . HYGIENE_FUITE . "\e[2J");
    $r = hygieneAtelierCoffre($bac, 'true');

    expect($r['sorties'])->toBe("pret=oui\n")
        ->and($r['journal'])->toContain("comptes : bon\n")
        ->and($r['journal'])->not->toContain(HYGIENE_FUITE)
        ->and($r['journal'])->not->toContain('COFFRE-')
        ->and(str_contains((string) $r['depose'], HYGIENE_FUITE))->toBeFalse();
});

it('ferme la sortie publique au chiffrement et garde les fichiers de travail dans le dossier protégé', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/bin/openssl", "#!/bin/sh\necho " . HYGIENE_FUITE . " >&4\necho \"travail=\$TMPDIR\" >&2\nexec /usr/bin/openssl \"\$@\"\n", 0755);
    $r = hygieneJouer($bac, hygieneEnvCoffre($bac));

    expect($r['sortie'])->toHaveCount(count(HYGIENE_RUBRIQUES))
        ->and(implode("\n", $r['sortie']))->not->toContain(HYGIENE_FUITE)
        ->and($r['rapport'])->toContain("travail={$bac}/racine/root/controle-serveur\n");
});

it('dépose par l’action officielle, un jour, et ne dit que « déposé » ou « indisponible »', function (): void {
    $w = hygieneWorkflow();
    $entree = ($w['on'] ?? $w[true])['workflow_dispatch']['inputs']['coffre'];
    $etapes = (array) $w['jobs']['controle']['steps'];
    $depot = array_values(array_filter($etapes, static fn ($e): bool => str_starts_with((string) ($e['uses'] ?? ''), 'actions/upload-artifact@')));

    expect($entree['type'])->toBe('boolean')->and($entree['default'])->toBeFalse()
        ->and($depot)->toHaveCount(1)
        ->and($depot[0]['with'])->toMatchArray([
            'name' => 'compte-rendu-chiffre', 'path' => '${{ runner.temp }}/compte-rendu-chiffre', 'retention-days' => 1, 'compression-level' => 0,
        ])
        ->and($depot[0]['if'])->toContain("steps.controle.outputs.pret == 'oui'")
        ->and($depot[0]['continue-on-error'])->toBeTrue();

    $fin = end($etapes);
    expect($fin['if'])->toContain('inputs.coffre');
    foreach (['success' => 'déposé', 'failure' => 'indisponible', 'skipped' => 'indisponible', '' => 'indisponible'] as $etat => $mot) {
        $f = tempnam(sys_get_temp_dir(), 'coffre');
        $sortie = (string) shell_exec('DEPOT=' . escapeshellarg((string) $etat) . ' GITHUB_STEP_SUMMARY=' . escapeshellarg((string) $f) . ' bash -euc ' . escapeshellarg((string) $fin['run']));
        unlink((string) $f);
        expect($sortie)->toBe("coffre : {$mot}\n");
    }
    expect($fin['env']['DEPOT'])->toBe('${{ steps.depot.outcome }}');
});

/** Un clair à la taille fixe du compte rendu. */
function hygieneClairEntier(): string
{
    return str_repeat("\n", 4194304);
}

function hygieneArmure(string $octets): string
{
    return "-----COFFRE-DEBUT-----\n" . chunk_split(base64_encode($octets), 76, "\n") . "-----COFFRE-FIN-----\n";
}

/** Un message chiffré d'essai ; `$reel` : pour le certificat du dépôt. */
function hygieneCms(string $bac, string $clair, bool $reel = false, string $options = '-aes-256-gcm'): string
{
    $k = "{$bac}/c" . bin2hex(random_bytes(3));
    mkdir($k);
    $cert = $reel ? hygieneDepot() . '/' . HYGIENE_CERTIFICAT : "{$k}/essai.pem";
    $reel || hygieneCle($k);
    hygienePoser("{$k}/clair", $clair);
    exec('openssl cms -encrypt -binary -outform DER -in ' . escapeshellarg("{$k}/clair") . ' -out ' . escapeshellarg("{$k}/cms")
        . ' -recip ' . escapeshellarg($cert) . ' ' . $options, $rien, $code);
    assert($code === 0);

    return (string) file_get_contents("{$k}/cms");
}

// ── Droits d'administration d'origine ────────────────────────────────────────
/** Les lignes actives d'une installation d'origine, telles que le paquet les livre. */
const HYGIENE_DROITS = "#\n# commentaire\nDefaults\tenv_reset\nDefaults\tmail_badpass\nDefaults\tsecure_path=\"/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin\"\nDefaults\tuse_pty\n\n# Droits\nroot\tALL=(ALL:ALL) ALL\n%admin ALL=(ALL) ALL\n%sudo\tALL=(ALL:ALL) ALL\n\n@includedir /etc/sudoers.d\n";

const HYGIENE_DROITS_VOISIN = "# Created by cloud-init\n\n# User rules for root\nroot ALL=(ALL) NOPASSWD:ALL\n";

/** Le fichier des droits livré par son paquet, réinstallé à l'identique dans la période. */
function hygieneDroits(string $bac, string $contenu = HYGIENE_DROITS): string
{
    $r = "{$bac}/racine";
    hygienePoser("{$r}/etc/sudoers", $contenu, 0440);
    hygienePoser("{$r}/etc/sudo.conf", "# réglages d'origine\n");
    hygienePoser("{$r}/var/lib/dpkg/info/sudo.list", "/etc/sudoers\n/etc/sudo.conf\n");
    hygienePoser("{$r}/var/lib/dpkg/status", "Package: zz\nStatus: install ok installed\n\nPackage: sudo\nStatus: install ok installed\nConffiles:\n /etc/sudoers "
        . md5($contenu) . "\n /etc/sudo.conf " . md5("# réglages d'origine\n") . "\nDescription: zz\n");

    return $r;
}

/** Joue une commande au premier calcul de somme de la rubrique des comptes : le fichier change entre deux lectures. */
function hygienePendantLesComptes(string $bac, string $commande): void
{
    hygienePoser("{$bac}/bin/md5sum", "#!/usr/bin/env bash\ngrep -qs '=== comptes' {$bac}/racine/root/controle-serveur/*.txt && { {$commande}; }\nexec /usr/bin/md5sum \"\$@\"\n", 0755);
}

it('dit « expliqué », jamais « bon », des droits identiques à ceux d’une installation d’origine', function (Closure $preparer): void {
    $bac = hygieneBac();
    $preparer($bac, "{$bac}/racine");
    $r = hygieneJouer($bac);

    expect(hygieneExpliquees($r))->toBe(['comptes'], $r['rapport'])
        ->and(hygieneAVoir($r))->toBe([])
        ->and($r['erreur'])->toBe('')
        ->and($r['rapport'])->toContain('cause : droits d’administration d’origine');
})->with([
    'fichier réinstallé' => [fn ($b) => hygieneDroits($b)],
    'sans le dossier des logiciels en paquets isolés' => [fn ($b) => hygieneDroits($b, str_replace([':/snap/bin', "%admin ALL=(ALL) ALL\n"], '', HYGIENE_DROITS))],
    'avec la notice du paquet et le fichier du serveur neuf' => [function ($b, $r) {
        hygieneDroits($b);
        hygienePaquet($r, '/etc/sudoers.d/README', "#\n# notice\n");
        hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN, 0440);
    }],
    'droits cherchés dans les fichiers seulement' => [function ($b, $r) {
        hygieneDroits($b);
        hygienePoser("{$r}/etc/nsswitch.conf", "passwd: files systemd\nsudoers: files\n");
    }],
    'seul le fichier du serveur neuf a changé' => [function ($b, $r) {
        hygieneDroits($b);
        touch("{$r}/etc/sudoers", time() - 400 * 86400);
        hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN, 0440);
    }],
]);

it('refuse des droits au moindre écart avec une installation d’origine', function (Closure $preparer, array $env = []): void {
    $bac = hygieneBac();
    $preparer($bac, hygieneDroits($bac));
    $r = hygieneJouer($bac, $env);

    expect(hygieneAVoir($r))->toContain('comptes')
        ->and($r['erreur'])->toBe('')
        ->and($r['rapport'])->toMatch('#/etc/sudoers[^\n]* : cause : aucune#u')
        ->and($r['rapport'])->not->toContain('cause : droits d’administration d’origine');
})->with([
    'modifié puis date remise' => [function ($b, $r) {
        hygieneReecrire("{$r}/etc/sudoers", "zz ALL=(ALL) NOPASSWD:ALL\n", FILE_APPEND);
        touch("{$r}/etc/sudoers", time() - 400 * 86400);
    }, ['GARDER_CTIME' => '1']],
    'ligne ajoutée en fin' => [fn ($b, $r) => hygieneReecrire("{$r}/etc/sudoers", "zz ALL=(ALL) NOPASSWD:ALL\n", FILE_APPEND)],
    'conforme au paquet, lignes inattendues' => [fn ($b) => hygieneDroits($b, HYGIENE_DROITS . "zz ALL=(ALL) ALL\n")],
    'fourni par aucun paquet' => [fn ($b, $r) => unlink("{$r}/var/lib/dpkg/info/sudo.list")],
    'fichier voisin de plus' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/zz", "zz ALL=(ALL) NOPASSWD:ALL\n")],
    'fichier voisin ancien de plus' => [function ($b, $r) {
        hygienePoser("{$r}/etc/sudoers.d/zz", "zz ALL=(ALL) NOPASSWD:ALL\n");
        touch("{$r}/etc/sudoers.d/zz", time() - 400 * 86400);
    }],
    'deux fois le fichier du serveur neuf' => [function ($b, $r) {
        hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN);
        hygienePoser("{$r}/etc/sudoers.d/91-zz", HYGIENE_DROITS_VOISIN);
    }],
    'voisin avec une ligne de plus' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN . "zz ALL=(ALL) ALL\n")],
    'voisin pour un autre compte' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "deploiement ALL=(ALL) NOPASSWD:ALL\n")],
    'voisin qui inclut un autre fichier' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN . "#include /opt/zz\n")],
    'voisin avec un retour chariot caché' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "# zz\rzz ALL=(ALL) ALL\n" . HYGIENE_DROITS_VOISIN)],
    'voisin au nom qui cache un autre chemin' => [function ($b, $r) {
        // Lu ligne à ligne, ce seul nom désignerait la notice puis le fichier principal, et son contenu jamais.
        hygienePaquet($r, '/etc/sudoers.d/README', "# notice\n");
        hygienePoser("{$r}/etc/sudoers.d/README\n{$r}/etc/sudoers", "zz ALL=(ALL) NOPASSWD:ALL\n");
    }],
    'voisin lien symbolique' => [function ($b, $r) {
        hygienePoser("{$r}/opt/zz", HYGIENE_DROITS_VOISIN);
        symlink("{$r}/opt/zz", "{$r}/etc/sudoers.d/90-zz");
    }],
    'fichier principal remplacé par un lien' => [function ($b, $r) {
        rename("{$r}/etc/sudoers", "{$r}/etc/zz-copie");
        symlink("{$r}/etc/zz-copie", "{$r}/etc/sudoers");
    }],
    'dossier voisin remplacé par un lien' => [function ($b, $r) {
        rmdir("{$r}/etc/sudoers.d");
        mkdir("{$r}/opt/zz", 0755, true);
        symlink("{$r}/opt/zz", "{$r}/etc/sudoers.d");
    }],
    'sous-dossier voisin' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/zz/zz", "zz ALL=(ALL) ALL\n")],
    'voisin d’un paquet avec une ligne active' => [fn ($b, $r) => hygienePaquet($r, '/etc/sudoers.d/zz', "zz ALL=(ALL) ALL\n")],
    'fourni aussi par un autre paquet' => [fn ($b, $r) => file_put_contents("{$r}/var/lib/dpkg/info/zz.list", "/etc/sudoers\n", FILE_APPEND)],
    'somme conforme pour un autre paquet seulement' => [function ($b, $r) {
        $c = "# zz\n" . HYGIENE_DROITS;
        hygieneReecrire("{$r}/etc/sudoers", $c);
        file_put_contents("{$r}/var/lib/dpkg/status", "\nPackage: zz-faux\nStatus: install ok installed\nConffiles:\n /etc/sudoers " . md5($c) . "\n", FILE_APPEND);
        file_put_contents("{$r}/var/lib/dpkg/info/zz.md5sums", md5($c) . "  etc/sudoers\n", FILE_APPEND);
    }],
    'paquet détourné' => [fn ($b, $r) => hygienePoser("{$r}/var/lib/dpkg/diversions", "/etc/sudoers\n/etc/sudoers.distrib\n:\n")],
    'paquet retiré' => [fn ($b, $r) => file_put_contents("{$r}/var/lib/dpkg/status", str_replace('install ok installed', 'deinstall ok config-files', (string) file_get_contents("{$r}/var/lib/dpkg/status")))],
    'fichier que le paquet ne livre plus' => [fn ($b, $r) => file_put_contents("{$r}/var/lib/dpkg/status", str_replace(md5(HYGIENE_DROITS), md5(HYGIENE_DROITS) . ' obsolete', (string) file_get_contents("{$r}/var/lib/dpkg/status")))],
    'second nom du fichier principal' => [fn ($b, $r) => link("{$r}/etc/sudoers", "{$r}/home/zz")],
    'second nom du fichier voisin' => [function ($b, $r) {
        hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN, 0440);
        link("{$r}/etc/sudoers.d/90-zz", "{$r}/home/zz");
    }],
    'réglages qui désignent un autre fichier de droits' => [fn ($b, $r) => file_put_contents("{$r}/etc/sudo.conf", "Plugin sudoers_policy sudoers.so sudoers_file=/opt/zz\n", FILE_APPEND)],
    'réglages conformes au paquet mais actifs' => [function ($b, $r) {
        $c = "Plugin sudoers_policy sudoers.so sudoers_file=/opt/zz\n";
        hygienePoser("{$r}/etc/sudo.conf", $c);
        file_put_contents("{$r}/var/lib/dpkg/status", str_replace(md5("# réglages d'origine\n"), md5($c), (string) file_get_contents("{$r}/var/lib/dpkg/status")));
    }],
    'réglages remplacés par un lien' => [function ($b, $r) {
        rename("{$r}/etc/sudo.conf", "{$r}/etc/zz-copie");
        symlink("{$r}/etc/zz-copie", "{$r}/etc/sudo.conf");
    }],
    'autre fichier de droits prioritaire' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers-rs", "zz ALL=(ALL) ALL\n", 0440)],
    'droits cherchés ailleurs que dans les fichiers' => [fn ($b, $r) => hygienePoser("{$r}/etc/nsswitch.conf", "passwd: files\nsudoers: files sss\n")],
    'voisin en majuscules' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "ROOT ALL=(ALL) NOPASSWD:ALL\n")],
    'voisin avec une espace insécable' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "root ALL=(ALL)\u{a0}NOPASSWD:ALL\n")],
    'voisin avec une ligne prolongée' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "root ALL=(ALL) NOPASSWD:ALL \\\n, zz ALL=(ALL) ALL\n")],
    'voisin avec une inclusion après une ligne prolongée' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "\\\n@include /opt/zz\n" . HYGIENE_DROITS_VOISIN)],
    'voisin avec un compte par numéro' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN . "#1000 ALL=(ALL) ALL\n")],
    'voisin avec un alias' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "User_Alias ZZ=zz\n" . HYGIENE_DROITS_VOISIN)],
    'voisin avec un réglage dangereux' => [fn ($b, $r) => hygienePoser("{$r}/etc/sudoers.d/90-zz", "Defaults !authenticate\n" . HYGIENE_DROITS_VOISIN)],
    'fichier principal remis en ordre pendant le contrôle' => [function ($b, $r) {
        hygienePoser("{$b}/bon", HYGIENE_DROITS, 0440);
        hygieneReecrire("{$r}/etc/sudoers", "zz ALL=(ALL) ALL\n", FILE_APPEND);
        hygienePendantLesComptes($b, "[ ! -f '{$b}/bon' ] || mv -f '{$b}/bon' '{$r}/etc/sudoers'");
    }],
    'fichier voisin retiré pendant le contrôle' => [function ($b, $r) {
        hygienePoser("{$r}/etc/sudoers.d/zz", "zz ALL=(ALL) ALL\n");
        hygienePendantLesComptes($b, "rm -f '{$r}/etc/sudoers.d/zz'");
    }],
    'fichier ouvert en écriture aux autres' => [fn ($b, $r) => chmod("{$r}/etc/sudoers", 0666)],
]);

it('refuse des droits d’origine qui n’appartiennent pas à l’administrateur', function (string $fichier): void {
    $bac = hygieneBac();
    $r = hygieneDroits($bac);
    hygienePoser("{$r}/etc/sudoers.d/90-zz", HYGIENE_DROITS_VOISIN, 0440);

    expect(hygieneAVoir(hygieneJouer($bac, ['FAUX_PROPRIETAIRE' => $r . $fichier])))->toBe(['comptes']);
})->with(['/etc', '/etc/sudoers', '/etc/sudoers.d', '/etc/sudoers.d/90-zz', '/etc/sudo.conf']);

it('montre en entier au compte rendu un fichier voisin fourni par aucun paquet', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/racine/etc/sudoers.d/zz", implode('', array_map(static fn (int $i): string => "zz{$i} ALL=(ALL) ALL\n", range(1, 250))));

    expect(hygieneJouer($bac)['rapport'])->toContain('| zz250 ALL=(ALL) ALL');
});

it('montre la place du disque, de la base, des journaux et de /dev/shm dans le seul compte rendu', function (): void {
    $bac = hygieneBac();
    $r = "{$bac}/racine";
    hygienePoser("{$r}/donnees/base/16384/1", str_repeat('x', 3 * 1048576));
    hygienePoser("{$r}/donnees/pg_wal/1", str_repeat('x', 2 * 1048576));
    hygienePoser("{$r}/journaux/api-json.log", str_repeat('x', 1048576));
    hygienePoser("{$r}/journaux/api-json.log.1", str_repeat('x', 1048576));
    mkdir("{$r}/proc/502/root/dev/shm", 0755, true);
    $ancien = (string) file_get_contents("{$bac}/bin/docker");
    hygienePoser("{$bac}/bin/docker", str_replace('case "$1 $*" in', 'case "$1 $*" in system*) echo "Images 12 9 20GB";; *ShmSize*) echo 67108864;; *LogPath*axion-crm-api) echo /journaux/api-json.log;; *LogPath*) ;; *Destination*) echo /donnees;;', $ancien), 0755);
    hygienePoser("{$bac}/bin/df", "#!/bin/sh\necho \"df \$*\" >> {$bac}/appels\necho \"/dev/zz ext4 75G 60G 15G 80% " . HYGIENE_FUITE . "\"\n", 0755);
    $j = hygieneJouer($bac);
    $partie = (string) strstr(substr($j['rapport'], (int) strpos($j['rapport'], '=== espace')), '=== programmes-temporaires', true);

    expect($j['sortie'])->toBe(array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES), $j['rapport'])
        ->and($partie)->toContain('75G 60G 15G 80%')->toContain('shm_size vu : 67108864 octets')->toContain('Images 12 9 20GB')
        ->toMatch('/^[34]\s+données\/base\/16384$/m')->toMatch('/^[23]\s+données\/pg_wal$/m')->toMatch('/^2\.0 axion-crm-api$/m')->toContain('? axion-crm-caddy')
        ->and($j['appels'])->toMatch('/^df -hP .*\/proc\/502\/root\/dev\/shm$/m')
        ->and($j['appels'])->not->toMatch('/^docker (exec|stop|rm|prune|system prune)/m');
});

it('une partie « espace » bloquée ou en panne ne change aucun verdict', function (): void {
    $bac = hygieneBac();
    hygienePoser("{$bac}/bin/df", "#!/bin/sh\nsleep 60\n", 0755);
    $debut = microtime(true);
    $r = hygieneJouer($bac, ['CTRL_BORNE' => '2']);

    expect($r['sortie'])->toBe(array_map(static fn (string $n): string => "{$n} : bon", HYGIENE_RUBRIQUES))
        ->and(microtime(true) - $debut)->toBeLessThan(30.0);
});
