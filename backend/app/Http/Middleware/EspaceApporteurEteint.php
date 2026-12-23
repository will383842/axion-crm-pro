<?php

namespace App\Http\Middleware;

use App\Support\EspaceApporteur\ConfigurationCanalEspace;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * V4-02 — canal « espace apporteur » éteint : 404 vide pour TOUT ce qui vise son préfixe.
 *
 * Middleware GLOBAL, en tête : le routeur (405), le pré-vol CORS, la maintenance, la taille annoncée,
 * le jeton de formulaire et le journal d'audit passent après lui. Toute autre adresse, et le canal
 * ouvert, traversent sans aucun changement.
 */
final class EspaceApporteurEteint
{
    public const PREFIXE = 'api/internal/espace-apporteur/v1';

    public function handle(Request $request, Closure $next): Response
    {
        // Chemin décodé comme le fait le routeur ; pas de motif, qui échouerait sur un octet invalide.
        if (! str_starts_with($request->decodedPath() . '/', self::PREFIXE . '/') || ConfigurationCanalEspace::estOuvert()) {
            return $next($request);
        }

        // Mode mal écrit : dit au journal, mais seulement si un émetteur tente vraiment le canal.
        $mode = config('crm.espace_apporteur.mode');
        if (! in_array($mode, ['off', '', null], true) && $request->headers->has('X-Espace-Signature')) {
            Log::error('canal espace apporteur fermé : ' . ConfigurationCanalEspace::MODE_INCONNU);
        }

        return new Response('', 404);
    }
}
