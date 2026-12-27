<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Envoi — liste fermée des serveurs de réception élargie (`HotesImapBoites::ADMIS_EN_BASE`). Seul le CHECK de la colonne
 * `envoi_boites_acces_imap.hote` change : les quatre hôtes d'origine restent admis (lignes en ajout seul), aucune donnée,
 * règle d'accès, droit ni déclencheur touché. Le nom du CHECK est lu dans `pg_constraint`. Verrou court : en cas d'attente,
 * la migration échoue et se rejoue. `up()` rejouable ; `down()` inerte (des lignes peuvent déjà porter un nouvel hôte).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::unprepared(<<<'SQL'
                DO $$
                DECLARE
                    v_nom text;
                BEGIN
                    FOR v_nom IN
                        SELECT c.conname FROM pg_constraint c
                          JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attname = 'hote'
                         WHERE c.conrelid = 'public.envoi_boites_acces_imap'::regclass AND c.contype = 'c' AND c.conkey = ARRAY[a.attnum]
                    LOOP
                        EXECUTE format('ALTER TABLE public.envoi_boites_acces_imap DROP CONSTRAINT %I', v_nom);
                    END LOOP;
                    ALTER TABLE public.envoi_boites_acces_imap ADD CONSTRAINT envoi_boites_acces_imap_hote_liste CHECK (hote IS NULL OR hote IN (
                        'imap.gmail.com', 'imap.mail.yahoo.com', 'imap.orange.fr', 'outlook.office365.com', 'imap.mail.ovh.net', 'ssl0.ovh.net',
                        'imap.zoho.com', 'imappro.zoho.com', 'imap.zoho.eu', 'imappro.zoho.eu', 'mail.infomaniak.com'));
                END
                $$;
            SQL);
        });
    }

    public function down(): void
    {
        // Inerte : revenir à l'ancienne liste échouerait sur une ligne portant un nouvel hôte, et rien ne s'efface.
    }
};
