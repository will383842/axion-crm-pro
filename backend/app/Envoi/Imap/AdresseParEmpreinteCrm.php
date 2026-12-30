<?php

namespace App\Envoi\Imap;

use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;

/**
 * Retrouve l'adresse d'un destinataire à partir de son EMPREINTE (SHA-256 de l'adresse en minuscules), dans les
 * contacts de l'espace, à défaut dans les fiches entreprises écrites à leur adresse générale, sans contact. Lecture seule ; l'adresse reste en mémoire (jamais journalisée). Introuvable => null :
 * le retour reste « à rattacher » (revue humaine), jamais d'effet deviné.
 *
 * D1 — UNE SEULE empreinte : `ListeSuppression::empreinte()` (PHP) fait foi. La base ne sert qu'à PRÉ-SÉLECTIONNER
 * des candidats par un index d'expression (`idx_contacts_empreinte_email`, migration 2026_12_02_000200) ; chaque
 * candidat est ensuite RECALCULÉ en PHP et n'est renvoyé que si l'empreinte est identique. Le calcul SQL retire les
 * mêmes blancs que `trim()` (espace, tabulation, saut de ligne, retour chariot, tabulation verticale) : avant, un
 * `btrim()` sans liste n'ôtait que l'espace et une adresse saisie avec une tabulation restait introuvable.
 * Limite connue : les majuscules NON ASCII ne sont pliées par `lower()` que selon la locale de la base ; en cas
 * d'écart, l'adresse n'est pas trouvée (retour « à rattacher »), jamais une mauvaise adresse.
 */
final class AdresseParEmpreinteCrm
{
    private const MAX_CANDIDATS = 20;

    /**
     * Expression SQL de l'empreinte, IDENTIQUE à celle de l'index (même texte, sinon l'index ne sert plus).
     * La fonction `empreinte_adresse_sql` (migration 2026_12_02_000200, IMMUTABLE : `convert_to` ne l'est pas, il
     * faut l'envelopper pour indexer) retire les mêmes blancs que `trim()` de PHP (espace, \t, \n, \r, \x0B ;
     * pas l'octet nul que PostgreSQL refuse), passe en minuscules et prend le SHA-256 de l'UTF-8.
     */
    public const EXPRESSION_SQL = 'public.empreinte_adresse_sql(email::text)';

    /** Requête à deux paramètres : (espace, empreinte). */
    public static function requeteSql(): string
    {
        return 'SELECT email FROM contacts WHERE workspace_id = ? AND deleted_at IS NULL AND email IS NOT NULL AND '
            . self::EXPRESSION_SQL . ' = ? ORDER BY id LIMIT ' . self::MAX_CANDIDATS;
    }

    public static function trouver(string $workspaceId, string $empreinte): ?string
    {
        return self::premiere(self::requeteSql(), $workspaceId, $empreinte)
            ?? self::adressesGenerales($workspaceId, [$empreinte], true)[$empreinte] ?? null;
    }

    /**
     * `trouver` pour plusieurs empreintes, en une requête.
     *
     * @param  list<string>  $empreintes
     * @return array<string, string> empreinte => adresse, absente si introuvable
     */
    public static function trouverLot(string $workspaceId, array $empreintes): array
    {
        $trouvees = self::premieres(self::requeteSql(), $workspaceId, $empreintes);

        return $trouvees + self::adressesGenerales($workspaceId, array_values(array_diff($empreintes, array_keys($trouvees))), false);
    }

    /**
     * Même recherche dans la corbeille de la console, pour REFUSER seulement (jamais pour écrire) : le prédicat est celui de
     * `idx_contacts_corbeille_console`, mot pour mot. Les fiches écartées autrement (fusion, nettoyage) n'ont pas d'index : non cherchées.
     *
     * @param  list<string>  $empreintes
     * @return array<string, string> empreinte => adresse, absente si introuvable
     */
    public static function trouverEnCorbeilleLot(string $workspaceId, array $empreintes): array
    {
        return self::premieres("SELECT email FROM contacts WHERE workspace_id = ? AND deleted_at IS NOT NULL AND metadata ?? 'retire_console_le' AND email IS NOT NULL AND "
            . self::EXPRESSION_SQL . ' = ? ORDER BY id LIMIT ' . self::MAX_CANDIDATS, $workspaceId, $empreintes);
    }

