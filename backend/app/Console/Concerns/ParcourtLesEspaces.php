<?php

namespace App\Console\Concerns;

use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pour une commande qui sert TOUS les espaces : le corps est joué une fois par espace, l'espace courant posé.
 *
 * Sous le rôle applicatif (`axion_app`, RLS forcée), un UPDATE ou un SELECT sans espace courant ne voit aucune ligne
 * et la commande finit en succès sans rien faire ; un INSERT est refusé (42501). Le corps filtre AUSSI sur
 * `workspace_id` : sous le propriétaire, qui contourne la RLS, chaque espace ne doit être traité qu'une fois.
 */
trait ParcourtLesEspaces
{
    /**
     * @param  Closure(string): int  $corps  reçoit l'identifiant de l'espace, rend un code de sortie
     * @return int le plus haut code de sortie (0 si tous ont réussi)
     */
    protected function dansChaqueEspace(Closure $corps): int
    {
        $code = self::SUCCESS;
        // Les espaces à la corbeille ne sont plus tenus à jour (comme `audiences:full-refresh`).
        foreach (DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id') as $espace) {
            $espace = (string) $espace;
            $code = max($code, WorkspaceContext::run($espace, static fn (): int => $corps($espace)));
        }

        return $code;
    }

    /**
     * Comme `dansChaqueEspace`, pour les seuls espaces ACTIFS, et l'erreur d'un espace n'arrête pas les autres : elle est
     * journalisée (type d'erreur et espace, sans donnée) et la commande sort en échec.
     *
     * @param  Closure(string): int  $corps
     */
    protected function dansChaqueEspaceActif(Closure $corps): int
    {
        $code = self::SUCCESS;
        foreach (DB::table('workspaces')->whereNull('deleted_at')->where('is_active', true)->orderBy('id')->pluck('id') as $espace) {
            $espace = (string) $espace;
            try {
                $code = max($code, WorkspaceContext::run($espace, static fn (): int => $corps($espace)));
            } catch (Throwable $e) {
                $code = max($code, self::FAILURE);
                Log::error($this->getName() . ' : espace en erreur, les autres continuent.', ['workspace_id' => $espace, 'exception' => $e::class]);
            }
        }

        return $code;
    }
}
