<?php

namespace App\Http\Controllers\Api;

use App\Crm\FileContact\ReglagesFileContact;
use App\Crm\Journal\JournalActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * V4-15 — Réglages > file de contact (propriétaire : `workspaces.manage`). Chaque changement est écrit au journal dans
 * la même transaction. Ces réglages ne déclenchent ni appel ni envoi.
 */
class FileContactReglagesController extends ApiController
{
    public function show(): JsonResponse
    {
        return $this->ok(ReglagesFileContact::lire($this->espace()));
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

        DB::transaction(function () use ($espace, $voulus, $journal): void {
            $ligne = DB::table('workspaces')->where('id', $espace)->whereNull('deleted_at')->lockForUpdate()->first(['settings']);
            abort_if($ligne === null, 404);
            $avant = ReglagesFileContact::lire($espace);
            if ($avant == $voulus) { // `==` : JSONB ne garde pas l'ordre des clés ; les types sont validés plus haut
                return;
            }
            $settings = json_decode((string) $ligne->settings, true) ?: [];
            $settings[ReglagesFileContact::CLE] = $voulus;
            DB::table('workspaces')->where('id', $espace)->whereNull('deleted_at')
                ->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            $journal->ecrire('file_contact.reglages_modifies', 'workspace', $espace, ['avant' => $avant, 'apres' => $voulus]);
        });

        return $this->ok($voulus);
    }

    private function espace(): string
    {
        return $this->espaceCourantOuNull() ?? abort(404);
    }
}
