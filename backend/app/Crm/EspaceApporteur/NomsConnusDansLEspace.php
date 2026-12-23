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
 *        laisse passer (« leakproof ») ; corbeille comprise, écritures usuelles : un accent ou deux, une ligature, une ou deux
 *        particules séparées par une espace, un tiret ou une apostrophe (« Legall » trouve « LE GALL ») ;
 *     2. nom composé : `contacts_recherche_ids`, la recherche de la console, cloisonnée à l'espace et limitée à 50 lignes ;
 *        pour le mot et pour chacune de ses formes à particule séparée ;
 *  - personnes, journalistes, professionnels de santé, commerciaux collectés : AUCUN index sur leurs noms. Ils sont lus par
 *    espace, jusqu'à `LIGNES_MAX` ; au-delà, on ne sait pas, donc tout mot est rendu connu.
 *
 * NOMBRE DE LECTURES BORNÉ, par mot (`ECRITURES_MAX`) et par appel (`ECRITURES_PAR_APPEL_MAX`, `RECHERCHES_PAR_APPEL_MAX`).
 *
 * Limites, sur une AUTRE fiche, dans `contacts` : trois accents, ou deux accents après une particule séparée ; un nom composé ET
 * accentué ; un nom composé à la corbeille. Et partout : les candidats à un emploi (vivier) ne sont pas lus, ni la dénomination
 * d'un entrepreneur individuel.
 */
final class NomsConnusDansLEspace
{
    /** Lignes lues par table sans index de nom. */
    public const LIGNES_MAX = 20000;

    /** Mots vérifiés par appel (un lot de 250 fiches) ; les suivants sont rendus connus. Mesuré sur 1,3 million de contacts fictifs : 10 à 250 ms par mot. */
    public const MOTS_MAX = 12;

    /** Plafond de `contacts_recherche_ids`. */
    private const TROUVES_MAX = 50;

    private const TABLES = ['personnes' => ['first_name', 'last_name'], 'journalists' => ['first_name', 'last_name'], 'health_practitioners' => ['prenom', 'nom'], 'commerciaux_collectes' => ['nom']];

    /** Écritures d'un même mot cherchées par égalité ; au-delà (un nom collé très long), le mot est rendu connu sans être cherché. */
    public const ECRITURES_MAX = 1200;

    /** Écritures cherchées par appel, tous mots compris ; les mots suivants sont rendus connus. Une écriture = deux lectures d'index (nom, prénom). */
    public const ECRITURES_PAR_APPEL_MAX = 3000;

    /** Requêtes sur `contacts` par appel : une par mot pour les écritures, puis une par forme cherchée dans un nom composé. */
    public const RECHERCHES_PAR_APPEL_MAX = 100;

    private const ACCENTS = ['a' => ['à', 'â', 'ä', 'á', 'ã', 'å'], 'c' => ['ç'], 'e' => ['é', 'è', 'ê', 'ë'], 'i' => ['î', 'ï', 'í', 'ì'], 'n' => ['ñ'],
        'o' => ['ô', 'ö', 'ó', 'ò', 'õ', 'ø'], 'u' => ['ù', 'û', 'ü', 'ú'], 'y' => ['ÿ', 'ý']];

    /** Les accents essayés à deux dans un même nom (« Hélène », « Jérôme ») : les plus courants, pour borner le nombre d'écritures. */
    private const ACCENTS_A_DEUX = ['a' => ['â'], 'c' => ['ç'], 'e' => ['é', 'è'], 'i' => ['î', 'ï'], 'o' => ['ô'], 'u' => ['û']];

    /** À deux aussi, en espagnol et en portugais (« Núñez », « Conceição ») : l'un des deux est « ñ », « ão », « ãe » ou « õe ». */
    private const ACCENTS_IBERIQUES = ['a' => ['á', 'â'], 'c' => ['ç'], 'e' => ['é', 'ê'], 'i' => ['í'], 'o' => ['ó', 'ô'], 'u' => ['ú']];

    private const LIGATURES = ['oe' => 'œ', 'ae' => 'æ'];

    /** Débuts de nom que l'on écrit collés ou séparés : « Legall » et « Le Gall », « Dangelo » et « D'Angelo ». */
    private const PARTICULES = ['le', 'la', 'les', 'de', 'du', 'des', 'del', 'della', 'dello', 'degli', 'delle', 'dalla', 'di', 'da', 'do', 'dos', 'das', 'den', 'der', 'van', 'von', 'ter', 'ten',
        'ben', 'bin', 'ibn', 'el', 'al', 'lo', 'los', 'las', 'mac', 'mc', 'san', 'saint', 'sainte', 'st', 'ste'];

    /** Suivis d'une apostrophe, et de la lettre qui l'appelle : « D'Angelo », « L'Hermite », « N'Diaye », « M'Barek », « O'Brien ». */
    private const ELISIONS = '/^(?:[dl](?=[aeiouyh])|[mn](?=[^aeiouy])|o(?=[^aeiouy]))/';

    private const SEPARATEURS = [' ', '-'];

