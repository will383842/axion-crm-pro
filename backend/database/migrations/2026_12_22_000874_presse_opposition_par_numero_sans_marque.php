<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un numéro opposé ferme ce NUMÉRO, pour tous ceux qui le portent (lecture du registre), jamais leur e-mail : il ne passe plus `opt_out` la fiche
 * presse d'un confrère au même fixe. Les deux déclencheurs de `2026_10_01_000010` gardent le seul refus par ADRESSE (la sienne, ou celle du contact
 * relié) ; la fiche de la personne qui s'oppose est marquée par l'application (`LienJournalisteContact::marquerFichesDe()`).
 *
 * Seules les deux fonctions sont remplacées : ni verrou sur une table, ni ligne lue ou modifiée. Les marques déjà posées restent.
 * up() rejouable ; down() réel : il repose les corps de `2026_10_01_000010`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->poser(false);
    }

    public function down(): void
    {
        $this->poser(true);
    }

    private function poser(bool $parNumero): void
    {
        // [déclaration, sortie sans rien à comparer, numéro de la fiche, numéro du contact relié] pour chaque fonction.
        [$tel, $rien, $fiche, $contact] = $parNumero ? [
            'DECLARE v_tel TEXT := public.presse_telephone_national(NEW.phone);', 'AND v_tel IS NULL',
            'OR (v_tel IS NOT NULL AND public.presse_telephone_national(j.phone) = v_tel)', 'OR (v_tel IS NOT NULL AND public.presse_telephone_national(c.phone) = v_tel)',
        ] : ['', '', '', ''];
        [$ficheEntre, $contactEntre] = $parNumero ? [
            'OR (v_tel IS NOT NULL AND public.presse_telephone_national(o.phone) = v_tel)',
            'OR (public.presse_telephone_national(c.phone) IS NOT NULL AND public.presse_telephone_national(o.phone) = public.presse_telephone_national(c.phone))',
        ] : ['', ''];

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.opt_out_atteint_journalistes()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS \$fn\$
            {$tel}
            BEGIN
                IF COALESCE(NEW.scope, 'business') <> 'business' THEN
                    RETURN NEW;
                END IF;
                IF NEW.email_hash IS NULL AND NEW.email IS NULL {$rien} THEN
                    RETURN NEW;
                END IF;

                UPDATE public.journalists j
                   SET opt_out = true,
                       updated_at = now()
                 WHERE j.opt_out = false
                   AND (
                        (j.email IS NOT NULL AND (
                            encode(digest(lower(trim(j.email::text)), 'sha256'), 'hex') = NEW.email_hash
                            OR j.email = NEW.email))
                     {$fiche}
                     OR (j.contact_id IS NOT NULL AND EXISTS (
                            SELECT 1 FROM public.contacts c
                             WHERE c.id = j.contact_id
                               AND ((c.email IS NOT NULL AND (
                                        encode(digest(lower(trim(c.email::text)), 'sha256'), 'hex') = NEW.email_hash
                                        OR c.email = NEW.email))
                                    {$contact})))
                   );

                RETURN NEW;
            END
            \$fn\$;

            CREATE OR REPLACE FUNCTION public.journalists_opposition_existante()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS \$fn\$
            {$tel}
            BEGIN
                IF NEW.opt_out THEN
                    RETURN NEW;
                END IF;

                IF EXISTS (
                    SELECT 1 FROM public.opt_out o
                     WHERE COALESCE(o.scope, 'business') = 'business'
                       AND (
                            (NEW.email IS NOT NULL AND (
                                o.email_hash = encode(digest(lower(trim(NEW.email::text)), 'sha256'), 'hex')
                                OR o.email = NEW.email))
                         {$ficheEntre}
                       )
                ) OR (NEW.contact_id IS NOT NULL AND EXISTS (
                    SELECT 1 FROM public.contacts c JOIN public.opt_out o ON COALESCE(o.scope, 'business') = 'business'
                     WHERE c.id = NEW.contact_id
                       AND ((c.email IS NOT NULL AND (
                                o.email_hash = encode(digest(lower(trim(c.email::text)), 'sha256'), 'hex')
                                OR o.email = c.email))
                            {$contactEntre})
                )) THEN
                    NEW.opt_out := true;
                END IF;

                RETURN NEW;
            END
            \$fn\$;
        SQL);
    }
};
