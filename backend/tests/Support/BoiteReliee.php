<?php

namespace Tests\Support;

use App\Crm\SuiviBoites\ConsignerEnvoiExterne;
use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Crm\SuiviBoites\ReleveSuivi;
use Webklex\PHPIMAP\Config;

/** Boîtes reliées : clé fictive, faux serveur IMAP, messages envoyés fictifs. Aucun réseau. */
final class BoiteReliee
{
    public const CLE = 'base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    public const MOT_DE_PASSE = 'zz-secret-fictif-7391';

    public static function allumer(): void
    {
        config(['crm.suivi_boites.actif' => true, 'crm.suivi_boites.cle' => self::CLE]);
        FauxServeurImap::reinitialiser();
        app()->bind(ReleveSuivi::class, fn (): ReleveSuivi => self::releve());
    }

    public static function releve(): ReleveSuivi
    {
        return new ReleveSuivi(app(DepotSuiviBoites::class), app(ConsignerEnvoiExterne::class), static fn (): FauxProtocoleImap => new FauxProtocoleImap(Config::make(), true, 'ssl'));
    }

    /** @param  array<string, string>  $enTetes  en plus ou à la place de ceux par défaut */
    public static function deposer(int $uid, string $a, string $id, string $objet = 'Objet fictif', string $corps = 'Bonjour, voici ma proposition.', array $enTetes = [], ?int $taille = null): void
    {
        $quand = now()->subDays(2)->utc();
        $lignes = '';
        foreach ($enTetes + ['From' => 'moi@zz-boite.test', 'To' => $a, 'Subject' => $objet, 'Message-ID' => "<{$id}>", 'Date' => $quand->format('D, d M Y H:i:s +0000'), 'Content-Type' => 'text/plain; charset=UTF-8'] as $nom => $valeur) {
            $lignes .= "{$nom}: {$valeur}\r\n";
        }
        FauxServeurImap::deposer($uid, $lignes . "\r\n" . $corps . "\r\n", $quand->format('d-M-Y H:i:s +0000'), $taille);
    }
}
