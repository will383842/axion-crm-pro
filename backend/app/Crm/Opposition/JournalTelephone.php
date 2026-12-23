<?php

namespace App\Crm\Opposition;

use ArrayObject;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * V4-15 — une lecture ou une inscription d'opposition impossible, au journal : UNE erreur par cause et par requête (ou par tâche de file).
 * Sans clé d'empreinte, chaque numéro de chaque fiche échoue pour la même raison : une ligne suffit.
 *
 * Jamais le message de l'erreur : il peut citer un numéro.
 */
final class JournalTelephone
{
    private const DEJA = 'opposition.telephone.journal';

    /** @param  array<string, mixed>  $contexte  sans aucune coordonnée */
    public static function erreur(string $message, array $contexte, Throwable $e): void
    {
        app()->scopedIf(self::DEJA, static fn (): ArrayObject => new ArrayObject); // rendu neuf à chaque requête et à chaque tâche
        /** @var ArrayObject<string, true> $deja */
        $deja = app(self::DEJA);
        $cause = $e::class . '|' . $e->getCode() . ($e instanceof QueryException ? '|' . $message : '');
        if (isset($deja[$cause])) {
            return;
        }
        $deja[$cause] = true;
        Log::error($message, $contexte + ['exception' => $e::class, 'code' => (string) $e->getCode()]);
    }
}
