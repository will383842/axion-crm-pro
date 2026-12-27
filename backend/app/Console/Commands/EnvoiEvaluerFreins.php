<?php

namespace App\Console\Commands;

use App\Envoi\Campagnes\EvaluationFreinsCampagnes;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\JourEnvoi;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Évalue les freins automatiques d’un espace et ouvre les pauses (alertes internes). DEUX boucles : les freins de TOUS les espaces
 * d’abord, puis les campagnes, pour qu’une mesure de campagne lente ne retarde jamais un frein d’espace.
 */
class EnvoiEvaluerFreins extends Command
{
    protected $signature = 'envoi:evaluer-freins {workspace? : identifiant du workspace (tous les espaces si absent)}';

    protected $description = 'Évalue les freins d’envoi (rebonds, plaintes, réponses, humain, homme mort)';

    public function handle(GardeChauffe $garde, DepotChauffe $depot, DepotSocle $socle, Alerte $alerte): int
    {
        $ws = $this->argument('workspace');
        $espaces = $ws !== null ? [(string) $ws] : $this->tousLesEspaces();
        $total = 0;
        $echecs = 0;
        $maintenant = now()->toDateTimeImmutable(); // horloge de l'appli (figeable en test), pas new DateTimeImmutable
        foreach ($espaces as $espace) {
            // Un espace en erreur ne doit pas empêcher d'évaluer les suivants (leurs freins comptent autant).
            try {
                foreach ($garde->evaluer($espace, $maintenant) as $d) {
                    $total++;
                    $this->warn($espace . ' — pause ouverte : ' . $d->motif . ($d->fournisseur !== null ? ' (' . $d->fournisseur . ')' : ''));
                }
                // X5 : un battement par jour et par espace, SEULEMENT après une évaluation sans exception (signal lu par le feu vert).
                $jour = JourEnvoi::de($maintenant);
                if (! $depot->dejaJournaliseLe($espace, 'evaluation_freins', $jour)) {
                    $socle->journaliser($espace, 'evaluation_freins', 'freins', [], $jour);
                }
            } catch (\Throwable $e) {
                $echecs++;
                // Jamais le message de l'exception (une QueryException porte du SQL et des valeurs) : classe seulement.
                Log::error('[ENVOI] évaluation des freins : espace en erreur.', ['workspace' => $espace, 'exception' => $e::class]);
                $this->error($espace . ' — évaluation impossible (' . $e::class . ') : détail au journal technique.');
                $this->alerterPanne($depot, $socle, $alerte, $espace, $maintenant, $e::class);
            }
        }
        $echecs += $this->evaluerCampagnes($espaces, $depot, $socle, $alerte, $maintenant);
        $this->info($total . ' pause(s) ouverte(s).');

        return $echecs > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string>  $espaces
     * @return int nombre d'espaces en échec
     */
    private function evaluerCampagnes(array $espaces, DepotChauffe $depot, DepotSocle $socle, Alerte $alerte, \DateTimeImmutable $maintenant): int
    {
        $echecs = 0;
        foreach ($espaces as $espace) {
            try {
                // Résolu ici : un défaut de construction ne doit pas toucher la première boucle.
                $r = app(EvaluationFreinsCampagnes::class)->evaluer($espace);
                foreach ($r['pauses'] as $campagne => $motif) {
                    $this->warn($espace . ' — campagne mise en pause : ' . $campagne . ' (' . $motif . ')');
                }
                $classe = $r['echecs'][0] ?? null;
            } catch (\Throwable $e) {
                $classe = $e::class;
                Log::error('[ENVOI] frein par campagne : espace en erreur.', ['workspace' => $espace, 'exception' => $classe]);
            }
            if ($classe !== null) {
                $echecs++;
                $this->error($espace . ' — campagnes non évaluées (' . $classe . ') : détail au journal technique.');
                $this->alerterPanne($depot, $socle, $alerte, $espace, $maintenant, $classe);
            }
        }

        return $echecs;
    }

    /** Une alerte critique par jour et par espace ; la classe de l'exception seulement, jamais son message. */
    private function alerterPanne(DepotChauffe $depot, DepotSocle $socle, Alerte $alerte, string $espace, \DateTimeImmutable $maintenant, string $classe): void
    {
        try {
            $jour = JourEnvoi::de($maintenant);
            if ($depot->dejaJournaliseLe($espace, 'alerte_panne_freins', $jour)) {
                return;
            }
            $socle->journaliser($espace, 'alerte_panne_freins', 'freins', [], $jour);
        } catch (\Throwable $e) {
            // Journal illisible : mieux vaut alerter deux fois (le canal regroupe les titres identiques) que se taire.
            Log::error('[ENVOI] alerte de panne des freins : journal en erreur.', ['workspace' => $espace, 'exception' => $e::class]);
        }
        $alerte->envoyer(
            'Évaluation des freins en panne : espace ' . $espace,
            'L’évaluation des freins a échoué (' . $classe . ') : des envois peuvent ne pas être freinés. Vérifier le journal technique.',
            'envoi',
            'critique',
        );
    }

    /** @return list<string> */
    private function tousLesEspaces(): array
    {
        return WorkspaceContext::runWithoutScope(
            'envoi:evaluer-freins : parcourt tous les espaces (lecture des identifiants seulement)',
            fn (): array => array_values(array_map('strval', DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all())),
        );
    }
}
