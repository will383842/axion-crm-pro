<?php

namespace App\Crm\Sites;

use App\Crm\Presse\LecturePageAccueil;
use App\Services\Domain\DomainFinderService;
use Throwable;

/**
 * LA PREUVE PAR LE SIREN d'une adresse candidate : le SIREN de la fiche doit
 * figurer sur l'accueil, sinon sur les mentions légales ; la page d'ARRIVÉE
 * doit rester sur le même domaine (une redirection vers un autre domaine ne
 * prouve rien). Même logique que `crm:entreprises:chercher-site-prouve`
 * (copiée : l'ancien fichier n'est pas modifié).
 *
 * Toute lecture passe par `LecturePageAccueil` : robots.txt, garde SSRF après
 * résolution DNS, redirections revérifiées, corps borné. Aucun corps de page
 * n'est gardé après la lecture.
 *
 * « Rien de prouvé » n'est un jugement que si le site a répondu : `pasLu()` dit
 * qu'une page n'a pas pu être lue (DNS ou réseau en panne, délai, 5xx,
 * robots.txt illisible). Un domaine sans aucun enregistrement DNS, le cas
 * courant d'un candidat deviné, est jugé : il n'existe pas.
 */
final class PreuveSiren
{
    private bool $pasLu = false;

    /** @var callable(string, int): (array<int, mixed>|false) */
    private $dns;

    /** @param  callable(string, int): (array<int, mixed>|false)|null  $dns  `dns_get_record` (remplaçable en test) : [] « aucun enregistrement », false « panne » */
    public function __construct(
        private readonly LecturePageAccueil $lecteur,
        private readonly DomainFinderService $finder,
        ?callable $dns = null,
    ) {
        $this->dns = $dns ?? static fn (string $hote, int $type): array|false => @dns_get_record($hote, $type);
    }

    /** Le dernier `prouver()` a-t-il rendu null faute d'avoir pu LIRE une page ? */
    public function pasLu(): bool
    {
        return $this->pasLu;
    }

    /** `PREUVE_ACCUEIL`, `PREUVE_MENTIONS`, ou null (rien de prouvé). */
    public function prouver(string $siren, string $cible): ?string
    {
        $this->pasLu = false;
        $accueil = $this->lire($cible);
        if ($accueil === null || VerificationSite::motifArrivee($cible, $accueil['finale']) !== null) {
            return null;
        }
        if ($this->contient($accueil['corps'], $siren)) {
            return VerificationSite::PREUVE_ACCUEIL;
        }
        $base = VerificationSite::memeSite($accueil['finale'], $cible) ? $accueil['finale'] : $cible;
        $mentions = VerificationSite::lienMentions(DomainFinderService::tronquer($accueil['corps']), $accueil['finale'])
            ?? VerificationSite::mentionsParDefaut($base);
        unset($accueil);
        if ($mentions === null) {
            return null;
        }
        $page = $this->lire($mentions);
        if ($page === null || VerificationSite::motifArrivee($cible, $page['finale']) !== null) {
            return null;
        }

        return $this->contient($page['corps'], $siren) ? VerificationSite::PREUVE_MENTIONS : null;
    }

    /**
     * Une page, sans preuve (arbitrage et extraction V3-17). Null : pas lue ; `pasLu()` dit si c'est une panne.
     *
     * @return array{corps: string, finale: string}|null
     */
    public function page(string $url): ?array
    {
        $this->pasLu = false;

        return $this->lire($url);
    }

    private function contient(string $corps, string $siren): bool
    {
        return $siren !== '' && in_array($siren, $this->finder->sirensDansPage($corps), true);
    }

    /** @return array{corps: string, finale: string}|null null : pas lue (robots, SSRF, panne) */
    private function lire(string $url): ?array
    {
        try {
            $lu = $this->lecteur->lire([$url], true)[$url] ?? null;
        } catch (Throwable) {
            $this->pasLu = true;

            return null;
        }
        if ($lu === null || $lu['statut'] !== LecturePageAccueil::STATUT_LU) {
            $cause = $lu['cause'] ?? null;
            $this->pasLu = $cause === LecturePageAccueil::CAUSE_DNS ? ! $this->domaineInexistant($url) : $cause !== null;

            return null;
        }

        return ['corps' => $lu['corps'] ?? '', 'finale' => $lu['finale'] ?? $url];
    }

    /** Le DNS a répondu, et ne connaît aucune adresse à cet hôte (ni A, ni AAAA). */
    private function domaineInexistant(string $url): bool
    {
        $hote = (string) parse_url($url, PHP_URL_HOST);

        return ($this->dns)($hote, DNS_A) === [] && ($this->dns)($hote, DNS_AAAA) === [];
    }
}
