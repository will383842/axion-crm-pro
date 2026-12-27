<?php

namespace App\Http\Middleware;

use App\Support\EspaceApporteur\ConfigurationCanalEspace;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * V4-02 — canal « espace apporteur », tout ce qui vise son préfixe.
 *
 * Middleware GLOBAL, en tête : le routeur (405), le pré-vol CORS, la maintenance, la taille annoncée,
 * le jeton de formulaire et le journal d'audit passent après lui. Toute autre adresse traverse sans
 * aucun changement.
 *
 * Éteint : 404 vide. Ouvert : une requête que le vérificateur n'a pas marquée authentifiée reçoit le
 * même 404 vide, sauf 429 et 503, rendus sans en-têtes `X-RateLimit-*`.
 */
final class EspaceApporteurEteint
{
    public const PREFIXE = 'api/internal/espace-apporteur/v1';

    /** Attribut de requête posé par le vérificateur après une signature valide. */
    public const AUTHENTIFIEE = 'espace_apporteur.authentifiee';

    /** Au plus une ligne `error` par message et par tranche de cette durée. */
    public const JOURNAL_SECONDES = 300;

    /** Ce chemin, décodé comme le fait le routeur, vise-t-il le canal ? Pas de motif : il échouerait sur un octet invalide. */
    public static function vise(string $cheminDecode): bool
    {
        return str_starts_with($cheminDecode . '/', self::PREFIXE . '/');
    }

    /** Erreur de configuration au journal, sans le remplir. Mémoire en panne : la ligne est écrite quand même. */
    public static function journaliser(string $message): void
    {
        try {
            $neuf = Cache::store((string) config('crm.ingest.replay_store', 'redis'))
                ->add('canal-espace:journal:' . hash('sha256', $message), 1, self::JOURNAL_SECONDES);
        } catch (Throwable) {
            $neuf = true;
        }

        if ($neuf) {
            Log::error('canal espace apporteur fermé : ' . $message);
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::vise($request->decodedPath())) {
            return $next($request);
        }

        if (! ConfigurationCanalEspace::estOuvert()) {
            // Mode mal écrit : dit au journal, mais seulement si un émetteur tente vraiment le canal.
            $mode = config('crm.espace_apporteur.mode');
            if (! in_array($mode, ['off', '', null], true) && $request->headers->has('X-Espace-Signature')) {
                self::journaliser(ConfigurationCanalEspace::MODE_INCONNU);
            }

            return new Response('', 404);
        }

        // Taille annoncée d'abord : rien n'est lu si elle dépasse (la taille réelle est contrôlée ensuite).
        $annonce = $request->headers->get('Content-Length');
        if ($annonce !== null && (! ctype_digit($annonce) || strlen($annonce) > 9 || (int) $annonce > VerificateurCanalEspace::CORPS_MAX_OCTETS)) {
            return new Response('', 404);
        }

        $reponse = $next($request);
        if ($request->attributes->get(self::AUTHENTIFIEE) === true) {
            return $reponse;
        }

        if (! in_array($reponse->getStatusCode(), [429, 503], true)) {
            return new Response('', 404);
        }
        foreach (['X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $entete) {
            $reponse->headers->remove($entete);
        }

        return $reponse;
    }
}
