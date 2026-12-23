<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Auth\ConfirmationForte;
use Illuminate\Foundation\Application;

/**
 * ENV-L4B — pour les tests qui portent sur AUTRE CHOSE que la confirmation forte : le code est réputé bon.
 * Les droits restent contrôlés par le middleware. Le vrai chemin (codes, usage unique, essais) est joué par `ConfirmationForteEnvoiTest`.
 */
final class ConfirmationForteAccordee extends ConfirmationForte
{
    public static function poser(Application $app): void
    {
        $app->bind(ConfirmationForte::class, self::class);
    }

    public function verifier(User $u, ?string $code): ?string
    {
        return null;
    }
}
