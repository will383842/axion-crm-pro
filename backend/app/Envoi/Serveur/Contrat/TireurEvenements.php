<?php

namespace App\Envoi\Serveur\Contrat;

use DateTimeImmutable;

/** Tirage par curseur (rattrapage). Interface NOUVELLE : `ServeurEnvoi` n'est pas touchée. */
interface TireurEvenements
{
    /** @param bool $reprise rattrapage demandé par un humain : lit au-delà de 72 h, même si le tirage est arrêté */
    public function tirer(string $workspaceId, string $source, ?string $curseur, int $limite, DateTimeImmutable $depuis, bool $reprise = false): LotSuivi;
}
