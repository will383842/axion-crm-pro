<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;

/**
 * Les marques de session propres au compte connecté, en UN seul endroit : second facteur, secours, ouverture par mot de passe
 * ou par lien. Chaque connexion les oublie juste après `regenerate()`, avant d'en poser de nouvelles ; une marque nouvelle
 * s'ajoute ici. La confirmation d'un geste passe par un en-tête : elle ne laisse rien en session.
 *
 * `connecte_le` n'en fait pas partie : chaque connexion la réécrit.
 */
final class MarquesSession
{
    public const SECOND_FACTEUR = '2fa_passed_at';

    public const MOT_DE_PASSE = 'ouverte_par_mot_de_passe';

    public const SECOURS = 'secours_double_auth';

    public const PAR_LIEN = 'auth_recente_par_lien';

    public const PAR_LIEN_A = 'auth_recente_par_lien_a';

    public const A_OUBLIER = [self::SECOND_FACTEUR, self::MOT_DE_PASSE, self::SECOURS, self::PAR_LIEN, self::PAR_LIEN_A];

    public static function oublier(Request $request): void
    {
        $request->session()->forget(self::A_OUBLIER);
    }
}
