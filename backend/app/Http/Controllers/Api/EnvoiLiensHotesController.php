<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\GardeLiens;
use App\Models\User;
use App\Services\Auth\ConfirmationForte;
use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * ENV-L5B — hôtes de liens surveillés : lecture, et reprise MANUELLE d'un hôte suspendu. La reprise suit la règle du forçage :
 * opérateur plateforme, double authentification propre au geste, jamais par jeton d'API.
 */
class EnvoiLiensHotesController extends ApiController
{
    private const REFUS_REPRISE = [
        DepotHotesLiens::PAS_SUSPENDU => 'Cet hôte n’est pas suspendu.',
        DepotHotesLiens::ENCORE_LISTE => 'Aucun contrôle récent, fait depuis la suspension, ne montre que cet hôte est sorti de la liste noire. Attendez le prochain contrôle favorable.',
    ];

    public function __construct(private readonly DepotHotesLiens $depot) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'surveillance_active' => config('envoi.liens.surveillance_active') === true,
            'sonde_active' => config('envoi.liens.sonde_active') === true,
            // Ce que la reprise exigera (hors code et double authentification) : l'écran ne propose pas un geste refusé d'avance.
            'peut_reprendre' => $user->can('workspaces.manage') && in_array((string) $user->id, GardeLiens::operateurs(), true),
            'data' => DepotHotesLiens::pret() ? array_map(self::hote(...), $this->depot->lister($this->ws())) : [],
        ]);
    }

    public function controles(string $id): JsonResponse
    {
        if (! DepotHotesLiens::pret() || $this->depot->lire($this->ws(), (int) $id) === null) {
            return $this->refus('introuvable', 'Hôte introuvable.', 404);
        }

        return response()->json(['data' => array_map(fn (\stdClass $c) => [
            'id' => (string) $c->id, 'nature' => $c->nature, 'resultat' => $c->resultat, 'detail' => $c->detail,
            'auteur' => $c->auteur, 'motif' => $c->motif, 'controle_le' => self::date($c->controle_le),
        ], $this->depot->controles($this->ws(), (int) $id))]);
    }

    public function reprise(Request $request, string $id, ConfirmationForte $confirmation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (self::jetonDApi($user->currentAccessToken())) {
            return $this->refus('jeton_refuse', 'La reprise se fait depuis la console, jamais avec un jeton d’API.', 403);
        }
        if (! in_array((string) $user->id, GardeLiens::operateurs(), true)) {
            return $this->refus('operateur_requis', 'La reprise est réservée à l’opérateur de la plateforme.', 403);
        }
        $motif = $request->json('motif');
        if (! is_string($motif) || mb_strlen(trim($motif)) < 10 || mb_strlen(trim($motif)) > 500) {
            return $this->refus('validation', 'Le motif compte de 10 à 500 caractères.', 422);
        }
        $ws = $this->ws();
        $ligne = DepotHotesLiens::pret() ? $this->depot->lire($ws, (int) $id) : null;
        if ($ligne === null) {
            return $this->refus('introuvable', 'Hôte introuvable.', 404);
        }
        // Avant de consommer un code ; revérifié sous verrou par `reprendre`.
        if (($code = DepotHotesLiens::refusReprise($ligne)) !== null) {
            return $this->refus($code, self::REFUS_REPRISE[$code], 409);
        }
        $refus = $confirmation->exiger($request, $user, 'envoi.confirmation', ['droit' => 'envoi.forcer']);
        if ($refus !== null) {
            return $refus;
        }
        if (($code = $this->depot->reprendre($ws, (int) $id, (string) $user->id, trim($motif))) !== null) {
            return $this->refus($code, self::REFUS_REPRISE[$code], 409);
        }
        AuditLogger::log('envoi.liens.hote_repris', ['workspace_id' => $ws, 'resource_type' => 'envoi_lien_hote', 'resource_id' => $id, 'hote' => $ligne->hote]);

        return response()->json(self::hote($this->depot->lire($ws, (int) $id)));
    }

    /** La console porte un `TransientToken` (cookie) ; un jeton d'API est un `PersonalAccessToken`. */
    private static function jetonDApi(mixed $jeton): bool
    {
        return $jeton instanceof PersonalAccessToken;
    }

    /** @return array<string, mixed> */
    private static function hote(\stdClass $l): array
    {
        return [
            'id' => (string) $l->id, 'hote' => $l->hote,
            'liste_statut' => $l->liste_statut, 'liste_detail' => $l->liste_zone, 'liste_controle_le' => self::date($l->liste_controle_le),
            'suspendu_le' => self::date($l->suspendu_le), 'suspension_motif' => $l->suspension_motif,
            'sonde_statut' => $l->sonde_statut, 'sonde_detail' => $l->sonde_detail, 'sonde_controle_le' => self::date($l->sonde_controle_le),
            'repris_le' => self::date($l->repris_le), 'reprise_possible' => DepotHotesLiens::refusReprise($l) === null,
        ];
    }

    private static function date(?string $d): ?string
    {
        return $d === null ? null : Carbon::parse($d)->utc()->toIso8601String();
    }

    private function ws(): string
    {
        return (string) WorkspaceContext::current();
    }

    private function refus(string $code, string $message, int $statut): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $statut);
    }
}
