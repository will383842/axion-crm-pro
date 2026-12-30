<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lot 8b — une inscription « entreprises » peut ne porter AUCUN contact quand elle est un repli sur l'adresse générale de la fiche
 * (`repli_generique`, déjà figé, à une seule étape, unique par entreprise). Les deux autres populations sont reprises à l'identique de
 * 2026_12_17_120100. ÉLARGISSEMENT seul : aucune ligne lue, réécrite ni effacée. Verrou court (lock_timeout) : échec = on relance.
 * `down()` repose la règle d'avant. S'il existe des inscriptions sans contact, aucune n'est effacée : celles qui attendent sont arrêtées, et la
 * règle ne les admet plus qu'arrêtées ou finies. Une règle qui les refuserait ferait échouer toute écriture sur elles, un refus reçu compris.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->poser("population = 'entreprises' AND (contact_id IS NOT NULL OR repli_generique)");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('LOCK TABLE envoi_inscriptions IN ACCESS EXCLUSIVE MODE'); // aucune inscription ne s'ajoute entre la lecture et la règle
        if (DB::selectOne("SELECT 1 AS x FROM envoi_inscriptions WHERE population = 'entreprises' AND contact_id IS NULL LIMIT 1") === null) {
            $this->poser("population = 'entreprises' AND contact_id IS NOT NULL");

            return;
        }
        DB::update("UPDATE envoi_inscriptions SET statut = 'arretee', motif_arret = 'repli_generique_caduc', arretee_le = now()
                     WHERE population = 'entreprises' AND contact_id IS NULL AND statut = 'active'");
        $this->poser("population = 'entreprises' AND (contact_id IS NOT NULL OR (repli_generique AND statut <> 'active'))");
    }

    /** @param literal-string $entreprises */
    private function poser(string $entreprises): void
    {
        DB::unprepared("
            SET LOCAL lock_timeout = '5s';
            ALTER TABLE envoi_inscriptions DROP CONSTRAINT IF EXISTS envoi_inscriptions_population_coherence;
            ALTER TABLE envoi_inscriptions ADD CONSTRAINT envoi_inscriptions_population_coherence CHECK (
                   ({$entreprises} AND entreprise_id IS NOT NULL AND personne_id IS NULL AND reseau_apporteur_id IS NULL)
                OR (population = 'personnes'   AND personne_id IS NOT NULL AND contact_id IS NULL AND entreprise_id IS NULL AND reseau_apporteur_id IS NULL)
                OR (population = 'reseau'      AND reseau_apporteur_id IS NOT NULL AND contact_id IS NULL AND entreprise_id IS NULL AND personne_id IS NULL)
            ) NOT VALID;
            ALTER TABLE envoi_inscriptions VALIDATE CONSTRAINT envoi_inscriptions_population_coherence;
        ");
    }
};
