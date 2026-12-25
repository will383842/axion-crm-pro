<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un numéro opposé ferme ce NUMÉRO, pour tous ceux qui le portent (lecture du registre), jamais leur e-mail : il ne passe plus `opt_out` la fiche
 * presse d'un confrère au même fixe. Les deux déclencheurs de `2026_10_01_000010` gardent le seul refus par ADRESSE (la sienne, ou celle du contact
 * relié) ; la fiche de la personne qui s'oppose est marquée par l'application (`LienJournalisteContact::marquerFichesDe()`).
 *
 * Sa fiche qui arrive ou change APRÈS le refus est marquée par `journalists_opposition_existante` : numéro opposé, et une fiche presse opposée, un
 * contact marqué ou une ligne `personnes` opposée y porte le MÊME nom entier (deux mots entiers au moins, sans accent, dans un ordre ou l'autre : la règle de
 * `PersonneDuRefus::sonNomEntier()`, figée ici). Au doute (autre nom, initiale, un seul mot, sans nom), personne n'est marqué. Le déclencheur suit
 * donc aussi le nom : une initiale complétée après coup dit enfin qui c'est.
 *
 * Deux fonctions et la liste des colonnes d'un déclencheur : aucune ligne lue ni modifiée, un verrou bref sur `journalists`. Les marques déjà posées
 * restent. up() rejouable ; down() réel : il repose les corps et le déclencheur de `2026_10_01_000010`.
 */
