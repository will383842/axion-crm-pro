<?php

namespace App\Crm\EspaceApporteur;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-03 — un mot est-il aussi le nom ou le prénom de quelqu'un, sur N'IMPORTE QUELLE fiche de l'espace ? Décision du responsable
 * du projet, pour les seules sociétés dont la boîte au nom de la société passerait pour la sienne ({@see NomsDePersonnes}) :
 * « DUPONT SAS » et `dupont@dupont.example`. LE DOUTE MASQUE : ce qui ne se vérifie pas dans la borne est rendu « connu ».
 *
 * LECTURE SEULE, BORNÉE, sans index nouveau :
 *  - `contacts` (1,3 million de lignes en production), deux lectures indexées par mot :
 *     1. égalité du nom ou du prénom entier : l'index trigrammes sert aussi l'opérateur « = », le seul que la sécurité par ligne
 *        laisse passer (« leakproof ») ; corbeille comprise, écritures usuelles, un accent ou deux ;
 *     2. nom composé : `contacts_recherche_ids`, la recherche de la console, cloisonnée à l'espace et limitée à 50 lignes ;
 *  - personnes, journalistes, professionnels de santé, commerciaux collectés : AUCUN index sur leurs noms. Ils sont lus par
 *    espace, jusqu'à `LIGNES_MAX` ; au-delà, on ne sait pas, donc tout mot est rendu connu.
 *
 * Limites : un nom composé ET accentué, ou un nom composé à la corbeille, sur une AUTRE fiche, n'est pas vu ; les candidats à
 * un emploi (vivier) ne sont pas lus, et la dénomination d'un entrepreneur individuel non plus.
 */
final class NomsConnusDansLEspace
{
    /** Lignes lues par table sans index de nom. */
    public const LIGNES_MAX = 20000;

    /** Mots vérifiés par appel (un lot de 250 fiches) ; les suivants sont rendus connus. Mesuré : 70 ms par mot sur 1,3 million de contacts. */
    public const MOTS_MAX = 12;

    /** Plafond de `contacts_recherche_ids`. */
    private const TROUVES_MAX = 50;

    private const TABLES = ['personnes' => ['first_name', 'last_name'], 'journalists' => ['first_name', 'last_name'], 'health_practitioners' => ['prenom', 'nom'], 'commerciaux_collectes' => ['nom']];

    private const ACCENTS = ['a' => ['à', 'â', 'ä'], 'c' => ['ç'], 'e' => ['é', 'è', 'ê', 'ë'], 'i' => ['î', 'ï'], 'n' => ['ñ'], 'o' => ['ô', 'ö'], 'u' => ['ù', 'û', 'ü'], 'y' => ['ÿ']];

    /** Les accents essayés à deux dans un même nom (« Hélène », « Jérôme ») : les plus courants, pour borner le nombre d'écritures. */
    private const ACCENTS_A_DEUX = ['a' => ['â'], 'c' => ['ç'], 'e' => ['é', 'è'], 'i' => ['î', 'ï'], 'o' => ['ô'], 'u' => ['û']];

    /** La boîte de la société elle-même, là où elle est enregistrée : ce n'est pas quelqu'un. */
    private const BOITE = "(lower(btrim(c.email::text)) = ANY(?::text[]) AND c.metadata ->> 'kind' = 'service' AND COALESCE(btrim(c.first_name), '') = '')";

    /**
     * @param  array<string, list<string>>  $mots  mot (minuscules sans accents) => adresses des boîtes à ne pas compter
     * @return array<string, true> les mots connus, ou invérifiables
     */
    public function parmi(string $workspaceId, array $mots): array
    {
        // Sous trois lettres, aucun trigramme ne s'extrait : invérifiable.
        $connus = array_fill_keys(array_filter(array_map('strval', array_keys($mots)), static fn (string $m): bool => strlen($m) < 3), true);
        $connus += array_fill_keys(array_slice(array_map('strval', array_keys(array_diff_key($mots, $connus))), self::MOTS_MAX), true);
        foreach (self::TABLES as $table => $colonnes) {
            $connus += $this->dansUneTable($workspaceId, $table, $colonnes, array_map('strval', array_keys(array_diff_key($mots, $connus))));
        }
        foreach (array_diff_key($mots, $connus) as $mot => $boites) {
            [$sql, $valeurs] = self::requeteExacte($workspaceId, (string) $mot, $boites);
            if ((bool) DB::selectOne($sql, $valeurs)->connu || $this->dansUnNomCompose($workspaceId, (string) $mot, $boites)) {
                $connus[(string) $mot] = true;
            }
        }

        return $connus;
    }

