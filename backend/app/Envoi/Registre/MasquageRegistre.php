<?php

namespace App\Envoi\Registre;

use App\Envoi\Depot\DepotSocle;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Masquage d'un contenu envoyé : rend `masque_le` non nul. Aucune destruction (la clé se détruit par le coffre, sur décision écrite)
 * et aucun déchiffrement ici. Un contenu ne se masque qu'une fois.
 */
final class MasquageRegistre
{
    public function __construct(private readonly ?DepotSocle $journal = null) {}

    /** @return bool vrai si le contenu vient d'être masqué, faux s'il l'était déjà ou n'existe pas */
    public function masquer(string $ws, string $contenuId, string $par, string $motif): bool
    {
        $motif = trim($motif);
        if ($motif === '' || mb_strlen($motif) > 200) {
            throw new InvalidArgumentException('Masquage refusé : motif de 1 à 200 caractères requis.');
        }

        $fait = WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_contenus_envoyes')
            ->where('workspace_id', $ws)->where('id', $contenuId)->whereNull('masque_le')
            ->update(['masque_le' => now(), 'masque_par' => $par, 'masque_motif' => $motif]) === 1);
        if ($fait) {
            // Même journal des commandes que la destruction de clé du coffre : qui, quel contenu, jamais le texte ni le motif en clair.
            ($this->journal ?? app(DepotSocle::class))->journaliser($ws, 'masquage_contenu_registre', $par, ['contenu_id' => $contenuId, 'motif_longueur' => mb_strlen($motif)]);
        }

        return $fait;
    }
}
