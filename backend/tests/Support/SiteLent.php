<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Des sites d'essai LENTS servis par un vrai serveur local simultané (`faux_site_lent.php`) : de quoi mesurer combien de requêtes sont
 * réellement en cours à la fois, au total, par site et par adresse. Rien ne sort de la machine.
 */
final class SiteLent
{
    /** @param resource $processus */
    private function __construct(private readonly string $dossier, private $processus) {}

    /**
     * @param  array<string, int>  $delais  hôte → millisecondes (sinon `$delaiMs`)
     * @param  int  $seuil  au-delà de tant de demandes en cours, le serveur ne répond plus (encombrement) ; 0 = jamais
     * @param  int  $taille  taille des pages, en octets ; 0 = petite page
     */
    public static function demarrer(int $delaiMs, array $delais = [], int $seuil = 0, int $taille = 0): self
    {
        $dossier = sys_get_temp_dir() . '/site-lent-' . bin2hex(random_bytes(6));
        mkdir($dossier);
        file_put_contents($dossier . '/reglage.json', (string) json_encode(['delai' => $delaiMs, 'delais' => (object) $delais, 'seuil' => $seuil, 'taille' => $taille]));
        $processus = proc_open([PHP_BINARY, __DIR__ . '/faux_site_lent.php', $dossier], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', $dossier . '/erreurs.log', 'w']], $tuyaux);
        for ($i = 0; $i < 500 && ! is_file($dossier . '/port'); $i++) {
            usleep(10_000);
        }
        if ($processus === false || ! is_file($dossier . '/port')) {
            throw new RuntimeException('Le serveur local ne démarre pas.');
        }
        Http::globalOptions(['proxy' => '', 'curl' => [CURLOPT_CONNECT_TO => ['::127.0.0.1:' . (int) file_get_contents($dossier . '/port')]]]);

        return new self($dossier, $processus);
    }

    /**
     * Le plus grand nombre de requêtes en cours à la fois, par groupe.
     *
     * @param  callable(string): string  $groupe  hôte → groupe (adresse, site, ou tout)
     * @return array<string, int>
     */
    public function pointes(callable $groupe): array
    {
        $encours = $pointes = [];
        foreach (@file($this->dossier . '/demandes.log', FILE_IGNORE_NEW_LINES) ?: [] as $ligne) {
            [$sens, $hote] = explode(' ', $ligne, 2);
            $g = $groupe($hote);
            $encours[$g] = ($encours[$g] ?? 0) + ($sens === '+' ? 1 : -1);
            $pointes[$g] = max($pointes[$g] ?? 0, $encours[$g]);
        }

        return $pointes;
    }

    public function demandes(): int
    {
        return count(array_filter(@file($this->dossier . '/demandes.log') ?: [], static fn (string $l): bool => str_starts_with($l, '+')));
    }

    public function arreter(): void
    {
        proc_terminate($this->processus);
        proc_close($this->processus);
        array_map(unlink(...), glob($this->dossier . '/*') ?: []);
        rmdir($this->dossier);
        Http::globalOptions([]);
    }
}
