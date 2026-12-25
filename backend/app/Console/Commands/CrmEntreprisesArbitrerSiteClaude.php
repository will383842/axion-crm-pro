<?php

namespace App\Console\Commands;

use App\Console\Concerns\CadreEnrichissement;
use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Propositions\Propositions;
use App\Crm\Scraping\EmailMxValidator;
use App\Crm\Sites\ArbitrageClaude;
use App\Crm\Sites\ExtractionClaude;
use App\Crm\Sites\FicheEnvoyable;
use App\Crm\Sites\PreuveSiren;
use App\Services\Domain\DomainFinderService;
use App\Services\Email\EmailConfidenceService;
use Illuminate\Console\Command;

/**
 * V3-17 : arbitrage B ({@see ArbitrageClaude}) puis extraction C
 * ({@see ExtractionClaude}). PAYANT, éteint par défaut. `--dry-run` : aucun
 * appel (ni Claude, ni site), aucune écriture, le coût maximal estimé.
 *
 * ⛔ Pas au calendrier : lancement à la main.
 */
class CrmEntreprisesArbitrerSiteClaude extends Command
{
    use CadreEnrichissement;

    protected $signature = 'crm:entreprises:arbitrer-site-claude
                            {--etape=tout : arbitrage (B), extraction (C) ou tout}
                            {--limite= : Ne traiter que N fiches au plus par étape}
                            {--jusqua= : Arrêt propre à HH:MM, heure de Paris}
                            {--forcer : Passer outre la fenêtre de lancement (essai)}
                            {--dry-run : Aucun appel, aucune écriture : compte et coût maximal estimé}';

    protected $description = 'Sites probables : avis de Claude (proposition, jamais une écriture) ; sites prouvés : e-mail et téléphone lus dans la page. PAYANT, éteint par défaut.';

    public function handle(FicheEnvoyable $fiches, Propositions $propositions, EmailMxValidator $mx, EmailConfidenceService $confiance, DomainFinderService $finder): int
    {
        $etape = (string) $this->option('etape');
        $limite = $this->entier('limite');
        if (! in_array($etape, ['tout', 'arbitrage', 'extraction'], true) || $limite === false) {
            return $this->refus('Options invalides (--etape arbitrage, extraction ou tout ; --limite ≥ 1).');
        }
        $aBlanc = (bool) $this->option('dry-run');
        if (! $aBlanc && ($code = $this->refusClaude('claude_arbitrage_actif', 'CRM_CLAUDE_ARBITRAGE_ACTIF')) !== null) {
            return $code;
        }

        return $this->encadrer(function () use ($etape, $limite, $aBlanc, $fiches, $propositions, $mx, $confiance, $finder): int {
            if ($aBlanc) {
                $this->info('[À BLANC] aucun appel, aucune écriture.');
                if ($etape !== 'extraction') {
                    $n = ArbitrageClaude::compter($this->workspaceId);
                    $this->line('Arbitrage.');
                    $this->afficherCout(min($n, $limite ?? $n), ArbitrageClaude::coutMaximal(), BudgetClaude::POSTE_ARBITRAGE);
                }
                if ($etape !== 'arbitrage') {
                    $n = ExtractionClaude::compter($this->workspaceId);
                    $this->line('Extraction.');
                    $this->afficherCout(min($n, $limite ?? $n), ExtractionClaude::coutMaximal(), BudgetClaude::POSTE_EXTRACTION);
                }

                return self::SUCCESS;
            }
            $arreter = fn (): bool => $this->doitArreter();
            $claude = new AppelClaude($this->workspaceId, new BudgetClaude, RotationCles::depuisConfig(), $arreter);
            $lecteur = new PreuveSiren($this->lecteur(), $finder);
            foreach ([
                'arbitrage' => new ArbitrageClaude($this->workspaceId, $claude, $lecteur, $fiches, $propositions),
                'extraction' => new ExtractionClaude($this->workspaceId, $claude, $lecteur, $fiches, $propositions, $mx, $confiance),
            ] as $nom => $traitement) {
                if ($etape !== 'tout' && $etape !== $nom) {
                    continue;
                }
                try {
                    $traitement->traiter($limite, $arreter);
                } finally {
                    $this->afficher($traitement::LIBELLES, $traitement->bilan);
                }
            }

            return $this->codeFinal();
        });
    }
}
