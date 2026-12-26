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

    /** Pourquoi la version courante ne peut pas servir en réel (absente, à réparer, jamais essayée avec succès), ou null. */
    public static function refus(string $espace, string $site): ?string
    {
        $recette = self::requete($espace, $site)->orderByDesc('version')->first(['version', 'version_parente', 'auteur']);
        if ($recette === null) {
            return 'aucune recette pour ce site';
        }
        $version = (int) $recette->version;
        $passages = DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site);
        if ((clone $passages)->where('recette_version', $version)->where('mode', 'reel')->where('issue', 'arrete_recette_cassee')->exists()) {
            return 'la recette est à réparer (version ' . $version . ')';
        }
        // V2-16b : une réparation validée a été essayée sous le numéro de sa proposition (même définition).
        $essayees = str_starts_with((string) $recette->auteur, self::VALIDEE) ? [$version, (int) $recette->version_parente] : [$version];

        return $passages->whereIn('recette_version', $essayees)->where('mode', 'essai')->where('issue', 'reussi')->exists()
            ? null : 'l\'essai de la recette (version ' . $version . ') n\'est pas validé';
    }

    public static function estProposition(?string $auteur): bool
    {
        return str_starts_with((string) $auteur, self::PROPOSITION);
    }
}
