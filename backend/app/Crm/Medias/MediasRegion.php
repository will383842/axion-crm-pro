<?php

namespace App\Crm\Medias;

use App\Crm\Presse\MediaIncertain;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Taxonomy;

/**
 * MÉDIAS PAR RÉGION (V3-19, partie gratuite) : périmètre et règles de
 * `crm:medias:enrichir-region`, sans réseau ni base.
 *
 * ── LE PÉRIMÈTRE ─────────────────────────────────────────────────────────
 *
 * Médias éditoriaux vivants de l'espace et de la région (à défaut de région,
 * celle du département), SANS site et SANS e-mail, jamais passés. Hors :
 * productions audiovisuelles et émissions ; « médias » déduits du seul code
 * NAF 63.12 ou 58.19 (`MediaIncertain`) ; fiche fermée, non diffusible ou
 * supprimée. Un média qui a déjà un site relève de `media:enrich`, un média
 * dont la fiche en a un, de `media:sync-from-companies`.
 *
 * ── LES TRACES ───────────────────────────────────────────────────────────
 *
 *   - `media.socials.enrichissement_region` = {resultat, region, preuve?, le,
 *     v} : le média n'est plus repris ;
 *   - `media.socials.contacts_scraped_at`, posé avec le site : `media:enrich`
 *     (planifiée, sans règle d'opposition) ne repasse pas derrière ;
 *   - `business_events` (ajout seul) : le lot, les champs écrits et l'état
 *     d'avant, pour `--annuler`. Adresse et numéro n'y sont qu'en empreinte.
 *     C'est aussi là qu'est noté un média « à reprendre » (panne) : la ligne
 *     `media` n'est pas touchée (`repriseSql`).
 */
final class MediasRegion
{
    /** Clé du marqueur dans `media.socials`. */
    public const CLE = 'enrichissement_region';

    public const VERSION = 1;

    public const TRAITEMENT = 'medias:enrichir-region';

    public const EVENEMENT = 'media.region.enrichi';

    public const EVENEMENT_SANS_SITE = 'media.region.sans_site';

    /** Rien n'a été conclu (panne, média ou fiche changés, erreur) : pas de marqueur, repris au prochain passage. */
    public const EVENEMENT_A_REPRENDRE = 'media.region.a_reprendre';

    /** Raison d'un `EVENEMENT_SANS_SITE` posé sans marqueur : le média sera repris si son opposition est levée. */
    public const RAISON_OPPOSITION = 'opposition';

    public const EVENEMENT_ANNULATION = 'media.region.annule';

    /** `media.website_method` d'un site prouvé par le SIREN (16 caractères au plus, jamais `guess…`). */
    public const METHODE_SIREN = 'siren-verifie';

    private const TYPES_EXCLUS = ['tv_emission', 'production_audiovisuelle'];

    /** Boîtes d'une rédaction, dans l'ordre de préférence ; seules ou suivies de chiffres. */
    private const BOITES_REDACTION = ['redaction', 'redac', 'presse', 'journal', 'antenne'];

    /** @return list<string> */
    public static function types(): array
    {
        return array_values(array_diff(array_keys(Taxonomy::MEDIA_TYPE_VERS_ETIQUETTE), self::TYPES_EXCLUS));
    }

    /**
     * `--types` : null si absent, false si un type n'est pas du périmètre.
     *
     * @return list<string>|false|null
     */
    public static function typesDemandes(mixed $option): array|false|null
    {
        if (! is_string($option) || trim($option) === '') {
            return null;
        }
        $types = array_values(array_unique(array_map(trim(...), explode(',', $option))));
        sort($types);

        return array_diff($types, self::types()) === [] ? $types : false;
    }

    /**
     * Un curseur par région, et par choix de types.
     *
     * @param  list<string>|null  $types
     */
    public static function cleCurseur(string $region, ?array $types): string
    {
        return self::TRAITEMENT . ':' . $region . ($types === null ? '' : ':types:' . substr(sha1(implode(',', $types)), 0, 12));
    }

    /**
     * SQL : le média `m` est de la région. À défaut de région, son département décide.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function regionSql(string $region): array
    {
        $departements = array_map('strval', array_keys(Taxonomy::REGION_PAR_DEPARTEMENT, $region, true));

        return [
            "(m.region_code = ? OR (COALESCE(btrim(m.region_code), '') = '' AND upper(btrim(m.department_code)) IN (" . self::marques($departements) . ')))',
            [$region, ...$departements],
        ];
    }

    /**
     * Un paquet, après le curseur.
     *
     * @param  list<string>|null  $types
     * @return array{0: string, 1: list<int|string>}
     */
    public static function selectionSql(string $workspaceId, string $region, ?array $types, int $curseur, int $limite): array
    {
        [$perimetre, $liaisons] = self::perimetreSql($workspaceId, $region, $types);

        return ["{$perimetre} AND m.id > ? ORDER BY m.id LIMIT ?", [...$liaisons, $curseur, $limite]];
    }

