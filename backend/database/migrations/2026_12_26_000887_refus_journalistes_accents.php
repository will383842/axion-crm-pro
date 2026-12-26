<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un journaliste qui a refusé n'était pas marqué quand son adresse porte une majuscule accentuée : la base (locale `C`) tient « É » et « é » pour deux
 * lettres, alors que le registre garde l'empreinte de la forme tout en minuscules.
 *
 * `adresse_casses` et `adresse_empreintes` sont les jumelles SQL de `FormesAdresse::casses()` et `empreintesEnBase()` (`JournalisteRefusAccentTest` les compare lettre
 * par lettre). Elles s'AJOUTENT à la comparaison des deux déclencheurs du registre et de la presse : ce qui était marqué l'est toujours. Une adresse sans accent
 * n'y passe pas, et une adresse en « ß » ne vise jamais celle d'une autre personne en « ss », ni l'inverse. Le rapprochement d'une transmission (`reseau_contacts_a_l_adresse`) cherche les mêmes écritures.
 *
 * Puis les fiches déjà concernées sont marquées : une lecture de `journalists`, les seules lignes à marquer verrouillées. Aucune marque levée, aucune empreinte changée,
 * rien d'effacé. Les fonctions sont posées AVANT, dans leur propre transaction : un refus reçu entre les deux est déjà bien comparé.
 *
 * up() rejouable. down() exact : il retire ce qui a été ajouté au corps des trois fonctions, mot pour mot, puis les deux jumelles. Les marques restent. Une fonction
 * changée depuis par une autre migration arrête celle-ci au lieu d'être écrasée.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** `%s` : l'adresse. Seule une lettre hors ASCII a deux écritures pour la base. */
    private const ACCENTUEE = 'octet_length(%1$s::text) <> char_length(%1$s::text)';

    /** @return list<array{string, string, string}> fonction, texte d'avant, texte d'après */
    private static function changements(): array
    {
        $meme = static fn (string $t): string => "OR {$t}.email = NEW.email";
        $ou = static fn (string $t): string => $meme($t) . ' OR (' . sprintf(self::ACCENTUEE, "{$t}.email") . " AND NEW.email_hash = ANY(public.adresse_empreintes({$t}.email::text)))";
        $sortie = "IF NEW.opt_out THEN\n            RETURN NEW;\n        END IF;\n";
        $accentuee = sprintf(self::ACCENTUEE, 'a.adresse');

        return [
            ['opt_out_atteint_journalistes()', $meme('j'), $ou('j')],
            ['opt_out_atteint_journalistes()', $meme('c'), $ou('c')],
            ['journalists_opposition_existante()', $sortie, $sortie . <<<SQL

                        -- Majuscule accentuée : les autres écritures de l'adresse, la sienne ou celle du contact relié.
                        DECLARE
                            v_empreintes TEXT[] := ARRAY(SELECT unnest(public.adresse_empreintes(a.adresse)) FROM (
                                SELECT NEW.email::text AS adresse UNION ALL SELECT c.email::text FROM public.contacts c WHERE c.id = NEW.contact_id) a WHERE {$accentuee});
                        BEGIN
                            IF EXISTS (SELECT 1 FROM public.opt_out o WHERE o.scope = 'business' AND o.email_hash = ANY(v_empreintes)) THEN
                                NEW.opt_out := true;
                                RETURN NEW;
                            END IF;
                        END;

                SQL],
            ['reseau_contacts_a_l_adresse(uuid, text, integer)', 'c.email = p_email::public.citext', 'c.email = ANY(public.adresse_casses(p_email)::public.citext[])'],
        ];
    }

    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '30s'");
            // ICU, et non la locale de la base, qui ne connaît que l'ASCII ; `COLLATE "C"` : ce que fait `strtolower` de PHP.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION public.adresse_casses(adresse text) RETURNS text[]
                LANGUAGE plpgsql IMMUTABLE PARALLEL SAFE STRICT
                SET search_path = pg_catalog
                AS $f$
                DECLARE
                    telle text := btrim(adresse, E' \t\n\r\x0B');
                    minuscule text := lower(telle COLLATE "und-x-icu");
                    casses text[] := ARRAY[minuscule];
                    c text;
                BEGIN
                    FOREACH c IN ARRAY ARRAY[telle, upper(left(minuscule, 1) COLLATE "und-x-icu") || substr(minuscule, 2), upper(minuscule COLLATE "und-x-icu")] LOOP
                        c := lower(c COLLATE "C");
                        -- « ß » devient « SS », et « ss » est l'adresse de quelqu'un d'autre : on ne garde que ce qui redonne la même adresse en minuscules.
                        IF lower(c COLLATE "und-x-icu") = minuscule AND c <> ALL (casses) THEN
                            casses := casses || c;
                        END IF;
                    END LOOP;
                    RETURN casses;
                END
                $f$;

                CREATE OR REPLACE FUNCTION public.adresse_empreintes(adresse text) RETURNS text[]
                LANGUAGE plpgsql IMMUTABLE PARALLEL SAFE STRICT
                SET search_path = pg_catalog
                AS $f$
                DECLARE
                    casses text[] := public.adresse_casses(adresse);
                BEGIN
                    FOR i IN 1 .. cardinality(casses) LOOP
                        casses[i] := encode(sha256(convert_to(casses[i], 'UTF8')), 'hex');
                    END LOOP;
                    RETURN casses;
                END
                $f$;
            SQL);
            foreach (self::changements() as [$fonction, $avant, $apres]) {
                self::remplacer($fonction, $avant, $apres);
            }
        });

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '30s'");
            $accentuee = sprintf(self::ACCENTUEE, 'a.adresse');
            // Les empreintes d'abord, à part : jointes ensuite par égalité, elles ne sont calculées qu'une fois par fiche, quel que soit l'état des statistiques.
            DB::update(<<<SQL
                WITH concernees AS MATERIALIZED (
                    SELECT j.id, unnest(public.adresse_empreintes(a.adresse)) AS empreinte
                      FROM journalists j LEFT JOIN contacts c ON c.id = j.contact_id CROSS JOIN LATERAL (VALUES (j.email::text), (c.email::text)) a(adresse)
                     WHERE NOT j.opt_out AND {$accentuee})
                UPDATE journalists SET opt_out = true, updated_at = now() WHERE NOT opt_out AND id IN (
                    SELECT e.id FROM concernees e JOIN opt_out o ON o.scope = 'business' AND o.email_hash = e.empreinte)
            SQL);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '30s'");
            foreach (self::changements() as [$fonction, $avant, $apres]) {
                self::remplacer($fonction, $apres, $avant);
            }
            DB::statement('DROP FUNCTION IF EXISTS public.adresse_empreintes(text)');
            DB::statement('DROP FUNCTION IF EXISTS public.adresse_casses(text)');
        });
    }

    /** Ne touche pas une fonction déjà dans l'état voulu. */
    private static function remplacer(string $fonction, string $de, string $vers): void
    {
        $corps = (string) DB::selectOne('SELECT pg_get_functiondef(?::regprocedure) AS d', ['public.' . $fonction])->d;
        // Le plus long des deux contient l'autre : c'est lui qui dit dans quel état est la fonction.
        [$long, $court] = strlen($de) > strlen($vers) ? [$de, $vers] : [$vers, $de];
        $pose = substr_count($corps, $long);
        if ($pose + substr_count(str_replace($long, '', $corps), $court) !== 1) {
            throw new RuntimeException("{$fonction} n'a pas le corps attendu : une autre migration l'a changée.");
        }
        if ($pose === ($long === $de ? 1 : 0)) {
            DB::unprepared(str_replace($de, $vers, $corps));
        }
    }
};
