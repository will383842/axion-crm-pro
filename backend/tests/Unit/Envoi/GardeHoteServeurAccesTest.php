<?php

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Serveur\Acces\AccesServeur;
use App\Envoi\Serveur\GardeHoteServeur;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Smtp\ResolveurHote;
use Illuminate\Support\Facades\Http;
use Tests\Support\PkiDeTest;

/** D7 bis, règle 3 : gardes anti-SSRF d'un accès ENREGISTRÉ (plus strictes que celles de l'accès par l'environnement) et certificats en mémoire. */
function garResolveur(array $ips): ResolveurHote
{
    return new class($ips) implements ResolveurHote
    {
        public function __construct(private array $ips) {}

        public function resoudre(string $hote): array
        {
            return $this->ips;
        }
    };
}

function garAcces(array $pki, string $url = 'https://envoi.exemple.test'): AccesServeur
{
    return new AccesServeur($url, str_repeat('s', 40), $pki['ac'], $pki['certificat'], $pki['cle_privee']);
}

test('accès enregistré : https et port 443 seulement, adresse contrôlée puis épinglée', function () {
    foreach (['https://envoi.exemple.test', 'https://envoi.exemple.test:443/'] as $url) {
        $c = GardeHoteServeur::controlerAccesEnregistre($url, garResolveur(['93.184.216.34']));
        expect($c['ip'])->toBe('93.184.216.34')->and($c['port'])->toBe(443);
    }
    expect(GardeHoteServeur::controlerAccesEnregistre('https://93.184.216.34', garResolveur([]))['ip'])->toBe('93.184.216.34');
});

test('accès enregistré : adresse refusée', function (string $url, array $ips) {
    expect(fn () => GardeHoteServeur::controlerAccesEnregistre($url, garResolveur($ips)))->toThrow(ServeurEnvoiRefuse::class);
})->with([
    'http' => ['http://envoi.exemple.test', ['93.184.216.34']],
    'autre protocole' => ['gopher://envoi.exemple.test', ['93.184.216.34']],
    'port 8443 (admis par l’environnement, pas ici)' => ['https://envoi.exemple.test:8443', ['93.184.216.34']],
    'port 22' => ['https://envoi.exemple.test:22', ['93.184.216.34']],
    'identifiants' => ['https://a:b@envoi.exemple.test', ['93.184.216.34']],
    'chemin' => ['https://envoi.exemple.test/interne', ['93.184.216.34']],
    'IPv6 seule' => ['https://envoi.exemple.test', ['2606:2800:220:1::1']],
    'non résolu' => ['https://envoi.exemple.test', []],
    'privée 10/8' => ['https://envoi.exemple.test', ['10.0.0.5']],
    'privée 172.16/12' => ['https://envoi.exemple.test', ['172.31.255.254']],
    'privée 192.168/16' => ['https://envoi.exemple.test', ['192.168.1.1']],
    'boucle locale' => ['https://envoi.exemple.test', ['127.0.0.1']],
    'lien local et métadonnées' => ['https://envoi.exemple.test', ['169.254.169.254']],
    'CGNAT' => ['https://envoi.exemple.test', ['100.64.0.1']],
    'multidiffusion' => ['https://envoi.exemple.test', ['224.0.0.1']],
    'réservée 240/4' => ['https://envoi.exemple.test', ['240.0.0.1']],
    'adresse nulle' => ['https://envoi.exemple.test', ['0.0.0.0']],
    'une privée parmi des publiques' => ['https://envoi.exemple.test', ['93.184.216.34', '10.0.0.5']],
    'IPv6 privée à côté d’une IPv4 publique' => ['https://envoi.exemple.test', ['93.184.216.34', 'fc00::1']],
    'IP écrite en un seul nombre' => ['https://2130706433', ['93.184.216.34']],
    'IP abrégée' => ['https://127.1', ['93.184.216.34']],
    'IP en hexadécimal' => ['https://0x7f.0x1', ['93.184.216.34']],
]);

test('options de connexion : épinglage, IPv4, aucune redirection, aucun mandataire, délai court, certificats en mémoire', function () {
    $pki = PkiDeTest::creer();
    config(['envoi.reel_actif' => true, 'envoi.serveur.ca_path' => '', 'envoi.serveur.connect_timeout' => 30, 'envoi.serveur.timeout' => 30]);
    $c = GardeHoteServeur::controlerAccesEnregistre('https://envoi.exemple.test', garResolveur(['93.184.216.34']));
    $o = GardeHoteServeur::optionsHttp($c, garAcces($pki));
    expect($o['allow_redirects'])->toBeFalse()->and($o['force_ip_resolve'])->toBe('v4')->and($o['proxy'])->toBe('')->and($o['verify'])->toBeTrue()
        ->and($o['connect_timeout'])->toBeLessThanOrEqual(5)->and($o['timeout'])->toBeLessThanOrEqual(10)
        ->and($o['curl'][CURLOPT_RESOLVE])->toBe(['envoi.exemple.test:443:93.184.216.34'])
        ->and($o['curl'][CURLOPT_CAINFO_BLOB])->toBe($pki['ac'])->and($o['curl'][CURLOPT_SSLCERT_BLOB])->toBe($pki['certificat'])->and($o['curl'][CURLOPT_SSLKEY_BLOB])->toBe($pki['cle_privee'])
        // Aucun chemin de fichier : rien n'a été écrit pour cURL.
        ->and($o)->not->toHaveKeys(['cert', 'ssl_key'])->and($o['curl'])->not->toHaveKeys([CURLOPT_CAINFO, CURLOPT_SSLCERT, CURLOPT_SSLKEY]);
});

