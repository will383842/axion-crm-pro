<?php

/*
 * V4-18 — lancement, depuis l'écran Collecte, des collectes qui tournent sur GitHub Actions.
 *
 * `COLLECTE_GITHUB_ACTIF` : interrupteur, ÉTEINT par défaut.
 * `COLLECTE_GITHUB_JETON` : jeton GitHub à portée minimale, posé dans l'environnement du SERVEUR seulement :
 *   jeton « fine-grained » limité à CE dépôt, permission « Actions : lecture et écriture » (« Metadata : lecture »
 *   est imposée par GitHub), AUCUN droit d'écriture sur le code (« Contents » non accordé). Jamais journalisé,
 *   jamais renvoyé par l'API. Absent : le bouton reste gris.
 */
return [
    'actif' => filter_var(env('COLLECTE_GITHUB_ACTIF', false), FILTER_VALIDATE_BOOL),
    'jeton' => env('COLLECTE_GITHUB_JETON') ?: null, // ligne vide du .env = absent
];
