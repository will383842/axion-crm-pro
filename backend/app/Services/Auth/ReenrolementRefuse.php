<?php

namespace App\Services\Auth;

use RuntimeException;

/**
 * Enrôlement 2FA refusé : la 2FA est déjà active et le second facteur n'a pas
 * été franchi dans la session courante. Rendu en 403 `two_factor_already_enabled`.
 */
class ReenrolementRefuse extends RuntimeException
{
    public const CODE_ERREUR = 'two_factor_already_enabled';
}
