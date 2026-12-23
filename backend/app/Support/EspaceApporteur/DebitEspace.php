<?php

namespace App\Support\EspaceApporteur;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * V4-03 — débit GLOBAL de l'annuaire : 5 requêtes par seconde, rafale de 20. Le débit par apporteur est contrôlé par le
 * site ; aucun apporteur n'est connu ici.
 *
 * Seau à jetons réduit à un instant (« prochaine échéance ») : chaque appel l'avance de 200 ms, et l'appel est refusé s'il
 * dépasse la rafale. Même mémoire que l'anti-rejeu du canal ; mémoire indisponible = exception (l'appelant répond 503).
 */
final class DebitEspace
{
    public const PAR_SECONDE = 5;

    public const RAFALE = 20;

    private const CLE = 'canal-espace:debit-annuaire';

    /** @return int 0 si l'appel passe, sinon le nombre de secondes à attendre (au moins 1) */
    public static function attente(): int
    {
        $magasin = Cache::store((string) config('crm.ingest.replay_store', 'redis'));
        $verrous = $magasin->getStore();
        if (! $verrous instanceof LockProvider) {
            throw new RuntimeException('Débit de l’annuaire : magasin sans verrou.');
        }
        $verrou = $verrous->lock(self::CLE . ':verrou', 2);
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
            $magasin->put(self::CLE, $echeance + $pas, 60);

            return 0;
        } finally {
            $verrou->release();
        }
    }
}
