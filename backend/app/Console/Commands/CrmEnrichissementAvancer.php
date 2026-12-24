<?php

namespace App\Console\Commands;

use App\Console\Concerns\CadreEnrichissement;
use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Sites\FicheEnvoyable;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\PerimetreEnrichissement;
use App\Crm\Sites\PreuveSiren;
use App\Crm\Sites\RechercheSiteClaude;
use App\Crm\Sites\ReleveCible;
use App\Services\Domain\DomainFinderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V3-18 : FAIRE AVANCER L'ENRICHISSEMENT, lot par lot, par paquets de 40.
 * Pour chaque paquet :
 *   1. l'étape gratuite (`crm:entreprises:chercher-site-sans-site`) ;
 *   2. la recherche A par Claude sur les fiches restées sans résultat, si son
 *      interrupteur, le budget et les clés le permettent ;
 *   3. l'e-mail et le téléphone des sites que ce paquet vient de prouver
 *      (`ReleveCible`).
 *
 * Chaque fiche n'est lue qu'UNE fois par exécution : une fiche en panne est
 * sautée, pas relue ; au lancement suivant, elle passe après les autres
 * (`EssaisFiche`). Le lot est fini quand il ne reste plus de fiche nouvelle.
 * L'heure d'arrêt est transmise aux étapes gratuites.
 *
 * Le lot courant est le premier où il reste du travail ; il passe au suivant
 * une fois fini. Un arrêt de Claude (budget, API, clés) n'arrête pas l'étape
 * gratuite : son code est rendu à la fin. L'arbitrage B et l'extraction C se
 * lancent à part (`crm:entreprises:arbitrer-site-claude`).
 *
 * Exige `CRM_RECHERCHE_SITE_ACTIVE` (étapes 1 et 3 écrivent). `--dry-run` :
 * aucun appel, aucun site lu, aucune écriture.
 *
 * SIGTERM : l'étape 2 finit sa fiche ; l'étape 1, commande existante, finit son
 * paquet (rien de payé n'y est perdu).
 *
 * ⛔ Pas au calendrier : lancement à la main.
 */
class CrmEnrichissementAvancer extends Command
{
    use CadreEnrichissement;

    protected $signature = 'crm:enrichissement:avancer
                            {--lot= : Un seul lot, 1 à 7 (défaut : le premier où il reste du travail, puis les suivants)}
                            {--limite= : Ne traiter que N fiches au plus}
                            {--jusqua= : Arrêt propre à HH:MM, heure de Paris}
                            {--forcer : Passer outre la fenêtre de lancement (essai)}
                            {--sans-claude : Étapes gratuites seulement}
                            {--plafond-usd= : Plafond de dépense de cette exécution, en dollars : ABAISSE le plafond en place, ne le relève jamais}
                            {--dry-run : Aucun appel, aucun site lu, aucune écriture : compte et coût maximal estimé}';

    protected $description = 'Avance l\'enrichissement par paquets de 40 : site gratuit, puis Claude si permis, puis e-mail et téléphone des sites prouvés. Éteint par défaut.';

    private const PAQUET = 40;

    private const LIBELLES = [
        'gratuites' => 'étape gratuite : fiches cherchées',
        'gratuites_restantes' => 'étape gratuite : non finies (site en panne, opposée ou écartée), à reprendre',
        'gratuites_prouvees' => 'étape gratuite : sites prouvés',
        'claude' => 'Claude : fiches parcourues',
        'claude_prouvees' => 'Claude : sites prouvés',
        'emails' => 'adresses génériques écrites',
        'telephones' => 'numéros écrits',
        'paquets' => 'paquets',
    ];

    /** @var array<string, int> */
    private array $bilan = [];

    public function handle(FicheEnvoyable $fiches, DomainFinderService $finder): int
    {
        $lot = $this->entier('lot', 7);
        $limite = $this->entier('limite');
        if ($lot === false || $limite === false || ! $this->abaisserPlafond()) {
            return $this->refus('Options invalides (--lot 1 à 7, --limite ≥ 1, --plafond-usd positif et au plus égal au plafond en place).');
        }
        $lots = $lot === null ? PerimetreEnrichissement::LOTS : [$lot];
        $aBlanc = (bool) $this->option('dry-run');
        if (! $aBlanc && config('crm.enrichissement.recherche_site_active') !== true) {
            return $this->refus('Refus d\'écrire : interrupteur éteint (CRM_RECHERCHE_SITE_ACTIVE=false). Seul --dry-run est possible.');
        }
        $avecClaude = ! (bool) $this->option('sans-claude');

        return $this->encadrer(function () use ($lots, $limite, $aBlanc, $avecClaude, $fiches, $finder): int {
            if ($aBlanc) {
                return $this->aBlanc($lots, $limite, $avecClaude);
            }
            $avecClaude = $avecClaude && config('crm.enrichissement.claude_recherche_web_active') === true && config('crm.enrichissement.payant_actif') === true;
            $this->line($avecClaude ? 'Recherche par Claude : permise.' : 'Recherche par Claude : non (interrupteur éteint ou --sans-claude).');
            $arreter = fn (): bool => $this->doitArreter();
            $recherche = $avecClaude ? new RechercheSiteClaude(
                $this->workspaceId,
                new AppelClaude($this->workspaceId, new BudgetClaude, RotationCles::depuisConfig(), $arreter),
                new PreuveSiren($this->lecteur(), $finder),
                $fiches,
            ) : null;
            $releve = new ReleveCible($this->workspaceId, fn (string $commande): int => $this->callSilently($commande, ['--limite' => '1', '--paquet' => '1', '--forcer' => true] + $this->heure()), $fiches);
            $releve->reparer();
            $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
            try {
                return $this->parcourir($lots, $limite, $recherche, $releve);
            } finally {
                $this->afficher(self::LIBELLES, $this->bilan);
            }
        });
    }

    /** @param  list<int>  $lots */
    private function parcourir(array $lots, ?int $limite, ?RechercheSiteClaude $recherche, ReleveCible $releve): int
    {
        $codeClaude = 0;
        $faites = 0;
        foreach ($lots as $lot) {
            $vues = [];
            while (! $this->doitArreter()) {
                $combien = $limite === null ? self::PAQUET : min(self::PAQUET, $limite - $faites);
                if ($combien <= 0) {
                    break 2;
                }
                [$code, $nouvelles, $gratuites, $prouvees] = $this->etapeGratuite($lot, $combien, $vues);
                if ($code !== 0) {
                    return $code;
                }
                $parClaude = 0;
                if ($recherche !== null && ! $this->doitArreter()) {
                    $deja = count($recherche->prouvees);
                    try {
                        $parClaude = $recherche->traiter($lot, $combien, fn (): bool => $this->doitArreter());
                    } catch (ArretClaude $e) {
                        $this->warn('Claude arrêté : ' . $e->getMessage() . ' Les étapes gratuites continuent.');
                        $codeClaude = $e->getCode();
                    }
                    $parRecherche = array_slice($recherche->prouvees, $deja);
                    $this->bilan['claude'] += $parClaude;
                    $this->bilan['claude_prouvees'] += count($parRecherche);
                    $prouvees = [...$prouvees, ...$parRecherche];
                    $recherche = $codeClaude === 0 ? $recherche : null;
                }
                if (($code = $this->releverCoordonnees($prouvees, $releve)) !== 0) {
                    return $code;
                }
                if ($nouvelles === 0 && $parClaude === 0) {
                    break; // plus aucune fiche nouvelle dans ce lot
                }
                $faites += max($gratuites, $parClaude);
                $this->bilan['paquets']++;
            }
        }

        return $this->codeFinal() ?: $codeClaude;
    }

    /**
     * Un paquet de la commande gratuite, sur des fiches que cette exécution n'a pas encore vues.
     *
     * @param  list<int>  $vues  fiches vues et NON marquées (les autres sortent seules de la sélection) ; complété ici
     * @return array{int, int, int, list<int>} code, fiches nouvelles, fiches marquées, fiches prouvées
     */
    private function etapeGratuite(int $lot, int $combien, array &$vues): array
    {
        $ids = [];
        foreach ([false, true] as $dejaEnPanne) {
            if (count($ids) < $combien) {
                [$sql, $liaisons] = PerimetreEnrichissement::selectionAFaireSql($this->workspaceId, $lot, $combien - count($ids), $vues, $dejaEnPanne);
                array_push($ids, ...array_map(static fn (stdClass $f): int => (int) $f->id, DB::select($sql, $liaisons)));
            }
        }
        if ($ids === []) {
            return [0, 0, 0, []];
        }
        $code = $this->callSilently('crm:entreprises:chercher-site-sans-site', ['--lot' => (string) $lot, '--fiches' => implode(',', $ids), '--paquet' => (string) self::PAQUET, '--forcer' => true] + $this->heure());
        $resultats = DB::table('companies')->whereNull('deleted_at')->whereIn('id', $ids)
            ->selectRaw("id, metadata -> '" . PerimetreEnrichissement::MARQUEUR . "' ->> 'resultat' AS resultat")->pluck('resultat', 'id')->filter();
        $prouvees = array_map('intval', array_keys($resultats->all(), 'prouve', true));
        array_push($vues, ...array_values(array_filter($ids, static fn (int $id): bool => ! isset($resultats[$id]))));
        $this->bilan['gratuites'] += $resultats->count();
        $this->bilan['gratuites_restantes'] += count($ids) - $resultats->count();
        $this->bilan['gratuites_prouvees'] += count($prouvees);
        if ($code !== 0 && $code !== GardeDisque::CODE_SORTIE) {
            $this->error('Étape gratuite en échec (pannes en série, ou erreur) : arrêt.');
        }

        return [$code, count($ids), $resultats->count(), $prouvees];
    }

    /** @return array<string, string> l'heure d'arrêt, transmise aux commandes lancées */
    private function heure(): array
    {
        return $this->fin === null ? [] : ['--jusqua' => $this->fin->format('H:i')];
    }

    /** @param  list<int>  $ids */
    private function releverCoordonnees(array $ids, ReleveCible $releve): int
    {
        foreach ($ids as $id) {
            if ($this->doitArreter()) {
                return 0; // le site reste prouvé ; ses coordonnées seront relevées par un passage `--depuis-debut` ou par l'extraction C
            }
            if (($code = $releve->fiche($id)) !== 0) {
                $this->error('Relevé des coordonnées en échec : arrêt.');

                return $code;
            }
            $f = DB::table('companies')->whereNull('deleted_at')->where('id', $id)->first(['email_generic', 'phone']);
            $this->bilan['emails'] += (int) (trim((string) $f?->email_generic) !== '');
            $this->bilan['telephones'] += (int) (trim((string) $f?->phone) !== '');
        }

        return 0;
    }

    /** @param  list<int>  $lots */
    private function aBlanc(array $lots, ?int $limite, bool $avecClaude): int
    {
        $this->info('[À BLANC] aucun appel, aucun site lu, aucune écriture.');
        $lignes = [];
        $total = 0;
        foreach ($lots as $lot) {
            $n = array_map(static fn (array $r): int => (int) DB::selectOne($r[0], $r[1])->n, [
                PerimetreEnrichissement::compteSql($this->workspaceId, $lot), PerimetreEnrichissement::compteSansResultatSql($this->workspaceId, $lot),
            ]);
            $lignes[] = [$lot, ...$n];
            $total += array_sum($n);
        }
        $this->table(['lot', 'à chercher (gratuit)', 'sans résultat (Claude)'], $lignes);
        if ($avecClaude) {
            // Au pire, aucune fiche n'est trouvée par l'étape gratuite : toutes passent à Claude.
            $this->afficherCout(min($total, $limite ?? $total), RechercheSiteClaude::coutMaximal(), BudgetClaude::POSTE_RECHERCHE_WEB);
        } else {
            $this->line('Sans Claude : coût nul.');
        }

        return self::SUCCESS;
    }

    /** `--plafond-usd` : seulement plus bas que le plafond en place (codé en dur, ou déjà abaissé par la configuration). */
    private function abaisserPlafond(): bool
    {
        $demande = $this->option('plafond-usd');
        if ($demande === null) {
            return true;
        }
        $reglage = config('crm.claude.plafond_execution_usd');
        $enPlace = min(BudgetClaude::PLAFOND_EXECUTION_MICRO / 1_000_000, is_numeric($reglage) ? (float) $reglage : INF);
        if (! is_numeric($demande) || (float) $demande <= 0 || (float) $demande > $enPlace) {
            return false;
        }
        config(['crm.claude.plafond_execution_usd' => (float) $demande]);

        return true;
    }
}
