<?php

namespace App\Envoi\Serveur\Kumo;

use RuntimeException;

/**
 * Il faut attendre : rien n'est parti, rien n'est compté. `motif` = code d'erreur de la passerelle, ou refus du CRM avant toute
 * requête ({@see self::DOMAINE_SANS_IP}, {@see self::IP_ILLISIBLE}).
 */
final class InjectionEnAttente extends RuntimeException
{
    public const DOMAINE_SANS_IP = 'domaine_sans_ip';

    public const IP_ILLISIBLE = 'ip_illisible';

    /** Ce qu'il faut faire, pour les motifs qui ne viennent pas d'une panne du serveur. */
    public const CONSIGNES = [
        self::DOMAINE_SANS_IP => 'Un domaine d\'envoi est lié à une IP retirée, ou à aucune alors que l\'espace en a connu plusieurs : le relier par envoi:domaine-ip.',
        self::IP_ILLISIBLE => 'L\'inventaire des IP d\'envoi est illisible : vérifier la base du CRM.',
        'espace_en_pause' => 'Le serveur d\'envoi est en pause alors qu\'aucune pause n\'est active dans le CRM. Il ne se reprend jamais seul : lancer envoi:reprendre, qui lève aussi « Tout arrêter » (s\'il répond « rien à reprendre », voir le RUNBOOK du serveur d\'envoi).',
        'indisponible' => 'Sur le serveur d\'envoi : KumoMTA arrêté, clé DKIM absente, ou sources.json changé sans redémarrer kumomta-envoi.',
        'source_requise' => 'Le serveur d\'envoi a plusieurs IP, mais le CRM n\'en connaît pas plusieurs : les inscrire toutes par envoi:ip-inventaire, puis relier chaque domaine par envoi:domaine-ip.',
        'sources_invalides' => 'Le serveur d\'envoi refuse son fichier sources.json : chaque IP doit y porter son nom annoncé (champ ehlo), sans doublon. Le corriger, puis redémarrer kumomta-envoi.',
        'source_inconnue' => 'L\'IP d\'un domaine d\'envoi n\'est pas dans sources.json du serveur d\'envoi : l\'y ajouter, ou corriger l\'inventaire du CRM.',
    ];

    public function __construct(public readonly string $motif)
    {
        parent::__construct('injection en attente, rien n\'est parti');
    }
}