return new class extends Migration
{
    /** `%s` : la ligne. L'expression de `PersonneDuRefus::nomSql()`, figée. */
    private const NOM = "btrim(normalize_name(regexp_replace(concat_ws(' ', %1\$s.first_name, %1\$s.last_name), '[-_.''’‐‑–]+', ' ', 'g')))";

    /** Ce qui peut séparer les chiffres d'un même numéro. */
    private const ENTRE = "[[:space:]\u{00A0}\u{202F}.()-]*";

    /** Un numéro français ou d'outre-mer dans un champ libre. Lus de gauche à droite, sans recouvrement : la fin de l'un n'est jamais collée au suivant. */
    private const NUMERO = '((?:(?:[+]|00)' . self::ENTRE . '(?:33|262|590|594|596|508)' . self::ENTRE . '(?:0' . self::ENTRE . ')?|33' . self::ENTRE . '(?:0' . self::ENTRE . ')?|0' . self::ENTRE . ')[1-9](?:' . self::ENTRE . '[0-9]){8})';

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
        [$declarer, $identite, $nom] = $parNumero ? [$tel, '', ''] : [...$this->memePersonne(), ', first_name, last_name'];

        DB::statement("SET LOCAL lock_timeout = '30s'");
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
            {$declarer}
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
                END IF;{$identite}

                RETURN NEW;
            END
            \$fn\$;

            CREATE OR REPLACE TRIGGER journalists_opposition_existante
                BEFORE INSERT OR UPDATE OF email, phone, contact_id{$nom} ON public.journalists
                FOR EACH ROW EXECUTE FUNCTION public.journalists_opposition_existante();
        SQL);
    }

    /**
     * Les déclarations, puis le bloc qui marque la fiche de la personne déjà opposée à ce numéro. Un numéro est celui de la fiche, ou celui du contact
     * relié s'il porte le même nom.
     *
     * Le champ de qui a refusé peut contenir plusieurs numéros, un poste, une fin abrégée (« … 70 / 71 »), un numéro étranger ou sans son zéro de tête : le numéro y est cherché, entier.
     *
     * @return array{string, string}
     */
    private function memePersonne(): array
    {
        [$nouvelle, $fiche, $contact, $personne] = array_map(static fn (string $t): string => sprintf(self::NOM, $t), ['NEW', 'j', 'c', 'p']);
        // La même suite de mots, où que soit la coupure entre nom et prénom.
        $meme = static fn (string $nom): string => "(length({$nom}) = length(v_nom) AND strpos(' ' || v_nom || ' ' || v_nom || ' ', ' ' || {$nom} || ' ') > 0)";

        [$entre, $numero, $suite] = [self::ENTRE, self::NUMERO, '[[:space:]]*[/;,|&-][[:space:]]*'];
        $seul = '(?<![0-9])(?<![0-9][[:space:].()-])'; // aucun chiffre juste avant : ce n'est pas la suite d'un autre numéro
        $porte = static fn (string $t): string => "(public.presse_telephone_national({$t}.phone) = ANY(v_tels) OR {$t}.phone ~ ANY(v_motifs)
                                    OR EXISTS (SELECT 1 FROM regexp_matches({$t}.phone, '{$numero}', 'g') AS m WHERE right(regexp_replace(m[1], '[^0-9]', '', 'g'), 9) = ANY(v_fins)))";

        return [
            "DECLARE\n        v_nom TEXT := {$nouvelle};\n        v_tels TEXT[];\n        v_fins TEXT[]; -- les neuf derniers chiffres\n        v_motifs TEXT[];",
            <<<SQL


                    IF NOT NEW.opt_out AND (SELECT count(*) FROM regexp_split_to_table(v_nom, ' ') AS m WHERE length(m) > 1) > 1 THEN
                        v_tels := ARRAY(
                            SELECT n.tel FROM (
                                SELECT public.presse_telephone_national(NEW.phone) AS tel
                                UNION SELECT public.presse_telephone_national(c.phone) FROM public.contacts c WHERE c.id = NEW.contact_id AND {$meme($contact)}
                            ) n
                             WHERE n.tel IS NOT NULL AND EXISTS (SELECT 1 FROM public.opt_out o WHERE COALESCE(o.scope, 'business') = 'business' AND public.presse_telephone_national(o.phone) = n.tel));
                        v_fins := ARRAY(SELECT right(t, 9) FROM unnest(v_tels) AS t WHERE t ~ '^(0|(00)?(262|590|594|596|508)0?)[1-9][0-9]{8}$');
                        v_motifs := ARRAY(SELECT '(?:0|33){$entre}' || regexp_replace(left(f, 7), '(.)', '\\1{$entre}', 'g')
                            || '[0-9][0-9](?:{$suite}[0-9]{2})*{$suite}' || right(f, 2) || '(?![[:space:].]*[0-9])' FROM unnest(v_fins) AS f
                            -- sans le zéro de tête
                            UNION ALL SELECT '{$seul}' || regexp_replace(left(f, 8), '(.)', '\\1{$entre}', 'g') || right(f, 1) || '(?![0-9])' FROM unnest(v_fins) AS f
                            -- étranger, accompagné d'autre chose ; « (0) » admis
                            UNION ALL SELECT '(?:[+]|{$seul}00){$entre}' || regexp_replace(left(e, -1), '(.)', '\\1{$entre}(?:[(]0[)]{$entre})?', 'g') || right(e, 1) || '(?![0-9])'
                              FROM (SELECT regexp_replace(t, '^00', '') AS e FROM unnest(v_tels) AS t) AS x WHERE e ~ '^[1-9][0-9]{7,14}$');

                        IF v_tels <> '{}' AND (EXISTS (
                            SELECT 1 FROM public.journalists j LEFT JOIN public.contacts c ON c.id = j.contact_id AND {$meme($contact)}
                             WHERE j.opt_out AND j.id <> NEW.id
                               AND ({$porte('j')} OR {$porte('c')})
                               AND {$meme($fiche)}
                        ) OR EXISTS (
                            SELECT 1 FROM public.contacts c
                             WHERE COALESCE(c.metadata ->> 'telephone_ecarte_le', c.metadata ->> 'opposition_presse_le') IS NOT NULL
                               AND {$porte('c')} AND {$meme($contact)}
                        ) OR EXISTS (
                            SELECT 1 FROM public.personnes p WHERE p.opposition_at IS NOT NULL AND {$porte('p')} AND {$meme($personne)}
                        )) THEN
                            NEW.opt_out := true;
                        END IF;
                    END IF;
            SQL,
        ];
    }
};
