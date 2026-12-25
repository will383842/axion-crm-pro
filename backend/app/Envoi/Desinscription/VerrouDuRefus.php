<?php

namespace App\Envoi\Desinscription;

use Illuminate\Support\Facades\DB;

/**
 * Un verrou par adresse, profil LinkedIn ou SIREN, tenu jusqu'à la fin de la transaction. Qui écrit un refus le PREND (et attend) ; qui réserve
 * ou confirme un départ l'ESSAIE sans attendre, avant de lire les registres. Un refus déjà validé est donc lu, un refus en train de s'écrire
 * vaut refus, et un refus qui arrive pendant la confirmation s'écrit juste après elle.
 */
final class VerrouDuRefus
{
    public static function adresse(string $ws, string $empreinte): string
    {
        return 'envoi_stop|' . $ws . '|' . trim($empreinte);
    }

    /** @param  string  $empreinte  `RegistreOppositionLinkedin::empreinte` */
    public static function profil(string $ws, string $empreinte): string
    {
        return 'envoi_stop_profil|' . $ws . '|' . $empreinte;
    }

    /** « À ne pas démarcher » vaut pour tous les espaces : la clé aussi. */
    public static function siren(string $siren): string
    {
        return 'envoi_stop_siren|' . trim($siren);
    }

    public static function prendre(string $cle): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$cle]);
    }

    public static function essayer(string $cle): bool
    {
        return (bool) DB::scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$cle]);
    }
}
