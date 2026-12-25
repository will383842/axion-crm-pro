<?php

namespace App\Support;

/**
 * Ce que l'écran « Droits par rôle » affiche, en mots simples (ceux du menu). La base garde ses descriptions
 * techniques et ses clés : rien n'y est renommé. Un droit absent d'ici affiche sa description.
 */
final class LibellesDroits
{
    /** @var array<string, string> */
    public const ROLES = [
        'owner' => 'Propriétaire : accès total',
        'admin' => 'Administrateur : gère l’équipe',
        'operator' => 'Opérateur : peut créer et modifier, sans supprimer',
        'viewer' => 'Lecteur : lecture seule',
    ];

    /** @var array<string, string> */
    public const PERMISSIONS = [
        'companies.view' => 'Voir les entreprises',
        'companies.create' => 'Créer des entreprises',
        'companies.update' => 'Modifier les entreprises',
        'companies.delete' => 'Supprimer des entreprises',
        'scraping.run' => 'Lancer une collecte',
        'scraping.config' => 'Configurer les sources de collecte',
        'scraping.assist' => 'Préparer une collecte avec l’aide de l’IA (payant)',
        'llm.config' => 'Configurer les moteurs d’IA',
        'llm.view_usage' => 'Voir la consommation des moteurs d’IA',
        'proxies.config' => 'Configurer les serveurs relais',
        'rgpd.view' => 'Voir les demandes RGPD',
        'rgpd.handle' => 'Traiter les demandes RGPD',
        'rgpd.view_pii' => 'Voir en clair les demandes d’effacement (adresse, note, jeton)',
        'workspaces.manage' => 'Gérer les espaces',
        'users.manage' => 'Gérer les utilisateurs',
        'audit.view' => 'Voir le journal des actions',
        'data.export' => 'Exporter les données',
        'contacts.view_pii' => 'Voir les coordonnées complètes',
    ];
}
