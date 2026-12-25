<?php

namespace App\Crm\Entreprises;

use App\Crm\Ingest\RapprochementApporteur;

/**
 * V3-09 — adresse de l'historique des apporteurs d'une entreprise dans la console du site :
 * `<CONSOLE_SITE_URL>/apporteurs/entreprises?siren=<9 chiffres>`.
 *
 * Fonction pure : aucun appel réseau, et le SIREN est la seule donnée de l'adresse. Variable vide, base qui n'est
 * pas en https, SIREN absent ou faux : `null`, donc pas de lien. Le DROIT de voir ce lien est vérifié par l'appelant
 * (`HistoriqueApporteursController`, rôle owner).
 */
final class LienConsoleApporteurs
{
    private const CHEMIN = '/apporteurs/entreprises';

    public static function pour(?string $siren): ?string
    {
        $base = self::base();

        return $base === null || ! self::sirenValide($siren) ? null : $base . self::CHEMIN . '?siren=' . $siren;
    }

    /** 9 chiffres exactement (rien n'est corrigé), clé de Luhn juste, et pas « 000000000 ». */
    private static function sirenValide(?string $siren): bool
    {
        return $siren !== null && preg_match('/^\d{9}$/D', $siren) === 1 && $siren !== '000000000'
            && RapprochementApporteur::chiffresLuhn($siren, 9) !== null;
    }

    /** Base sans barre finale ; https seulement, sans identifiant, paramètre ni fragment. */
    private static function base(): ?string
    {
        $brut = config('crm.console_site_url');
        $base = is_string($brut) ? trim($brut) : '';
        if ($base === '' || preg_match('/[\x00-\x20\x7f?#\\\\]/', $base) === 1) {
            return null;
        }
        $p = parse_url($base);
        if ($p === false || strtolower($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') === '' || isset($p['user']) || isset($p['pass'])) {
            return null;
        }

        return rtrim($base, '/');
    }
}
