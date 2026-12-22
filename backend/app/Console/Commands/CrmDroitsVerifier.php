<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * L8-09 — Vérifie la cohérence des droits : pour chaque compte actif d'un espace, `user_workspaces.role_slug`
 * (vérité du schéma) doit être EXACTEMENT l'unique rôle Spatie que le compte porte dans cet espace.
 *
 * LECTURE SEULE : aucune écriture, aucune correction automatique. Échoue (code 1) et NOMME chaque compte
 * incohérent par son identifiant — jamais par son adresse.
 */
class CrmDroitsVerifier extends Command
{
    protected $signature = 'crm:droits:verifier';

    protected $description = 'Vérifie que le rôle de chaque compte (user_workspaces) correspond à son rôle Spatie (lecture seule)';

    public function handle(): int
    {
        $liens = DB::table('user_workspaces')->whereNull('revoked_at')
            ->orderBy('workspace_id')->orderBy('user_id')
            ->get(['user_id', 'workspace_id', 'role_slug']);

        $portes = [];
        $lignes = DB::table('model_has_roles as mr')
            ->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.model_type', 'like', '%User')
            ->get(['mr.model_id', 'mr.team_id', 'r.name']);
        foreach ($lignes as $l) {
            $portes[$l->model_id . '|' . $l->team_id][] = $l->name;
        }

        $incoherents = [];
        foreach ($liens as $lien) {
            $roles = $portes[$lien->user_id . '|' . $lien->workspace_id] ?? [];
            if ($roles !== [$lien->role_slug]) {
                $incoherents[] = (string) $lien->user_id;
            }
        }

        if ($incoherents === []) {
            $this->info(sprintf('Droits cohérents : %d compte(s) vérifié(s).', count($liens)));

            return self::SUCCESS;
        }

        $this->error(sprintf('%d compte(s) incohérent(s) (identifiants) :', count($incoherents)));
        foreach (array_unique($incoherents) as $id) {
            $this->line($id);
        }

        return self::FAILURE;
    }
}
