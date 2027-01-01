<?php

namespace App\Envoi\FeuVert;

use App\Envoi\Orchestration\PorteEnvoiReelle;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Pourquoi un espace n'écrit pas, même à ses témoins : les points rouges, en clair. Lecture seule, n'autorise jamais rien. */
final class RaisonsDeRetenue
{
    /** Le geste à faire au terminal : l'écran, lui, ne montre aucune commande. */
    private const GESTES = ['auto.mode_temoins_vrai' => 'envoi:temoins-on'];

    public function __construct(private readonly ListeFeuVert $liste, private readonly PorteEnvoiReelle $porte) {}

    /**
     * @param  list<string>  $sauf  codes que l'appelant n'exige pas
     * @return list<string> « code : détail » ; vide : aucun point rouge
     */
    public function pour(string $ws, array $sauf = []): array
    {
        $porte = $this->porte->motifFermeture();
        if ($porte !== null) {
            return ['envoi fermé : ' . $porte];
        }
        try {
            $codes = array_values(array_diff($this->liste->motifsDeNePasEssayer($ws), $sauf));
            $details = [];
            foreach ($codes === [] ? [] : $this->liste->points($ws) as $p) {
                $details[$p->code] = $p->libelle . '. ' . $p->detail;
            }

            return array_map(static fn (string $c): string => $c . (isset($details[$c]) ? ' : ' . $details[$c] : '')
                . (isset(self::GESTES[$c]) ? ' Commande : ' . self::GESTES[$c] . '.' : ''), $codes);
        } catch (Throwable $e) {
            Log::error('envoi.raisons_illisibles', ['workspace_id' => $ws, 'erreur' => $e::class]);

            return ['points_illisibles : les points du feu vert n’ont pas pu être lus (voir le journal).'];
        }
    }
}
