<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * SEMEUR — une ligne réelle dans CHAQUE table portant `workspace_id`.
 *
 * ── Pourquoi c'est le vrai travail ──────────────────────────────────────────
 *
 * Un contrôle d'étanchéité qui ne trouve rien à voir passe toujours. Le plan
 * cite nommément un test d'étanchéité antérieur qui PRÉ-INSÉRAIT la ligne qu'il
 * devait faire produire : il ne testait rien. Le piège symétrique est celui-ci —
 * « aucune ligne visible sans contexte » est vrai par vacuité sur une table
 * vide. Prouver l'étanchéité de 55 tables demande donc d'abord d'y écrire, avec
 * leurs clés étrangères et leurs colonnes obligatoires.
 *
 * ── Comment les lignes sont écrites ─────────────────────────────────────────
 *
 * Par la connexion `pgsql_owner`, en AUTO-COMMIT : la transaction de
 * `RefreshDatabase` n'enveloppe que la connexion par défaut, et des lignes
 * non committées seraient invisibles depuis `pgsql_app`, qui est une AUTRE
 * session. Corollaire non négociable : `nettoyer()` doit être appelé dans un
 * `finally`, sinon ces lignes survivent au test et rougissent n'importe quel
 * autre fichier qui compte des lignes (piège déjà rencontré le 2026-08-16 dans
 * `RlsTest`).
 *
 * On pose aussi `app.current_workspace_id` sur la connexion propriétaire avant
 * d'écrire. Aujourd'hui c'est inutile (le propriétaire `axion` est SUPERUSER,
 * donc BYPASSRLS) ; le jour où il cessera de l'être, `FORCE ROW LEVEL SECURITY`
 * lui appliquera les policies et ce semis échouerait sans cette ligne.
 */
final class SemeurTablesScopees
{
    /**
     * Tables en ajout seul (trigger qui refuse DELETE), sans clé étrangère vers `workspaces`. `nettoyer()` les vide
     * comme celles de la liste suivante : rien ne le rappellerait, et d'autres fichiers comptent leurs lignes.
     *
     * @var list<string>
     */
    public const APPEND_SEUL = ['envoi_journal_commandes', 'envoi_controles_listes', 'envoi_config_versions', 'envoi_releves_sante', 'envoi_constats_sante', 'envoi_chauffe_reculs', 'envoi_tentatives_jours',
        // CRM v2 L8-02 : journal d'audit chaîné, ajout seul (déclencheur sur la mère partitionnée ; RLS par workspace_id déjà en place, sans FK vers workspaces).
        'audit_logs'];

    /**
     * Tables en ajout seul qui portent AUSSI une clé étrangère vers `workspaces` : leurs lignes
     * de test bloqueraient la suppression du workspace. `nettoyer()` les vide en suspendant le
     * trigger USER le temps d'une transaction (connexion propriétaire, tests seulement ; le
     * trigger de production n'est pas touché).
     *
     * @var list<string>
     */
    public const APPEND_SEUL_AVEC_FK = ['commerciaux_collectes_valeurs', 'commerciaux_collectes_propositions', 'envoi_injections_smtp', 'envoi_boites', 'envoi_oppositions', 'envoi_liens_desinscription', 'envoi_evenements', 'envoi_rattachements', 'envoi_reponses', 'envoi_reponses_classements', 'envoi_echecs_releve', 'envoi_messages_envoyes', 'envoi_chauffe_jours', 'envoi_pauses', 'envoi_inscriptions_evenements', 'envoi_feu_vert_preuves', 'envoi_temoins_journees', 'envoi_campagnes', 'envoi_campagnes_journal', 'envoi_campagnes_cibles_figees', 'envoi_liens_forcages', 'envoi_liens_hotes', 'envoi_liens_controles', 'envoi_campagne_codes', 'envoi_modeles', 'envoi_modele_versions', 'envoi_reputation_constats', 'envoi_temoins_acces', 'envoi_oppositions_registre', 'envoi_oppositions_linkedin', 'pl_prospects', 'pl_journal', 'pl_plafonds', 'pl_arret', 'collecte_sites', 'collecte_recettes', 'collecte_sites_journal', 'collecte_passages', 'collecte_travaux', 'commerciaux_collectes', 'commerciaux_collectes_sources', 'commerciaux_collectes_oppositions', 'commerciaux_collectes_oppositions_canaux', 'commerciaux_collectes_bases', 'commerciaux_collectes_historique', 'commerciaux_collectes_classement', 'reseau_apporteurs', 'reseau_apporteur_historique', 'reseau_apporteurs_indicateurs', 'reseau_effacements', 'reseau_campagnes_validations', 'reseau_enrichissements', 'reseau_enrichissements_journal', 'candidats_rapprochements', 'segments_prospects', 'envoi_regles_alerte', 'envoi_alertes_reglees', 'envoi_identite_versions', 'envoi_tentatives', 'envoi_domaines_rappels_dmarc', 'envoi_sequences_gestes', 'envoi_essais_blanc', 'envoi_feu_vert_decisions', 'envoi_injections_locales', 'envoi_oppositions_imports', 'envoi_campagnes_materialisations', 'envoi_boites_acces_imap', 'envoi_retraits_demandes', 'envoi_kumo_injections', 'envoi_kumo_etat', 'envoi_kumo_5xx', 'envoi_ips', 'envoi_pools', 'envoi_pool_membres', 'envoi_affectations', 'entreprises_ne_pas_demarcher', 'commerciaux_collectes_vues',
        'envoi_attestations_serveur_reel',
        // Relations LinkedIn en attente (DELETE et TRUNCATE refusés + FK workspaces et users).
        'relations_linkedin',
        'liste_trois_ans',
        'envoi_boites_codes_ajout',
        'envoi_serveurs_acces',
        'envoi_validations',
        'envoi_cles_personnes',
        'envoi_evenements_serveur',
        'envoi_dkim_publiques',
        // CRM v2 L8-01 : journal métier, ajout seul (déclencheur DELETE/TRUNCATE/UPDATE) + FK workspaces.
        'business_events',
        'envoi_departs',
        'envoi_contenus_envoyes',
        'envoi_registre_envois',
        'envoi_lectures_contenu',
        // EM-15 : boîtes reliées (DELETE et TRUNCATE refusés + FK workspaces et users).
        'suivi_boites', 'suivi_boites_acces', 'suivi_curseurs',
        // V4-01 : journal des appels de l'annuaire (ajout seul + FK workspaces).
        'espace_apporteur_journal',
    ];

