<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mémoire durable des requêtes signées (1/2) — table technique des requêtes signées déjà reçues, un canal par ligne.
 *
 * MINIMISATION : le nom du canal, une empreinte SHA-256 et une date d'expiration. Jamais le corps, une adresse ou une donnée de personne.
 *
 * PAS DE RLS, comme `partners_idempotence`, `job_batches` et `sessions` : la table n'a pas de `workspace_id` (la requête est reconnue
 * AVANT que l'espace de travail soit connu). Les gardes d'étanchéité partent des tables qui portent `workspace_id` : aucune inscription.
 *
 * Droits du rôle applicatif : SELECT, INSERT, DELETE (retrait des lignes expirées) ; les autres, donnés par défaut aux tables
 * nouvelles, sont retirés. Purement ADDITIVE et rejouable. `down()` retire la table : le code qui s'en sert répond alors 503.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS canaux_requetes_vues (
                canal     VARCHAR(40) NOT NULL CONSTRAINT canaux_requetes_vues_canal_nomme CHECK (canal <> ''),
                empreinte CHAR(64)    NOT NULL CONSTRAINT canaux_requetes_vues_empreinte_sha256 CHECK (empreinte ~ '^[0-9a-f]{64}$'),
                expire_le TIMESTAMPTZ NOT NULL,
                CONSTRAINT canaux_requetes_vues_canal_empreinte_unique PRIMARY KEY (canal, empreinte)
            );
            CREATE INDEX IF NOT EXISTS canaux_requetes_vues_expire_le_index ON canaux_requetes_vues (expire_le);
            COMMENT ON TABLE canaux_requetes_vues IS 'Requêtes signées déjà reçues (empreintes seulement, aucune donnée personnelle). Rôle applicatif : SELECT, INSERT, DELETE.';
        SQL);

        $nom = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($nom !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$nom]) !== null) {
            $role = '"' . str_replace('"', '""', $nom) . '"';
            DB::statement('REVOKE ALL ON public.canaux_requetes_vues FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, DELETE ON public.canaux_requetes_vues TO ' . $role);
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS canaux_requetes_vues');
    }
};