    /**
     * @param  list<string>  $colonnes
     * @param  list<string>  $mots
     * @return array<string, true>
     */
    private function dansUneTable(string $workspaceId, string $table, array $colonnes, array $mots): array
    {
        if ($mots === []) {
            return [];
        }
        $texte = "' ' || regexp_replace(lower(unaccent(concat_ws(' ', " . implode(', ', $colonnes) . "))), '[^a-z]+', ' ', 'g') || ' '";
        $lu = DB::selectOne("SELECT count(*) AS lignes, array_to_json(array_agg(DISTINCT x.t) FILTER (WHERE x.t ~ ?)) AS noms
            FROM (SELECT {$texte} AS t FROM {$table} WHERE workspace_id = ? LIMIT " . (self::LIGNES_MAX + 1) . ') x', [' (' . implode('|', $mots) . ') ', $workspaceId]);
        $noms = implode(' ', array_filter((array) json_decode((string) $lu->noms, true), is_string(...)));

        return array_fill_keys((int) $lu->lignes > self::LIGNES_MAX ? $mots : array_filter($mots, static fn (string $m): bool => str_contains($noms, " {$m} ")), true);
    }

    /**
     * Le nom ou le prénom ENTIER d'un contact. Une recherche PAR ÉCRITURE et par colonne (`OFFSET 0` : aucune ne se fond dans une
     * autre) : avec toutes les écritures dans une seule condition, PostgreSQL abandonne l'index et parcourt toute la table.
     *
     * @param  list<string>  $boites
     * @return array{string, list<string>}
     */
    public static function requeteExacte(string $workspaceId, string $mot, array $boites): array
    {
        $ecritures = self::tableau(self::ecritures($mot));

        $lire = static fn (string $colonne): string => "SELECT c.* FROM unnest(?::text[]) AS e(nom) CROSS JOIN LATERAL (SELECT email, metadata, first_name FROM contacts WHERE workspace_id = ? AND {$colonne} = e.nom OFFSET 0) c";

        return ['SELECT EXISTS (SELECT 1 FROM (' . $lire('last_name') . ' UNION ALL ' . $lire('first_name') . ') c WHERE ' . self::BOITE . ' IS NOT TRUE) AS connu',
            [$ecritures, $workspaceId, $ecritures, $workspaceId, self::tableau($boites)]];
    }

    /** @param  list<string>  $boites */
    private function dansUnNomCompose(string $workspaceId, string $mot, array $boites): bool
    {
        $lignes = DB::select('SELECT c.first_name AS prenom, c.last_name AS nom, c.discovery_source AS origine, ' . self::BOITE . ' IS TRUE AS boite'
            . ' FROM public.contacts_recherche_ids(?::uuid, ?, ?) AS t(id) JOIN contacts c ON c.id = t.id WHERE c.workspace_id = ?', [self::tableau($boites), $workspaceId, $mot, self::TROUVES_MAX, $workspaceId]);
        // La fonction rend aussi des débuts d'adresse, mais seulement après tous les noms.
        $porteurs = array_filter($lignes, static fn (stdClass $l): bool => stripos("{$l->prenom} {$l->nom}", $mot) !== false);
        if (count($porteurs) >= self::TROUVES_MAX) {
            return true;
        }
        foreach ($lignes as $l) {
            $nom = NomsDePersonnes::mots("{$l->prenom} {$l->nom}");
            // Un nom fabriqué depuis une adresse peut coller le prénom et le nom.
            if (! $l->boite && ($l->origine === NomsDePersonnes::ORIGINE_FABRIQUEE ? str_contains($nom, $mot) : str_contains(" {$nom} ", " {$mot} "))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> le mot sous ses écritures usuelles : « Lefevre », « LEFEVRE », « Lefèvre », « LEFÈVRE »… */
    private static function ecritures(string $mot): array
    {
        $formes = [$mot];
        $lettres = str_split($mot);
        foreach ($lettres as $i => $lettre) {
            foreach (self::ACCENTS[$lettre] ?? [] as $accent) {
                $formes[] = implode('', array_replace($lettres, [$i => $accent]));
            }
            foreach (self::ACCENTS_A_DEUX[$lettre] ?? [] as $accent) {
                foreach (array_slice($lettres, $i + 1, null, true) as $j => $suivante) {
                    foreach (self::ACCENTS_A_DEUX[$suivante] ?? [] as $second) {
                        $formes[] = implode('', array_replace($lettres, [$i => $accent, $j => $second]));
                    }
                }
            }
        }

        return array_values(array_unique([...$formes, ...array_map(mb_strtoupper(...), $formes), ...array_map(static fn (string $f): string => mb_convert_case($f, MB_CASE_TITLE), $formes)]));
    }

    /** @param  list<string>  $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (string $v): string => '"' . addcslashes($v, '"\\') . '"', $valeurs)) . '}';
    }
}
