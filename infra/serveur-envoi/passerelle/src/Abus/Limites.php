<?php

declare(strict_types=1);

namespace Passerelle\Abus;

/**
 * limites.json (ENV-L1B) : fichier LOCAL du serveur d'envoi (root, 0644), que le CRM ne peut pas écrire. Schéma STRICT :
 * absent, illisible, modifiable par d'autres, invalide ou appartenant au compte de la passerelle (elle pourrait alors le
 * réécrire, quels que soient les droits) = null, et l'injection est refusée (échec fermé).
 */
final class Limites
{
    private const LISTES = ['domaines_from', 'hotes_liens', 'domaines_interdits', 'domaines_suspendus'];

    private const PLAFONDS = ['jour', 'heure', 'domaine_jour', 'global_jour'];

    /**
     * @param int|null $compte UID effectif du processus, donné par `public/index.php` ; null = propriétaire non contrôlé (essais)
     * @return array{version:int,domaines_from:list<string>,hotes_liens:list<string>,domaines_interdits:list<string>,
     *     domaines_suspendus:list<string>,plafonds:array{jour:int,heure:int,domaine_jour:int,global_jour:int},debit_minute:int}|null
     */
    public static function lire(?string $fichier, ?int $compte = null): ?array
    {
        if ($fichier === null) {
            return null;
        }
        clearstatcache(true, $fichier);
        if (! is_file($fichier) || ! is_readable($fichier) || (fileperms($fichier) & 0022) !== 0
            || ($compte !== null && fileowner($fichier) === $compte)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($fichier), true, 4);
        $cles = ['version', ...self::LISTES, 'plafonds', 'debit_minute'];
        if (! is_array($d) || ! self::memesCles($d, $cles) || ! is_array($d['plafonds']) || ! self::memesCles($d['plafonds'], self::PLAFONDS)) {
            return null;
        }
        foreach ([$d['version'], $d['debit_minute'], ...array_values($d['plafonds'])] as $n) {
            if (! is_int($n) || $n < 0) {
                return null;
            }
        }
        if ($d['debit_minute'] < 1) {
            return null; // à zéro, chaque message serait réessayé à la minute, toute la journée
        }
        foreach (self::LISTES as $l) {
            if (! is_array($d[$l]) || ! array_is_list($d[$l])) {
                return null;
            }
            foreach ($d[$l] as $h) {
                if (! is_string($h) || preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/D', $h) !== 1) {
                    return null;
                }
            }
        }

        /** @var array{version:int,domaines_from:list<string>,hotes_liens:list<string>,domaines_interdits:list<string>,domaines_suspendus:list<string>,plafonds:array{jour:int,heure:int,domaine_jour:int,global_jour:int},debit_minute:int} $d */
        return $d;
    }

    /**
     * @param array<array-key,mixed> $d
     * @param list<string> $cles
     */
    private static function memesCles(array $d, array $cles): bool
    {
        return count($d) === count($cles) && array_diff($cles, array_keys($d)) === [];
    }
}
