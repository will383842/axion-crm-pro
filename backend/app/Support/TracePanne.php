<?php

namespace App\Support;

use Throwable;

/**
 * Ce qu'on journalise d'une exception : sa classe, son code, l'endroit de l'application d'où elle vient, ses causes (classe et code) et les
 * derniers appels de `app/`. `origine` : le fichier où la panne est née, quand `lieu` n'est qu'un passage. JAMAIS un message ni un argument :
 * ceux d'une erreur SQL recopient la requête et ses valeurs (adresse, numéro).
 */
final class TracePanne
{
    private const APPELS = 5;

    private const CAUSES = 5;

    /** @return array{exception: string, code: string, lieu: string, causes: list<string>, appels: list<string>, origine?: string} */
    public static function de(Throwable $e): array
    {
        $causes = [];
        for ($origine = $e; ($cause = $origine->getPrevious()) !== null; $origine = $cause) {
            $causes[] = self::classe($cause) . ' (' . self::code($cause) . ')';
        }

        $lieu = self::appels($e)[0] ?? self::endroit($e);
        $naissance = self::endroit($origine);

        return [
            'exception' => self::classe($e), 'code' => self::code($e),
            // Une erreur SQL naît dans le cadre : le premier fichier de `app/` dit d'où la requête est partie.
            'lieu' => basename($lieu),
            'causes' => array_slice($causes, -self::CAUSES), 'appels' => array_slice(self::appels($origine), 0, self::APPELS), // depuis la première cause : le chemin le plus long
        ] + ($naissance === $lieu ? [] : ['origine' => $naissance]);
    }

    /** Le fichier et la ligne où elle est née, depuis la racine du projet ; hors du projet, le nom seul. */
    private static function endroit(Throwable $e): string
    {
        $racine = base_path() . DIRECTORY_SEPARATOR;
        $fichier = $e->getFile();

        return (str_starts_with($fichier, $racine) ? substr($fichier, strlen($racine)) : basename($fichier)) . ':' . $e->getLine();
    }

    /** Le nom d'une classe anonyme porte, après un caractère nul, le chemin complet de son fichier. */
    private static function classe(Throwable $e): string
    {
        return explode("\0", $e::class)[0];
    }

    /** Un entier ou un code court ; sinon rien : une exception peut mettre n'importe quoi dans son code, même un tableau. */
    private static function code(Throwable $e): string
    {
        /** @var mixed $code */
        $code = CodeErreurSql::de($e) ?? $e->getCode();

        return is_int($code) || (is_string($code) && preg_match('/^[A-Z0-9_]{1,8}$/D', $code) === 1) ? (string) $code : '';
    }

    /** @return list<string> les appels de `app/`, du plus profond au plus haut, en `app/…/Fichier.php:ligne` */
    private static function appels(Throwable $e): array
    {
        $appels = [];
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $appel) {
            if (str_starts_with($appel['file'] ?? '', app_path() . DIRECTORY_SEPARATOR)) {
                $appels[] = 'app/' . substr($appel['file'], strlen(app_path()) + 1) . ':' . ($appel['line'] ?? 0);
            }
        }

        return $appels;
    }
}
