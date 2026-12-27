<?php

namespace App\Support\EspaceApporteur;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * V4-03 — débit GLOBAL de l'annuaire : 5 requêtes par seconde, rafale de 20. Le débit par apporteur est contrôlé par le
 * site ; aucun apporteur n'est connu ici. S'y ajoute un plafond par jour UTC (`crm.espace_apporteur.plafond_jour`), contre
 * une copie lente de tout l'annuaire ; un plafond absent, faux ou nul refuse tout.
 * Mémoire perdue en cours de journée : le compte du jour est repris du journal des appels, il ne repart pas de zéro.
 *
 * Seau à jetons réduit à un instant (« prochaine échéance ») : chaque appel l'avance de 200 ms, et l'appel est refusé s'il
 * dépasse la rafale. Même mémoire que l'anti-rejeu du canal ; mémoire indisponible = exception (l'appelant répond 503).
 */
final class DebitEspace
{
    public const PAR_SECONDE = 5;

    public const RAFALE = 20;

    private const CLE = 'canal-espace:debit-annuaire';

    /** Plus long que le délai SQL d'une requête du canal (3 s) : le comptage du jour se fait sous ce verrou. */
    private const VERROU_SECONDES = 10;

    /** Un entier écrit en chiffres seulement (« 20000abc » n'en est pas un) ; toute autre valeur vaut 0, donc tout est refusé. */
    private static function plafondJour(): int
    {
        $plafond = config('crm.espace_apporteur.plafond_jour');

        return (is_int($plafond) || is_string($plafond)) && preg_match('/^[0-9]{1,9}$/D', trim((string) $plafond)) === 1 ? (int) trim((string) $plafond) : 0;
    }

    /**
     * @param  Closure(Carbon): int  $dejaServis  appels déjà admis depuis cet instant, d'après le journal
     * @return int 0 si l'appel passe, sinon le nombre de secondes à attendre (au moins 1)
     */
    public static function attente(Closure $dejaServis): int
    {
        $magasin = Cache::store((string) config('crm.ingest.replay_store', 'redis'));
        $verrous = $magasin->getStore();
        if (! $verrous instanceof LockProvider) {
            throw new RuntimeException('Débit de l’annuaire : magasin sans verrou.');
        }
        $verrou = $verrous->lock(self::CLE . ':verrou', self::VERROU_SECONDES);
        $limite = microtime(true) + 1;
        while (! $verrou->get()) {
            if (microtime(true) > $limite) {
                throw new RuntimeException('Débit de l’annuaire : verrou indisponible.');
            }
            usleep(5000);
        }

        try {
            $pas = intdiv(1000, self::PAR_SECONDE);
            $maintenant = (int) Carbon::now()->getTimestampMs();
            $echeance = max((int) $magasin->get(self::CLE, 0), $maintenant);
            $exces = $echeance + $pas - $maintenant - self::RAFALE * $pas;
            if ($exces > 0) {
                return max(1, (int) ceil($exces / 1000));
            }
            $jour = self::CLE . ':' . Carbon::now('UTC')->format('Ymd');
            $appels = (int) ($magasin->get($jour) ?? $dejaServis(Carbon::now('UTC')->startOfDay()));
            if ($appels >= self::plafondJour()) {
                return max(1, Carbon::now('UTC')->addDay()->startOfDay()->getTimestamp() - Carbon::now('UTC')->getTimestamp());
            }
            $magasin->put($jour, $appels + 1, 172800);
            $magasin->put(self::CLE, $echeance + $pas, 60);

            return 0;
        } finally {
            $verrou->release();
        }
    }
}
