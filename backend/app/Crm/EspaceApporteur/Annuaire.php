<?php

namespace App\Crm\EspaceApporteur;

use App\Crm\Referentiels\LibellesNaf;
use App\Crm\Referentiels\ReferentielSecteurs;
use App\Crm\Sites\SiteFiable;
use App\Support\EspaceApporteur\VoisinsDepartements;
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
 * NOM MASQUÉ quand il contient celui d'une personne connue de la fiche ({@see NomsDePersonnes}) ; une enseigne ou un site
 * qui le contient vaut null. Masqué aussi quand une personne de cette entreprise a été retirée (`contacts_retires` n'en garde
 * qu'une empreinte : impossible de comparer), enseigne et site compris. Rien d'autre ne doit le trahir : absent d'une recherche par texte, rangé par SIREN après les
 * noms visibles de son rang, et absent d'une liste coupée (y figurer dirait où tombe son nom).
 *
 * ÉCARTÉES, en recherche comme en fiche : toute fiche dont la forme juridique n'est pas dans la liste fermée `FORMES`
 * (donc entreprises individuelles, groupements de personnes et formes inconnues) ; les personnes physiques, non
 * diffusibles, fermées, supprimées, radiées ou en doublon ; les opposées et « à ne pas démarcher » (`OppositionsEntreprise`).
 *
 * PAGES PLEINES : les filtres et les exclusions de la fiche sont en SQL ; les oppositions, lues au moment de la requête,
 * s'appliquent à des CANDIDATS (jusqu'à 1 000) AVANT la pagination. À appeler dans le contexte d'espace.
 *
 * Les conditions ci-dessous sont celles des index de V4-01, MOT POUR MOT : les récrire rend les index muets.
 */
final class Annuaire
{
    public const PAR_PAGE = 20;

    public const TOTAL_MAX = 500;

    private const CANDIDATS_MAX = 1000;

    private const LOT = 250;

    /**
     * Liste FERMÉE des formes juridiques INSEE admises : des personnes morales. Absents, donc écartés : « 1… » (personnes
     * physiques), « 2… » (indivisions, sociétés de fait ou en participation) et tout code inconnu.
     * En expression régulière : au-delà de 100 valeurs, PostgreSQL ne reconnaît plus un IN dans le prédicat d'un index.
     */
    private const FORMES = '3110|3120|3205|3210|3220|3290|'
        . '4110|4120|4130|4140|4150|4160|'
        . '5191|5192|5193|5194|5195|5196|5202|5203|5306|5307|5308|5309|5370|5385|5410|5415|'
        . '5422|5426|5430|5431|5432|5442|5443|5451|5453|5454|5455|5458|5459|5460|5470|5485|'
        . '5498|5499|5505|5510|5515|5520|5522|5525|5530|5531|5532|5542|5543|5546|5547|5548|'
        . '5551|5552|5553|5554|5555|5558|5559|5560|5570|5585|5599|5605|5610|5615|5620|5622|'
        . '5625|5630|5631|5632|5642|5643|5646|5647|5648|5651|5652|5653|5654|5655|5658|5659|'
        . '5660|5670|5685|5699|5710|5720|5770|5785|5800|'
        . '6100|6210|6220|6316|6317|6318|6411|6511|6521|6532|6533|6534|6535|6536|6537|6538|'
        . '6539|6540|6541|6542|6543|6544|6551|6554|6558|6560|6561|6562|6563|6564|6565|6566|'
        . '6567|6568|6569|6571|6572|6573|6574|6575|6576|6577|6578|6585|6588|6589|6595|6596|'
        . '6597|6598|6599|6901|'
        . '7111|7112|7113|7120|7150|7160|7171|7172|7179|7190|7210|7220|7225|7229|7230|7312|'
        . '7313|7321|7322|7323|7331|7340|7341|7342|7343|7344|7345|7346|7347|7348|7349|7351|'
        . '7352|7353|7354|7355|7356|7357|7361|7362|7363|7364|7365|7366|7367|7371|7372|7373|'
        . '7378|7379|7381|7382|7383|7384|7385|7389|7410|7430|7450|7470|7490|'
        . '8110|8120|8130|8140|8150|8160|8170|8190|8210|8250|8290|8310|8311|8410|8420|8450|'
        . '8470|8490|'
        . '9110|9150|9210|9220|9221|9222|9223|9224|9230|9240|9260|9300|9900|9970';

