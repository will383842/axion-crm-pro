<?php

namespace App\Crm\Opposition;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Une liste d'opposition n'a pas pu être lue : rien ne sort. Sans l'erreur d'origine, qui peut citer une adresse ou un numéro. */
final class ExportRefuse extends RuntimeException
{
    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? 'Les oppositions n’ont pas pu être lues : l’export est refusé, aucun fichier n’est produit. Réessayez, ou prévenez l’administrateur.');
    }

    /** La liste des apporteurs a un trou : réessayer n’y changera rien. Un autre espace n’apprend pas de quelle liste il s’agit. */
    public static function listeIncomplete(bool $dicible): self
    {
        return new self($dicible
            ? 'La liste des apporteurs est incomplète : aucun fichier n’est produit. Prévenez l’administrateur.'
            : 'Une liste d’exclusion est incomplète : aucun fichier n’est produit. Prévenez l’administrateur.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => 'oppositions_illisibles', 'message' => $this->getMessage()], 503);
    }
}
