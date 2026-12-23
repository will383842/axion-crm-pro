<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM v2 · Lot 8 · L8-07 — troisième exception au déclencheur « ajout seul » de `business_events` (L8-01).
 *
 * (c) sur une ligne `connexion`, `context.empreinte_ip` peut passer à `null`, et RIEN d'autre ne change dans
 *     la même écriture : c'est la conservation à 12 mois (`rgpd:empreintes-ip-connexions`).
 * Remettre ou changer une empreinte, toucher une autre clé, retirer la clé, DELETE et TRUNCATE restent refusés.
 * Les exceptions (a) et (b) de L8-01 sont reprises à l'identique.
 *
 * Seule la fonction est remplacée : ni verrou sur la table, ni ligne lue, modifiée ou supprimée.
 * up() rejouable ; down() réel : il repose la fonction de L8-01.
 */
return new class extends Migration
{
    private const EXCEPTION_EMPREINTE = <<<'SQL'
        IF NEW.action = 'connexion'
           AND NEW.context = jsonb_set(OLD.context, '{empreinte_ip}', 'null'::jsonb, false)
           AND (to_jsonb(NEW) - 'context') = (to_jsonb(OLD) - 'context') THEN
            RETURN NEW;
        END IF;
    SQL;

    public function up(): void
    {
        $this->poser(self::EXCEPTION_EMPREINTE, 'seuls resource_id, actor_user_id vers NULL et empreinte_ip vers null sont modifiables');
    }

    public function down(): void
    {
        $this->poser('', 'seuls resource_id et actor_user_id vers NULL sont modifiables');
    }

    private function poser(string $exception, string $message): void
    {
        if (! Schema::hasTable('business_events')) {
            return;
        }

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION business_events_ajout_seul() RETURNS trigger AS \$f\$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.id = OLD.id
                       AND NEW.workspace_id = OLD.workspace_id
                       AND NEW.action = OLD.action
                       AND NEW.resource_type IS NOT DISTINCT FROM OLD.resource_type
                       AND NEW.context IS NOT DISTINCT FROM OLD.context
                       AND NEW.created_at = OLD.created_at
                       AND (NEW.actor_user_id IS NOT DISTINCT FROM OLD.actor_user_id
                            OR (OLD.actor_user_id IS NOT NULL AND NEW.actor_user_id IS NULL)) THEN
                        RETURN NEW;
                    END IF;
                    {$exception}
                    RAISE EXCEPTION 'business_events : ajout seul ({$message})';
                END IF;
                RAISE EXCEPTION 'business_events : % refusé (ajout seul)', TG_OP;
            END \$f\$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
        SQL);
    }
};
