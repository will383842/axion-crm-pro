<?php

namespace App\Crm\Medias;

use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Presse\SiteMedia;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\PreuveSiren;
use App\Crm\Sites\TelephoneSiteVerifie;
use App\Crm\Sites\VerificationSite;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * LE SITE D'UN MÉDIA ET SES COORDONNÉES PUBLIQUES : lecture seule, gratuite.
 *
 * Candidats : le site déjà vérifié sur la fiche du média, puis les adresses
 * tirées de son nom (`SiteMedia::candidats`). Retenu SEULEMENT si la page porte
 * le nom ET une preuve de média (`SiteMedia::juger`, la règle de
 * `crm:presse:verifier-sites`), ou si le SIREN y figure (`PreuveSiren`). Jamais
 * le domaine d'un autre média.
 *
 * Coordonnées : mentions légales et 2 pages « contact » au plus (celles de
 * `EmailSiteVerifie`), pas l'accueil, où passent les publicités.
 *
 * Toute lecture passe par `LecturePageAccueil` (robots.txt, SSRF, délai).
 */
final class RechercheMediaRegion
{
    public const CANDIDATS_MAX = 4;

    /** @var array<string, array<string, true>> hôte → porteurs (« f:fiche » ou « m:média ») */
    private array $hotes = [];

    public function __construct(
        private readonly LecturePageAccueil $lecteur,
        private readonly PreuveSiren $preuve,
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
     * @return array{url: string, preuve: string, methode: string, corps: string, finale: string}|null
     */
    public function site(int $mediaId, string $nom, ?string $siren, ?int $companyId): ?array
    {
        $porteur = self::porteur($mediaId, $companyId);
        $fiche = $companyId === null ? null : DB::table('companies')->where('workspace_id', $this->workspaceId)->where('id', $companyId)->whereNull('deleted_at')
            ->selectRaw("siren, metadata -> '" . SiteMedia::CLE . "' AS marqueur")->first();
        $siren = (string) preg_replace('/\D/', '', (string) ($siren ?? $fiche?->siren));
        $candidats = array_filter([SiteMedia::urlVerifiee($fiche?->marqueur), ...SiteMedia::candidats([$nom], self::CANDIDATS_MAX)]);
        foreach (array_unique($candidats) as $url) {
            $hote = (string) SiteMedia::hote($url);
            if (array_diff_key($this->hotes[$hote] ?? [], [$porteur => true]) !== []) {
                continue;
            }
            $lu = $this->lire($url);
            if ($lu === null) {
                continue;
            }
            [$statut, , $motif] = SiteMedia::juger([$nom], $url, ['statut' => LecturePageAccueil::STATUT_LU, 'code' => $lu['code'], 'finale' => $lu['finale']] + LecturePageAccueil::extraire($lu['corps']));
            $preuve = $statut === SiteMedia::VERIFIE ? 'nom' : null;
            if ($preuve === null && $siren !== '' && $statut !== SiteMedia::INJOIGNABLE
                && ! in_array($motif, [SiteMedia::MOTIF_PARKING, SiteMedia::MOTIF_REDIRECTION], true)) {
                $preuve = $this->preuve->prouver($siren, $url);
            }
            if ($preuve !== null) {
                $this->hotes[$hote][$porteur] = true;

                return ['url' => $url, 'preuve' => $preuve, 'methode' => $preuve === 'nom' ? SiteMedia::METHODE : MediasRegion::METHODE_SIREN, 'corps' => $lu['corps'], 'finale' => $lu['finale']];
            }
        }

        return null;
    }

    /**
     * Adresses (→ page) et numéros recevables (→ page) du site trouvé.
     *
     * @param  array{url: string, preuve: string, methode: string, corps: string, finale: string}  $site
     * @return array{adresses: array<string, string>, numeros: array<string, string>}
     */
    public function coordonnees(array $site): array
    {
        $base = VerificationSite::memeSite($site['finale'], $site['url']) ? $site['finale'] : $site['url'];
        $mentions = VerificationSite::lienMentions($site['corps'], $base) ?? VerificationSite::mentionsParDefaut($base);
        $adresses = $numeros = $rejetes = [];
        foreach (array_filter([$mentions, ...EmailSiteVerifie::liensContact($site['corps'], $base, $mentions)]) as $page) {
            $lu = $this->lire($page);
            if ($lu === null || $lu['code'] < 200 || $lu['code'] >= 300 || VerificationSite::motifArrivee($site['url'], $lu['finale']) !== null) {
                continue;
            }
            foreach (EmailSiteVerifie::adresses($lu['corps']) as $adresse) {
                $adresses[$adresse] ??= $page;
            }
            foreach (TelephoneSiteVerifie::numeros($lu['corps'], $page === $mentions) as $numero => $motif) {
                $motif === null ? $numeros[$numero] ??= $page : $rejetes[$numero] = true;
            }
        }

        // Un numéro rejeté sur une page (hébergeur, fax, agence…) l'est partout.
        return ['adresses' => $adresses, 'numeros' => array_diff_key($numeros, $rejetes)];
    }

    private static function porteur(int $mediaId, mixed $companyId): string
    {
        return $companyId === null ? 'm:' . $mediaId : 'f:' . $companyId;
    }

    /** @return array{corps: string, finale: string, code: int}|null null : pas lue (robots, SSRF, panne) */
    private function lire(string $url): ?array
    {
        try {
            $lu = $this->lecteur->lire([$url], true)[$url] ?? null;
        } catch (Throwable) {
            return null;
        }

        return $lu === null || $lu['statut'] !== LecturePageAccueil::STATUT_LU ? null
            : ['corps' => $lu['corps'] ?? '', 'finale' => $lu['finale'] ?? $url, 'code' => $lu['code'] ?? 0];
    }
}
