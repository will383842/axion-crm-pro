<?php

namespace App\Envoi\Imap;

use App\Envoi\Conformite\InformationDonnee;
use App\Support\WorkspaceContext;

/**
 * Un rebond lu par la relève, dur, mou ou de politique (5.7.x, rangé « auto_reponse » avec son code) : la personne n'a pas été informée
 * par ce message (`InformationDonnee::rebond`).
 */
final class RecepteurRetoursInformation implements RecepteurRetours
{
    public function recevoir(string $workspaceId, RetourDetecte $retour): void
    {
        if (in_array($retour->classe, [ClasseRetour::RebondDur, ClasseRetour::RebondMou], true) || preg_match('/^[45]\./', (string) $retour->codeDsn) === 1) {
            WorkspaceContext::run($workspaceId, fn () => (new InformationDonnee)->rebond($workspaceId, $retour->idInjection));
        }
    }
}
