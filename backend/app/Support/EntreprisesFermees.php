<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder as ContratBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Spatie\QueryBuilder\QueryBuilder as SpatieQueryBuilder;

/**
 * LES ENTREPRISES FERMÉES SELON L'INSEE, MASQUÉES PAR DÉFAUT DANS LA CONSOLE.
 *
 * Décision du propriétaire (04/10/2026) : une fiche que la mise à jour
 * mensuelle (`crm:insee:mise-a-jour-mensuelle`) a marquée fermée
 * (`companies.insee_ferme_le IS NOT NULL`) n'apparaît plus dans les listes,
 * la recherche globale ni les compteurs des écrans. RIEN n'est supprimé ni
 * modifié en base : c'est un FILTRE de lecture, levé par `fermees=inclure`
 * (toutes) ou `fermees=seules` (uniquement les fermées). La fiche d'une
 * entreprise fermée reste accessible par son lien direct.
 *
 * Décision du propriétaire (27/10/2026, remplace celle du 05/10) : les
 * fermées sont masquées PARTOUT par défaut, EXPORTS COMPRIS (entreprises et
 * personnes), contacts, audiences (aperçu, membres, compteurs), listes
 * manuelles et indicateurs de l'accueil. `fermees=inclure|seules` les remet
 * quand l'écran ou l'export l'accepte. Seule la fiche détaillée reste
 * accessible par son lien direct (pastille « Fermée »).
 *  - ENVOIS : une fiche fermée, et chacune de ses adresses (boîte générique,
 *    canaux, personnes), n'est JAMAIS destinataire d'une campagne — motif
 *    `entreprise_fermee` d'`App\Crm\Campagnes\EligibiliteAdresse`.
 *  - CONTACTS : `appliquerAuxContacts()` filtre sur la fiche rattachée
 *    (clé primaire de `companies`) ; un contact sans fiche reste visible.
 *  - Limite connue : la vue matérialisée `coverage_matrix_cells` (carte de
 *    couverture) compte encore les fermées ; la redéfinir exige de recréer la
 *    vue, hors de ce lot.
 *
 * ── Performance (≈ 4,4 M de fiches, rôle `axion_app`) ─────────────────────
 * `IS NULL` / `IS NOT NULL` ne sont pas des appels de fonction : sous la RLS
 * forcée, le planificateur les pousse dans les conditions d'index (ce qu'il
 * refuse à un `ILIKE`, non « leakproof »).
 *
 * Mais `insee_ferme_le IS NULL` sur un COMPTAGE casserait les parcours
 * d'index seul (« Index Only Scan », `Heap Fetches: 0`) dont vivent les
 * totaux : la colonne n'est dans aucun de ces index, il faudrait relire le
 * tas (≈ 9 Go) pour chaque fiche. On compte donc PAR DIFFÉRENCE :
 *
 *     ouvertes = toutes (plan INCHANGÉ, même clé de cache qu'avant)
 *              − fermées (index partiel `idx_companies_ws_fermees`, minuscule)
 *
 * La page elle-même (`ORDER BY quality_score DESC LIMIT 100`) garde son index
 * `idx_companies_workspace_score` : la condition écarte au passage les
 * quelques fermées rencontrées, sans changer le plan.
 */
final class EntreprisesFermees
{
    /** Par défaut : les fermées sont masquées. */
    public const MASQUER = 'masquer';

    /** `fermees=inclure` : ouvertes ET fermées. */
    public const INCLURE = 'inclure';

    /** `fermees=seules` : uniquement les fermées. */
    public const SEULES = 'seules';

    public const COLONNE = 'insee_ferme_le';

    /** Contacts parcourus DANS L'ORDRE DE L'INDEX au-delà desquels lire une fois toutes les fermées coûte moins que relire chaque fiche. */
    public const SEUIL_ENSEMBLE = 10_000;

    /**
     * Le mode demandé. Toute valeur inconnue (ou absente) vaut « masquer » :
     * une adresse bricolée ne fait jamais réapparaître les fermées.
     */
    public static function mode(mixed $brut): string
    {
        $valeur = is_string($brut) ? strtolower(trim($brut)) : '';

        return in_array($valeur, [self::INCLURE, self::SEULES], true) ? $valeur : self::MASQUER;
    }

