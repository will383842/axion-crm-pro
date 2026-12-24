<?php

namespace App\Support;

use Throwable;

/**
 * Ce qu'on journalise d'une exception : sa classe, son code et l'endroit de l'application d'où elle vient. JAMAIS son message : celui
 * d'une erreur SQL recopie la requête et ses valeurs (adresse, numéro).
 */
final class TracePanne
{
    /** @return array{exception: class-string<Throwable>, code: string, lieu: string} */
    public static function de(Throwable $e): array
    {
        // Une erreur SQL naît dans le cadre : le premier fichier de `app/` dit d'où la requête est partie.
        $lieu = $e->getFile() . ':' . $e->getLine();
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $appel) {
            $fichier = $appel['file'] ?? '';
            if (str_starts_with($fichier, app_path())) {
                $lieu = $fichier . ':' . ($appel['line'] ?? 0);
                break;
            }
        }

        return ['exception' => $e::class, 'code' => CodeErreurSql::de($e) ?? (string) $e->getCode(), 'lieu' => basename($lieu)];
    }
}
