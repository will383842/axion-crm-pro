<?php

/*
 * Identité du robot de collecte (V1-17). Un seul robot, au nom honnête.
 * Les trois valeurs viennent du `.env` : rien de réel n'est écrit ici
 * (dépôt public). Les valeurs par défaut sont des exemples inertes.
 */

return [
    'agent' => [
        'nom' => env('COLLECTE_AGENT_NOM', 'RobotCollecte'),
        'version' => env('COLLECTE_AGENT_VERSION', '1.0'),
        'url' => env('COLLECTE_AGENT_URL', 'https://exemple.test/robot'),
        'contact' => env('COLLECTE_AGENT_CONTACT', 'robot@exemple.test'),
    ],
];
