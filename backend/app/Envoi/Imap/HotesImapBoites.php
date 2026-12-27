<?php

namespace App\Envoi\Imap;

/**
 * LISTES FERMÉES des hôtes IMAP des boîtes d'envoi (D1) : ni commande, ni route, ni base ne peut nommer un autre hôte (pas de
 * SSRF). Port 993 (TLS implicite) seul.
 * ADMIS_EN_BASE est répétée à l'identique dans le CHECK de `envoi_boites_acces_imap` : elle couvre les lignes déjà posées.
 * PROPOSES est la liste offerte à un NOUVEL accès : Microsoft n'accepte plus la connexion IMAP par mot de passe.
 */
final class HotesImapBoites
{
    /** @var list<string> */
    public const ADMIS_EN_BASE = [
        'imap.gmail.com', 'imap.mail.yahoo.com', 'imap.orange.fr', 'outlook.office365.com', 'imap.mail.ovh.net', 'ssl0.ovh.net',
        'imap.zoho.com', 'imappro.zoho.com', 'imap.zoho.eu', 'imappro.zoho.eu', 'mail.infomaniak.com',
    ];

    /** @var list<string> */
    public const PROPOSES = [
        'imap.gmail.com', 'imap.mail.yahoo.com', 'imap.orange.fr', 'imap.mail.ovh.net', 'ssl0.ovh.net',
        'imap.zoho.com', 'imappro.zoho.com', 'imap.zoho.eu', 'imappro.zoho.eu', 'mail.infomaniak.com',
    ];

    public const HOTE_MICROSOFT = 'outlook.office365.com';

    public const REFUS_MICROSOFT = 'Microsoft n\'accepte plus la connexion par mot de passe : choisissez un autre hébergeur.';

    /** Lecture d'un accès déjà posé. */
    public static function hoteAutorise(string $hote): bool
    {
        return in_array($hote, self::ADMIS_EN_BASE, true);
    }

    /** Pose d'un nouvel accès. */
    public static function hotePropose(string $hote): bool
    {
        return in_array($hote, self::PROPOSES, true);
    }
}
