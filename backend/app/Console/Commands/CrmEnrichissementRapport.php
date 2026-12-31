<?php

namespace App\Console\Commands;

use App\Crm\Claude\BudgetClaude;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\ArbitrageClaude;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\EssaisFiche;
use App\Crm\Sites\ExtractionClaude;
use App\Crm\Sites\PerimetreEnrichissement;
use App\Crm\Sites\PreuveOrigineAdresse;
use App\Crm\Sites\RechercheSiteClaude;
use App\Crm\Sites\TelephoneSiteVerifie;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V3-18 : où en est l'enrichissement ? LECTURE SEULE, des nombres seulement :
 * ni nom, ni domaine, ni SIREN, ni alias de clé.
 */
class CrmEnrichissementRapport extends Command
{
    protected $signature = 'crm:enrichissement:rapport';

    protected $description = 'Compteurs de l\'enrichissement : résultats par lot et étape, coordonnées relevées, propositions, dépense Claude. Lecture seule.';

    public function handle(): int
    {
        $espace = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))->whereNull('deleted_at')->value('id');
        if ($espace === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }

        return WorkspaceContext::run((string) $espace, function () use ($espace): int {
            $marqueur = "metadata -> '" . PerimetreEnrichissement::MARQUEUR . "'";
            $lignes = DB::select(
                "SELECT {$marqueur} ->> 'lot' AS lot, {$marqueur} ->> 'etape' AS etape, {$marqueur} ->> 'resultat' AS resultat, count(*) AS n
                   FROM companies WHERE workspace_id = ? AND deleted_at IS NULL AND ({$marqueur}) IS NOT NULL GROUP BY 1, 2, 3 ORDER BY 1, 2, 3",
                [$espace],
            );
            $this->table(['lot', 'dernière étape', 'résultat', 'fiches'], array_map(static fn (stdClass $l): array => [$l->lot, $l->etape, $l->resultat, $l->n], $lignes));

            $n = DB::selectOne(
                "SELECT count(*) FILTER (WHERE website_method = 'candidat-prouve') AS gratuits, count(*) FILTER (WHERE website_method = 'claude-prouve') AS claude,
                        count(*) FILTER (WHERE jsonb_exists(signals, ?) AND signals -> ?::text ->> 'mode' IS DISTINCT FROM ?) AS emails, count(*) FILTER (WHERE jsonb_exists(signals, ?)) AS telephones,
                        count(*) FILTER (WHERE jsonb_exists(metadata, ?)) AS extraites,
                        count(*) FILTER (WHERE jsonb_exists(metadata, ?)) AS a_prouver, count(*) FILTER (WHERE jsonb_exists_any(metadata, ?::text[])) AS essayees
                   FROM companies WHERE workspace_id = ? AND deleted_at IS NULL",
                [EmailSiteVerifie::CLE_SIGNAL, EmailSiteVerifie::CLE_SIGNAL, PreuveOrigineAdresse::MODE_ANTERIEUR, TelephoneSiteVerifie::CLE_SIGNAL, ExtractionClaude::MARQUEUR, RechercheSiteClaude::PAYEE,
                    '{' . implode(',', array_map(EssaisFiche::cle(...), array_keys(BudgetClaude::PLAFONDS_POSTES))) . '}', $espace],
            );
            $avis = DB::table('propositions_champs')->where('workspace_id', $espace)->where('entite', Propositions::ENTREPRISE)->where('champ', 'website')
                ->where('reference_externe', ArbitrageClaude::REFERENCE)->selectRaw('statut, count(*) AS n')->groupBy('statut')->pluck('n', 'statut');
            $this->table(['compteur', 'nombre'], [
                ['sites prouvés, étape gratuite', $n->gratuits],
                ['sites prouvés, cherchés par Claude', $n->claude],
                ['adresses génériques relevées sur un site prouvé', $n->emails],
                ['numéros relevés sur un site prouvé', $n->telephones],
                ['pages lues par Claude (extraction)', $n->extraites],
                ['réponses déjà payées, preuve à refaire (site en panne)', $n->a_prouver],
                ['fiches essayées sans succès (coupure, erreur ou panne)', $n->essayees],
                ['sites proposés par l\'IA, en attente', $avis['en_attente'] ?? 0],
                ['sites proposés par l\'IA, acceptés', $avis['acceptee'] ?? 0],
                ['sites proposés par l\'IA, refusés', $avis['refusee'] ?? 0],
            ]);

            $depenses = DB::table('depenses_claude_jour')->selectRaw('poste, sum(appels) AS appels, sum(reserve_micro) AS compte, sum(reel_micro) AS reel')->groupBy('poste')->orderBy('poste')->get();
            $dollars = static fn (mixed $micro): string => number_format((int) $micro / 1_000_000, 2, ',', ' ');
            $this->table(['poste Claude', 'appels', 'compté au plafond ($)', 'réel connu ($)'], $depenses->map(
                static fn (object $d): array => [$d->poste, $d->appels, $dollars($d->compte), $dollars($d->reel)],
            )->all());

            return self::SUCCESS;
        });
    }
}
