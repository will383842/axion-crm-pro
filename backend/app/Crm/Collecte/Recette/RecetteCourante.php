<?php

namespace App\Crm\Collecte\Recette;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * V2-16b — QUELLES versions d'une recette comptent pour la collecte.
 *
 * Une réparation proposée par Claude est une version de plus (ajout seul), marquée par son auteur
 * `claude-reparation:<compte>` : elle est essayée, mais n'est JAMAIS la recette courante. La validation humaine
 * ajoute une copie `claude-validee:<compte>`, qui le devient. Aucune ligne n'est modifiée ni effacée.
 */
final class RecetteCourante
{
    public const PROPOSITION = 'claude-reparation:';

    public const VALIDEE = 'claude-validee:';

    /** Les versions d'un site SANS les propositions non validées ; la courante est la plus haute. */
    public static function requete(string $espace, string $site): Builder
    {
        return DB::table('collecte_recettes')->where('workspace_id', $espace)->where('site_id', $site)
            ->where('auteur', 'not like', self::PROPOSITION . '%');
    }

    public static function estProposition(?string $auteur): bool
    {
        return str_starts_with((string) $auteur, self::PROPOSITION);
    }
}
