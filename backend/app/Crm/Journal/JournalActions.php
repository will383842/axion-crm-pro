<?php

namespace App\Crm\Journal;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * CRM v2 · L8-03 — écriture STRICTE du journal des droits et des comptes.
 *
 * Contrairement à `AuditLogger` (fail-open), un échec ici n'est jamais avalé : l'exception remonte
 * en 503 et la transaction du geste (appel dans la transaction existante) est annulée.
 * Le contexte ne garde jamais de secret : toute clé contenant « password », « passe » ou « token » est retirée.
 */
class JournalActions
{
    /**
     * @param  array<string, mixed>  $contexte
     */
    public function ecrire(string $action, string $typeRessource, string $idRessource, array $contexte = []): void
    {
        $espace = app()->bound('workspace.id') ? app('workspace.id') : Auth::user()?->current_workspace_id;
        if (! $espace) {
            abort(503, 'Journal indisponible.');
        }

        try {
            DB::table('business_events')->insert([
                'workspace_id' => $espace,
                'actor_user_id' => Auth::id(),
                'action' => $action,
                'resource_type' => $typeRessource,
                'resource_id' => $idRessource,
                'context' => json_encode($this->nettoyer($contexte), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
            abort(503, 'Journal indisponible.');
        }
    }

    /** Empreinte stable d'une adresse : l'adresse elle-même n'est jamais écrite. */
    public function empreinte(string $adresse): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($adresse)), (string) config('app.key'));
    }

    /**
     * @param  array<array-key, mixed>  $contexte
     * @return array<array-key, mixed>
     */
    private function nettoyer(array $contexte): array
    {
        $sortie = [];
        foreach ($contexte as $cle => $valeur) {
            if (is_string($cle) && preg_match('/password|passe|token/i', $cle) === 1) {
                continue;
            }
            $sortie[$cle] = is_array($valeur) ? $this->nettoyer($valeur) : $valeur;
        }

        return $sortie;
    }
}
