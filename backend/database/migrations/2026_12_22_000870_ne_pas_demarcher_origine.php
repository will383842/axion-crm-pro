<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `entreprises_ne_pas_demarcher.origine` : « stop » (STOP reçu par le CRM, étendu à l'entreprise) ou « site » (liste reçue du site).
 * La dernière ligne d'un (SIREN, SIRET) fait désormais foi PAR ORIGINE : une levée du site ne lève jamais un STOP.
 * ADDITIF SEULEMENT, aucune ligne modifiée. `down()` inerte.
 *
 * - LIGNES EXISTANTES : « stop ». Rien ne dit d'où elles viennent, et la production n'est pas vérifiable d'ici. « stop » est la valeur la
 *   plus protectrice : aucune levée du site ne l'annule. Prix accepté : une exclusion venue du site avant cette migration ne pourra plus
 *   être levée par lui. Une entreprise déjà levée avant la migration reste levée : sa dernière ligne ne change pas.
 * - VALEUR PAR DÉFAUT « stop », pour la même raison : une écriture qui oublierait l'origine protège.
 * - VERROUS : hors transaction, pour que chaque verrou tombe avec son instruction. Une valeur par défaut constante ne réécrit pas la
 *   table (PostgreSQL 11 et plus) ; la contrainte est posée NOT VALID, puis validée sans bloquer ni lecture ni écriture.
 *   `lock_timeout` borne l'attente. Interrompue, la migration se relance : chaque étape est rejouable.
 * - Fonction `ne_pas_demarcher_exclues` : même signature, mêmes droits (CREATE OR REPLACE les garde). Aucun index ajouté : celui de
 *   (siren, recu_le) suffit, mais il ne servait pas (colonne CHAR comparée à du TEXT) ; `bpchar` le rend utilisable, sans rien tronquer.
 * - Fonction `ne_pas_demarcher_stop_en_vigueur` : la RLS cache les autres espaces au STOP qui s'écrit, et la première fonction ne dit pas
 *   de quelle origine vient l'exclusion. Elle ne rend qu'un oui ou un non.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("SET lock_timeout = '5s'");
        try {
            DB::statement("ALTER TABLE public.entreprises_ne_pas_demarcher
                ADD COLUMN IF NOT EXISTS origine TEXT NOT NULL DEFAULT 'stop',
                DROP CONSTRAINT IF EXISTS entreprises_ne_pas_demarcher_origine_check,
                ADD CONSTRAINT entreprises_ne_pas_demarcher_origine_check CHECK (origine IN ('stop', 'site')) NOT VALID");
            DB::statement('ALTER TABLE public.entreprises_ne_pas_demarcher VALIDATE CONSTRAINT entreprises_ne_pas_demarcher_origine_check');
        } finally {
            DB::statement('RESET lock_timeout');
        }
        DB::statement("COMMENT ON COLUMN public.entreprises_ne_pas_demarcher.origine IS 'stop : STOP reçu par le CRM, ou ligne d''avant cette colonne ; site : liste reçue du site. La dernière ligne fait foi par origine.'");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ne_pas_demarcher_exclues(sirens text[], jour date)
            RETURNS SETOF text
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = public
            AS $$
                SELECT DISTINCT d.siren::text FROM (
                    SELECT DISTINCT ON (n.siren, COALESCE(n.siret, ''), n.origine) n.siren, n.fin_le
                      FROM public.entreprises_ne_pas_demarcher n
                     WHERE n.siren = ANY(sirens::bpchar[])
                     ORDER BY n.siren, COALESCE(n.siret, ''), n.origine, n.recu_le DESC, n.id DESC
                ) d WHERE d.fin_le IS NULL OR d.fin_le >= jour
            $$
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION ne_pas_demarcher_stop_en_vigueur(un_siren text)
            RETURNS boolean
            LANGUAGE sql STABLE SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS $$
                SELECT COALESCE((
                    SELECT n.fin_le IS NULL
                      FROM public.entreprises_ne_pas_demarcher n
                     WHERE n.siren = un_siren::bpchar AND n.siret IS NULL AND n.origine = 'stop'
                     ORDER BY n.recu_le DESC, n.id DESC LIMIT 1
                ), false)
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION ne_pas_demarcher_stop_en_vigueur(text) FROM PUBLIC');

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            DB::statement('GRANT EXECUTE ON FUNCTION public.ne_pas_demarcher_stop_en_vigueur(text) TO "' . str_replace('"', '""', $roleApplicatif) . '"');
        }
    }

    /** Retour arrière INERTE : retirer l'origine rendrait au site le pouvoir d'annuler un STOP, et l'effacerait pour toujours. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
