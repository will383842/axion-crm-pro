<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\Liens\LectureLiens;
use App\Envoi\Liens\MotifLien;
use App\Models\User;
use App\Services\Auth\ConfirmationForte;
use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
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
    /** Messages retenus et autorisations passées (lecture seule, `users.manage`). `peut_autoriser` suit EXACTEMENT les refus de `forcer`. */
    public function lire(Request $request, string $id, LectureLiens $lecture): JsonResponse
    {
        $etat = $lecture->pour((string) WorkspaceContext::current(), $id);
        if ($etat === null) {
            return $this->refus('introuvable', 'Campagne introuvable.', 404);
        }
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'maintenant' => CarbonImmutable::now()->toIso8601ZuluString(),
            'mode' => GardeLiens::bloque() ? 'bloquer' : 'avertir', // le mode RÉEL : l'envoi réel actif bloque toujours
            'surveillance_active' => config('envoi.liens.surveillance_active') === true, // éteinte : aucune reprise d'hôte possible
            'site_principal' => (string) config('envoi.liens.site_principal'),
            'peut_autoriser' => $user->can('workspaces.manage') && in_array((string) $user->id, GardeLiens::operateurs(), true)
                && ! self::jetonDApi($user->currentAccessToken()),
        ] + $etat);
    }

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
        if (! is_array($hotes) || $hotes === [] || count($hotes) > LectureLiens::HOTES_MAX
            || array_filter($hotes, fn ($h) => ! is_string($h) || preg_match(LectureLiens::HOTE, $h) !== 1) !== []) {
            return $this->refus('validation', 'Donnez de 1 à 20 hôtes (nom de domaine seul, sans « https:// »).', 422);
        }
        $ws = (string) WorkspaceContext::current();
        $campagne = DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $id)->first(['version']);
        if ($campagne === null) {
            return $this->refus('introuvable', 'Campagne introuvable.', 404);
        }
        $hotes = array_values(array_unique(array_map(fn (string $h) => strtolower($h), array_values($hotes))));
        sort($hotes);
        // Avant de consommer un code : une autorisation sur un hôte retenu pour lui-même ne ferait partir aucun message.
        if (($retenus = self::hotesRetenus($ws, $hotes)) !== null) {
            return $this->refus($retenus[0], $retenus[1], 409);
        }
        $refus = $confirmation->exiger($request, $user, 'envoi.confirmation', ['droit' => 'envoi.forcer']);
        if ($refus !== null) {
            return $refus;
        }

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

    /**
     * Le même état que celui qui retient les messages au départ (`GardeLiens`). Surveillance éteinte : aucun contrôle n'est attendu.
     *
     * @param  list<string>  $hotes
     * @return array{0: string, 1: string}|null code et phrase du refus
     */
    private static function hotesRetenus(string $ws, array $hotes): ?array
    {
        $etat = (new DepotHotesLiens)->etat($ws, $hotes, []);
        $liste = fn (string $cle): string => implode(', ', $etat[$cle]);

        return match (true) {
            $etat['suspendus'] !== [] => [MotifLien::HoteSuspendu->value, 'Rien n’a été autorisé. Départs suspendus, site signalé sur une liste noire : ' . $liste('suspendus') . '. Levez d’abord la suspension.'],
            $etat['injoignables'] !== [] => [MotifLien::LienInjoignable->value, 'Rien n’a été autorisé. Un site ne répond pas : ' . $liste('injoignables') . '. Réessayez quand il répondra.'],
            $etat['a_verifier'] !== [] => [MotifLien::ControleEnAttente->value, 'Rien n’a été autorisé. Un site n’a pas encore de contrôle favorable récent : ' . $liste('a_verifier') . '. Réessayez après le prochain contrôle.'],
            default => null,
        };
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
