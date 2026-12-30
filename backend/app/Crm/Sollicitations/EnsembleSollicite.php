<?php

namespace App\Crm\Sollicitations;

use App\Envoi\Information\MessageInformation;
use App\Envoi\Sequence\Sequenceur;
use App\Models\Company;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pose sur une liste la condition « sollicitée » (ou « jamais »), sous la forme que PostgreSQL sait lire vite. Il se trompe de 200 fois sur
 * la taille de ces ensembles ; on les mesure donc avant de choisir :
 *  - peu de fiches sollicitées ({@see $petit} au plus) : leurs numéros sont lus UNE fois, la liste ne regarde qu'elles ;
 *  - beaucoup : la liste suit son ordre et demande au registre, fiche par fiche, jusqu'à remplir la page ({@see lirePage}).
 * Les fiches liées par une fusion et les départs incertains, peu nombreux, sont toujours lus d'avance. Les numéros sont triés : même ensemble, même requête, donc même total gardé.
 * Rendent `true` si le total est long à compter : il se fait alors après la réponse, l'écran n'attend pas.
 */
final class EnsembleSollicite
{
    /** Au-delà, chercher chaque fiche par son numéro coûte plus que suivre l'ordre de la liste. Modifiable par les seuls essais. */
    public static int $petit = 50_000;

    /** Temps accordé à une page que l'on cherche fiche par fiche. Au-delà : {@see LISTE_TROP_LONGUE}. Modifiable par les seuls essais. */
    public static int $delaiPageMs = 4_000;

    public const LISTE_TROP_LONGUE = 'Cette liste est trop longue à lire avec ces filtres. Précisez-la : ajoutez un département, un secteur ou une campagne.';

    /** Une table plus petite se compte pendant la réponse. Modifiable par les seuls essais. */
    public static int $grandeTable = 300_000;

    /** @param  Builder<Company>|Builder<Contact>  $q */
    public static function entreprises(Builder $q, string $ws, bool $jamais, ?string $depuis, ?string $campagne): bool
    {
        [$registre, $pr] = self::registre($ws, $depuis, $campagne);
        [$incertain, $pi] = self::incertain($ws, $depuis, $campagne);
        $directes = $jamais ? null : self::numeros("SELECT DISTINCT r.entreprise_id AS id FROM {$registre} AND r.entreprise_id IS NOT NULL", $pr);
        // De proche en proche, depuis les seules fiches fusionnées dont une jumelle est sollicitée. `OFFSET 0` : une lecture par l'index pour chacune.
        $autres = self::tableau(
            "WITH RECURSIVE incertaines(id) AS MATERIALIZED (SELECT DISTINCT i.entreprise_id FROM {$incertain}),
            liens AS MATERIALIZED (
                SELECT garde_id AS de, absorbee_id AS vers FROM fusions_fiches WHERE workspace_id = ? AND annulee_at IS NULL
                UNION ALL
                SELECT absorbee_id, garde_id FROM fusions_fiches WHERE workspace_id = ? AND annulee_at IS NULL
            ),
            famille(id) AS (
                SELECT l.vers FROM liens l WHERE l.de IN (SELECT id FROM incertaines) OR EXISTS (SELECT 1 FROM {$registre} AND r.entreprise_id = l.de OFFSET 0)
                UNION
                SELECT l.vers FROM famille f JOIN liens l ON l.de = f.id
            )
            SELECT id FROM famille UNION SELECT id FROM incertaines",
            [...$pi, $ws, $ws, ...$pr],
        );
        if ($jamais) {
            $q->whereRaw("NOT EXISTS (SELECT 1 FROM {$registre} AND r.entreprise_id = companies.id)", $pr)
                ->whereRaw('companies.id <> ALL(?::bigint[])', [$autres]);
        } elseif ($directes !== null) {
            // `ARRAY(SELECT …)` : lues par leur numéro, puis triées. Sinon, avec un autre filtre, PostgreSQL parcourt toute la liste.
            $q->whereRaw('companies.id = ANY(ARRAY(SELECT unnest(?::bigint[] || ?::bigint[])))', [$directes, $autres]);
        } else {
            $q->whereRaw("(companies.id = ANY(?::bigint[]) OR EXISTS (SELECT 1 FROM {$registre} AND r.entreprise_id = companies.id OFFSET 0))", [$autres, ...$pr]);
        }

        return $directes === null && self::grande('companies');
    }

