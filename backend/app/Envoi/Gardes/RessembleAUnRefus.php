<?php

namespace App\Envoi\Gardes;

use App\Crm\Doublons\FusionFiches;
use App\Crm\FileContact\PersonnesReunies;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Opposition\PorteursAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Recette D3 : le refus suit l'adresse, pas la personne. Ce contact ressemble-t-il à une personne du même espace qui a refusé, connue sous une
 * AUTRE fiche ? LECTURE SEULE : au doute l'envoi est retenu, mais aucun refus n'est jamais inscrit au nom de quelqu'un sur une ressemblance.
 *
 * La même personne : le même nom, titres ôtés, ET un même numéro ; un nom contenu dans l'autre ou écrit collé, et un même PORTABLE ; le même profil
 * LinkedIn ; deux fiches qu'une fusion a reconnues ; un journaliste ou un abonné relié à l'une d'elles, dans les deux sens. Un nom seul ne dit
 * rien ; un numéro seul non plus (standard). Noms et numéros se comparent comme partout ({@see PersonneDuRefus}, {@see PersonnesReunies}), sauf
 * « ß » et « ss », que la base confond : deux personnes. Corbeille comprise : une personne effacée y garde sa fiche.
 *
 * Le refus d'une organisation (SIREN, domaine) n'est pas celui de la personne, un refus de téléphone ne ferme pas l'e-mail, un rebond ne dit rien.
 *
 * Deux temps, pour ne chercher les autres fiches qu'UNE fois par lot :
 * {@see self::lire()} cherche les autres fiches de ces personnes ; {@see self::retenus()} relit leurs refus, par index, juste avant chaque départ.
 * Aucune erreur n'est attrapée : illisible, rien ne part. Limites connues : `docs/envoi/refus-au-depart.md`.
 */
final class RessembleAUnRefus
{
    public const MOTIF = 'ressemble_a_un_refus';

    /** Motif d'arrêt d'une inscription retenue sur ce doute. */
    public const MOTIF_ARRET = 'garde:' . self::MOTIF;

    public const PHRASE = 'Ressemble à une personne qui a refusé, à vérifier';

    /** Marques d'une fiche dont la personne a refusé, ou demandé l'effacement. Pas `telephone_ecarte_le` : l'appel seul. */
    private const MARQUES = ['mis_a_l_ecart_le', 'opposition_presse_le', FusionFiches::CLE_REFUS_ADRESSE];

    /** Un numéro français bien écrit n'est jamais irrégulier : évite le contrôle complet, trois fois plus lent que le reste de la lecture. */
    private const ORDINAIRE = "'^([+]33 ?|0)[1-9]([ .-]?[0-9]{2}){4}$'";

    /** Le profil d'un lien, comme {@see PersonnesReunies}. */
    public const PROFIL = "lower(COALESCE(substring(linkedin_url from '(?i)/in/([^/?#]+)'), btrim(linkedin_url)))";

    /** Un lien que {@see self::PROFIL} ne lit pas comme PHP (accents, écriture codée). */
    public const LIEN_IRREGULIER = "linkedin_url ~ '[^!-~]|%'";

    /** Ce qui ne distingue pas deux personnes. */
    private const TITRES = ['dr', 'docteur', 'pr', 'professeur', 'me', 'maitre', 'm', 'mr', 'monsieur', 'mme', 'madame', 'mlle', 'mademoiselle', 'dre', 'prof'];

    /** Celles que `normalize_name` ôte. */
    private const PARTICULES = ['de', 'du', 'la', 'le', 'les', 'd', 'l'];

    /** Ce qu'on écrit dans le champ du profil quand il n'y en a pas : aucun mot d'autre, ce n'est pas un profil. */
    private const FAUX_PROFIL = ['inconnu', 'inconnue', 'neant', 'aucun', 'aucune', 'non', 'pas', 'de', 'sans', 'rien', 'vide', 'absent', 'absente', 'renseigne', 'renseignee', 'communique',
        'connu', 'trouve', 'introuvable', 'disponible', 'indisponible', 'prive', 'supprime', 'objet', 'profil', 'profile', 'compte', 'lien', 'url', 'linkedin', 'na', 'nc', 'nd', 'nr', 'ns', 'n', 'a',
        'ras', 'null', 'nil', 'none', 'no', 'not', 'found', 'unknown', 'undefined', 'empty', 'test', 'xxx', 'faire', 'voir', 'completer', 'rechercher', 'chercher', 'verifier', 'oui', 'yes', 'ok'];

