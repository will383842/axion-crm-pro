<?php

namespace App\Crm\Fiche;

use App\Services\Audit\AuditHashChain;
use Throwable;

/**
 * Lot 3 F4 — UNIQUE point d'écriture du journal des lectures de texte (Q9 : `audit_logs`, chaîné, ajout seul).
 * Une ligne par lecture : qui, quel texte (genre et id), quand. Jamais le texte. Rend `false` si l'écriture échoue
 * (le journal est fermé en cas d'échec : l'appelant ne livre alors AUCUN texte).
 */
class JournalLectures
{
    public function __construct(private readonly AuditHashChain $chaine) {}

    public function consigner(string $espace, string $utilisateur, string $personKey, string $genre, int $id, string $ip): bool
    {
        try {
            $this->chaine->record([
                'workspace_id' => $espace,
                'user_id' => $utilisateur,
                'method' => 'fiche.texte_lu',
                'path' => "persons/{$personKey}/textes/{$genre}/{$id}",
                'status' => 200,
                'ip' => $ip,
            ]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
