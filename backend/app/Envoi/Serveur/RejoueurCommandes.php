<?php

namespace App\Envoi\Serveur;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Relit les INTENTIONS non acquittées du journal et les renvoie avec le MÊME commande_id (le serveur est
 * idempotent ; le journal aussi : une commande déjà acquittée n'est jamais renvoyée). Rien n'est fait tant que
 * `reel_actif` ET `k1_actif` ne sont pas vrais. Un échec est compté et journalisé SANS contenu de réponse ;
 * l'intention reste non acquittée, donc reprise au passage suivant.
 */
final class RejoueurCommandes
{
    public const LIMITE_PAR_ESPACE = 50;

    public function __construct(
        private readonly CommandeurServeur $commandeur,
        private readonly JournalCommandes $journal,
        private readonly RegistreInjections $registre,
        private readonly DepotSocle $depot,
    ) {}

    /** @return array{rejouees: int, echecs: int} */
    public function rejouer(): array
    {
        $bilan = ['rejouees' => 0, 'echecs' => 0];
        if (config('envoi.reel_actif') !== true || config('envoi.k1_actif') !== true) {
            return $bilan;
        }
        foreach (DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id') as $espace) {
            foreach ($this->journal->nonAcquittees((string) $espace, self::LIMITE_PAR_ESPACE) as $i) {
                try {
                    if ($i['commande'] !== 'retrait' && ! $this->encoreDue((string) $espace, $i)) {
                        continue;
                    }
                    if ($this->commandeur->commander((string) $espace, $i['source'], $i['commande_id'], $i['commande'], $i['commande'] === 'retrait' ? ($this->journal->cibles((string) $espace, $i['commande_id']) ?? []) : [])) {
                        $bilan['rejouees']++;
                        // La reprise demandée par un humain a enfin sa réponse : sans cela, le registre local resterait en pause pour toujours.
                        $i['commande'] === 'reprise' && $this->registre->leverPause((string) $espace, $i['source']);
                    }
                } catch (Throwable $e) {
                    $bilan['echecs']++;
                    Log::warning('envoi.rejeu_commande_echec', ['workspace_id' => (string) $espace, 'commande_id' => $i['commande_id'], 'motif' => $e::class]);
                }
            }
        }

        return $bilan;
    }

    /**
     * Relu juste avant l'envoi : le lot peut durer, et une pause ou une reprise plus récente a pu arriver. Une reprise n'est jamais
     * renvoyée tant que « Tout arrêter » est armé, même si la pause correspondante n'a pas pu être écrite au journal.
     *
     * @param  array{commande_id: string, commande: string, source: string}  $intention
     */
    private function encoreDue(string $espace, array $intention): bool
    {
        return in_array($intention['commande_id'], array_column($this->journal->nonAcquittees($espace, self::LIMITE_PAR_ESPACE), 'commande_id'), true)
            && ! ($intention['commande'] === 'reprise' && $this->depot->toutArreter($espace));
    }
}
