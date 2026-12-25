<?php

/*
 * Collecte par site (V1-35 à V1-42). Interrupteur FERMÉ par défaut : tant qu'il l'est,
 * aucun site ne passe « actif » et aucun passage réel n'est accepté.
 */
return [
    'sites_reel_enabled' => (bool) env('COLLECTE_SITES_REEL_ENABLED', false),
    // V2-16b : réparation d'une recette avec Claude. FERMÉE par défaut ; s'ajoute à l'interrupteur payant et au plafond « recettes ».
    'recettes_claude_enabled' => (bool) env('COLLECTE_RECETTES_CLAUDE_ENABLED', false),
    // V3-11 : classement par IA des commerciaux restés incertains (`ClassementLlm`). FERMÉ par défaut ; s'ajoute à l'interrupteur
    // payant (`CRM_ENRICHISSEMENT_PAYANT_ACTIF`), à l'inscription au registre IA et aux plafonds Claude existants.
    'classement_llm_enabled' => (bool) env('COLLECTE_CLASSEMENT_LLM_ENABLED', false),
    // V2-15 : planification des passages réels. FERMÉE par défaut ; s'ajoute à `sites_reel_enabled`.
    'sites_planifiee' => (bool) env('COLLECTE_SITES_PLANIFIEE', false),
    // Démarrage automatique des collectes « Planifiées ». ÉTEINT par défaut : avant de l'allumer, relire l'onglet « Planifiées » de
    // chaque espace (une date dépassée de moins de 24 h part à la première minute).
    'programmees_demarrage' => (bool) env('COLLECTE_PROGRAMMEES_DEMARRAGE', false),
    // V3-10 : re-passage hebdomadaire des sites déjà collectés. ÉTEINT par défaut ; s'ajoute à `sites_reel_enabled`.
    'repassage_planifie' => (bool) env('COLLECTE_REPASSAGE_PLANIFIE', false),
    // V3-10 : au-delà de cette part de fiches non revues (et plus de 2), la chute est anormale : personne n'est marqué.
    'repassage_chute_max_pct' => (int) env('COLLECTE_REPASSAGE_CHUTE_MAX_PCT', 30),
];
