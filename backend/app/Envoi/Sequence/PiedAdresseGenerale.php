<?php

namespace App\Envoi\Sequence;

/** Un compositeur qui sait remplacer son bloc habituel par le pied d'information de l'adresse générale. */
interface PiedAdresseGenerale
{
    /** Le compositeur à utiliser, ou null s'il manque une valeur : rien ne part. */
    public function pourAdresseGenerale(string $source): ?ComposeurSequence;
}
