<?php

namespace App\Crm\EspaceApporteur;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Referentiels\LibellesNaf;
use App\Crm\Referentiels\ReferentielSecteurs;
use App\Crm\Sites\SiteFiable;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\EspaceApporteur\VoisinsDepartements;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V4-03 — lecture de l'annuaire d'entreprises pour l'espace apporteur. LECTURE SEULE, aucun champ de personne.
 *
 * LISTE BLANCHE : la réponse est construite clé par clé à partir de colonnes nommées ; une colonne ajoutée à `companies`
 * ne sort pas. Jamais de contact, d'e-mail, de téléphone ni d'adresse postale (elle peut porter « chez … »). Une
 * information absente ou douteuse (site deviné et jamais vérifié) vaut null.
 *
 * ÉCARTÉES, en recherche comme en fiche : toute fiche dont la catégorie juridique INSEE n'est pas connue comme société ou
 * organisme (4 chiffres, hors « 1… ») — donc les entreprises individuelles ET les formes inconnues, par prudence ; les
 * personnes physiques, non diffusibles, fermées, supprimées, radiées ou en doublon ; les entreprises à ne pas démarcher
 * (`NePasDemarcher`) ; les opposées (`StatutOpposition` : adresse, domaine, SIREN ; plus le téléphone).
 *
 * PAGES PLEINES : les filtres et les exclusions de la fiche sont en SQL ; les oppositions, lues au moment de la requête,
 * s'appliquent à des CANDIDATS (jusqu'à 1 000) AVANT la pagination. À appeler dans le contexte d'espace.
 *
 * Les trois conditions ci-dessous sont celles des index de V4-01, MOT POUR MOT : les récrire rend les index muets.
 */
final class Annuaire
{
    public const PAR_PAGE = 20;

    public const TOTAL_MAX = 500;

    private const CANDIDATS_MAX = 1000;

    private const LOT = 250;

    private const PRESENTABLE = "deleted_at IS NULL AND siren IS NOT NULL AND denomination IS NOT NULL AND country_code = 'FR'"
        . " AND legal_form ~ '^[2-9][0-9]{3}$' AND COALESCE(metadata->>'personne_physique', '') <> 'true'"
        . ' AND insee_non_diffusible_le IS NULL AND insee_ferme_le IS NULL'
        . " AND COALESCE(archive_reason, '') NOT IN ('non_diffusible', 'entreprise_radiee', 'duplicate', 'manual')";

    private const SITE_FIABLE = "website <> '' AND (COALESCE(website_method, '') NOT LIKE 'guess%'"
        . " OR COALESCE(metadata -> 'site_entreprise' ->> 'statut', '') IN ('verifie', 'trouve-verifie'))";

    private const COMMUNE = '(CASE WHEN commune_code IS NULL THEN insee ELSE commune_code END)';

    private const COLONNES = ['id', 'siren', 'siret', 'denomination', 'enseigne', 'naf', 'naf_rev2', 'sector_main', 'effectif_range',
        'city', 'city_name', 'department_code', 'email_generic', 'phone', 'website', 'website_method', 'metadata'];

    public function __construct(private readonly StatutOpposition $oppositions) {}

    /** @return array{version: string, page: int, par_page: int, total_borne: int, avertissement: ?string, entreprises: list<array<string, ?string>>} */
    public function rechercher(string $workspaceId, DemandeRecherche $demande): array
    {
        $candidats = $this->candidats($workspaceId, $demande);
        $retenues = [];
        foreach (array_chunk($candidats, self::LOT) as $lot) {
            $lignes = $this->base($workspaceId)->whereIn('id', $lot)->get()->keyBy('id');
            $enOrdre = array_values(array_filter(array_map(static fn (int $id): ?stdClass => $lignes->get($id), $lot)));
            array_push($retenues, ...$this->sansEcartees($workspaceId, $enOrdre));
            if (count($retenues) > self::TOTAL_MAX) {
                break;
            }
        }
        $tropLarge = count($retenues) > self::TOTAL_MAX || count($candidats) >= self::CANDIDATS_MAX;
        $retenues = array_slice($retenues, 0, self::TOTAL_MAX);

        return [
            'version' => 'v1',
            'page' => $demande->page,
            'par_page' => self::PAR_PAGE,
            'total_borne' => count($retenues),
            'avertissement' => $tropLarge ? 'trop_large' : null,
            'entreprises' => array_map(self::ligne(...), array_slice($retenues, ($demande->page - 1) * self::PAR_PAGE, self::PAR_PAGE)),
        ];
    }

    /** @return array<string, ?string>|null null : inconnue OU écartée, sans distinction */
    public function fiche(string $workspaceId, string $siret): ?array
    {
        $ligne = $this->base($workspaceId)->where('siren', substr($siret, 0, 9))->where('siret', $siret)->first();
        $retenues = $ligne === null ? [] : $this->sansEcartees($workspaceId, [$ligne]);
        if ($retenues === []) {
            return null;
        }
        $f = $retenues[0];

        return self::ligne($f) + ['adresse_commune' => self::ville($f), 'date_creation' => self::dateCreation($f)];
    }

