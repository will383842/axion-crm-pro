<?php

namespace App\Envoi\Sante;

interface EmetteurAlerteSante
{
    /** Vrai si le COURRIEL est parti : la cloche seule n'acquitte pas l'alerte. Ne lève jamais. */
    public function alerter(string $workspaceId, string $source, Constat $constat): bool;
}
