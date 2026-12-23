<?php

namespace App\Console\Commands;

use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\SondeLiens;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** ENV-L5B — sonde HTTP des hôtes de liens. Éteint : aucune requête, aucune écriture. */
class EnvoiLiensSonde extends Command
{
    use NommeHotesLiens;

    public const SIGNATURE_PLANIFIEE = 'envoi:liens:sonde';

    /** Un hôte muet coûte jusqu'à 16 s : au-delà de cette durée, le passage s'arrête et les hôtes restants seront les premiers du suivant. */
    private const DUREE_MAX_SECONDES = 600;

    protected $signature = self::SIGNATURE_PLANIFIEE;

    protected $description = 'Vérifie que les hôtes de liens répondent ; plusieurs échecs de suite donnent le motif « lien injoignable ».';

    public function handle(DepotHotesLiens $depot, SondeLiens $sonde): int
    {
        if (config('envoi.liens.sonde_active') !== true || ! DepotHotesLiens::pret()) {
            $this->info('Sonde des liens éteinte (ENVOI_LIENS_SONDE_ACTIVE).');

            return self::SUCCESS;
        }
        $hotes = $depot->aControler();
        // Jamais sondés d'abord, puis les plus anciens ; un hôte présent dans plusieurs espaces compte pour son passage le plus ancien.
        $age = function (array $lignes): int {
            $quand = array_map(fn (array $l): int => $l['sonde_le'] === null ? 0 : (int) strtotime($l['sonde_le']), $lignes);
            sort($quand);

            return $quand[0] ?? 0;
        };
        uasort($hotes, fn (array $a, array $b): int => $age($a) <=> $age($b));
        $resultats = [];
        $fin = now()->addSeconds(self::DUREE_MAX_SECONDES);
        foreach (array_keys($hotes) as $hote) {
            if (now()->greaterThanOrEqualTo($fin)) {
                break;
            }
            $resultats[$hote] = $sonde->sonder($hote);
        }
        $joignables = count(array_filter($resultats, fn (array $r) => $r[0]));
        // Aucun hôte ne répond : panne probable de NOTRE côté. Personne n'est déclaré injoignable, aucun compteur ne bouge.
        $panne = $resultats !== [] && $joignables === 0;
        $echecs = $depot->espacesEnErreur;
        $restants = count($hotes) - count($resultats);
        foreach ($resultats as $hote => [$joignable, $detail]) {
            foreach ($hotes[$hote] as $l) {
                try {
                    $depot->noterSonde($l['ws'], $l['id'], $panne ? null : $joignable, $detail);
                } catch (Throwable $e) {
                    $echecs++;
                    Log::error('envoi.liens_sonde_non_notee', ['workspace_id' => $l['ws'], 'hote' => $hote, 'erreur' => $e::class]);
                }
            }
        }
        $this->info(sprintf('joignables=%d sans_réponse=%d', $joignables, count($resultats) - $joignables));
        $this->nommerHotes('hôtes sans réponse', array_map(fn (array $r): string => $r[1], array_filter($resultats, fn (array $r): bool => ! $r[0])));
        $this->nommerHotes('hôtes pas encore sondés', array_fill_keys(array_keys(array_diff_key($hotes, $resultats)), null));
        $this->direEspaces($depot);
        if ($panne) {
            Log::warning('envoi.liens_sonde_douteuse : aucun hôte ne répond, panne probable de notre côté.', ['hotes' => count($resultats)]);
        }

        if ($restants > 0) {
            Log::warning('envoi.liens_sonde_incomplete : durée maximale atteinte, les hôtes restants passeront les premiers.', ['restants' => $restants]);
        }

        return $panne || $echecs > 0 || $restants > 0 ? self::FAILURE : self::SUCCESS;
    }
}
