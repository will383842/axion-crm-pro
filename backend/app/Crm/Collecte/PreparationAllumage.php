<?php

namespace App\Crm\Collecte;

use App\Crm\Claude\RotationCles;
use App\Crm\Collecte\Classement\ClassementLlm;
use App\Crm\Collecte\Recette\RecetteCourante;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Jobs\LaunchZoneScrapingJob;
use App\Jobs\PassageRecetteJob;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * CHAQUE INTERRUPTEUR DE COLLECTE EST-IL PRÊT À ÊTRE ALLUMÉ ? Lecture seule : chaque lecture de la base est dans une transaction
 * `READ ONLY`, rien n'est mis en cache, aucun appel réseau. Le résultat ne porte que des noms de variables, des slugs d'espace et
 * des nombres : ni secret, ni valeur de clé, ni donnée de personne.
 *
 * `manques` : à régler avant d'allumer. `infos` : à relire, sans bloquer. Les réglages lus sont ceux du SERVICE où la commande
 * tourne ; `api`, `horizon` et `scheduler` ont chacun leur environnement.
 *
 * @phpstan-type Etat array{variable: string, allume: bool, manques: list<string>, infos: list<string>}
 */
final class PreparationAllumage
{
    /** Variable → clé de configuration : la liste fermée des interrupteurs de collecte. */
    public const INTERRUPTEURS = [
        'COLLECTE_SITES_REEL_ENABLED' => 'collecte.sites_reel_enabled',
        'COLLECTE_SITES_PLANIFIEE' => 'collecte.sites_planifiee',
        'COLLECTE_REPASSAGE_PLANIFIE' => 'collecte.repassage_planifie',
        'COLLECTE_PROGRAMMEES_DEMARRAGE' => 'collecte.programmees_demarrage',
        'COLLECTE_RECETTES_CLAUDE_ENABLED' => 'collecte.recettes_claude_enabled',
        'COLLECTE_CLASSEMENT_LLM_ENABLED' => 'collecte.classement_llm_enabled',
        'COLLECTE_GITHUB_ACTIF' => 'collecte_github.actif',
        'CRM_COLLECTE_CANAL_ENABLED' => 'crm.collecte.enabled',
        'CRM_MEDIAS_ENRICHIR_ACTIF' => 'crm.enrichissement.medias_region_actif',
        'CRM_RECHERCHE_SITE_ACTIVE' => 'crm.enrichissement.recherche_site_active',
        'CRM_ENRICHISSEMENT_PAYANT_ACTIF' => 'crm.enrichissement.payant_actif',
        'CRM_ENRICHISSEMENT_ANNUAIRES_ACTIFS' => 'crm.enrichissement.annuaires_actifs',
        'CRM_CLAUDE_RECHERCHE_WEB_ACTIVE' => 'crm.enrichissement.claude_recherche_web_active',
        'CRM_CLAUDE_ARBITRAGE_ACTIF' => 'crm.enrichissement.claude_arbitrage_actif',
        'CRM_BRAVE_FEDERATIONS_PLANIFIEE' => 'crm.brave.federations_planifiee',
        'CRM_EMAILS_VERIFICATION_PLANIFIEE' => 'crm.emails_verification.planifiee',
    ];

    /** @return list<Etat> */
    public function etats(?string $seul = null): array
    {
        $communs = $this->manquesCommuns();
        $etats = [];
        foreach (self::INTERRUPTEURS as $variable => $cle) {
            if ($seul !== null && $seul !== $variable) {
                continue;
            }
            try {
                [$manques, $infos] = $this->propres($variable);
            } catch (Throwable $e) {
                [$manques, $infos] = [['lecture impossible (' . class_basename($e) . ') : rien n\'est vérifié'], []];
            }
            $etats[] = ['variable' => $variable, 'allume' => self::ouvert($cle), 'manques' => [...$communs, ...$manques], 'infos' => $infos];
        }

        return $etats;
    }

