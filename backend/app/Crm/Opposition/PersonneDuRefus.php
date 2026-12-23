<?php

namespace App\Crm\Opposition;

use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-15 — QUI refuse d'être appelé, quand on le sait : de quoi reconnaître ses fiches parmi celles qui portent le même numéro.
 *
 * Même règle que {@see EffacementCoordonneesFiches::numerosPersonnels()} : la même personne, c'est la même adresse ou le même nom au même
 * numéro ; et la même clé de personne. Un nom ne se compare QU'ENTRE porteurs d'un même numéro : un homonyme ailleurs n'est jamais retenu.
 */
final class PersonneDuRefus
{
    private const COLONNES = 'id, person_key, phone, email::text AS email, ' . EffacementCoordonneesFiches::CLE_NOM . ' AS cle_nom';

    /** @var array<int, true> */
    private array $ids = [];

    /** @var array<string, true> clés de personne */
    private array $cles = [];

    /** @var array<string, true> adresses en minuscules */
    private array $adresses = [];

    /** @var array<string, true> empreintes d'adresse */
    private array $empreintes = [];

    /** @var array<string, true> empreintes de nom */
    private array $noms = [];

    public static function parAdresse(?string $adresse, ?string $personKey = null): self
    {
        $p = new self;
        $p->ajouter($personKey, $adresse, null);

        return $p;
    }

    /** Quand l'adresse en clair n'est plus connue (lien de désinscription). */
    public static function parEmpreinte(?string $empreinte): self
    {
        $p = new self;
        $p->empreintes = $empreinte === null || $empreinte === '' ? [] : [$empreinte => true];

        return $p;
    }

    /** Le journaliste et le contact qui lui est relié, corbeille comprise. */
    public static function journaliste(int $id): self
    {
        $p = new self;
        $j = DB::selectOne('SELECT contact_id, email::text AS email, ' . EffacementCoordonneesFiches::CLE_NOM . ' AS cle_nom FROM journalists WHERE id = ?', [$id]);
        if ($j !== null) {
            $p->ajouter(null, $j->email, $j->cle_nom);
            $p->ids = $j->contact_id === null ? [] : [(int) $j->contact_id => true];
        }

        return $p;
    }

    /**
     * Un prospect apporteur : l'empreinte de son adresse, et son nom complet, dont on ignore où finit le prénom.
     *
     * @param  list<string>  $fiches  identifiants de ses fiches collectées
     * @param  list<string>  $empreintes
     */
    public static function prospect(string $workspaceId, array $fiches, array $empreintes): self
    {
        $p = new self;
        $p->empreintes = array_fill_keys(array_filter($empreintes, static fn (string $e): bool => $e !== ''), true);
        $noms = [];
        foreach (DB::table('commerciaux_collectes')->where('workspace_id', $workspaceId)->whereIn('id', $fiches)->whereNotNull('nom')->pluck('nom') as $nom) {
            $mots = array_values(array_filter((array) preg_split('/\s+/u', trim((string) $nom))));
            for ($i = 1; $i < count($mots); $i++) {
                [$debut, $fin] = [implode(' ', array_slice($mots, 0, $i)), implode(' ', array_slice($mots, $i))];
                array_push($noms, "{$debut}_{$fin}", "{$fin}_{$debut}");
            }
        }
        foreach ($noms === [] ? [] : DB::select("SELECT encode(digest(normalize_name(n), 'sha256'), 'hex') AS cle FROM jsonb_array_elements_text(?::jsonb) AS n", [json_encode($noms, JSON_THROW_ON_ERROR)]) as $l) {
            $p->noms[(string) $l->cle] = true;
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

    /** Absorbe ses fiches de cet espace, trouvées par identifiant, adresse ou clé (chacun son index). Rend vrai s'il y en a. */
    public function chercher(string $workspaceId): bool
    {
        $fiches = [];
        foreach (['id' => array_keys($this->ids), 'email' => array_map('strval', array_keys($this->adresses)), 'person_key' => array_map('strval', array_keys($this->cles))] as $colonne => $valeurs) {
            if ($valeurs !== []) {
                array_push($fiches, ...self::lire($workspaceId, $colonne . ' IN (' . implode(', ', array_fill(0, count($valeurs), '?')) . ')', $valeurs));
            }
        }
        array_map($this->absorber(...), $fiches);

        return $fiches !== [];
    }

    /**
     * Absorbe, de proche en proche, celles de ces fiches (porteuses d'un même numéro) qui sont à elle.
     *
     * @param  list<stdClass>  $fiches
     * @return list<stdClass> les autres : celles d'autres personnes
     */
    public function reconnaitre(array $fiches): array
    {
        do {
            $avant = count($fiches);
            $fiches = array_values(array_filter($fiches, fn (stdClass $f): bool => ! $this->absorberSiSienne($f)));
        } while (count($fiches) < $avant);

        return $fiches;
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

    private function absorberSiSienne(stdClass $f): bool
    {
        $adresse = mb_strtolower(trim((string) $f->email));
        $sienne = isset($this->ids[(int) $f->id]) || isset($this->cles[trim((string) $f->person_key)]) || isset($this->noms[(string) $f->cle_nom])
            || ($adresse !== '' && (isset($this->adresses[$adresse]) || isset($this->empreintes[ListeSuppression::empreinte($adresse)])));
        if ($sienne) {
            $this->absorber($f);
        }

        return $sienne;
    }

    private function absorber(stdClass $f): void
    {
        $this->ids[(int) $f->id] = true;
        $this->ajouter($f->person_key, $f->email, $f->cle_nom);
    }

    private function ajouter(?string $cle, ?string $adresse, ?string $nom): void
    {
        foreach (['cles' => trim((string) $cle), 'adresses' => mb_strtolower(trim((string) $adresse)), 'noms' => (string) $nom] as $genre => $valeur) {
            if ($valeur !== '') {
                $this->{$genre}[$valeur] = true;
            }
        }
    }
}
