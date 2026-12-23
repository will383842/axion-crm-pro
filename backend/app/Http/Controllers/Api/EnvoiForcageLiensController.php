<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\GardeLiens;
use App\Models\User;
use App\Services\Auth\ConfirmationForte;
use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * ENV-L5B — forçage des motifs de niveau 2 du contrôle des liens. Réservé à un OPÉRATEUR PLATEFORME (liste d'identifiants posée
 * dans l'environnement, jamais une permission), avec double authentification propre au geste, jamais par jeton d'API.
 */
class EnvoiForcageLiensController extends ApiController
{
    public function forcer(Request $request, string $id, ConfirmationForte $confirmation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (self::jetonDApi($user->currentAccessToken())) {
            return $this->refus('jeton_refuse', 'Le forçage se fait depuis la console, jamais avec un jeton d’API.', 403);
        }
        if (! in_array((string) $user->id, GardeLiens::operateurs(), true)) {
            return $this->refus('operateur_requis', 'Le forçage est réservé à l’opérateur de la plateforme.', 403);
        }
        $motif = $request->json('motif');
        $hotes = $request->json('hotes');
        if (! is_string($motif) || mb_strlen(trim($motif)) < 10 || mb_strlen(trim($motif)) > 500) {
            return $this->refus('validation', 'Le motif compte de 10 à 500 caractères.', 422);
        }
        if (! is_array($hotes) || $hotes === [] || count($hotes) > 20
            || array_filter($hotes, fn ($h) => ! is_string($h) || preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9-]{2,}$/i', $h) !== 1) !== []) {
            return $this->refus('validation', 'Donnez de 1 à 20 hôtes (nom de domaine seul, sans « https:// »).', 422);
        }
        $ws = (string) WorkspaceContext::current();
        $campagne = DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $id)->first(['version']);
        if ($campagne === null) {
            return $this->refus('introuvable', 'Campagne introuvable.', 404);
        }
        $refus = $confirmation->exiger($request, $user, 'envoi.confirmation', ['droit' => 'envoi.forcer']);
        if ($refus !== null) {
            return $refus;
        }

        $hotes = array_values(array_unique(array_map(fn (string $h) => strtolower($h), array_values($hotes))));
        sort($hotes);
        DB::table('envoi_liens_forcages')->insert([
            'workspace_id' => $ws, 'campagne_id' => $id, 'campagne_version' => (int) $campagne->version,
            'empreinte_contenu' => (string) GardeLiens::empreinteContenu($ws, $id), 'empreinte_hotes' => ControleurLiens::empreinteHotes($hotes),
            'hotes' => json_encode($hotes, JSON_THROW_ON_ERROR), 'force_par' => (string) $user->id, 'motif' => trim($motif),
        ]);
        AuditLogger::log('envoi.liens.force', ['workspace_id' => $ws, 'campagne_id' => $id, 'hotes' => $hotes]);

        return response()->json([
            'hotes' => $hotes,
            'avertissement' => 'Ce forçage reste sans effet tant que ces hôtes ne sont pas autorisés sur le serveur d’envoi (limites.json). '
                . 'Un lien vers le domaine principal (' . config('envoi.liens.site_principal') . ') reste refusé, même forcé.',
        ], 201);
    }

    /** La console porte un `TransientToken` (cookie) ; un jeton d'API est un `PersonalAccessToken`. */
    private static function jetonDApi(mixed $jeton): bool
    {
        return $jeton instanceof PersonalAccessToken;
    }

    private function refus(string $code, string $message, int $statut): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $statut);
    }
}