    /**
     * Ce qui manque à toute collecte dans ce service.
     *
     * @return list<string>
     */
    private function manquesCommuns(): array
    {
        $manques = [];
        $voulu = (string) config('app.timezone');
        if ((string) config('database.connections.' . DB::getDefaultConnection() . '.timezone') === '') {
            $manques[] = "DB_TIMEZONE absent de ce service (attendu : {$voulu})";
        }
        try {
            $lu = (string) $this->lire(static fn (): mixed => DB::scalar("SELECT current_setting('TimeZone')"));
            $lu === $voulu || $manques[] = "la base répond au fuseau {$lu}, l'application est à {$voulu} : les heures de départ seraient décalées";
        } catch (Throwable $e) {
            $manques[] = 'base illisible (' . class_basename($e) . ')';
        }
        $file = (string) config('queue.default');
        $permis = (new \ReflectionClass(LaunchZoneScrapingJob::class))->getDefaultProperties()['timeout'];
        if (config("queue.connections.{$file}.driver") === 'sync') {
            $manques[] = 'QUEUE_CONNECTION=sync : les collectes tourneraient dans le planificateur';
        } elseif ((int) config("queue.connections.{$file}.retry_after") <= $permis) {
            $manques[] = "file « {$file} » : retry_after doit dépasser {$permis} s, sinon une collecte longue tourne deux fois";
        }
        try {
            EmpreinteTelephone::exigerCle();
        } catch (Throwable) {
            $manques[] = 'CRM_OPT_OUT_PHONE_HMAC_KEY absente ou trop courte : les oppositions par téléphone seraient illisibles';
        }

        return $manques;
    }

