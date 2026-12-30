<?php

namespace App\Envoi\Sequence;

/** Le lecteur qui sait aussi lire l'adresse générale d'une fiche entreprise (inscription sans contact). */
interface LecteurAdresseGenerale
{
    /** L'adresse générale admise, ou null : rien ne doit partir. */
    public function lireEntreprise(string $workspaceId, int $entrepriseId): ?Fiche;
}
