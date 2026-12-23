<?php

namespace App\Crm\Medias;

use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Presse\SiteMedia;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\TelephoneSiteVerifie;
use App\Crm\Sites\VerificationSite;
use App\Services\Domain\DomainFinderService;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * LE SITE D'UN MÉDIA ET SES COORDONNÉES PUBLIQUES : lecture seule, gratuite.
 *
 * Candidats : le site déjà vérifié sur la fiche du média, puis les adresses
 * tirées de son nom (`SiteMedia::candidats`). Retenu SEULEMENT si la page porte
 * le nom ET une preuve de média (`SiteMedia::juger`, la règle de
 * `crm:presse:verifier-sites`), ou si le SIREN y figure (accueil, puis mentions
 * légales). Jamais le domaine d'un autre média. HOMONYME : quand le SIREN du
 * média est connu et que les mentions légales n'en portent qu'un AUTRE, le nom
 * ne suffit plus, le site est rejeté.
 *
 * ── « N'EXISTE PAS » OU « PAS DE RÉPONSE » ───────────────────────────────
 *
 * Même contrat que `PreuveSiren::pasLu()` : une lecture sans page dont
 * `LecturePageAccueil` donne la `cause` (délai, connexion, 5xx, robots.txt
 * illisible, résolveur) est une PANNE, on ne sait rien ; elle est rendue à
 * l'appelant, qui ne conclut pas « aucun site ». Sans cause (4xx, page interdite
 * par robots.txt), ou domaine inexistant (`ExistenceDomaine`) : une RÉPONSE.
 * Le SIREN est cherché ici, avec la règle de `PreuveSiren`
 * (`DomainFinderService::sirensDansPage`) : l'accueil et les mentions sont déjà
 * lus pour juger le nom et l'homonyme, `PreuveSiren` les redemanderait au site.
 *
 * Coordonnées : mentions légales et 2 pages « contact » au plus (celles de
 * `EmailSiteVerifie`), pas l'accueil, où passent les publicités. Un 06 ou 07 lu
 * ailleurs que sur les mentions légales peut être celui d'une personne : rejeté.
 *
 * Toute lecture passe par `LecturePageAccueil` (robots.txt, SSRF, délai).
 */
final class RechercheMediaRegion
{
    public const CANDIDATS_MAX = 4;

    private const AUTRE_SIREN = 'autre';

    private const PANNE = 'panne';

    /** @var array<string, array{corps: string, finale: string, code: int}|false|null> pages du média en cours */
    private array $pages = [];

    /** @var array<string, array<string, true>> hôte → porteurs (« f:fiche » ou « m:média ») */
    private array $hotes = [];

    public function __construct(
        private readonly LecturePageAccueil $lecteur,
        private readonly DomainFinderService $finder,
        private readonly ExistenceDomaine $existence,
        private readonly string $workspaceId,
    ) {
        foreach (DB::select(
            'SELECT m.id, m.company_id, m.website AS media, c.website AS fiche
               FROM media m LEFT JOIN companies c ON c.id = m.company_id AND c.deleted_at IS NULL
              WHERE m.workspace_id = ? AND m.deleted_at IS NULL AND (m.website IS NOT NULL OR c.website IS NOT NULL)',
            [$workspaceId],
        ) as $l) {
            foreach ([$l->media, $l->fiche] as $site) {
                $hote = SiteMedia::hote($site);
                if ($hote !== null) {
                    $this->hotes[$hote][self::porteur((int) $l->id, $l->company_id)] = true;
                }
            }
        }
    }