    /**
     * Les médias déjà dépassés par le curseur (`$jusqua` compris) dont la
     * DERNIÈRE trace dit « à reprendre », la plus ancienne d'abord : un site en
     * panne durable ne prend pas la place des autres. Un média annulé n'en est
     * pas : sa dernière trace est l'annulation. S'y ajoutent les médias écartés
     * pour une opposition LEVÉE depuis (`$leves`, tirés de `opposesSql`).
     *
     * @param  list<string>|null  $types
     * @param  list<int>  $leves
     * @return array{0: string, 1: list<int|string>}
     */
    public static function repriseSql(string $workspaceId, string $region, ?array $types, int $jusqua, int $limite, array $leves = []): array
    {
        [$traces, $liaisons] = self::dernieresTracesSql($workspaceId, $region, $types, $jusqua);

        return [
            "SELECT r.* {$traces} AND (t.action = ? OR r.id = ANY(?::bigint[])) ORDER BY t.id LIMIT ?",
            [...$liaisons, self::EVENEMENT_A_REPRENDRE, MediasOpposes::tableau($leves), $limite],
        ];
    }

    /**
     * Les médias déjà dépassés dont la DERNIÈRE trace dit « opposition ». À
     * l'appelant de relire lesquels le sont encore : ceux-là ne sont ni relus
     * sur le réseau ni retracés.
     *
     * @param  list<string>|null  $types
     * @return array{0: string, 1: list<int|string>}
     */
    public static function opposesSql(string $workspaceId, string $region, ?array $types, int $jusqua): array
    {
        [$traces, $liaisons] = self::dernieresTracesSql($workspaceId, $region, $types, $jusqua);

        return ["SELECT r.id {$traces} AND t.action = ? AND t.context ->> 'raison' = ? ORDER BY r.id", [...$liaisons, self::EVENEMENT_SANS_SITE, self::RAISON_OPPOSITION]];
    }

    /**
     * @param  list<string>|null  $types
     * @return array{0: string, 1: list<int|string>}
     */
    private static function dernieresTracesSql(string $workspaceId, string $region, ?array $types, int $jusqua): array
    {
        [$perimetre, $liaisons] = self::perimetreSql($workspaceId, $region, $types);
        $actions = [self::EVENEMENT, self::EVENEMENT_SANS_SITE, self::EVENEMENT_A_REPRENDRE, self::EVENEMENT_ANNULATION];

        return [
            "FROM ({$perimetre} AND m.id <= ?) r
               JOIN LATERAL (SELECT e.id, e.action, e.context FROM business_events e
                              WHERE e.workspace_id = ? AND e.resource_type = 'media' AND e.resource_id = r.id::text AND e.action IN (" . self::marques($actions) . ')
                              ORDER BY e.id DESC LIMIT 1) t ON true
              WHERE true',
            [...$liaisons, $jusqua, $workspaceId, ...$actions],
        ];
    }

    /**
     * @param  list<string>|null  $types
     * @return array{0: string, 1: list<string>}
     */
    private static function perimetreSql(string $workspaceId, string $region, ?array $types): array
    {
        [$dansLaRegion, $liaisons] = self::regionSql($region);
        $types ??= self::types();
        $incertains = "'" . implode("', '", MediaIncertain::TYPES_INCERTAINS) . "'";

        return [
            "SELECT m.id, m.name, m.siren, m.company_id, (SELECT s.siren FROM companies s WHERE s.id = m.company_id) AS fiche_siren
               FROM media m
              WHERE m.workspace_id = ? AND m.deleted_at IS NULL
                AND {$dansLaRegion}
                AND m.media_family = 'editorial' AND m.media_type IN (" . self::marques($types) . ")
                AND NOT (m.source = '" . MediaIncertain::SOURCE_NAF . "' AND m.media_type IN ({$incertains}))
                AND COALESCE(btrim(m.website), '') = '' AND COALESCE(btrim(m.email::text), '') = ''
                AND (m.socials -> '" . self::CLE . "') IS NULL
                AND NOT EXISTS (SELECT 1 FROM media_podcasts mp WHERE mp.media_id = m.id)
                AND NOT EXISTS (SELECT 1 FROM companies f WHERE f.id = m.company_id AND (f.deleted_at IS NOT NULL
                                OR f.insee_ferme_le IS NOT NULL OR f.insee_non_diffusible_le IS NOT NULL))",
            [$workspaceId, ...$liaisons, ...$types],
        ];
    }

    /**
     * Les adresses de rédaction ou génériques du site, la meilleure d'abord, et
     * le nombre d'adresses NOMINATIVES : celles-ci ne sont jamais rendues.
     *
     * @param  list<string>  $adresses
     * @return array{0: list<string>, 1: int}
     */
    public static function adressesRetenues(array $adresses, string $site): array
    {
        $rangs = [];
        $nominatives = 0;
        foreach ($adresses as $i => $adresse) {
            [$type] = EmailSiteVerifie::juger($adresse, $site);
            if ($type === null) {
                continue;
            }
            $boite = (string) preg_replace('/\d+$/', '', (string) strstr($adresse, '@', true));
            $rang = array_search($boite, self::BOITES_REDACTION, true);
            if ($rang === false && $type !== EmailSiteVerifie::GENERIQUE) {
                $nominatives++;

                continue;
            }
            $rangs[$adresse] = $rang === false ? 100 + $i : $rang;
        }
        // Les génériques gardent l'ordre de `EmailSiteVerifie::preferee` (contact, info…).
        $generiques = array_keys(array_filter($rangs, static fn (int $r): bool => $r >= 100));
        for ($n = 100; $generiques !== []; $n++) {
            $premiere = (string) EmailSiteVerifie::preferee($generiques);
            $rangs[$premiere] = $n;
            $generiques = array_values(array_diff($generiques, [$premiere]));
        }
        asort($rangs);

        return [array_keys($rangs), $nominatives];
    }

    /** @param  list<string>  $valeurs */
    private static function marques(array $valeurs): string
    {
        return implode(', ', array_fill(0, count($valeurs), '?'));
    }
}
