<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Sequence\MemeEntreprise;
use App\Services\Audiences\SuiviCalcul;
use Illuminate\Support\Facades\DB;

/**
 * Le public n'est PAS figé à la préparation : avant chaque départ, l'inscription doit encore relever de la cible de sa campagne.
 * Une lecture indexée par départ (trois pour une liste ou un segment), aucune écriture. À appeler DANS le contexte de l'espace.
 *
 *  - RETIREE : la cible est lisible et l'inscription n'en fait plus partie (arrêt, suite de messages comprise).
 *  - ILLISIBLE : au doute on retient sans arrêter (liste à la corbeille, segment inactif ou en recalcul, cible inconnue).
 *  - Une séquence sans campagne n'a pas de cible : DEDANS.
 * « Exclure aussi » et le filtre d'origine ne sont PAS rejoués ici.
 */
final class AppartenanceCible
{
    public const DEDANS = 'dedans';

    public const RETIREE = 'retiree';

    public const ILLISIBLE = 'illisible';

    public const MOTIF_RETIRE = 'retire_de_la_cible';

    public const MOTIF_ILLISIBLE = 'cible_indisponible';

    public static function de(string $ws, string $sequenceId, int $entrepriseId, int $contactId): string
    {
        $c = DB::selectOne(
            'SELECT c.cible FROM envoi_sequences s JOIN envoi_campagnes c ON c.workspace_id = s.workspace_id AND c.id = s.campagne_id WHERE s.workspace_id = ? AND s.id = ?',
            [$ws, $sequenceId],
        );
        if ($c === null) {
            return self::DEDANS;
        }
        $cible = json_decode((string) $c->cible, true);
        $type = is_array($cible) ? (string) ($cible['type'] ?? '') : '';
        $ref = is_array($cible) ? (string) ($cible['reference'] ?? '') : '';
        $numerique = ctype_digit($ref) && strlen($ref) < 18;
        $famille = '{' . implode(',', MemeEntreprise::de($ws, $entrepriseId)) . '}'; // une fiche fusionnée reste la même entreprise

        return match (true) {
            $type === 'liste' && $numerique => self::liste($ws, (int) $ref, $famille, $contactId),
            $type === 'audience' && $numerique => self::segment($ws, (int) $ref, $famille, $contactId),
            $type === 'etiquette' => self::etiquette($ws, $ref, $famille),
            $type === 'tous' => self::presente('SELECT 1 FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND deleted_at IS NULL', [$ws, $famille]),
            $type === 'carnet' && $numerique => self::presente('SELECT 1 FROM companies WHERE workspace_id = ? AND id = ? AND id = ANY(?::bigint[]) AND deleted_at IS NULL', [$ws, (int) $ref, $famille]),
            default => self::ILLISIBLE,
        };
    }

    /** La personne retirée l'emporte sur son entreprise restée dans la liste. */
    private static function liste(string $ws, int $liste, string $famille, int $contactId): string
    {
        if (DB::selectOne('SELECT 1 AS x FROM listes_manuelles WHERE workspace_id = ? AND id = ? AND deleted_at IS NULL', [$ws, $liste]) === null) {
            return self::ILLISIBLE;
        }
        $personne = DB::selectOne('SELECT retire_le FROM listes_manuelles_membres WHERE workspace_id = ? AND liste_id = ? AND contact_id = ?', [$ws, $liste, $contactId]);
        if ($personne !== null) {
            return $personne->retire_le === null ? self::DEDANS : self::RETIREE;
        }

        return self::presente('SELECT 1 FROM listes_manuelles_membres WHERE workspace_id = ? AND liste_id = ? AND company_id = ANY(?::bigint[]) AND retire_le IS NULL', [$ws, $liste, $famille]);
    }

    /** Même lecture que la sélection : une ligne « entreprise seule » ne vaut pas si des personnes de l'entreprise sont nommées dans le segment. */
    private static function segment(string $ws, int $segment, string $famille, int $contactId): string
    {
        if (DB::selectOne('SELECT 1 AS x FROM email_audiences WHERE workspace_id = ? AND id = ? AND deleted_at IS NULL AND is_active', [$ws, $segment]) === null
            || isset(SuiviCalcul::incomplets($ws, [$segment])[$segment])) {
            return self::ILLISIBLE;
        }

        return self::presente(
            'SELECT 1 FROM audience_members WHERE workspace_id = ? AND audience_id = ? AND company_id = ANY(?::bigint[])
              GROUP BY company_id HAVING bool_or(contact_id = ?) OR count(contact_id) = 0',
            [$ws, $segment, $famille, $contactId],
        );
    }

    private static function etiquette(string $ws, string $slug, string $famille): string
    {
        $tag = DB::selectOne('SELECT id FROM tags WHERE workspace_id = ? AND slug = ?', [$ws, $slug]);

        return $tag === null ? self::ILLISIBLE : self::presente('SELECT 1 FROM company_tag WHERE tag_id = ? AND company_id = ANY(?::bigint[])', [(int) $tag->id, $famille]);
    }

    /** @param  list<mixed>  $liaisons */
    private static function presente(string $sql, array $liaisons): string
    {
        return DB::selectOne($sql . ' LIMIT 1', $liaisons) === null ? self::RETIREE : self::DEDANS;
    }
}