    /** Un fixe français : le standard d'une organisation. Un numéro étranger peut être un portable : au doute, il en est un. */
    private const FIXE = '/^\+(33[1-589]|26226[239]|590590|594594|596596)/';

    /** @var array<int, array<int, true>> contact => fiches contact de la même personne, la sienne comprise */
    private array $fiches = [];

    /** @var array<int, array<string, stdClass>> contact => lignes d'autres tables (lettre, presse, santé, prospects), par « table-identifiant » */
    private array $ailleurs = [];

    private function __construct(private readonly string $ws) {}

    /** @param  list<int>  $contacts */
    public static function lire(string $ws, array $contacts): self
    {
        $lu = new self($ws);
        $siennes = $lu->parId($contacts);
        $numeros = $profils = $parCle = [];
        foreach ($siennes as $id => $f) {
            $lu->fiches[$id] = [$id => true];
            foreach (self::cles($f) as $cle => $valeur) {
                $parCle[$cle][] = $id;
                $cle[0] === 't' ? $numeros[] = $valeur : $profils[] = $valeur;
            }
        }
        $chiffres = array_values(array_unique(array_merge([], ...array_map(self::chiffres(...), $numeros))));
        $lignes = $parCle === [] ? [] : $lu->porteuses($chiffres, array_values(array_unique($profils)));
        array_push($lignes, ...PersonneDuRefus::ailleursPortantNumero($ws, $chiffres));
        array_push($lignes, ...$lu->journalistes($profils));
        foreach ($lignes as $l) {
            foreach (array_keys(self::cles($l)) as $cle) {
                foreach ($parCle[$cle] ?? [] as $id) {
                    if ($cle[0] === 't' && ! self::memeNom($siennes[$id], $l, preg_match(self::FIXE, substr($cle, 2)) !== 1)) {
                        continue;
                    }
                    if (isset($l->id)) { // une fiche contact, ou celle à laquelle cette ligne d'une autre table est reliée
                        $lu->fiches[$id][(int) $l->id] = true;
                    }
                    if (! isset($l->corbeille)) {
                        $lu->ailleurs[$id]["{$l->origine}-{$l->ligne}"] = $l;
                    }
                }
            }
        }
        $lu->suivreFusions();
        $lu->suivreLiens();

        return $lu;
    }

    /**
     * Joue chaque lecture de cette garde, pour personne : lève une erreur si l'une est en panne, ou si une ligne que toutes les recherches rendent (numéro
     * mal écrit) ne se lit pas. Sert à distinguer une panne d'une erreur propre à un contact.
     */
    public static function sonder(string $ws): void
    {
        $lu = new self($ws);
        $lu->parId([0]);
        array_map(self::cles(...), [...$lu->porteuses(['0'], ['zz-personne']), ...PersonneDuRefus::ailleursPortantNumero($ws, ['0']), ...$lu->journalistes(['zz-personne']), ...PersonneDuRefus::reliees($ws, [0])]);
        PersonneDuRefus::lignesRefusees($ws, ['personnes' => ['0'], 'journalists' => ['0'], 'commerciaux_collectes' => ['00000000-0000-0000-0000-000000000000']]);
        $adresse = 'zz-personne@example.test';
        $statut = new StatutOpposition;
        $statut->pourLignes($ws, [['email' => $adresse, 'siren' => null, 'empreinte' => ListeSuppression::empreinte($adresse)]], sansRebondsDurs: true);
        $statut->liensRefuses($ws, ['zz-personne']);
        $lu->demandes([$adresse]);
        $lu->demandesParEmpreinte([ListeSuppression::empreinte($adresse)]);
    }