    /**
     * Ordre d'insertion. Les parents d'abord : chaque table n'apparaît qu'après
     * celles dont ses clés étrangères dépendent. Le nettoyage parcourt cette
     * liste à l'envers.
     *
     * ⚠️ Cette liste est comparée au scan de `EtancheiteWorkspace` par le test
     * « le semeur couvre TOUTES les tables scopées » : une table ajoutée par une
     * migration future et non semée ici fait ROUGIR ce test. C'est le seul
     * moyen qu'une table nouvelle ne devienne pas un trou silencieux.
     *
     * @var list<string>
     */
    public const ORDRE = [
        // ── Racines ──────────────────────────────────────────────────────────
        // 2026-09-29 (chantier 3) : registre des personnes retirees, sans cle
        // etrangere. EN TETE : le nettoyage (ordre inverse) le vide APRES
        // `contacts`, dont chaque suppression peut y ecrire.
        'contacts_retires',
        'companies',
        'contacts',
        'tags',
        'candidates',
        'crm_pipelines',
        'pipeline_stages',
        'crm_lost_reasons',
        'deals',
        'campaigns',
        'email_templates',
        'email_sends',
        'email_audiences',
        // 2026-09-30 : la liste manuelle AVANT ses membres (clé étrangère).
        'listes_manuelles',
        'linkedin_accounts',
        'media',
        // 2027-01-01 : le relevé podcast APRÈS son média (clé étrangère).
        'media_podcasts',
        // Lot L4-C : la personne AVANT son abonnement (clé étrangère).
        'personnes',
        // 2026-09-27 : l'événement AVANT son lien organisateur (clé étrangère).
        'events',
        // ── Feuilles ─────────────────────────────────────────────────────────
        'abonnements',
        // 2026-11-03 (contrat v3 de l'origine) : origines archivées d'une personne —
        // feuille de `personnes` (ajout seul pour le rôle applicatif).
        'personne_origines_archive',
        'activities',
        // 2026-09-30 (chantier 5) : adresses generiques partagees (empreintes).
        'adresses_partagees',
        'ai_act_register',
        'analytics_attribution',
        'analytics_cohorts',
        'analytics_daily_rollups',
        'analytics_funnels',
        'analytics_kpis',
        'audience_members',
        'business_events',
        'candidate_tag',
        'company_tag',
        // 2026-10-05 (lot O14) : IDCC et OPCO d'une entreprise — feuille de
        // `companies` ; et le journal des passages de `crm:enrichir-opco`.
        'companies_opco',
        'companies_opco_passages',
        // 2026-10-03 (N12) : provenance tiers d'une personne — feuille de
        // `contacts`.
        'contacts_provenances_tiers',
        // 2026-10-03 (N13) : propositions venues d'un tiers — feuille de
        // `companies` (pas de clé étrangère : un déclencheur vérifie l'espace).
        'propositions_champs',
        // L3c-0 : marque de mise à l'écart d'une proposition (clé étrangère vers
        // `propositions_champs`, ON DELETE RESTRICT) : APRÈS elle, pour que le nettoyage
        // (ordre inverse) la vide d'abord.
        'propositions_champs_ecartees',
        // Envoi P0 L3 : verdicts d'adresse et domaines d'envoi (sans clé étrangère entre eux).
        'envoi_verdicts_adresse',
        'envoi_domaines',
        // FINI-M0B : attestations du serveur réel (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK).
        'envoi_attestations_serveur_reel',
        // FINI-M0A : inventaire des IP d'envoi (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK).
        'envoi_ips',
        // Envoi R15 : rappels DMARC (ajout seul + FK workspaces et envoi_domaines) : APPEND_SEUL_AVEC_FK ; APRÈS son domaine parent.
        'envoi_domaines_rappels_dmarc',
        // Envoi P0 L1 : séquences, étapes, inscriptions, messages (dans l'ordre des clés étrangères).
        'envoi_sequences',
        'envoi_sequence_etapes',
        'envoi_sequences_gestes', // S1-A : après `envoi_sequences` (FK composite).
        'envoi_inscriptions',
        // Envoi P0 L1 : trace des événements d'inscription (ajout seul + FK composite vers `envoi_inscriptions`) : APPEND_SEUL_AVEC_FK.
        'envoi_inscriptions_evenements',
        'envoi_messages',
        // Envoi K13 : contrôles de listes noires, ajout seul (trigger) : voir APPEND_SEUL.
        'envoi_controles_listes',
        'envoi_config_versions',
        'envoi_releves_sante',
        'envoi_constats_sante',
        // Envoi L8-F07a : reculs de chauffe, ajout seul (trigger) : voir APPEND_SEUL.
        'envoi_chauffe_reculs',
        // Envoi P0 L5 : l'opposition (clé étrangère vers le lien de désinscription) APRÈS elle — le nettoyage (ordre inverse) la vide d'abord.
        'envoi_liens_desinscription',
        'envoi_oppositions',
        // Envoi P0 L5 (suivi) : état de la relance des effets d'opposition (sans clé étrangère vers l'opposition).
        'envoi_relances_effets',
        'coverage_zones',
        'crm_notes',
        'crm_tasks',
        'dnc_lists',
        'duplicate_flags',
        'email_events',
        'email_inboxes',
        'email_threads',
        'email_verification_logs',
        'email_warmup_pools',
        'event_organizers',
        // 2026-09-29 (chantier 3) : la ligne « organisation professionnelle »
        // d'une fiche — feuille de `companies`.
        'federations',
        // 2026-10-25 : établissements FINESS d'une société (import des officines).
        'finess_etablissements',
        // 2026-09-30 (chantier 5) : journal des fusions — APRES `duplicate_flags`
        // (cle etrangere `flag_id`).
        'fusions_fiches',
        // 2026-09-30 (chantier 5) : empreintes d'une fusion — APRÈS elle.
        'fusions_empreintes',
        'health_practitioners',
        // 2026-10-03 (lot N8) : journal des passages de la mise à jour INSEE.
        'insee_mises_a_jour',
        // 2026-10-06 : journal des passages de `crm:insee:importer-familles`.
        'insee_imports_familles',
        'invitations',
        'journalists',
        'linkedin_invitations',
        'linkedin_messages',
        'linkedin_profiles_cache',
        'linkedin_sequences',
        // 2026-10-03 : le curseur persistant d'un traitement par lots (lot N6).
        'curseurs_traitements',
        // 2026-09-30 : l'appartenance d'une fiche à une liste manuelle.
        'listes_manuelles_membres',
        'llm_usage',
        'llm_use_cases',
        'notifications',
        // 2026-11-10 (envoi P0 L0) : socle local d'envoi. Le journal est en AJOUT SEUL
        // (trigger) : voir APPEND_SEUL.
        'envoi_drapeaux',
        'envoi_journal_commandes',
        'envoi_temoins',
        // 2026-11-11 (envoi K1a) : serveurs d'envoi (le commande_id vit dans envoi_journal_commandes).
        'envoi_serveurs',
        // Envoi P0 L7 : compteurs de chauffe, pauses et seuils d'un espace. Chauffe et pauses :
        // triggers anti-DELETE (voir APPEND_SEUL_AVEC_FK) ; le nettoyage de test les désarme le temps du DELETE.
        'envoi_chauffe_jours',
        'envoi_pauses',
        // Envoi L8-F04 : preuves du feu vert, ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK.
        'envoi_feu_vert_preuves',
        // Envoi L8-F15 : journées témoins, ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK.
        'envoi_temoins_journees',
        // Envoi R14 : règles d'alerte et alertes réglées, ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK.
        'envoi_regles_alerte',
        'envoi_alertes_reglees',
        // Envoi R14 : identité versionnée (ajout seul + FK : APPEND_SEUL_AVEC_FK) et réglages clé/valeur (pas de DELETE : nettoyer() les gère comme envoi_seuils).
        'envoi_identite_versions',
        'envoi_reglages',
        // Envoi S1-C : imports de listes de refus (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK), AVANT le registre (FK composite `import_id`).
        'envoi_oppositions_imports',
        // Envoi R13 : registre d'opposition manuel, ajout seul (trigger) : APPEND_SEUL_AVEC_FK, pour que le nettoyage de test retire ses lignes.
        'envoi_oppositions_registre',
        // PONT-LINKEDIN PL-M0A : registre d'opposition LinkedIn, ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK.
        'envoi_oppositions_linkedin',
        // Relations LinkedIn en attente (FK workspaces, users, contacts) : APPEND_SEUL_AVEC_FK.
        'relations_linkedin',
        'liste_trois_ans',
        // PONT-LINKEDIN PL-M0B : prospects (parent) puis journal (FK composite), plafonds, arrêt : ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK.
        'pl_prospects',
        'pl_journal',
        'pl_plafonds',
        'pl_arret',
        // V1-35 : sites (parent, jamais supprimés) puis recettes (FK composite, ajout seul) : APPEND_SEUL_AVEC_FK.
        'collecte_sites',
        // V2-17b : file des travaux de collecte (FK composite vers `collecte_sites`, jamais purgée) : APPEND_SEUL_AVEC_FK.
        'collecte_travaux',
        'collecte_recettes',
        // V1-40 : journal par site des réglages (ajout seul + FK composite vers `collecte_sites`) : APPEND_SEUL_AVEC_FK.
        'collecte_sites_journal',
        // V2-20 : apporteurs sous contrat (jamais supprimés, FK workspaces) : APPEND_SEUL_AVEC_FK.
        'reseau_apporteurs',
        // V4-12 : historique par entreprise (ajout seul, FK workspaces, sans clé vers l'apporteur) : APPEND_SEUL_AVEC_FK.
        'reseau_apporteur_historique',
        // V2-36c : indicateurs (FK vers l'apporteur) et journal des validations (ajout seul) : APPEND_SEUL_AVEC_FK.
        'reseau_apporteurs_indicateurs',
        // ADR V2-61 : empreintes des adresses effacées (ajout seul, FK workspaces) : APPEND_SEUL_AVEC_FK.
        'reseau_effacements',
        'reseau_campagnes_validations',
        // MC-01m : file « À valider » (jamais supprimée) puis son journal (ajout seul, FK composite) : APPEND_SEUL_AVEC_FK.
        'reseau_enrichissements',
        'reseau_enrichissements_journal',
        // V2-35 : propositions de rapprochement de candidats (jamais supprimées, FK workspaces) : APPEND_SEUL_AVEC_FK.
        'candidats_rapprochements',
        // V2-38 : entreprises à ne pas démarcher (ajout seul + FK workspaces) : APPEND_SEUL_AVEC_FK.
        'entreprises_ne_pas_demarcher',
        // V4-01 : journal des appels de l'annuaire (ajout seul + FK workspaces) : APPEND_SEUL_AVEC_FK.
        'espace_apporteur_journal',
        // V1-20 : journal commun des collectes, jamais purgé (ajout seul + FK workspaces) : APPEND_SEUL_AVEC_FK.
        'collecte_passages',
        // V2-01 : commerciaux collectés (FK site) puis leurs sources (FK commercial, site, passage) : APPEND_SEUL_AVEC_FK (DELETE gardé).
        'commerciaux_collectes',
        'commerciaux_collectes_sources',
        // V2-01 : registre d'opposition (empreintes sha256, ajout seul, sans FK) : APPEND_SEUL_AVEC_FK.
        'commerciaux_collectes_oppositions',
        // V2-47/48 : oppositions et bases légales par canal (FK commercial), ajout seul : APPEND_SEUL_AVEC_FK.
        'commerciaux_collectes_oppositions_canaux',
        'commerciaux_collectes_bases', 'commerciaux_collectes_historique',
        // V2-06 : classement (auto / manuel), sans FK, DELETE refusé : APPEND_SEUL_AVEC_FK.
        'commerciaux_collectes_classement',
        // V3-10 : dernière vue par site, sans FK fiche, DELETE refusé : APPEND_SEUL_AVEC_FK.
        'commerciaux_collectes_vues',
        // V2-04 (reste) : origines des informations (FK commercial, source, passage) puis propositions (FK valeur), DELETE refusé : APPEND_SEUL_AVEC_FK.
        'commerciaux_collectes_valeurs', 'commerciaux_collectes_propositions',
        // V2-14 : segments de prospects (ajout + rangement, DELETE gardé) : APPEND_SEUL_AVEC_FK.
        'segments_prospects',
        // Envoi R17 : constats de réputation (ajout seul + FK workspaces) : APPEND_SEUL_AVEC_FK.
        'envoi_reputation_constats',
        // Envoi R08 : campagnes (parent) puis journal et codes (FK composite) : APPEND_SEUL_AVEC_FK.
        'envoi_campagnes',
        'envoi_liens_forcages', // ENV-L5B : ajout seul, après sa campagne
        'envoi_liens_hotes', 'envoi_liens_controles', // ENV-L5B : hôtes surveillés (jamais supprimés) puis leur journal (ajout seul, FK composite)
        'envoi_campagnes_journal',
        'envoi_campagne_codes',
        // Cible figée d'une campagne (ajout seul + FK composite) : APPEND_SEUL_AVEC_FK.
        'envoi_campagnes_cibles_figees',
        // Envoi X1-L1 : matérialisation (FK composites vers `envoi_campagnes` ET `envoi_sequences`) : APPEND_SEUL_AVEC_FK.
        'envoi_campagnes_materialisations',
        // Envoi R08b : modèles de message (parent) puis leurs versions (FK composite) : APPEND_SEUL_AVEC_FK.
        'envoi_modeles',
        'envoi_modele_versions',
        // Envoi R16 : accès IMAP des témoins, ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK.
        'envoi_temoins_acces',
        // Envoi R06 : tentatives d'envoi par fournisseur, ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK.
        'envoi_tentatives',
        // Envoi S1-A : conservation agrégée (ajout seul, sans FK : APPEND_SEUL), butée par espace (sans FK, droits seuls), gestes de séquence (ajout seul + FK : APPEND_SEUL_AVEC_FK, APRÈS `envoi_sequences`).
        'envoi_tentatives_jours',
        'envoi_compteur_espace',
        // Envoi S1-B : essais à blanc, décisions de feu vert, injections locales (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK).
        'envoi_essais_blanc',
        'envoi_feu_vert_decisions',
        'envoi_injections_locales',
        // Envoi C3-0 : retraits et registre Kumo (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK).
        'envoi_retraits_demandes',
        'envoi_kumo_injections',
        'envoi_kumo_etat',
        'envoi_kumo_5xx',
        'envoi_seuils',
        // Envoi P0 L4 : boîtes SMTP puis injections (clé étrangère composite vers la boîte).
        // Ajout seul (trigger) ET clé étrangère vers `workspaces` : voir APPEND_SEUL_AVEC_FK.
        'envoi_boites',
        // Envoi D1-L1 : accès IMAP des boîtes, ajout seul, boîte du même espace vérifiée par déclencheur : APPEND_SEUL_AVEC_FK, APRÈS `envoi_boites`.
        'envoi_boites_acces_imap',
        // FINI-M0B : codes d'ajout de boîte (ajout seul + FK workspaces et users : APPEND_SEUL_AVEC_FK).
        'envoi_boites_codes_ajout',
        // EM-13 : accès chiffrés au serveur d'envoi (jamais de DELETE + FK workspaces et users : APPEND_SEUL_AVEC_FK).
        'envoi_serveurs_acces',
        // Envoi M0 PR-4 : clés de chiffrement par personne (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK).
        'envoi_cles_personnes',
        // Envoi M1 PR-5 : registre des départs, contenus chiffrés, registre des envois (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK) ; départs AVANT contenus AVANT registre.
        'envoi_departs',
        'envoi_contenus_envoyes',
        'envoi_registre_envois',
        'envoi_lectures_contenu',
        // EM-15 : la boîte reliée AVANT son accès et son curseur.
        'suivi_boites',
        'suivi_boites_acces',
        'suivi_curseurs',
        // ENV-POOL-A : pool d'envoi (ajout seul + FK workspaces) ; APRÈS envoi_ips, envoi_domaines, envoi_boites et envoi_inscriptions.
        'envoi_pools',
        'envoi_pool_membres',
        'envoi_affectations',
        'envoi_injections_smtp',
        'envoi_controles_dns',
        // Envoi C4 : paramètres DNS attendus et dernier résultat (mise à jour permise, jamais de DELETE applicatif).
        'envoi_domaines_parametres_dns',
        // Envoi P0 L6 : retours IMAP (ajout seul + FK workspaces : APPEND_SEUL_AVEC_FK) et curseurs.
        'envoi_evenements',
        // ENV-L1-EVT : événements tirés du serveur d'envoi (FK workspaces).
        'envoi_evenements_serveur',
        // EM-14 : clés DKIM publiques (jamais supprimées + FK workspaces : APPEND_SEUL_AVEC_FK).
        'envoi_dkim_publiques',
        'envoi_curseurs_imap',
        'envoi_rattachements',
        // Envoi R12 : texte chiffré des réponses et leurs classements (ajout seul + FK workspaces).
        'envoi_reponses',
        'envoi_reponses_classements',
        // Demandes de validation d'expéditeur (jamais de DELETE + FK workspaces, événement, inscription) : APPEND_SEUL_AVEC_FK.
        'envoi_validations',
        'envoi_echecs_releve',
        'envoi_messages_envoyes',
        'proxy_providers_config',
        'proxy_usage_log',
        'rgpd_requests',
        'rotations',
        'saved_views',
        'scraper_runs',
        'scraping_campaigns',
        'strategic_keywords',
        'unsubscribes',
        'web_vital_samples',
    ];

