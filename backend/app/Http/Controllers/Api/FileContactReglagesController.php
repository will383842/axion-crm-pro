<?php

namespace App\Http\Controllers\Api;

use App\Crm\FileContact\ReglagesFileContact;
use App\Crm\Journal\JournalActions;
use App\Http\Controllers\Concerns\VerrouOptimiste;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * V4-15 — Réglages > file de contact (propriétaire : `workspaces.manage`). Chaque changement est écrit au journal dans
 * la même transaction. Ces réglages ne déclenchent ni appel ni envoi.
 *
 * Deux onglets : `ETag` porte l'état lu, `If-Match` le renvoie, et l'écriture est refusée (409) si l'état a changé entre-temps.
 */
class FileContactReglagesController extends ApiController
{
    use VerrouOptimiste;

    public function show(): JsonResponse
    {
        return $this->rendre(ReglagesFileContact::lire($this->espace()));
    }

    public function update(Request $r, JournalActions $journal): JsonResponse
    {
        $voulus = array_intersect_key((array) $r->json()->all(), ReglagesFileContact::DEFAUTS);
        $erreurs = ReglagesFileContact::erreurs($voulus);
        if ($erreurs !== []) {
            return response()->json(['message' => (string) reset($erreurs), 'errors' => $erreurs], 422);
        }
        $voulus = array_replace(ReglagesFileContact::DEFAUTS, $voulus);
        $espace = $this->espace();

        return DB::transaction(function () use ($r, $espace, $voulus, $journal): JsonResponse {
            $ligne = DB::table('workspaces')->where('id', $espace)->whereNull('deleted_at')->lockForUpdate()->first(['settings']);
            abort_if($ligne === null, 404);
            $avant = ReglagesFileContact::lire($espace);
            $this->refuserSiVersionPerimee($r, $this->etat($avant));
            if ($avant == $voulus) { // `==` : JSONB ne garde pas l'ordre des clés ; les types sont validés plus haut
                return $this->rendre($avant);
            }
            $settings = json_decode((string) $ligne->settings, true) ?: [];
            $settings[ReglagesFileContact::CLE] = $voulus;
            DB::table('workspaces')->where('id', $espace)->whereNull('deleted_at')
                ->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            $journal->ecrire('file_contact.reglages_modifies', 'workspace', $espace, ['avant' => $avant, 'apres' => $voulus]);

            return $this->rendre(ReglagesFileContact::lire($espace)); // relus : le jeton doit être celui de la prochaine lecture
        });
    }

    /** @param  array<string, mixed>  $reglages */
    private function rendre(array $reglages): JsonResponse
    {
        return $this->ok($reglages)->header('ETag', $this->jetonDeVersion($this->etat($reglages)));
    }

    /**
     * Les SEULS réglages de la file : un autre réglage de l'espace qui change n'est pas un conflit.
     *
     * @param  array<string, mixed>  $reglages
     */
    private function etat(array $reglages): Workspace
    {
        return (new Workspace)->setRawAttributes([ReglagesFileContact::CLE => json_encode($reglages)]);
    }

    private function espace(): string
    {
        return $this->espaceCourantOuNull() ?? abort(404);
    }
}
