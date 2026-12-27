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
 * La même personne : le même nom ET un même numéro ; un nom contenu dans l'autre et un même PORTABLE (nom marital, « Dr ») ; le même profil LinkedIn ;
 * deux fiches qu'une fusion a reconnues ; ou la fiche contact à laquelle un journaliste ou un abonné ainsi reconnu est relié. Un nom seul ne dit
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
    private const TITRES = ['dr', 'docteur', 'pr', 'professeur', 'me', 'maitre', 'm', 'mr', 'monsieur', 'mme', 'madame', 'mlle', 'mademoiselle'];

    /** Un fixe français : le standard d'une organisation. Un numéro étranger peut être un portable : au doute, il en est un. */
    private const FIXE = '/^\+(33[1-589]|26226[23]|590590|594594|596596)/';

    /** @var array<int, array<int, true>> contact => fiches contact de la même personne, la sienne comprise */
    private array $fiches = [];

    /** @var array<int, list<stdClass>> contact => lignes d'autres tables (lettre, presse, santé, prospects) */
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
        $chiffres = array_values(array_unique(array_merge([], ...array_map(NumerosDuChamp::chiffres(...), $numeros))));
        $lignes = $parCle === [] ? [] : $lu->porteuses($chiffres, array_values(array_unique($profils)));
        array_push($lignes, ...PersonneDuRefus::ailleursPortantNumero($ws, $chiffres));
        foreach ($profils === [] ? [] : DB::select("SELECT contact_id AS id, NULL AS phone, email::text AS email, NULL AS empreinte, '' AS nom, '' AS nom_ecrit, 'https://www.linkedin.com/in/' || linkedin_slug AS linkedin_url
            FROM journalists WHERE workspace_id = ? AND (deleted_at IS NULL OR deleted_at IS NOT NULL) AND linkedin_slug = ANY(?::text[])", [$ws, self::tableau($profils)]) as $l) {
            $lignes[] = $l;
        }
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
                        $lu->ailleurs[$id][] = $l;
                    }
                }
            }
        }
        $lu->suivreFusions();

        return $lu;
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
        $lignes = $adresses = $empreintes = $liens = $refusees = [];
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
                $noter("a{$c}-{$n}", $l);
            }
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
            $siennes = [...array_map(static fn (int $id): string => "f{$id}", array_keys($this->fiches[$c] ?? [])), ...array_map(static fn (int $n): string => "a{$c}-{$n}", array_keys($this->ailleurs[$c] ?? []))];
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
     * Sans « /in/ », le champ du profil ne désigne personne (« inconnu », « néant »…) : jamais une clé.
     *
     * @return array<string, string> `t:` numéro ou `l:` profil => valeur
     */
    private static function cles(stdClass $l): array
    {
        $lien = (string) ($l->linkedin_url ?? '');

        return PersonnesReunies::clesDe([(string) $l->phone], [], stripos($lien, '/in/') === false ? [] : [$lien]);
    }

    /**
     * Le même nom, dans un ordre ou l'autre, à une initiale près (« J. Martin » au même numéro : au doute, retenu). Un portable n'est pas un standard :
     * il suffit alors qu'un nom soit contenu dans l'autre.
     */
    private static function memeNom(stdClass $a, stdClass $b, bool $portable): bool
    {
        [$a, $b] = [self::nomAvecEszett($a), self::nomAvecEszett($b)];

        return $a !== '' && $b !== '' && (! PersonneDuRefus::nomsDifferents($a, $b) || ($portable && self::nomContenu($a, $b)));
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

    /** Tous les mots du plus court sont dans l'autre, à une initiale près et sans les titres. Un mot entier au moins est commun. */
    private static function nomContenu(string $a, string $b): bool
    {
        $noms = array_map(static fn (string $n): array => array_diff(explode(' ', $n), [...self::TITRES, '']), [$a, $b]);
        [$court, $long] = count($noms[0]) <= count($noms[1]) ? $noms : [$noms[1], $noms[0]];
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