    /**
     * Référentiels sans `workspace_id` dont les clés étrangères ont besoin.
     * Créés une fois, idempotents, nettoyés à la fin.
     *
     * @return array{user_id: string, department_code: string, region_code: string, country_code: string}
     */
    public static function assurerReferentiels(Connection $owner): array
    {
        $userId = (string) Str::uuid();
        $owner->table('users')->insert([
            'id' => $userId,
            'email' => 'zz-etancheite-' . Str::random(10) . '@test.invalid',
            'name' => 'ZZ Étanchéité',
        ]);

        // `coverage_zones.department` référence `departments.code`, qui référence
        // `regions.code`, qui référence `countries.code_iso2`. Ces TROIS
        // référentiels sont peuplés par un SEEDER, pas par une migration : sur
        // une base fraîchement migrée ils sont VIDES, et la chaîne de clés
        // étrangères casse au premier maillon.
        $countryCode = 'ZZ';
        $regionCode = 'ZZ';
        $departmentCode = 'ZZ';

        // Code pays JETABLE (« ZZ », réservé par l'ISO 3166 aux usages privés) :
        // créer un vrai « FR » ici polluerait un référentiel que d'autres tests
        // s'attendent à trouver vide ou peuplé par le seeder officiel.
        $owner->table('countries')->insertOrIgnore([
            'code_iso2' => $countryCode,
            'code_iso3' => 'ZZZ',
            'name_fr' => 'ZZ Pays de test',
            'name_en' => 'ZZ Test country',
        ]);
        $owner->table('regions')->insertOrIgnore([
            'code' => $regionCode,
            'country_code' => $countryCode,
            'name' => 'ZZ Région de test',
        ]);
        $owner->table('departments')->insertOrIgnore([
            'code' => $departmentCode,
            'region_code' => $regionCode,
            'name' => 'ZZ Département de test',
        ]);

        return [
            'user_id' => $userId,
            'department_code' => $departmentCode,
            'region_code' => $regionCode,
            'country_code' => $countryCode,
        ];
    }