    /**
     * Pose la condition du mode sur une requête de `companies`.
     *
     * Accepte aussi l'enveloppe `Spatie\QueryBuilder\QueryBuilder` de la
     * liste : elle ne réalise pas le contrat `Builder`, mais relaie `whereNull`
     * à son constructeur (`__call`). On ne la déballe pas : cf. l'avertissement
     * de `CompaniesController::export()` sur `getEloquentBuilder()`.
     *
     * @template T of ContratBuilder|SpatieQueryBuilder
     *
     * @param  T  $requete
     * @return T
     */
    public static function appliquer(ContratBuilder|SpatieQueryBuilder $requete, string $mode, string $table = 'companies'): ContratBuilder|SpatieQueryBuilder
    {
        $colonne = $table === '' ? self::COLONNE : $table . '.' . self::COLONNE;

        if ($mode === self::SEULES) {
            $requete->whereNotNull($colonne);
        } elseif ($mode !== self::INCLURE) {
            $requete->whereNull($colonne);
        }

        return $requete;
    }

    /**
     * Pose la condition du mode sur une requête de `contacts`, selon la fiche
     * rattachée (`$colonneFiche`, ex. `contacts.company_id`). Un contact sans
     * fiche n'est jamais « fermé ». Recherche par clé primaire de `companies`
     * (ou par l'index partiel des fermées pour `seules`) : pas de balayage.
     *
     * `$colonneFiche` est INTERPOLÉE dans le SQL : elle doit être de la forme
     * `table.colonne` (identifiants simples), sans quoi on lève une exception.
     *
     * @template T of Builder|EloquentBuilder|SpatieQueryBuilder
     *
     * @param  T  $requete
     * @return T
     */
    public static function appliquerAuxContacts(Builder|EloquentBuilder|SpatieQueryBuilder $requete, string $mode, string $colonneFiche = 'contacts.company_id'): Builder|EloquentBuilder|SpatieQueryBuilder
    {
        if (preg_match('/^[a-z_][a-z0-9_]*\.[a-z_][a-z0-9_]*$/', $colonneFiche) !== 1) {
            throw new \InvalidArgumentException('Colonne de fiche invalide : ' . $colonneFiche);
        }

        $fermee = 'SELECT 1 FROM companies fe_c WHERE fe_c.id = ' . $colonneFiche . ' AND fe_c.' . self::COLONNE . ' IS NOT NULL';

        if ($mode === self::SEULES) {
            $requete->whereRaw('EXISTS (' . $fermee . ')');
        } elseif ($mode !== self::INCLURE) {
            $requete->whereRaw('NOT EXISTS (' . $fermee . ')');
        }

        return $requete;
    }

    /**
     * La même condition pour une PAGE de contacts, sous une forme que PostgreSQL ne peut pas changer en jointure. Il croit
     * les fermées 200 fois moins nombreuses qu'elles ne sont et comparait chaque contact à CHACUNE d'elles.
     *
     *  - par défaut (`$parcourues` nul : liste filtrée ou triée) les fermées sont lues UNE fois (index partiel), puis chaque
     *    contact est cherché dans cet ensemble. On ne sait pas combien de contacts seront parcourus : bien plus que la page,
     *    même la première, quand il faut filtrer ou trier avant de couper ;
     *  - lecture tenue dans l'ordre de l'index : `$parcourues` contacts, à quelques fermées près. Tant qu'ils sont peu
     *    nombreux, la fiche de chacun est lue par sa clé primaire.
     *
     * `company_id` et `companies.id` ne sont jamais nuls : `NOT IN` dit exactement `NOT EXISTS`.
     *
     * @template T of Builder|EloquentBuilder|SpatieQueryBuilder
     *
     * @param  T  $requete
     * @return T
     */
    public static function appliquerAPageDeContacts(Builder|EloquentBuilder|SpatieQueryBuilder $requete, string $mode, ?int $parcourues = null): Builder|EloquentBuilder|SpatieQueryBuilder
    {
        if ($mode !== self::MASQUER) {
            return self::appliquerAuxContacts($requete, $mode);
        }

        $requete->whereRaw($parcourues === null || $parcourues > self::SEUIL_ENSEMBLE
            ? 'contacts.company_id NOT IN (SELECT fe_c.id FROM companies fe_c WHERE fe_c.' . self::COLONNE . ' IS NOT NULL)'
            : '(SELECT fe_c.' . self::COLONNE . ' FROM companies fe_c WHERE fe_c.id = contacts.company_id) IS NULL');

        return $requete;
    }

