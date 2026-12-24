<?php

namespace App\Console\Concerns;

use App\Console\Commands\CrmEntreprisesVerifierSites;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\VerificationSite;
use App\Support\WorkspaceContext;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Le cadre commun des commandes V3-17 et V3-18 : fenêtre horaire, `--jusqua`,
 * verrou et garde disque des commandes de sites existantes, et SIGTERM / SIGINT
 * (la fiche en cours est finie, puis la commande sort).
 *
 * Codes de sortie : 0 fini ou arrêt demandé ; 1 refus ou erreur ; 3 budget ;
 * 4 disque ; 5 erreur API ; 6 plus aucune clé.
 */
trait CadreEnrichissement
{
    /** Le verrou de `crm:entreprises:verifier-sites`. Repris par la même connexion, il s'empile : `avancer` peut lancer les autres. */
    private const VERROU = 'crm:entreprises:verifier-sites:';

    private ?CarbonInterface $fin = null;

    private bool $signal = false;

    private bool $disquePlein = false;

    private string $workspaceId = '';

    /** @param  Closure(): int  $travail  rend le code de sortie */
    private function encadrer(Closure $travail): int
    {
        $jusqua = $this->option('jusqua');
        if ($jusqua !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $jusqua) !== 1) {
            return $this->refus('Option invalide : --jusqua HH:MM.');
        }
        $forcer = (bool) $this->option('forcer');
        $maintenant = Carbon::now(VerificationSite::FUSEAU);
        if (! $forcer && ($raison = VerificationSite::horsFenetre($maintenant)) !== null) {
            return $this->refus("Refus de démarrer : hors fenêtre ({$raison}). --forcer pour un essai.");
        }
        try {
            EmpreinteTelephone::exigerCle();
        } catch (Throwable $e) {
            return $this->refus('Refus de démarrer, oppositions illisibles. ' . $e->getMessage());
        }
        $this->fin = $this->heureDArret($maintenant, $jusqua === null ? null : (string) $jusqua, $forcer);
        $espace = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))->whereNull('deleted_at')->value('id');
        if ($espace === null) {
            return $this->refus('Espace business introuvable.');
        }
        $this->workspaceId = (string) $espace;

        return WorkspaceContext::run($this->workspaceId, function () use ($travail): int {
            $verrou = self::VERROU . $this->workspaceId;
            if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', [$verrou])->ok) {
                return $this->refus('Un autre traitement des sites est en cours : refus.');
            }
            $avant = $this->ecouterSignaux();
            try {
                return $travail();
            } catch (ArretClaude $e) {
                $this->warn('Arrêt : ' . $e->getMessage());

                return $e->getCode();
            } catch (Throwable $e) {
                $this->error('INTERROMPU : ' . $e::class . '. Les fiches finies restent.');
                Log::error($this->getName() . ' interrompu', ['exception' => $e::class]);

                return self::FAILURE;
            } finally {
                foreach ($avant as $numero => $gestion) {
                    pcntl_signal($numero, $gestion);
                }
                DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$verrou]);
            }
        });
    }

    /**
     * Interrogé avant chaque fiche : signal, heure, disque.
     *
     * @phpstan-impure
     */
    private function doitArreter(): bool
    {
        if ($this->signal || ($this->fin !== null && Carbon::now(VerificationSite::FUSEAU)->greaterThanOrEqualTo($this->fin))) {
            return true;
        }
        $disque = app()->bound(GardeDisque::class) ? app(GardeDisque::class) : GardeDisque::depuisConfig();

        return $this->disquePlein = $disque->doitArreter();
    }

    /** Le code d'un parcours terminé sans exception. */
    private function codeFinal(): int
    {
        if ($this->disquePlein) {
            $this->error('Arrêt : disque utilisé à plus de ' . GardeDisque::SEUIL_POURCENT . ' % (ou illisible).');

            return GardeDisque::CODE_SORTIE;
        }
        if ($this->signal) {
            $this->warn('Arrêt demandé : la fiche en cours est finie, reprise au prochain lancement.');
        }

        return self::SUCCESS;
    }

    /** Interrupteurs payants et clé, avant toute lecture. Null si tout est ouvert. */
    private function refusClaude(string $cle, string $variable): ?int
    {
        if (config('crm.enrichissement.' . $cle) !== true || config('crm.enrichissement.payant_actif') !== true) {
            return $this->refus("Refus : interrupteur éteint ({$variable} et CRM_ENRICHISSEMENT_PAYANT_ACTIF doivent être à true). Seul --dry-run est possible.");
        }
        if (RotationCles::depuisConfig()->courante() === null) {
            $this->error('Plus aucune clé Claude utilisable.');

            return ArretClaude::PLUS_DE_CLE;
        }

        return null;
    }

    private function lecteur(): LecturePageAccueil
    {
        return new LecturePageAccueil(1, 5, 1500, static function (int $ms): void {
            if ($ms > 0) {
                Sleep::usleep($ms * 1000);
            }
        }, CrmEntreprisesVerifierSites::USER_AGENT);
    }

    /**
     * @param  array<string, string>  $libelles
     * @param  array<string, int>  $bilan
     */
    private function afficher(array $libelles, array $bilan): void
    {
        $this->table(['compteur', 'nombre'], array_map(static fn (string $k, string $l): array => [$l, $bilan[$k]], array_keys($libelles), $libelles));
        Log::info(str_replace([':', '-'], ['.', '_'], (string) $this->getName()), $bilan);
    }

    private function afficherCout(int $fiches, int $microParFiche, string $poste): void
    {
        $dollars = static fn (int $micro): string => number_format($micro / 1_000_000, 2, ',', ' ') . ' $';
        $this->line("Fiches : {$fiches} au plus (oppositions jugées à l'envoi). Coût maximal estimé : " . $dollars($fiches * $microParFiche)
            . ' ; encore permis par les plafonds pour une exécution : ' . $dollars((new BudgetClaude)->restant($poste)) . '.');
    }

    private function refus(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    /** Entier dans [1, $max] ; null si absent ; false si invalide. */
    private function entier(string $nom, int $max = PHP_INT_MAX): int|false|null
    {
        $valeur = $this->option($nom);
        if ($valeur === null || $valeur === '') {
            return null;
        }
        $n = is_scalar($valeur) && preg_match('/^\d{1,18}$/', (string) $valeur) === 1 ? (int) $valeur : 0;

        return $n >= 1 && $n <= $max ? $n : false;
    }

    /** @return array<int, callable|int> gestion précédente, à remettre */
    private function ecouterSignaux(): array
    {
        if (! extension_loaded('pcntl')) {
            return [];
        }
        pcntl_async_signals(true);
        $avant = [];
        foreach ([SIGTERM, SIGINT] as $numero) {
            $avant[$numero] = pcntl_signal_get_handler($numero);
            pcntl_signal($numero, function (): void {
                $this->signal = true;
            });
        }

        return $avant;
    }

    /** L'heure d'arrêt (Paris) : celle demandée, au plus la fin de fenêtre sans --forcer. */
    private function heureDArret(CarbonInterface $maintenant, ?string $jusqua, bool $forcer): ?CarbonInterface
    {
        $finFenetre = $maintenant->copy()->setTimeFromTimeString(VerificationSite::HEURE_FIN);
        if ($jusqua === null) {
            return $forcer ? null : $finFenetre;
        }
        $demandee = $maintenant->copy()->setTimeFromTimeString($jusqua);
        if ($forcer && $demandee->lessThanOrEqualTo($maintenant)) {
            $demandee = $demandee->addDay();
        }

        return ! $forcer && $demandee->greaterThan($finFenetre) ? $finFenetre : $demandee;
    }
}
