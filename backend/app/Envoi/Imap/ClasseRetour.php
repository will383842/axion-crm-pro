<?php

namespace App\Envoi\Imap;

/** Les classes de retour. Jamais d'« ouverture » : on n'en mesure aucune. */
enum ClasseRetour: string
{
    case ReponseHumaine = 'reponse_humaine';
    case AutoReponse = 'auto_reponse';
    case Desinscription = 'desinscription';
    case Hostile = 'hostile';
    case RebondDur = 'rebond_dur';
    case RebondMou = 'rebond_mou';
    /** Un filtre anti-spam retient notre message tant qu'une PERSONNE n'a pas ouvert son lien ({@see DemandeValidation}). Ni réponse, ni rebond, ni plainte. */
    case ValidationDemandee = 'validation_demandee';
}
