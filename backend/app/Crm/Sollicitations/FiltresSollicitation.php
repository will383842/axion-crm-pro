<?php

namespace App\Crm\Sollicitations;

use App\Envoi\Information\MessageInformation;
use App\Envoi\Sequence\Sequenceur;
use App\Models\Company;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * `filter[jamais_contactee]`, `filter[contactee_depuis]` (1 à 730 jours) et `filter[campagne]`, même définition d'une sollicitation que
 * {@see DerniereSollicitation} : entreprises avec leurs fiches fusionnées, personnes par leurs seules inscriptions. Partagés par les
 * listes et l'export. Une valeur incomprise ne rend AUCUNE fiche : un critère n'est jamais ignoré.
 */
final class FiltresSollicitation
{
    public const JOURS_MAX = 730;

    /** @return list<AllowedFilter> */
    public static function entreprises(): array
    {
        return self::filtres(static fn (Builder $q, bool $negation, ?string $depuis, ?string $campagne) => self::poser($q, 'companies.id', $negation, self::sqlEntreprises(...), $depuis, $campagne));
    }

    /** @return list<AllowedFilter> */
    public static function contacts(): array
    {
        return self::filtres(static fn (Builder $q, bool $negation, ?string $depuis, ?string $campagne) => self::poser($q, 'contacts.id', $negation, self::sqlContacts(...), $depuis, $campagne));
    }

    /**
     * @param  \Closure(Builder<Company>|Builder<Contact>, bool, ?string, ?string): void  $appliquer
     * @return list<AllowedFilter>
     */
    private static function filtres(\Closure $appliquer): array
    {
        return [
            AllowedFilter::callback('jamais_contactee', static function (Builder $query, mixed $value) use ($appliquer): void {
                if (! in_array($value, ['', '0', 0, false, 'false', 'non', null], true)) {
                    $appliquer($query, true, null, null);
                }
            }),
            AllowedFilter::callback('contactee_depuis', static function (Builder $query, mixed $value) use ($appliquer): void {
                $jours = is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
                if ($jours < 1 || $jours > self::JOURS_MAX) {
                    $query->whereRaw('1 = 0');

                    return;
                }
                // Au jour près : la même condition toute la journée, le total daté reste réutilisable.
                $appliquer($query, false, now()->utc()->subDays($jours)->startOfDay()->toIso8601String(), null);
            }),
            AllowedFilter::callback('campagne', static function (Builder $query, mixed $value) use ($appliquer): void {
                if (! is_string($value) || ! Str::isUuid($value)) {
                    $query->whereRaw('1 = 0');

                    return;
                }
                $appliquer($query, false, null, $value);
            }),
        ];
    }

    /**
     * @param  Builder<Company>|Builder<Contact>  $query
     * @param  \Closure(string, ?string, ?string): array{0: string, 1: list<string>}  $sollicitees
     */
    private static function poser(Builder $query, string $colonne, bool $negation, \Closure $sollicitees, ?string $depuis, ?string $campagne): void
    {
        $ws = app()->bound('workspace.id') ? app('workspace.id') : null;
        if (! is_string($ws)) {
            $query->whereRaw('1 = 0');

            return;
        }
        if ($negation && $colonne === 'companies.id') {
            self::poserJamaisEntreprise($query, $ws);

            return;
        }
        [$sql, $parametres] = $sollicitees($ws, $depuis, $campagne);
        $query->whereRaw(($negation ? 'NOT ' : '') . "EXISTS (SELECT 1 FROM ({$sql}) sollicitee WHERE sollicitee.id = {$colonne})", $parametres);
    }

    /**
     * « Jamais contactée », en trois conditions : les deux premières suivent la fiche lue (la page passe par l'index du registre au lieu
     * de parcourir toute la table), la troisième écarte les fiches liées par une fusion à une fiche sollicitée.
     *
     * @param  Builder<Company>|Builder<Contact>  $query
     */
    private static function poserJamaisEntreprise(Builder $query, string $ws): void
    {
        [$registre, $pr, $incertain, $pi] = self::parties($ws, 'r.entreprise_id', '', null, null);
        $query->whereRaw("NOT EXISTS ({$registre} AND r.entreprise_id = companies.id)", $pr);
        $query->whereRaw("NOT EXISTS ({$incertain} AND i.entreprise_id = companies.id)", $pi);
        [$liees, $parametres] = self::sqlEntreprises($ws, null, null, false);
        $query->whereRaw("NOT EXISTS (SELECT 1 FROM ({$liees}) liee WHERE liee.id = companies.id)", $parametres);
    }

