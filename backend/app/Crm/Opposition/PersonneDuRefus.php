<?php

namespace App\Crm\Opposition;

use App\Crm\Identite\CleDePersonne;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use Closure;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-15 — QUI refuse d'être appelé, quand on le sait : de quoi reconnaître ses fiches parmi celles qui portent le même numéro.
 *
 * La même personne, c'est la même clé, la même adresse, ou le même nom AU MÊME NUMÉRO : un homonyme ailleurs n'est jamais retenu. Un nom se
 * lit sans accent, sans trait d'union et dans les deux ordres (« Jean-Pierre Martin », « Martin Jean Pierre »).
 *
 * Une adresse se partage (rédaction, cabinet) : elle ne suffit pas quand la ligne porte un AUTRE nom ({@see self::trancher()}).
 *
 * Elle peut n'être connue que d'une autre table (lettre, presse, santé, prospects) : son nom et ses numéros y sont lus aussi.
 */
final class PersonneDuRefus
{
    public const COLONNES = "id, person_key, phone, email::text AS email, NULL AS empreinte, normalize_name(regexp_replace(concat_ws(' ', first_name, last_name), '" . self::LIAISONS . "', ' ', 'g')) AS nom, deleted_at IS NOT NULL AS corbeille";

    /** Traits d'union, apostrophes, points : une classe SQL, apostrophe doublée. */
    private const LIAISONS = "[-_.''’‐‑–]+";

    /** Les autres tables où vit une personne : la colonne qui porte chaque sorte de renseignement. */
    private const AILLEURS = [
        'personnes' => ['contact_id' => 'contact_id', 'person_key' => 'person_key', 'email' => 'email', 'empreinte' => 'email_hash', 'telephone' => 'phone', 'nom' => "concat_ws(' ', first_name, last_name)"],
        'journalists' => ['contact_id' => 'contact_id', 'email' => 'email', 'telephone' => 'phone', 'nom' => "concat_ws(' ', first_name, last_name)"],
        'health_practitioners' => ['email' => 'email', 'telephone' => 'phone', 'nom' => "concat_ws(' ', prenom, nom)"],
        'commerciaux_collectes' => ['empreinte' => 'email_empreinte', 'telephone' => 'telephone', 'nom' => 'nom'],
    ];

    /**
     * La marque portée par la ligne elle-même, adresse connue ou non : l'envoi est retenu. Un refus d'appel seul s'écrit ailleurs (registres des numéros,
     * canaux). `journalists.opt_out` ne dit pas quoi a été refusé : un doute, qui retient sans rien inscrire.
     */
    private const REFUS = ['personnes' => ['bigint', 'opposition_at IS NOT NULL'], 'journalists' => ['bigint', 'opt_out'], 'commerciaux_collectes' => ['uuid', '(oppose_le IS NOT NULL OR efface_le IS NOT NULL)']];

    /** @var array<int, true> */
    private array $ids = [];

    /** @var array<int, true> fiches qu'une ligne d'une autre table désigne : le lien vient souvent d'une adresse partagée, il reste à comparer les noms */
    private array $liees = [];

    /** @var array<string, true> clés de personne */
    private array $cles = [];

    /** @var array<string, true> adresses en minuscules */
    private array $adresses = [];

    /** @var array<string, true> empreintes d'adresse */
    private array $empreintes = [];

    /** @var array<string, true> noms, voir {@see self::cleNom()} */
    private array $noms = [];

    /** @var array<string, array<string, true>> espace → ses numéros, dans toutes les tables */
    private array $numeros = [];

    /** @var array<string, array<string, true>> espace → les numéros que porte une de ses fiches contact */
    private array $surFiche = [];

    /** @var array<string, true> recherches déjà faites */
    private array $faites = [];

    /** @var list<array{stdClass, ?string}> lignes nommées trouvées par leur seule adresse, et leur espace : peut-être quelqu'un d'autre */
    private array $enAttente = [];

    /** Plusieurs noms à son adresse, et on ne sait pas lequel est le sien. */
    private bool $ambigue = false;

    /** @var ?Closure(string, list<string>): list<stdClass> lecture stricte ({@see self::stricte()}) : les lignes d'une autre source à ces empreintes */
    private ?Closure $enPlus = null;

    /** @var array<string, true> adresses, leurs empreintes et leurs clés, qui ne mènent à personne ({@see self::sansSuivre()}) */
    private array $ignorees = [];

    /** @var array<string, array<string, true>> espace → numéros des lignes dont on ne sait pas si elles sont à elle */
    private array $douteux = [];

    public static function parAdresse(?string $adresse, ?string $personKey = null): self
    {
        $p = new self;
        $p->ajouter($personKey, $adresse, null, null);

        return $p;
    }

