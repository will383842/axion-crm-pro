<?php

namespace App\Envoi\Registre;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Masquage d'un contenu envoyé : rend `masque_le` non nul. Aucune destruction (la clé se détruit par le coffre, sur décision écrite)
 * et aucun déchiffrement ici. Un contenu ne se masque qu'une fois.
 */
final class MasquageRegistre
{
    /** @return bool vrai si le contenu vient d'être masqué, faux s'il l'était déjà ou n'existe pas */
    public function masquer(string $ws, string $contenuId, string $par, string $motif): bool
    {
        $motif = trim($motif);
        if ($motif === '' || mb_strlen($motif) > 200) {
            throw new InvalidArgumentException('Masquage refusé : motif de 1 à 200 caractères requis.');
        }

        return WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_contenus_envoyes')
            ->where('workspace_id', $ws)->where('id', $contenuId)->whereNull('masque_le')
            ->update(['masque_le' => now(), 'masque_par' => $par, 'masque_motif' => $motif]) === 1);
    }
}
