<?php

namespace App\Crm\Opposition;

use App\Crm\Telephone\NumerosDuChamp;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-15 — QUI refuse d'être appelé, quand on le sait : de quoi reconnaître ses fiches parmi celles qui portent le même numéro.
 *
 * La même personne, c'est la même clé, la même adresse, ou le même nom AU MÊME NUMÉRO : un homonyme ailleurs n'est jamais retenu. Un nom se
 * lit sans accent, sans trait d'union et dans les deux ordres (« Jean-Pierre Martin », « Martin Jean Pierre »).
 *
 * Elle peut n'être connue que d'une autre table (lettre, presse, santé, prospects) : son nom et ses numéros y sont lus aussi.
 */
final class PersonneDuRefus
{
    public const COLONNES = "id, person_key, phone, email::text AS email, NULL AS empreinte, normalize_name(regexp_replace(concat_ws(' ', first_name, last_name), '" . self::LIAISONS . "', ' ', 'g')) AS nom";

    /** Traits d'union, apostrophes, points : une classe SQL, apostrophe doublée. */
    private const LIAISONS = "[-_.''’‐‑–]+";

    /** Les autres tables où vit une personne : la colonne qui porte chaque sorte de renseignement. */
    private const AILLEURS = [
        'personnes' => ['contact_id' => 'contact_id', 'person_key' => 'person_key', 'email' => 'email', 'empreinte' => 'email_hash', 'telephone' => 'phone', 'nom' => "concat_ws(' ', first_name, last_name)"],
        'journalists' => ['contact_id' => 'contact_id', 'email' => 'email', 'telephone' => 'phone', 'nom' => "concat_ws(' ', first_name, last_name)"],
        'health_practitioners' => ['email' => 'email', 'telephone' => 'phone', 'nom' => "concat_ws(' ', prenom, nom)"],
        'commerciaux_collectes' => ['empreinte' => 'email_empreinte', 'telephone' => 'telephone', 'nom' => 'nom'],
    ];

    /** @var array<int, true> */
    private array $ids = [];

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

    /** @var array<string, true> espaces où elle a une fiche contact */
    private array $fiches = [];

    /** @var array<string, true> recherches déjà faites */
    private array $faites = [];

