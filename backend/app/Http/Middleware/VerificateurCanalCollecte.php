<?php

namespace App\Http\Middleware;

use App\Support\FenetreHorodatage;
use App\Support\HmacSignature;
use App\Support\MemoireAntiRejeu;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * V2-17b — authentification du canal collecte/v1 (exécuteur → CRM).
 *
 *   1. drapeau `crm.collecte.enabled` fermé → 503, rien n'est lu ;
 *   2. corps borné (64 Kio) AVANT tout HMAC ;
 *   3. horodatage entier dans la fenêtre, nonce au format UUID ;
 *   4. signature « <ts>.<MÉTHODE> <chemin>.<nonce>.<corps> » (`HmacSignature`, secret vide = porte fermée) ;
 *   5. nonce déjà vu dans la fenêtre → refusé (rejeu). Mémoire indisponible → 503, jamais d'acceptation sans contrôle.
 * Tous les refus d'authentification rendent le MÊME 401.
 */
final class VerificateurCanalCollecte
{
    public const CANAL = 'collecte';

    public const CORPS_REFUS = '{"erreur":"non_autorise"}';

    public const CORPS_MAX_OCTETS = 65536;

    public function handle(Request $request, Closure $next): Response
    {
        if (! filter_var(config('crm.collecte.enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            return response()->json(['erreur' => 'canal_ferme'], 503);
        }

        $corps = $request->getContent();
        if (strlen($corps) > self::CORPS_MAX_OCTETS) {
            return self::refus();
        }
        $ts = $request->header('X-Collecte-Timestamp');
        $nonce = $request->header('X-Collecte-Nonce');
        $signature = $request->header('X-Collecte-Signature');
        $fenetre = (int) config('crm.ingest.max_clock_skew_seconds', FenetreHorodatage::DEFAUT_SECONDES);

        if (! is_string($ts) || ! HmacSignature::timestampWithinWindow($ts, $fenetre)
            || ! is_string($nonce) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $nonce) !== 1) {
            return self::refus();
        }
        $charge = $ts . '.' . $request->getMethod() . ' ' . $request->getPathInfo() . '.' . $nonce . '.' . $corps;
        if (! HmacSignature::verify((string) config('crm.collecte.hmac_secret', ''), $charge, is_string($signature) ? $signature : null)) {
            return self::refus();
        }

        try {
            // Écrit APRÈS la signature : un inconnu ne peut pas remplir la mémoire.
            // Durée de deux fenêtres : couvre un horodatage en avance.
            $neuf = MemoireAntiRejeu::premiereFois(self::CANAL, 'collecte:nonce:', hash('sha256', strtolower($nonce)), $fenetre * 2 + 1);
        } catch (Throwable) {
            return response()->json(['erreur' => 'memoire_indisponible'], 503);
        }

        return $neuf ? $next($request) : self::refus();
    }

    private static function refus(): Response
    {
        return new Response(self::CORPS_REFUS, 401, ['Content-Type' => 'application/json']);
    }
}
