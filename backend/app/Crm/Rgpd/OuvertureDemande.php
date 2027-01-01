<?php

namespace App\Crm\Rgpd;

use App\Crm\Joignabilite\RecalculCible;
use App\Models\RgpdRequest;

/** L'unique façon d'ouvrir une demande RGPD depuis la console : « Demandes RGPD » et la liste des trois ans. */
final class OuvertureDemande
{
    /** @param  array<mixed>  $metadata */
    public static function ouvrir(?string $espace, string $type, string $email, array $metadata = []): RgpdRequest
    {
        $req = RgpdRequest::create([
            'workspace_id' => $espace,
            'type' => $type,
            'status' => 'pending',
            'subject_email' => mb_strtolower(trim($email)), // comparée partout ainsi ; la base, elle, distingue « É » de « é »
            'requested_at' => now(),
            'metadata' => $metadata,
        ]);

        if ($type === 'opposition') {
            RecalculCible::adresses([$req->subject_email]); // une demande ouverte ferme déjà l'adresse
        }

        // L3c-0 : une demande d'effacement venue de la console est SIGNALÉE à
        // le fondateur (notification + pastille « Demandes RGPD »), qui décide.
        if ($type === 'erasure' && $req->workspace_id !== null) {
            SignalementDemandeEffacement::signalerApresReponse((string) $req->workspace_id, 'console');
        }

        return $req;
    }
}
