<?php

namespace App\Crm\Fiche;

/**
 * Lot 3 F7 — état de prospection d'une personne (conception §2.5) : fonction PURE, sans base ni horloge.
 *
 * L'état est dérivé à la lecture et jamais stocké. Ordre de priorité (le premier fait vrai gagne) :
 * efface > ecarte > cliente > demande > repondu > contacte > en_file > a_contacter.
 * Les étapes `devis` / `gagne` et les montants restent hors fiche.
 */
final class EtatProspection
{
    /** @var list<string> */
    public const ETATS = ['efface', 'ecarte', 'cliente', 'demande', 'repondu', 'contacte', 'en_file', 'a_contacter'];

    public static function pour(
        bool $efface,
        bool $ecarte,
        bool $cliente,
        bool $demande,
        bool $repondu,
        bool $contacte,
        bool $enFile,
    ): string {
        return match (true) {
            $efface => 'efface',
            $ecarte => 'ecarte',
            $cliente => 'cliente',
            $demande => 'demande',
            $repondu => 'repondu',
            $contacte => 'contacte',
            $enFile => 'en_file',
            default => 'a_contacter',
        };
    }
}