    public function connait(int $contact): bool
    {
        return isset($this->fiches[$contact]);
    }

    /**
     * Ceux de ces contacts à retenir, d'après les refus de MAINTENANT.
     *
     * @param  list<int>  $contacts  déjà donnés à {@see self::lire()}
     * @return array<int, true>
     */
    public function retenus(array $contacts): array
    {
        $fiches = $this->parId(array_keys(array_replace([], ...array_map(fn (int $c): array => $this->fiches[$c] ?? [], $contacts))));
        // L'adresse du contact lui-même est déjà jugée par les contrôles d'opposition : ici, celles de ses AUTRES fiches.
        $autres = array_replace([], ...array_map(fn (int $c): array => array_diff_key($this->fiches[$c] ?? [], [$c => true]), $contacts));
        $lignes = $adresses = $empreintes = $liens = $refusees = $sources = [];
        $noter = static function (string $cle, stdClass $l) use (&$lignes, &$adresses, &$empreintes): void {
            foreach (trim((string) $l->email) === '' ? [] : FormesAdresse::variantes((string) $l->email) as $forme) {
                $adresses[$forme][] = $cle;
                $lignes[$cle . '|' . $forme] = ['email' => null, 'siren' => null, 'empreinte' => ListeSuppression::empreinte($forme)]; // sans le domaine : c'est l'organisation
            }
            if (trim((string) $l->empreinte) !== '') {
                $lignes[$cle . '|'] = ['email' => null, 'siren' => null, 'empreinte' => trim((string) $l->empreinte)];
                if (trim((string) $l->email) === '') {
                    $empreintes[trim((string) $l->empreinte)][] = $cle;
                }
            }
        };
        foreach ($fiches as $id => $f) {
            isset($autres[$id]) && $noter("f{$id}", $f);
            $liens["f{$id}"] = $f->linkedin_url;
            if ($f->refus) {
                $refusees["f{$id}"] = true;
            }
        }
        foreach ($contacts as $c) {
            foreach ($this->ailleurs[$c] ?? [] as $n => $l) {
                $noter("a{$n}", $l);
                $sources[$l->origine][$n] = (string) $l->ligne;
            }
        }
        foreach (PersonneDuRefus::lignesRefusees($this->ws, array_map(array_values(...), $sources)) as $n) {
            $refusees["a{$n}"] = true;
        }
        $statut = new StatutOpposition;
        foreach ($statut->pourLignes($this->ws, $lignes, sansRebondsDurs: true) as $cle => $s) {
            if ($s['opposee']) {
                $refusees[explode('|', (string) $cle, 2)[0]] = true;
            }
        }
        $refusees += $statut->liensRefuses($this->ws, $liens);
        foreach ($this->demandes(array_map(strval(...), array_keys($adresses))) as $adresse) {
            $refusees += array_fill_keys($adresses[$adresse] ?? [], true);
        }
        foreach ($this->demandesParEmpreinte(array_map(strval(...), array_keys($empreintes))) as $empreinte) {
            $refusees += array_fill_keys($empreintes[$empreinte] ?? [], true);
        }

        $retenus = [];
        foreach ($contacts as $c) {
            $siennes = [...array_map(static fn (int $id): string => "f{$id}", array_keys($this->fiches[$c] ?? [])), ...array_map(static fn (string $n): string => "a{$n}", array_keys($this->ailleurs[$c] ?? []))];
            if (array_intersect_key(array_flip($siennes), $refusees) !== []) {
                $retenus[$c] = true;
            }
        }

        return $retenus;
    }

    /**
     * Adresses dont la personne a demandé l'effacement ou s'est opposée, demande en cours comprise ; rejetée ou expirée, elle ne compte plus.
     *
     * @param  list<string>  $adresses
     * @return list<string>
     */
    private function demandes(array $adresses): array
    {
        return $adresses === [] ? [] : array_values(array_map(static fn (stdClass $r): string => mb_strtolower((string) $r->adresse), DB::select(
            "SELECT DISTINCT subject_email::text AS adresse FROM rgpd_requests WHERE workspace_id = ? AND type IN ('opposition', 'erasure') AND status NOT IN ('rejected', 'expired') AND subject_email = ANY(?::citext[])",
            [$this->ws, self::tableau(FormesAdresse::toutesCasses($adresses))],
        )));
    }