    /**
     * Les identifiants, dans l'ordre, sans les oppositions. Tri « proximite » : le département de référence, puis ses
     * limitrophes, puis le reste, chacun par nom ; chaque rang est une requête, et on s'arrête dès qu'il y en a assez.
     *
     * @return list<int>
     */
    private function candidats(string $workspaceId, DemandeRecherche $demande): array
    {
        $rangs = [null];
        if ($demande->tri === 'proximite' && $demande->reference !== null) {
            $proches = [$demande->reference, ...VoisinsDepartements::de($demande->reference)];
            $rangs = [
                static fn (Builder $q): Builder => $q->where('department_code', $proches[0]),
                static fn (Builder $q): Builder => $q->whereIn('department_code', array_slice($proches, 1)),
                static fn (Builder $q): Builder => $q->where(static fn (Builder $r): Builder => $r->whereNull('department_code')->orWhereNotIn('department_code', $proches)),
            ];
        }
        $ids = [];
        foreach ($rangs as $rang) {
            $requete = $this->filtree($workspaceId, $demande->filtres);
            if ($rang !== null) {
                $rang($requete);
            }
            $trouves = $requete->orderBy('denomination_normalized')->orderBy('id')->limit(self::CANDIDATS_MAX - count($ids))->pluck('id');
            foreach ($trouves as $id) {
                $ids[] = (int) $id;
            }
            if (count($ids) >= self::CANDIDATS_MAX) {
                break;
            }
        }

        return $ids;
    }

    /** @param  array{departements?: list<string>, communes_insee?: list<string>, secteurs?: list<string>, naf?: list<string>, tranches_effectif?: list<string>, avec_site_web?: bool, texte?: string}  $filtres */
    private function filtree(string $workspaceId, array $filtres): Builder
    {
        $requete = DB::table('companies')->where('workspace_id', $workspaceId)->whereRaw(self::PRESENTABLE);
        foreach (['departements' => 'department_code', 'secteurs' => 'sector_main', 'naf' => 'naf', 'tranches_effectif' => 'effectif_range'] as $filtre => $colonne) {
            if (isset($filtres[$filtre])) {
                $requete->whereIn($colonne, $filtres[$filtre]);
            }
        }
        if (isset($filtres['communes_insee'])) {
            $requete->whereRaw(self::COMMUNE . ' IN (' . implode(', ', array_fill(0, count($filtres['communes_insee']), '?')) . ')', $filtres['communes_insee']);
        }
        if (isset($filtres['texte'])) {
            // Lu dans l'index couvrant : sous la RLS, un LIKE ne peut pas se servir de l'index trigrammes.
            $requete->whereRaw('denomination_normalized LIKE ?', ['%' . addcslashes($filtres['texte'], '\\%_') . '%']);
        }
        if (isset($filtres['avec_site_web'])) {
            $requete->whereRaw(($filtres['avec_site_web'] ? '' : 'NOT ') . 'EXISTS (SELECT 1 FROM companies s WHERE s.id = companies.id AND s.workspace_id = ? AND '
                . self::PRESENTABLE . ' AND ' . self::SITE_FIABLE . ')', [$workspaceId]);
        }

        return $requete;
    }

    private function base(string $workspaceId): Builder
    {
        return DB::table('companies')->select(self::COLONNES)->selectRaw(LibellesNaf::sqlLibelleSousClasse() . ' AS naf_libelle')
            ->where('workspace_id', $workspaceId)->whereRaw(self::PRESENTABLE);
    }

    /**
     * @param  list<stdClass>  $lignes
     * @return list<stdClass>
     */
    private function sansEcartees(string $workspaceId, array $lignes): array
    {
        if ($lignes === []) {
            return [];
        }
        $exclues = NePasDemarcher::exclues($workspaceId, array_map(static fn (stdClass $l): string => (string) $l->siren, $lignes));

        $sujets = [];
        foreach ($lignes as $l) {
            $sujets['a' . $l->id] = ['email' => $l->email_generic, 'siren' => (string) $l->siren];
            // Le domaine du site, jugé comme un domaine d'adresse (registre « domaine » et ses parents).
            $hote = parse_url(str_contains((string) $l->website, '://') ? (string) $l->website : 'https://' . $l->website, PHP_URL_HOST);
            if (is_string($hote) && $hote !== '') {
                $sujets['s' . $l->id] = ['email' => 'x@' . preg_replace('/^www\./i', '', $hote), 'siren' => null];
            }
        }
        $statuts = $this->oppositions->pourLignes($workspaceId, $sujets);
        $appelsRefuses = $this->telephonesOpposes($workspaceId, $lignes);

        return array_values(array_filter($lignes, static fn (stdClass $l): bool => ! isset($exclues[trim((string) $l->siren)])
            && ! ($statuts['a' . $l->id]['opposee'] ?? false)
            && ! ($statuts['s' . $l->id]['opposee'] ?? false)
            && ! isset($appelsRefuses[(int) $l->id])));
    }