test('l’accès ne se laisse ni afficher, ni sérialiser', function () {
    $pki = PkiDeTest::creer();
    $a = garAcces($pki);
    expect(print_r($a, true))->not->toContain(str_repeat('s', 40))->not->toContain('PRIVATE KEY')->not->toContain('exemple.test')
        ->and(json_encode($a))->toBe('{}')
        ->and(fn () => serialize($a))->toThrow(LogicException::class);
});

test('vraie connexion TLS mutuelle avec des certificats en mémoire : AC épinglée, redirection non suivie, mandataire ignoré', function () {
    $pki = PkiDeTest::creer();
    $dossier = sys_get_temp_dir() . '/https-mutuel-' . bin2hex(random_bytes(6));
    mkdir($dossier, 0700);
    file_put_contents("{$dossier}/serveur.pem", $pki['serveur'] . $pki['serveur_cle']);
    file_put_contents("{$dossier}/ac.pem", $pki['ac']);
    $p = proc_open([PHP_BINARY, base_path('tests/Support/faux_https_mutuel.php'), "{$dossier}/serveur.pem", "{$dossier}/ac.pem"], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $tubes);
    $avant = getenv('HTTPS_PROXY');
    putenv('HTTPS_PROXY=http://127.0.0.1:9'); // un mandataire résoudrait lui-même le nom : l'épinglage ne vaudrait plus rien
    try {
        $port = (int) fgets($tubes[1]);
        $cible = ['base' => "https://envoi.exemple.test:{$port}", 'hote' => 'envoi.exemple.test', 'port' => $port, 'ip' => '127.0.0.1'];
        $appel = fn (AccesServeur $a, string $chemin) => Http::withOptions(GardeHoteServeur::optionsHttp($cible, $a))->get($cible['base'] . $chemin);
        $r = $appel(garAcces($pki), '/ok');
        expect($r->status())->toBe(200)->and($r->body())->toBe('crm-de-test')->and(trim((string) fgets($tubes[1])))->toBe('/ok');
        expect($appel(garAcces($pki), '/redirige')->status())->toBe(302)->and(trim((string) fgets($tubes[1])))->toBe('/redirige');
        // Une autre AC : la connexion échoue, aucun repli sur les autorités du système.
        $autre = PkiDeTest::creer();
        expect(fn () => $appel(garAcces(['ac' => $autre['ac']] + $pki), '/jamais'))->toThrow(Exception::class);
    } finally {
        putenv($avant === false ? 'HTTPS_PROXY' : "HTTPS_PROXY={$avant}");
        proc_terminate($p);
        proc_close($p);
        array_map('unlink', glob("{$dossier}/*") ?: []);
        rmdir($dossier);
    }
});

test('forme de l’accès : secret trop court, AC qui n’en est pas une, clé d’un autre certificat, certificat périmé, clé sous mot de passe', function (Closure $changer, string $erreur) {
    $pki = PkiDeTest::creer();
    $v = $changer(['url' => 'https://envoi.exemple.test', 'secret' => str_repeat('s', 40), 'ac' => $pki['ac'], 'certificat' => $pki['certificat'], 'cle_privee' => $pki['cle_privee']]);
    try {
        AccesServeur::valider($v['url'], $v['secret'], $v['ac'], $v['certificat'], $v['cle_privee']);
        $recu = 'aucune';
    } catch (ErreurCreation $e) {
        $recu = $e->erreur;
        expect($e->statut)->toBe(422)->and($e->getMessage())->not->toContain($v['secret'])->not->toContain('BEGIN');
    }
    expect($recu)->toBe($erreur);
})->with([
    'valide' => [fn (array $v) => $v, 'aucune'],
    'secret court' => [fn (array $v) => ['secret' => 'court'] + $v, 'secret_invalide'],
    'secret avec espace' => [fn (array $v) => ['secret' => str_repeat('s', 40) . ' x'] + $v, 'secret_invalide'],
    'AC illisible' => [fn (array $v) => ['ac' => 'pas un certificat'] + $v, 'ac_invalide'],
    'AC = simple certificat' => [fn (array $v) => ['ac' => $v['certificat']] + $v, 'ac_invalide'],
    'clé collée avec le certificat' => [fn (array $v) => ['certificat' => $v['certificat'] . $v['cle_privee']] + $v, 'certificat_invalide'],
    'certificat périmé' => [fn (array $v) => ['certificat' => PkiDeTest::creer(-1)['certificat']] + $v, 'certificat_invalide'],
    'clé d’un autre certificat' => [fn (array $v) => ['cle_privee' => PkiDeTest::creer()['cle_privee']] + $v, 'cle_privee_invalide'],
    'clé sous mot de passe' => [function (array $v) {
        openssl_pkey_export($v['cle_privee'], $chiffree, 'mot-de-passe-fictif');

        return ['cle_privee' => $chiffree] + $v;
    }, 'cle_privee_invalide'],
]);
