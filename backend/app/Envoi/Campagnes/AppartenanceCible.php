<?php

namespace App\Envoi\Campagnes;

use App\Crm\Doublons\FusionFiches;
use App\Envoi\Sequence\MemeEntreprise;
use App\Services\Audiences\SuiviCalcul;
use Illuminate\Support\Facades\DB;

/**
 * Le public n'est PAS figé à la préparation : avant chaque départ, l'inscription doit encore relever de la cible de sa campagne.
 * Quelques lectures indexées par départ, aucune écriture. À appeler DANS le contexte de l'espace.
 *
 *  - RETIREE : seulement un retrait CERTAIN (arrêt, suite de messages comprise).
 *  - ILLISIBLE : au doute on retient sans arrêter (segment inactif ou en recalcul, cible vidée ou inconnue, lignes mêlées par une fusion,
 *    personne rendue à une autre fiche par l'annulation d'une fusion).
 *  - Liste, segment ou étiquette SUPPRIMÉ après le lancement : les inscrits continuent. La liste et le segment gardent leurs lignes à la
 *    corbeille et sont lus tels quels : une sortie antérieure reste une sortie.
 *  - Une séquence sans campagne n'a pas de cible : DEDANS.
 *
 * Fusions : la fiche absorbée reste à la corbeille avec des lignes actives que personne ne voit ni ne retire. Seule la ligne d'une fiche
 * VIVANTE fait donc rester ; une personne absorbée se lit par ses homonymes liés ({@see FusionFiches::CLE_HOMONYMES}).
 * « Exclure aussi » et le filtre d'origine ne sont PAS rejoués ici.
 */
final class AppartenanceCible
{
    public const DEDANS = 'dedans';

    public const RETIREE = 'retiree';

    public const ILLISIBLE = 'illisible';

    public const MOTIF_RETIRE = 'retire_de_la_cible';

    /** Aussi la valeur de `envoi_inscriptions.derniere_erreur` tant que la cible est indisponible : lue par `RaisonBlocage`. */
    public const MOTIF_ILLISIBLE = 'cible_indisponible';

    /** La liste, le segment ou l'étiquette visé a-t-il été supprimé ? À appeler DANS le contexte de l'espace. */
    public static function supprimee(string $ws, string $cible): bool
    {
        $cible = json_decode($cible, true);
        $type = is_array($cible) ? (string) ($cible['type'] ?? '') : '';
        $ref = is_array($cible) ? (string) ($cible['reference'] ?? '') : '';
        $numerique = ctype_digit($ref) && strlen($ref) < 18;

        return match (true) {
            $type === 'liste' && $numerique => DB::selectOne('SELECT 1 AS x FROM listes_manuelles WHERE workspace_id = ? AND id = ? AND deleted_at IS NOT NULL', [$ws, (int) $ref]) !== null,
            $type === 'audience' && $numerique => DB::selectOne('SELECT 1 AS x FROM email_audiences WHERE workspace_id = ? AND id = ? AND deleted_at IS NOT NULL', [$ws, (int) $ref]) !== null,
            $type === 'etiquette' => DB::selectOne('SELECT 1 AS x FROM tags WHERE workspace_id = ? AND slug = ?', [$ws, $ref]) === null,
            default => false,
        };
    }

    public static function de(string $ws, string $sequenceId, int $entrepriseId, ?int $contactId): string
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
        $fiches = MemeEntreprise::de($ws, $entrepriseId); // une fiche fusionnée reste la même entreprise
        $famille = '{' . implode(',', $fiches) . '}';

        $etat = match (true) {
            $type === 'liste' && $numerique => self::liste($ws, (int) $ref, $famille, $contactId),
            $type === 'audience' && $numerique => self::segment($ws, (int) $ref, $famille, $contactId, count($fiches) > 1),
            $type === 'etiquette' => self::etiquette($ws, $ref, $famille),
            $type === 'tous' => self::vivante($ws, $famille) ? self::DEDANS : self::RETIREE,
            // Une seule fiche visée, qui peut avoir été absorbée. Plus aucune vivante : la cible est vide, donc retenue.
            $type === 'carnet' && $numerique => in_array((int) $ref, $fiches, true) && self::vivante($ws, $famille) ? self::DEDANS : self::ILLISIBLE,
            default => self::ILLISIBLE,
        };
        // Une fusion (ou son annulation) validée entre ces lectures a déplacé des lignes : rien n'est certain.
        if ($etat !== self::ILLISIBLE && array_diff($apres = MemeEntreprise::de($ws, $entrepriseId), $fiches) + array_diff($fiches, $apres) !== []) {
            return self::ILLISIBLE;
        }

