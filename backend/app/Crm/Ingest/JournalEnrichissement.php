<?php

namespace App\Crm\Ingest;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Le journal du micro-CRM (`reseau_enrichissements_journal`, ajout seul), écrit par la validation (MC-04) et par l'annulation (MC-05).
 *
 * `origine_avant` porte l'origine du champ ET sa date (`collected|2026-01-02T03:04:05+00:00`) : MC-04 n'y gardait que l'origine, ce qui ne
 * suffisait pas à remettre la fiche comme avant. Aucune migration : la colonne est un texte libre de 200 caractères.
 *
 * Deux liens de plus, sans migration non plus, et sans aucune valeur en clair :
 *  - `fiche_creee` porte dans `valeur_apres` une empreinte HMAC par champ posé : on voit si quelqu'un a changé la fiche depuis ;
 *  - `rattachement` porte dans `origine_avant` le numéro d'une proposition que cette validation a OUVERTE, ou trouvée déjà ouverte (`reprise`).
 */
final class JournalEnrichissement
{
    private const LONGUEUR = 2000;

    private const PROPOSITION = ['ouverte' => 'proposition_ouverte:', 'reprise' => 'proposition_reprise:'];

    /** @param  array{espace: string, enr: int, lot: string, par: string, ...}  $env */
    public static function ecrire(array $env, string $entite, int $id, string $geste, ?string $champ = null, ?string $avant = null, ?string $apres = null, ?string $origineAvant = null): void
    {
        DB::table('reseau_enrichissements_journal')->insert([
            'workspace_id' => $env['espace'], 'lot_id' => $env['lot'], 'enrichissement_id' => $env['enr'], 'entite' => $entite, 'entite_id' => $id, 'geste' => $geste,
            'champ' => $champ, 'valeur_avant' => $avant === null ? null : mb_substr($avant, 0, self::LONGUEUR),
            'valeur_apres' => $apres === null ? null : mb_substr($apres, 0, self::LONGUEUR), 'origine_avant' => $origineAvant, 'par' => $env['par'], 'le' => now(),
        ]);
    }

    /** L'origine d'un champ et sa date, à garder avant d'écrire ; `null` : champ sans origine. */
    public static function origine(stdClass $fiche, string $colonne): ?string
    {
        $origine = OriginesDesChamps::decoder($fiche->field_origins)[$colonne] ?? null;
        $date = OriginesDesChamps::decoder($fiche->field_origins_at)[$colonne] ?? null;

        return $origine === null ? null : mb_substr($origine . ($date === null ? '' : '|' . $date), 0, 200);
    }

    /** @return array{0: ?string, 1: ?string} l'origine et sa date */
    public static function lireOrigine(?string $gardee): array
    {
        if ($gardee === null) {
            return [null, null];
        }
        $parts = explode('|', $gardee, 2);

        return [$parts[0], $parts[1] ?? null];
    }

    // ── Fiche créée ─────────────────────────────────────────────────────────

    /** @param  array<string, ?string>  $valeurs  colonne => valeur posée à la création */
    public static function empreindre(array $valeurs): string
    {
        $empreintes = [];
        foreach ($valeurs as $colonne => $valeur) {
            if (RemonteeDesChamps::texte($valeur) !== null) {
                $empreintes[$colonne] = self::empreinte($colonne, $valeur);
            }
        }

        return OriginesDesChamps::encoder($empreintes);
    }

    /** @return ?array<string, string> colonne => empreinte ; `null` : inconnues (journal effacé) */
    public static function empreintes(?string $gardees): ?array
    {
        $lues = $gardees === null ? null : json_decode($gardees, true);

        return is_array($lues) ? OriginesDesChamps::decoder($lues) : null;
    }

    /** La fiche créée portait-elle cette valeur ? `null` : on ne sait plus. */
    public static function porte(?string $gardees, string $colonne, string $valeur): ?bool
    {
        $posees = self::empreintes($gardees);

        return $posees === null ? null : hash_equals($posees[$colonne] ?? '', self::empreinte($colonne, $valeur));
    }

    private static function empreinte(string $colonne, ?string $valeur): string
    {
        return substr(hash_hmac('sha256', $colonne . '|' . RemonteeDesChamps::texte($valeur), (string) config('app.key')), 0, 40);
    }

    // ── Propositions du lot ─────────────────────────────────────────────────

    /** @param  array{espace: string, enr: int, lot: string, par: string, ...}  $env */
    public static function lierProposition(array $env, string $entite, int $id, string $champ, int $proposition, bool $ouverte): void
    {
        self::ecrire($env, $entite, $id, 'rattachement', $champ, null, null, self::PROPOSITION[$ouverte ? 'ouverte' : 'reprise'] . $proposition);
    }

    /** @return ?array{id: int, ouverte: bool} */
    public static function proposition(stdClass $ligne): ?array
    {
        foreach (self::PROPOSITION as $lien => $prefixe) {
            if ($ligne->geste === 'rattachement' && str_starts_with((string) $ligne->origine_avant, $prefixe)) {
                return ['id' => (int) substr((string) $ligne->origine_avant, strlen($prefixe)), 'ouverte' => $lien === 'ouverte'];
            }
        }

        return null;
    }
}
