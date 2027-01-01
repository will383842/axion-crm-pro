<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\QueryBuilder\Sorts\Sort;

/**
 * Tri des médias sur une valeur du relevé podcast (`media_podcasts`). Un média
 * sans valeur vient toujours EN DERNIER, dans les deux sens.
 */
final class TriPodcast implements Sort
{
    /** Colonnes écrites ici : jamais une valeur venue de la requête. */
    public function __construct(private readonly string $colonne) {}

    /** @param  Builder<Model>  $query */
    public function __invoke(Builder $query, bool $descending, string $property): void
    {
        $colonne = match ($this->colonne) {
            'note' => 'note',
            default => 'premier_episode',
        };
        $query->orderByRaw(
            "(SELECT p.{$colonne} FROM media_podcasts p WHERE p.media_id = media.id AND p.workspace_id = media.workspace_id)"
            . ($descending ? ' DESC' : ' ASC') . ' NULLS LAST',
        );
    }
}
