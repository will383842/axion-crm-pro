<?php

namespace App\Crm\Rgpd;

use App\Crm\Opposition\FormesAdresse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Une opposition reçue du site signale, comme celle traitée au CRM, les fiches ENTREPRISE qui portent encore un numéro de la personne : la même demande
 * RGPD « opposition », close, avec `result.fiches_entreprise` que l'écran des demandes affiche. Rien n'est vidé ni supprimé, rien ne repart vers le site
 * (`origin`). Une demande par adresse et par espace : un rejeu relève de nouveau les fiches et garde le reste de la demande. Aucune fiche : aucune demande.
 * À appeler dans le contexte de l'espace, hors transaction, l'opposition déjà validée.
 */
final class SignalementFichesOpposees
{
    private const ORIGINE = 'site-sync-gdpr';

    /**
     * @param  list<string>  $telephones
     * @param  ?int  $trace  l'activité de l'opposition : la demande porte le jour de sa réception, même si la tâche est reprise plus tard
     * @return bool faux si la recherche des fiches a échoué : la demande dit « recherche non faite », à compléter par un rejeu
     */
    public static function signaler(string $espace, string $email, array $telephones, ?int $trace = null): bool
    {
        $email = mb_strtolower(trim($email));
        try {
            $fiches = EffacementCoordonneesFiches::entreprisesAuxNumeros($email, $telephones, $espace);
        } catch (Throwable $e) { // jamais le message : il cite l'adresse et les numéros
            Log::error('rgpd.fiches_entreprise non cherchées', ['workspace_id' => $espace, 'exception' => $e::class]);
            $fiches = null; // « recherche non faite », qui n'est pas « aucune »
        }
        $aucune = $fiches !== null && $fiches['total'] === 0 && ! $fiches['coupee'];

        DB::transaction(static function () use ($espace, $email, $fiches, $aucune, $trace): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['rgpd_requests.opposition.site|' . $espace . '|' . $email]);
            $existante = DB::table('rgpd_requests')->where('workspace_id', $espace)->where('type', 'opposition')->whereIn('subject_email', FormesAdresse::casses($email))
                ->whereRaw("metadata ->> 'origin' = ?", [self::ORIGINE])->first([
                    'id', DB::raw("jsonb_typeof(metadata -> 'result' -> 'fiches_entreprise') = 'null' AS non_cherchee"),
                ]);
            // Aucune fiche : aucune demande créée, et une liste déjà relevée reste. Seule une « recherche non faite » est complétée.
            if ($aucune && ! ($existante->non_cherchee ?? false)) {
                return;
            }
            $metadata = json_encode(['origin' => self::ORIGINE, 'result' => ['fiches_entreprise' => $fiches]], JSON_THROW_ON_ERROR);
            if ($existante !== null) {
                // Une recherche manquée n'efface pas la liste déjà relevée ; ce qu'un autre traitement a noté sur la demande ({@see TransmissionsDuDemandeur}) reste.
                $fiches === null || DB::update("UPDATE rgpd_requests SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || ?::jsonb, updated_at = ? WHERE id = ?", [$metadata, now(), $existante->id]);

                return;
            }
            $recue = $trace === null ? null : DB::table('activities')->where('workspace_id', $espace)->where('id', $trace)->value('created_at');
            DB::table('rgpd_requests')->insert(['workspace_id' => $espace, 'type' => 'opposition', 'status' => 'done', 'subject_email' => $email,
                'requested_at' => $recue ?? now(), 'processed_at' => now(), 'metadata' => $metadata, 'created_at' => now(), 'updated_at' => now()]);
        });

        return $fiches !== null;
    }
}
