<?php

namespace App\Crm\EspaceApporteur;

use App\Crm\Ingest\RapprochementApporteur;
use App\Crm\Referentiels\ReferentielSecteurs;
use App\Support\EspaceApporteur\VoisinsDepartements;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-03 — une demande de l'espace apporteur, lue et bornée. Entrée FERMÉE : un champ inconnu, un type faux ou une liste
 * trop longue = `requete_invalide`. Une liste ou un texte vide vaut « filtre absent ». Contrat :
 * `docs/contrats/espace-apporteur-v1.json`.
 */
final readonly class DemandeRecherche
{
    public const PAGE_MAX = 25;

    /** Longueur maximale de chaque liste, telle que reçue. */
    public const LISTES_MAX = ['departements' => 20, 'communes_insee' => 50, 'secteurs' => 10, 'naf' => 20, 'tranches_effectif' => 16];

    public const TEXTE_MIN = 3;

    public const TEXTE_MAX = 80;

    /** Tranches d'effectif de l'INSEE. */
    public const TRANCHES = ['NN', '00', '01', '02', '03', '11', '12', '21', '22', '31', '32', '41', '42', '51', '52', '53'];

    /** Une recherche doit en porter au moins un. */
    private const FILTRES_DE_TETE = ['secteurs', 'naf', 'departements', 'communes_insee', 'texte'];

    /** Communes à arrondissements : la base porte le code de l'arrondissement. */
    private const ARRONDISSEMENTS = ['75056' => [75101, 75120], '69123' => [69381, 69389], '13055' => [13201, 13216]];

    /** @param  array{departements?: list<string>, communes_insee?: list<string>, secteurs?: list<string>, naf?: list<string>, tranches_effectif?: list<string>, avec_site_web?: bool, texte?: string}  $filtres */
    private function __construct(public array $filtres, public ?string $reference, public string $tri, public int $page) {}

    public static function lire(string $corps): self
    {
        $champs = self::objet(json_decode($corps, false, 8), ['departement_reference', 'filtres', 'tri', 'page']);
        // Un champ présent mais nul est une demande mal formée : seul un champ ABSENT prend sa valeur par défaut.
        if (in_array(null, $champs, true)) {
            throw RequeteAnnuaireRefusee::invalide();
        }
        $page = $champs['page'] ?? 1;
        $tri = $champs['tri'] ?? 'proximite';
        $reference = $champs['departement_reference'] ?? null;
        if (! is_int($page) || $page < 1 || $page > self::PAGE_MAX || ! in_array($tri, ['proximite', 'nom'], true)
            || ($reference !== null && ! (is_string($reference) && VoisinsDepartements::connu($reference)))) {
            throw RequeteAnnuaireRefusee::invalide();
        }
        $filtres = self::filtres($champs['filtres'] ?? new stdClass);
        if (array_intersect(self::FILTRES_DE_TETE, array_keys($filtres)) === []) {
            throw RequeteAnnuaireRefusee::filtreRequis();
        }

        return new self($filtres, $reference, $tri, $page);
    }

    /** Le SIRET demandé : 14 chiffres, clé de Luhn. */
    public static function lireSiret(string $corps): string
    {
        $siret = self::objet(json_decode($corps, false, 8), ['siret'])['siret'] ?? null;
        if (! is_string($siret) || preg_match('/^[0-9]{14}$/D', $siret) !== 1 || RapprochementApporteur::chiffresLuhn($siret, 14) === null) {
            throw RequeteAnnuaireRefusee::invalide();
        }

        return $siret;
    }

    /** Empreinte À CLÉ des critères (filtres, référence, tri) : la même recherche donne la même, quel que soit l'ordre. */
    public function empreinte(): string
    {
        $cle = hash_hmac('sha256', 'espace-apporteur-filtres-v1', (string) config('app.key'));

        return hash_hmac('sha256', json_encode([$this->filtres, $this->reference, $this->tri], JSON_THROW_ON_ERROR), $cle);
    }

    /**
     * @param  list<string>  $admis
     * @return array<string, mixed>
     */
    private static function objet(mixed $valeur, array $admis): array
    {
        $champs = $valeur instanceof stdClass ? get_object_vars($valeur) : null;
        if ($champs === null || array_diff(array_map('strval', array_keys($champs)), $admis) !== []) {
            throw RequeteAnnuaireRefusee::invalide();
        }

        return $champs;
    }

    /** @return array{departements?: list<string>, communes_insee?: list<string>, secteurs?: list<string>, naf?: list<string>, tranches_effectif?: list<string>, avec_site_web?: bool, texte?: string} */
    private static function filtres(mixed $recus): array
    {
        // « [] » : un objet vide encodé par PHP.
        $f = $recus === [] ? [] : self::objet($recus, [...array_keys(self::LISTES_MAX), 'avec_site_web', 'texte']);
        // Une liste par instruction : PHP 8.3.6 plante (mémoire corrompue) si l'exception d'une liste refusée traverse un
        // tableau littéral en cours de construction.
        $sortie = [];
        foreach (array_keys(self::LISTES_MAX) as $nom) {
            $liste = self::liste($f, $nom);
            if ($liste !== []) {
                $sortie[$nom] = $nom === 'communes_insee' ? self::communes($liste) : $liste;
            }
        }
        if (array_key_exists('avec_site_web', $f)) {
            if (! is_bool($f['avec_site_web'])) {
                throw RequeteAnnuaireRefusee::invalide();
            }
            $sortie['avec_site_web'] = $f['avec_site_web'];
        }
        $texte = array_key_exists('texte', $f) ? self::texte($f['texte']) : '';

        return $texte === '' ? $sortie : $sortie + ['texte' => $texte];
    }

    /**
     * @param  array<string, mixed>  $filtres
     * @param  key-of<self::LISTES_MAX>  $nom
     * @return list<string> triée, sans doublon
     */
    private static function liste(array $filtres, string $nom): array
    {
        if (! array_key_exists($nom, $filtres)) {
            return [];
        }
        $recue = $filtres[$nom];
        if (! is_array($recue) || count($recue) > self::LISTES_MAX[$nom]) {
            throw RequeteAnnuaireRefusee::invalide();
        }
        $liste = [];
        foreach ($recue as $valeur) {
            if (! is_string($valeur)) {
                throw RequeteAnnuaireRefusee::invalide();
            }
            // « 6201Z » → « 62.01Z », l'écriture de la base.
            $valeur = $nom === 'naf' ? (string) preg_replace('/^([0-9]{2})([0-9]{2}[A-Z])$/D', '$1.$2', $valeur) : $valeur;
            if (! self::admise($nom, $valeur)) {
                throw RequeteAnnuaireRefusee::invalide();
            }
            $liste[] = $valeur;
        }
        $liste = array_values(array_unique($liste));
        sort($liste, SORT_STRING);

        return $liste;
    }

    /** @param  key-of<self::LISTES_MAX>  $nom */
    private static function admise(string $nom, string $valeur): bool
    {
        return match ($nom) {
            'departements' => VoisinsDepartements::connu($valeur),
            'communes_insee' => preg_match('/^([0-9]{2}|2[AB])[0-9]{3}$/D', $valeur) === 1,
            'secteurs' => array_key_exists($valeur, ReferentielSecteurs::liste()),
            'naf' => preg_match('/^[0-9]{2}\.[0-9]{2}[A-Z]$/D', $valeur) === 1,
            'tranches_effectif' => in_array($valeur, self::TRANCHES, true),
        };
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private static function communes(array $codes): array
    {
        $sortie = $codes;
        foreach ($codes as $code) {
            if (isset(self::ARRONDISSEMENTS[$code])) {
                array_push($sortie, ...array_map('strval', range(...self::ARRONDISSEMENTS[$code])));
            }
        }

        return $sortie;
    }

    /** Le texte, normalisé par la fonction SQL qui remplit `denomination_normalized` ; vide = filtre absent. */
    private static function texte(mixed $texte): string
    {
        if (! is_string($texte) || mb_strlen($texte) > self::TEXTE_MAX || preg_match('/\p{Cc}/u', $texte) === 1) {
            throw RequeteAnnuaireRefusee::invalide();
        }
        if (trim($texte) === '') {
            return '';
        }
        $normalise = trim((string) DB::selectOne('SELECT normalize_name(?) AS n', [trim($texte)])?->n);
        if (mb_strlen($normalise) < self::TEXTE_MIN) {
            throw RequeteAnnuaireRefusee::invalide();
        }

        return $normalise;
    }
}
