<?php

namespace App\Crm\ReseauApporteurs;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * UNE ligne par personne, quand sa référence change (candidat, puis apporteur sous contrat). À appeler dans la transaction de la réception.
 *
 * Toutes les réceptions de l'espace passent l'une après l'autre ({@see self::verrouiller()}) : deux messages qui se croisent ne créent pas deux lignes.
 * Une référence remplacée est gardée dans `references_precedentes` : un message en retard retrouve la personne au lieu d'en créer une autre.
 */
final class ReferencesApporteur
{
    public static function verrouiller(string $espace): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['reseau_apporteurs.reception|' . $espace]);
    }

    /** L'identifiant de la fiche qui porte aujourd'hui cette référence. */
    public static function courante(string $espace, string $reference): ?string
    {
        $id = DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where('reference_externe', $reference)->value('id');

        return is_string($id) ? $id : null;
    }

    /** La fiche dont cette référence a été remplacée ; null si la référence est courante ou inconnue. */
    public static function remplacee(string $espace, string $reference): ?stdClass
    {
        return DB::selectOne('SELECT id, emis_le FROM reseau_apporteurs WHERE workspace_id = ? AND ? = ANY(references_precedentes)', [$espace, $reference]);
    }

    /**
     * Donne la nouvelle référence à la fiche de l'ancienne. L'ancienne inconnue : rien à renommer ni à fusionner, le message suit son cours et
     * {@see self::retenir()} la gardera.
     *
     * @return bool vrai si la fiche vient de changer de référence
     *
     * @throws ReferenceDejaPrise
     */
    public static function remplacer(string $espace, string $nouvelle, string $ancienne): bool
    {
        if (! str_starts_with($ancienne, ContratSynchro::PREFIXE_CANDIDAT)) {
            throw new ReferenceDejaPrise;
        }
        $nouvelleFiche = self::courante($espace, $nouvelle);
        $dejaPar = self::remplacee($espace, $ancienne);
        if ($dejaPar !== null) {
            return $dejaPar->id === $nouvelleFiche ? false : throw new ReferenceDejaPrise; // déjà fait, ou fait par une autre
        }
        if ($nouvelleFiche !== null) {
            return self::courante($espace, $ancienne) === null ? false : throw new ReferenceDejaPrise; // deux fiches : jamais de fusion
        }

        return DB::update(
            'UPDATE reseau_apporteurs SET reference_externe = ?, references_precedentes = array_append(references_precedentes, ?::text) WHERE workspace_id = ? AND reference_externe = ?',
            [$nouvelle, $ancienne, $espace, $ancienne],
        ) === 1;
    }

    public static function retenir(string $espace, string $id, string $ancienne): void
    {
        DB::update(
            'UPDATE reseau_apporteurs SET references_precedentes = array_append(references_precedentes, ?::text) WHERE workspace_id = ? AND id = ? AND NOT (?::text = ANY(references_precedentes))',
            [$ancienne, $espace, $id, $ancienne],
        );
    }

    /**
     * Ajoute des empreintes, n'en retire jamais : une ancienne adresse reste bloquée. Vaut aussi pour un message en retard.
     *
     * @param  list<string>  $empreintes
     * @return list<string> celles que la fiche n'avait pas
     */
    public static function bloquer(string $espace, string $id, array $empreintes): array
    {
        if ($empreintes === []) {
            return [];
        }
        $recues = '{' . implode(',', $empreintes) . '}';
        $neuves = array_map(static fn (stdClass $l): string => (string) $l->e, DB::select(
            'SELECT DISTINCT e FROM reseau_apporteurs r, unnest(?::text[]) AS e WHERE r.workspace_id = ? AND r.id = ? AND NOT (e = ANY(r.empreintes))',
            [$recues, $espace, $id],
        ));
        DB::update(
            'UPDATE reseau_apporteurs SET empreintes = ARRAY(SELECT DISTINCT e FROM unnest(empreintes || ?::text[]) AS e ORDER BY e)
              WHERE workspace_id = ? AND id = ? AND NOT (empreintes @> ?::text[])',
            [$recues, $espace, $id, $recues],
        );

        return array_values($neuves);
    }
}
