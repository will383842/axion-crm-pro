<?php

namespace App\Envoi\Liens;

use App\Envoi\Campagnes\ConstructionSequence;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Providers\Envoi\OrchestrationServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Hôtes que porteront les messages à venir d'un espace : corps, pied de message, lien de désinscription. Ils sont contrôlés AVANT le premier
 * cycle, au lieu de n'être découverts qu'à son premier refus (deux heures d'attente). Chaque part vient de la source du message réel
 * (`ConstructionSequence`, `ComposeurSequenceMessage::pied`, `JetonDesinscription`) : rien n'est recalculé ici. LECTURE SEULE, aucun jeton émis.
 */
final class HotesPrevus
{
    public function __construct(
        private readonly ConstructionSequence $construction,
        private readonly DepotReglages $reglages,
        private readonly SourceExpeditionDb $expedition,
    ) {}

    /** @return array{hotes: list<string>, desinscription: bool} `desinscription` faux : son hôte n'a pas pu être calculé. Rien à envoyer = aucun hôte. */
    public function pour(string $ws): array
    {
        $corps = $this->corps($ws);
        if ($corps === []) {
            return ['hotes' => [], 'desinscription' => true];
        }
        $hotes = [];
        foreach ([...$corps, ComposeurSequenceMessage::pied($this->reglages->identite($ws))] as $texte) {
            $hotes = [...$hotes, ...ControleurLiens::hotesDuTexte(ControleurLiens::avecReplis($texte))['liens']];
        }
        $stop = $this->desinscription($ws);

        return ['hotes' => array_values(array_unique([...$hotes, ...$stop])), 'desinscription' => $stop !== []];
    }

    /** @return list<string> */
    private function corps(string $ws): array
    {
        $corps = DB::table('envoi_sequence_etapes AS e')->join('envoi_sequences AS s', fn ($j) => $j->on('s.id', 'e.sequence_id')->on('s.workspace_id', 'e.workspace_id'))
            ->where('e.workspace_id', $ws)
            // Séquence en cours, ou pas encore remplie (campagne en préparation) : l'hôte est contrôlé AVANT le premier départ.
            ->whereRaw("(EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = e.workspace_id AND i.sequence_id = e.sequence_id AND i.statut = 'active')
                OR NOT EXISTS (SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = e.workspace_id AND i.sequence_id = e.sequence_id))")
            ->pluck('e.corps')->map(fn (mixed $c): string => (string) $c)->all();
        // Campagne programmée dont la séquence n'est pas encore construite : les textes que la construction prendra.
        foreach (DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('statut', 'programmee')->whereNull('sequence_id')->orderBy('id')->get(['saisie', 'nb_etapes']) as $c) {
            $corps = [...$corps, ...$this->construction->corpsPrevus($ws, $c)];
        }

        return array_values($corps);
    }

    /** @return list<string> vide si le lien n'est pas calculable (adresse ou préfixe mal réglés, aucun domaine prêt) */
    private function desinscription(string $ws): array
    {
        try {
            $bases = JetonDesinscription::bases($ws, $this->expedition->domainesPrets($ws, OrchestrationServiceProvider::FLUX));
        } catch (QueryException $e) {
            throw $e; // une erreur de base n'est pas un réglage manquant : l'espace est compté en erreur
        } catch (RuntimeException) {
            return [];
        }

        return array_values(array_unique(array_map(ControleurLiens::hote(...), $bases)));
    }
}