    /**
     * Sème EXACTEMENT une ligne dans chaque table de `ORDRE`, rattachée à
     * `$workspaceId`.
     *
     * @param  array{user_id: string, department_code: string, region_code: string, country_code: string}  $referentiels
     * @return array<string, int|string> identifiants des lignes parentes, pour diagnostic
     */
    public static function semer(Connection $owner, string $workspaceId, array $referentiels): array
    {
        $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $workspaceId]);

        $marque = substr(str_replace('-', '', $workspaceId), 0, 8);
        $user = $referentiels['user_id'];
        $ws = $workspaceId;

        $id = [];

        // Sans ce ré-emballage, l'échec dit « SQLSTATE[23502] » sans dire OÙ :
        // sur 55 tables, c'est une heure perdue à chaque évolution de schéma.
        $echec = static function (string $table, Throwable $e): never {
            throw new RuntimeException(
                "Semis impossible dans « {$table} » : " . $e->getMessage()
                . ' — corriger la charge utile dans SemeurTablesScopees::semer(), '
                . 'et surtout ne pas retirer la table du contrôle.',
                0,
                $e,
            );
        };

        $inserer = static function (string $table, array $valeurs) use ($owner, $ws, $echec): void {
            try {
                $owner->table($table)->insert(['workspace_id' => $ws] + $valeurs);
            } catch (Throwable $e) {
                $echec($table, $e);
            }
        };

        // ⚠️ `insertGetId` est réservé aux tables qui ont bien une colonne `id` :
        // `analytics_daily_rollups`, `analytics_kpis`, `candidate_tag`,
        // `company_tag` et `linkedin_profiles_cache` n'en ont pas (clé composite),
        // et Laravel y émettrait un `RETURNING "id"` qui échoue.
        $insererAvecId = static function (string $table, array $valeurs) use ($owner, $ws, $echec): int {
            try {
                return (int) $owner->table($table)->insertGetId(['workspace_id' => $ws] + $valeurs);
            } catch (Throwable $e) {
                $echec($table, $e);
            }
        };

        // ── Racines ──────────────────────────────────────────────────────────
        $id['companies'] = $insererAvecId('companies', [
            'siren' => str_pad((string) random_int(100000000, 999999999), 9, '0'),
            'denomination' => 'ZZ Étanchéité ' . $marque,
        ]);

        $id['contacts_retires'] = $insererAvecId('contacts_retires', [
            'cle_nom' => hash('sha256', 'zz-retire-' . $marque),
        ]);

        $id['contacts'] = $insererAvecId('contacts', [
            'company_id' => $id['companies'],
            'last_name' => 'ZZ Contact ' . $marque,
        ]);

        $id['tags'] = $insererAvecId('tags', [
            'slug' => 'zz-etancheite-' . $marque,
            'name' => 'ZZ Étanchéité ' . $marque,
        ]);

        $id['candidates'] = $insererAvecId('candidates', [
            'last_name' => 'ZZ Candidat ' . $marque,
            'relation_type' => 'candidat_autre',
        ]);

        $id['personnes'] = $insererAvecId('personnes', [
            'person_key' => hash('sha256', 'zz-personne-' . $marque),
            'premiere_source' => 'newsletter',
            'premiere_source_at' => now(),
            'legal_basis' => 'consent',
        ]);

        $inserer('abonnements', [
            'personne_id' => $id['personnes'],
            'canal' => 'lettre',
            'statut' => 'abonne',
            'dernier_evenement_at' => now(),
        ]);

        $inserer('personne_origines_archive', [
            'personne_id' => $id['personnes'],
            'cle' => 'zz-origine-' . $marque,
            'origine' => json_encode(['mot' => 'guide', 'date' => '2026-11-01T10:00:00Z']),
        ]);

        $id['events'] = $insererAvecId('events', [
            'external_ref' => 'zz-evenement-' . $marque,
            'nom' => 'ZZ Événement ' . $marque,
            'type' => 'salon',
        ]);

        $inserer('event_organizers', [
            'event_id' => $id['events'],
            'company_id' => $id['companies'],
        ]);

        $inserer('federations', [
            'company_id' => $id['companies'],
            'famille' => 'ordre',
            'niveau' => 'national',
            'pertinence' => 'haute',
            'contactabilite' => 'aucun_contact',
        ]);

        $id['crm_pipelines'] = $insererAvecId('crm_pipelines', [
            'name' => 'ZZ Pipeline ' . $marque,
            'slug' => 'zz-pipeline-' . $marque,
        ]);

        $id['pipeline_stages'] = $insererAvecId('pipeline_stages', [
            'pipeline_id' => $id['crm_pipelines'],
            'slug' => 'zz-etape-' . $marque,
            'name' => 'ZZ Étape',
        ]);

        $id['crm_lost_reasons'] = $insererAvecId('crm_lost_reasons', [
            'slug' => 'zz-perdu-' . $marque,
            'label' => 'ZZ Motif',
        ]);

        $id['deals'] = $insererAvecId('deals', [
            'company_id' => $id['companies'],
            'pipeline_id' => $id['crm_pipelines'],
            'stage_id' => $id['pipeline_stages'],
        ]);

        $id['campaigns'] = $insererAvecId('campaigns', [
            'name' => 'ZZ Campagne ' . $marque,
            'channel' => 'cold_email',
        ]);

        $id['email_templates'] = $insererAvecId('email_templates', [
            'slug' => 'zz-gabarit-' . $marque,
            'subject' => 'ZZ',
            'body_html' => '<p>ZZ</p>',
            'body_text' => 'ZZ',
        ]);

        $id['email_sends'] = $insererAvecId('email_sends', [
            'contact_id' => $id['contacts'],
            'campaign_id' => $id['campaigns'],
            'template_id' => $id['email_templates'],
            'status' => 'queued',
        ]);

        $id['email_audiences'] = $insererAvecId('email_audiences', [
            'name' => 'ZZ Audience ' . $marque,
        ]);

        $id['listes_manuelles'] = $insererAvecId('listes_manuelles', [
            'nom' => 'ZZ Liste ' . $marque,
        ]);

        $id['linkedin_accounts'] = $insererAvecId('linkedin_accounts', [
            'profile_url' => 'https://linkedin.invalid/in/zz-' . $marque,
        ]);

        $id['media'] = $insererAvecId('media', [
            'name' => 'ZZ Média ' . $marque,
            'media_type' => 'blog',
        ]);

        $inserer('media_podcasts', [
            'media_id' => $id['media'],
            'releve_le' => '2026-01-01',
        ]);

        // ── Feuilles ─────────────────────────────────────────────────────────
        $inserer('activities', [
            'type' => 'note',
            'kind' => 'scraped',
            'contact_id' => $id['contacts'],
            'person_key' => hash('sha256', 'zz-' . $marque),
        ]);

        $inserer('ai_act_register', [
            'system_name' => 'ZZ Système ' . $marque,
            'purpose' => 'ZZ',
            'risk_class' => 'minimal',
        ]);

        $inserer('analytics_attribution', [
            'deal_id' => $id['deals'],
            'touchpoint' => 'zz',
            'occurred_at' => now(),
        ]);

        $inserer('analytics_cohorts', [
            'cohort_period' => now()->startOfMonth()->toDateString(),
            'kind' => 'zz',
            'metric' => 'zz',
        ]);

        $inserer('analytics_daily_rollups', [
            'day' => now()->toDateString(),
            'kind' => 'zz',
        ]);

        $inserer('analytics_funnels', [
            'name' => 'ZZ Entonnoir ' . $marque,
            'steps' => '[]',
        ]);

        $inserer('analytics_kpis', [
            'kpi_key' => 'zz_' . $marque,
        ]);

        $inserer('audience_members', [
            'audience_id' => $id['email_audiences'],
            'company_id' => $id['companies'],
            'contact_id' => $id['contacts'],
        ]);

        $inserer('companies_opco', [
            'company_id' => $id['companies'],
            'siret' => '99999999900017',
            'idcc' => '9999',
            'opco' => 'atlas',
            'source' => 'saisie',
        ]);

        $inserer('companies_opco_passages', [
            'ressource_id' => 'zz-etancheite',
            'ressource_url' => 'https://example.invalid/zz.csv',
        ]);

        $inserer('contacts_provenances_tiers', [
            'contact_id' => $id['contacts'],
            'origine' => 'apporteur',
            'reference_externe' => 'zz-etancheite',
            'information_tiers_version' => 'information-article-14/v5',
        ]);

        $id['propositions_champs'] = $insererAvecId('propositions_champs', [
            'entite' => 'entreprise',
            'entite_id' => $id['companies'],
            'champ' => 'city',
            'valeur_proposee' => 'ZZ Etancheite',
            'origine' => 'apporteur',
        ]);

        $inserer('propositions_champs_ecartees', [
            'proposition_id' => $id['propositions_champs'],
            'motif' => 'demande_effacement',
        ]);

        $inserer('envoi_verdicts_adresse', [
            'empreinte_adresse' => hash('sha256', 'zz-etancheite@example.invalid'),
            'verdict' => 'valide',
            'verifie_le' => now(),
            'source' => 'zz-etancheite',
        ]);

        $id['envoi_liens_desinscription'] = $insererAvecId('envoi_liens_desinscription', [
            'empreinte_adresse' => hash('sha256', 'zz-etancheite-l5@example.invalid'),
        ]);

        $inserer('envoi_oppositions', [
            'lien_id' => $id['envoi_liens_desinscription'],
            'empreinte_adresse' => hash('sha256', 'zz-etancheite-l5@example.invalid'),
            'canal' => 'page',
        ]);

        $inserer('envoi_relances_effets', [
            'cle' => 'opposition:1',
            'essais' => 1,
            'pas_avant' => now(),
        ]);

        $domaineId = $insererAvecId('envoi_domaines', [
            'nom' => 'zz-etancheite.example.invalid',
            'achete_le' => '2026-01-01',
        ]);
        $inserer('envoi_domaines_rappels_dmarc', [
            'domaine_id' => $domaineId,
            'politique' => 'none',
            'auteur' => 'zz',
        ]);

        $inserer('envoi_attestations_serveur_reel', [
            'geste' => 'atteste',
            'auteur' => 'zz',
            'motif' => 'zz étanchéité : attestation de test',
        ]);

        $inserer('envoi_ips', [
            'id' => (string) Str::uuid(),
            'ref' => '192.0.2.1',
            'flux' => 'prospection',
            'auteur' => 'zz',
        ]);

        $sequence = (string) Str::uuid();
        $inserer('envoi_sequences', ['id' => $sequence, 'nom' => 'ZZ Étanchéité']);
        $inserer('envoi_sequence_etapes', [
            'sequence_id' => $sequence, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'ZZ sujet', 'corps' => 'ZZ corps',
        ]);
        $inscription = (string) Str::uuid();
        $inserer('envoi_inscriptions', [
            'id' => $inscription, 'sequence_id' => $sequence, 'contact_id' => $id['contacts'], 'entreprise_id' => $id['companies'],
            'empreinte_adresse' => hash('sha256', 'zz-etancheite@example.invalid'),
            'prochaine_echeance' => now(), 'version_figee' => '{}',
        ]);
        $inserer('envoi_inscriptions_evenements', [
            'inscription_id' => $inscription, 'entreprise_id' => $id['companies'],
            'empreinte_adresse' => hash('sha256', 'zz-etancheite@example.invalid'), 'evenement' => 'reponse',
        ]);
        $inserer('envoi_messages', [
            'inscription_id' => $inscription, 'etape' => 1, 'statut' => 'reserve', 'message_id' => '<zz-etancheite@example.invalid>',
        ]);

        $inserer('envoi_config_versions', [
            'empreinte' => hash('sha256', 'zz-etancheite'),
            'statut' => 'invalide',
        ]);

        $inserer('envoi_controles_listes', [
            'type' => 'domaine',
            'ressource' => 'zz-etancheite.example.invalid',
            'statut' => 'non_liste',
            'zone' => '*',
        ]);

        $inserer('envoi_chauffe_reculs', [
            'ressource_type' => 'ip',
            'ressource' => 'zz-etancheite',
            'motif' => 'zz-etancheite',
            'auteur' => 'zz-etancheite',
            'date_recul' => '2026-01-01',
        ]);

        $campagne = (string) Str::uuid();
        $inserer('envoi_campagnes', [
            'id' => $campagne, 'nom' => 'zz-etancheite', 'cible' => '{"type":"liste","reference":"zz","libelle":"zz"}',
            'nb_etapes' => 1, 'cree_par' => 'zz-etancheite',
        ]);
        // Le journal n'accepte qu'une transition réelle : la campagne passe d'abord à « a_valider » (propriétaire, version 2).
        $hoteLien = $insererAvecId('envoi_liens_hotes', ['hote' => 'zz-lien.example.test']);
        $inserer('envoi_liens_controles', ['hote_id' => $hoteLien, 'nature' => 'listes', 'resultat' => 'non_liste']);
        $inserer('envoi_liens_forcages', [
            'campagne_id' => $campagne, 'campagne_version' => 1, 'empreinte_contenu' => hash('sha256', 'zz-contenu'),
            'empreinte_hotes' => hash('sha256', 'zz-hotes'), 'hotes' => '[]', 'force_par' => (string) Str::uuid(), 'motif' => 'Motif fictif de test',
        ]);
        $owner->table('envoi_campagnes')->where('id', $campagne)->update(['statut' => 'a_valider', 'version' => 2]);
        $inserer('envoi_campagnes_journal', [
            'campagne_id' => $campagne, 'transition' => 'brouillon>a_valider', 'auteur' => 'zz-etancheite',
            'motif' => 'zz-etancheite', 'cle_idempotence' => 'zz-etancheite-' . $marque,
        ]);
        // Envoi X1-L1 : matérialisation de cette campagne (sans lien de séquence : le lien est posé par l'application, pas par le semeur).
        $inserer('envoi_campagnes_materialisations', ['campagne_id' => $campagne]);
        $inserer('envoi_campagnes_cibles_figees', ['campagne_id' => $campagne, 'type' => 'liste', 'nom' => 'zz-etancheite', 'delai_entreprise_jours' => 90, 'delai_personne_jours' => 90, 'auteur' => 'zz-etancheite']);
        $inserer('envoi_campagne_codes', ['campagne_id' => $campagne, 'empreinte' => hash_hmac('sha256', 'zz-etancheite', 'cle-de-semeur-seulement'), 'cle_version' => 1, 'expire_le' => '2026-01-01 00:00:00+00']);
        $modele = (string) Str::uuid();
        $inserer('envoi_modeles', ['id' => $modele, 'nom' => 'zz-etancheite', 'cree_par' => 'zz-etancheite']);
        $inserer('envoi_modele_versions', ['modele_id' => $modele, 'numero' => 1, 'objet' => 'zz', 'corps' => 'zz', 'auteur' => 'zz-etancheite']);

        $inserer('envoi_releves_sante', [
            'source' => 'zz-etancheite',
            'mesure_le' => '2026-01-01 00:00:00+00',
            'ok' => true,
        ]);

        $inserer('envoi_constats_sante', [
            'source' => 'zz-etancheite',
            'code' => 'disque',
            'etat' => 'ouvert',
            'gravite' => 'attention',
        ]);

        $inserer('listes_manuelles_membres', [
            'liste_id' => $id['listes_manuelles'],
            'company_id' => $id['companies'],
            'origine' => 'coche',
        ]);

        $inserer('curseurs_traitements', [
            'traitement' => 'zz:etancheite',
            'dernier_id' => 1,
        ]);

        $inserer('business_events', [
            'action' => 'zz.etancheite',
            'actor_user_id' => $user,
        ]);

        $inserer('candidate_tag', [
            'candidate_id' => $id['candidates'],
            'tag_id' => $id['tags'],
        ]);

        $inserer('company_tag', [
            'company_id' => $id['companies'],
            'tag_id' => $id['tags'],
        ]);

        $inserer('coverage_zones', [
            'department' => $referentiels['department_code'],
        ]);

        $inserer('crm_notes', [
            'content' => 'ZZ note ' . $marque,
            'contact_id' => $id['contacts'],
            'author_id' => $user,
        ]);

        $inserer('crm_tasks', [
            'title' => 'ZZ tâche ' . $marque,
            'contact_id' => $id['contacts'],
            'assignee_id' => $user,
        ]);

        $inserer('dnc_lists', [
            'name' => 'ZZ Liste ' . $marque,
        ]);

        $inserer('duplicate_flags', [
            'entity_type' => 'company',
            'entity_a_id' => $id['companies'],
            'entity_b_id' => $id['companies'] + 1,
            'similarity' => 0.900,
        ]);

        $id['fusions_fiches'] = $insererAvecId('fusions_fiches', [
            'garde_id' => $id['companies'],
            'absorbee_id' => $id['companies'] + 1,
            'motif' => 'nom_cp',
            'mode' => 'manuel',
            'absorbee_supprimee_le' => now(),
        ]);

        $inserer('fusions_empreintes', [
            'fusion_id' => $id['fusions_fiches'],
            'chemin' => 'champs.website',
            'empreinte' => hash('sha256', 'zz-fusion-' . $marque),
        ]);

        $inserer('adresses_partagees', [
            'email_empreinte' => hash('sha256', 'zz-partagee-' . $marque),
            'domaine' => 'zz-etancheite.invalid',
            'nb_fiches' => 2,
            'nature' => 'inconnue',
        ]);

        $inserer('email_events', [
            'email_send_id' => $id['email_sends'],
            'event_type' => 'delivered',
        ]);

        $inserer('email_inboxes', [
            'email' => 'zz-boite-' . $marque . '@test.invalid',
            'provider' => 'zz',
        ]);

        $inserer('email_threads', [
            'contact_id' => $id['contacts'],
            'campaign_id' => $id['campaigns'],
        ]);

        $inserer('email_verification_logs', [
            'email' => 'zz-verif-' . $marque . '@test.invalid',
            'status' => 'valid',
        ]);

        $inserer('email_warmup_pools', [
            'domain' => 'zz-' . $marque . '.test.invalid',
        ]);

        $inserer('finess_etablissements', [
            'company_id' => $id['companies'],
            'siret' => sprintf('94%012d', crc32($marque)),
            'categorie' => '620',
        ]);

        $inserer('health_practitioners', [
            'company_id' => $id['companies'],
            'nom' => 'ZZ Praticien ' . $marque,
            'rpps' => '9' . substr($marque, 0, 9),
        ]);

        $inserer('invitations', [
            'email' => 'zz-invit-' . $marque . '@test.invalid',
            'role_slug' => 'viewer',
            'invited_by' => $user,
            'token_hash' => hash('sha256', 'zz-invit-' . $marque),
            'expires_at' => now()->addDays(7),
        ]);

        $inserer('journalists', [
            'media_id' => $id['media'],
            'company_id' => $id['companies'],
            'last_name' => 'ZZ Journaliste ' . $marque,
        ]);

        $inserer('linkedin_invitations', [
            'account_id' => $id['linkedin_accounts'],
            'contact_id' => $id['contacts'],
            'status' => 'queued',
        ]);

        $inserer('linkedin_messages', [
            'account_id' => $id['linkedin_accounts'],
            'contact_id' => $id['contacts'],
            'kind' => 'message',
            'status' => 'queued',
        ]);

        $inserer('linkedin_profiles_cache', [
            'profile_url' => 'https://linkedin.invalid/in/zz-cache-' . $marque,
            'snapshot' => '{}',
        ]);

        $inserer('linkedin_sequences', [
            'name' => 'ZZ Séquence ' . $marque,
            'steps' => '[]',
        ]);

        $inserer('llm_usage', [
            'use_case_slug' => 'zz-' . $marque,
            'provider' => 'zz',
            'model' => 'zz',
        ]);

        $inserer('llm_use_cases', [
            'slug' => 'zz-' . $marque,
            'primary_provider' => 'zz',
            'model' => 'zz',
        ]);

        $inserer('notifications', [
            'user_id' => $user,
            'type' => 'zz',
            'title' => 'ZZ',
        ]);

        $inserer('envoi_drapeaux', []);
        $inserer('envoi_journal_commandes', [
            'commande' => 'zz',
            'auteur' => 'zz',
        ]);
        $inserer('envoi_controles_dns', [
            'domaine' => 'zz-' . $marque . '.example.test',
            'controle_le' => '2026-11-11 06:00:00+00',
            'pret' => false,
        ]);
        $inserer('envoi_domaines_parametres_dns', [
            'domaine' => 'zz-' . $marque . '.example.test',
            'role' => 'spf',
        ]);
        $inserer('envoi_temoins', [
            'empreinte' => hash('sha256', 'zz-' . $marque),
            'libelle' => 'zz',
        ]);
        $inserer('envoi_serveurs', [
            'source' => 'zz-' . substr($marque, 0, 8),
            'url_base' => 'https://zz.test.invalid',
        ]);

        $inserer('envoi_chauffe_jours', [
            'boite' => 'zz-etancheite@example.invalid',
            'jour' => '2026-01-01',
            'fournisseur' => 'autre',
        ]);
        $inserer('envoi_pauses', [
            'portee' => 'global',
            'motif' => 'zz',
        ]);
        $inserer('envoi_feu_vert_preuves', [
            'code' => 'zz',
            'preuve' => 'zz',
            'auteur' => 'zz',
        ]);
        $inserer('envoi_temoins_journees', [
            'jour' => '2026-01-01',
            'fournisseur' => 'gmail',
            'reception' => 'absent',
            'auth_alignee' => false,
            'bouton_vu' => false,
            'post_effectif' => false,
            'auteur' => 'zz',
        ]);
        $inserer('envoi_regles_alerte', [
            'condition' => 'zz',
            'nom' => 'zz',
            'canaux' => 'console',
            'actif' => true,
            'auteur' => 'zz',
        ]);
        $inserer('envoi_alertes_reglees', [
            'alerte_id' => 'zz',
            'auteur' => 'zz',
        ]);
        $inserer('envoi_identite_versions', [
            'raison_sociale' => 'zz',
            'forme' => 'zz',
            'adresse_postale' => 'zz',
            'signature' => 'zz',
            'bloc_information' => 'zz',
            'auteur' => 'zz',
        ]);
        $inserer('envoi_reglages', [
            'cle' => 'zz',
            'valeur' => 'zz',
            'auteur' => 'zz',
        ]);
        $inserer('envoi_oppositions_imports', [
            'auteur' => 'zz',
            'empreinte_fichier' => str_repeat('a', 64),
            'jeton_simulation' => (string) Str::uuid(),
        ]);
        $inserer('envoi_oppositions_registre', [
            'portee' => 'domaine',
            'empreinte' => str_repeat('b', 64),
            'valeur' => 'zz.example.invalid',
            'motif' => 'zz',
            'source' => 'manuel',
            'auteur' => 'zz',
        ]);
        $inserer('envoi_oppositions_linkedin', [
            'id' => (string) Str::uuid(),
            'empreinte' => str_repeat('c', 64),
            'valeur_chiffree' => 'zz-chiffre-fictif',
            'source' => 'manuel',
            'motif' => 'zz-motif',
            'auteur' => 'zz',
        ]);
        $inserer('liste_trois_ans', [
            'contact_id' => $id['contacts'],
            'prepare_le' => now(),
        ]);
        $inserer('relations_linkedin', [
            'utilisateur_id' => $user,
            'profil_empreinte' => 'zz-' . $marque,
            'etat' => 'a_rattacher',
            'lot' => (string) Str::uuid(),
        ]);
        $idProspectPl = (string) Str::uuid();
        $inserer('pl_prospects', [
            'id' => $idProspectPl,
            'expediteur_user_id' => $user,
            'linkedin_slug' => 'exemple-prenom-nom-0a1b2c',
            'source' => 'recherche',
            'source_le' => '2026-12-09',
        ]);
        $inserer('pl_journal', [
            'prospect_id' => $idProspectPl,
            'evenement' => 'ajout',
            'origine' => 'systeme',
            'auteur' => 'zz',
            'cle_idempotence' => 'zz-cle-journal-' . $marque,
        ]);
        $idSiteCollecte = (string) Str::uuid();
        $inserer('collecte_sites', [
            'id' => $idSiteCollecte,
            'domaine' => 'zz-' . $marque . '.exemple.test',
        ]);
        $inserer('collecte_travaux', [
            'id' => (string) Str::uuid(),
            'systeme' => 'sites_entreprises',
            'site_id' => $idSiteCollecte,
            'domaine' => 'zz-' . $marque . '.exemple.test',
        ]);
        $inserer('collecte_recettes', [
            'id' => (string) Str::uuid(),
            'site_id' => $idSiteCollecte,
            'version' => 1,
            'definition' => '{}',
            'empreinte' => str_repeat('d', 64),
            'moteur' => 'http',
            'origine' => 'developpeur',
            'auteur' => 'zz',
        ]);
        $inserer('collecte_sites_journal', [
            'site_id' => $idSiteCollecte,
            'champ' => 'delai_ms',
            'avant' => '3000',
            'apres' => '4000',
            'par' => $user,
        ]);
        $inserer('entreprises_ne_pas_demarcher', [
            'siren' => '123456782',
            'empreinte' => hash('sha256', 'semeur'),
            'origine' => 'site',
        ]);
        $inserer('espace_apporteur_journal', ['geste' => 'recherche', 'requete_id' => (string) Str::uuid(), 'statut' => 200, 'duree_ms' => 1]);
        $inserer('segments_prospects', ['id' => (string) Str::uuid(), 'nom' => 'zz-' . $marque, 'canal' => 'sms']);
        $idPassageCollecte = (string) Str::uuid();
        $inserer('candidats_rapprochements', [
            'candidat_reference_id' => $id['candidates'],
            'candidat_doublon_id' => $insererAvecId('candidates', ['last_name' => 'ZZ Doublon ' . $marque, 'relation_type' => 'candidat_autre']),
            'empreinte_email' => hash('sha256', 'zz-' . $marque),
        ]);
        $idApporteur = (string) Str::uuid();
        $inserer('reseau_apporteurs', [
            'id' => $idApporteur,
            'reference_externe' => 'zz-ref-' . $marque,
            'type' => 'societe',
        ]);
        $inserer('reseau_apporteur_historique', [
            'event_id' => 'zz-presentation-' . $marque . ':declaree',
            'apporteur_ref' => 'site:apporteur:' . (string) Str::uuid(),
            'siren' => '123456782',
            'etat' => 'declaree',
            'survenu_le' => '2026-12-20T10:00:00Z',
        ]);
        $inserer('reseau_apporteurs_indicateurs', ['apporteur_id' => $idApporteur, 'cooptations' => 0, 'emis_le' => now()]);
        $inserer('reseau_effacements', ['empreinte' => hash('sha256', 'zz-' . $marque)]);
        $inserer('reseau_campagnes_validations', [
            'nom' => 'zz-' . $marque, 'texte' => 'zz', 'criteres' => '{}', 'destinataires' => 1, 'valide_par' => (string) Str::uuid(),
        ]);
        $idEnrichissement = $insererAvecId('reseau_enrichissements', [
            'event_id' => (string) Str::uuid(),
            'subject_ref' => 'site:transmission:' . (string) Str::uuid(),
            'apporteur_ref' => 'site:apporteur:' . (string) Str::uuid(),
            'type' => 'entreprise',
            'charge' => '{}',
            'action_proposee' => 'creer',
        ]);
        $inserer('reseau_enrichissements_journal', [
            'lot_id' => (string) Str::uuid(),
            'enrichissement_id' => $idEnrichissement,
            'entite' => 'entreprise',
            'entite_id' => 1,
            'geste' => 'fiche_creee',
        ]);
        $inserer('collecte_passages', [
            'id' => $idPassageCollecte,
            'systeme' => 'sites',
            'mode' => 'essai',
            'declencheur' => 'commande',
        ]);
        $idCommercialCollecte = (string) Str::uuid();
        $inserer('commerciaux_collectes', [
            'id' => $idCommercialCollecte,
            'site_id' => $idSiteCollecte,
            'url' => 'https://zz-' . $marque . '.exemple.test/agent',
            'moteur' => 'http',
        ]);
        $inserer('commerciaux_collectes_oppositions', [
            'nature' => 'url',
            'empreinte' => hash('sha256', 'zz-' . $marque),
        ]);
        $inserer('commerciaux_collectes_historique', [
            'commercial_id' => $idCommercialCollecte,
            'champ' => 'nom',
            'valeur' => 'zz-' . $marque,
        ]);
        $inserer('commerciaux_collectes_classement', [
            'commercial_id' => $idCommercialCollecte,
            'auto_secteur' => 'non_classe',
        ]);
        $inserer('commerciaux_collectes_vues', [
            'commercial_id' => $idCommercialCollecte,
            'site_id' => $idSiteCollecte,
        ]);
        $inserer('commerciaux_collectes_sources', [
            'id' => (string) Str::uuid(),
            'commercial_id' => $idCommercialCollecte,
            'site_id' => $idSiteCollecte,
            'url' => 'https://zz-' . $marque . '.exemple.test/agent',
            'passage_id' => $idPassageCollecte,
        ]);
        $inserer('commerciaux_collectes_propositions', [
            'type' => 'conflit',
            'commercial_id' => $idCommercialCollecte,
            'champ' => 'nom',
            'valeur_id' => $insererAvecId('commerciaux_collectes_valeurs', ['commercial_id' => $idCommercialCollecte, 'champ' => 'nom', 'valeur' => 'zz-' . $marque, 'origine' => 'manuelle']),
        ]);
        $inserer('commerciaux_collectes_oppositions_canaux', [
            'commercial_id' => $idCommercialCollecte,
            'canal' => 'sms',
            'source' => 'zz',
        ]);
        $inserer('commerciaux_collectes_bases', [
            'commercial_id' => $idCommercialCollecte,
            'canal' => 'email',
            'base_legale' => 'interet_legitime_b2b',
        ]);
        $inserer('pl_plafonds', [
            'expediteur_user_id' => $user,
            'auteur' => 'zz',
        ]);
        $inserer('pl_arret', [
            'geste' => 'arret',
            'motif' => 'zz-arret-de-test',
            'auteur' => 'zz',
            'declencheur' => 'humain',
        ]);
        $inserer('envoi_reputation_constats', [
            'source' => 'google_postmaster',
            'ressource_type' => 'domaine',
            'ressource' => 'zz.example.test',
            'jour' => '2026-01-01',
            'reputation' => 'bonne',
            'saisie' => 'manuelle',
            'preuve' => 'zz-preuve-zz',
            'auteur' => 'zz',
            'cle_rejeu' => 'zz-cle-rejeu-' . $marque,
            'empreinte' => hash('sha256', 'zz-rep-' . $marque),
        ]);
        $inserer('envoi_temoins_acces', [
            'empreinte_temoin' => str_repeat('a', 64),
            'fournisseur' => 'gmail',
            'hote' => 'imap.gmail.com',
            'identifiant_chiffre' => 'zz',
        ]);
        $inserer('envoi_tentatives', [
            'fournisseur' => 'gmail',
            'issue' => 'acceptee',
            'cle_idempotence' => 'zz-seme',
        ]);
        // Envoi S1-A : agrégat quotidien, butée par espace et geste de séquence (la séquence est semée plus haut).
        $inserer('envoi_tentatives_jours', [
            'jour' => '2024-01-02',
            'fournisseur' => 'gmail',
            'issue' => 'acceptee',
            'nombre' => 1,
        ]);
        $inserer('envoi_compteur_espace', [
            'jour' => '2024-01-02',
            'n' => 1,
        ]);
        $inserer('envoi_sequences_gestes', [
            'sequence_id' => $sequence,
            'geste' => 'pause',
            'auteur' => 'zz-etancheite',
        ]);
        // Envoi S1-B : un essai, une décision de feu vert et une injection locale (aucune adresse).
        $inserer('envoi_essais_blanc', [
            'auteur' => 'zz-etancheite',
            'debut' => '2024-01-02 10:00:00+00',
            'fin' => '2024-01-02 10:01:00+00',
            'reussi' => true,
        ]);
        $inserer('envoi_feu_vert_decisions', [
            'decision' => 'retire',
            'auteur' => 'zz-etancheite',
            'motif' => 'zz',
            'empreinte_liste' => str_repeat('c', 64),
        ]);
        $inserer('envoi_injections_locales', [
            'cle_idempotence' => 'zz-seme-locale',
            'adaptateur' => 'faux',
        ]);
        $inserer('envoi_retraits_demandes', [
            'empreinte_adresse' => str_repeat('d', 64),
        ]);
        $inserer('envoi_kumo_injections', [
            'cle_idempotence' => 'zz-seme-kumo',
            'id_injection' => (string) Str::uuid(),
            'etat' => 'a_injecter',
            'instant' => 1,
            'jeton' => str_repeat('e', 32),
        ]);
        $inserer('envoi_kumo_etat', []);
        $inserer('envoi_kumo_5xx', ['instant' => 1]);
        $inserer('envoi_seuils', [
            'nom' => 'zz',
            'valeur' => 1,
            'auteur' => 'zz',
        ]);
        $boiteId = (string) Str::uuid();
        $inserer('envoi_boites', [
            'id' => $boiteId,
            'adresse' => 'zz-' . $marque . '@test.invalid',
            'hote' => 'smtp.exemple.test',
            'port' => 587,
            'chiffrement' => 'starttls',
            'identifiants_chiffres' => 'zz-chiffre',
        ]);
        $inserer('envoi_boites_acces_imap', [
            'boite_id' => $boiteId,
            'hote' => 'imap.gmail.com',
            'port' => 993,
            'dossier' => 'INBOX',
            'identifiant_chiffre' => 'zz',
            'actif' => true,
        ]);
        $inserer('envoi_cles_personnes', [
            'empreinte_personne' => hash('sha256', 'zz-' . $marque),
            'cle_enveloppee' => 'zz-enveloppee',
        ]);
        $departId = (string) Str::uuid();
        $contenuId = (string) Str::uuid();
        $inserer('envoi_departs', [
            'id' => $departId, 'user_id' => $user, 'cle_depart' => 'zz-' . $marque,
            'empreinte_destinataire' => hash('sha256', 'zz-dest-' . $marque), 'empreinte_message' => hash('sha256', 'zz-msg-' . $marque),
        ]);
        $inserer('envoi_contenus_envoyes', ['id' => $contenuId, 'depart_id' => $departId, 'objet_chiffre' => 'zz', 'texte_chiffre' => 'zz']);
        $inserer('envoi_registre_envois', [
            'id' => (string) Str::uuid(), 'depart_id' => $departId, 'contenu_id' => $contenuId,
            'empreinte_destinataire' => hash('sha256', 'zz-dest-' . $marque), 'origine' => 'individuel',
        ]);
        $inserer('envoi_lectures_contenu', ['contenu_id' => $contenuId, 'user_id' => $user, 'portee' => 'objet', 'motif' => 'zz']);
        $suiviId = (string) Str::uuid();
        $inserer('suivi_boites', ['id' => $suiviId, 'user_id' => $user, 'fournisseur' => 'gmail', 'hote' => 'imap.gmail.com', 'adresse' => 'zz-' . $marque . '@test.invalid', 'lire_depuis' => '2026-01-01 00:00:00+00']);
        $inserer('suivi_boites_acces', ['user_id' => $user, 'boite_id' => $suiviId, 'secret_chiffre' => 'zz-chiffre']);
        $inserer('suivi_curseurs', ['user_id' => $user, 'boite_id' => $suiviId, 'dossier' => 'Sent', 'uid_validity' => 1]);
        $inserer('envoi_boites_codes_ajout', [
            'user_id' => $user,
            'empreinte' => 'zz',
            'demande_empreinte' => 'zz',
            'expire_le' => '2099-01-01 00:00:00+00',
        ]);
        $inserer('envoi_serveurs_acces', [
            'source' => 'zz',
            'geste' => 'pose',
            'acces_chiffre' => 'zz',
            'cle_empreinte' => 'zz',
            'demande_par' => $user,
            'code_empreinte' => 'zz',
            'expire_le' => '2099-01-01 00:00:00+00',
        ]);
        $poolId = (string) Str::uuid();
        $poolIpId = (string) Str::uuid();
        $inserer('envoi_ips', ['id' => $poolIpId, 'ref' => '192.0.2.2', 'flux' => 'prospection', 'auteur' => 'zz']);
        $inserer('envoi_pools', ['id' => $poolId, 'nom' => 'zz-pool', 'flux' => 'prospection', 'auteur' => 'zz']);
        // Triplet cohérent (triggers ENV-POOL-A) : domaine et IP du flux du pool, boîte @domaine, tous trois membres.
        $poolDomaine = 'zz-pool.example.invalid';
        $poolBoiteId = (string) Str::uuid();
        $inserer('envoi_domaines', ['nom' => $poolDomaine, 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
        $inserer('envoi_boites', [
            'id' => $poolBoiteId, 'adresse' => 'zz-' . $marque . '@' . $poolDomaine, 'hote' => 'smtp.exemple.test', 'port' => 587,
            'chiffrement' => 'starttls', 'identifiants_chiffres' => 'zz-chiffre',
        ]);
        $inserer('envoi_pool_membres', ['id' => (string) Str::uuid(), 'pool_id' => $poolId, 'type' => 'ip', 'ip_id' => $poolIpId, 'auteur' => 'zz']);
        $inserer('envoi_pool_membres', ['id' => (string) Str::uuid(), 'pool_id' => $poolId, 'type' => 'domaine', 'domaine_nom' => $poolDomaine, 'auteur' => 'zz']);
        $inserer('envoi_pool_membres', ['id' => (string) Str::uuid(), 'pool_id' => $poolId, 'type' => 'boite', 'boite_id' => $poolBoiteId, 'auteur' => 'zz']);
        $inserer('envoi_affectations', [
            'id' => (string) Str::uuid(), 'inscription_id' => $inscription, 'pool_id' => $poolId, 'ip_id' => $poolIpId,
            'domaine_nom' => $poolDomaine, 'boite_id' => $poolBoiteId, 'auteur' => 'zz',
        ]);
        $idInjection = (string) Str::uuid();
        $inserer('envoi_injections_smtp', [
            'boite_id' => $boiteId,
            'id_injection' => $idInjection,
            'cle_idempotence' => 'zz-' . $marque,
        ]);

        $inserer('envoi_evenements_serveur', [
            'source' => 'semeur', 'epoque' => str_repeat('a', 16), 'sequence' => 1, 'event_id' => 'semeur:1', 'type' => 'livre', 'id_injection' => '',
        ]);
        $inserer('envoi_dkim_publiques', [
            'domaine' => 'zz-dkim.example.invalid', 'role' => 'principal', 'selecteur' => 'zz', 'commande_id' => (string) Str::uuid(), 'demande_par' => (string) Str::uuid(),
        ]);
        $id['envoi_evenements'] = $insererAvecId('envoi_evenements', [
            'boite' => 'zz-' . $marque,
            'uid_validity' => 1,
            'uid' => 1,
            'empreinte_message' => hash('sha256', 'zz-msg-' . $marque),
            'classe' => 'reponse_humaine',
            'statut' => 'a_rattacher',
            'empreinte_expediteur' => hash('sha256', 'zz-exp-' . $marque),
            'recu_le' => now()->toDateTimeString(),
        ]);
        $inserer('envoi_curseurs_imap', [
            'boite' => 'zz-' . $marque,
            'uid_validity' => 1,
        ]);
        $inserer('envoi_rattachements', [
            'evenement_id' => $id['envoi_evenements'],
            'id_injection' => $idInjection,
            'empreinte_destinataire' => hash('sha256', 'zz-dest-' . $marque),
            'decide_par' => 'zz-revue',
        ]);
        $id['envoi_reponses'] = $insererAvecId('envoi_reponses', [
            'evenement_id' => $id['envoi_evenements'],
            'objet_chiffre' => 'zz-chiffre',
            'extrait_chiffre' => 'zz-chiffre',
            'expediteur_chiffre' => 'zz-chiffre',
            'empreinte_expediteur' => hash('sha256', 'zz-exp-' . $marque),
            'recue_le' => now()->toDateTimeString(),
            'conserver_jusqu_au' => '2031-01-01',
        ]);
        $inserer('envoi_validations', ['evenement_id' => $id['envoi_evenements'], 'filtre' => 'zz']);
        $inserer('envoi_reponses_classements', [
            'reponse_id' => $id['envoi_reponses'],
            'classement' => 'a_rattacher',
            'confiance' => 0,
            'auteur' => 'classificateur',
        ]);
        $inserer('envoi_echecs_releve', [
            'boite' => 'zz-' . $marque,
            'empreinte_message' => hash('sha256', 'zz-msg-' . $marque),
            'motif' => 'RuntimeException',
        ]);
        $inserer('envoi_messages_envoyes', [
            'message_id_empreinte' => hash('sha256', 'zz-mid-' . $marque),
            'id_injection' => $idInjection,
            'empreinte_destinataire' => hash('sha256', 'zz-dest-' . $marque),
        ]);

        $inserer('proxy_providers_config', [
            'slug' => 'zz-' . $marque,
            'type' => 'datacenter',
        ]);

        $inserer('proxy_usage_log', [
            'provider_slug' => 'zz-' . $marque,
            'endpoint' => 'https://zz.test.invalid',
            'target_host' => 'zz.test.invalid',
        ]);

        $inserer('rgpd_requests', [
            'type' => 'access',
            'subject_email' => 'zz-rgpd-' . $marque . '@test.invalid',
        ]);

        $inserer('rotations', [
            'dimension' => 'proxy',
            'slug' => 'zz-' . $marque,
        ]);

        $inserer('saved_views', [
            'user_id' => $user,
            'entity' => 'companies',
            'name' => 'ZZ Vue ' . $marque,
        ]);

        $inserer('scraper_runs', [
            'source' => 'zz',
            'status' => 'pending',
            'company_id' => $id['companies'],
        ]);

        $inserer('scraping_campaigns', [
            'created_by' => $user,
            'name' => 'ZZ Collecte ' . $marque,
        ]);

        $inserer('insee_mises_a_jour', [
            'depuis' => '2026-07-06',
        ]);

        $inserer('insee_imports_familles', [
            'famille' => '7',
            'lot' => 'zz-etancheite',
        ]);

        $inserer('strategic_keywords', [
            'keyword' => 'zz-' . $marque,
        ]);

        $inserer('unsubscribes', [
            'email' => 'zz-desabo-' . $marque . '@test.invalid',
            'source' => 'zz',
        ]);

        $inserer('web_vital_samples', [
            'metric' => 'LCP',
            'value' => 1234.5,
            'user_id' => $user,
        ]);

        return $id;
    }

    /**
     * Retire TOUT ce que `semer()` et `assurerReferentiels()` ont écrit.
     *
     * ⚠️ À appeler dans un `finally`. Les lignes sont committées : un seul
     * chemin qui l'oublie les laisse en place pour le reste de l'exécution, et
     * comme Pest tire un ordre au hasard, ce n'est jamais le même fichier qui
     * tombe — le symptôme ressemble à de la fragilité alors que la cause est ici.
     *
     * @param  list<string>  $workspaceIds
     * @param  array{user_id: string, department_code: string, region_code: string, country_code: string}  $referentiels
     */
    public static function nettoyer(Connection $owner, array $workspaceIds, array $referentiels): void
    {
        $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', '']);

        foreach (array_reverse(self::ORDRE) as $table) {
            if (in_array($table, [...self::APPEND_SEUL, ...self::APPEND_SEUL_AVEC_FK], true)) {
                $owner->transaction(function () use ($owner, $table, $workspaceIds): void {
                    $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
                    $owner->table($table)->whereIn('workspace_id', $workspaceIds)->delete();
                    $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
                });

                continue;
            }
            $owner->table($table)->whereIn('workspace_id', $workspaceIds)->delete();
        }

        $owner->table('workspaces')->whereIn('id', $workspaceIds)->delete();
        $owner->table('coverage_zones')->where('department', $referentiels['department_code'])->delete();
        $owner->table('departments')->where('code', $referentiels['department_code'])->delete();
        $owner->table('regions')->where('code', $referentiels['region_code'])->delete();
        $owner->table('countries')->where('code_iso2', $referentiels['country_code'])->delete();
        $owner->table('users')->where('id', $referentiels['user_id'])->delete();
    }
}
