<?php

namespace App\Services\Audiences;

use App\Models\EmailAudience;
use App\Support\DelaiRequeteSql;
use App\Support\TracePanne;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * De quoi un segment est fait : « N entreprises, M contacts ». `member_count` compte des LIGNES (une par contact, ou une par fiche
 * sans contact) : 35 membres peuvent être 27 entreprises. LECTURE SEULE, aucune règle de composition ici.
 *
 * COÛT : un segment peut porter plus d'un million de lignes. Le compte est donc gardé en cache pour CE calcul du segment (la clé porte
 * sa date et son nombre de lignes : un nouveau calcul fait recompter ; environ 0,4 s pour 1,3 million de lignes sur un banc local),
 * et borné : au-delà de `BUDGET_S`, les segments restants valent `null` et sont comptés à la lecture suivante.
 */
final class CompositionSegment
{
    private const BUDGET_S = 3;

    private const CACHE_JOURS = 2;

    /** Un compte trop lent n'est pas retenté avant ce délai : chaque lecture de la liste y perdrait tout le budget. */
    private const REPIT_MINUTES = 10;

    private const TROP_LENT = 'trop-lent';

    /**
     * `null` : pas encore compté, calcul du segment en cours, ou compte en échec. Jamais un faux zéro.
     *
     * @param  iterable<EmailAudience>  $segments
     * @return array<int, array{entreprises: int, contacts: int}|null>
     */
    public static function pour(iterable $segments): array
    {
        $fin = microtime(true) + self::BUDGET_S;
        $sortie = [];
        foreach ($segments as $s) {
            $sortie[$s->id] = self::un($s, $fin);
        }

        return $sortie;
    }

    /** La clé suit le calcul du segment (date et nombre de lignes) : un nouveau calcul fait recompter. */
    public static function cle(EmailAudience $s): string
    {
        return "crm:segment:composition:v1:{$s->id}:{$s->refreshed_at?->getTimestamp()}:{$s->member_count}";
    }

    /** @return array{entreprises: int, contacts: int}|null */
    private static function un(EmailAudience $s, float $fin): ?array
    {
        if ($s->refreshed_at === null) {
            return null;
        }
        if ($s->member_count === 0) {
            return ['entreprises' => 0, 'contacts' => 0];
        }
        $cle = self::cle($s);
        try {
            $lu = Cache::get($cle);
            if (is_array($lu) && isset($lu['entreprises'], $lu['contacts'])) {
                return ['entreprises' => (int) $lu['entreprises'], 'contacts' => (int) $lu['contacts']];
            }
            $reste = (int) round(($fin - microtime(true)) * 1000);
            if ($reste <= 0) {
                return null;
            }
            if ($lu === self::TROP_LENT) {
                return null;
            }
            // Un autre processus compte déjà ce segment : ne pas empiler le même balayage.
            $verrou = Cache::lock($cle . ':verrou', self::BUDGET_S * 10);
            if (! $verrou->get()) {
                return null;
            }
            try {
                $compte = self::compter($s, $reste);
                Cache::put($cle, $compte, now()->addDays(self::CACHE_JOURS));

                return $compte;
            } catch (\Throwable $e) {
                // Sur le plein budget seulement : avec le reste d'une longue liste, l'échec ne dit rien du segment lui-même.
                if (DelaiRequeteSql::estDepassement($e) && $reste >= self::BUDGET_S * 900) {
                    Cache::put($cle, self::TROP_LENT, now()->addMinutes(self::REPIT_MINUTES));
                }
                throw $e;
            } finally {
                $verrou->release();
            }
        } catch (\Throwable $e) {
            Log::warning('segment: composition non comptée', ['id' => $s->id] + TracePanne::de($e));

            return null;
        }
    }

    /** @return array{entreprises: int, contacts: int} */
    private static function compter(EmailAudience $s, int $millisecondes): array
    {
        $avant = DelaiRequeteSql::courantMs();
        $ligne = DB::transaction(static function () use ($s, $millisecondes, $avant): ?object {
            // Annulé avec la transaction en cas d'échec ; remis à la main sinon (une transaction englobante le garderait).
            DelaiRequeteSql::poser($avant === null || $avant === 0 ? $millisecondes : min($avant, $millisecondes));
            // Un contact n'a qu'une entreprise : ses lignes sont déjà distinctes.
            $l = DB::selectOne(
                'SELECT count(DISTINCT company_id) AS entreprises, count(contact_id) AS contacts FROM audience_members WHERE audience_id = ?',
                [$s->id],
            );
            DelaiRequeteSql::poser($avant ?? 0);

            return $l;
        });

        return ['entreprises' => (int) ($ligne->entreprises ?? 0), 'contacts' => (int) ($ligne->contacts ?? 0)];
    }
}
