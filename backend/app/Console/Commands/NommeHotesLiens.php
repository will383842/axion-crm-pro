<?php

namespace App\Console\Commands;

use App\Envoi\Liens\DepotHotesLiens;

/** Lignes ajoutées APRÈS les compteurs des commandes `envoi:liens:*` : quels hôtes regarder. Rien à regarder = rien d'écrit. */
trait NommeHotesLiens
{
    /** @param  array<string, ?string>  $hotes  hôte => détail */
    private function nommerHotes(string $titre, array $hotes): void
    {
        if ($hotes === []) {
            return;
        }
        ksort($hotes);
        $this->line($titre . ' : ' . implode(', ', array_map(static fn (string $h, ?string $d): string => $d === null ? $h : "{$h} ({$d})", array_keys($hotes), $hotes)));
    }

    private function direEspaces(DepotHotesLiens $depot): void
    {
        if ($depot->espacesEnErreur > 0) {
            $this->line("espaces illisibles : {$depot->espacesEnErreur} (hôtes non contrôlés, voir le journal)");
        }
        if ($depot->espacesSansDesinscription > 0) {
            $this->line("attention : lien de désinscription non calculable dans {$depot->espacesSansDesinscription} espace(s), son hôte n'est pas contrôlé (voir le journal)");
        }
    }
}
