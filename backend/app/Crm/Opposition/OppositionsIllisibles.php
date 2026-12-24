<?php

namespace App\Crm\Opposition;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Une liste d'opposition n'a pas pu être lue : rien ne sort. Sans l'erreur d'origine, qui peut citer une adresse ou un numéro. */
final class OppositionsIllisibles extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Les oppositions n’ont pas pu être lues : l’export est refusé, aucun fichier n’est produit. Réessayez, ou prévenez l’administrateur.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => 'oppositions_illisibles', 'message' => $this->getMessage()], 503);
    }
}