        // Lu aussi avant DEDANS : les lignes lues sont celles d'une fiche qui n'est plus la sienne.
        return $etat !== self::ILLISIBLE && $contactId !== null && self::rendueAilleurs($ws, $contactId, $famille) ? self::ILLISIBLE : $etat;
    }

    /**
     * Une fusion annulée depuis l'inscription a-t-elle rendu la personne à une fiche hors de la famille ? Au départ courant, une lecture par clé.
     * Le journal des fusions de l'espace n'est lu (une fois, en remontant les chaînes) que si la personne a changé d'entreprise : ses lignes
     * annulées n'ont pas d'index. Hors de la famille, tout chemin passe par une fusion annulée. Sans chemin : simple changement d'entreprise.
     */
    private static function rendueAilleurs(string $ws, int $contactId, string $famille): bool
    {
        return DB::selectOne(
            'SELECT 1 AS x FROM contacts c WHERE c.workspace_id = ? AND c.id = ? AND c.company_id <> ALL(?::bigint[]) AND EXISTS (
                WITH RECURSIVE liens AS MATERIALIZED (
                    SELECT garde_id AS de, absorbee_id AS vers FROM fusions_fiches WHERE workspace_id = ?
                    UNION ALL
                    SELECT absorbee_id, garde_id FROM fusions_fiches WHERE workspace_id = ?
                ), fiche(id) AS (
                    SELECT c.company_id
                    UNION
                    SELECT l.vers FROM fiche f JOIN liens l ON l.de = f.id
                ) SELECT 1 FROM fiche WHERE id = ANY(?::bigint[]))',
            [$ws, $contactId, $famille, $ws, $ws, $famille],
        ) !== null;
    }

    /** La personne retirée l'emporte sur son entreprise restée dans la liste. Un retrait y laisse toujours sa trace (`retire_le`) : sans trace, au doute, on retient. */
    private static function liste(string $ws, int $liste, string $famille, ?int $contactId): string
    {
        // Sans personne : la ligne de la fiche décide ; à défaut, les lignes de ses personnes (celles qui l'ont fait entrer).
        $contactId ??= 0;
        $sansContact = $contactId === 0;
        $l = DB::selectOne(
            'WITH lignes AS (
                SELECT m.contact_id, m.retire_le IS NOT NULL AS retiree, o.deleted_at IS NULL AND (c.deleted_at IS NULL OR c.id = ?) AS visible
                  FROM listes_manuelles_membres m JOIN contacts c ON c.id = m.contact_id JOIN companies o ON o.id = c.company_id AND o.workspace_id = m.workspace_id
                 WHERE m.workspace_id = ? AND m.liste_id = ? AND (m.contact_id = ANY(?::bigint[]) OR (? AND c.company_id = ANY(?::bigint[])))
                UNION ALL
                SELECT NULL, m.retire_le IS NOT NULL, true
                  FROM listes_manuelles_membres m JOIN companies o ON o.id = m.company_id AND o.workspace_id = m.workspace_id AND o.deleted_at IS NULL
                 WHERE m.workspace_id = ? AND m.liste_id = ? AND m.company_id = ANY(?::bigint[]))
             SELECT EXISTS (SELECT 1 FROM listes_manuelles WHERE workspace_id = ? AND id = ?) AS lisible,
                    COALESCE(bool_or(NOT retiree) FILTER (WHERE contact_id IS NOT NULL AND visible), false) AS personne_active,
                    COALESCE(bool_or(retiree) FILTER (WHERE contact_id IS NOT NULL AND (visible OR contact_id = ?)), false) AS personne_retiree,
                    COALESCE(bool_or(NOT retiree) FILTER (WHERE contact_id IS NULL), false) AS fiche_active,
                    COALESCE(bool_or(retiree) FILTER (WHERE contact_id IS NULL), false) AS fiche_retiree
               FROM lignes',
            [$contactId, $ws, $liste, $sansContact ? '{}' : self::memesPersonnes($ws, $contactId, $famille), $sansContact ? 'true' : 'false', $famille, $ws, $liste, $famille, $ws, $liste, $contactId],
        );

        return match (true) {
            $l === null || ! $l->lisible || (! $sansContact && $l->personne_active && $l->personne_retiree) => self::ILLISIBLE,
            $sansContact && $l->fiche_retiree && ! $l->fiche_active && self::listePeuplee($ws, $liste) => self::RETIREE,
            $sansContact && ($l->fiche_active || $l->personne_active) => self::DEDANS,
            $l->personne_active, $l->fiche_active && ! $l->personne_retiree => self::DEDANS,
            default => ($l->personne_retiree || $l->fiche_retiree) && self::listePeuplee($ws, $liste) ? self::RETIREE : self::ILLISIBLE,
        };
    }

    /** Reste-t-il un membre actif et visible ? Lu seulement avant un arrêt : coûteux à chaque départ sur une grande liste. */
    private static function listePeuplee(string $ws, int $liste): bool
    {
        return DB::selectOne(
            'SELECT 1 AS x FROM listes_manuelles_membres m LEFT JOIN contacts c ON c.id = m.contact_id AND c.deleted_at IS NULL
               JOIN companies o ON o.id = COALESCE(m.company_id, c.company_id) AND o.workspace_id = m.workspace_id AND o.deleted_at IS NULL
              WHERE m.workspace_id = ? AND m.liste_id = ? AND m.retire_le IS NULL LIMIT 1',
            [$ws, $liste],
        ) !== null;
    }

    /**
     * Même lecture que la sélection : une ligne « entreprise seule » ne vaut pas si des personnes de l'entreprise sont nommées dans le segment.
     * UNE instruction, donc un seul instantané : un recalcul (membres vidés puis remplis) ne peut pas s'intercaler. `refreshed_at` vide = incomplet
     * ({@see SuiviCalcul::incomplets()}).
     */
    private static function segment(string $ws, int $segment, string $famille, ?int $contactId, bool $fusionnee): string
    {
        // Sans personne : toute ligne du segment sur la fiche la garde dedans.
        $sansContact = $contactId === null ? 'true' : 'false';
        $personnes = $contactId === null ? '{}' : self::memesPersonnes($ws, $contactId, $famille);
        $l = DB::selectOne(
            'SELECT EXISTS (SELECT 1 FROM email_audiences WHERE workspace_id = ? AND id = ? AND (is_active OR deleted_at IS NOT NULL) AND refreshed_at IS NOT NULL) AS lisible,
                    (SELECT refreshed_at FROM email_audiences WHERE workspace_id = ? AND id = ?) AS calcule_le,
                    EXISTS (SELECT 1 FROM audience_members WHERE workspace_id = ? AND audience_id = ?) AS peuplee,
                    EXISTS (SELECT 1 FROM audience_members WHERE workspace_id = ? AND audience_id = ? AND contact_id = ANY(?::bigint[]))
                 OR EXISTS (SELECT 1 FROM audience_members WHERE workspace_id = ? AND audience_id = ? AND company_id = ANY(?::bigint[])
                             GROUP BY company_id HAVING count(contact_id) = 0 OR ?) AS dedans,
                    EXISTS (SELECT 1 FROM audience_members WHERE workspace_id = ? AND audience_id = ? AND company_id = ANY(?::bigint[])) AS famille_presente,
                    EXISTS (SELECT 1 FROM contacts c JOIN companies o ON o.id = c.company_id AND o.workspace_id = c.workspace_id AND o.deleted_at IS NULL
                             WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[]) AND c.deleted_at IS NULL)
                 OR (? AND EXISTS (SELECT 1 FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND deleted_at IS NULL)) AS retrouvee',
            [$ws, $segment, $ws, $segment, $ws, $segment, $ws, $segment, $personnes, $ws, $segment, $famille, $sansContact, $ws, $segment, $famille, $ws, $personnes, $sansContact, $ws, $famille],
        );

        return match (true) {
            $l === null || ! $l->lisible => self::ILLISIBLE,
            $l->dedans => self::DEDANS,
            // La fusion a mêlé une ligne « entreprise seule » et des lignes nommées : la première a pu cesser de valoir sans aucun retrait.
            $fusionnee && $l->famille_presente => self::ILLISIBLE,
            // Personne restée sur une fiche absorbée, sans homonyme lié (fusion ancienne) : le segment la nomme peut-être sous un autre identifiant.
            default => $l->peuplee && ($l->retrouvee || ! $fusionnee) && ! self::defusionneeDepuis($ws, $famille, (string) $l->calcule_le)
                ? self::RETIREE : self::ILLISIBLE,
        };
    }

    /**
     * Une fusion de la famille annulée depuis le calcul du segment ? Il a alors pu ne nommer que la fiche gardée. La date posée est celle de la FIN
     * du calcul, qui a pu lire les fiches bien avant : la marge est la durée au-delà de laquelle un calcul est tenu pour abandonné. La date est
     * celle lue avec les membres, pour qu'un recalcul intercalé ne blanchisse pas l'ancienne composition. Lu seulement avant un arrêt. Au doute : oui.
     */
    private static function defusionneeDepuis(string $ws, string $famille, string $calculeLe): bool
    {
        try {
            // Sous-transaction : après une erreur, la transaction du départ reste utilisable pour retenir.
            return DB::transaction(static fn (): bool => DB::selectOne(
                'SELECT 1 AS x FROM fusions_fiches WHERE workspace_id = ? AND (garde_id = ANY(?::bigint[]) OR absorbee_id = ANY(?::bigint[]))
                    AND annulee_at >= ?::timestamptz - make_interval(hours => ?) LIMIT 1',
                [$ws, $famille, $famille, $calculeLe, SuiviCalcul::ABANDON_HEURES],
            ) !== null);
        } catch (\Throwable $e) {
            report($e);

            return true;
        }
    }

    /** Retirer une étiquette efface sa ligne : son absence sur les fiches vivantes de la famille est un retrait certain. */
    private static function etiquette(string $ws, string $slug, string $famille): string
    {
        $l = DB::selectOne(
            'SELECT EXISTS (SELECT 1 FROM company_tag ct JOIN companies o ON o.id = ct.company_id WHERE ct.tag_id = t.id AND o.workspace_id = t.workspace_id AND o.deleted_at IS NULL
                             AND ct.company_id = ANY(?::bigint[])) AS dedans,
                    EXISTS (SELECT 1 FROM company_tag ct JOIN companies o ON o.id = ct.company_id WHERE ct.tag_id = t.id AND o.workspace_id = t.workspace_id AND o.deleted_at IS NULL) AS peuplee
               FROM tags t WHERE t.workspace_id = ? AND t.slug = ?',
            [$famille, $ws, $slug],
        );

        return match (true) {
            $l === null => self::vivante($ws, $famille) ? self::DEDANS : self::ILLISIBLE, // étiquette supprimée
            $l->dedans => self::DEDANS,
            default => $l->peuplee && self::vivante($ws, $famille) ? self::RETIREE : self::ILLISIBLE,
        };
    }

    private static function vivante(string $ws, string $famille): bool
    {
        return DB::selectOne('SELECT 1 AS x FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[]) AND deleted_at IS NULL LIMIT 1', [$ws, $famille]) !== null;
    }

    /** La personne et ses homonymes liés par une fusion, de proche en proche, sur les fiches de la famille seulement (un lien survit à l'annulation). */
    private static function memesPersonnes(string $ws, int $contactId, string $famille): string
    {
        $cle = FusionFiches::CLE_HOMONYMES;
        $ids = array_column(DB::select(
            "WITH RECURSIVE p(id) AS (
                SELECT ?::bigint
                UNION
                SELECT h.id FROM p JOIN contacts c ON c.id = p.id AND c.workspace_id = ?
                  CROSS JOIN LATERAL jsonb_array_elements_text(CASE WHEN jsonb_typeof(c.metadata -> '{$cle}') = 'array' THEN c.metadata -> '{$cle}' ELSE '[]'::jsonb END) AS lien(id)
                  JOIN contacts h ON h.id = lien.id::bigint AND h.workspace_id = c.workspace_id AND h.company_id = ANY(?::bigint[])
             ) SELECT id FROM p",
            [$contactId, $ws, $famille],
        ), 'id');

        return '{' . implode(',', $ids) . '}';
    }
}
