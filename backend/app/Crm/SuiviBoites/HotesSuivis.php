<?php

namespace App\Crm\SuiviBoites;

/** LISTE FERMÉE des hôtes IMAP des boîtes reliées, répétée dans le CHECK de `suivi_boites` : aucun autre n'est jamais joint. Port 993, TLS vérifié. */
final class HotesSuivis
{
    /** @var array<string, string> hôte => fournisseur (valeur du registre) */
    public const LISTE = [
        'imap.gmail.com' => 'gmail',
        'imap.zoho.eu' => 'zoho',
        'imappro.zoho.eu' => 'zoho',
        'imap.zoho.com' => 'zoho',
        'imappro.zoho.com' => 'zoho',
    ];

    public const PORT = 993;
}