    /** @param  Builder<Company>|Builder<Contact>  $q */
    public static function contacts(Builder $q, string $ws, bool $jamais, ?string $depuis, ?string $campagne): bool
    {
        [$registre, $pr] = self::registre($ws, $depuis, $campagne);
        [$incertain, $pi] = self::incertain($ws, $depuis, $campagne);
        $directes = $jamais ? null : self::numeros("SELECT DISTINCT r.contact_id AS id FROM {$registre} AND r.contact_id IS NOT NULL", $pr);
        $incertaines = self::tableau("SELECT DISTINCT i.contact_id AS id FROM {$incertain} AND i.contact_id IS NOT NULL", $pi);
        // La même personne sous une autre fiche (même `person_key`) compte aussi, comme dans la colonne « Dernier message ».
        $ids = self::tableau(
            'WITH fiches(id) AS (SELECT unnest(?::bigint[] || ?::bigint[]))
            SELECT id FROM fiches
            UNION
            SELECT j.id FROM contacts c JOIN contacts j ON j.workspace_id = c.workspace_id AND j.person_key = c.person_key AND j.id <> c.id
            WHERE c.workspace_id = ? AND c.id = ANY(?::bigint[] || ?::bigint[])',
            [$directes ?? '{}', $incertaines, $ws, $directes ?? '{}', $incertaines],
        );
        if ($directes !== null) {
            $q->whereRaw('contacts.id = ANY(?::bigint[])', [$ids]);

            return false;
        }
        // Le registre n'a pas d'index par personne : on passe par ses inscriptions, comme le lecteur. `OFFSET 0` : une lecture par l'index pour chaque fiche.
        $servie = static fn (string $fiche): string => "EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = ? AND i.contact_id = {$fiche}
            AND EXISTS (SELECT 1 FROM {$registre} AND r.entreprise_id = i.entreprise_id AND r.inscription_id = i.id OFFSET 0) OFFSET 0)";
        $q->whereRaw(
            ($jamais ? 'NOT ' : '') . '(contacts.id = ANY(?::bigint[]) OR ' . $servie('contacts.id')
                . ' OR EXISTS (SELECT 1 FROM contacts j WHERE j.workspace_id = ? AND j.person_key = contacts.person_key AND j.id <> contacts.id AND ' . $servie('j.id') . ' OFFSET 0))',
            [$ids, $ws, ...$pr, $ws, $ws, ...$pr],
        );

        return self::grande('contacts');
    }

    /**
     * Lit une page ; `$vaste` (rendu par les filtres) : dans un temps borné, car des fiches rares peuvent être loin dans l'ordre de la liste.
     *
     * @template T
     *
     * @param  \Closure(): T  $lire
     * @return T
     */
    public static function lirePage(bool $vaste, \Closure $lire): mixed
    {
        if (! $vaste) {
            return $lire();
        }

        return DB::transaction(static function () use ($lire): mixed {
            $avant = DB::scalar("SELECT current_setting('statement_timeout')");
            DB::select("SELECT set_config('statement_timeout', ?, true)", [self::$delaiPageMs . 'ms']);
            $page = $lire();
            // En cas d'échec, le retour au point de reprise rétablit le délai ; en cas de succès, on le fait ici.
            DB::select("SELECT set_config('statement_timeout', ?, true)", [$avant]);

            return $page;
        });
    }

    private static function grande(string $table): bool
    {
        return (float) DB::scalar('SELECT reltuples FROM pg_class WHERE oid = to_regclass(?)', [$table]) > self::$grandeTable;
    }

    /** @return array{0: string, 1: list<string>} les départs du registre (alias `r`), et les paramètres */
    private static function registre(string $ws, ?string $depuis, ?string $campagne): array
    {
        return [
            "envoi_registre_envois r WHERE r.workspace_id = ? AND r.origine IN ('campagne', 'sequence') AND r.sequence_id IS DISTINCT FROM ?"
                . ($depuis === null ? '' : ' AND r.parti_le >= ?') . ($campagne === null ? '' : ' AND r.campagne_id = ?'),
            array_values(array_filter([$ws, MessageInformation::sequence($ws), $depuis, $campagne], is_string(...))),
        ];
    }

    /** @return array{0: string, 1: list<string>} les inscriptions au sort incertain (alias `i`), et les paramètres */
    private static function incertain(string $ws, ?string $depuis, ?string $campagne): array
    {
        return [
            'envoi_inscriptions i WHERE i.workspace_id = ? AND i.motif_arret = ? AND i.sequence_id <> ?'
                . ($depuis === null ? '' : ' AND COALESCE(i.arretee_le, i.inscrite_le) >= ?')
                . ($campagne === null ? '' : ' AND i.sequence_id IN (SELECT id FROM envoi_sequences WHERE workspace_id = ? AND campagne_id = ?)'),
            array_values(array_filter([$ws, Sequenceur::MOTIF_ISSUE_INCERTAINE, MessageInformation::sequence($ws), $depuis, ...($campagne === null ? [] : [$ws, $campagne])], is_string(...))),
        ];
    }

    /**
     * Les numéros rendus, en un tableau PostgreSQL (jamais des milliers d'objets PHP) ; `null` s'ils sont plus nombreux que {@see $petit}.
     *
     * @param  list<string>  $parametres
     */
    private static function numeros(string $sql, array $parametres): ?string
    {
        $l = DB::selectOne("SELECT count(*) AS n, coalesce(array_agg(t.id ORDER BY t.id), '{}')::text AS ids FROM (SELECT id FROM ({$sql}) s LIMIT " . (self::$petit + 1) . ') t', $parametres);

        return (int) $l->n > self::$petit ? null : (string) $l->ids;
    }

    /** @param  list<string>  $parametres */
    private static function tableau(string $sql, array $parametres): string
    {
        return (string) DB::scalar("SELECT coalesce(array_agg(t.id ORDER BY t.id), '{}')::text FROM ({$sql}) t", $parametres);
    }
}