    /**
     * Le site prouvé du média (`id`, `name`, `siren`, `company_id`, `fiche_siren`), et ce que les candidats ont
     * répondu : `reponses` jugées, `pannes`, sites rejetés pour un autre SIREN. Site null et `pannes` > 0 : on ne sait pas.
     *
     * @return array{site: array{url: string, preuve: string, methode: string, corps: string, finale: string}|null, reponses: int, pannes: int, autres_siren: int}
     */
    public function site(stdClass $m): array
    {
        $this->pages = [];
        $companyId = $m->company_id === null ? null : (int) $m->company_id;
        $porteur = self::porteur((int) $m->id, $companyId);
        $nom = (string) $m->name;
        $fiche = $companyId === null ? null : DB::table('companies')->where('workspace_id', $this->workspaceId)->where('id', $companyId)->whereNull('deleted_at')
            ->selectRaw("metadata -> '" . SiteMedia::CLE . "' AS marqueur")->first();
        $sirens = array_values(array_filter(array_map(static fn (mixed $x): string => (string) preg_replace('/\D/', '', (string) $x), [$m->siren, $m->fiche_siren])));
        $bilan = ['site' => null, 'reponses' => 0, 'pannes' => 0, 'autres_siren' => 0];
        $candidats = array_filter([SiteMedia::urlVerifiee($fiche?->marqueur), ...SiteMedia::candidats([$nom], self::CANDIDATS_MAX)]);
        foreach (array_unique($candidats) as $url) {
            $hote = (string) SiteMedia::hote($url);
            if (array_diff_key($this->hotes[$hote] ?? [], [$porteur => true]) !== []) {
                continue;
            }
            $lu = $this->lire($url);
            $bilan[$lu === false ? 'pannes' : 'reponses']++;
            if ($lu === false || $lu === null) {
                continue;
            }
            [$statut, , $motif] = SiteMedia::juger([$nom], $url, ['statut' => LecturePageAccueil::STATUT_LU, 'code' => $lu['code'], 'finale' => $lu['finale']] + LecturePageAccueil::extraire($lu['corps']));
            $preuve = $statut === SiteMedia::VERIFIE ? 'nom' : null;
            if ($sirens !== [] && $statut !== SiteMedia::INJOIGNABLE && ! in_array($motif, [SiteMedia::MOTIF_PARKING, SiteMedia::MOTIF_REDIRECTION], true)) {
                $siren = $this->parSiren($sirens, $url, $lu);
                if ($siren === self::PANNE || $siren === self::AUTRE_SIREN) {
                    // Mentions en panne : ni preuve ni démenti. Autre SIREN : un homonyme, compté si le nom l'aurait retenu.
                    $bilan['pannes'] += $siren === self::PANNE ? 1 : 0;
                    $bilan['autres_siren'] += $siren === self::AUTRE_SIREN && $preuve !== null ? 1 : 0;

                    continue;
                }
                $preuve ??= $siren;
            }
            if ($preuve !== null) {
                $this->hotes[$hote][$porteur] = true;
                $bilan['site'] = ['url' => $url, 'preuve' => $preuve, 'methode' => $preuve === 'nom' ? SiteMedia::METHODE : MediasRegion::METHODE_SIREN, 'corps' => $lu['corps'], 'finale' => $lu['finale']];
                break;
            }
        }

        return $bilan;
    }

    /**
     * Adresses (→ page) et numéros recevables (→ page) du site trouvé, le nombre de mobiles vus hors des mentions
     * légales (jamais rendus), et si une de ces pages était en panne.
     *
     * @param  array{url: string, preuve: string, methode: string, corps: string, finale: string}  $site
     * @return array{adresses: array<string, string>, numeros: array<string, string>, mobiles: int, panne: bool}
     */
    public function coordonnees(array $site): array
    {
        $base = VerificationSite::memeSite($site['finale'], $site['url']) ? $site['finale'] : $site['url'];
        $mentions = self::adresseMentions($site['url'], $site);
        $adresses = $numeros = $rejetes = $mobiles = [];
        $panne = false;
        foreach (array_filter([$mentions, ...EmailSiteVerifie::liensContact($site['corps'], $base, $mentions)]) as $page) {
            $lu = $this->lire($page);
            $panne = $panne || $lu === false;
            if ($lu === false || $lu === null || VerificationSite::motifArrivee($site['url'], $lu['finale']) !== null) {
                continue;
            }
            foreach (EmailSiteVerifie::adresses($lu['corps']) as $adresse) {
                $adresses[$adresse] ??= $page;
            }
            $vraiesMentions = $page === $mentions && ! self::memePage($lu['finale'], $site['finale']);
            foreach (TelephoneSiteVerifie::numeros($lu['corps'], $page === $mentions) as $numero => $motif) {
                if ($motif !== null) {
                    $rejetes[$numero] = true;
                } elseif (! $vraiesMentions && preg_match('/^0[67]/', (string) $numero) === 1) {
                    $mobiles[$numero] = true;
                } else {
                    $numeros[$numero] ??= $page;
                }
            }
        }

        // Un numéro rejeté sur une page (hébergeur, fax, agence…) l'est partout.
        return ['adresses' => $adresses, 'numeros' => array_diff_key($numeros, $rejetes), 'mobiles' => count(array_diff_key($mobiles, $numeros, $rejetes)), 'panne' => $panne];
    }

