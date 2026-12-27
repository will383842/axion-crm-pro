<?php

namespace App\Support;

use App\Crm\Opposition\OppositionsExport;
use Fiber;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Un export CSV. COURT, il est écrit EN ENTIER avant d'être envoyé (mémoire bornée, puis fichier temporaire anonyme) : une lecture en échec
 * rend une erreur, jamais un fichier commencé, et la réponse dit combien de lignes et de valeurs les oppositions ont fermées.
 *
 * LONG (au-delà de `exports.seuil_direct_secondes`, 10 s), il part au fil de l'eau : un délai intermédiaire d'environ 100 s coupe une réponse
 * qui n'a encore rien envoyé. La réponse porte alors `X-Export-Direct` (sans les comptes, inconnus à cet instant), le fichier se termine par
 * la ligne {@see self::FIN} que l'écran vérifie puis retire, et une panne en route écrit {@see self::INTERROMPU} sans cette ligne.
 *
 * Le passage de l'un à l'autre se fait entre deux lots : la boucle d'écriture appelle {@see self::respirer()} après chaque lot.
 */
final class FichierCsv
{
    public const ENTETE_DIRECT = 'X-Export-Direct';

    public const FIN = '#FIN-EXPORT';

    public const INTERROMPU = 'EXPORT INTERROMPU';

    private const EN_MEMOIRE = 8 * 1024 * 1024;

    /** Le délai des routes d'export (`delai-sql:300`). */
    private const SECONDES = 300;

    private const SEUIL_DIRECT_SECONDES = 10;

    /** @var Fiber<mixed, mixed, void, mixed>|null */
    private static ?Fiber $enCours = null;

    /** Fin d'un lot : l'envoi peut avoir lieu ici. Sans effet hors d'un export préparé par {@see self::preparer()}. */
    public static function respirer(): void
    {
        if (self::$enCours !== null && Fiber::getCurrent() === self::$enCours) {
            Fiber::suspend();
        }
    }

    /**
     * @param  callable(resource, OppositionsExport): void  $ecrire
     * @param  array<string, string>  $entetes
     */
    public static function preparer(string $espace, string $nom, callable $ecrire, array $entetes = []): StreamedResponse
    {
        if ((int) ini_get('max_execution_time') > 0) {
            set_time_limit(self::SECONDES); // 50 000 fiches jugées une à une : au-delà des 30 s de calcul que PHP accorde par défaut
        }
        $flux = fopen('php://temp/maxmemory:' . self::EN_MEMOIRE, 'w+');
        if ($flux === false) {
            throw new RuntimeException('Export CSV : fichier temporaire impossible.');
        }
        fwrite($flux, "\xEF\xBB\xBF"); // BOM UTF-8 : Excel lit les accents
        $oppositions = new OppositionsExport($espace);
        $fibre = new Fiber(static function () use ($ecrire, $flux, $oppositions): void {
            $ecrire($flux, $oppositions);
        });
        // Un lot de plus. Le contexte de l'espace est posé UNE fois autour de la boucle, pas à chaque lot.
        $avancer = static function () use ($fibre): bool {
            $avant = self::$enCours;
            self::$enCours = $fibre;
            try {
                $fibre->isStarted() ? $fibre->resume() : $fibre->start();
            } finally {
                self::$enCours = $avant;
            }

            return $fibre->isTerminated();
        };

        $limite = microtime(true) + (float) config('exports.seuil_direct_secondes', self::SEUIL_DIRECT_SECONDES);
        $fini = WorkspaceContext::run($espace, static function () use ($avancer, $limite): bool {
            do {
                $fini = $avancer();
            } while (! $fini && microtime(true) < $limite);

            return $fini;
        });

        $type = ['Content-Type' => 'text/csv; charset=UTF-8'];
        if ($fini) {
            rewind($flux);

            return response()->streamDownload(static function () use ($flux): void {
                fpassthru($flux);
                fclose($flux);
            }, $nom, $type + [
                'X-Lignes-Exclues' => (string) $oppositions->lignesExclues,
                'X-Valeurs-Fermees' => (string) $oppositions->valeursFermees,
            ] + $entetes);
        }

        return response()->streamDownload(static function () use ($espace, $flux, $avancer): void {
            try {
                WorkspaceContext::run($espace, static function () use ($flux, $avancer): void {
                    do {
                        self::envoyer($flux);
                    } while (! $avancer());
                });
                fwrite($flux, self::FIN . "\n");
            } catch (Throwable $e) {
                report($e); // la réponse est déjà partie : seul le fichier peut encore le dire
                fputcsv($flux, [self::INTERROMPU . ' : une lecture a echoue, ce fichier est INCOMPLET. Relancez l\'export.']);
            }
            self::envoyer($flux);
            fclose($flux);
        }, $nom, $type + [self::ENTETE_DIRECT => '1', 'X-Accel-Buffering' => 'no'] + $entetes);
    }

    /**
     * Envoie ce qui est écrit, puis vide le tampon.
     *
     * @param  resource  $flux
     */
    private static function envoyer($flux): void
    {
        rewind($flux);
        fpassthru($flux);
        ftruncate($flux, 0);
        rewind($flux);
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
