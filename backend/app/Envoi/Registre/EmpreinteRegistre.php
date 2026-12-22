<?php

namespace App\Envoi\Registre;

use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\EmpreinteTemoin;
use RuntimeException;

/**
 * Empreinte du destinataire dans le registre (`envoi_departs`, `envoi_registre_envois`) : HMAC-SHA256 de l'adresse normalisée,
 * avec la clé DÉDIÉE `envoi.cle_empreinte_personnes` (ENVOI_CLE_EMPREINTE_PERSONNES, comme CoffreClesPersonnes) dérivée PAR ESPACE.
 * Jamais un sha256 nu : avec une liste d'adresses, un sha256 nu se renverse et rendrait le registre lisible à qui lit la base.
 * Ces tables sont en ajout seul : ce calcul est figé dès la première écriture. Changer la clé rendrait les lignes existantes
 * introuvables : INTERDIT sauf migration planifiée. Sans clé valable : refus (fermé), aucun repli.
 */
final class EmpreinteRegistre
{
    public static function calculer(string $ws, string $personne): string
    {
        $cle = (string) config('envoi.cle_empreinte_personnes');
        if (strlen($cle) < CoffreClesPersonnes::CLE_EMPREINTE_MIN) {
            throw new RuntimeException('Configuration invalide : ENVOI_CLE_EMPREINTE_PERSONNES (' . CoffreClesPersonnes::CLE_EMPREINTE_MIN . ' caractères au moins) requise.');
        }
        // Libellé distinct de celui du coffre : l'empreinte du registre ne se confond pas avec celle de la table des clés.
        $sel = hash_hmac('sha256', 'envoi-registre-destinataire|' . $ws, $cle);

        return hash_hmac('sha256', EmpreinteTemoin::normaliser($personne), $sel);
    }
}
