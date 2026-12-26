<?php

namespace App\Services\Rgpd;

use App\Support\HmacSignature;
use Illuminate\Support\Str;

/**
 * Jeton du lien qui remet son dossier à une personne (art. 15 et 20) : `v1.<espace>.<demande>.<secret>.<signature>`.
 *
 * La personne n'a pas de compte, donc pas d'espace courant : c'est le lien qui dit dans quel espace lire, et la signature prouve que le CRM
 * l'a écrit. Rien n'est lu tant qu'elle n'est pas vérifiée ; ensuite la lecture se fait sous RLS, dans ce seul espace. La signature n'ouvre rien à
 * elle seule : l'empreinte du jeton entier doit être celle gardée sur la demande (`GdprPortabilityService::retrieve`).
 */
final class JetonDossier
{
    private const FORME = '/^(v1\.([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\.([1-9][0-9]{0,17})\.[A-Za-z0-9]{48})\.([0-9a-f]{64})$/D';

    public static function emettre(string $espace, int $demande): string
    {
        $charge = 'v1.' . $espace . '.' . $demande . '.' . Str::random(48);

        return $charge . '.' . HmacSignature::sign(self::cle(), $charge);
    }

    /** @return array{espace: string, demande: int}|null null pour toute cause de refus */
    public static function verifier(string $jeton): ?array
    {
        if (preg_match(self::FORME, $jeton, $m) !== 1 || ! HmacSignature::verify(self::cle(), $m[1], $m[4])) {
            return null;
        }

        return ['espace' => $m[2], 'demande' => (int) $m[3]];
    }

    /** Clé propre à cet usage, dérivée de celle de l'application : la même qui chiffre le dossier. */
    private static function cle(): string
    {
        return hash_hmac('sha256', 'rgpd-dossier-acces-v1', (string) config('app.key'));
    }
}