    public static function parAdresse(?string $adresse, ?string $personKey = null): self
    {
        $p = new self;
        $p->ajouter($personKey, $adresse, null, null);

        return $p;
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

    /**
     * Les fiches d'un espace qui répondent à une condition, avec de quoi reconnaître leur personne. Corbeille comprise.
     *
     * @param  list<mixed>  $valeurs
     * @return list<stdClass>
     */
    public static function lire(string $workspaceId, string $condition, array $valeurs): array
    {
        return array_values(DB::select('SELECT ' . self::COLONNES . " FROM contacts WHERE workspace_id = ? AND {$condition}", [$workspaceId, ...$valeurs]));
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
        $lignes = self::lireAilleurs($workspaceId, 'telephone', $chiffres);
        array_push($lignes, ...DB::select("SELECT NULL AS id, NULL AS person_key, NULL AS email, email_hash AS empreinte, '' AS nom FROM opt_out WHERE email_hash IS NOT NULL AND regexp_replace(phone, '[^0-9]', '', 'g') IN (" . self::places($chiffres) . ')', $chiffres));

        return array_values(array_filter($lignes, static fn (stdClass $l): bool => trim($l->person_key . $l->email . $l->empreinte . $l->nom) !== ''));
    }

    /** Sait-on de qui il s'agit ? Sinon il n'y a que le numéro. */
    public function connue(): bool
    {
        return $this->taille() > 0;
    }

    /** Ce qu'on sait d'elle : grandit à chaque fiche reconnue. */
    public function taille(): int
    {
        return count($this->ids) + count($this->cles) + count($this->adresses) + count($this->empreintes) + count($this->noms);
    }

    /** Absorbe, de proche en proche, ce que cet espace sait d'elle : par identifiant, adresse ou clé, jamais par son nom. */
    public function chercher(string $workspaceId): void
    {
        do {
            $avant = $this->taille();
            foreach (['id' => $this->ids, 'person_key' => $this->cles, 'email' => $this->adresses, 'empreinte' => $this->empreintes] as $genre => $connus) {
                $valeurs = array_values(array_filter(array_map('strval', array_keys($connus)), fn (string $v): bool => ! isset($this->faites["{$workspaceId}|{$genre}|{$v}"])));
                if ($valeurs === []) {
                    continue;
                }
                $this->faites += array_fill_keys(array_map(static fn (string $v): string => "{$workspaceId}|{$genre}|{$v}", $valeurs), true);
                $places = self::places($valeurs);
                // L'index des empreintes ne couvre que les fiches vivantes ; une adresse connue, elle, se cherche corbeille comprise.
                $condition = $genre === 'empreinte' ? "empreinte_adresse_sql(email::text) IN ({$places}) AND email IS NOT NULL AND deleted_at IS NULL" : "{$genre} IN ({$places})";
                foreach (self::lire($workspaceId, $condition, $valeurs) as $f) {
                    $this->absorber($f, $workspaceId);
                }
                foreach (self::lireAilleurs($workspaceId, $genre === 'id' ? 'contact_id' : $genre, $valeurs) as $l) {
                    $this->absorberAilleurs($l, $workspaceId);
                }
            }
        } while ($this->taille() > $avant);
    }

    /**
     * Absorbe, de proche en proche, celles de ces fiches (porteuses d'un même numéro) qui sont à elle.
     *
     * @param  list<stdClass>  $fiches
     * @return list<stdClass> les autres : celles d'autres personnes
     */
    public function reconnaitre(array $fiches, ?string $workspaceId = null): array
    {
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
        $adresse = mb_strtolower(trim((string) $f->email));

        return isset($this->ids[(int) $f->id]) || isset($this->cles[trim((string) $f->person_key)]) || isset($this->noms[self::cleNom((string) $f->nom)])
            || ($adresse !== '' && isset($this->empreintes[ListeSuppression::empreinte($adresse)])) || isset($this->empreintes[trim((string) $f->empreinte)]);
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

    public function aUneFiche(string $workspaceId): bool
    {
        return isset($this->fiches[$workspaceId]);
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
        $mots = array_values(array_filter(explode(' ', $nom), static fn (string $m): bool => $m !== ''));
        $suites = [];
        foreach (array_keys($mots) as $i) {
            $suites[] = implode(' ', [...array_slice($mots, $i), ...array_slice($mots, 0, $i)]);
        }

        return $suites === [] ? '' : min($suites);
    }

    private function absorber(stdClass $f, ?string $workspaceId = null): void
    {
        $this->ids[(int) $f->id] = true;
        $this->ajouter($f->person_key, $f->email, $f->empreinte, $f->nom);
        if ($workspaceId !== null) {
            $this->fiches[$workspaceId] = true;
            $this->noterNumero($workspaceId, $f->phone);
        }
    }

    private function absorberAilleurs(stdClass $l, ?string $workspaceId = null): void
    {
        if ($l->id !== null) {
            $this->ids[(int) $l->id] = true;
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
                if ($valeur !== '') {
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

        return array_values(DB::select(implode(' UNION ALL ', $requetes), $liees));
    }

    /** `id` : le contact relié, jamais l'identifiant de la ligne. */
    private static function requeteAilleurs(string $table): string
    {
        $c = self::AILLEURS[$table] + ['contact_id' => 'NULL::bigint', 'person_key' => 'NULL', 'email' => 'NULL', 'empreinte' => 'NULL'];

        return "SELECT {$c['contact_id']} AS id, {$c['person_key']}::text AS person_key, {$c['telephone']}::text AS phone, {$c['email']}::text AS email, {$c['empreinte']}::text AS empreinte,
            normalize_name(regexp_replace({$c['nom']}, '" . self::LIAISONS . "', ' ', 'g')) AS nom FROM {$table}";
    }

    /** @param  list<string>  $valeurs */
    private static function places(array $valeurs): string
    {
        return implode(', ', array_fill(0, count($valeurs), '?'));
    }
}
