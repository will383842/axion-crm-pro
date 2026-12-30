<?php

/**
 * V2-12 — notice d'information (RGPD art. 14) des personnes dont les coordonnées professionnelles sont collectées.
 * Valeurs fournies par l'environnement : le dépôt est public, aucune identité réelle n'y est écrite.
 */
return [
    'responsable' => env('NOTICE_RESPONSABLE', '[nom du responsable de traitement à renseigner]'),
    // Adresse postale écrite dans le message d'information (`MessageInformation`).
    'adresse' => env('NOTICE_ADRESSE', '[adresse postale à renseigner]'),
    'contact' => env('NOTICE_CONTACT', '[adresse de contact à renseigner]'),
    // La mention « Projet de texte » reste affichée, et tout passage réel refusé, tant que ce réglage ne dit pas clairement oui (`true`).
    'valide' => filter_var(env('NOTICE_VALIDEE', false), FILTER_VALIDATE_BOOLEAN),
    // Le paragraphe « relations LinkedIn » a SA validation : ni publié, ni ajout de relations, tant qu'elle ne dit pas clairement oui.
    'relations_valide' => filter_var(env('NOTICE_RELATIONS_VALIDEE', false), FILTER_VALIDATE_BOOLEAN),
    'relations_maj' => '2026-12-30',
    // Valeur à valider par le responsable du projet : la notice reste « non validée » par défaut.
    'duree' => env('NOTICE_DUREE', '3 ans après le dernier contact'),
    'maj' => '2026-12-16',
];
