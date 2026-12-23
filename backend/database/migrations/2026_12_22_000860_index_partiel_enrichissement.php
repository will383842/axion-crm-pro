<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V3-20 — index partiels de la sélection des fiches à enrichir (`App\Crm\Sites\PerimetreEnrichissement`). AJOUT D'INDEX SEUL.
 *
 * Sans eux, aucun index ne porte `effectif_range` : chaque paquet relit toute la table `companies` puis trie. Le prédicat est celui de
 * `conditionSql()`, moins ses deux `NOT EXISTS` (interdits dans un index) ; les colonnes sont celles de `ordreSql()`. Le tout est FIGÉ ici :
 * changer le périmètre exige une nouvelle migration (`EnrichissementIndexTest` lit le plan et rougit sinon).
 *
 * TROIS index DISJOINTS (une fiche est dans un seul, taille totale d'un index unique). Un index unique ne sert que les lots 2 à 6 : pour
 * le lot 1 (liste de tranches) et le lot 7 (« aucune tranche connue »), l'ordre de l'index ne suit pas la condition, et chaque paquet
 * relirait tout le lot ou tout l'index.
 *
 * Patron de 2026_12_22_000850 : CONCURRENTLY seulement hors transaction (en test, tout tourne dans la transaction de RefreshDatabase,
 * index simple). Un index laissé INVALIDE par une création interrompue est supprimé (lui seul) puis recréé.
 * `up()` rejouable (IF NOT EXISTS) ; `down()` réel : il ne retire que ces trois index.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const COLONNES = "companies (workspace_id, effectif_range DESC NULLS LAST,
        (CASE region_code WHEN '84' THEN 0 WHEN '11' THEN 1 ELSE 2 END), id)";

    private const PERIMETRE = "deleted_at IS NULL
        AND enriched_at IS NULL
        AND (website IS NULL OR btrim(website) = '')
        AND (email_generic IS NULL OR btrim(email_generic) = '')
        AND insee_non_diffusible_le IS NULL
        AND insee_ferme_le IS NULL
        AND COALESCE(archive_reason, '') NOT IN ('non_diffusible', 'entreprise_radiee')
        AND (metadata -> 'recherche_site') IS NULL";

    private const LOT_1 = "'53', '52', '51', '42', '41', '32', '31', '22', '21', '12', '11'";

    private const LOTS_2_A_6 = "'03', '02', '01', '00', 'NN'";

    private const INDEX = [
        'idx_companies_enrichissement_lot_1' => 'effectif_range IN (' . self::LOT_1 . ')',
        'idx_companies_enrichissement_lots_2_a_6' => 'effectif_range IN (' . self::LOTS_2_A_6 . ')',
        'idx_companies_enrichissement_lot_7' => '(effectif_range IS NULL OR effectif_range NOT IN (' . self::LOT_1 . ', ' . self::LOTS_2_A_6 . '))',
    ];

    public function up(): void
    {
        $concurrement = $this->concurrement();
        foreach (self::INDEX as $nom => $tranches) {
            $invalide = DB::selectOne(
                'SELECT 1 AS e FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relname = ? AND n.nspname = ? AND NOT i.indisvalid',
                [$nom, 'public'],
            );
            if ($invalide !== null) {
                DB::unprepared("DROP INDEX{$concurrement} IF EXISTS public.{$nom}");
            }
            DB::unprepared("CREATE INDEX{$concurrement} IF NOT EXISTS {$nom} ON public." . self::COLONNES . ' WHERE ' . self::PERIMETRE . " AND {$tranches}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEX) as $nom) {
            DB::unprepared("DROP INDEX{$this->concurrement()} IF EXISTS public.{$nom}");
        }
    }

    private function concurrement(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }
};
