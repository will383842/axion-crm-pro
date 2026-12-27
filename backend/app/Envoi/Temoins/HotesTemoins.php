<?php

namespace App\Envoi\Temoins;

use App\Envoi\Chauffe\Fournisseur;
use InvalidArgumentException;

/**
 * LISTE FERMÉE des fournisseurs de témoins relevables (R16). L'hôte IMAP est CODÉ ici (et répété dans le CHECK de la
 * table `envoi_temoins_acces`) : ni commande, ni route, ni base ne peut en nommer un autre, donc aucune connexion
 * sortante vers un hôte choisi par quelqu'un (pas de SSRF).
 *
 * Le mode de lecture est CODÉ aussi (`lecture`), ce n'est pas un réglage. Les deux Microsoft n'acceptent plus la connexion
 * par mot de passe : lecture HUMAINE (l'adresse seule est gardée, pour y envoyer l'essai ; aucune connexion IMAP).
 *
 * Limite écrite (rapport de la commande) : la pause automatique s'appuie sur {@see Fournisseur} (gmail, microsoft, autre).
 * Yahoo et Orange sont donc rattachés à « autre » pour la pause : un message en indésirables chez eux freine « autre ».
 */
final class HotesTemoins
{
    public const AUTOMATIQUE = 'automatique';

    public const HUMAINE = 'humaine';

    /** @var array<string, array{hote: string, dossiers: list<string>, pause: string, lecture: string}> */
    public const LISTE = [
        'gmail' => ['hote' => 'imap.gmail.com', 'dossiers' => ['[Gmail]/Spam', '[Gmail]/Courrier indésirable', '[Gmail]/Pourriel'], 'pause' => Fournisseur::GMAIL, 'lecture' => self::AUTOMATIQUE],
        'google_workspace' => ['hote' => 'imap.gmail.com', 'dossiers' => ['[Gmail]/Spam', '[Gmail]/Courrier indésirable', '[Gmail]/Pourriel'], 'pause' => Fournisseur::GMAIL, 'lecture' => self::AUTOMATIQUE],
        'outlook_com' => ['hote' => 'outlook.office365.com', 'dossiers' => ['Junk', 'Junk Email', 'Courrier indésirable'], 'pause' => Fournisseur::MICROSOFT, 'lecture' => self::HUMAINE],
        'microsoft_365' => ['hote' => 'outlook.office365.com', 'dossiers' => ['Junk', 'Junk Email', 'Courrier indésirable'], 'pause' => Fournisseur::MICROSOFT, 'lecture' => self::HUMAINE],
        'yahoo' => ['hote' => 'imap.mail.yahoo.com', 'dossiers' => ['Bulk', 'Bulk Mail'], 'pause' => Fournisseur::AUTRE, 'lecture' => self::AUTOMATIQUE],
        'orange' => ['hote' => 'imap.orange.fr', 'dossiers' => ['Spam', 'Junk', 'Courrier indésirable'], 'pause' => Fournisseur::AUTRE, 'lecture' => self::AUTOMATIQUE],
    ];

    /** @return array{hote: string, dossiers: list<string>, pause: string, lecture: string} */
    public static function pour(string $fournisseur): array
    {
        return self::LISTE[$fournisseur] ?? throw new InvalidArgumentException('Fournisseur de témoin hors liste.');
    }

    public static function hoteAutorise(string $hote): bool
    {
        foreach (self::LISTE as $fiche) {
            if ($fiche['hote'] === $hote) {
                return true;
            }
        }

        return false;
    }

    /** Vrai si AUCUNE lecture automatique n'existe pour ce fournisseur : constat humain obligatoire. */
    public static function lectureHumaine(string $fournisseur): bool
    {
        return self::pour($fournisseur)['lecture'] === self::HUMAINE;
    }

    /** Famille de pause (gmail, microsoft, autre) d'un fournisseur de témoin. */
    public static function pourPause(string $fournisseur): string
    {
        return self::pour($fournisseur)['pause'];
    }
}
