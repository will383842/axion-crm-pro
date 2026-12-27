<?php

declare(strict_types=1);

namespace Passerelle;

/**
 * Espaces arrêtés, écrits pour KumoMTA (kumomta/arret.lua, mêmes règles) : ses suspensions sont en mémoire et se perdent quand il redémarre.
 * Fichier `etat` : « axion-arret 1 », un espace par ligne, « fin <nombre> ». Le moindre doute vaut ARRÊT de tous les espaces :
 * absent, abîmé, ou illisible pour KumoMTA, qui a un autre compte. L'état initial « rien d'arrêté » est posé par installer.sh.
 */
final class Arret
{
    public const DOSSIER = '/var/lib/axion-arret';

    public function __construct(private readonly string $dossier) {}

    /** @return list<string>|null espaces arrêtés ; null = doute */
    public function lire(): ?array
    {
        clearstatcache();
        $f = $this->dossier.'/etat';
        $lisible = is_file($f) && is_readable($f) && (fileperms($f) & 0004) !== 0 && (fileperms($this->dossier) & 0005) === 0005;
        $lignes = $lisible ? explode("\n", (string) file_get_contents($f)) : [];
        $espaces = array_slice($lignes, 1, -2);

        return count($lignes) >= 3 && $lignes[0] === 'axion-arret 1' && array_slice($lignes, -2) === ['fin '.count($espaces), '']
            && array_filter($espaces, Signature::estUuid(...)) === $espaces ? $espaces : null;
    }

    /** Faux : la passerelle ne voit pas ce que KumoMTA lit, peut-être un ancien état valide ; elle ne peut pas dire « tout est arrêté ». */
    public function accessible(): bool
    {
        clearstatcache();
        $f = $this->dossier.'/etat';

        return is_readable($this->dossier) && is_executable($this->dossier) && (! file_exists($f) || is_readable($f));
    }

    public function ferme(string $ws): bool
    {
        $espaces = $this->lire();

        return $espaces === null || in_array($ws, $espaces, true);
    }

    /**
     * Remplacement atomique : fichier temporaire vidé sur le disque, puis renommé. L'ancien reste entier jusque-là.
     *
     * @param list<string> $espaces
     *
     * @throws \RuntimeException rien n'est garanti écrit
     */
    public function ecrire(array $espaces): void
    {
        $contenu = implode("\n", ['axion-arret 1', ...$espaces, 'fin '.count($espaces)])."\n";
        @chmod($this->dossier, 0755);
        $tmp = $this->dossier.'/.etat.'.bin2hex(random_bytes(6));
        $h = @fopen($tmp, 'x');
        try {
            $ok = $h !== false && fwrite($h, $contenu) === strlen($contenu) && fflush($h) && fsync($h)
                && chmod($tmp, 0644) // KumoMTA lit sous un autre compte ; ni adresse ni secret ici
                && rename($tmp, $this->dossier.'/etat');
            $d = $ok ? @fopen($this->dossier, 'r') : false; // le renommage aussi doit survivre à une coupure de courant
            if (! $ok || $d === false || ! fsync($d) || $this->lire() !== $espaces) {
                throw new \RuntimeException('arret_non_ecrit');
            }
        } finally {
            if ($h !== false) {
                fclose($h);
                @unlink($tmp);
            }
        }
    }
}
