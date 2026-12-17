<?php

namespace App\Crm\Collecte\Moteur;

use App\Contracts\BanGeocoder;
use App\Crm\Insee\LigneFicheInsee;
use App\Crm\Referentiels\Classement;
use App\Crm\Taxonomy;
use App\Crm\Telephone\NormaliseurTelephone;
use Illuminate\Support\Facades\Cache;

/**
 * V1-38 — d'une extraction brute à une fiche propre, ou à rien.
 *   - téléphone OU e-mail valide obligatoire : sinon pas de fiche, et le compteur `sans_contact` monte ;
 *   - code postal → département → région (`Classement`) ; un département donné par la page prime ;
 *   - ville seule : géocodeur BAN existant, réponse gardée en cache ; ville ambiguë (score bas, autre commune
 *     rendue) = département et région VIDES (compteur `ville_ambigue`), jamais devinés.
 * Rien n'est écrit en base.
 */
final class NormaliseFiche
{
    private const SCORE_MIN = 0.7;

    private const CACHE_SECONDES = 30 * 86_400;

    /** @var array{fiches: int, sans_contact: int, ville_geocodee: int, ville_ambigue: int} */
    private array $compteurs = ['fiches' => 0, 'sans_contact' => 0, 'ville_geocodee' => 0, 'ville_ambigue' => 0];

    /** @param  bool  $geocodage  false (essai) : ni géocodeur ni cache partagé ; une ville seule reste sans département */
    public function __construct(private readonly ?BanGeocoder $ban = null, private readonly bool $geocodage = true) {}

    /**
     * @param  array<string, string>  $brut  sortie d'`Extraction::extraire`
     * @return array{nom: ?string, prenom: ?string, telephone: ?string, email: ?string, code_postal: ?string, ville: ?string, departement: ?string, region: ?string, secteur: ?string}|null
     */
    public function normaliser(array $brut): ?array
    {
        $telephone = self::telephone($brut['telephone'] ?? '');
        $email = self::email($brut['email'] ?? '');
        if ($telephone === null && $email === null) {
            $this->compteurs['sans_contact']++;

            return null;
        }
        $cp = preg_replace('/\s+/', '', $brut['code_postal'] ?? '') ?? '';
        $cp = preg_match('/^\d{5}$/D', $cp) === 1 ? $cp : null;
        $ville = self::texte($brut['ville'] ?? '', 120);
        $dep = strtoupper(trim($brut['departement'] ?? ''));
        $dep = isset(Taxonomy::REGION_PAR_DEPARTEMENT[$dep]) ? $dep : Classement::departementDuCodePostal($cp);
        if ($dep === null && $cp === null && $ville !== null) {
            $dep = $this->departementDeLaVille($ville);
        }
        $this->compteurs['fiches']++;

        return [
            'nom' => self::texte($brut['nom'] ?? '', 190),
            'prenom' => self::texte($brut['prenom'] ?? '', 120),
            'telephone' => $telephone,
            'email' => $email,
            'code_postal' => $cp,
            'ville' => $ville,
            'departement' => $dep,
            'region' => Classement::regionDuDepartement($dep),
            'secteur' => array_key_exists($brut['secteur'] ?? '', Taxonomy::SECTEURS) ? $brut['secteur'] : null,
        ];
    }

    /** @return array{fiches: int, sans_contact: int, ville_geocodee: int, ville_ambigue: int} */
    public function compteurs(): array
    {
        return $this->compteurs;
    }

    /** Numéro français rendu en +33XXXXXXXXX ; international (+ ou 00) gardé s'il a de 8 à 15 chiffres. */
    public static function telephone(string $brut): ?string
    {
        $v = trim((string) preg_replace('/^tel:/i', '', trim($brut)));
        if ($v === '' || strlen($v) > 40 || preg_match('/^\+?[0-9 .()\/-]+$/D', $v) !== 1) {
            return null;
        }
        $chiffres = (string) preg_replace('/\D/', '', $v);
        $international = str_starts_with($v, '+') ? $chiffres : (str_starts_with($chiffres, '00') ? substr($chiffres, 2) : null);
        if ($international !== null && str_starts_with($international, '33')) {
            $chiffres = '0' . ltrim(substr($international, 2), '0');
            $international = null;
        }
        if ($international !== null) {
            return strlen($international) >= 8 && strlen($international) <= 15 ? '+' . $international : null;
        }

        return preg_match('/^0[1-9]\d{8}$/D', $chiffres) === 1 ? NormaliseurTelephone::internationale($chiffres) : null; // DOM : leur indicatif (+262, +590…)
    }

    public static function email(string $brut): ?string
    {
        $e = mb_strtolower(trim((string) preg_replace(['/^mailto:/i', '/\?.*$/s'], '', trim($brut))));

        return $e !== '' && strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? $e : null;
    }

    private static function texte(string $v, int $max): ?string
    {
        $v = trim((string) preg_replace('/\s+/u', ' ', $v));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Département d'une ville seule par la BAN (en cache), ou null si elle est ambiguë. */
    private function departementDeLaVille(string $ville): ?string
    {
        if (! $this->geocodage) {
            $this->compteurs['ville_ambigue']++;

            return null;
        }
        $cle = self::cle($ville);
        $r = Cache::remember('collecte:ban-ville:' . sha1($cle), self::CACHE_SECONDES, function () use ($ville): array {
            $g = ($this->ban ?? app(BanGeocoder::class))->geocode($ville);

            return $g === null ? [] : ['ville' => (string) $g->city, 'insee' => (string) $g->insee, 'cp' => (string) $g->postcode, 'score' => $g->confidence];
        });
        $dep = LigneFicheInsee::departementDeCommune($r['insee'] ?? null) ?? Classement::departementDuCodePostal($r['cp'] ?? null);
        if ($r === [] || $r['score'] < self::SCORE_MIN || self::cle($r['ville']) !== $cle || $dep === null) {
            $this->compteurs['ville_ambigue']++;

            return null;
        }
        $this->compteurs['ville_geocodee']++;

        return $dep;
    }

    private static function cle(string $ville): string
    {
        $a = (string) (\Normalizer::normalize(mb_strtolower($ville), \Normalizer::FORM_D) ?: mb_strtolower($ville));

        return trim((string) preg_replace(['/\p{Mn}/u', '/^(saint|sainte)\b/u', '/[^a-z0-9]+/'], ['', 'st', ' '], $a));
    }
}
