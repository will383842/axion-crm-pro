<?php

namespace App\Console\Concerns;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Borne la durée des instructions SQL d'une commande de fond. Constat du 27/12 : sans borne, un seul UPDATE est resté ouvert plus de
 * 7 h, et a fait échouer la pose d'un index en production. Le délai se règle par l'option `--delai` (secondes) de la commande.
 */
trait BorneLaDuree
{
    /** Option `--delai`, en millisecondes. Jamais 0 : pour PostgreSQL, 0 veut dire « sans borne ». */
    protected function delaiMs(): int
    {
        return max(1, (int) round((float) $this->option('delai') * 1000));
    }

    /**
     * Une étape = une transaction = un budget de durée. `$corps` reçoit de quoi reposer le temps RESTANT avant chaque
     * instruction : ni une instruction, ni leur suite, ne dépasse le délai. Délai dépassé : rien de l'étape n'est écrit.
     *
     * @template T
     *
     * @param  Closure(Closure(): void): T  $corps
     * @return T
     */
    protected function etapeBornee(Closure $corps): mixed
    {
        return DB::transaction(function () use ($corps): mixed {
            $avant = self::delaiCourant();
            $fin = microtime(true) + $this->delaiMs() / 1000;
            $borner = static function () use ($fin): void {
                DB::statement('SET LOCAL statement_timeout = ' . max(1, (int) (($fin - microtime(true)) * 1000)));
            };
            $borner();
            $rendu = $corps($borner);
            // La portée est la transaction : sans cela, le délai resterait posé sur une transaction englobante.
            DB::select("SELECT set_config('statement_timeout', ?, true)", [$avant]);

            return $rendu;
        });
    }

    /**
     * Pour une commande qui ouvre elle-même une transaction par lot : chaque instruction est bornée, au niveau de la session,
     * et le délai d'avant est rendu ensuite. L'envelopper dans une seule transaction ferait durer les verrous de tous les lots.
     *
     * @param  Closure(): int  $corps
     */
    protected function sessionBornee(Closure $corps): int
    {
        return $this->direLeDepassement(function () use ($corps): int {
            $avant = self::delaiCourant();
            DB::statement('SET statement_timeout = ' . $this->delaiMs());
            try {
                return $corps();
            } finally {
                // Une transaction englobante en échec refuse toute instruction : l'erreur d'origine ne doit pas être masquée.
                rescue(static fn () => DB::select("SELECT set_config('statement_timeout', ?, false)", [$avant]), report: false);
            }
        });
    }

    /**
     * Un délai dépassé est DIT (à l'écran et au journal, sans donnée) et la commande sort en erreur. Toute autre erreur remonte.
     *
     * @param  Closure(): int  $corps
     */
    protected function direLeDepassement(Closure $corps): int
    {
        try {
            return $corps();
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof PDOException && (string) $cause->getCode() === '57014') {
                    $message = $this->getName() . ' : ARRÊTÉE, délai de ' . $this->option('delai') . ' s dépassé. Le lot ou l\'étape en cours est annulé en entier ; ce qui était déjà validé reste.';
                    $this->error('✗ ' . $message);
                    Log::error($message);

                    return self::FAILURE;
                }
            }
            throw $e;
        }
    }

    private static function delaiCourant(): string
    {
        return (string) DB::selectOne("SELECT current_setting('statement_timeout') AS v")->v;
    }
}
