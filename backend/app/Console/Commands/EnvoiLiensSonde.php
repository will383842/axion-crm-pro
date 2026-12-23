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
    public const SIGNATURE_PLANIFIEE = 'envoi:liens:sonde';

    protected $signature = self::SIGNATURE_PLANIFIEE;

    protected $description = 'Vérifie que les hôtes de liens répondent ; plusieurs échecs de suite donnent le motif « lien injoignable ».';

    public function handle(DepotHotesLiens $depot, SondeLiens $sonde): int
    {
        if (config('envoi.liens.sonde_active') !== true || ! DepotHotesLiens::pret()) {
            $this->info('Sonde des liens éteinte (ENVOI_LIENS_SONDE_ACTIVE).');

            return self::SUCCESS;
        }
        $hotes = $depot->aControler();
        $resultats = [];
        foreach (array_keys($hotes) as $hote) {
            $resultats[$hote] = $sonde->sonder($hote);
        }
        $joignables = count(array_filter($resultats, fn (array $r) => $r[0]));
        // Aucun hôte ne répond : panne probable de NOTRE côté. Personne n'est déclaré injoignable, aucun compteur ne bouge.
        $panne = $resultats !== [] && $joignables === 0;
        $echecs = 0;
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
        if ($panne) {
            Log::warning('envoi.liens_sonde_douteuse : aucun hôte ne répond, panne probable de notre côté.', ['hotes' => count($resultats)]);
        }

        return $panne || $echecs > 0 ? self::FAILURE : self::SUCCESS;
    }
}