    private const APOSTROPHES = ["'", '’'];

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
        [$resteEcritures, $resteRecherches] = [self::ECRITURES_PAR_APPEL_MAX, self::RECHERCHES_PAR_APPEL_MAX];
        foreach (array_diff_key($mots, $connus) as $mot => $boites) {
            $ecritures = self::ecritures((string) $mot);
            $termes = self::termes((string) $mot);
            if ($ecritures === null || count($ecritures) > $resteEcritures || count($termes) + 1 > $resteRecherches) {
                $connus[(string) $mot] = true;

                continue;
            }
            $resteEcritures -= count($ecritures);
            $resteRecherches -= count($termes) + 1;
            [$sql, $valeurs] = self::requeteExacte($workspaceId, $ecritures, $boites);
            if ((bool) DB::selectOne($sql, $valeurs)->connu || $this->dansUnNomCompose($workspaceId, $termes, $boites)) {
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
        // Une espace permise entre deux lettres : « le gall » et « d angelo » se lisent aussi « legall » et « dangelo ».
        $motifs = array_combine($mots, array_map(static fn (string $m): string => implode(' ?', str_split($m)), $mots));
        $lu = DB::selectOne("SELECT count(*) AS lignes, array_to_json(array_agg(DISTINCT x.t) FILTER (WHERE x.t ~ ?)) AS noms
            FROM (SELECT {$texte} AS t FROM {$table} WHERE workspace_id = ? LIMIT " . (self::LIGNES_MAX + 1) . ') x', [' (' . implode('|', $motifs) . ') ', $workspaceId]);
        $noms = implode('|', array_filter((array) json_decode((string) $lu->noms, true), is_string(...)));

        return array_fill_keys((int) $lu->lignes > self::LIGNES_MAX ? $mots : array_keys(array_filter($motifs, static fn (string $m): bool => preg_match("/ {$m} /", $noms) === 1)), true);
    }

    /**
     * Le nom ou le prénom ENTIER d'un contact. Une recherche PAR ÉCRITURE et par colonne (`OFFSET 0` : aucune ne se fond dans une
     * autre) : avec toutes les écritures dans une seule condition, PostgreSQL abandonne l'index et parcourt toute la table.
     *
     * @param  list<string>  $ecritures
     * @param  list<string>  $boites
     * @return array{string, list<string>}
     */
    public static function requeteExacte(string $workspaceId, array $ecritures, array $boites): array
    {
        $ecritures = self::tableau($ecritures);

        $lire = static fn (string $colonne): string => "SELECT c.* FROM unnest(?::text[]) AS e(nom) CROSS JOIN LATERAL (SELECT email, metadata, first_name FROM contacts WHERE workspace_id = ? AND {$colonne} = e.nom OFFSET 0) c";

        return ['SELECT EXISTS (SELECT 1 FROM (' . $lire('last_name') . ' UNION ALL ' . $lire('first_name') . ') c WHERE ' . self::BOITE . ' IS NOT TRUE) AS connu',
            [$ecritures, $workspaceId, $ecritures, $workspaceId, self::tableau($boites)]];
    }

    /**
     * Le mot dans un nom composé, collé ou avec sa particule séparée (« Le Gall-Fictivon »).
     *
     * @param  list<string>  $termes
     * @param  list<string>  $boites
     */
    private function dansUnNomCompose(string $workspaceId, array $termes, array $boites): bool
    {
        foreach ($termes as $terme) {
            $lignes = DB::select('SELECT c.first_name AS prenom, c.last_name AS nom, c.discovery_source AS origine, ' . self::BOITE . ' IS TRUE AS boite'
                . ' FROM public.contacts_recherche_ids(?::uuid, ?, ?) AS t(id) JOIN contacts c ON c.id = t.id WHERE c.workspace_id = ?', [self::tableau($boites), $workspaceId, $terme, self::TROUVES_MAX, $workspaceId]);
            // La fonction rend aussi des débuts d'adresse, mais seulement après tous les noms.
            $porteurs = array_filter($lignes, static fn (stdClass $l): bool => stripos("{$l->prenom} {$l->nom}", $terme) !== false);
            if (count($porteurs) >= self::TROUVES_MAX) {
                return true;
            }
            $cherche = NomsDePersonnes::mots($terme);
            foreach ($lignes as $l) {
                $nom = NomsDePersonnes::mots("{$l->prenom} {$l->nom}");
                // Un nom fabriqué depuis une adresse peut coller le prénom et le nom.
                if (! $l->boite && ($l->origine === NomsDePersonnes::ORIGINE_FABRIQUEE ? str_contains($nom, $cherche) : str_contains(" {$nom} ", " {$cherche} "))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> le mot, puis ses formes à particule séparée, sans accent : la recherche ignore déjà les capitales */
    private static function termes(string $mot): array
    {
        $termes = [$mot];
        foreach (self::coupes($mot) as [$debuts, $reste]) {
            foreach ($debuts as $debut) {
                $termes[] = $debut . $reste;
            }
        }

        return $termes;
    }

    /**
     * Le mot sous ses écritures usuelles : « Lefevre », « LEFEVRE », « Lefèvre », « LEFÈVRE »… et, s'il commence par une particule,
     * « Le Fèvre », « LE-FEVRE », « le Fèvre »…
     *
     * @return list<string>|null null : plus de `ECRITURES_MAX`, invérifiable
     */
    public static function ecritures(string $mot): ?array
    {
        $formes = [];
        foreach (self::accentuations($mot) as $forme) {
            array_push($formes, $forme, mb_strtoupper($forme), mb_convert_case($forme, MB_CASE_TITLE));
            if (count($formes) > 3 * self::ECRITURES_MAX) {
                return null;
            }
        }
        foreach (self::coupes($mot) as [$debuts, $reste]) {
            foreach (self::accentuations($reste, false) as $forme) {
                [$capitales, $titre] = [mb_strtoupper($forme), mb_convert_case($forme, MB_CASE_TITLE)];
                foreach ($debuts as $debut) {
                    $majuscule = ucwords($debut, " -'");
                    array_push($formes, strtoupper($debut) . $capitales, $majuscule . $titre, $debut . $titre, $majuscule . $capitales);
                }
                if (count($formes) > 3 * self::ECRITURES_MAX) {
                    return null;
                }
            }
        }
        $formes = array_values(array_unique($formes));

        return count($formes) > self::ECRITURES_MAX ? null : $formes;
    }

    /** @return iterable<string> le mot sans accent, avec un accent, avec deux si demandé ; et avec sa ligature (« Lecœur ») */
    private static function accentuations(string $mot, bool $aDeux = true): iterable
    {
        foreach (array_unique([$mot, strtr($mot, self::LIGATURES)]) as $base) {
            yield $base;
            $lettres = mb_str_split($base);
            foreach ($lettres as $i => $lettre) {
                foreach (self::ACCENTS[$lettre] ?? [] as $accent) {
                    yield implode('', array_replace($lettres, [$i => $accent]));
                }
                foreach ($aDeux ? array_slice($lettres, $i + 1, null, true) : [] as $j => $suivante) {
                    foreach (self::paires($lettre, $lettres[$i + 1], $suivante, $lettres[$j + 1] ?? '') as [$premier, $second]) {
                        yield implode('', array_replace($lettres, [$i => $premier, $j => $second]));
                    }
                }
            }
        }
    }

    /** @return iterable<array{string, string}> les accents à mettre ensemble sur deux lettres, dont on donne aussi la voisine de droite */
    private static function paires(string $a, string $apresA, string $b, string $apresB): iterable
    {
        foreach (self::ACCENTS_A_DEUX[$a] ?? [] as $premier) {
            foreach (self::ACCENTS_A_DEUX[$b] ?? [] as $second) {
                yield [$premier, $second];
            }
        }
        $tilde = static fn (string $lettre, string $apres): ?string => match (true) {
            $lettre === 'n' => 'ñ',
            $lettre === 'a' && in_array($apres, ['o', 'e'], true) => 'ã',
            $lettre === 'o' && $apres === 'e' => 'õ',
            default => null,
        };
        foreach (($tilde($b, $apresB) === null ? [] : self::ACCENTS_IBERIQUES[$a] ?? []) as $premier) {
            yield [$premier, (string) $tilde($b, $apresB)];
        }
        foreach (($tilde($a, $apresA) === null ? [] : self::ACCENTS_IBERIQUES[$b] ?? []) as $second) {
            yield [(string) $tilde($a, $apresA), $second];
        }
    }

    /** @return list<array{list<string>, string}> [« de la », « de-la-»…], reste du nom : une ou deux particules de tête, deux lettres au moins ensuite */
    private static function coupes(string $mot): array
    {
        $coupes = [];
        foreach (self::debuts($mot) as $premiere) {
            $reste = substr($mot, strlen($premiere));
            $coupes[] = [self::separees('', $premiere), $reste];
            foreach (self::debuts($reste) as $seconde) {
                $coupes[] = [self::separees($premiere, $seconde), substr($reste, strlen($seconde))];
            }
        }

        return $coupes;
    }

    /** @return list<string> « de la », « de-la- » ; « de l », « de-l- », « de l' » : une seule lettre appelle aussi l'apostrophe */
    private static function separees(string $premiere, string $derniere): array
    {
        return array_map(static fn (string $s): string => ($premiere === '' ? '' : $premiere . ($s === '-' ? '-' : ' ')) . $derniere . $s, strlen($derniere) > 1 ? self::SEPARATEURS : [...self::SEPARATEURS, ...self::APOSTROPHES]);
    }

    /** @return list<string> */
    private static function debuts(string $mot): array
    {
        $debuts = array_filter(self::PARTICULES, static fn (string $p): bool => str_starts_with($mot, $p));
        if (preg_match(self::ELISIONS, $mot, $m) === 1) {
            $debuts[] = $m[0];
        }

        return array_values(array_filter($debuts, static fn (string $p): bool => strlen($mot) >= strlen($p) + 2));
    }

    /** @param  list<string>  $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (string $v): string => '"' . addcslashes($v, '"\\') . '"', $valeurs)) . '}';
    }
}
