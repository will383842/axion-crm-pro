<?php

namespace App\Crm\Ingest;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * MC-06 — l'empreinte de ce que l'écran « À valider » a montré : la transmission et l'état de CHAQUE fiche candidate (valeurs comparées,
 * origines, corbeille, étiquettes de protection). La validation la renvoie ; si elle a changé, rien n'est écrit (409 `situation_changee`).
 * HMAC à la clé de l'application : elle ne laisse deviner aucune valeur. Rien d'autre ne sort d'ici.
 */
final class EmpreinteSituation
{
    private const ENTREPRISE = ['id', 'siren', 'siret', 'denomination', 'postcode', 'city', 'website', 'field_origins'];

    private const PERSONNE = ['id', 'company_id', 'first_name', 'last_name', 'title', 'email', 'phone', 'field_origins'];

    /** @param  stdClass  $ligne  ligne de `reseau_enrichissements` (statut, action_proposee, charge, candidats) */
    public static function de(string $espace, stdClass $ligne): string
    {
        $candidats = AppliquerEnrichissement::candidats($ligne->candidats) ?? ['entreprise' => [], 'personne' => []];
        $entreprises = array_keys($candidats['entreprise']);
        $etat = [
            (int) $ligne->id, $ligne->statut, $ligne->action_proposee, $ligne->charge, $ligne->candidats,
            DB::table('companies')->where('workspace_id', $espace)->whereIn('id', $entreprises)->orderBy('id')->get([...self::ENTREPRISE, 'deleted_at'])->all(),
            DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', array_keys($candidats['personne']))->orderBy('id')->get([...self::PERSONNE, 'deleted_at'])->all(),
            DB::table('company_tag')->whereIn('company_id', $entreprises)->orderBy('company_id')->orderBy('tag_id')->get(['company_id', 'tag_id'])->all(),
        ];

        return hash_hmac('sha256', json_encode($etat, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
