<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Un site d'essai servi par un VRAI serveur HTTP local (`faux_site_http.php`). `Http::fake` rend une réponse déjà en mémoire : elle ne
 * passe ni par curl ni par le tampon plafonné (`FluxBorne`), et ne peut donc pas voir une page lue vide (défaut B1, 25/12/2026).
 *
 * L'application garde ses adresses (`http://exemple.test/…`, port 80) et toute sa garde SSRF : seul l'aiguillage de curl
 * (`CURLOPT_CONNECT_TO`) mène au port local. Rien ne sort de la machine.
 */
final class SiteLocal
{
    /** @var array<string, array{morceaux: list<string>, fermer: bool}> */
    private array $pages = [];

    /** @param resource $processus */
    private function __construct(private readonly string $dossier, private $processus, private readonly int $port) {}

    /** @param array<int|string, mixed> $options options Guzzle de plus */
    public static function demarrer(array $options = []): self
    {
        $dossier = sys_get_temp_dir() . '/site-local-' . bin2hex(random_bytes(6));
        mkdir($dossier);
        file_put_contents($dossier . '/pages.json', '{}');
        // Certificat d'essai, créé sur place : le même port répond aussi en HTTPS (la recherche de sites ne demande que du https).
        $cle = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $demande = openssl_csr_new(['commonName' => 'exemple.test'], $cle);
        openssl_x509_export(openssl_csr_sign($demande, null, $cle, 1), $certificat);
        openssl_pkey_export($cle, $clePem);
        file_put_contents($dossier . '/tls.pem', $certificat . $clePem);
        $processus = proc_open([PHP_BINARY, __DIR__ . '/faux_site_http.php', $dossier], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', $dossier . '/erreurs.log', 'w']], $tuyaux);
        for ($i = 0; $i < 500 && ! is_file($dossier . '/port'); $i++) {
            usleep(10_000);
        }
        if ($processus === false || ! is_file($dossier . '/port')) {
            throw new RuntimeException('Le serveur local ne démarre pas.');
        }
        $port = (int) file_get_contents($dossier . '/port');
        Http::globalOptions($options + ['proxy' => '', 'curl' => [CURLOPT_CONNECT_TO => ["::127.0.0.1:{$port}"]]]);

        return new self($dossier, $processus, $port);
    }

    /** Une réponse correcte : statut, en-têtes et longueur annoncée. @param array<string, string> $entetes */
    public function page(string $adresse, string $corps, string $type = 'text/html', array $entetes = [], string $statut = '200 OK'): self
    {
        return $this->brute($adresse, [self::tete($statut, $entetes + ['Content-Type' => $type, 'Content-Length' => (string) strlen($corps)]) . $corps]);
    }

    /** La réponse à toute adresse non prévue (sinon : 404). */
    public function defaut(string $corps): self
    {
        return $this->page('*', $corps);
    }

    /** Les octets exacts de la réponse, morceau par morceau. @param list<string> $morceaux */
    public function brute(string $adresse, array $morceaux, bool $fermer = false): self
    {
        $this->pages[$adresse] = ['morceaux' => array_map(base64_encode(...), $morceaux), 'fermer' => $fermer];
        file_put_contents($this->dossier . '/pages.json', (string) json_encode($this->pages, JSON_THROW_ON_ERROR));

        return $this;
    }

    /** @param array<string, string> $entetes */
    public static function tete(string $statut, array $entetes): string
    {
        $lignes = array_map(static fn (string $n, string $v): string => "{$n}: {$v}", array_keys($entetes), $entetes);

        return "HTTP/1.1 {$statut}\r\n" . implode("\r\n", $lignes) . "\r\n\r\n";
    }

    /** @return list<string> « hôte/chemin » demandés, dans l'ordre */
    public function demandes(): array
    {
        return array_column($this->journal(), 1);
    }

    /** Nombre de connexions ouvertes par le lecteur. */
    public function connexions(): int
    {
        return count(array_unique(array_column($this->journal(), 0)));
    }

    public function arreter(): void
    {
        proc_terminate($this->processus);
        proc_close($this->processus);
        array_map(unlink(...), glob($this->dossier . '/*') ?: []);
        rmdir($this->dossier);
        Http::globalOptions([]);
    }

    /** @return list<array<int, string>> */
    private function journal(): array
    {
        $lignes = @file($this->dossier . '/demandes.log', FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(static fn (string $l): array => explode("\t", $l), $lignes);
    }
}
