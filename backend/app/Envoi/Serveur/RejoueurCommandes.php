<?php

namespace App\Envoi\Serveur;

use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Cache;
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
        private readonly Alerte $alerte,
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
                    if ($i['commande'] !== 'retrait' && ! $this->encoreDue((string) $espace, $i['commande_id'])) {
                        continue;
                    }
                    if ($i['commande'] === 'reprise' ? $this->reprendre((string) $espace, $i) : $this->commandeur->commander((string) $espace, $i['source'], $i['commande_id'], $i['commande'], $i['commande'] === 'retrait' ? ($this->journal->cibles((string) $espace, $i['commande_id']) ?? []) : [])) {
                        $bilan['rejouees']++;
                    }
                } catch (Throwable $e) {
                    $bilan['echecs']++;
                    Log::warning('envoi.rejeu_commande_echec', ['workspace_id' => (string) $espace, 'commande_id' => $i['commande_id'], 'motif' => $e::class]);
                }
            }
        }

        return $bilan;
    }

    /** Relu juste avant l'envoi : le lot peut durer, et une pause ou une reprise plus récente a pu arriver depuis. */
    private function encoreDue(string $espace, string $commandeId): bool
    {
        return in_array($commandeId, array_column($this->journal->nonAcquittees($espace, self::LIMITE_PAR_ESPACE), 'commande_id'), true);
    }

    /**
     * Une reprise demandée par un humain et restée sans réponse. Même règle que la commande : dépassée dès qu'un arrêt est postérieur à SA
     * demande (repère écrit avec l'intention), elle n'est plus jamais renvoyée. Après une heure non plus : un humain est invité à la redemander.
     *
     * @param  array{commande_id: string, commande: string, source: string}  $intention
     */
    private function reprendre(string $espace, array $intention): bool
    {
        ['repere' => $repere, 'valide' => $valide] = $this->journal->intentionReprise($espace, $intention['commande_id']);
        if ($repere === null || $this->journal->arretDepuis($espace, $repere)) {
            return false; // un arrêt voulu depuis : rien à redemander
        }
        if (! $valide) {
            $this->inviterARelancer($espace, $intention);

            return false;
        }

        return (new DemandeReprise($this->commandeur, $this->registre))->executer($espace, $intention['source'], $intention['commande_id'], $repere) !== 'depassee';
    }

    /** @param array{commande_id: string, commande: string, source: string} $intention */
    private function inviterARelancer(string $espace, array $intention): void
    {
        // Serveur désactivé depuis, espace repris par un autre : rien n'est en pause et rien n'est à redemander.
        if (! $this->registre->enPause($espace) && ! WorkspaceContext::run($espace, fn (): bool => DB::table('envoi_serveurs')->where('workspace_id', $espace)->where('source', $intention['source'])->where('actif', true)->exists())) {
            return;
        }
        try {
            if (! Cache::add('envoi:reprise-expiree:' . $intention['commande_id'], 1, now()->addDay())) {
                return; // une invitation par jour tant qu'elle n'est pas suivie
            }
        } catch (Throwable) {
            // Cache en panne : prévenir à tort plutôt que se taire.
        }
        $this->alerte->envoyer(
            'Reprise de l’envoi restée sans réponse (source ' . $intention['source'] . ', espace ' . substr($espace, 0, 8) . ')',
            'Demandée il y a plus de ' . JournalCommandes::REPRISE_VALIDE_MINUTES . " minutes, elle n’est plus renvoyée automatiquement. L’envoi reste en pause pour cet espace. Vérifier le serveur, puis relancer : envoi:reprendre {$espace} --auteur=",
            'envoi',
            'critique',
        );
    }
}
