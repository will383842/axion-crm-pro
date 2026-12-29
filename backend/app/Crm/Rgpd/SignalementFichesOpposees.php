<?php

namespace App\Crm\Rgpd;

use App\Crm\Opposition\FormesAdresse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Une opposition reçue du site signale, comme celle traitée au CRM, les fiches ENTREPRISE qui portent encore un numéro de la personne : la même demande
 * RGPD « opposition », close, avec `result.fiches_entreprise` que l'écran des demandes affiche. Rien n'est vidé ni supprimé, rien ne repart vers le site
 * (`origin`). Une demande par adresse et par espace : un rejeu la met à jour. Aucune fiche : aucune demande. À appeler dans le contexte de l'espace, hors
 * transaction, l'opposition déjà validée.
 */
final class SignalementFichesOpposees
{
    private const ORIGINE = 'site-sync-gdpr';

    /** @param  list<string>  $telephones */
    public static function signaler(string $espace, string $email, array $telephones): void
    {
        $email = mb_strtolower(trim($email));
        try {
            $fiches = EffacementCoordonneesFiches::entreprisesAuxNumeros($email, $telephones, $espace);
        } catch (Throwable $e) { // jamais le message : il cite l'adresse et les numéros
            Log::error('rgpd.fiches_entreprise non cherchées', ['workspace_id' => $espace, 'exception' => $e::class]);
            $fiches = null; // « recherche non faite », qui n'est pas « aucune »
        }
        if ($fiches !== null && $fiches['total'] === 0 && ! $fiches['coupee']) {
            return;
        }

        DB::transaction(static function () use ($espace, $email, $fiches): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['rgpd_requests.opposition.site|' . $espace . '|' . $email]);
            $existante = DB::table('rgpd_requests')->where('workspace_id', $espace)->where('type', 'opposition')->whereIn('subject_email', FormesAdresse::casses($email))
                ->whereRaw("metadata ->> 'origin' = ?", [self::ORIGINE])->value('id');
            $metadata = json_encode(['origin' => self::ORIGINE, 'result' => ['fiches_entreprise' => $fiches]], JSON_THROW_ON_ERROR);
            if ($existante !== null) {
                // Une recherche manquée n'efface pas la liste déjà relevée.
                $fiches === null || DB::table('rgpd_requests')->where('id', $existante)->update(['metadata' => $metadata, 'updated_at' => now()]);

                return;
            }
            DB::table('rgpd_requests')->insert(['workspace_id' => $espace, 'type' => 'opposition', 'status' => 'done', 'subject_email' => $email,
                'requested_at' => now(), 'processed_at' => now(), 'metadata' => $metadata, 'created_at' => now(), 'updated_at' => now()]);
        });
    }
}