    /**
     * Le total d'une liste selon le mode, PAR DIFFÉRENCE (cf. en-tête), au
     * travers du cache des totaux (`TotalListe`).
     *
     * `$base` est la requête SANS la condition des fermées. Elle n'est pas
     * modifiée (clones).
     */
    public static function total(Builder $base, string $mode, string $workspaceId): int
    {
        if ($mode === self::INCLURE) {
            return TotalListe::pour($base, $workspaceId);
        }

        $fermees = TotalListe::pour(self::appliquer(clone $base, self::SEULES), $workspaceId);
        if ($mode === self::SEULES) {
            return $fermees;
        }

        // Les deux totaux ont chacun leur fraîcheur (60 s) : jamais négatif.
        return max(0, TotalListe::pour($base, $workspaceId) - $fermees);
    }

    /**
     * Le même total, daté, `null` tant qu'il n'est pas connu : l'écran n'attend pas (cf. `ChiffreLent`).
     * `$tenter` faux : si rien n'est en cache, le comptage se fait après la réponse.
     *
     * @return array{total: ?int, calcule_le: ?string, a_relire: bool}
     */
    public static function totalDate(Builder $base, string $mode, string $workspaceId, bool $tenter = true): array
    {
        return self::dater(self::comptages($base, $mode), $workspaceId, $tenter);
    }

    /**
     * Le même total daté, pour une liste de CONTACTS (cf. `appliquerAuxContacts`). `$base` : la requête SANS la condition.
     * `$tenter` faux : si rien n'est en cache, le comptage se fait après la réponse.
     *
     * @return array{total: ?int, calcule_le: ?string, a_relire: bool}
     */
    public static function totalContactsDate(Builder $base, string $mode, string $workspaceId, bool $tenter = true): array
    {
        return self::dater(self::comptages($base, $mode, contacts: true), $workspaceId, $tenter);
    }

    /**
     * @param  array{0: Builder, 1: ?Builder}  $comptages
     * @return array{total: ?int, calcule_le: ?string, a_relire: bool}
     */
    private static function dater(array $comptages, string $workspaceId, bool $tenter = true): array
    {
        [$plus, $moins] = $comptages;
        $lu = TotalListe::date($plus, $workspaceId, $tenter);
        if ($moins === null) {
            return $lu;
        }

        // Le premier comptage a dépassé : le second se fera après la réponse, lui aussi.
        $fermees = TotalListe::date($moins, $workspaceId, $lu['total'] !== null);
        if ($lu['total'] === null || $fermees['total'] === null) {
            return ['total' => null, 'calcule_le' => null, 'a_relire' => true];
        }

        return [
            'total' => max(0, $lu['total'] - $fermees['total']),
            // La plus ancienne des deux dates : on n'annonce jamais plus frais que ce que l'on sait.
            'calcule_le' => $lu['calcule_le'] === null || $fermees['calcule_le'] === null ? null : min($lu['calcule_le'], $fermees['calcule_le']),
            'a_relire' => $lu['a_relire'] || $fermees['a_relire'],
        ];
    }

    public static function recompterApres(Builder $base, string $mode, string $workspaceId): void
    {
        foreach (array_filter(self::comptages($base, $mode)) as $comptage) {
            TotalListe::recompterApres($comptage, $workspaceId);
        }
    }

    public static function recompterContactsApres(Builder $base, string $mode, string $workspaceId): void
    {
        foreach (array_filter(self::comptages($base, $mode, contacts: true)) as $comptage) {
            TotalListe::recompterApres($comptage, $workspaceId);
        }
    }

    public static function rechaufferTotal(Builder $base, string $mode, string $workspaceId): void
    {
        foreach (array_filter(self::comptages($base, $mode)) as $comptage) {
            TotalListe::rechauffer($comptage, $workspaceId);
        }
    }

    /** @return array{0: Builder, 1: ?Builder} le comptage à faire, et celui à en retrancher */
    private static function comptages(Builder $base, string $mode, bool $contacts = false): array
    {
        if ($mode === self::INCLURE) {
            return [$base, null];
        }
        $fermees = $contacts ? self::appliquerAuxContacts(clone $base, self::SEULES) : self::appliquer(clone $base, self::SEULES);

        return $mode === self::SEULES ? [$fermees, null] : [$base, $fermees];
    }
}