    /**
     * Les mêmes demandes, quand une ligne n'a gardé que l'empreinte de son adresse. L'effacement seul : {@see StatutOpposition} lit déjà ainsi les oppositions.
     * Les demandes d'UN espace, par leur index : peu de lignes.
     *
     * @param  list<string>  $empreintes
     * @return list<string>
     */
    private function demandesParEmpreinte(array $empreintes): array
    {
        return $empreintes === [] ? [] : array_values(array_map(static fn (stdClass $r): string => (string) $r->empreinte, DB::select(
            "SELECT DISTINCT public.empreinte_adresse_sql(subject_email::text) AS empreinte FROM rgpd_requests WHERE workspace_id = ? AND type = 'erasure' AND status NOT IN ('rejected', 'expired') AND public.empreinte_adresse_sql(subject_email::text) = ANY(?::text[])",
            [$this->ws, self::tableau($empreintes)],
        )));
    }

    /** Les homonymes qu'une fusion a reconnus, de proche en proche. */
    private function suivreFusions(): void
    {
        $liens = [];
        for ($aLire = array_keys(array_replace([], ...array_values($this->fiches))); $aLire !== []; $aLire = array_values(array_diff(array_unique(array_merge([], ...array_values($liens))), array_keys($liens)))) {
            $lues = $this->parId($aLire);
            foreach ($aLire as $id) {
                $liens[$id] = array_map(intval(...), (array) json_decode((string) ($lues[$id]->homonymes ?? '[]'), true));
            }
        }
        foreach ($this->fiches as $contact => $siennes) {
            for ($suite = array_keys($siennes); $suite !== [];) {
                foreach ($liens[array_pop($suite)] ?? [] as $id) {
                    if (! isset($this->fiches[$contact][$id])) {
                        $this->fiches[$contact][$id] = true;
                        $suite[] = $id;
                    }
                }
            }
        }
    }

