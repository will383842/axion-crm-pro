<?php

namespace App\Envoi\Gardes;

use App\Crm\Doublons\FusionFiches;
use App\Crm\FileContact\PersonnesReunies;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Recette D3 : le refus suit l'adresse, pas la personne. Ce contact ressemble-t-il à une personne du même espace qui a refusé, connue sous une
 * AUTRE fiche ? LECTURE SEULE : au doute l'envoi est retenu, mais aucun refus n'est jamais inscrit au nom de quelqu'un sur une ressemblance.
 *
 * La même personne : le même nom ET un même numéro ; ou le même profil LinkedIn ; ou deux fiches qu'une fusion a reconnues. Un nom seul ne dit
 * rien ; un numéro seul non plus (standard). Noms et numéros se comparent comme partout ({@see PersonneDuRefus}, {@see PersonnesReunies}), sauf
 * « ß » et « ss », que la base confond : deux personnes. Corbeille comprise : une personne effacée y garde sa fiche.
 *
 * Le refus d'une organisation (SIREN, domaine) n'est pas celui de la personne, un refus de téléphone ne ferme pas l'e-mail, un rebond ne dit rien.
 *
 * Deux temps, pour ne lire la table des contacts qu'UNE fois par lot (sous la RLS, aucun index ne sert sur un numéro ou un profil) :
 * {@see self::lire()} cherche les autres fiches de ces personnes ; {@see self::retenus()} relit leurs refus, par index, juste avant chaque départ.
 * Aucune erreur n'est attrapée : illisible, rien ne part.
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
    private const PROFIL = "lower(COALESCE(substring(linkedin_url from '(?i)/in/([^/?#]+)'), btrim(linkedin_url)))";

    /** Écritures par lecture des autres tables : borne les paramètres SQL (quatre tables). */
    private const ECRITURES = 8000;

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
        foreach (array_chunk($chiffres, self::ECRITURES) as $morceau) {
            array_push($lignes, ...PersonneDuRefus::fichesAilleurs($ws, $morceau));
        }
        foreach ($profils === [] ? [] : DB::select("SELECT NULL AS id, NULL AS phone, email::text AS email, NULL AS empreinte, '' AS nom, '' AS nom_ecrit, linkedin_slug AS linkedin_url
            FROM journalists WHERE workspace_id = ? AND (deleted_at IS NULL OR deleted_at IS NOT NULL) AND linkedin_slug = ANY(?::text[])", [$ws, self::tableau($profils)]) as $l) {
            $lignes[] = $l;
        }
        foreach ($lignes as $l) {
            foreach (array_keys(self::cles($l)) as $cle) {
                foreach ($parCle[$cle] ?? [] as $id) {
                    if ($cle[0] === 't' && ! self::memeNom($siennes[$id], $l)) {
                        continue;
                    }
                    isset($l->corbeille, $l->id) ? $lu->fiches[$id][(int) $l->id] = true : $lu->ailleurs[$id][] = $l;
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
        $lignes = $adresses = $liens = $refusees = [];
        $noter = static function (string $cle, stdClass $l) use (&$lignes, &$adresses): void {
            foreach (trim((string) $l->email) === '' ? [] : FormesAdresse::variantes((string) $l->email) as $forme) {
                $adresses[$forme][] = $cle;
                $lignes[$cle . '|' . $forme] = ['email' => null, 'siren' => null, 'empreinte' => ListeSuppression::empreinte($forme)]; // sans le domaine : c'est l'organisation
            }
            if (trim((string) $l->empreinte) !== '') {
                $lignes[$cle . '|'] = ['email' => null, 'siren' => null, 'empreinte' => trim((string) $l->empreinte)];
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
     * Les fiches de l'espace qui portent un de ces numéros ou de ces profils : UNE lecture. Les écritures irrégulières reviennent toutes, triées ensuite en PHP.
     *
     * @param  list<string>  $chiffres
     * @param  list<string>  $profils
     * @return list<stdClass>
     */
    private function porteuses(array $chiffres, array $profils): array
    {
        $ou = $valeurs = [];
        if ($chiffres !== []) {
            $ou[] = "(phone IS NOT NULL AND (regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[]) OR (phone !~ " . self::ORDINAIRE . ' AND ' . NormaliseurTelephone::irregulierSql('phone') . ')))';
            $valeurs[] = self::tableau($chiffres);
        }
        if ($profils !== []) {
            $ou[] = '(linkedin_url IS NOT NULL AND (' . self::PROFIL . " = ANY(?::text[]) OR linkedin_url ~ '[^!-~]|%'))";
            $valeurs[] = self::tableau($profils);
        }

        // Les identifiants seuls : `normalize_name`, dans la même lecture, interdirait à la base de se la partager entre plusieurs ouvriers.
        $ids = array_column(DB::select('SELECT id, deleted_at FROM contacts WHERE workspace_id = ? AND (' . implode(' OR ', $ou) . ')', [$this->ws, ...$valeurs]), 'id');

        return array_values($this->parId(array_map(intval(...), $ids)));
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

    /** @return array<string, string> `t:` numéro ou `l:` profil => valeur */
    private static function cles(stdClass $l): array
    {
        return PersonnesReunies::clesDe([(string) $l->phone], [], [(string) ($l->linkedin_url ?? '')]);
    }

    /** Le même nom, dans un ordre ou l'autre, à une initiale près (« J. Martin » au même numéro : au doute, retenu). */
    private static function memeNom(stdClass $a, stdClass $b): bool
    {
        $eszett = static fn (stdClass $l): int => mb_substr_count(mb_strtolower((string) $l->nom_ecrit), 'ß');

        return trim((string) $a->nom) !== '' && trim((string) $b->nom) !== '' && ! PersonneDuRefus::nomsDifferents((string) $a->nom, (string) $b->nom) && $eszett($a) === $eszett($b);
    }

    /** @param  array<int|string>  $valeurs */
    private static function tableau(array $valeurs): string
    {
        return '{' . implode(',', array_map(static fn (int|string $v): string => '"' . addcslashes((string) $v, '"\\') . '"', $valeurs)) . '}';
    }
}
