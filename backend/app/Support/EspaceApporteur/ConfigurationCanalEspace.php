<?php

namespace App\Support\EspaceApporteur;

use App\Support\Partners\ConfigurationCanalPartners;
use RuntimeException;

/**
 * V4-02 — configuration validée du canal « espace apporteur ». Mêmes modes et mêmes règles de clés
 * que le canal Partners (`ConfigurationCanalPartners`), mais ses PROPRES réglages `crm.espace_apporteur.*`.
 *
 * Différence voulue : une configuration fausse FERME le canal (404) sans empêcher le CRM de démarrer.
 */
final class ConfigurationCanalEspace
{
    /** Réglages des autres canaux : un secret qui y figure est refusé ici. */
    private const SECRETS_DES_AUTRES_CANAUX = [
        'crm.ingest.hmac_secret', 'crm.collecte.hmac_secret', 'crm.partners.entrant_secrets',
        'crm.partners.sortant_secrets', 'crm.partners.api3_tokens',
    ];

    /**
     * Secret accepté pour ce `kid` dans le mode courant, sinon null.
     *
     * @throws RuntimeException configuration inutilisable (le message ne cite jamais un secret)
     */
    public static function secretPour(string $mode, ?string $kid): ?string
    {
        if (! in_array($mode, [ConfigurationCanalPartners::MODE_ESSAI, ConfigurationCanalPartners::MODE_ACTIF], true)) {
            throw new RuntimeException('CRM_ESPACE_APPORTEUR_MODE : mode inconnu ; attendu : off, essai ou actif');
        }
        $cles = ConfigurationCanalPartners::lireListe(
            'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS',
            config('crm.espace_apporteur.entrant_secrets'),
            true,
        );
        foreach (self::SECRETS_DES_AUTRES_CANAUX as $reglage) {
            $autre = config($reglage);
            foreach ($cles as $secret) {
                if (is_string($autre) && str_contains($autre, $secret)) {
                    throw new RuntimeException('CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS : secret déjà utilisé par un autre canal');
                }
            }
        }
        if ($kid === null || ! array_key_exists($kid, $cles)) {
            return null;
        }
        $kidEssai = trim((string) config('crm.espace_apporteur.kid_essai', ''));

        return $kid === $kidEssai && $mode !== ConfigurationCanalPartners::MODE_ESSAI ? null : $cles[$kid];
    }
}
