<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Mémoire durable des requêtes signées, COMMUNE aux canaux qui n'ont pas d'identifiant d'idempotence.
 *
 * Redis d'abord (`crm.ingest.replay_store`), PostgreSQL ensuite (`canaux_requetes_vues`) : une requête est neuve si les DEUX le disent.
 * Le cache est partagé et vidé à chaque mise en ligne ; la table, non.
 *
 * Toute panne (cache, base, table absente, attente trop longue) LÈVE une exception : l'appelant répond 503, jamais un passage.
 * L'écriture est validée tout de suite, dans sa propre transaction : elle reste si le traitement échoue ou annule la sienne.
 * Seule une empreinte SHA-256 est gardée. À appeler APRÈS la signature.
 */
final class MemoireAntiRejeu
{
    public const TABLE = 'canaux_requetes_vues';

    /** Attente maximale d'un verrou, puis durée maximale de l'écriture. */
    private const DELAI_VERROU = '1s';

    private const DELAI_REQUETE = '2s';

    /**
     * @param  string  $prefixeCache  préfixe de la clé Redis, propre au canal
     * @param  int  $secondes  durée de garde : au moins ce qu'il reste de validité à l'horodatage signé
     * @return bool vrai si la requête n'a jamais été vue
     */
    public static function premiereFois(string $canal, string $prefixeCache, string $empreinte, int $secondes): bool
    {
        $secondes = max(1, $secondes);
        $expire = time() + $secondes;

        return Cache::store((string) config('crm.ingest.replay_store', 'redis'))->add($prefixeCache . $empreinte, 1, $secondes)
            && self::inscrire($canal, $empreinte, $expire);
    }

    /**
     * Retire les lignes expirées depuis plus d'UN JOUR, par lots bornés, et rien d'autre.
     *
     * @return int nombre de lignes retirées
     */
    public static function oublierExpirees(int $lot = 5000, int $lots = 50): int
    {
        $total = 0;
        for ($i = 0; $i < $lots; $i++) {
            $n = DB::affectingStatement(
                'DELETE FROM canaux_requetes_vues WHERE (canal, empreinte) IN (SELECT canal, empreinte FROM canaux_requetes_vues '
                . "WHERE expire_le < now() - interval '1 day' ORDER BY expire_le LIMIT ?)",
                [$lot],
            );
            $total += $n;
            if ($n < $lot) {
                break;
            }
        }

        return $total;
    }

    private static function inscrire(string $canal, string $empreinte, int $expire): bool
    {
        // Dans une transaction déjà ouverte, l'écriture disparaîtrait avec elle. Seuls les essais en ouvrent une autour de chaque cas.
        $imbriquee = DB::transactionLevel() > 0;
        if ($imbriquee && ! app()->environment('testing')) {
            throw new LogicException('Mémoire des requêtes signées appelée dans une transaction ouverte.');
        }

        return DB::transaction(static function () use ($canal, $empreinte, $expire, $imbriquee): bool {
            if (! $imbriquee) {
                DB::select("SELECT set_config('lock_timeout', ?, true), set_config('statement_timeout', ?, true)", [self::DELAI_VERROU, self::DELAI_REQUETE]);
            }

            // Instant absolu : ne dépend pas du fuseau de la session.
            return DB::affectingStatement(
                'INSERT INTO canaux_requetes_vues (canal, empreinte, expire_le) VALUES (?, ?, to_timestamp(?)) ON CONFLICT (canal, empreinte) DO NOTHING',
                [$canal, $empreinte, $expire],
            ) === 1;
        });
    }
}
