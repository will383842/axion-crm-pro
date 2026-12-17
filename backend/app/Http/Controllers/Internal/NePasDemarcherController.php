<?php

namespace App\Http\Controllers\Internal;

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Http\Controllers\Api\ApiController;
use App\Support\CanalSigneSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `POST /api/internal/ne-pas-demarcher` (V2-39) — réception signée de la liste des entreprises à ne pas démarcher.
 *
 * Ordre : signature HMAC (même contrôle que `site-sync`, avec mémoire anti-rejeu), puis drapeau `CRM_NE_PAS_DEMARCHER_ENABLED`
 * (fermé = 503, rien n'est écrit), puis contrat strict (422), puis écriture en ajout seul.
 *
 * Contrat : { "entreprises": [ { "siren": "9 chiffres" | "siret": "14 chiffres", "fin_le"?: "AAAA-MM-JJ" } ] }, 1 000 lignes au
 * plus. Aucun motif n'est accepté : tout autre champ est refusé (422).
 */
class NePasDemarcherController extends ApiController
{
    public const LIGNES_MAX = 1000;

    public function store(Request $request): JsonResponse
    {
        $refus = CanalSigneSite::controler($request, 'ne-pas-demarcher', memoireRequetes: true);
        if ($refus !== null) {
            return $refus;
        }

        if (! filter_var(config('crm.ne_pas_demarcher.enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            return response()->json([
                'error' => 'canal_ferme',
                'message' => 'Réception de la liste fermée (CRM_NE_PAS_DEMARCHER_ENABLED) — à rejouer à l’ouverture.',
            ], 503);
        }

        $payload = $request->json()->all();
        $entreprises = $payload['entreprises'] ?? null;
        if (array_keys($payload) !== ['entreprises'] || ! is_array($entreprises) || ! array_is_list($entreprises)
            || $entreprises === [] || count($entreprises) > self::LIGNES_MAX) {
            return response()->json(['error' => 'invalid_payload', 'message' => 'Attendu : { "entreprises": [ 1 à ' . self::LIGNES_MAX . ' lignes ] }.'], 422);
        }

        $lignes = [];
        foreach ($entreprises as $i => $e) {
            $l = self::ligne($e);
            if ($l === null) {
                return response()->json(['error' => 'invalid_entry', 'message' => 'Ligne ' . $i . ' : siren (9 chiffres) ou siret (14 chiffres), fin_le (AAAA-MM-JJ) facultatif, aucun autre champ.'], 422);
            }
            $lignes[] = $l;
        }

        $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $espace = DB::table('workspaces')->whereNull('deleted_at')->where('slug', $slug)->value('id');
        if ($espace === null) {
            return response()->json(['error' => 'workspace_introuvable'], 503);
        }

        return response()->json(NePasDemarcher::recevoir((string) $espace, $lignes));
    }

    /** @return array{siren: string, siret: ?string, fin_le: ?string}|null */
    private static function ligne(mixed $e): ?array
    {
        if (! is_array($e) || array_diff(array_keys($e), ['siren', 'siret', 'fin_le']) !== []) {
            return null;
        }
        $siren = $e['siren'] ?? null;
        $siret = $e['siret'] ?? null;
        $fin = $e['fin_le'] ?? null;
        if ($siret !== null && (! is_string($siret) || preg_match('/^[0-9]{14}$/', $siret) !== 1)) {
            return null;
        }
        if ($siren === null && $siret !== null) {
            $siren = substr($siret, 0, 9);
        }
        if (! is_string($siren) || preg_match('/^[0-9]{9}$/', $siren) !== 1 || ($siret !== null && substr($siret, 0, 9) !== $siren)) {
            return null;
        }
        if ($fin !== null) {
            $d = is_string($fin) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $fin) : false;
            if ($d === false || $d->format('Y-m-d') !== $fin) {
                return null;
            }
        }

        return ['siren' => $siren, 'siret' => $siret, 'fin_le' => $fin];
    }
}