    private const PRESENTABLE = "deleted_at IS NULL AND siren IS NOT NULL AND denomination IS NOT NULL AND country_code = 'FR'"
        . " AND legal_form ~ '^(" . self::FORMES . ")$' AND denomination NOT LIKE '%[ND]%' AND COALESCE(metadata->>'personne_physique', '') <> 'true'"
        . ' AND insee_non_diffusible_le IS NULL AND insee_ferme_le IS NULL'
        . " AND COALESCE(archive_reason, '') NOT IN ('non_diffusible', 'entreprise_radiee', 'duplicate', 'manual')";

    private const SITE_FIABLE = "website <> '' AND (COALESCE(website_method, '') NOT LIKE 'guess%'"
        . " OR COALESCE(metadata -> 'site_entreprise' ->> 'statut', '') IN ('verifie', 'trouve-verifie'))";

    private const RESEAUX = 'linkedin\.com|lnkd\.in|viadeo\.com|xing\.com|facebook\.com|fb\.com|fb\.me|instagram\.com|twitter\.com|x\.com|threads\.net|tiktok\.com|youtube\.com|pinterest\.(com|fr)|about\.me|linktr\.ee|medium\.com|github\.com'
        . '|wa\.me|wa\.link|whatsapp\.com|t\.me|telegram\.(me|org|dog)|bsky\.(app|social)|snapchat\.com|m\.me|messenger\.com|signal\.(me|group)|threads\.com|vk\.com';

    private const COMMUNE = '(CASE WHEN commune_code IS NULL THEN insee ELSE commune_code END)';

    private const COLONNES = ['id', 'siren', 'siret', 'denomination', 'legal_form', 'enseigne', 'naf', 'naf_rev2', 'sector_main', 'effectif_range',
        'city', 'city_name', 'department_code', 'email_generic', 'phone', 'website', 'website_method', 'linkedin_url', 'signals', 'metadata'];

    public function __construct(private readonly OppositionsEntreprise $oppositions, private readonly PersonnesDeLaFiche $personnes, private readonly NomsConnusDansLEspace $espace) {}

