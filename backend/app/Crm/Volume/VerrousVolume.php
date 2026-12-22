<?php

namespace App\Crm\Volume;

/**
 * Verrous anti-production des commandes de volume (L8-11, réutilisés par L8-12).
 *
 * Fonction pure : elle liste les refus, chaque verrou refuse seul. Une liste vide = autorisé.
 */
final class VerrousVolume
{
    /** Liste FERMÉE des hôtes de base acceptés (nom du conteneur de la CI inclus). */
    public const HOTES_AUTORISES = ['127.0.0.1', 'localhost', 'axion-ci-postgres'];

    /** Au-delà, la base est jugée réelle (reconnue à son contenu). */
    public const FICHES_HORS_ESPACE_MAX = 1000;

    /**
     * @return list<string> raisons de refus (vide si tout est permis)
     */
    public static function refus(string $appEnv, bool $envoiReelActif, string $hoteBase, ?string $autorise, int $fichesHorsEspace): array
    {
        $refus = [];
        if ($appEnv === 'production') {
            $refus[] = 'APP_ENV=production : refusé.';
        }
        if ($envoiReelActif) {
            $refus[] = 'ENVOI_REEL_ACTIF=true : refusé.';
        }
        if (! in_array($hoteBase, self::HOTES_AUTORISES, true)) {
            $refus[] = 'hôte de base hors liste fermée (' . implode(', ', self::HOTES_AUTORISES) . ').';
        }
        if ($autorise !== '1') {
            $refus[] = 'VOLUME_FICTIF_AUTORISE=1 absent : refusé.';
        }
        if ($fichesHorsEspace > self::FICHES_HORS_ESPACE_MAX) {
            $refus[] = 'la base contient plus de ' . self::FICHES_HORS_ESPACE_MAX . ' fiches hors espace volume-fictif : base réelle présumée.';
        }

        return $refus;
    }
}
