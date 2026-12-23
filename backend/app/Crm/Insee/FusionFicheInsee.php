<?php

namespace App\Crm\Insee;

use App\Crm\FichesProtegees;
use App\Crm\Referentiels\Classement;
use App\Models\Company;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * CE QU'UNE DONNÉE INSEE A LE DROIT D'ÉCRIRE SUR UNE FICHE DÉJÀ CONNUE.
 *
 *  - jamais une valeur remplacée par du vide ;
 *  - jamais une valeur dont l'origine n'est pas remplaçable (`field_origins` :
 *    retouche `manual`, `declared`, `console`…), même règle que
 *    `MiseAJourMensuelle::ORIGINES_REMPLACABLES` ;
 *  - jamais une fiche protégée (`FichesProtegees`) : l'appelant l'écarte avec
 *    `sirensProteges()` ;
 *  - `metadata` fusionné clé par clé : les clés INSEE sont rafraîchies, celles
 *    des autres traitements (FINESS, groupement, mise à l'écart…) restent ;
 *  - la provenance (`discovery_source`) d'une fiche connue reste la sienne.
 *
 * Deux formes de la même règle : SQL pour l'écriture en lot de
 * `prospection:collect`, PHP pour les écritures fiche par fiche.
 */
final class FusionFicheInsee
{
    /** L'adresse forme un tout : on ne mélange pas la rue de l'une et la ville de l'autre. */
    private const ADRESSE = ['address', 'postcode', 'city', 'city_name', 'insee', 'department_code', 'region_code'];

    /**
     * Les colonnes de l'`upsert` et leur règle (une seule requête par lot).
     *
     * @return array<string, Expression>
     */
    public static function colonnesUpsert(): array
    {
        $colonnes = [];
        foreach (['denomination', 'naf', 'legal_form', 'effectif_range', 'siret', 'enseigne'] as $c) {
            $colonnes[$c] = self::choisir($c, self::remplacable($c) . ' AND ' . self::rempli("excluded.{$c}"));
        }

        // Le classement suit le code NAF : sans nouveau code, il ne bouge pas.
        $naf = self::remplacable('naf') . ' AND ' . self::rempli('excluded.naf');
        $colonnes['naf_nomenclature'] = self::choisir('naf_nomenclature', $naf);
        $colonnes['naf_rev2'] = self::choisir(
            'naf_rev2',
            $naf . ' AND (' . self::rempli('excluded.naf_rev2') . ' OR companies.naf IS DISTINCT FROM excluded.naf)',
        );
        // Même règle que `Classement::secteurRetenu()` : un code muet
        // (`non_classe`) ne remplace pas un secteur valide déjà posé.
        $colonnes['sector_main'] = self::choisir(
            'sector_main',
            self::vide('companies.sector_main') . ' OR (' . $naf . ' AND ' . self::remplacable('sector_main')
            . " AND NOT (excluded.sector_main = 'non_classe' AND companies.sector_main IN (" . Classement::secteursConservables() . ')))',
        );
        // Sans tranche ni catégorie, la taille calculée n'est qu'un défaut (`tpe`).
        $colonnes['size_category'] = self::choisir(
            'size_category',
            self::vide('companies.size_category') . ' OR (' . self::remplacable('size_category')
            . ' AND (' . self::rempli('excluded.effectif_range') . " OR jsonb_exists(excluded.metadata, 'categorie_entreprise')))",
        );

        // Adresse INSEE complète, ou fiche sans rue : elle s'applique. Sinon
        // (rue absente chez l'INSEE, ou adresse corrigée) : trous seulement.
        $adresseLibre = implode(' AND ', array_map(self::remplacable(...), ['address', 'postcode', 'city', 'city_name']));
        $complete = implode(' AND ', array_map(static fn (string $c): string => self::rempli("excluded.{$c}"), ['address', 'postcode', 'city']));
        $applique = "({$adresseLibre}) AND (({$complete}) OR " . self::vide('companies.address') . ')';
        foreach (self::ADRESSE as $c) {
            $colonnes[$c] = self::choisir(
                $c,
                self::remplacable($c) . ' AND ' . self::rempli("excluded.{$c}") . " AND (({$applique}) OR " . self::vide("companies.{$c}") . ')',
            );
        }

        $colonnes['discovery_source'] = self::choisir('discovery_source', self::vide('companies.discovery_source'));
        $colonnes['metadata'] = DB::raw(
            "CASE WHEN jsonb_typeof(companies.metadata) = 'object' THEN companies.metadata ELSE '{}'::jsonb END"
            . " || CASE WHEN jsonb_typeof(excluded.metadata) = 'object' THEN excluded.metadata ELSE '{}'::jsonb END",
        );
        $colonnes['updated_at'] = DB::raw('excluded.updated_at');

        return $colonnes;
    }

    /**
     * Parmi ces SIREN, ceux dont la fiche est protégée (une lecture indexée).
     *
     * @param  list<string>  $sirens
     * @return array<string, true>
     */
    public static function sirensProteges(string $workspaceId, array $sirens): array
    {
        if ($sirens === []) {
            return [];
        }
        $proteges = [];
        $lignes = DB::table('companies')
            ->where('companies.workspace_id', $workspaceId)
            ->whereIn('companies.siren', $sirens)
            ->whereRaw('NOT ' . FichesProtegees::conditionSql('companies.id', null, 'companies.workspace_id'))
            ->pluck('companies.siren');
        foreach ($lignes as $siren) {
            $proteges[trim((string) $siren)] = true;
        }

        return $proteges;
    }

    /**
     * La même règle, fiche par fiche : les seules valeurs à écrire.
     *
     * @param  array<string, ?string>  $valeurs  colonne → valeur INSEE
     * @return array<string, string>
     */
    public static function aEcrire(Company $fiche, array $valeurs): array
    {
        $origines = json_decode((string) ($fiche->getAttributes()['field_origins'] ?? '{}'), true);
        $origines = is_array($origines) ? $origines : [];

        $retenues = [];
        foreach ($valeurs as $colonne => $valeur) {
            if ($valeur !== null && trim($valeur) !== ''
                && in_array($origines[$colonne] ?? MiseAJourMensuelle::ORIGINE, MiseAJourMensuelle::ORIGINES_REMPLACABLES, true)) {
                $retenues[$colonne] = $valeur;
            }
        }

        return $retenues;
    }

    private static function choisir(string $colonne, string $condition): Expression
    {
        return DB::raw("CASE WHEN {$condition} THEN excluded.{$colonne} ELSE companies.{$colonne} END");
    }

    private static function rempli(string $colonne): string
    {
        return "btrim(COALESCE({$colonne}::text, '')) <> ''";
    }

    private static function vide(string $colonne): string
    {
        return "btrim(COALESCE({$colonne}::text, '')) = ''";
    }

    private static function remplacable(string $colonne): string
    {
        $origines = "'" . implode("', '", MiseAJourMensuelle::ORIGINES_REMPLACABLES) . "'";

        return "COALESCE(companies.field_origins->>'{$colonne}', '" . MiseAJourMensuelle::ORIGINE . "') IN ({$origines})";
    }
}
