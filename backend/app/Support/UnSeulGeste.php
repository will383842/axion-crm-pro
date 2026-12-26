<?php

namespace App\Support;

use App\Support\Partners\IdempotencePartners;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Double clic sur un geste de la console : une seule action, et le second appel rend le compte rendu du premier.
 *
 * Même en-tête (`Idempotency-Key`) et même registre que le canal Partners ({@see IdempotencePartners}), qui n'est pas réutilisé tel
 * quel : il joue le traitement dans SA transaction, ce que ne supportent ni le départ d'une collecte (mise en file après validation) ni
 * un import par paquets. Ici, un verrou de session fait attendre le second appel, qui lit ensuite le registre.
 *
 * - La clé est rangée hachée avec l'espace et le compte : personne ne relit le geste d'un autre. Le registre ne garde qu'un identifiant.
 * - Seul un geste réussi est retenu (le traitement rend un résumé) : après un refus ou une panne, la même clé réessaie pour de bon.
 * - Sans en-tête, rien ne change.
 */
final class UnSeulGeste
{
    /**
     * @param  Closure(): array{0: JsonResponse, 1: ?string}  $faire  joue le geste ; rend la réponse et, s'il a réussi, l'identifiant de son résultat
     * @param  Closure(string): JsonResponse  $relire  la réponse du premier appel, d'après cet identifiant
     */
    public static function executer(Request $r, string $geste, string $espace, Closure $faire, Closure $relire): JsonResponse
    {
        $cle = $r->header(IdempotencePartners::ENTETE);
        if ($cle === null || $cle === '') {
            return $faire()[0];
        }
        if (preg_match(IdempotencePartners::MOTIF_CLE, $cle) !== 1) {
            return response()->json(['error' => 'cle_idempotence_invalide', 'message' => 'Demande illisible : rechargez la page, puis recommencez.'], 400);
        }

        $route = 'console:' . $geste;
        $cle = hash('sha256', $espace . '|' . $r->user()?->getAuthIdentifier() . '|' . $cle);
        $empreinte = hash('sha256', implode("\n", [$r->method(), $r->path(), (string) $r->header('If-Match'), $r->getContent()]));
        $verrou = $route . '|' . $cle;

        DB::select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$verrou]);
        try {
            $deja = DB::table(IdempotencePartners::TABLE)->where('route', $route)->where('cle_idempotence', $cle)->first(['empreinte_corps', 'resume_reponse']);
            if ($deja !== null) {
                return hash_equals((string) $deja->empreinte_corps, $empreinte)
                    ? $relire((string) $deja->resume_reponse)->header('Idempotent-Replayed', 'true')
                    : response()->json(['error' => 'cle_reutilisee', 'message' => 'Cette demande a déjà servi pour autre chose : rechargez la page, puis recommencez.'], 409);
            }

            [$reponse, $resume] = $faire();
            if ($resume !== null) {
                DB::table(IdempotencePartners::TABLE)->insert([
                    'route' => $route, 'cle_idempotence' => $cle, 'empreinte_corps' => $empreinte,
                    'code_reponse' => $reponse->getStatusCode(), 'resume_reponse' => $resume, 'recu_le' => now(),
                ]);
            }

            return $reponse;
        } finally {
            try {
                DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$verrou]);
            } catch (Throwable) {
                // Connexion perdue ou transaction avortée : le verrou tombe avec la connexion, l'erreur d'origine reste celle qui remonte.
            }
        }
    }
}
