<?php

namespace App\Crm\Sites;

use App\Crm\EspaceApporteur\OppositionsEntreprise;
use App\Crm\EspaceApporteur\PersonnesDeLaFiche;
use App\Crm\FichesProtegees;
use App\Crm\Insee\MiseAJourMensuelle;
use App\Crm\Pharmacies\SelectionEnrichissement;
use App\Crm\Referentiels\LibellesNaf;
use Closure;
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
    private const COLONNES = 'c.id, c.siren, c.denomination, c.legal_form, c.website, c.website_method, c.phone, c.email_generic, c.linkedin_url, c.signals, c.metadata, c.field_origins';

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
            'SELECT ' . self::COLONNES . ', COALESCE(c.city_name, c.city) AS commune, ' . LibellesNaf::sqlLibelleSousClasse('c') . ' AS activite
               FROM companies c WHERE c.id = ? AND c.workspace_id = ? AND ' . self::conditionSql(),
            [$id, $workspaceId],
        );

        return $f instanceof stdClass && $this->jugees($workspaceId, [$f]) === [] ? $f : null;
    }

    /**
     * Écrire sur une fiche : la ligne est verrouillée, puis la fiche et ses oppositions sont RELUES, puis `$ecrire` est joué, le tout
     * dans une transaction. 0 si la fiche ne peut plus être touchée : rien n'est écrit.
     *
     * @param  Closure(): int  $ecrire  rend le nombre de fiches écrites
     */
    public function sousVerrou(string $workspaceId, int $id, Closure $ecrire): int
    {
        return DB::transaction(function () use ($workspaceId, $id, $ecrire): int {
            DB::select('SELECT id FROM companies WHERE id = ? AND workspace_id = ? AND deleted_at IS NULL FOR UPDATE', [$id, $workspaceId]);

            return $this->lire($workspaceId, $id) === null ? 0 : $ecrire();
        });
    }

    /**
     * Les fiches OPPOSÉES parmi `$ids`, pour les étapes gratuites (même règle, sans les autres exclusions).
     *
     * @param  list<int>  $ids
     * @param  bool  $verrouiller  dans la transaction de l'écriture : les lignes sont verrouillées avant la lecture
     * @return list<int>
     */
    public function opposees(string $workspaceId, array $ids, bool $verrouiller = false): array
    {
        $lignes = $ids === [] ? [] : DB::select(
            'SELECT ' . self::COLONNES . ' FROM companies c WHERE c.workspace_id = ? AND c.deleted_at IS NULL AND c.id = ANY(?::bigint[]) ORDER BY c.id' . ($verrouiller ? ' FOR UPDATE' : ''),
            [$workspaceId, '{' . implode(',', $ids) . '}'],
        );

        return $lignes === [] ? [] : array_keys($this->jugees($workspaceId, array_values($lignes)));
    }

    /** Ce site, trouvé pour la fiche, est-il celui de quelqu'un d'opposé (domaine ou page) ? */
    public function siteOppose(string $workspaceId, stdClass $f, string $site): bool
    {
        $essai = clone $f;
        $essai->website = $site;

        return $this->oppositions->ecartees($workspaceId, [$essai]) !== [];
    }

    /**
     * @param  list<stdClass>  $lignes
     * @return array<int, true>
     */
    private function jugees(string $workspaceId, array $lignes): array
    {
        return $this->oppositions->ecartees($workspaceId, $lignes, $this->personnes->lire($workspaceId, $lignes));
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
