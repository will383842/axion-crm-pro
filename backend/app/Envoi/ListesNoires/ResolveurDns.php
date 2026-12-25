<?php

namespace App\Envoi\ListesNoires;

/** Résolveur DNS injecté. Aucun réseau réel dans les tests : on y met un faux. */
interface ResolveurDns
{
    /**
     * Serveurs de noms RÉELLEMENT interrogés. Le contrôle n'est fiable que si TOUS sont locaux et non relayés,
     * et si la preuve par les points de test des listes réussit ({@see SurveillanceListes}).
     *
     * @return list<string>
     */
    public function adresses(): array;

    /**
     * Enregistrements A de $nom ; liste vide si NXDOMAIN (« non listé »). Toute erreur lève une exception.
     *
     * @return list<string>
     */
    public function interroger(string $nom): array;
}