    /**
     * Les journalistes de l'espace à ces profils, corbeille comprise.
     *
     * @param  list<string>  $profils
     * @return list<stdClass>
     */
    private function journalistes(array $profils): array
    {
        return $profils === [] ? [] : array_values(DB::select("SELECT contact_id AS id, NULL AS phone, email::text AS email, NULL AS empreinte, '' AS nom, '' AS nom_ecrit, 'https://www.linkedin.com/in/' || linkedin_slug AS linkedin_url, 'journalists' AS origine, id::text AS ligne
            FROM journalists WHERE workspace_id = ? AND (deleted_at IS NULL OR deleted_at IS NOT NULL) AND linkedin_slug = ANY(?::text[])", [$this->ws, self::tableau($profils)]));
    }

    /** Le journaliste ou l'abonné relié à l'une de ces fiches, quels que soient son numéro et son adresse. */
    private function suivreLiens(): void
    {
        $contacts = [];
        foreach ($this->fiches as $contact => $siennes) {
            foreach (array_keys($siennes) as $id) {
                $contacts[$id][] = $contact;
            }
        }
        foreach (PersonneDuRefus::reliees($this->ws, array_keys($contacts)) as $l) {
            foreach ($contacts[(int) $l->id] ?? [] as $contact) {
                $this->ailleurs[$contact]["{$l->origine}-{$l->ligne}"] = $l;
            }
        }
    }

    /**
     * Toutes les écritures d'un numéro. Un fixe de Mayotte est lu « +33 269… », aussi quand il est écrit « +262 269… ».
     *
     * @return list<string>
     */
    private static function chiffres(string $e164): array
    {
        $mayotte = preg_match('/^\+33(269\d{6})$/', $e164, $m) === 1 ? ["262{$m[1]}", "00262{$m[1]}", "2620{$m[1]}", "002620{$m[1]}"] : [];

        return [...NumerosDuChamp::chiffres($e164), ...$mayotte];
    }

    /**
     * Les fiches de l'espace qui portent un de ces numéros ou de ces profils : UNE lecture, par index (`contacts_portant_identite`, migration `2026_12_27_000896`,
     * où ces conditions sont figées). Les écritures irrégulières reviennent toutes, triées ensuite en PHP.
     *
     * @param  list<string>  $chiffres
     * @param  list<string>  $profils
     * @return list<stdClass>
     */
    private function porteuses(array $chiffres, array $profils): array
    {
        $ids = array_column(PorteursAdresse::dansLEspace($this->ws, fn (): array => DB::select('SELECT public.contacts_portant_identite(?::uuid, ?::text[], ?::text[]) AS id', [$this->ws, self::tableau($chiffres), self::tableau($profils)])), 'id');

        return array_values($this->parId(array_values(array_unique(array_map(intval(...), $ids)))));
    }

    /** Un numéro dont les seuls chiffres ne suffisent pas à le retrouver. Mot pour mot dans la fonction et son index. */
    public static function numeroIrregulierSql(): string
    {
        return 'phone !~ ' . self::ORDINAIRE . ' AND ' . NormaliseurTelephone::irregulierSql('phone');
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, stdClass>
     */
    private function parId(array $ids): array
    {
        return $ids === [] ? [] : array_column(DB::select(self::selection() . ' AND id = ANY(?::bigint[])', [$this->ws, self::tableau($ids)]), null, 'id');
    }

    private static function selection(): string
    {
        $marques = implode(' OR ', array_map(static fn (string $m): string => "metadata ->> '{$m}' IS NOT NULL", self::MARQUES));

        return 'SELECT ' . PersonneDuRefus::COLONNES . ", concat_ws(' ', first_name, last_name) AS nom_ecrit, linkedin_url, metadata ->> '" . FusionFiches::CLE_HOMONYMES . "' AS homonymes,
            ({$marques} OR metadata ->> 'motif' IS NOT DISTINCT FROM '" . MiseAEcart::MOTIF_EFFACEMENT . "') AS refus FROM contacts WHERE workspace_id = ?";
    }

    /**
     * @return array<string, string> `t:` numéro ou `l:` profil => valeur
     */
    private static function cles(stdClass $l): array
    {
        $lien = (string) ($l->linkedin_url ?? '');

        return PersonnesReunies::clesDe([(string) $l->phone], [], stripos($lien, '/in/') !== false || self::profilNu($lien) ? [$lien] : []);
    }

    /**
     * `LinkedinSlug::normalize` accepte tout mot nu de 3 à 100 caractères, « inconnu » compris. Un identifiant choisi peut n'avoir ni tiret ni chiffre :
     * au doute, c'en est un. Seuls n'en sont jamais les faux mots, et ce qui n'a aucune lettre.
     */
    private static function profilNu(string $lien): bool
    {
        $mots = array_filter((array) preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($lien)), static fn (mixed $m): bool => preg_match('/\p{L}/u', (string) $m) === 1);

        return array_diff(array_map(static fn (mixed $m): string => Str::ascii((string) $m), $mots), self::FAUX_PROFIL) !== [];
    }

    /**
     * Le même nom, dans un ordre ou l'autre, à une initiale près (« J. Martin » au même numéro : au doute, retenu), avec ou sans les titres : « M. » peut
     * aussi être une initiale. Un portable n'est pas un standard : il suffit alors qu'un nom soit contenu dans l'autre.
     */
    private static function memeNom(stdClass $a, stdClass $b, bool $portable): bool
    {
        $ecrits = [self::motsEcrits($a), self::motsEcrits($b)];
        [$a, $b] = [self::nomAvecEszett($a), self::nomAvecEszett($b)];

        if ($a === '' || $b === '') {
            return false;
        }
        [$x, $y] = array_map(static fn (string $n): array => self::sansTitres(explode(' ', $n)), [$a, $b]);

        return ! PersonneDuRefus::nomsDifferents($a, $b) || ! PersonneDuRefus::nomsDifferents(implode(' ', $x), implode(' ', $y))
            || ($portable && (self::nomContenu($x, $y) || self::nomColle(...$ecrits)));
    }

    /**
     * Les mots du nom, sans les titres ; tous, s'il n'y a rien d'autre.
     *
     * @param  list<string>  $mots
     * @return list<string>
     */
    private static function sansTitres(array $mots): array
    {
        return array_values(array_diff($mots, [...self::TITRES, ''])) ?: $mots;
    }

    /** @return list<string> les mots tels qu'écrits, sans accent : la base, elle, ôte les particules (« Le Goff » y est « goff ») */
    private static function motsEcrits(stdClass $l): array
    {
        $mots = (array) preg_split('/[\s\p{Z}_.\'’\p{Pd}]+/u', mb_strtolower((string) $l->nom_ecrit));

        return self::sansTitres(array_values(array_diff(array_map(static fn (mixed $m): string => implode('ß', array_map(Str::ascii(...), explode('ß', (string) $m))), $mots), [''])));
    }

    /**
     * « Le Goff » et « Legoff », « Jean-Paul » et « Jeanpaul » : les mots qui se suivent sont réunis quand l'autre nom les écrit collés. « Mueller » vaut « Müller ».
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function nomColle(array $a, array $b): bool
    {
        $a = self::recoller($a, $b);
        $b = self::recoller($b, $a);
        // La base a déjà fait « u » de « ü ». Pas sur un mot très court, qui deviendrait une initiale.
        [$a, $b] = array_map(static fn (array $mots): array => array_map(static fn (string $m): string => strlen($m) > 3 ? str_replace(['ae', 'oe', 'ue'], ['a', 'o', 'u'], $m) : $m, $mots), [$a, $b]);

        if ($a !== [] && implode('', $a) === implode('', $b)) {
            return true;
        }

        // Une particule restée seule n'est ni un nom ni une initiale (« d'Almeida » n'est pas « Dupont »).
        return self::nomContenu(array_values(array_diff($a, self::PARTICULES)), array_values(array_diff($b, self::PARTICULES)));
    }

    /**
     * @param  list<string>  $mots
     * @param  list<string>  $autres
     * @return list<string>
     */
    private static function recoller(array $mots, array $autres): array
    {
        for ($i = 0; $i < count($mots); $i++) {
            for ($n = 2; $i + $n <= count($mots); $n++) {
                $colle = implode('', array_slice($mots, $i, $n));
                if (in_array($colle, $autres, true)) {
                    array_splice($mots, $i, $n, [$colle]);
                }
            }
        }

        return $mots;
    }

    /** Le nom comparable, où « ß » reste « ß » : la base en fait « ss », le nom d'une autre personne. */
    private static function nomAvecEszett(stdClass $l): string
    {
        $mots = explode(' ', trim((string) $l->nom));
        foreach ((array) preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower((string) $l->nom_ecrit)) as $ecrit) {
            $morceaux = array_map(Str::ascii(...), explode('ß', (string) $ecrit));
            $place = count($morceaux) === 1 ? false : array_search(implode('ss', $morceaux), $mots, true);
            if ($place !== false) {
                $mots[$place] = implode('ß', $morceaux);
            }
        }

        return implode(' ', $mots);
    }

    /**
     * Tous les mots du plus court sont dans l'autre, à une initiale près. Un mot entier au moins est commun.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function nomContenu(array $a, array $b): bool
    {
        [$court, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];
        $entier = false;
        foreach ($court as $i => $mot) {
            if (($j = array_search($mot, $long, true)) !== false) {
                $entier = $entier || strlen($mot) > 1;
                unset($court[$i], $long[$j]);
            }
        }
        foreach ($court as $mot) {
            foreach ($long as $j => $autre) {
                if (min(strlen($mot), strlen($autre)) === 1 && $mot[0] === $autre[0]) {
                    unset($long[$j]);

                    continue 2;
                }
            }

            return false;
        }

        return $entier;
    }

    /** @param  array<int|string>  $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (int|string $v): string => '"' . addcslashes((string) $v, '"\\') . '"', $valeurs)) . '}';
    }
}
