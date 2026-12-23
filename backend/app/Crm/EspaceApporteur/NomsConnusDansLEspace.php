<?php

namespace App\Crm\EspaceApporteur;

use Illuminate\Support\Facades\DB;
use Normalizer;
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
 *        pour le mot et pour chacune de ses formes à particule séparée, sans regarder comment les particules sont écrites entre elles ;
 *  - personnes, journalistes, professionnels de santé, commerciaux collectés : AUCUN index sur leurs noms. Ils sont lus par
 *    espace, jusqu'à `LIGNES_MAX` ; au-delà, on ne sait pas, donc tout mot est rendu connu.
 *
 * NOMBRE DE LECTURES BORNÉ, par mot (`ECRITURES_MAX`) et par appel (`ECRITURES_PAR_APPEL_MAX`, `RECHERCHES_PAR_APPEL_MAX`).
 *
 * La particule compte aussi dans la SOCIÉTÉ : « LE GALL TRANSPORT » cherche « legall » ({@see self::formesCollees()}).
 *
 * Limites, sur une AUTRE fiche, dans `contacts` : trois accents, ou deux accents après une particule séparée ; un nom composé ET
 * accentué ; un nom composé à la corbeille ; et, accentués ou à la corbeille, « D' Angelo » (apostrophe puis espace), « De La-Tour »
 * et « Dela Tour ». Accents décomposés (lettre puis signe) : un seul, dans un nom écrit d'un bloc et assez court. Et partout : trois
 * particules ; une particule absente de `PARTICULES` ; un nom soudé au mot suivant (« LEGALLTRANSPORT ») ; les candidats à un emploi
 * (vivier) ne sont pas lus, ni la dénomination d'un entrepreneur individuel.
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

    private const ACCENTS = ['a' => ['à', 'â', 'ä', 'á', 'ã', 'å'], 'c' => ['ç', 'ć', 'č'], 'e' => ['é', 'è', 'ê', 'ë'], 'g' => ['ğ'], 'i' => ['î', 'ï', 'í', 'ì', 'ı', 'İ'], 'l' => ['ł'], 'n' => ['ñ', 'ń'],
        'o' => ['ô', 'ö', 'ó', 'ò', 'õ', 'ø'], 's' => ['ş', 'š'], 'u' => ['ù', 'û', 'ü', 'ú'], 'y' => ['ÿ', 'ý'], 'z' => ['ž']];

    /** Les accents essayés à deux dans un même nom (« Hélène », « Jérôme ») : les plus courants, pour borner le nombre d'écritures. */
    private const ACCENTS_A_DEUX = ['a' => ['â'], 'c' => ['ç'], 'e' => ['é', 'è'], 'i' => ['î', 'ï'], 'o' => ['ô'], 'u' => ['û']];

    /** À deux aussi, en espagnol et en portugais (« Núñez », « Conceição ») : l'un des deux est « ñ », « ão », « ãe » ou « õe ». */
    private const ACCENTS_IBERIQUES = ['a' => ['á', 'â'], 'c' => ['ç'], 'e' => ['é', 'ê'], 'i' => ['í'], 'o' => ['ó', 'ô'], 'u' => ['ú']];

    /** À deux encore, en turc et dans les langues slaves : « Öztürk », « Gülsöz », « Yıldız », « Şahin » en capitales, « Kovačević ». */
    private const PAIRES = [['ö', 'ü'], ['ü', 'ö'], ['ı', 'ı'], ['ş', 'İ'], ['č', 'ć']];

    private const LIGATURES = ['oe' => 'œ', 'ae' => 'æ'];

    /** Débuts de nom que l'on écrit collés ou séparés : « Legall » et « Le Gall », « Dangelo » et « D'Angelo ». */
    private const PARTICULES = ['ait', 'abd', 'abou', 'dell', 'dall', 'dal', 'dei', 'le', 'la', 'les', 'de', 'du', 'des', 'del', 'della', 'dello', 'degli', 'delle', 'dalla', 'di', 'da', 'do', 'dos', 'das', 'den', 'der', 'van', 'von', 'ter', 'ten',
        'ben', 'bin', 'ibn', 'el', 'al', 'lo', 'los', 'las', 'mac', 'mc', 'san', 'saint', 'sainte', 'st', 'ste'];

    /** Particules qui portent souvent un accent, et celles qui appellent une apostrophe comme une lettre seule (« Dell'Orto »). */
    private const PARTICULES_ACCENTUEES = ['ait' => 'aït'];

    private const PARTICULES_ELIDEES = ['dell', 'dall'];

    /** Deux particules que l'on trouve soudées dans le nom d'une société : « DELA TOUR », « VANDER MEER ». */
    private const PARTICULES_SOUDEES = ['dela', 'delas', 'vande', 'vanden', 'vander'];

    /** Jamais un nom à elles seules après une autre particule (« DE LA … »), sauf après un article (« LE DU »). */
    private const LIAISONS = ['le', 'la', 'les', 'de', 'du', 'des', 'del', 'della', 'dello', 'degli', 'delle', 'dell', 'dall', 'dal', 'dalla', 'dei', 'di', 'da', 'do', 'dos', 'das', 'den', 'der', 'el', 'al', 'los', 'las'];

    private const ARTICLES = ['le', 'la', 'les'];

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
            if ((bool) DB::selectOne($sql, $valeurs)->connu || $this->dansUnNomCompose($workspaceId, (string) $mot, $termes, $boites)) {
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
        $motifs = array_combine($mots, array_map(self::motif(...), $mots));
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

    /** Une espace permise entre deux lettres : « le gall » et « d angelo » se lisent aussi « legall » et « dangelo ». */
    private static function motif(string $mot): string
    {
        return implode(' ?', str_split($mot));
    }

    /**
     * Le mot dans un nom composé, collé ou avec sa particule séparée (« Le Gall-Fictivon »).
     *
     * @param  list<string>  $termes
     * @param  list<string>  $boites
     */
    private function dansUnNomCompose(string $workspaceId, string $mot, array $termes, array $boites): bool
    {
        $motif = self::motif($mot);
        foreach ($termes as $terme) {
            $lignes = DB::select('SELECT c.first_name AS prenom, c.last_name AS nom, c.discovery_source AS origine, ' . self::BOITE . ' IS TRUE AS boite'
                . ' FROM public.contacts_recherche_ids(?::uuid, ?, ?) AS t(id) JOIN contacts c ON c.id = t.id WHERE c.workspace_id = ?', [self::tableau($boites), $workspaceId, $terme, self::TROUVES_MAX, $workspaceId]);
            // La fonction rend aussi des débuts d'adresse, mais seulement après tous les noms.
            $porteurs = array_filter($lignes, static fn (stdClass $l): bool => stripos("{$l->prenom} {$l->nom}", $terme) !== false);
            if (count($porteurs) >= self::TROUVES_MAX) {
                return true;
            }
            foreach ($lignes as $l) {
                $nom = NomsDePersonnes::mots("{$l->prenom} {$l->nom}");
                // Un nom fabriqué depuis une adresse peut coller le prénom et le nom.
                if (! $l->boite && preg_match($l->origine === NomsDePersonnes::ORIGINE_FABRIQUEE ? "/{$motif}/" : "/ {$motif} /", " {$nom} ") === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Les noms à particule d'une société, collés : « le gall transport » donne « legall », « de la tour immo » donne « delatour » et
     * « latour ». Une ou deux particules (ou une élision), puis un mot ; où que ce soit dans la dénomination.
     *
     * @param  list<string>  $mots
     * @return list<string>
     */
    public static function formesCollees(array $mots): array
    {
        $formes = [];
        foreach ($mots as $i => $premier) {
            [$second, $troisieme] = [$mots[$i + 1] ?? '', $mots[$i + 2] ?? ''];
            if (! self::introduit($premier, $second)) {
                continue;
            }
            $double = self::introduit($second, $troisieme);
            if (strlen($second) >= 2 && (! $double || in_array($premier, self::ARTICLES, true) || ! in_array($second, self::LIAISONS, true))) {
                $formes[] = $premier . $second;
            }
            if ($double) {
                $formes[] = $premier . $second . $troisieme;
            }
        }

        return $formes;
    }

    private static function introduit(string $mot, string $suivant): bool
    {
        return $suivant !== '' && (in_array($mot, self::PARTICULES, true) || in_array($mot, self::PARTICULES_SOUDEES, true)
            || (strlen($mot) === 1 && preg_match(self::ELISIONS, $mot . $suivant) === 1));
    }

    /**
     * Le mot, puis ses formes à particule séparée, sans accent : la recherche ignore déjà les capitales. De deux particules, seule la
     * dernière est écrite : « la tour » se lit dans « De La Tour », « De-La Tour » et « Dela Tour », et le nom entier est jugé ensuite.
     *
     * @return list<string>
     */
    private static function termes(string $mot): array
    {
        $termes = [$mot];
        foreach (self::coupes($mot) as [, $derniere, $reste]) {
            foreach (self::separees('', $derniere) as $debut) {
                array_push($termes, $debut . $reste, ...(self::elidee($derniere) && ! in_array(substr($debut, -1), self::SEPARATEURS, true) ? ["{$debut} {$reste}"] : []));
            }
        }

        return array_values(array_unique($termes));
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
        foreach (self::coupes($mot) as [$premiere, $derniere, $reste]) {
            $debuts = self::separees($premiere, $derniere);
            foreach (self::accentuations($reste, false) as $forme) {
                [$capitales, $titre] = [mb_strtoupper($forme), mb_convert_case($forme, MB_CASE_TITLE)];
                foreach ($debuts as $debut) {
                    $majuscule = ucwords($debut, " -'");
                    array_push($formes, mb_strtoupper($debut) . $capitales, $majuscule . $titre, $debut . $titre, $majuscule . $capitales);
                    // « D'angelo » : une mise en capitale automatique s'arrête à l'apostrophe.
                    if (self::elidee($derniere) && ! in_array(substr($debut, -1), self::SEPARATEURS, true)) {
                        $formes[] = $majuscule . $forme;
                    }
                }
                if (count($formes) > 3 * self::ECRITURES_MAX) {
                    return null;
                }
            }
        }
        $formes = array_values(array_unique($formes));
        if (count($formes) > self::ECRITURES_MAX) {
            return null;
        }
        // Accents décomposés, rares : seulement s'il reste de la place, pour ne pas masquer d'office un nom de plus.
        $decomposees = [];
        foreach (self::accentuations($mot, false) as $forme) {
            foreach ([mb_strtoupper($forme), mb_convert_case($forme, MB_CASE_TITLE)] as $graphie) {
                $decomposees[] = (string) Normalizer::normalize($graphie, Normalizer::FORM_D);
            }
        }
        $toutes = array_values(array_unique([...$formes, ...$decomposees]));

        return count($toutes) > self::ECRITURES_MAX ? $formes : $toutes;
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
        foreach (self::PAIRES as [$premier, $second]) {
            if (in_array($premier, self::ACCENTS[$a] ?? [], true) && in_array($second, self::ACCENTS[$b] ?? [], true)) {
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

    /** @return list<array{string, string, string}> [première particule ou vide, dernière particule, reste du nom] : une ou deux particules de tête, deux lettres au moins ensuite */
    private static function coupes(string $mot): array
    {
        $coupes = [];
        foreach (self::debuts($mot) as $premiere) {
            $reste = substr($mot, strlen($premiere));
            $coupes[] = ['', $premiere, $reste];
            // Une lettre élidée n'est jamais suivie d'une seconde particule (« D'El Khoury ») : trop rare pour ce que cela coûte.
            foreach (strlen($premiere) > 1 ? self::debuts($reste) : [] as $seconde) {
                // Une élision en seconde place : « De L'Isle » seulement, jamais « Del L'Orto ».
                if (strlen($seconde) > 1 || $premiere === 'de') {
                    $coupes[] = [$premiere, $seconde, substr($reste, strlen($seconde))];
                }
            }
        }

        return $coupes;
    }

    /** @return list<string> « de la », « de-la- » ; « de l », « de-l- », « de l' » : une particule élidée appelle aussi l'apostrophe */
    private static function separees(string $premiere, string $derniere): array
    {
        $debuts = [];
        foreach (array_filter([$derniere, self::PARTICULES_ACCENTUEES[$derniere] ?? null]) as $particule) {
            foreach (self::elidee($derniere) ? [...self::SEPARATEURS, ...self::APOSTROPHES] : self::SEPARATEURS as $s) {
                $debuts[] = ($premiere === '' ? '' : $premiere . ($s === '-' ? '-' : ' ')) . $particule . $s;
            }
        }

        return $debuts;
    }

    private static function elidee(string $particule): bool
    {
        return strlen($particule) === 1 || in_array($particule, self::PARTICULES_ELIDEES, true);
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
