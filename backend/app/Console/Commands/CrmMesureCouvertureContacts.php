<?php

namespace App\Console\Commands;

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
    protected $signature = 'crm:mesure:couverture-contacts';

    protected $description = 'Mesure la couverture site / e-mail / téléphone des entreprises et des médias. Lecture seule.';

    private const VERIFIES = "('verifie','trouve-verifie')";

    public function handle(): int
    {
        $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $espace = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');
        if ($espace === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }

        [$entreprises, $medias] = WorkspaceContext::run((string) $espace, function () use ($espace): array {
            DB::beginTransaction();
            try {
                DB::statement('SET TRANSACTION READ ONLY');
                DB::statement("SET LOCAL statement_timeout = '300s'");

                return [
                    DB::select($this->sqlEntreprises(), [(string) $espace, (string) $espace]),
                    DB::select($this->sqlMedias(), [(string) $espace]),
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
