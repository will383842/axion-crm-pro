<?php

namespace App\Support\EspaceApporteur;

use App\Support\Partners\ConfigurationCanalInvalide;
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
    public const MODE_INCONNU = 'CRM_ESPACE_APPORTEUR_MODE — mode inconnu ; attendu : off, essai ou actif';

    /** Seuls « essai » et « actif », exactement, ouvrent le canal : vide ou mal écrit = fermé. */
    public static function estOuvert(): bool
    {
        return in_array(
            config('crm.espace_apporteur.mode'),
            [ConfigurationCanalPartners::MODE_ESSAI, ConfigurationCanalPartners::MODE_ACTIF],
            true,
        );
    }

    /**
     * Secret accepté pour ce `kid` dans le mode courant, sinon null.
     *
     * @throws RuntimeException configuration inutilisable (le message ne cite jamais un secret)
     */
    public static function secretPour(?string $kid): ?string
    {
        if (! self::estOuvert()) {
            throw new RuntimeException(self::MODE_INCONNU);
        }

        try {
            $cles = ConfigurationCanalPartners::lireListe(
                'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS',
                config('crm.espace_apporteur.entrant_secrets'),
                true,
            );
        } catch (ConfigurationCanalInvalide $e) {
            // Le message d'origine parle de Partners et d'un refus de démarrer : faux ici.
            throw new RuntimeException($e->variable . ' — ' . $e->raison);
        }

        // Sinon la clé d'essai, refusée en mode actif, passerait sous l'autre identifiant.
        if (count(array_unique($cles)) !== count($cles)) {
            throw new RuntimeException('CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS — même secret sous deux identifiants');
        }

        $kidEssai = config('crm.espace_apporteur.kid_essai');
        $kidEssai = is_string($kidEssai) ? trim($kidEssai) : $kidEssai;
        if ($kidEssai !== null && $kidEssai !== '' && (! is_string($kidEssai) || ! array_key_exists($kidEssai, $cles))) {
            throw new RuntimeException('CRM_ESPACE_APPORTEUR_KID_ESSAI — ne désigne aucune clé de CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS');
        }

        // Toute la configuration est parcourue, sauf ces réglages-ci : un canal ajouté plus tard est
        // couvert sans liste à tenir, et un secret rangé dans un tableau aussi. La casse est ignorée, et la
        // copie en base64 cherchée elle aussi.
        $autres = config()->all();
        unset($autres['crm']['espace_apporteur']);
        $ecritures = [...array_values($cles), ...array_map(fn (string $s): string => rtrim(base64_encode($s), '='), array_values($cles))];
        array_walk_recursive($autres, function (mixed $valeur) use ($ecritures): void {
            foreach ($ecritures as $ecriture) {
                if (is_string($valeur) && stripos($valeur, $ecriture) !== false) {
                    throw new RuntimeException('CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS — secret déjà utilisé par un autre réglage');
                }
            }
        });

        if ($kid === null || ! array_key_exists($kid, $cles)) {
            return null;
        }

        return $kid === $kidEssai && config('crm.espace_apporteur.mode') !== ConfigurationCanalPartners::MODE_ESSAI ? null : $cles[$kid];
    }
}