    /** @return array{version: string, page: int, par_page: int, total_borne: int, avertissement: ?string, entreprises: list<array<string, ?string>>} */
    public function rechercher(string $workspaceId, DemandeRecherche $demande): array
    {
        $rangs = $this->candidats($workspaceId, $demande);
        $parTexte = isset($demande->filtres['texte']);
        $visibles = $masquees = [];
        $nombre = $caches = 0;
        foreach (array_chunk(array_keys($rangs), self::LOT) as $lot) {
            $lignes = $this->base($workspaceId)->whereIn('id', $lot)->get()->keyBy('id');
            $enOrdre = array_values(array_filter(array_map(static fn (int $id): ?stdClass => $lignes->get($id), $lot)));
            foreach ($this->presentables($workspaceId, $enOrdre) as $f) {
                $rang = $rangs[(int) $f->id];
                if (! $f->nom_masque) {
                    $visibles[$rang][] = $f;
                    $nombre++;
                } elseif (! $parTexte) {
                    $masquees[$rang][(string) $f->siren] = $f;
                    $caches++;
                }
            }
            if ($nombre > self::TOTAL_MAX) {
                break;
            }
        }
        $tropLarge = $nombre + $caches > self::TOTAL_MAX || count($rangs) >= self::CANDIDATS_MAX;
        $retenues = [];
        foreach (array_unique(array_values($rangs)) as $rang) {
            $cachees = $tropLarge ? [] : ($masquees[$rang] ?? []);
            ksort($cachees, SORT_STRING);
            array_push($retenues, ...($visibles[$rang] ?? []), ...array_values($cachees));
        }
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
        $retenues = $ligne === null ? [] : $this->presentables($workspaceId, [$ligne]);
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
     * @return array<int, int> id => rang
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
        foreach ($rangs as $numero => $rang) {
            $requete = $this->filtree($workspaceId, $demande->filtres);
            if ($rang !== null) {
                $rang($requete);
            }
            $trouves = $requete->orderBy('denomination_normalized')->orderBy('id')->limit(self::CANDIDATS_MAX - count($ids))->pluck('id');
            foreach ($trouves as $id) {
                $ids[(int) $id] = $numero;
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
        $requete = DB::table('companies')->where('workspace_id', $workspaceId)->whereNull('deleted_at')->whereRaw(self::PRESENTABLE);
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
            ->selectRaw("signals -> 'legal' -> 'dirigeants' AS dirigeants")
            ->where('workspace_id', $workspaceId)->whereNull('deleted_at')->whereRaw(self::PRESENTABLE);
    }

    /**
     * Sans les opposées ; `nom_masque` dit si la dénomination porte le nom d'une personne connue, et une enseigne ou un site
     * qui le porte est déjà retiré.
     *
     * @param  list<stdClass>  $lignes
     * @return list<stdClass>
     */
    private function presentables(string $workspaceId, array $lignes): array
    {
        $personnes = $lignes === [] ? [] : $this->personnes->lire($workspaceId, $lignes);
        $ecartees = $this->oppositions->ecartees($workspaceId, $lignes, $personnes);
        $lignes = array_values(array_filter($lignes, static fn (stdClass $l): bool => ! isset($ecartees[(int) $l->id])));
        $retires = $this->sirensAvecRetrait($workspaceId, $lignes);
        $aVerifier = $boites = [];
        foreach ($lignes as $l) {
            $sien = NomsDePersonnes::aVerifier($personnes[(int) $l->id] ?? [], (string) $l->denomination, (string) $l->legal_form);
            $aVerifier[(int) $l->id] = $sien['mots'];
            foreach ($sien['mots'] as $mot) {
                $boites[$mot] = [...$boites[$mot] ?? [], ...$sien['boites']];
            }
        }
        $connus = $this->espace->parmi($workspaceId, $boites);
        foreach ($lignes as $l) {
            $retire = isset($retires[trim((string) $l->siren)]);
            // Un mot du nom est aussi quelqu'un dans l'espace : la boîte de la société redevient celle d'une personne.
            $societe = array_intersect_key(array_flip($aVerifier[(int) $l->id]), $connus) === [] ? (string) $l->denomination : '';
            $noms = NomsDePersonnes::connus($personnes[(int) $l->id] ?? [], $l->dirigeants, $societe, (string) $l->legal_form);
            $l->nom_masque = $retire || NomsDePersonnes::contient($l->denomination, $noms);
            $l->enseigne = $retire || NomsDePersonnes::contient($l->enseigne, $noms) ? null : $l->enseigne;
            $l->website = $retire || NomsDePersonnes::siteContient($l->website, $noms) ? null : $l->website;
        }

        return $lignes;
    }

    /**
     * @param  list<stdClass>  $lignes
     * @return array<string, true> les SIREN dont une personne a été retirée
     */
    private function sirensAvecRetrait(string $workspaceId, array $lignes): array
    {
        $sirens = array_map(static fn (stdClass $l): string => trim((string) $l->siren), $lignes);

        return array_fill_keys(DB::table('contacts_retires')->where('workspace_id', $workspaceId)->whereIn('siren', $sirens)->distinct()->pluck('siren')->map(static fn (mixed $s): string => trim((string) $s))->all(), true);
    }

    /** @return array<string, ?string> LISTE BLANCHE */
    private static function ligne(stdClass $f): array
    {
        $secteur = self::texte($f->sector_main);

        return [
            'siren' => trim((string) $f->siren),
            'siret' => self::texte($f->siret),
            'denomination' => $f->nom_masque ? NomsDePersonnes::LIBELLE : (string) $f->denomination,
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

    /**
     * Le site, sauf deviné et jamais vérifié ; jamais une valeur qui porte une adresse e-mail ou un identifiant, ni un autre
     * protocole que http(s) : l'appelant en fait un lien. Paramètres et ancre retirés. Une adresse de réseau social n'est rendue
     * que si elle dit être la page d'une organisation : « facebook.com/camille.x » peut être un profil personnel, le doute vaut null.
     */
    private static function site(stdClass $f): ?string
    {
        $site = self::texte(preg_replace('/[?#].*$/su', '', (string) $f->website));

        return $site === null || str_contains($site, '@') || preg_match('~^(?!https?://)[a-z][a-z0-9+.-]*://|[\p{Cc}<>"\\\\]~iu', $site) !== 0
            || self::profilPersonnel($site) || SiteFiable::estNonVerifie($f->website_method, $f->metadata) ? null : $site;
    }

    private static function profilPersonnel(string $site): bool
    {
        $adresse = mb_strtolower(rawurldecode((string) preg_replace('~^(https?:)?//~i', '', $site)));
        [$hote, $chemin] = [...preg_split('~[/\\\\]+~', $adresse, 2) ?: [], ''];
        if (preg_match('~(^|\.)(' . self::RESEAUX . ')$~', rtrim((string) preg_replace('/:\d*$/', '', $hote), '.')) !== 1) {
            return false;
        }

        return str_contains($chemin, '..') || preg_match('~^(company|school|showcase|pages)/+[^/]~', $chemin) !== 1;
    }

    /** Aucune colonne : la date de l'unité légale est gardée dans `metadata` par l'import INSEE (1900-01-01 = inconnue). */
    private static function dateCreation(stdClass $f): ?string
    {
        $date = json_decode((string) $f->metadata, true)['date_creation'] ?? null;

        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $date !== '1900-01-01' ? $date : null;
    }
}
