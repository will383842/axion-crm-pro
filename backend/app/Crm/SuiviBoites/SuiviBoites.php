<?php

namespace App\Crm\SuiviBoites;

use App\Envoi\Chiffrement\CoffreClesPersonnes;
use Illuminate\Encryption\Encrypter;

/**
 * L'interrupteur et la clé des boîtes reliées. ÉTEINT par défaut (`CRM_SUIVI_BOITES_ACTIF`) ; sans `CRM_SUIVI_BOITES_KEY` valable, rien ne
 * s'enregistre ni ne se lit. La clé fait 32 octets (« base64:… ») et n'est JAMAIS celle de l'application : une fuite de APP_KEY n'ouvre aucune boîte.
 */
final class SuiviBoites
{
    public static function ouvert(): bool
    {
        return config('crm.suivi_boites.actif') === true && self::coffre() !== null
            && strlen((string) config('envoi.cle_empreinte_personnes')) >= CoffreClesPersonnes::CLE_EMPREINTE_MIN;
    }

    public static function coffre(): ?Encrypter
    {
        $cle = self::octets((string) config('crm.suivi_boites.cle'));
        $interdites = array_map(self::octets(...), array_map(strval(...), [config('app.key'), ...(array) config('app.previous_keys', [])]));
        if ($cle === null || in_array($cle, $interdites, true)) {
            return null;
        }

        return new Encrypter($cle, 'aes-256-gcm');
    }

    private static function octets(string $cle): ?string
    {
        $brut = str_starts_with($cle, 'base64:') ? base64_decode(substr($cle, 7), true) : false;

        return is_string($brut) && strlen($brut) === 32 ? $brut : null;
    }
}