    /**
     * Ce que le site dit du SIREN : la preuve (accueil ou mentions légales), `AUTRE_SIREN` si les mentions n'en
     * portent que d'autres, `PANNE` si elles n'ont pas pu être lues, null si elles n'en disent rien.
     *
     * @param  non-empty-list<string>  $sirens
     * @param  array{corps: string, finale: string, code: int}  $accueil
     */
    private function parSiren(array $sirens, string $url, array $accueil): ?string
    {
        if (array_intersect($sirens, $this->finder->sirensDansPage($accueil['corps'])) !== []) {
            return VerificationSite::PREUVE_ACCUEIL;
        }
        $mentions = self::adresseMentions($url, $accueil);
        $lu = $mentions === null ? null : $this->lire($mentions);
        if ($lu === false) {
            return self::PANNE;
        }
        if ($lu === null || VerificationSite::motifArrivee($url, $lu['finale']) !== null) {
            return null;
        }
        if (array_intersect($sirens, $this->finder->sirensDansPage($lu['corps'])) !== []) {
            return VerificationSite::PREUVE_MENTIONS;
        }

        return ! self::memePage($lu['finale'], $accueil['finale']) && self::sirensDeclares($lu['corps']) !== [] ? self::AUTRE_SIREN : null;
    }

    /**
     * Les SIREN ANNONCÉS par la page (SIREN, SIRET, RCS, TVA… juste avant, ou « RCS » juste après) : neuf chiffres
     * quelconques (téléphone, dépôt légal) ne démentent rien. Celui de l'hébergeur, seul sur la page, compte aussi :
     * au doute, pas de site.
     *
     * @return list<string>
     */
    public static function sirensDeclares(string $html): array
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = (string) mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }
        $texte = (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $siren = '([1-9]\d{2}[ .-]?\d{3}[ .-]?\d{3})(?:[ .-]?\d{3}[ .-]?\d{2})?(?!\d)';
        $rcs = 'r\.? ?c\.? ?s\b';
        preg_match_all("/(?:\\bsiren\\b|\\bsiret\\b|\\b{$rcs}|\\bimmatricul|\\btva\\b)[^\\d]{0,60}(?:\\d{2} ?(?=[1-9]\\d{2}[ .-]?\\d{3}))?{$siren}/iu", $texte, $avant);
        preg_match_all("/(?<!\\d){$siren} ?[,(-]? ?{$rcs}/iu", $texte, $apres);

        return array_values(array_unique(array_map(static fn (string $s): string => (string) preg_replace('/\D/', '', $s), [...$avant[1], ...$apres[1]])));
    }

    /** @param  array{corps: string, finale: string, ...}  $accueil */
    private static function adresseMentions(string $url, array $accueil): ?string
    {
        return VerificationSite::lienMentions(DomainFinderService::tronquer($accueil['corps']), $accueil['finale'])
            ?? VerificationSite::mentionsParDefaut(VerificationSite::memeSite($accueil['finale'], $url) ? $accueil['finale'] : $url);
    }

    /** Une page inconnue renvoyée vers l'accueil n'est pas une page de mentions légales. */
    private static function memePage(string $a, string $b): bool
    {
        return rtrim($a, '/') === rtrim($b, '/');
    }

    private static function porteur(int $mediaId, mixed $companyId): string
    {
        return $companyId === null ? 'm:' . $mediaId : 'f:' . $companyId;
    }

    /**
     * La page, une seule fois par média.
     *
     * @return array{corps: string, finale: string, code: int}|false|null null : une réponse, mais pas de page (inexistante, interdite) ; false : une PANNE
     */
    private function lire(string $url): array|false|null
    {
        if (! array_key_exists($url, $this->pages)) {
            $this->pages[$url] = $this->demander($url);
        }

        return $this->pages[$url];
    }

    /** @return array{corps: string, finale: string, code: int}|false|null */
    private function demander(string $url): array|false|null
    {
        try {
            $lu = $this->lecteur->lire([$url], true)[$url] ?? null;
        } catch (Throwable) {
            return false;
        }
        if ($lu !== null && $lu['statut'] === LecturePageAccueil::STATUT_LU) {
            return ['corps' => $lu['corps'] ?? '', 'finale' => $lu['finale'] ?? $url, 'code' => $lu['code'] ?? 0];
        }
        $cause = $lu['cause'] ?? null;
        if ($cause === null) {
            return null;
        }
        $sansContact = in_array($cause, [LecturePageAccueil::CAUSE_DNS, LecturePageAccueil::CAUSE_RESEAU], true);

        return $sansContact && $this->existence->inexistant((string) parse_url($url, PHP_URL_HOST)) ? null : false;
    }
}
