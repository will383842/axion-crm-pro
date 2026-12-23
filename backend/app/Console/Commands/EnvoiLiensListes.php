<?php

namespace App\Console\Commands;

use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\VerificationListesLiens;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** ENV-L5B — listes noires DBL et SURBL des hôtes de liens et du site principal. Éteint : aucune requête, aucune écriture. */
class EnvoiLiensListes extends Command
{
    use NommeHotesLiens;

    public const SIGNATURE_PLANIFIEE = 'envoi:liens:listes';

    protected $signature = self::SIGNATURE_PLANIFIEE;

    protected $description = 'Contrôle les hôtes de liens sur DBL et SURBL ; un hôte listé suspend le départ des messages qui le portent.';

    public function handle(DepotHotesLiens $depot, VerificationListesLiens $verification): int
    {
        if (config('envoi.liens.surveillance_active') !== true || ! DepotHotesLiens::pret()) {
            $this->info('Surveillance des liens éteinte (ENVOI_LIENS_SURVEILLANCE_ACTIVE).');

            return self::SUCCESS;
        }
        $bilan = ['liste' => 0, 'non_liste' => 0, 'douteux' => 0];
        $aRegarder = ['liste' => [], 'douteux' => []]; // hôte => détail
        $hotes = $depot->aControler();
        $bilan['douteux'] += $depot->espacesEnErreur; // les autres espaces sont contrôlés, mais ce passage n'est pas un vert
        foreach ($hotes as $hote => $lignes) {
            [$statut, $detail] = $verification->verifier($hote);
            foreach ($lignes as $l) {
                try {
                    $depot->noterListe($l['ws'], $l['id'], $statut, $detail);
                } catch (Throwable $e) {
                    $bilan['douteux']++; // un hôte en échec n'arrête pas les autres
                    $aRegarder['douteux'][$hote] = 'résultat non enregistré';
                    Log::error('envoi.liens_listes_non_note', ['workspace_id' => $l['ws'], 'hote' => $hote, 'erreur' => $e::class]);
                }
            }
            $bilan[$statut]++;
            if ($statut !== 'non_liste') {
                $aRegarder[$statut][$hote] = $detail;
            }
        }
        $this->info(sprintf('listés=%d non_listés=%d douteux=%d', $bilan['liste'], $bilan['non_liste'], $bilan['douteux']));
        $this->nommerHotes('hôtes listés', $aRegarder['liste']);
        $this->nommerHotes('hôtes douteux', $aRegarder['douteux']);
        $this->direEspaces($depot);
        if ($bilan['douteux'] > 0) {
            Log::warning('envoi.liens_listes_douteux : contrôle à refaire, personne n\'est mis en liste.', ['douteux' => $bilan['douteux']]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
