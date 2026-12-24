<?php

namespace App\Console\Commands;

use App\Console\Concerns\CadreEnrichissement;
use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Sites\FicheEnvoyable;
use App\Crm\Sites\PerimetreEnrichissement;
use App\Crm\Sites\PreuveSiren;
use App\Crm\Sites\RechercheSiteClaude;
use App\Services\Domain\DomainFinderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * V3-17, recherche A : voir {@see RechercheSiteClaude}. PAYANT, éteint par
 * défaut. `--dry-run` : aucun appel (ni Claude, ni site), aucune écriture, le
 * coût maximal estimé. Rapport chiffré, sans nom, domaine ni SIREN.
 *
 * ⛔ Pas au calendrier : lancement à la main.
 */
class CrmEntreprisesChercherSiteClaude extends Command
{
    use CadreEnrichissement;

    protected $signature = 'crm:entreprises:chercher-site-claude
                            {--lot= : Un seul lot, 1 à 7 (défaut : tous, dans l\'ordre)}
                            {--limite= : Ne traiter que N fiches au plus}
                            {--jusqua= : Arrêt propre à HH:MM, heure de Paris}
                            {--forcer : Passer outre la fenêtre de lancement (essai)}
                            {--dry-run : Aucun appel, aucune écriture : compte et coût maximal estimé}';

    protected $description = 'Fiches cherchées sans résultat : Claude propose des adresses, seule la preuve par le SIREN écrit le site. PAYANT, éteint par défaut.';

    public function handle(FicheEnvoyable $fiches, DomainFinderService $finder): int
    {
        $lot = $this->entier('lot', 7);
        $limite = $this->entier('limite');
        if ($lot === false || $limite === false) {
            return $this->refus('Options invalides (--lot 1 à 7, --limite ≥ 1).');
        }
        $lots = $lot === null ? PerimetreEnrichissement::LOTS : [$lot];
        $aBlanc = (bool) $this->option('dry-run');
        if (! $aBlanc && ($code = $this->refusClaude('claude_recherche_web_active', 'CRM_CLAUDE_RECHERCHE_WEB_ACTIVE')) !== null) {
            return $code;
        }

        return $this->encadrer(function () use ($lots, $limite, $aBlanc, $fiches, $finder): int {
            if ($aBlanc) {
                $n = 0;
                foreach ($lots as $lot) {
                    [$sql, $liaisons] = PerimetreEnrichissement::compteSansResultatSql($this->workspaceId, $lot);
                    $n += (int) DB::selectOne($sql, $liaisons)->n;
                }
                $this->info('[À BLANC] aucun appel, aucune écriture.');
                $this->afficherCout(min($n, $limite ?? $n), RechercheSiteClaude::coutMaximal(), BudgetClaude::POSTE_RECHERCHE_WEB);

                return self::SUCCESS;
            }
            $arreter = fn (): bool => $this->doitArreter();
            $recherche = new RechercheSiteClaude(
                $this->workspaceId,
                new AppelClaude($this->workspaceId, new BudgetClaude, RotationCles::depuisConfig(), $arreter),
                new PreuveSiren($this->lecteur(), $finder),
                $fiches,
            );
            try {
                $faites = 0;
                foreach ($lots as $lot) {
                    $faites += $recherche->traiter($lot, $limite === null ? null : $limite - $faites, $arreter);
                }

                return $this->codeFinal();
            } finally {
                $this->afficher(RechercheSiteClaude::LIBELLES, $recherche->bilan);
            }
        });
    }
}