    /**
     * Fiches dont le numéro est opposé, sous toutes ses formes : empreinte, numéro en clair dans `opt_out`
     * (effacement RGPD) et registre manuel de l'espace (portée « telephone »).
     *
     * @param  list<stdClass>  $lignes
     * @return array<int, true>
     */
    private function telephonesOpposes(string $workspaceId, array $lignes): array
    {
        $empreintes = $chiffres = $registre = [];
        foreach ($lignes as $l) {
            $brut = trim((string) $l->phone);
            if ($brut === '') {
                continue;
            }
            $id = (int) $l->id;
            foreach (NormaliseurTelephone::empreintesARechercher($brut) as $e) {
                $empreintes[$e][] = $id;
            }
            foreach (ListeSuppression::variantesTelephone($brut) as $v) {
                $chiffres[(string) preg_replace('/\D/', '', $v)][] = $id;
            }
            $e164 = NormaliseurTelephone::internationale($brut);
            if ($e164 !== null) {
                $registre[OppositionParCanal::empreinteTelephone($e164)][] = $id;
                $chiffres[substr($e164, 1)][] = $id;
            }
        }
        unset($chiffres['']);

        $trouvees = [];
        $noter = static function (array $index, iterable $valeurs) use (&$trouvees): void {
            foreach ($valeurs as $valeur) {
                foreach ($index[trim((string) $valeur)] ?? [] as $id) {
                    $trouvees[$id] = true;
                }
            }
        };
        if ($empreintes !== []) {
            $noter($empreintes, DB::table('opt_out')->whereIn('phone_hash', array_keys($empreintes))->pluck('phone_hash'));
        }
        if ($chiffres !== []) {
            $cles = array_map('strval', array_keys($chiffres));
            $enClair = "regexp_replace(phone, '[^0-9]', '', 'g')";
            $noter($chiffres, DB::table('opt_out')->whereNotNull('phone')
                ->whereRaw($enClair . ' IN (' . implode(', ', array_fill(0, count($cles), '?')) . ')', $cles)
                ->selectRaw($enClair . ' AS chiffres')->pluck('chiffres'));
        }
        if ($registre !== []) {
            $noter($registre, DB::table('envoi_oppositions_registre')->where('workspace_id', $workspaceId)
                ->where('portee', 'telephone')->whereIn('empreinte', array_keys($registre))->pluck('empreinte'));
        }

        return $trouvees;
    }

    /** @return array<string, ?string> LISTE BLANCHE */
    private static function ligne(stdClass $f): array
    {
        $secteur = self::texte($f->sector_main);

        return [
            'siren' => trim((string) $f->siren),
            'siret' => self::texte($f->siret),
            'denomination' => (string) $f->denomination,
            'enseigne' => self::texte($f->enseigne),
            'secteur' => $secteur,
            'secteur_libelle' => $secteur === null ? null : (ReferentielSecteurs::liste()[$secteur] ?? null),
            'naf' => self::texte($f->naf_rev2) ?? self::texte($f->naf),
            'naf_libelle' => self::texte($f->naf_libelle),
            'commune' => self::ville($f),
            'departement' => self::texte($f->department_code),
            'tranche_effectif' => self::texte($f->effectif_range),
            'site_web' => self::site($f),
        ];
    }

    private static function texte(mixed $valeur): ?string
    {
        $texte = trim((string) $valeur);

        return $texte === '' ? null : $texte;
    }

    /** La ville seule ; une saisie qui commence par « chez » ou « c/o » n'est pas une ville. */
    private static function ville(stdClass $f): ?string
    {
        $ville = self::texte($f->city_name) ?? self::texte($f->city);

        return $ville !== null && preg_match('~^(chez\b|c/o\b)~iu', $ville) === 1 ? null : $ville;
    }

    /** Le site, sauf deviné et jamais vérifié ; jamais une valeur qui porte une adresse e-mail ou un identifiant. */
    private static function site(stdClass $f): ?string
    {
        $site = self::texte($f->website);

        return $site === null || str_contains($site, '@') || SiteFiable::estNonVerifie($f->website_method, $f->metadata) ? null : $site;
    }

    /** Aucune colonne : la date de l'unité légale est gardée dans `metadata` par l'import INSEE (1900-01-01 = inconnue). */
    private static function dateCreation(stdClass $f): ?string
    {
        $date = json_decode((string) $f->metadata, true)['date_creation'] ?? null;

        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $date !== '1900-01-01' ? $date : null;
    }
}