    /**
     * Les départs du registre et les inscriptions au sort incertain de l'espace, pour la colonne `$cible`.
     *
     * @return array{0: string, 1: list<string>, 2: string, 3: list<string>} registre et ses paramètres, incertains et les leurs
     */
    private static function parties(string $ws, string $cible, string $jointure, ?string $depuis, ?string $campagne): array
    {
        $information = MessageInformation::sequence($ws);
        $registre = "SELECT {$cible} AS id FROM envoi_registre_envois r {$jointure}
            WHERE r.workspace_id = ? AND r.origine IN ('campagne', 'sequence') AND r.sequence_id IS DISTINCT FROM ?";
        $pr = [$ws, $information];
        $incertain = 'SELECT ' . ($cible === 'r.entreprise_id' ? 'i.entreprise_id' : 'i.contact_id') . ' FROM envoi_inscriptions i
            WHERE i.workspace_id = ? AND i.motif_arret = ? AND i.sequence_id <> ?';
        $pi = [$ws, Sequenceur::MOTIF_ISSUE_INCERTAINE, $information];
        if ($depuis !== null) {
            $registre .= ' AND r.parti_le >= ?';
            $incertain .= ' AND COALESCE(i.arretee_le, i.inscrite_le) >= ?';
            $pr[] = $depuis;
            $pi[] = $depuis;
        }
        if ($campagne !== null) {
            $registre .= ' AND r.campagne_id = ?';
            $incertain .= ' AND i.sequence_id IN (SELECT id FROM envoi_sequences WHERE workspace_id = ? AND campagne_id = ?)';
            $pr[] = $campagne;
            array_push($pi, $ws, $campagne);
        }

        return [$registre, $pr, $incertain, $pi];
    }

    /** @return array{0: string, 1: list<string>} */
    private static function sqlDirectes(string $ws, string $cible, string $jointure, ?string $depuis, ?string $campagne): array
    {
        [$registre, $pr, $incertain, $pi] = self::parties($ws, $cible, $jointure, $depuis, $campagne);

        return ["{$registre} UNION ALL {$incertain}", [...$pr, ...$pi]];
    }

    /** @return array{0: string, 1: list<string>} */
    private static function sqlEntreprises(string $ws, ?string $depuis, ?string $campagne, bool $avecDirectes = true): array
    {
        [$directes, $parametres] = self::sqlDirectes($ws, 'r.entreprise_id', '', $depuis, $campagne);

        // Les fiches liées par une fusion en cours, de proche en proche, à partir des seules fiches sollicitées.
        return [
            "WITH RECURSIVE directes AS ({$directes}),
            liens AS (
                SELECT garde_id AS de, absorbee_id AS vers FROM fusions_fiches WHERE workspace_id = ? AND annulee_at IS NULL
                UNION ALL
                SELECT absorbee_id, garde_id FROM fusions_fiches WHERE workspace_id = ? AND annulee_at IS NULL
            ),
            famille(id) AS (
                SELECT l.vers FROM liens l WHERE l.de IN (SELECT id FROM directes)
                UNION
                SELECT l.vers FROM famille f JOIN liens l ON l.de = f.id
            )
            SELECT id FROM famille" . ($avecDirectes ? ' UNION ALL SELECT id FROM directes' : ''),
            [...$parametres, $ws, $ws],
        ];
    }

    /** @return array{0: string, 1: list<string>} */
    private static function sqlContacts(string $ws, ?string $depuis, ?string $campagne): array
    {
        [$directes, $parametres] = self::sqlDirectes($ws, 'i.contact_id', 'JOIN envoi_inscriptions i ON i.workspace_id = r.workspace_id AND i.id = r.inscription_id', $depuis, $campagne);

        // La même personne sous une autre fiche (même `person_key`) compte, comme dans la colonne « Dernier message ».
        return [
            "WITH directes AS ({$directes})
            SELECT id FROM directes
            UNION ALL
            SELECT j.id FROM directes d
            JOIN contacts c ON c.workspace_id = ? AND c.id = d.id
            JOIN contacts j ON j.workspace_id = c.workspace_id AND j.person_key = c.person_key AND j.id <> c.id",
            [...$parametres, $ws],
        ];
    }
}
