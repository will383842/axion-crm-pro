<?php

namespace App\Crm\EspaceApporteur;

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\StatutOpposition;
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
 * ne sort pas. Jamais de contact, d'e-mail, de téléphone, de site ni d'adresse postale (elle peut porter « chez … »).
 *
 * ÉCARTÉES, en recherche comme en fiche : toute fiche dont la catégorie juridique INSEE n'est pas connue comme société ou
 * organisme (4 chiffres, hors « 1… ») — donc les entreprises individuelles ET les formes inconnues, par prudence ; les
 * personnes physiques, non diffusibles, fermées, supprimées, radiées ou en doublon ; les entreprises à ne pas démarcher
 * (`NePasDemarcher`) ; les opposées (`StatutOpposition` : adresse, domaine, SIREN ; plus le téléphone).
 *
 * Les deux derniers filtres s'appliquent APRÈS la page SQL : une page peut compter moins de 25 lignes, jamais plus ;
 * `page_suivante` dit s'il reste des lignes à lire. À appeler dans le contexte d'espace.
 */
final class Annuaire
{
    public const PAR_PAGE = 25;

    public const PAGE_MAX = 20;

    private const COLONNES = ['id', 'siren', 'siret', 'denomination', 'naf', 'legal_form', 'effectif_range', 'postcode',
        'city', 'city_name', 'department_code', 'email_generic', 'phone', 'website'];

    public function __construct(private readonly StatutOpposition $oppositions) {}

    /**
     * @param  array{naf?: string, departement?: string, code_postal?: string}  $filtres  déjà validés, au moins un
     * @return array{resultats: list<array<string, ?string>>, page: int, page_suivante: bool}
     */
    public function rechercher(string $workspaceId, array $filtres, int $page): array
    {
        $requete = $this->base($workspaceId);
        if (isset($filtres['naf'])) {
            $requete->where('naf', $filtres['naf']);
        }
        if (isset($filtres['code_postal'])) {
            $requete->where('postcode', $filtres['code_postal']);
        }
        if (isset($filtres['departement'])) {
            $d = $filtres['departement'];
            $requete->whereIn('department_code', [$d, ...VoisinsDepartements::de($d)])
                ->orderByRaw('(department_code = ?) DESC', [$d]);
        }
        $lignes = $requete->orderBy('department_code')->orderBy('denomination')->orderBy('id')
            ->offset(($page - 1) * self::PAR_PAGE)->limit(self::PAR_PAGE + 1)->get();

        $retenues = $this->sansEcartees($workspaceId, array_values($lignes->take(self::PAR_PAGE)->all()));

        return [
            'resultats' => array_map(self::resume(...), $retenues),
            'page' => $page,
            'page_suivante' => $page < self::PAGE_MAX && $lignes->count() > self::PAR_PAGE,
        ];
    }

    /** @return array{id: int, fiche: array<string, ?string>}|null  null : inconnue OU écartée, sans distinction */
    public function fiche(string $workspaceId, string $siren): ?array
    {
        $ligne = $this->base($workspaceId)->where('siren', $siren)->first();
        $retenues = $ligne === null ? [] : $this->sansEcartees($workspaceId, [$ligne]);
        if ($retenues === []) {
            return null;
        }
        $f = $retenues[0];

        return ['id' => (int) $f->id, 'fiche' => self::resume($f) + [
            'code_postal' => $f->postcode,
            'effectif' => $f->effectif_range,
            'forme_juridique' => $f->legal_form,
        ]];
    }

    private function base(string $workspaceId): Builder
    {
        return DB::table('companies')->select(self::COLONNES)
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->whereNotNull('siren')
            ->whereNotNull('denomination')
            ->where('country_code', 'FR')
            ->whereRaw("legal_form ~ '^[2-9][0-9]{3}$'")
            ->whereRaw("COALESCE(metadata->>'personne_physique', '') <> 'true'")
            ->whereNull('insee_non_diffusible_le')
            ->whereNull('insee_ferme_le')
            ->whereRaw("COALESCE(archive_reason, '') NOT IN ('non_diffusible', 'entreprise_radiee', 'duplicate', 'manual')");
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
    private static function resume(stdClass $f): array
    {
        return [
            'siren' => trim((string) $f->siren),
            'siret' => $f->siret === null ? null : trim((string) $f->siret),
            'nom' => (string) $f->denomination,
            'ville' => $f->city_name ?? $f->city,
            'departement' => $f->department_code,
            'naf' => $f->naf,
        ];
    }
}
