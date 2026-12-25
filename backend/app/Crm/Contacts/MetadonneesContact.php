<?php

namespace App\Crm\Contacts;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Écrire dans `contacts.metadata` SANS relire puis réécrire tout le contenu : seules les clés données sont fusionnées, dans la même
 * instruction SQL. Une clé posée entre-temps par un autre traitement (`telephone_ecarte_le`, `opposition_presse_le`,
 * `mis_a_l_ecart_le`…) survit donc toujours. Garde : `EcrituresMetadataContactTest`.
 */
final class MetadonneesContact
{
    /** Un contenu qui n'est pas un objet (« [] ») ne garderait pas les clés. */
    private const OBJET = "CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END";

    /**
     * À poser sur la colonne `metadata` d'un `update()` qui écrit aussi d'autres colonnes.
     *
     * @param  array<string, mixed>  $cles
     */
    public static function fusion(array $cles): Expression
    {
        return DB::raw(self::OBJET . ' || ' . DB::getPdo()->quote(self::json($cles)) . '::jsonb');
    }

    /**
     * Pose ces clés, en remplaçant leur valeur. Rien n'est écrit si elles y sont déjà.
     *
     * @param  array<string, mixed>  $cles
     */
    public static function poser(int $contactId, array $cles): void
    {
        $json = self::json($cles);
        DB::update('UPDATE contacts SET metadata = ' . self::OBJET . ' || ?::jsonb WHERE id = ? AND deleted_at IS NULL AND NOT (' . self::OBJET . ' @> ?::jsonb)', [$json, $contactId, $json]);
    }

    /**
     * Pose seulement celles de ces clés qui manquent : une clé présente, même nulle, garde sa valeur.
     *
     * @param  array<string, mixed>  $cles
     */
    public static function completer(int $contactId, array $cles): void
    {
        $json = self::json($cles);
        DB::update(
            'UPDATE contacts SET metadata = ?::jsonb || ' . self::OBJET . ' WHERE id = ? AND deleted_at IS NULL
             AND EXISTS (SELECT 1 FROM jsonb_object_keys(?::jsonb) AS cle WHERE NOT jsonb_exists(' . self::OBJET . ', cle))',
            [$json, $contactId, $json],
        );
    }

    /** @param  array<string, mixed>  $cles */
    private static function json(array $cles): string
    {
        return json_encode((object) $cles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
