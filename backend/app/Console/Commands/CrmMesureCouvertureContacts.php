<?php

namespace App\Console\Commands;

use App\Crm\Emails\AdresseConstruite;
use App\Crm\Sites\FiltreMetier;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Couverture des moyens de contact : entreprises (secteur x taille, plus une
 * ligne artisans) et médias (par type). LECTURE SEULE : transaction
 * `READ ONLY`, SELECT uniquement. La sortie ne contient que des nombres et
 * des noms de catégories.
 */
class CrmMesureCouvertureContacts extends Command
{
    protected $signature = 'crm:mesure:couverture-contacts
                            {--metier= : Seulement la ligne de ce métier (clé, ex. experts-comptables)}
                            {--information : Seulement les personnes informées ou jamais informées (art. 14), par espace}';

    protected $description = 'Mesure la couverture site / e-mail / téléphone des entreprises et des médias. Lecture seule.';

    private const VERIFIES = "('verifie','trouve-verifie')";

    public function handle(): int
    {
        if ($this->option('information')) {
            return $this->mesurerInformation();
        }
        $metier = $this->option('metier');
        if (! FiltreMetier::valide($metier)) {
            $this->error(FiltreMetier::REFUS);

            return self::FAILURE;
        }
        $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $espace = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');
        if ($espace === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }

        if (is_string($metier)) {
            return $this->mesurerMetier((string) $espace, $metier);
        }

        [$entreprises, $medias, $construites, $parFusion] = WorkspaceContext::run((string) $espace, function () use ($espace): array {
            DB::beginTransaction();
            try {
                DB::statement('SET TRANSACTION READ ONLY');
                DB::statement("SET LOCAL statement_timeout = '300s'");

                return [
                    DB::select($this->sqlEntreprises(), [(string) $espace, (string) $espace]),
                    DB::select($this->sqlMedias(), [(string) $espace]),
                    DB::table('contacts')->where('workspace_id', $espace)->whereNull('deleted_at')->whereRaw(AdresseConstruite::sql('contacts'))->count(),
                    (int) DB::scalar($this->sqlConstruitesParFusion(), [(string) $espace]),
                ];
            } finally {
                DB::rollBack();
            }
        });

        $this->table(
            ['secteur', 'taille', 'total', 'site', 'site_verifie', 'email_generique', 'personne_email', 'telephone', 'verifie_sans_email'],
            array_map(static fn (object $l): array => array_values((array) $l), $entreprises),
        );
        $this->table(
            ['type', 'total', 'site', 'site_verifie', 'email', 'telephone', 'verifie_sans_email'],
            array_map(static fn (object $l): array => array_values((array) $l), $medias),
        );
        $this->line("Personnes dont l’adresse e-mail est construite à partir de leur nom : {$construites}");
        $this->line("Personnes gardées par une fusion qui ont reçu une telle adresse sans sa marque : {$parFusion}");

        return self::SUCCESS;
    }

    /**
     * Personnes informées ou jamais informées (`contacts.first_info_at`), TOUS les espaces, avec la frontière de `EnvoiAutorise::garderArt14` :
     * jours calendaires depuis la collecte ; une information datée du futur n'a pas eu lieu. Que des nombres et l'identifiant de l'espace.
     */
    private function mesurerInformation(): int
    {
        $maintenant = now()->toIso8601String();
        $limite = now()->startOfDay()->subDays(EnvoiAutorise::ART14_LIMITE_JOURS - 1)->toIso8601String();
        $lignes = [];
        foreach (DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id') as $espace) {
            $lignes[] = [$espace, ...WorkspaceContext::run((string) $espace, function () use ($espace, $maintenant, $limite): array {
                DB::beginTransaction();
                try {
                    DB::statement('SET TRANSACTION READ ONLY');
                    DB::statement("SET LOCAL statement_timeout = '300s'");

                    return array_values((array) DB::selectOne(
                        "SELECT count(*) FILTER (WHERE jamais AND datee AND created_at >= ?::timestamptz) AS moins_30,
                                count(*) FILTER (WHERE jamais AND datee AND created_at < ?::timestamptz) AS des_30,
                                count(*) FILTER (WHERE jamais AND datee AND created_at < ?::timestamptz AND btrim(coalesce(email::text, '')) <> '') AS des_30_email,
                                count(*) FILTER (WHERE NOT jamais) AS informes,
                                count(*) FILTER (WHERE jamais AND NOT datee) AS sans_date
                           FROM (SELECT created_at, email, first_info_at IS NULL OR first_info_at > ?::timestamptz AS jamais,
                                        created_at IS NOT NULL AND created_at <= ?::timestamptz AS datee
                                   FROM contacts WHERE workspace_id = ? AND deleted_at IS NULL) c",
                        [$limite, $limite, $limite, $maintenant, $maintenant, $espace],
                    ));
                } finally {
                    DB::rollBack();
                }
            })];
        }
        $this->table(['espace', 'jamais_informes_moins_30j', 'jamais_informes_30j_et_plus', 'dont_avec_email', 'informes', 'date_de_collecte_inexploitable'], $lignes);
        $this->line('Le compte porte sur des fiches, pas sur des personnes : une adresse portée par plusieurs fiches compte plusieurs fois, et un message livré n’en date qu’une.');

        return self::SUCCESS;
    }

