<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-10 — le registre d'opposition manuel accepte la portée « telephone » (numéro E.164) : empreinte + valeur chiffrée,
 * valeur en clair NULL (même forme que « adresse »). MIGRATION SEULE : rien ne l'écrit ni ne la lit encore.
 * Élargit deux contraintes ; aucune ligne relue, modifiée ni supprimée ; l'ajout seul (déclencheurs, droits, RLS) est intact.
 * `down()` inerte (le retour arrière rejetterait des oppositions téléphone déjà inscrites).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE envoi_oppositions_registre DROP CONSTRAINT IF EXISTS envoi_oppositions_registre_portee_check');
        DB::statement("ALTER TABLE envoi_oppositions_registre ADD CONSTRAINT envoi_oppositions_registre_portee_check CHECK (portee IN ('adresse', 'organisation', 'domaine', 'telephone'))");
        DB::statement('ALTER TABLE envoi_oppositions_registre DROP CONSTRAINT IF EXISTS envoi_oppositions_registre_forme_valeur');
        DB::statement(<<<'SQL'
            ALTER TABLE envoi_oppositions_registre ADD CONSTRAINT envoi_oppositions_registre_forme_valeur CHECK (
                (portee IN ('adresse', 'telephone') AND valeur IS NULL AND valeur_chiffree IS NOT NULL)
                OR (portee IN ('organisation', 'domaine') AND valeur IS NOT NULL AND valeur <> '' AND valeur_chiffree IS NULL)
            )
            SQL);
    }

    /** Retour arrière INERTE : les oppositions inscrites sont conservées. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
