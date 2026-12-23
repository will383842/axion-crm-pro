<?php

namespace App\Crm\Sites;

use App\Crm\EspaceApporteur\OppositionsEntreprise;
use App\Crm\EspaceApporteur\PersonnesDeLaFiche;
use App\Crm\FichesProtegees;
use App\Crm\Insee\MiseAJourMensuelle;
use App\Crm\Pharmacies\SelectionEnrichissement;
use App\Crm\Referentiels\LibellesNaf;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * CETTE FICHE PEUT-ELLE ÊTRE ENVOYÉE À CLAUDE ? (V3-17) — une seule réponse,
 * relue en base juste AVANT chaque envoi.
 *
 * Jamais : entreprise individuelle ou forme juridique inconnue (donnée
 * personnelle), fiche protégée, fermée, radiée, non diffusible, à la corbeille,
 * sans SIREN, ni fiche OPPOSÉE. L'opposition est celle de l'annuaire
 * (`OppositionsEntreprise`) : adresse, téléphone, site, SIREN, « à ne pas
 * démarcher », ou toute personne reliée ; ce qui est illisible écarte.
 */
final class FicheEnvoyable
{
    public function __construct(
        private readonly OppositionsEntreprise $oppositions,
        private readonly PersonnesDeLaFiche $personnes,
    ) {}

    /** Le filtre SQL (table `companies c`, seule table du FROM). L'opposition n'y est pas : voir `lire()`. */
    public static function conditionSql(): string
    {
        return "c.deleted_at IS NULL AND c.insee_ferme_le IS NULL AND c.insee_non_diffusible_le IS NULL
            AND COALESCE(c.archive_reason, '') NOT IN ('" . MiseAJourMensuelle::MOTIF_NON_DIFFUSIBLE . "', '" . MiseAJourMensuelle::MOTIF_FERMETURE . "')
            AND c.siren ~ '^[0-9]{9}$' AND COALESCE(btrim(c.denomination), '') <> '' AND c.denomination NOT LIKE '%[ND]%'
            AND NOT " . SelectionEnrichissement::PHYSIQUE_SQL . '
            AND ' . FichesProtegees::conditionSql('c.id', null, 'c.workspace_id');
    }

    /** La fiche, ou null si elle ne doit pas partir. */
    public function lire(string $workspaceId, int $id): ?stdClass
    {
        $f = DB::selectOne(
            'SELECT c.id, c.siren, c.denomination, c.legal_form, c.website, c.website_method, c.phone, c.email_generic, c.linkedin_url, c.signals, c.metadata,
                    c.field_origins, COALESCE(c.city_name, c.city) AS commune, ' . LibellesNaf::sqlLibelleSousClasse('c') . ' AS activite
               FROM companies c WHERE c.id = ? AND c.workspace_id = ? AND ' . self::conditionSql(),
            [$id, $workspaceId],
        );
        if (! $f instanceof stdClass
            || $this->oppositions->ecartees($workspaceId, [$f], $this->personnes->lire($workspaceId, [$f])) !== []) {
            return null;
        }

        return $f;
    }

    /**
     * Les SEULES données de l'entreprise qui partent : dénomination, commune,
     * activité, SIREN. Une ligne chacune, bornées ; ce qui ressemble à une
     * adresse e-mail ou à un numéro de téléphone en est retiré.
     */
    public static function identite(stdClass $f): string
    {
        $net = static fn (mixed $v): string => mb_substr(TextePage::sansCoordonnees(trim((string) preg_replace('/[\p{C}\p{Z}<>]+/u', ' ', (string) $v))), 0, 120);

        return 'Dénomination : ' . $net($f->denomination) . "\nCommune : " . ($net($f->commune) ?: 'inconnue')
            . "\nActivité : " . ($net($f->activite) ?: 'inconnue') . "\nSIREN : " . $f->siren;
    }
}