    /** @return array{0: list<string>, 1: list<string>} manques, infos */
    private function propres(string $variable): array
    {
        return match ($variable) {
            'COLLECTE_SITES_REEL_ENABLED' => $this->sites(),
            'COLLECTE_SITES_PLANIFIEE' => $this->sites(true),
            'COLLECTE_REPASSAGE_PLANIFIE' => $this->sites(true, true),
            'COLLECTE_PROGRAMMEES_DEMARRAGE' => $this->programmees(),
            'COLLECTE_RECETTES_CLAUDE_ENABLED' => [$this->claude(), []],
            'COLLECTE_CLASSEMENT_LLM_ENABLED' => $this->classement(),
            'COLLECTE_GITHUB_ACTIF' => [self::si(! filled(config('collecte_github.jeton')), 'COLLECTE_GITHUB_JETON absent'), []],
            'CRM_COLLECTE_CANAL_ENABLED' => [[
                ...self::si(trim((string) config('crm.collecte.hmac_secret')) === '', 'CRM_COLLECTE_HMAC_SECRET absent'),
                ...$this->espace('CRM_COLLECTE_WORKSPACE', (string) config('crm.collecte.workspace_slug')),
            ], []],
            'CRM_MEDIAS_ENRICHIR_ACTIF' => [[
                ...self::si(RegistreCollectes::systemeDeLaCommande('crm:medias:enrichir-region') !== 'presse', 'crm:medias:enrichir-region n\'est pas dans le système « presse »'),
                ...$this->espaceBusiness(),
            ], ['lancement à la main, région par région ; commencer par --dry-run --limite=50']],
            'CRM_RECHERCHE_SITE_ACTIVE' => [[], ['lancement à la main ; commencer par --dry-run']],
            'CRM_ENRICHISSEMENT_PAYANT_ACTIF' => [[], ['appels payants ; plafond du mois Google Places : ' . (int) config('services.google.places.monthly_quota_limit') . ' (0 = aucun appel)']],
            'CRM_ENRICHISSEMENT_ANNUAIRES_ACTIFS' => [self::si((bool) config('services.scrapers.mock', true), 'MOCK_SCRAPERS n\'est pas à false : aucun annuaire ne serait lu'), []],
            'CRM_CLAUDE_RECHERCHE_WEB_ACTIVE', 'CRM_CLAUDE_ARBITRAGE_ACTIF' => [$this->claude(), ['appels payants']],
            'CRM_BRAVE_FEDERATIONS_PLANIFIEE' => [[
                ...self::payant(),
                ...self::si(! filled(config('services.brave.api_key')), 'BRAVE_SEARCH_API_KEY absente'),
                ...self::si(min((int) config('crm.brave.quotas.federations'), (int) config('crm.brave.quota_mensuel')) <= 0, 'plafond mensuel Brave à 0'),
                ...$this->espaceBusiness(),
            ], ['plafond du mois : ' . min((int) config('crm.brave.quotas.federations'), (int) config('crm.brave.quota_mensuel')) . ' requêtes']],
            'CRM_EMAILS_VERIFICATION_PLANIFIEE' => [self::si(! $this->emailsDejaVerifies(), 'aucune vérification manuelle réussie au journal : lancer d\'abord crm:emails:verifier'), []],
            default => [['interrupteur sans contrôle'], []],
        };
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function sites(bool $planifie = false, bool $repassage = false): array
    {
        $manques = match (PassageRecetteJob::prealable()) {
            'notice_absente' => ['notice publique absente (route notice.collecte)'],
            'registre_absent' => ['mention au registre des traitements absente de ce service'],
            'notice_incomplete' => array_map(static fn (string $m): string => 'notice publique : ' . $m, NoticeCollecte::manques()),
            default => [],
        };
        if ($planifie && config('collecte.sites_reel_enabled') !== true) {
            $manques[] = 'COLLECTE_SITES_REEL_ENABLED éteint : chaque passage planifié serait refusé';
        }
        $infos = [];
        $this->parEspace(static function (string $espace, string $slug) use ($planifie, $repassage, &$manques, &$infos): void {
            $sites = DB::table('collecte_sites')->where('workspace_id', $espace)->where('statut', 'actif')
                ->when($repassage, static fn ($q) => $q->whereIn('id', DB::table('commerciaux_collectes_sources')->where('workspace_id', $espace)->select('site_id')))
                ->get(['id', 'plage_horaire', 'plafond_jour', 'plafond_passage']);
            $sansRecette = $sites->reject(static fn (\stdClass $s): bool => RecetteCourante::requete($espace, (string) $s->id)->exists())->count();
            $jamais = $planifie ? $sites->reject(static fn (\stdClass $s): bool => ReglagesSite::contientHeurePile((string) $s->plage_horaire))->count() : 0;
            array_push(
                $manques,
                ...self::si($sansRecette > 0, "espace {$slug} : {$sansRecette} site(s) actif(s) sans recette"),
                ...self::si($jamais > 0, "espace {$slug} : {$jamais} site(s) dont la plage ne contient aucune heure pile, jamais servis"),
            );
            $sansPlafond = $sites->whereNull('plafond_jour')->count();
            $infos[] = "espace {$slug} : {$sites->count()} site(s) " . ($repassage ? 'déjà collecté(s) et actif(s)' : 'actif(s)')
                . ", au plus {$sites->sum('plafond_passage')} pages par passage" . ($sansPlafond > 0 ? ", {$sansPlafond} sans plafond du jour" : '');
        }, $manques);

        return [$manques, $infos];
    }

    /**
     * Les collectes « Planifiées » : mêmes bornes que `campaigns:start-scheduled`.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function programmees(): array
    {
        $manques = $infos = [];
        $insee = false;
        $this->parEspace(static function (string $espace, string $slug) use (&$infos, &$insee): void {
            $n = DB::table('scraping_campaigns')->where('workspace_id', $espace)->where('status', 'scheduled')->whereNull('deleted_at')
                ->selectRaw("count(*) AS toutes,
                    count(*) FILTER (WHERE scheduled_at < now() - interval '24 hours') AS depassees,
                    count(*) FILTER (WHERE scheduled_at BETWEEN now() - interval '24 hours' AND now() AND (expires_at IS NULL OR expires_at > now())) AS immediates,
                    count(*) FILTER (WHERE scheduled_at > now()) AS a_venir,
                    COALESCE(sum(max_companies) FILTER (WHERE scheduled_at >= now() - interval '24 hours'), 0) AS plafond,
                    count(*) FILTER (WHERE sources @> '[\"insee\"]') AS insee")->sole();
            $insee = $insee || (int) $n->insee > 0;
            $infos[] = "espace {$slug} : {$n->toutes} planification(s) en attente, dont {$n->immediates} qui partirai(en)t tout de suite, {$n->a_venir} à venir, "
                . "{$n->depassees} dépassée(s) de plus de 24 h (mises en pause) ; plafond total {$n->plafond} entreprises";
        }, $manques);
        $cles = config('services.insee');
        if ($insee && ! filled($cles['api_key'] ?? null) && ! (filled($cles['client_id'] ?? null) && filled($cles['client_secret'] ?? null))) {
            $manques[] = 'une collecte INSEE est planifiée, mais ni INSEE_API_KEY ni INSEE_CLIENT_ID et INSEE_CLIENT_SECRET ne sont posées';
        }

        return [$manques, $infos];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function classement(): array
    {
        $manques = [...$this->claude(), 'pas encore branché : aucune collecte n\'appelle le classement, l\'allumer ne ferait rien'];
        $this->parEspace(static function (string $espace, string $slug) use (&$manques): void {
            array_push($manques, ...self::si(
                ! DB::table('ai_act_register')->where('workspace_id', $espace)->where('system_name', ClassementLlm::SYSTEME_IA)->exists(),
                "espace {$slug} : classement absent du registre IA",
            ));
        }, $manques);

        return [$manques, ['appels payants']];
    }

    /** @return list<string> */
    private function claude(): array
    {
        return [...self::payant(), ...self::si($this->lire(static fn (): ?string => RotationCles::depuisConfig()->courante()) === null, 'aucune clé Claude utilisable (CRM_CLAUDE_CLES_ENRICHISSEMENT)')];
    }

    /** @return list<string> */
    private static function payant(): array
    {
        return self::si(config('crm.enrichissement.payant_actif') !== true, 'CRM_ENRICHISSEMENT_PAYANT_ACTIF éteint');
    }

    /** @return list<string> */
    private function espaceBusiness(): array
    {
        return $this->espace('CRM_INGEST_BUSINESS_WORKSPACE', (string) config('crm.ingest.business_workspace'));
    }

    /** @return list<string> */
    private function espace(string $variable, string $slug): array
    {
        return self::si(
            ! $this->lire(static fn (): bool => DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->where('is_active', true)->exists()),
            "{$variable} ne désigne aucun espace actif",
        );
    }

    private function emailsDejaVerifies(): bool
    {
        $vu = false;
        $illisibles = [];
        $this->parEspace(static function (string $espace) use (&$vu): void {
            $vu = $vu || DB::table('collecte_passages')->where('workspace_id', $espace)->where('systeme', 'verification_emails')
                ->where('mode', 'reel')->where('issue', 'reussi')->exists();
        }, $illisibles);

        return $vu;
    }

    /**
     * Chaque espace actif, contexte posé (RLS). Un espace illisible est un manque, et n'arrête pas les autres.
     *
     * @param  Closure(string, string): void  $corps  identifiant, slug
     * @param  list<string>  $manques
     */
    private function parEspace(Closure $corps, array &$manques): void
    {
        foreach ($this->lire(static fn () => DB::table('workspaces')->whereNull('deleted_at')->where('is_active', true)->orderBy('slug')->pluck('slug', 'id')) as $id => $slug) {
            try {
                WorkspaceContext::run((string) $id, fn (): mixed => $this->lire(static fn () => $corps((string) $id, (string) $slug)));
            } catch (Throwable $e) {
                $manques[] = "espace {$slug} : lecture impossible (" . class_basename($e) . ')';
            }
        }
    }

    private function lire(Closure $lecture): mixed
    {
        return DB::transaction(static function () use ($lecture): mixed {
            DB::statement('SET TRANSACTION READ ONLY');

            return $lecture();
        });
    }

    private static function ouvert(string $cle): bool
    {
        return filter_var(config($cle, false), FILTER_VALIDATE_BOOLEAN);
    }

    /** @return list<string> */
    private static function si(bool $manque, string $texte): array
    {
        return $manque ? [$texte] : [];
    }
}
