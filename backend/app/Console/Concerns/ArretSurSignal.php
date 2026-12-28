<?php

namespace App\Console\Concerns;

/**
 * SIGTERM / SIGINT pendant un traitement par lots : le lot en cours est fini (et validé), puis la commande sort.
 * Sans cette écoute, le signal tue le processus au milieu du lot et le passage reste « en cours » au journal.
 */
trait ArretSurSignal
{
    /** @phpstan-impure */
    private bool $arretDemande = false;

    /** @var array<int, callable|int> */
    private array $signauxAvant = [];

    private function ecouterArret(): void
    {
        $this->arretDemande = false;
        if (! extension_loaded('pcntl')) {
            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $numero) {
            $this->signauxAvant[$numero] = pcntl_signal_get_handler($numero);
            pcntl_signal($numero, function (): void {
                $this->arretDemande = true;
            });
        }
    }

    /**
     * À relire après une pause : le signal a pu arriver pendant l'attente.
     *
     * @phpstan-impure
     */
    private function arretRecu(): bool
    {
        return $this->arretDemande;
    }

    private function rendreSignaux(): void
    {
        foreach ($this->signauxAvant as $numero => $gestion) {
            pcntl_signal($numero, $gestion);
        }
        $this->signauxAvant = [];
    }
}
