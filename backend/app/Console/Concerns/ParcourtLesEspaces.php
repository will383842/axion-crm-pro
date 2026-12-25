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
     * @param  bool  $corbeille  les espaces à la corbeille aussi : pour une sonde, une donnée y reste stockée
     * @return int le plus haut code de sortie (0 si tous ont réussi)
     */
    protected function dansChaqueEspace(Closure $corps, bool $corbeille = false): int
    {
        $code = self::SUCCESS;
        // Les espaces à la corbeille ne sont plus tenus à jour (comme `audiences:full-refresh`).
        foreach (DB::table('workspaces')->when(! $corbeille, static fn ($q) => $q->whereNull('deleted_at'))->orderBy('id')->pluck('id') as $espace) {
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

    /**
     * Le corps d'une sonde, pour `dansChaqueEspace(…, corbeille: true)` : additionne les nombres lus dans chaque espace. Un espace en
     * erreur n'arrête pas les autres, mais il est compté : « rien trouvé » n'est vrai que si tout a été lu.
     *
     * @param  Closure(string): object  $compter  LECTURE SEULE ; rend une ligne de nombres
     * @param  array<string, int>  $sommes
     * @return Closure(string): int
     */
    protected function additionner(Closure $compter, array &$sommes, int &$illisibles): Closure
    {
        return function (string $espace) use ($compter, &$sommes, &$illisibles): int {
            try {
                foreach ((array) $compter($espace) as $cle => $nombre) {
                    $sommes[$cle] = ($sommes[$cle] ?? 0) + (int) $nombre;
                }
            } catch (Throwable $e) {
                $illisibles++;
                Log::error($this->getName() . ' : espace illisible, les autres sont lus.', ['workspace_id' => $espace, 'exception' => $e::class]);
            }

            return self::SUCCESS;
        };
    }

    /** Pourquoi la sonde ne peut PAS conclure ; null si tout a été lu et qu'il y avait quelque chose à lire. */
    protected function lectureManquee(int $lues, int $illisibles, string $quoi): ?string
    {
        return match (true) {
            $lues === 0 => "SONDE AVEUGLE : aucune {$quoi} n'a pu etre lue ({$illisibles} espace(s) en erreur). Ce n'est PAS un zero constate : rien n'a ete verifie.",
            $illisibles > 0 => "SONDE PARTIELLE : {$illisibles} espace(s) n'ont pas pu etre lus. Le compte est INCOMPLET : on ne peut pas dire qu'il n'y a rien.",
            default => null,
        };
    }
}
