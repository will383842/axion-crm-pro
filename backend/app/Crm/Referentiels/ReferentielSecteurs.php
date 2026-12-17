<?php

namespace App\Crm\Referentiels;

use App\Crm\Taxonomy;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * V2-05b — la liste des secteurs, lue dans la table `referentiel_secteurs` (modifiable depuis
 * Réglages > Secteurs) au lieu de la constante `Taxonomy::SECTEURS`.
 *
 * Repli : table absente, illisible ou vide => la constante, jamais une liste vide (le classement
 * ne doit pas s'arrêter parce que le référentiel est en panne). Mémoire par processus : les
 * écritures de l'écran appellent `reinitialiser()`.
 */
final class ReferentielSecteurs
{
    /** @var array<string, array{libelle: string, actif: bool}>|null */
    private static ?array $lignes = null;

    /**
     * `$seulementActifs` ne sert qu'aux filtres et aux nouvelles saisies. Tout ce qui lit un secteur DÉJÀ
     * porté par une fiche (conservation, libellé) prend tous les codes, actifs ou non : désactiver un secteur
     * n'efface jamais le secteur d'une fiche.
     *
     * @return array<string, string> code => libellé, dans l'ordre ; `$seulementActifs` écarte les désactivés
     */
    public static function liste(bool $seulementActifs = false): array
    {
        $liste = [];
        foreach (self::lignes() as $code => $ligne) {
            if (! $seulementActifs || $ligne['actif']) {
                $liste[$code] = $ligne['libelle'];
            }
        }

        return $liste;
    }

    public static function reinitialiser(): void
    {
        self::$lignes = null;
    }

    /** @return array<string, array{libelle: string, actif: bool}> */
    private static function lignes(): array
    {
        if (self::$lignes !== null) {
            return self::$lignes;
        }
        $lignes = [];
        try {
            // Table absente : on ne la lit pas (une lecture ratée casserait la transaction ouverte, 25P02).
            if (DB::selectOne("SELECT to_regclass('referentiel_secteurs') AS t")?->t !== null) {
                // Point de sauvegarde si une transaction est ouverte : un échec n'abîme pas l'appelant.
                $lues = DB::transaction(fn () => DB::table('referentiel_secteurs')->orderBy('ordre')->get(['code', 'libelle', 'actif']));
                foreach ($lues as $r) {
                    $lignes[(string) $r->code] = ['libelle' => (string) $r->libelle, 'actif' => (bool) $r->actif];
                }
            }
        } catch (Throwable) {
            $lignes = [];
        }
        if ($lignes === []) {
            // Sans mémoriser : dès que la table revient, on la relit.
            return array_map(fn (string $l) => ['libelle' => $l, 'actif' => true], Taxonomy::SECTEURS);
        }

        return self::$lignes = $lignes;
    }
}
