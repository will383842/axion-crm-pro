<?php

namespace App\Crm\Sites;

use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\FichesProtegees;
use App\Crm\Pharmacies\SelectionEnrichissement;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Presse\SiteMedia;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * RECHERCHE A : LE SITE CHERCHÉ PAR CLAUDE, PROUVÉ PAR NOUS (V3-17). Payant,
 * éteint par défaut (`CRM_CLAUDE_RECHERCHE_WEB_ACTIVE`).
 *
 * Fiches que l'étape gratuite a cherchées sans résultat, dans l'ordre des lots.
 * Un appel par fiche, avec une recherche web au plus. Claude ne fait que
 * PROPOSER trois adresses : seule la preuve par le SIREN (`PreuveSiren`, notre
 * lecteur, robots.txt et garde SSRF compris) écrit `website`.
 *
 * Marqueur `metadata.recherche_site` posé après chaque fiche, `etape` = `claude` :
 *   - `prouve`   : site écrit, méthode `claude-prouve`, statut `trouve-verifie` ;
 *   - `probable` : adresses gardées dans `candidats`, rien dans `website` ;
 *   - `aucun`    : aucune adresse recevable ;
 *   - `illisible`: réponse payée mais inexploitable (la fiche n'est pas repayée).
 *
 * Une fiche est écrite dès qu'elle est finie, dans sa propre transaction : un
 * arrêt brutal ne perd jamais plus d'un appel payé.
 */
final class RechercheSiteClaude
{
    public const ETAPE = 'claude';

    public const METHODE = 'claude-prouve';

    public const ADRESSES_MAX = 3;

    public const VERSION = 1;

    public const PAQUET = 40;

    public const CAS_USAGE = 'recherche_site_claude';

    /** Dernière fiche finie, par lot : une trace. La reprise tient au marqueur, posé sur chaque fiche. */
    public const TRAITEMENT = 'entreprises:chercher-site-claude:lot:';

    /** Une consigne ordinaire, pour l'estimation de `--dry-run` (caractères). */
    private const CONSIGNE_TYPE = 1500;

    private const SCHEMA = [
        'type' => 'object', 'required' => ['adresses'], 'additionalProperties' => false,
        'properties' => ['adresses' => ['type' => 'array', 'items' => ['type' => 'string']]],
    ];

    public const LIBELLES = [
        'fiches_lues' => 'fiches envoyées à Claude',
        'prouvees' => 'sites prouvés par le SIREN',
        'probables' => 'adresses probables, SIREN non trouvé (rien d\'écrit dans le site)',
        'aucune' => 'aucune adresse recevable',
        'illisibles' => 'réponses illisibles (payées)',
        'exclues' => 'jamais envoyées (opposée, protégée, personne ou modifiée)',
        'ecartees' => 'écartées (fiche modifiée pendant la recherche)',
    ];

    /** @var array<string, int> */
    public array $bilan;

    /** @var list<int> fiches dont le site vient d'être prouvé */
    public array $prouvees = [];

    /** @var array<int, true> vues dans cette exécution sans avoir été marquées */
    private array $sansMarque = [];

    public function __construct(
        private readonly string $workspaceId,
        private readonly AppelClaude $claude,
        private readonly PreuveSiren $preuve,
        private readonly FicheEnvoyable $fiches,
    ) {
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
    }

    /** Coût maximal d'une fiche, en micro-dollars. */
    public static function coutMaximal(): int
    {
        return AppelClaude::coutMaximal(BudgetClaude::POSTE_RECHERCHE_WEB, self::CONSIGNE_TYPE, (string) json_encode(self::SCHEMA));
    }

    /**
     * Au plus `$limite` fiches du lot. Rend le nombre de fiches parcourues.
     *
     * @param  Closure(): bool  $arreter  interrogé avant chaque fiche
     *
     * @throws ArretClaude
     */
    public function traiter(int $lot, ?int $limite, Closure $arreter): int
    {
        $parcourues = 0;
        while (true) {
            $combien = $limite === null ? self::PAQUET : min(self::PAQUET, $limite - $parcourues);
            if ($combien <= 0) {
                break;
            }
            [$sql, $liaisons] = PerimetreEnrichissement::selectionSansResultatSql($this->workspaceId, $lot, count($this->sansMarque) + $combien);
            $ids = array_filter(array_map(static fn (stdClass $f): int => (int) $f->id, DB::select($sql, $liaisons)), fn (int $id): bool => ! isset($this->sansMarque[$id]));
            $ids = array_slice(array_values($ids), 0, $combien);
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                if ($arreter()) {
                    break 2;
                }
                $this->sansMarque[$id] = true;
                $this->fiche($id, $lot);
                $parcourues++;
            }
        }

        return $parcourues;
    }

    /**
     * Les adresses recevables parmi celles de Claude : l'accueil de trois hôtes
     * au plus, jamais une adresse IP, un domaine bloqué, un annuaire ni une
     * plateforme partagée, même si Claude les rend.
     *
     * @param  array<mixed>  $adresses
     * @return list<string>
     */
    public static function recevables(array $adresses): array
    {
        $gardees = [];
        foreach ($adresses as $adresse) {
            $cible = is_string($adresse) && strlen($adresse) <= 300 ? LecturePageAccueil::cible($adresse) : null;
            if ($cible === null || ! LecturePageAccueil::urlValide($cible)) {
                continue;
            }
            $hote = (string) parse_url($cible, PHP_URL_HOST);
            $cle = (string) preg_replace('/^www\./', '', $hote);
            if (filter_var($hote, FILTER_VALIDATE_IP) !== false || self::bloque($cle) || CandidatsSite::estAnnuaire($hote) || EmailSiteVerifie::estPlateforme($cible)) {
                continue;
            }
            $gardees[$cle] ??= LecturePageAccueil::origine($cible) . '/';
        }

        return array_slice(array_values($gardees), 0, self::ADRESSES_MAX);
    }

    private static function bloque(string $hote): bool
    {
        foreach ((array) config('services.anthropic.domaines_bloques', []) as $domaine) {
            $domaine = strtolower((string) $domaine);
            if ($domaine !== '' && ($hote === $domaine || str_ends_with($hote, '.' . $domaine))) {
                return true;
            }
        }

        return false;
    }

    private function fiche(int $id, int $lot): void
    {
        $f = $this->fiches->lire($this->workspaceId, $id);
        if ($f === null) {
            $this->bilan['exclues']++;

            return;
        }
        try {
            $reponse = $this->claude->interroger(BudgetClaude::POSTE_RECHERCHE_WEB, self::consigne($f), self::SCHEMA);
        } finally {
            $this->claude->journaliser(BudgetClaude::POSTE_RECHERCHE_WEB, self::CAS_USAGE);
        }
        $this->bilan['fiches_lues']++;
        $candidats = $reponse === null ? [] : self::recevables((array) $reponse['adresses']);
        $site = $preuve = null;
        foreach ($candidats as $candidat) {
            if (($preuve = $this->preuve->prouver((string) $f->siren, $candidat)) !== null) {
                $site = $candidat;
                break;
            }
        }
        [$resultat, $compteur] = match (true) {
            $reponse === null => ['illisible', 'illisibles'],
            $site !== null => ['prouve', 'prouvees'],
            $candidats !== [] => ['probable', 'probables'],
            default => ['aucun', 'aucune'],
        };
        $recherche = ['etape' => self::ETAPE, 'resultat' => $resultat, 'lot' => $lot, 'le' => self::aujourdhui(), 'v' => self::VERSION]
            + ($resultat === 'probable' ? ['candidats' => $candidats] : []);
        if ($this->ecrire($id, $lot, $recherche, $site, $preuve) === 0) {
            $this->bilan['ecartees']++;

            return;
        }
        unset($this->sansMarque[$id]);
        $this->bilan[$compteur]++;
        if ($site !== null) {
            $this->prouvees[] = $id;
        }
    }

    private static function consigne(stdClass $f): string
    {
        return "Trouve le site internet officiel de l'entreprise française décrite ci-dessous. Fais une seule recherche web, puis réponds seulement par le JSON demandé.\n"
            . '« adresses » : au plus ' . self::ADRESSES_MAX . " adresses https de sites tenus par l'entreprise elle-même, la plus probable d'abord. Jamais un annuaire, un réseau social ni un article. Rien de probant : liste vide.\n"
            . TextePage::encadrer(FicheEnvoyable::identite($f));
    }

    /** @param  array<string, mixed>  $recherche */
    private function ecrire(int $id, int $lot, array $recherche, ?string $site, ?string $preuve): int
    {
        $objet = static fn (string $c): string => "CASE WHEN jsonb_typeof({$c}) = 'object' THEN {$c} ELSE '{}'::jsonb END";
        $marqueurs = [PerimetreEnrichissement::MARQUEUR => $recherche];
        $colonnes = '';
        $liaisons = [];
        if ($site !== null) {
            $marqueurs[SiteFiable::CLE] = ['statut' => SiteMedia::TROUVE_VERIFIE, 'url' => $site, 'preuve' => $preuve,
                'origine' => CandidatsSite::ORIGINE_CLAUDE, 'le' => self::aujourdhui(), 'v' => VerificationSite::VERSION];
            $colonnes = 'website = ?, website_method = ?,
                field_origins = ' . $objet('field_origins') . " || jsonb_build_object('website', ?::text),
                field_origins_at = " . $objet('field_origins_at') . " || jsonb_build_object('website', ?::text), ";
            $liaisons = [$site, self::METHODE, CandidatsSite::ORIGINE_CLAUDE, Carbon::now('UTC')->toIso8601String()];
        }

        return DB::transaction(function () use ($id, $lot, $objet, $marqueurs, $colonnes, $liaisons): int {
            DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
            CurseurTraitement::ecrire($this->workspaceId, self::TRAITEMENT . $lot, $id);

            return DB::update(
                "UPDATE companies SET {$colonnes}metadata = " . $objet('metadata') . ' || ?::jsonb WHERE ' . self::gardeSql(),
                [...$liaisons, json_encode($marqueurs, JSON_THROW_ON_ERROR), $id, $this->workspaceId],
            );
        });
    }

    /** La fiche est restée telle que lue : sans site, ouverte, non protégée, et cherchée sans résultat. */
    private static function gardeSql(): string
    {
        $marqueur = "metadata -> '" . PerimetreEnrichissement::MARQUEUR . "'";

        return "id = ? AND workspace_id = ? AND deleted_at IS NULL AND enriched_at IS NULL
                AND insee_ferme_le IS NULL AND insee_non_diffusible_le IS NULL
                AND COALESCE(field_origins ->> 'website', '') NOT IN ('declared', 'manual')
                AND (website IS NULL OR btrim(website) = '')
                AND {$marqueur} ->> 'etape' = 'candidats' AND {$marqueur} ->> 'resultat' = 'aucun'
                AND NOT " . SelectionEnrichissement::PHYSIQUE_SQL . '
                AND ' . FichesProtegees::conditionSql('companies.id', null, 'companies.workspace_id');
    }

    private static function aujourdhui(): string
    {
        return Carbon::now(VerificationSite::FUSEAU)->toDateString();
    }
}