    /**
     * MC-08 — pour un avis qui ne se reprend pas (effacement au site). La clé d'une fiche est calculée sur son adresse
     * ({@see CleDePersonne}) : elle ne vaut pas mieux qu'elle, et deux noms à la même clé restent deux personnes. Une ligne sans
     * nom, ou un nom à une initiale près, ne compte que si personne d'autre à cette adresse n'y répond. Un lien vers une fiche
     * (`contact_id`) ne vaut pas mieux non plus : la fiche, ou la ligne qui la désigne, est jugée comme trouvée par son adresse.
     *
     * @param  Closure(string, list<string>): list<stdClass>  $enPlus  espace, empreintes → les lignes qu'une autre source connaît à ces adresses
     */
    public function stricte(Closure $enPlus): self
    {
        if ($this->enPlus === null) {
            $this->ids = array_diff_key($this->ids, $this->liees);
        }
        $this->enPlus = $enPlus;

        return $this;
    }

    /**
     * Des fiches lues à son adresse, qui l'ont quittée pendant qu'on attendait leurs verrous : jugées comme celles qui la portent encore.
     *
     * @param  array<string, array<int, stdClass>>  $parEspace  lues par {@see self::lire()}
     */
    public function avecFichesParties(array $parEspace): self
    {
        foreach ($parEspace as $espace => $fiches) {
            foreach ($fiches as $f) {
                $this->enAttente[] = [$f, (string) $espace];
            }
        }

        return $this;
    }

    /**
     * Ces adresses sont sur ses fiches, mais une ligne douteuse les porte aussi : elles ne font reconnaître personne d'autre. À poser avant toute recherche.
     *
     * @param  list<string>  $adresses
     */
    public function sansSuivre(array $adresses): self
    {
        foreach ($adresses as $a) {
            $this->ignorees += array_fill_keys(array_filter([mb_strtolower(trim($a)), ListeSuppression::empreinte($a), (string) CleDePersonne::pour($a)]), true);
        }

        return $this;
    }

    /** Quand l'adresse en clair n'est plus connue (lien de désinscription). */
    public static function parEmpreinte(?string $empreinte): self
    {
        $p = new self;
        $p->ajouter(null, null, $empreinte, null);

        return $p;
    }

    public static function parFiche(int $contactId): self
    {
        $p = new self;
        $p->ids[$contactId] = true;

        return $p;
    }

    /**
     * Une personne connue par ce que disent d'elle des transmissions : ses noms, tels qu'écrits, et ses adresses.
     *
     * @param  list<string>  $noms
     * @param  list<?string>  $adresses
     */
    public static function parNoms(array $noms, array $adresses): self
    {
        $p = new self;
        foreach (DB::select('SELECT ' . self::nomSql('n') . ' AS nom FROM jsonb_array_elements_text(?::jsonb) AS n', [json_encode($noms, JSON_THROW_ON_ERROR)]) as $l) {
            $p->ajouter(null, null, null, $l->nom);
        }
        foreach ($adresses as $a) {
            $p->ajouter(null, $a, null, null);
        }

        return $p;
    }

    /** Le journaliste et le contact qui lui est relié, corbeille comprise. */
    public static function journaliste(int $id): self
    {
        $p = new self;
        foreach (DB::select(self::requeteAilleurs('journalists') . ' WHERE id = ?', [$id]) as $l) {
            $p->absorberAilleurs($l);
        }

        return $p;
    }

    /**
     * Un prospect apporteur : son nom et l'empreinte de son adresse.
     *
     * @param  list<string>  $fiches  identifiants de ses fiches collectées
     * @param  list<string>  $empreintes
     */
    public static function prospect(string $workspaceId, array $fiches, array $empreintes): self
    {
        $p = new self;
        foreach ($empreintes as $e) {
            $p->ajouter(null, null, $e, null);
        }
        foreach ($fiches === [] ? [] : DB::select(self::requeteAilleurs('commerciaux_collectes') . ' WHERE workspace_id = ? AND id IN (' . self::places($fiches) . ')', [$workspaceId, ...$fiches]) as $l) {
            $p->absorberAilleurs($l);
        }

        return $p;
    }

    /** La personne d'une fiche lue par {@see self::lire()}. */
    public static function deLaFiche(stdClass $fiche): self
    {
        $p = new self;
        $p->absorber($fiche);

        return $p;
    }

    /** La personne d'une ligne d'une autre table. */
    public static function deLaLigne(stdClass $ligne): self
    {
        $p = new self;
        $p->absorberAilleurs($ligne);

        return $p;
    }

