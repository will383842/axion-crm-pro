<?php

namespace App\Crm\FileContact;

use Illuminate\Support\Facades\DB;

/**
 * V4-15 — réglages de la future file de contact d'un espace (`workspaces.settings -> file_contact`, aucune migration).
 *
 * VALEURS PAR DÉFAUT — À CONFIRMER PAR LE RESPONSABLE. Aucun texte officiel n'a pu être lu (voir
 * `docs/conformite/V4-26-relecture-regles-contact.md`) ; les valeurs viennent de sources secondaires sur la
 * réglementation française du démarchage téléphonique des consommateurs :
 *  - décret n° 2022-1313 du 13 octobre 2022 : du lundi au vendredi, 10 h-13 h et 14 h-20 h, jamais un jour férié,
 *    4 sollicitations au plus par personne sur 30 jours, pas de rappel après un refus ;
 *  - jours fériés : art. L3133-1 du code du travail (métropole ; les fériés locaux s'ajoutent par espace) ;
 *  - loi n° 2025-594 du 30 juin 2025 : consentement préalable du consommateur depuis le 11 août 2026 ;
 *  - un décret n° 2026-662 est cité par des sources secondaires : NON VÉRIFIÉ, rien n'en est tiré.
 * `plafond_jour` ne vient d'aucun texte : c'est une prudence interne.
 *
 * Ces valeurs servent aussi de BORNES : un réglage peut restreindre, jamais élargir.
 */
final class ReglagesFileContact
{
    public const CLE = 'file_contact';

    public const FUSEAU = 'Europe/Paris';

    public const PLAGES_MAXIMALES = [['debut' => '10:00', 'fin' => '13:00'], ['debut' => '14:00', 'fin' => '20:00']];

    public const DEFAUTS = [
        'actif' => false,                     // interrupteur ÉTEINT par défaut
        'jours' => [1, 2, 3, 4, 5],           // ISO : 1 = lundi. À confirmer par le responsable.
        'plages' => self::PLAGES_MAXIMALES,   // à confirmer par le responsable
        'feries_supplementaires' => [],
        'plafond_jour' => 20,                 // personnes par jour ; à confirmer par le responsable
        'plafond_personne_30j' => 4,          // à confirmer par le responsable
    ];

    /**
     * Illisible, hors bornes ou espace à la corbeille : défauts, donc interrupteur éteint (échec fermé).
     *
     * @return array<string, mixed>
     */
    public static function lire(string $workspaceId): array
    {
        $brut = DB::table('workspaces')->where('id', $workspaceId)->whereNull('deleted_at')->value('settings');
        $tous = is_string($brut) ? json_decode($brut, true) : null;
        $poses = is_array($tous) && is_array($tous[self::CLE] ?? null) ? $tous[self::CLE] : [];
        $reglages = array_merge(self::DEFAUTS, array_intersect_key($poses, self::DEFAUTS));

        return self::erreurs($reglages) === [] ? $reglages : self::DEFAUTS;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, string> champ => message
     */
    public static function erreurs(array $r): array
    {
        $e = [];
        if (! is_bool($r['actif'] ?? null)) {
            $e['actif'] = 'Vrai ou faux attendu.';
        }
        $jours = $r['jours'] ?? null;
        if (! is_array($jours) || array_filter($jours, static fn ($j): bool => ! in_array($j, self::DEFAUTS['jours'], true)) !== []) {
            $e['jours'] = 'Jours permis : du lundi (1) au vendredi (5).';
        }
        $plages = $r['plages'] ?? null;
        if (! is_array($plages) || count($plages) > 2 || array_filter($plages, static fn ($p): bool => ! self::plageValide($p)) !== []) {
            $e['plages'] = 'Deux plages au plus, chacune comprise dans 10:00-13:00 ou 14:00-20:00.';
        }
        $feries = $r['feries_supplementaires'] ?? null;
        if (! is_array($feries) || count($feries) > 100 || array_filter($feries, static fn ($d): bool => ! self::dateValide($d)) !== []) {
            $e['feries_supplementaires'] = 'Dates au format AAAA-MM-JJ, 100 au plus.';
        }
        foreach (['plafond_jour', 'plafond_personne_30j'] as $champ) {
            $max = self::DEFAUTS[$champ];
            $v = $r[$champ] ?? null;
            if (! is_int($v) || $v < 0 || $v > $max) {
                $e[$champ] = "Nombre entier entre 0 et {$max}.";
            }
        }

        return $e;
    }

    private static function plageValide(mixed $p): bool
    {
        if (! is_array($p) || ! is_string($p['debut'] ?? null) || ! is_string($p['fin'] ?? null)) {
            return false;
        }
        foreach ([$p['debut'], $p['fin']] as $h) {
            if (preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $h) !== 1) {
                return false;
            }
        }
        foreach (self::PLAGES_MAXIMALES as $max) {
            if ($p['debut'] >= $max['debut'] && $p['fin'] <= $max['fin'] && $p['debut'] < $p['fin']) {
                return true;
            }
        }

        return false;
    }

    private static function dateValide(mixed $d): bool
    {
        return is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