    /** La ventilation d'un métier (filtre par NAF) : une ligne de nombres. */
    private function mesurerMetier(string $espace, string $metier): int
    {
        [$filtre, $codes] = FiltreMetier::sql('c', $metier);
        $site = "(c.website IS NOT NULL AND btrim(c.website) <> '')";
        $verifie = "(c.metadata -> 'site_entreprise' ->> 'statut') IN " . self::VERIFIES;
        $generique = "(c.email_generic IS NOT NULL AND btrim(c.email_generic) <> '')";
        $nominatif = "EXISTS (SELECT 1 FROM contacts ct WHERE ct.company_id = c.id AND ct.deleted_at IS NULL
                      AND ct.email IS NOT NULL AND btrim(ct.email::text) <> '')";
        $sql = "SELECT count(*) AS total,
                count(*) FILTER (WHERE {$site}) AS site,
                count(*) FILTER (WHERE {$verifie}) AS site_verifie,
                count(*) FILTER (WHERE {$generique}) AS email_generique,
                count(*) FILTER (WHERE {$nominatif}) AS email_nominatif,
                count(*) FILTER (WHERE {$generique} OR {$nominatif}) AS email_au_moins_un,
                count(*) FILTER (WHERE c.phone IS NOT NULL AND btrim(c.phone) <> '') AS telephone
              FROM companies c WHERE c.workspace_id = ? AND c.deleted_at IS NULL{$filtre}";

        $ligne = WorkspaceContext::run($espace, function () use ($sql, $espace, $codes): array {
            DB::beginTransaction();
            try {
                DB::statement('SET TRANSACTION READ ONLY');
                DB::statement("SET LOCAL statement_timeout = '300s'");

                return (array) DB::selectOne($sql, [$espace, ...$codes]);
            } finally {
                DB::rollBack();
            }
        });

        $this->table(['metier', ...array_keys($ligne)], [[$metier, ...array_values($ligne)]]);

        return self::SUCCESS;
    }

    /** Les compteurs d'une fiche `c` (agrégés avec sum). */
    private function sqlEntreprises(): string
    {
        $verifie = "(c.metadata -> 'site_entreprise' ->> 'statut') IN " . self::VERIFIES;
        $site = "(c.website IS NOT NULL AND btrim(c.website) <> '')";
        $generique = "(c.email_generic IS NOT NULL AND btrim(c.email_generic) <> '')";
        $personne = "EXISTS (SELECT 1 FROM contacts ct WHERE ct.company_id = c.id AND ct.deleted_at IS NULL
                      AND ct.email IS NOT NULL AND btrim(ct.email::text) <> '')";
        $tel = "(c.phone IS NOT NULL AND btrim(c.phone) <> '')";
        $comptes = "count(*) AS total,
            count(*) FILTER (WHERE {$site}) AS site,
            count(*) FILTER (WHERE {$verifie}) AS site_verifie,
            count(*) FILTER (WHERE {$generique}) AS email_generique,
            count(*) FILTER (WHERE {$personne}) AS personne_email,
            count(*) FILTER (WHERE {$tel}) AS telephone,
            count(*) FILTER (WHERE {$verifie} AND NOT {$generique} AND NOT {$personne}) AS verifie_sans_email";

        return "SELECT * FROM (
            (SELECT COALESCE(c.sector_main, 'inconnu') AS secteur, COALESCE(c.size_category, 'inconnu') AS taille, {$comptes}
               FROM companies c WHERE c.workspace_id = ? AND c.deleted_at IS NULL
              GROUP BY 1, 2 ORDER BY 1, 2)
            UNION ALL
            (SELECT 'artisans', 'tous', {$comptes}
               FROM companies c WHERE c.workspace_id = ? AND c.deleted_at IS NULL AND c.is_artisan)
        ) t";
    }

    /**
     * Fusions d'avant le report de `email_pattern` : l'adresse construite de l'absorbée, recopiée sur l'homonyme gardé, y passe pour lue. Le
     * journal dit quelle adresse a été RECOPIÉE ; le lien d'homonyme de `metadata` manque aux fusions anciennes et ne le dit pas.
     */
    private function sqlConstruitesParFusion(): string
    {
        return "SELECT count(DISTINCT g.id) FROM fusions_fiches ff
              CROSS JOIN LATERAL jsonb_array_elements(ff.journal -> 'jumeaux') j
              JOIN contacts a ON a.workspace_id = ff.workspace_id AND a.id = (j ->> 'absorbee_contact')::bigint
              JOIN contacts g ON g.workspace_id = ff.workspace_id AND g.id = (j ->> 'garde_contact')::bigint
             WHERE ff.workspace_id = ? AND ff.annulee_at IS NULL AND j -> 'champs' -> 'email' IS NOT NULL
               AND g.deleted_at IS NULL AND g.email = a.email AND " . AdresseConstruite::sql('a') . ' AND NOT ' . AdresseConstruite::sql('g');
    }

    private function sqlMedias(): string
    {
        $verifie = "(c.metadata -> 'site_media' ->> 'statut') IN " . self::VERIFIES;
        $email = "(m.email IS NOT NULL AND btrim(m.email::text) <> '')";

        return "SELECT m.media_type AS type,
                count(*) AS total,
                count(*) FILTER (WHERE m.website IS NOT NULL AND btrim(m.website) <> '') AS site,
                count(*) FILTER (WHERE {$verifie}) AS site_verifie,
                count(*) FILTER (WHERE {$email}) AS email,
                count(*) FILTER (WHERE m.phone IS NOT NULL AND btrim(m.phone) <> '') AS telephone,
                count(*) FILTER (WHERE {$verifie} AND NOT {$email}) AS verifie_sans_email
              FROM media m LEFT JOIN companies c ON c.id = m.company_id
             WHERE m.workspace_id = ? AND m.deleted_at IS NULL
             GROUP BY m.media_type ORDER BY m.media_type";
    }
}