    /**
     * Les lignes `personnes` et `journalists` OPPOSÉES qui portent ce numéro, corbeille comprise.
     *
     * `journalists.opt_out` ne dit ni qui a refusé, ni quoi : le déclencheur `opt_out_atteint_journalistes` le pose à tous ceux d'une même adresse,
     * même pour une simple désinscription d'e-mail, et l'a posé à ceux d'un même numéro. Un journaliste ne compte donc que s'il est opposé et effacé
     * (corbeille) ou si le contact relié est marqué, que sa fiche presse le soit ou non ; ceux d'un numéro déjà fermé ne sont pas lus. Un refus donné à la console presse, lui, inscrit le numéro.
     * `doute` : un confrère d'un autre nom partage son adresse.
     *
     * @param  list<string>  $chiffres  toutes les écritures du numéro
     * @param  list<string>  $fermes  celles des numéros déjà opposés
     * @return list<stdClass>
     */
    public static function opposeesAilleurs(string $workspaceId, array $chiffres, array $fermes = []): array
    {
        $auNumero = "regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])";
        $liste = static fn (array $c): string => '{' . implode(',', $c) . '}';

        return $chiffres === [] ? [] : array_values(DB::select(
            'SELECT l.*, FALSE AS doute FROM (' . self::requeteAilleurs('personnes') . " WHERE workspace_id = ? AND opposition_at IS NOT NULL AND {$auNumero}) l
             UNION ALL SELECT l.*, EXISTS (SELECT 1 FROM (" . self::requeteAilleurs('journalists') . ' WHERE workspace_id = ? AND email IS NOT NULL) c WHERE lower(c.email) = lower(l.email) AND c.nom <> l.nom)
             FROM (' . self::requeteAilleurs('journalists') . " WHERE workspace_id = ? AND {$auNumero}
                AND ((opt_out AND deleted_at IS NOT NULL) OR EXISTS (SELECT 1 FROM contacts c WHERE c.id = journalists.contact_id AND COALESCE(c.metadata ->> 'telephone_ecarte_le', c.metadata ->> 'opposition_presse_le') IS NOT NULL))) l",
            [$workspaceId, $liste($chiffres), $workspaceId, $workspaceId, $liste(array_values(array_diff($chiffres, $fermes)))],
        ));
    }

    /**
     * Les fiches d'un espace qui répondent à une condition, avec de quoi reconnaître leur personne. Corbeille comprise.
     *
     * @param  list<mixed>  $valeurs
     * @return list<stdClass>
     */
    public static function lire(string $workspaceId, string $condition, array $valeurs): array
    {
        return LecturesDuReleve::lire('SELECT ' . self::COLONNES . " FROM contacts WHERE workspace_id = ? AND {$condition}", [$workspaceId, ...$valeurs]);
    }

    /**
     * Toutes les lignes de l'espace qui portent cette adresse, fiches et autres tables, corbeille comprise, quel que soit leur nom.
     *
     * @return list<stdClass>
     */
    public static function aLAdresse(string $workspaceId, string $adresse): array
    {
        return [...self::lire($workspaceId, 'email = ANY(?::citext[])', [FormesAdresse::cassesSql($adresse)]), ...self::lireAilleurs($workspaceId, 'email', FormesAdresse::casses($adresse)), ...self::lireAilleurs($workspaceId, 'empreinte', [ListeSuppression::empreinte($adresse)])];
    }

    /**
     * Les personnes connues d'une AUTRE table à ce numéro, et celles qui l'ont opposé (`opt_out`), corbeille comprise. Sans nom, adresse ni clé,
     * une ligne ne dit rien de personne : elle n'est pas rendue.
     *
     * @param  list<string>  $chiffres  toutes les écritures du numéro
     * @return list<stdClass>
     */
    public static function ailleursAuNumero(string $workspaceId, array $chiffres): array
    {
        if ($chiffres === []) {
            return [];
        }
        $lignes = self::fichesAilleurs($workspaceId, $chiffres);
        array_push($lignes, ...LecturesDuReleve::lire("SELECT NULL AS id, NULL AS person_key, NULL AS email, email_hash AS empreinte, '' AS nom FROM opt_out WHERE email_hash IS NOT NULL AND regexp_replace(phone, '[^0-9]', '', 'g') IN (" . self::places($chiffres) . ')', $chiffres));

        return array_values(array_filter($lignes, static fn (stdClass $l): bool => trim($l->person_key . $l->email . $l->empreinte . $l->nom) !== ''));
    }

    /**
     * Les lignes des autres tables à ce numéro, corbeille comprise.
     *
     * @param  list<string>  $chiffres
     * @return list<stdClass>
     */
    public static function fichesAilleurs(string $workspaceId, array $chiffres): array
    {
        return $chiffres === [] ? [] : self::lireAilleurs($workspaceId, 'telephone', $chiffres);
    }

    /**
     * Comme {@see self::fichesAilleurs()}, mais par index (`autres_fiches_au_numero`, migration `2026_12_27_000898`) et avec toutes les écritures
     * irrégulières, dont les champs à deux numéros : à trier par l'appelant. `commerciaux_collectes` ne garde qu'un numéro, écrit « +… » : son index suffit.
     *
     * @param  list<string>  $chiffres
     * @return list<stdClass>
     */
    public static function ailleursPortantNumero(string $workspaceId, array $chiffres): array
    {
        if ($chiffres === []) {
            return [];
        }
        $prospects = DB::select(self::requeteAilleurs('commerciaux_collectes', true) . ' WHERE workspace_id = ? AND telephone = ANY(?::text[])', [$workspaceId, self::liste(array_map(static fn (string $c): string => "+{$c}", $chiffres))]);

        return [...array_values($prospects), ...self::parFonction($workspaceId, $chiffres, [])];
    }

    /**
     * Les abonnés et les journalistes reliés à ces fiches contact, corbeille comprise. Aucune colonne ne relie un praticien à une fiche.
     *
     * @param  list<int>  $contacts
     * @return list<stdClass>
     */
    public static function reliees(string $workspaceId, array $contacts): array
    {
        return $contacts === [] ? [] : self::parFonction($workspaceId, [], $contacts);
    }

    /**
     * @param  list<string>  $chiffres
     * @param  list<int>  $contacts
     * @return list<stdClass>
     */
    private static function parFonction(string $workspaceId, array $chiffres, array $contacts): array
    {
        $parTable = $lignes = [];
        foreach (PorteursAdresse::dansLEspace($workspaceId, static fn (): array => DB::select('SELECT DISTINCT origine, ligne FROM public.autres_fiches_au_numero(?::uuid, ?::text[], ?::bigint[])', [$workspaceId, self::liste($chiffres), self::liste($contacts)])) as $l) {
            $parTable[(string) $l->origine][] = (int) $l->ligne;
        }
        foreach ($parTable as $table => $ids) {
            array_push($lignes, ...DB::select(self::requeteAilleurs($table, true) . ' WHERE workspace_id = ? AND id = ANY(?::bigint[])', [$workspaceId, self::liste($ids)]));
        }

        return $lignes;
    }

    /** @param  array<int|string>  $valeurs  des chiffres et des identifiants : rien à échapper */
    private static function liste(array $valeurs): string
    {
        return '{' . implode(',', $valeurs) . '}';
    }

    /**
     * Celles de ces lignes qui portent MAINTENANT un refus ({@see self::REFUS}).
     *
     * @param  array<string, list<string>>  $lignes  table => identifiants
     * @return list<string> « table-identifiant »
     */
    public static function lignesRefusees(string $workspaceId, array $lignes): array
    {
        $refusees = [];
        foreach (array_intersect_key(self::REFUS, $lignes) as $table => [$type, $refus]) {
            $lues = DB::select("SELECT id FROM {$table} WHERE workspace_id = ? AND id = ANY(?::{$type}[]) AND {$refus}", [$workspaceId, self::liste($lignes[$table])]);
            array_push($refusees, ...array_map(static fn (stdClass $l): string => "{$table}-{$l->id}", $lues));
        }

        return $refusees;
    }

    /**
     * Ceux de ces numéros que porte un candidat d'un autre nom, ou un média. Deux tables que les autres recherches ne lisent pas ; à demander aussi au vivier.
     * Sans index sur ces numéros : une seule lecture pour tous. Un champ à plusieurs numéros est lu numéro par numéro. Corbeille comprise.
     *
     * @param  list<string>  $numeros
     * @return list<string>
     */
    public function autresCandidatsOuMedias(string $workspaceId, array $numeros): array
    {
        $formes = [];
        foreach ($numeros as $n) {
            $formes[$n] = array_merge([], ...array_map(static fn (string $e164): array => array_filter([$e164, NormaliseurTelephone::equivalente($e164)]), NumerosDuChamp::lire($n)));
        }
        $chiffres = array_unique(array_merge([], ...array_map(NumerosDuChamp::chiffres(...), array_merge([], ...array_values($formes)))));
        if ($chiffres === []) {
            return [];
        }
        $condition = "WHERE workspace_id = ? AND phone IS NOT NULL AND (regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[]) OR " . NormaliseurTelephone::irregulierSql('phone') . ')';
        $lot = '{' . implode(',', $chiffres) . '}';
        $lignes = DB::select('SELECT NULL AS id, person_key, phone, email::text AS email, NULL AS empreinte, FALSE AS media, ' . self::nomSql("concat_ws(' ', first_name, last_name)") . " AS nom FROM candidates {$condition}
            UNION ALL SELECT NULL, NULL, phone, NULL, NULL, TRUE, '' FROM media {$condition}", [$workspaceId, $lot, $workspaceId, $lot]);
        $portes = array_merge([], ...array_map(fn (stdClass $l): array => $l->media || ! $this->estSienne($l) ? NumerosDuChamp::lire((string) $l->phone) : [], $lignes));

        return array_values(array_filter($numeros, static fn (string $n): bool => array_intersect($formes[$n], $portes) !== []));
    }

    /** Sait-on de qui il s'agit ? Sinon il n'y a que le numéro. */
    public function connue(): bool
    {
        return $this->taille() > 0;
    }

    /** Ce qu'on sait d'elle : grandit à chaque fiche reconnue. */
    public function taille(): int
    {
        return count($this->ids) + ($this->enPlus === null ? 0 : count($this->liees)) + count($this->cles) + count($this->adresses) + count($this->empreintes) + count($this->noms);
    }

    /**
     * Absorbe, de proche en proche, ce que cet espace sait d'elle : par identifiant ou clé ; par adresse, si la ligne est sans nom ou à son nom.
     * Les autres lignes de son adresse attendent {@see self::trancher()}, une fois tous les espaces lus.
     */
    public function chercher(string $workspaceId): void
    {
        do {
            $avant = $this->taille();
            foreach (['id' => $this->ids, 'liee' => $this->enPlus === null ? [] : $this->liees, 'person_key' => $this->cles, 'email' => $this->adresses, 'empreinte' => $this->empreintes] as $genre => $connus) {
                $valeurs = array_values(array_filter(array_map('strval', array_keys($connus)), fn (string $v): bool => ! isset($this->faites["{$workspaceId}|{$genre}|{$v}"])));
                if ($valeurs === []) {
                    continue;
                }
                $this->faites += array_fill_keys(array_map(static fn (string $v): string => "{$workspaceId}|{$genre}|{$v}", $valeurs), true);
                $valeurs = match ($genre) {
                    'email' => array_values(array_unique(array_merge([], ...array_map(FormesAdresse::casses(...), $valeurs)))),
                    'empreinte' => $this->empreintesEnBase($valeurs),
                    default => $valeurs,
                };
                $places = self::places($valeurs);
                // L'index des empreintes ne couvre que les fiches vivantes ; une adresse connue, elle, se cherche corbeille comprise.
                $colonne = $genre === 'liee' ? 'id' : $genre;
                $condition = $genre === 'empreinte' ? "empreinte_adresse_sql(email::text) IN ({$places}) AND email IS NOT NULL AND deleted_at IS NULL" : "{$colonne} IN ({$places})";
                $parAdresse = in_array($genre, ['email', 'empreinte', 'liee'], true) || ($genre === 'person_key' && $this->enPlus !== null);
                $enPlus = $genre === 'empreinte' && $this->enPlus !== null ? ($this->enPlus)($workspaceId, $valeurs) : [];
                $ailleurs = $genre === 'liee' ? [] : self::lireAilleurs($workspaceId, $genre === 'id' ? 'contact_id' : $genre, $valeurs);
                foreach ([...self::lire($workspaceId, $condition, $valeurs), ...$ailleurs, ...$enPlus] as $l) {
                    $parAdresse || ($this->enPlus !== null && ! self::estUneFiche($l)) ? $this->enAttente[] = [$l, $workspaceId] : $this->absorberLigne($l, $workspaceId);
                }
            }
            $attente = $this->enAttente;
            $this->enAttente = [];
            foreach ($attente as [$l, $espace]) {
                ($this->enPlus === null && trim((string) $l->nom) === '') || $this->memeNom((string) $l->nom) || $this->reconnueSansAdresse($l) ? $this->absorberLigne($l, $espace) : $this->enAttente[] = [$l, $espace];
            }
        } while ($this->taille() > $avant);
    }

    /**
     * Les lignes trouvées par sa seule adresse, sous un nom qu'on ne lui connaît pas :
     *
     * - son nom est inconnu : s'il n'y en a qu'un, c'est le sien ; s'il y en a plusieurs, personne n'est choisi ;
     * - même nom à une initiale près (« J. Martin », « Jeanne Martin ») : c'est elle, sauf si deux personnes y répondent ;
     * - un nom contenu dans l'autre (« Martin », « Jeanne Martin ») : un doute ;
     * - un autre nom : une autre personne, laissée telle quelle.
     *
     * Au doute, la ligne n'est pas à elle, mais ses numéros sont rendus par {@see self::douteux()} : on oppose un numéro, pas ses porteurs.
     */
    public function trancher(): void
    {
        $attente = $this->enAttente;
        $this->douteux = [];
        if ($attente === []) {
            return;
        }
        $sansNom = $this->enPlus === null ? [] : array_values(array_filter($attente, static fn (array $a): bool => trim((string) $a[0]->nom) === ''));
        $attente = array_values(array_filter($attente, static fn (array $a): bool => ! in_array($a, $sansNom, true)));
        $candidats = $this->noms === [] ? $attente : array_values(array_filter($attente, fn (array $a): bool => $this->proche((string) $a[0]->nom)));
        $seule = self::tousProches(array_map(static fn (array $a): string => (string) $a[0]->nom, $candidats));
        $this->ambigue = $this->noms === [] && ! $seule;
        $this->enAttente = [];
        foreach ($attente as $a) {
            [$l, $espace] = $a;
            $candidate = in_array($a, $candidats, true);
            if ($candidate && $seule) {
                $this->absorberLigne($l, $espace);

                continue;
            }
            $this->enAttente[] = $a;
            if ($espace !== null && ($candidate || $this->contenu((string) $l->nom))) {
                foreach (self::numerosDe((string) $l->phone) as $n) {
                    $this->douteux[$espace][$n] = true;
                }
            }
        }
        foreach ($sansNom as $a) { // une fois les autres noms de cette adresse connus
            $this->ambigue || $this->partagee($a[0]) ? $this->enAttente[] = $a : $this->absorberLigne(...$a);
        }
    }

    /** Lecture stricte : un autre nom que les siens est-il connu à l'adresse de cette ligne ? */
    private function partagee(stdClass $l): bool
    {
        $adresses = static fn (stdClass $x): array => array_filter([trim((string) $x->person_key), trim((string) $x->empreinte), trim((string) $x->email) === '' ? '' : ListeSuppression::empreinte((string) $x->email)]);

        return $this->enPlus !== null && array_filter($this->enAttente, fn (array $a): bool => trim((string) $a[0]->nom) !== '' && array_intersect($adresses($a[0]), $adresses($l)) !== []) !== [];
    }

    public function ambigue(): bool
    {
        return $this->ambigue;
    }

    /** @return list<string> numéros à fermer dans cet espace sans marquer leurs porteurs */
    public function douteux(string $workspaceId): array
    {
        return array_map('strval', array_keys($this->douteux[$workspaceId] ?? []));
    }

    /** A-t-elle un nom ? Sinon on ne peut pas la distinguer des autres porteurs de son numéro. */
    public function nommee(): bool
    {
        return $this->noms !== [];
    }

    /**
     * Absorbe, de proche en proche, celles de ces fiches (porteuses d'un même numéro) qui sont à elle.
     *
     * @param  list<stdClass>  $fiches
     * @return list<stdClass> les autres : celles d'autres personnes
     */
    public function reconnaitre(array $fiches, ?string $workspaceId = null): array
    {
        if ($this->noms === [] && ! $this->ambigue) { // plusieurs noms à son adresse : la première fiche lue n'a pas à l'emporter
            $this->ambigue = ! self::tousProches(array_values(array_filter(array_map(fn (stdClass $f): string => $this->memeAdresse($f) ? trim((string) $f->nom) : '', $fiches))));
        }
        do {
            $avant = count($fiches);
            $autres = [];
            foreach ($fiches as $f) {
                $this->estSienne($f) ? $this->absorber($f, $workspaceId) : $autres[] = $f;
            }
            $fiches = $autres;
        } while (count($fiches) < $avant);

        return $fiches;
    }

    /** Cette fiche, ou cette ligne d'une autre table, AU MÊME NUMÉRO, est-elle à elle ? */
    public function estSienne(stdClass $f): bool
    {
        return $this->reconnueSansAdresse($f) || $this->memeNom((string) $f->nom)
            || ($this->memeAdresse($f) && (trim((string) $f->nom) === '' ? ! $this->partagee($f) : ($this->noms === [] ? ! $this->ambigue : $this->proche((string) $f->nom))));
    }

    private function reconnueSansAdresse(stdClass $f): bool
    {
        return (isset($this->ids[(int) $f->id]) && ($this->enPlus === null || self::estUneFiche($f))) || ($this->enPlus === null && isset($this->cles[trim((string) $f->person_key)]));
    }

    private function memeAdresse(stdClass $f): bool
    {
        $adresse = mb_strtolower(trim((string) $f->email));

        return ($adresse !== '' && isset($this->empreintes[ListeSuppression::empreinte($adresse)])) || isset($this->empreintes[trim((string) $f->empreinte)])
            || ($this->enPlus !== null && (isset($this->cles[trim((string) $f->person_key)]) || isset($this->ids[(int) $f->id]))); // reliée à sa fiche
    }

    /** Porte-t-elle ce nom ? */
    public function memeNom(string $nom): bool
    {
        return isset($this->noms[self::cleNom($nom)]);
    }

    /** Son nom, en entier : sans nom, un seul mot ou une initiale ne le disent pas. */
    public function sonNomEntier(string $nom): bool
    {
        return $this->memeNom($nom) && count(array_filter(self::mots($nom), static fn (string $m): bool => mb_strlen($m) > 1)) > 1;
    }

    /** Un nom connu, et ce n'est aucun des siens, même à une initiale près. */
    public function autreNom(string $nom): bool
    {
        return trim($nom) !== '' && $this->noms !== [] && ! $this->memeNom($nom) && ! $this->proche($nom);
    }

    /** Deux noms connus, et ce n'est pas le même, même à une initiale près. */
    public static function nomsDifferents(string $a, string $b): bool
    {
        return trim($a) !== '' && trim($b) !== '' && self::cleNom($a) !== self::cleNom($b) && ! self::nomsProches($a, $b);
    }

    /** L'un de ses noms, à une initiale près, sans qu'un autre de ses noms possibles le démente (« J. » connue comme « Jeanne » n'est pas « Julie »). */
    private function proche(string $nom): bool
    {
        $connus = array_map('strval', array_keys($this->noms));
        foreach ($this->enPlus === null ? [] : $this->enAttente as [$l]) { // « J. Martin », quand Julien et Jeanne ont la même adresse
            if (self::nomsProches((string) $l->nom, $nom) && array_filter($connus, static fn (string $m): bool => self::nomsProches($m, (string) $l->nom)) === []) {
                return false;
            }
        }
        foreach ($connus as $n) {
            if (self::nomsProches($n, $nom) && array_filter($connus, static fn (string $m): bool => self::nomsProches($m, $n) && ! self::nomsProches($m, $nom)) === []) {
                return true;
            }
        }

        return false;
    }

    /** L'un de ses noms contient-il celui-ci, ou l'inverse ? */
    private function contenu(string $nom): bool
    {
        $mots = self::mots($nom);
        foreach (array_keys($this->noms) as $n) {
            $siens = self::mots((string) $n);
            if (array_diff($mots, $siens) === [] || array_diff($siens, $mots) === []) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $noms */
    private static function tousProches(array $noms): bool
    {
        foreach ($noms as $i => $a) {
            foreach (array_slice($noms, $i + 1) as $b) {
                if (! self::nomsProches($a, $b)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Le même nom, dans un ordre ou l'autre, où un prénom peut n'être que son initiale. Un mot entier au moins est commun. */
    private static function nomsProches(string $a, string $b): bool
    {
        [$a, $b] = [self::mots($a), self::mots($b)];
        if ($a === [] || count($a) !== count($b)) {
            return false;
        }
        foreach (array_keys($b) as $debut) {
            $entiers = 0;
            foreach ([...array_slice($b, $debut), ...array_slice($b, 0, $debut)] as $i => $mot) {
                if ($mot === $a[$i]) {
                    $entiers += strlen($mot) > 1 ? 1 : 0;
                } elseif (min(strlen($mot), strlen($a[$i])) !== 1 || $mot[0] !== $a[$i][0]) {
                    continue 2;
                }
            }
            if ($entiers > 0) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function mots(string $nom): array
    {
        return array_values(array_filter(explode(' ', $nom), static fn (string $m): bool => $m !== ''));
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->ids);
    }

    /** @return list<string> */
    public function cles(): array
    {
        return array_map('strval', array_keys($this->cles));
    }

    /** @return list<string> empreintes de ses adresses */
    public function empreintes(): array
    {
        return array_map('strval', array_keys($this->empreintes));
    }

    /**
     * Ces empreintes, et celles que la base calcule pour ses adresses en clair écrites avec une majuscule accentuée. Pour chercher, jamais pour enregistrer.
     *
     * @param  list<string>  $empreintes
     * @return list<string>
     */
    public function empreintesEnBase(array $empreintes): array
    {
        $enPlus = array_map(fn (string $e): array => ($a = $this->adresse($e)) === null ? [] : FormesAdresse::empreintesEnBase($a), $empreintes);

        return array_values(array_unique(array_merge($empreintes, ...$enPlus)));
    }

    /** L'une de ses adresses en clair, si on la connaît. */
    public function adresse(string $empreinte): ?string
    {
        foreach (array_keys($this->adresses) as $a) {
            if (ListeSuppression::empreinte((string) $a) === $empreinte) {
                return (string) $a;
            }
        }

        return null;
    }

    /** @return list<string> ses noms, sous la forme que compare {@see self::estSienne()} */
    public function noms(): array
    {
        return array_map('strval', array_keys($this->noms));
    }

    /** Une fiche, ou une ligne d'une autre table (`id` nul si elle n'est reliée à aucune fiche), que l'appelant sait être à elle. */
    public function reprendre(stdClass $ligne): void
    {
        $this->absorberAilleurs($ligne);
    }

    /** Un nom écrit en SQL, ramené à la forme que compare {@see self::estSienne()}. */
    public static function nomSql(string $expression): string
    {
        return "normalize_name(regexp_replace({$expression}, '" . self::LIAISONS . "', ' ', 'g'))";
    }

    /** @return list<string> ses numéros dans cet espace, ou dans tous */
    public function numeros(?string $workspaceId = null): array
    {
        $lus = $workspaceId === null ? array_replace([], ...array_values($this->numeros)) : $this->numeros[$workspaceId] ?? [];

        return array_map('strval', array_keys($lus));
    }

    /** Ce numéro est-il sur l'une de ses fiches contact ? Sinon aucune marque ne le protège. */
    public function surSaFiche(string $workspaceId, string $numero): bool
    {
        return isset($this->surFiche[$workspaceId][$numero]);
    }

    /**
     * Les numéros d'un champ, sous une seule écriture ; illisible : le champ tel quel.
     *
     * @return list<string>
     */
    public static function numerosDe(string $champ): array
    {
        return trim($champ) === '' ? [] : (NumerosDuChamp::lire($champ) ?: [trim($champ)]);
    }

    /**
     * La même clé que le nom soit écrit « prénom nom » ou « nom prénom », où que soit la coupure : les mots gardent leur suite, seul le premier
     * change. « Jean Martin Pierre » et « Pierre Martin Jean » restent deux personnes.
     */
    private static function cleNom(string $nom): string
    {
        $mots = self::mots($nom);
        $suites = [];
        foreach (array_keys($mots) as $i) {
            $suites[] = implode(' ', [...array_slice($mots, $i), ...array_slice($mots, 0, $i)]);
        }

        return $suites === [] ? '' : min($suites);
    }

    /** Une fiche contact porte `corbeille` ({@see self::COLONNES}) ; une ligne d'une autre table, non. */
    private function absorberLigne(stdClass $l, ?string $workspaceId): void
    {
        isset($l->corbeille) ? $this->absorber($l, $workspaceId) : $this->absorberAilleurs($l, $workspaceId);
    }

    /** Son identifiant est le sien : une fiche contact, ou une ligne de la file (identifiant négatif). Ailleurs, `id` n'est qu'un lien vers une fiche. */
    private static function estUneFiche(stdClass $l): bool
    {
        return isset($l->corbeille) || (int) $l->id < 0;
    }

    private function absorber(stdClass $f, ?string $workspaceId = null): void
    {
        $this->ids[(int) $f->id] = true;
        $this->ajouter($f->person_key, $f->email, $f->empreinte, $f->nom);
        if ($workspaceId !== null) {
            $this->noterNumero($workspaceId, $f->phone);
            $this->surFiche[$workspaceId] = ($this->surFiche[$workspaceId] ?? []) + array_fill_keys(self::numerosDe((string) $f->phone), true);
        }
    }

    private function absorberAilleurs(stdClass $l, ?string $workspaceId = null): void
    {
        if ($l->id !== null && ! isset($this->ids[(int) $l->id])) {
            $sure = self::estUneFiche($l);
            if (! $sure) {
                $this->liees[(int) $l->id] = true;
            }
            if ($sure || $this->enPlus === null) {
                $this->ids[(int) $l->id] = true;
            }
        }
        $this->ajouter($l->person_key, $l->email, $l->empreinte, $l->nom);
        if ($workspaceId !== null) {
            $this->noterNumero($workspaceId, $l->phone);
        }
    }

    private function noterNumero(string $workspaceId, ?string $champ): void
    {
        foreach (self::numerosDe((string) $champ) as $n) {
            $this->numeros[$workspaceId][$n] = true;
        }
    }

    private function ajouter(?string $cle, ?string $adresse, ?string $empreinte, ?string $nom): void
    {
        $adresse = mb_strtolower(trim((string) $adresse));
        foreach (['cles' => [trim((string) $cle)], 'adresses' => [$adresse], 'empreintes' => [trim((string) $empreinte), $adresse === '' ? '' : ListeSuppression::empreinte($adresse)], 'noms' => [self::cleNom((string) $nom)]] as $genre => $valeurs) {
            foreach ($valeurs as $valeur) {
                if ($valeur !== '' && ($genre === 'noms' || ! isset($this->ignorees[$valeur]))) {
                    $this->{$genre}[$valeur] = true;
                }
            }
        }
    }

    /**
     * @param  'contact_id'|'person_key'|'email'|'empreinte'|'telephone'  $genre
     * @param  list<string>  $valeurs
     * @return list<stdClass>
     */
    private static function lireAilleurs(string $workspaceId, string $genre, array $valeurs): array
    {
        $requetes = $liees = [];
        foreach (self::AILLEURS as $table => $colonnes) {
            if (isset($colonnes[$genre])) {
                $colonne = $genre === 'telephone' ? "regexp_replace({$colonnes[$genre]}, '[^0-9]', '', 'g')" : $colonnes[$genre];
                $requetes[] = self::requeteAilleurs($table) . " WHERE workspace_id = ? AND {$colonne} IN (" . self::places($valeurs) . ')';
                array_push($liees, $workspaceId, ...$valeurs);
            }
        }

        return LecturesDuReleve::lire(implode(' UNION ALL ', $requetes), $liees);
    }

    /** `id` : le contact relié, jamais l'identifiant de la ligne, rendu dans `ligne` avec sa table si `$source`. */
    private static function requeteAilleurs(string $table, bool $source = false): string
    {
        $c = self::AILLEURS[$table] + ['contact_id' => 'NULL::bigint', 'person_key' => 'NULL', 'email' => 'NULL', 'empreinte' => 'NULL'];

        return "SELECT {$c['contact_id']} AS id, {$c['person_key']}::text AS person_key, {$c['telephone']}::text AS phone, {$c['email']}::text AS email, {$c['empreinte']}::text AS empreinte,
            normalize_name(regexp_replace({$c['nom']}, '" . self::LIAISONS . "', ' ', 'g')) AS nom, ({$c['nom']})::text AS nom_ecrit" . ($source ? ", '{$table}' AS origine, id::text AS ligne" : '') . " FROM {$table}";
    }

    /** @param  list<string>  $valeurs */
    private static function places(array $valeurs): string
    {
        return implode(', ', array_fill(0, count($valeurs), '?'));
    }
}
