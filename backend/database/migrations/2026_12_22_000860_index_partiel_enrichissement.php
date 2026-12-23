<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V3-20 — index partiels de la sélection des fiches à enrichir (`App\Crm\Sites\PerimetreEnrichissement`). AJOUT D'INDEX SEUL.
 *
 * Sans eux, aucun index ne porte `effectif_range` en clé : chaque paquet relit toute la table `companies` puis trie. Le prédicat est celui de
 * `conditionSql()`, moins ses deux `NOT EXISTS` (interdits dans un index) ; les colonnes sont celles de `ordreSql()`. Le tout est FIGÉ ici :
 * changer le périmètre exige une nouvelle migration (`EnrichissementIndexTest` lit le plan et rougit sinon).
 *
 * TROIS index DISJOINTS (une fiche est dans un seul, taille totale d'un index unique). Un index unique ne sert que les lots 2 à 6 : pour
 * le lot 1 (liste de tranches) et le lot 7 (« aucune tranche connue »), l'ordre de l'index ne suit pas la condition, et chaque paquet
 * relirait tout le lot ou tout l'index.
 *
 * Patron de 2026_12_22_000850 : CONCURRENTLY seulement hors transaction (en test, tout tourne dans la transaction de RefreshDatabase,
 * index simple). Un index laissé INVALIDE par une création interrompue est supprimé (lui seul) puis recréé ; un index encore invalide après la pose fait échouer la migration.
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
        // Une transaction longue déjà ouverte ferait attendre la pose sans fin (patron de 2026_12_22_000810).
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (self::INDEX as $nom => $tranches) {
                if ($this->valide($nom) === false) {
                    DB::unprepared("DROP INDEX{$concurrement} IF EXISTS public.{$nom}");
                }
                DB::unprepared("CREATE INDEX{$concurrement} IF NOT EXISTS {$nom} ON public." . self::COLONNES . ' WHERE ' . self::PERIMETRE . " AND {$tranches}");
                // Connexion coupée pendant la pose : Laravel rejoue l'instruction, IF NOT EXISTS trouve l'index invalide et passe.
                if ($this->valide($nom) !== true) {
                    throw new RuntimeException($nom . ' est INVALIDE : relancer la migration.');
                }
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEX) as $nom) {
            DB::unprepared("DROP INDEX{$this->concurrement()} IF EXISTS public.{$nom}");
        }
    }

    /** null : l'index n'existe pas. */
    private function valide(string $nom): ?bool
    {
        $i = DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', ['public.' . $nom]);

        return $i === null ? null : (bool) $i->ok;
    }

    private function concurrement(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }
};
