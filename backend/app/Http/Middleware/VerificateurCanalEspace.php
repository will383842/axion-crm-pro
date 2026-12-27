<?php

namespace App\Http\Middleware;

use App\Support\CompteurRefusCanal;
use App\Support\EmpreinteIp;
use App\Support\EspaceApporteur\ConfigurationCanalEspace;
use App\Support\FenetreHorodatage;
use App\Support\HmacSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * V4-02 — authentification du canal « espace apporteur » → CRM, ÉTEINT par défaut.
 *
 *     X-Espace-Signature = hex( HMAC-SHA256( secret,
 *         "<X-Espace-Timestamp>.<MÉTHODE> <chemin>.<X-Espace-Nonce>.<corps brut>" ) )
 *
 * clé choisie par `X-Espace-Kid`, nonce au format UUID, corps de 64 Kio au plus, aucun paramètre
 * d'URL (il ne serait pas signé).
 *
 * Mode off, configuration fausse, signature fausse, absente ou expirée : le MÊME 404 vide.
 * Nonce déjà vu (après signature valide seulement) : 409. Mémoire anti-rejeu indisponible : 503.
 */
final class VerificateurCanalEspace
{
    public const CANAL = 'espace-apporteur';

    public const CORPS_MAX_OCTETS = 65536;

    public function handle(Request $request, Closure $next): Response
    {
        // Déjà rendu par `EspaceApporteurEteint` ; gardé ici pour que la route seule reste fermée.
        if (! ConfigurationCanalEspace::estOuvert()) {
            return self::absente();
        }

        $corps = $request->getContent();
        $ts = $request->header('X-Espace-Timestamp');
        $signature = $request->header('X-Espace-Signature');
        $kid = $request->header('X-Espace-Kid');
        $nonce = $request->header('X-Espace-Nonce');
        $fenetre = (int) config('crm.ingest.max_clock_skew_seconds', FenetreHorodatage::DEFAUT_SECONDES);

        if (! is_string($ts) || ! HmacSignature::timestampWithinWindow($ts, $fenetre)) {
            $motif = $ts === null && $signature === null ? CompteurRefusCanal::MOTIF_SANS_ENTETE : 'stale_signature';

            return self::refus($request, $motif);
        }

        try {
            $secret = ConfigurationCanalEspace::secretPour(is_string($kid) ? $kid : null);
        } catch (RuntimeException $e) {
            EspaceApporteurEteint::journaliser($e->getMessage());

            return self::absente();
        }

        if ($secret === null || strlen($corps) > self::CORPS_MAX_OCTETS
            || (string) $request->server->get('QUERY_STRING') !== ''
            || ! is_string($nonce) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $nonce) !== 1) {
            return self::refus($request, 'bad_signature');
        }
        $charge = HmacSignature::signedPayload($ts, $request->getMethod() . ' ' . $request->getPathInfo() . '.' . $nonce . '.' . $corps);
        if (! HmacSignature::verify($secret, $charge, is_string($signature) ? $signature : null)) {
            return self::refus($request, 'bad_signature');
        }
        $request->attributes->set(EspaceApporteurEteint::AUTHENTIFIEE, true);

        try {
            // Écrit APRÈS la signature : un inconnu ne peut ni remplir la mémoire ni brûler un nonce.
            // Durée de deux fenêtres : couvre un horodatage en avance.
            $neuf = Cache::store((string) config('crm.ingest.replay_store', 'redis'))
                ->add('canal-espace:nonce:' . hash('sha256', strtolower($nonce)), 1, $fenetre * 2 + 1);
        } catch (Throwable $e) {
            self::noter($request, 'replay_guard_unavailable');

            return new Response('', 503);
        }

        if (! $neuf) {
            self::noter($request, 'stale_signature');

            return new Response('', 409);
        }

        return $next($request);
    }

    private static function absente(): Response
    {
        return new Response('', 404);
    }

    private static function refus(Request $request, string $motif): Response
    {
        self::noter($request, $motif);

        return self::absente();
    }

    /** Un entier par motif, et l'empreinte à clé de l'IP au journal : jamais l'IP, jamais le corps. */
    private static function noter(Request $request, string $motif): void
    {
        CompteurRefusCanal::incrementer(self::CANAL, $motif);
        Log::warning("canal espace apporteur : requête refusée ({$motif})", ['ip_empreinte' => EmpreinteIp::de($request->ip())]);
    }
}
