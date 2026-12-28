<?php

namespace App\Console\Commands;

use App\Crm\Console\CompteursHub;
use App\Exceptions\DureeMaxAtteinte;
use App\Exceptions\TableauDeBordIncomplet;
use App\Http\Controllers\Api\CompaniesController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FederationsController;
use App\Http\Controllers\Api\ObservabilityController;
use App\Http\Controllers\Api\ScraperRunsController;
use App\Http\Controllers\Api\TagsController;
use App\Support\ChiffreLent;
use App\Support\DelaiRequeteSql;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * RÉCHAUFFE LE CACHE DE L'ÉCRAN « ENTREPRISES » APRÈS UN DÉPLOIEMENT.
 *
 * Chaque déploiement lance `cache:clear` : les indicateurs
 * (`crm:companies:stats:v2:…`) et le total de la liste par défaut
 * (`crm:liste:total:v1:…`) repartent à froid, et les premiers affichages
 * payaient des comptages de plusieurs dizaines de secondes sur ≈ 4,4 M de
 * fiches (page figée sur ses squelettes, cf.
 * `docs/DIAG-LISTE-ENTREPRISES-2026-10-26.md`). Cette commande les recalcule,
 * pour chaque espace actif, avant que le premier opérateur n'ouvre la page.
 *
 * Depuis le 24/12/2026 elle réchauffe aussi les autres comptages chers : pays, pastilles des contacts, totaux des
 * fédérations et des passages, nombre de fiches par étiquette, santé du système.
 *
 * Depuis le 27/12/2026, aussi l'accueil (`/dashboard/stats`), qu'elle oubliait.
 *
 * Elle ne touche à aucune donnée : elle lit et remplit le cache. Un échec sur
 * un espace n'empêche pas les suivants ; le code de sortie le signale.
 *
 * BORNÉE : une minute par requête, quatre minutes en tout (`--duree-max`). Passé ce temps elle s'arrête sans échec : le
 * déploiement continue, et les écrans calculent après leur réponse.
 */
class CrmEntreprisesRechaufferCache extends Command
{
    protected $signature = 'crm:entreprises:rechauffer-cache
                            {--workspace= : Identifiant de l espace (par défaut : tous les espaces actifs)}
                            {--duree-max=240 : Durée totale maximale, en secondes ; au-delà, le reste se calcule à l ouverture des écrans}';

    protected $description = 'Recalcule les indicateurs et le total de la liste par défaut de l écran Entreprises (à lancer après cache:clear).';

    /** Délai SQL maximal de chaque requête, en millisecondes. */
    private const REQUETE_MAX_MS = 60_000;

    /** Fin permise (`hrtime`, ns) ; `null` hors réchauffage. */
    private ?int $echeance = null;

    public function handle(CompaniesController $controleur, ObservabilityController $sante): int
    {
        $designation = $this->option('workspace');
        $espaces = is_string($designation) && $designation !== ''
            ? [$designation]
            : DB::table('workspaces')->where('is_active', true)->whereNull('deleted_at')->pluck('id')->map(static fn ($id): string => (string) $id)->all();

        $dureeMax = $this->option('duree-max');
        $avant = DelaiRequeteSql::courantMs();
        $this->echeance = hrtime(true) + (is_numeric($dureeMax) ? max(0, (int) $dureeMax) : 240) * 1_000_000_000;
        $this->bornerChaqueRequete();

        try {
            $echecs = 0;
            foreach ($espaces as $espace) {
                $echecs += $this->rechaufferEspace($espace, $controleur, $sante);
            }
        } finally {
            $this->echeance = null;
            if ($avant !== null) {
                DelaiRequeteSql::poser($avant);
            }
        }

        return $echecs === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Rend le nombre d'échecs. Un abandon faute de temps n'en est pas un : l'écran calculera, sans attendre. */
    private function rechaufferEspace(string $espace, CompaniesController $controleur, ObservabilityController $sante): int
    {
        $calculs = [
            'entreprises' => function () use ($espace, $controleur): void {
                $stats = $controleur->rechaufferStats($espace);
                $total = $controleur::rechaufferTotalDefaut($espace) ?? 'inconnu';
                $this->info("Espace {$espace} : indicateurs " . ($stats ? 'recalculés' : 'non recalculés (déjà en cours, ou échec journalisé)') . ", total par défaut {$total}.");
            },
            'accueil' => static fn () => app(DashboardController::class)->rechauffer($espace),
            // Les autres écrans à comptage cher (24/12/2026) : mêmes clés que leurs contrôleurs.
            'pays' => static fn () => ChiffreLent::rechaufferOuEchouer(CompaniesController::clePays($espace), $espace, CompaniesController::PAYS_FRAIS_S, CompaniesController::calculPays($espace)),
            'contacts' => static fn () => CompteursHub::rechauffer($espace),
            'fédérations' => static fn () => FederationsController::rechaufferTotal($espace),
            'passages' => static fn () => ScraperRunsController::rechaufferTotal($espace),
            'états des passages' => static fn () => ScraperRunsController::rechaufferComptes($espace),
            'étiquettes' => static fn () => ChiffreLent::rechaufferOuEchouer(TagsController::cleComptes($espace), $espace, TagsController::COMPTES_FRAIS_S, TagsController::calculComptes($espace)),
            'état des serveurs' => static fn () => $sante->rechauffer($espace),
        ];

        $echecs = 0;
        foreach ($calculs as $nom => $calcul) {
            if ($this->resteMs() <= 0) {
                $this->warn("Espace {$espace} : Durée maximale atteinte, « {$nom} » et la suite se calculeront à l'ouverture des écrans.");

                return $echecs;
            }
            try {
                // Aucune requête HTTP ici : personne n'a posé l'espace courant. Sans lui,
                // le scope strict de production refuse la lecture de `companies`.
                WorkspaceContext::run($espace, $calcul);
            } catch (\Throwable $e) {
                // Accueil incomplet : un de ses comptages a dépassé, il est déjà au journal et rien n'est gardé.
                if ($e instanceof DureeMaxAtteinte || $e instanceof TableauDeBordIncomplet || DelaiRequeteSql::estDepassement($e)) {
                    $this->warn("Espace {$espace} : « {$nom} » trop long, laissé à l'ouverture de l'écran.");

                    continue;
                }
                $echecs++;
                $this->error("Espace {$espace} : échec du réchauffage ({$e->getMessage()}).");
            }
        }

        return $echecs;
    }

    private function resteMs(): int
    {
        return $this->echeance === null ? PHP_INT_MAX : max(0, intdiv($this->echeance - hrtime(true), 1_000_000));
    }

    /**
     * En ligne de commande, Postgres n'a AUCUN délai. Avant chaque requête, on pose le plus petit de : une minute, le temps
     * qui reste en tout. Directement sur la connexion PDO, pour ne pas repasser par ce même rappel.
     */
    private function bornerChaqueRequete(): void
    {
        $connexion = DB::connection();
        if ($connexion->getDriverName() !== 'pgsql') {
            return;
        }

        $connexion->beforeExecuting(function (string $sql, array $valeurs, Connection $c): void {
            if ($this->echeance === null || str_starts_with($sql, 'SET ') || str_contains($sql, 'set_config')) {
                return;
            }
            $reste = $this->resteMs();
            if ($reste <= 0) {
                throw new DureeMaxAtteinte('Durée maximale du réchauffage atteinte.');
            }
            $c->getPdo()->exec('SET statement_timeout = ' . min(self::REQUETE_MAX_MS, $reste));
        });
    }
}
