<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * V2-52m — nouveau type de média « podcast » : la contrainte `media_media_type_check`
 * est élargie (ajout d'une valeur autorisée). AUCUNE donnée n'est touchée.
 * Pose NOT VALID puis VALIDATE (comme 2026_07_14_000001) : un échec de validation est journalisé.
 *
 * down() : repose l'ancienne liste en NOT VALID (les lignes « podcast » déjà créées
 * restent, rien n'est effacé ni réécrit).
 */
return new class extends Migration
{
    private const ANCIENS = [
        'presse_quotidien', 'presse_hebdo', 'presse_mensuel',
        'presse_journal', 'presse_revue', 'presse_autre',
        'radio', 'tv', 'tv_emission', 'agence_presse',
        'portail_web', 'blog', 'production_audiovisuelle',
    ];

    public function up(): void
    {
        $this->poser([...self::ANCIENS, 'podcast']);
        // VALIDATE dans une transaction imbriquée (savepoint) : un échec est journalisé, la migration continue.
        try {
            DB::transaction(fn () => DB::statement('ALTER TABLE media VALIDATE CONSTRAINT media_media_type_check'));
        } catch (Throwable $e) {
            Log::warning('media_media_type_check reste NOT VALID (valeur hors taxonomie détectée).', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        $this->poser(self::ANCIENS);
    }

    /** @param list<string> $types */
    private function poser(array $types): void
    {
        $liste = "'" . implode("', '", $types) . "'";
        DB::statement('ALTER TABLE media DROP CONSTRAINT IF EXISTS media_media_type_check');
        DB::statement("ALTER TABLE media ADD CONSTRAINT media_media_type_check CHECK (media_type IN ({$liste})) NOT VALID");
    }
};
