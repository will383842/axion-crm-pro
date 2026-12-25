<?php

namespace App\Support;

use App\Crm\Opposition\OppositionsExport;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Un export CSV écrit EN ENTIER avant d'être envoyé (mémoire bornée, puis fichier temporaire anonyme) : une lecture en échec rend une erreur,
 * jamais un fichier commencé. La réponse dit combien de lignes et de valeurs les oppositions ont fermées.
 */
final class FichierCsv
{
    private const EN_MEMOIRE = 8 * 1024 * 1024;

    /** Le délai des routes d'export (`delai-sql:300`). */
    private const SECONDES = 300;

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
        WorkspaceContext::run($espace, static fn () => $ecrire($flux, $oppositions));
        rewind($flux);

        return response()->streamDownload(static function () use ($flux): void {
            fpassthru($flux);
            fclose($flux);
        }, $nom, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Lignes-Exclues' => (string) $oppositions->lignesExclues,
            'X-Valeurs-Fermees' => (string) $oppositions->valeursFermees,
        ] + $entetes);
    }
}
