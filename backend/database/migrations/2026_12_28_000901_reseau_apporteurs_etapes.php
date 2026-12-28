<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Apporteurs par étape (ADR du 28/12/2026) — AJOUT SEUL sur `reseau_apporteurs` :
 * - `etape`, `etape_le` ; `prenom`, `nom` (à part : une réponse « non » du responsable du projet les laisse simplement vides) ;
 * - `empreintes` : sha256 d'adresses, au format de `opt_out.email_hash`, jamais une adresse (la base le vérifie) ;
 * - `references_precedentes` : les références remplacées, pour qu'un message en retard retrouve la même personne ;
 * - `efface_le` : le nom a été vidé à la demande de la personne, un message suivant ne le remet pas ;
 * - `a_verifier_le` : adresse partagée par des fiches qu'un effacement ne sait pas départager ; le nom ne bouge plus tant qu'un humain n'a pas tranché ;
 * - `type` peut être vide tant que le statut est `en_attente`.
 *
 * Colonnes sans réécriture de la table (valeurs par défaut constantes), contraintes NOT VALID puis VALIDATE, verrou borné à 5 s. Droits (par table),
 * sécurité par lignes et refus de DELETE/TRUNCATE inchangés. `up()` rejouable, `down()` inerte : retirer une colonne effacerait des données.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const CONTRAINTES = [
        'reseau_apporteurs_etape_coherente' => "etape IS NULL
            OR (etape IN ('prospect','rendez_vous','contrat_envoye','contrat_signe') AND statut = 'en_attente')
            OR (etape IN ('actif','suspendu','termine') AND statut = etape)
            OR (etape = 'sans_suite' AND statut IN ('en_attente','termine'))",
        'reseau_apporteurs_etape_datee' => 'etape_le IS NULL OR etape IS NOT NULL',
        'reseau_apporteurs_type_sous_contrat' => "type IS NOT NULL OR statut = 'en_attente'",
        'reseau_apporteurs_empreintes_format' => "array_to_string(empreintes, ',', '?') ~ '^([0-9a-f]{64}(,[0-9a-f]{64})*)?$'",
        'reseau_apporteurs_nom_efface' => 'efface_le IS NULL OR (prenom IS NULL AND nom IS NULL)',
        // Sans empreinte, un effacement ne retrouverait pas la personne.
        'reseau_apporteurs_nom_avec_empreinte' => '(prenom IS NULL AND nom IS NULL) OR cardinality(empreintes) > 0',
    ];

    public function up(): void
    {
        $transaction = DB::transactionLevel() > 0;
        DB::statement(($transaction ? 'SET LOCAL' : 'SET') . " lock_timeout = '5s'");
        try {
            DB::statement(<<<'SQL'
                ALTER TABLE reseau_apporteurs
                    ADD COLUMN IF NOT EXISTS etape                  TEXT        NULL,
                    ADD COLUMN IF NOT EXISTS etape_le               DATE        NULL,
                    ADD COLUMN IF NOT EXISTS empreintes             TEXT[]      NOT NULL DEFAULT '{}',
                    ADD COLUMN IF NOT EXISTS references_precedentes TEXT[]      NOT NULL DEFAULT '{}',
                    ADD COLUMN IF NOT EXISTS efface_le              TIMESTAMPTZ NULL,
                    ADD COLUMN IF NOT EXISTS a_verifier_le          TIMESTAMPTZ NULL,
                    ALTER COLUMN type DROP NOT NULL
                SQL);
            DB::statement('ALTER TABLE reseau_apporteurs ADD COLUMN IF NOT EXISTS prenom TEXT NULL, ADD COLUMN IF NOT EXISTS nom TEXT NULL');

            foreach (self::CONTRAINTES as $nom => $regle) {
                if (DB::selectOne("SELECT 1 AS e FROM pg_constraint WHERE conname = ? AND conrelid = 'public.reseau_apporteurs'::regclass", [$nom]) === null) {
                    DB::statement("ALTER TABLE reseau_apporteurs ADD CONSTRAINT {$nom} CHECK ({$regle}) NOT VALID");
                }
                DB::statement("ALTER TABLE reseau_apporteurs VALIDATE CONSTRAINT {$nom}");
            }
            DB::statement("COMMENT ON COLUMN reseau_apporteurs.empreintes IS 'sha256 d''adresses, comme opt_out.email_hash. S''ajoutent, ne se retirent jamais : elles bloquent tout envoi, même après un effacement.'");
        } finally {
            if (! $transaction) {
                DB::statement('RESET lock_timeout');
            }
        }
    }

    /** Retour arrière INERTE : aucune donnée effacée. */
    public function down(): void {}
};
