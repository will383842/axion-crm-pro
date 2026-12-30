<?php

namespace App\Crm\Sollicitations;

use App\Support\PanneSansCoordonnee;
use Illuminate\Support\Facades\DB;

/**
 * Colonne « Dernier message » d'une page de liste : une lecture de {@see DerniereSollicitation} pour les seules lignes affichées.
 * Lecture impossible : null (la liste reste servie et le dit), jamais « aucun envoi ». La transaction sert de point de reprise.
 */
final class DernierMessage
{
    /**
     * @param  list<int>  $ids
     * @return array<int, array{date: string, campagne: ?string, resultat: string}>|null
     */
    public static function entreprises(string $ws, array $ids): ?array
    {
        return self::lire(static fn (DerniereSollicitation $l): array => $l->pourEntreprises($ws, $ids));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{date: string, campagne: ?string, resultat: string}>|null
     */
    public static function contacts(string $ws, array $ids): ?array
    {
        return self::lire(static fn (DerniereSollicitation $l): array => $l->pourContacts($ws, $ids));
    }

    /**
     * @param  \Closure(DerniereSollicitation): array<int, array{date: string, campagne_id: ?string, campagne: ?string, etape: int, resultat: string}>  $lecture
     * @return array<int, array{date: string, campagne: ?string, resultat: string}>|null
     */
    private static function lire(\Closure $lecture): ?array
    {
        try {
            return array_map(
                static fn (array $s): array => ['date' => $s['date'], 'campagne' => $s['campagne'], 'resultat' => $s['resultat']],
                DB::transaction(static fn (): array => $lecture(app(DerniereSollicitation::class))),
            );
        } catch (\Throwable $e) {
            PanneSansCoordonnee::journaliser('listes.dernier_message failed', $e);

            return null;
        }
    }
}
