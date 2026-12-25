<?php

namespace App\Envoi\Registre;

use App\Envoi\Exceptions\EnvoiRefuse;

/**
 * Garde de départ : AVANT tout départ d'e-mail, interroge le registre anti-doublon (LectureRegistre, masquage compris)
 * et refuse un message que la personne a déjà reçu. Lecture seule : aucune écriture, aucun envoi, et rien ici ne touche
 * à `ENVOI_REEL_ACTIF`. Le refus est définitif (jamais un report).
 */
final class GardeDepart
{
    public function __construct(private readonly LectureRegistre $registre) {}

    /** @throws EnvoiRefuse si la personne a déjà reçu ce message (DEJA_RECU) ou si l'empreinte est vide/mal formée (EMPREINTE_INVALIDE) */
    public function verifier(string $ws, string $personne, string $empreinteMessage): void
    {
        if ($this->registre->dejaRecu($ws, $personne, $empreinteMessage)) {
            throw EnvoiRefuse::dejaRecu();
        }
    }
}