    /**
     * Toutes les fiches qui portent chacune de ces adresses, vivantes ou dans la corbeille de la console, pour REFUSER seulement. Mêmes index que ci-dessus.
     *
     * @param  list<string>  $empreintes
     * @return array<string, list<int>> empreinte => fiches, absente s'il n'y en a pas
     */
    public static function fichesLot(string $workspaceId, array $empreintes): array
    {
        $commun = 'SELECT id FROM contacts WHERE workspace_id = ? AND email IS NOT NULL AND ' . self::EXPRESSION_SQL . ' = ? AND ';
        $fiches = [];
        foreach (self::pourChacune("{$commun} deleted_at IS NULL UNION ALL {$commun} deleted_at IS NOT NULL AND metadata ?? 'retire_console_le'", $workspaceId, $empreintes) as $l) {
            $fiches[(string) $l->empreinte][] = (int) $l->id;
        }

        return $fiches;
    }

    /**
     * L'adresse générale d'une fiche entreprise à qui un message SANS contact a été préparé : aucun contact ne la porte, et sans elle un refus,
     * une réponse ou un rebond ne serait rattaché à personne. Lue par l'index des adresses générales (`repli_generique`), donc peu de lignes.
     *
     * @param  list<string>  $empreintes
     * @param  bool  $corbeille  fiche retirée ou fusionnée comprise : pour rattacher ce qui revient
     * @return array<string, string> empreinte => adresse
     */
    private static function adressesGenerales(string $workspaceId, array $empreintes, bool $corbeille): array
    {
        $trouvees = [];
        foreach ($empreintes === [] ? [] : DB::select(
            'SELECT i.empreinte_adresse::text AS empreinte, o.email_generic::text AS email FROM envoi_inscriptions i
               JOIN companies o ON o.workspace_id = i.workspace_id AND o.id = i.entreprise_id AND o.email_generic IS NOT NULL' . ($corbeille ? '' : ' AND o.deleted_at IS NULL') . '
              WHERE i.workspace_id = ? AND i.repli_generique AND i.contact_id IS NULL AND i.empreinte_adresse::text = ANY(?::text[]) ORDER BY i.entreprise_id',
            [$workspaceId, '{' . implode(',', $empreintes) . '}'],
        ) as $l) {
            if (ListeSuppression::empreinte((string) $l->email) === $l->empreinte) { // la fonction PHP fait foi
                $trouvees[(string) $l->empreinte] ??= trim((string) $l->email);
            }
        }

        return $trouvees;
    }

    private static function premiere(string $sql, string $workspaceId, string $empreinte): ?string
    {
        foreach (DB::select($sql, [$workspaceId, $empreinte]) as $ligne) {
            $adresse = (string) $ligne->email;
            if (ListeSuppression::empreinte($adresse) === $empreinte) { // la fonction PHP fait foi
                return $adresse;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $empreintes
     * @return array<string, string> la première adresse que PHP reconnaît, par empreinte
     */
    private static function premieres(string $sql, string $workspaceId, array $empreintes): array
    {
        $trouvees = [];
        foreach (self::pourChacune($sql, $workspaceId, $empreintes) as $ligne) {
            $adresse = (string) $ligne->email;
            if (ListeSuppression::empreinte($adresse) === $ligne->empreinte) { // la fonction PHP fait foi
                $trouvees[(string) $ligne->empreinte] ??= $adresse;
            }
        }

        return $trouvees;
    }

    /**
     * La même recherche pour chaque empreinte. Le `ORDER BY` et le `LIMIT` d'une recherche restent les siens.
     *
     * @param  string  $sql  un ou plusieurs couples de paramètres (espace, empreinte)
     * @param  list<string>  $empreintes
     * @return list<\stdClass> les lignes de la recherche, avec leur `empreinte`
     */
    private static function pourChacune(string $sql, string $workspaceId, array $empreintes): array
    {
        if ($empreintes === []) {
            return [];
        }
        $sql = str_replace(['workspace_id = ?', self::EXPRESSION_SQL . ' = ?'], ['workspace_id = :ws', self::EXPRESSION_SQL . ' = v.empreinte'], $sql);

        return array_values(DB::select("SELECT v.empreinte, x.* FROM unnest(CAST(:empreintes AS text[])) WITH ORDINALITY AS v(empreinte, rang) CROSS JOIN LATERAL (SELECT y.*, row_number() OVER () AS place FROM ({$sql}) y) x ORDER BY v.rang, x.place", ['ws' => $workspaceId, 'empreintes' => '{' . implode(',', $empreintes) . '}']));
    }
}
