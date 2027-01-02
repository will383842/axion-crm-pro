<?php

/**
 * NR-17 — R10, les migrations (jouées automatiquement en production à chaque fusion).
 *
 * 1. Toute migration NOUVELLE (nom daté après le 2026-11-01, date de R0) doit faire
 *    l’aller, le retour, puis l’aller sur la base jetable de test, sans erreur
 *    (le DDL de PostgreSQL est transactionnel : le test se déroule dans la
 *    transaction de `RefreshDatabase`, rien ne reste). Règle du plan 20 § 11.1 :
 *    « ajouter d’abord, retirer plus tard ».
 * 2. Les migrations ANCIENNES dont le retour est VIDE ou REFUSE sont listées et
 *    figées : la liste ne peut que BAISSER (`instantanes/nr17-migrations-sans-retour.json`).
 *    Une nouvelle migration au retour vide ou refusé fait donc rougir.
 *
 * Témoin : l’instrument « aller-retour-aller » est aussi exercé sur la dernière
 * migration ancienne dont le retour est réel, pour prouver qu’il sait voir un défaut.
 *
 * Aucune donnée de personne n’est touchée : base jetable, transaction annulée.
 */

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\NonRegression\Instantane;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const NR17_DERNIERE_ANCIENNE = '2026_11_01_999999';

/**
 * Filet modifié : pourquoi — envoi P0 L0 (PR #433).
 * Migrations NOUVELLES dont le down() est INERTE PAR CONCEPTION : elles posent une
 * protection « ajout seul » (triggers, REVOKE) sur le journal d’envoi et ne créent que
 * des ajouts (colonne, index, table de compteur). Un vrai retour devrait retirer la
 * protection ou effacer des lignes du journal, ce que REGLES-SOCLE S8 interdit.
 * La liste est EXPLICITE et FERMÉE : toute autre migration nouvelle garde l’exigence
 * d’un retour réel + aller-retour-aller. Pour ces fichiers on exige en plus que
 * down() soit vraiment vide (aucun DROP/DELETE/TRUNCATE ne s’y glisse) et que up()
 * soit rejouable deux fois (idempotent) à la place de l’aller-retour-aller.
 */
const NR17_RETOUR_INERTE_VOULU = [
    // Filet modifié : pourquoi — relations LinkedIn : table d'attente en ajout seul (DELETE/TRUNCATE refusés) ; la retirer effacerait les profils gardés
    // pour que les personnes retirées ne reviennent pas ; down() inerte, up() rejouable.
    '2026_12_30_000910_relations_linkedin.php',
    // Filet modifié : pourquoi — apporteurs par étape : colonnes ajoutées à `reseau_apporteurs` (étape, nom, empreintes d'adresse, références remplacées) ;
    // down() inerte par conception (retirer les empreintes rouvrirait un envoi à des personnes bloquées) ; up() rejouable.
    '2026_12_28_000901_reseau_apporteurs_etapes.php',
    // Filet modifié : pourquoi — connexion : `users.remember_token` vidé une fois pour les comptes ayant `sessions_valides_depuis`, aucune ligne supprimée ;
    // down() inerte par conception (un jeton vidé ne se retrouve pas) ; up() rejouable.
    '2026_12_28_000900_users_jetons_se_souvenir_vides.php',
    // Filet modifié : pourquoi — hôtes de réception : CHECK de `envoi_boites_acces_imap.hote` remplacé par la liste élargie ; down() inerte par
    // conception (des lignes en ajout seul peuvent porter un nouvel hôte : revenir à l'ancienne liste échouerait) ; up() rejouable.
    '2026_12_27_000892_envoi_boites_hotes_reception.php',
    // Filet modifié : pourquoi — Réseau R1-A : index unique partiel (espace, séquence, apporteur), colonnes nullables `reseau_validation_id` et `objet`,
    // clé étrangère composite, ajout seul ; down() inerte par conception (jamais de DROP ; retirer l'index rouvrirait une seconde lettre au même apporteur) ; up() rejouable.
    '2026_12_26_000890_reseau_sequence_apporteur_unique.php',
    // Filet modifié : pourquoi — EM-15 : tables suivi_boites, suivi_boites_acces, suivi_curseurs (boîtes reliées ; DELETE/TRUNCATE refusés, RLS) ;
    // down() inerte par conception (un DROP effacerait des accès posés et des curseurs) ; up() rejouable.
    '2026_12_22_000879_suivi_boites.php',
    // Filet modifié : pourquoi — nouvelle table envoi_dkim_publiques (EM-14) : clés DKIM publiques et leurs demandes, jamais effacées (déclencheurs, RLS) ;
    // down() inerte par conception (perdre une clé publique obligerait à la relire sur le serveur, un DROP est interdit) ; up() rejouable.
    '2026_12_22_000878_envoi_dkim_publiques.php',
    // Filet modifié : pourquoi — nouvelle table envoi_evenements_serveur (ENV-L1-EVT, M-E1) : événements du serveur d'envoi, ajout seul (triggers, RLS) ;
    // down() inerte par conception (le curseur et les rebonds reçus ne se suppriment pas, un DROP est interdit) ; up() rejouable (IF NOT EXISTS).
    '2026_12_22_000780_envoi_evenements_serveur.php',
    // Filet modifié : pourquoi — L8-05 : colonne `users.sessions_valides_depuis`, ajout seul ; down() inerte par conception (jamais de DROP COLUMN) ; up() rejouable.
    '2026_12_22_000720_users_sessions_valides_depuis.php',
    // Filet modifié : pourquoi — CRM v2 L8-02 : `audit_logs` en ajout seul (déclencheur DELETE/TRUNCATE/UPDATE sur la mère partitionnée) ; down() inerte par conception (retirer le déclencheur rouvrirait la falsification du journal, un DROP est interdit) ; up() rejouable.
    '2026_12_22_000710_audit_logs_ajout_seul.php',
    // Filet modifié : pourquoi — envoi M2 PR-6 : colonnes masque_par/masque_motif et table envoi_lectures_contenu (journal des déchiffrements), ajout seul (triggers, RLS) ; down() inerte par conception (un journal de lectures ne se supprime pas) ; up() rejouable.
    '2026_12_22_000600_envoi_registre_masquage.php',
    // Filet modifié : nouvelles tables envoi_departs, envoi_contenus_envoyes, envoi_registre_envois — envoi M1 PR-5 : registre et anti-doublon, ajout seul (DELETE/TRUNCATE refusés, RLS) ; down() inerte par conception (un registre d'envois ne se supprime pas) ; up() rejouable.
    '2026_12_22_000500_envoi_registre.php',
    // Filet modifié : pourquoi — nouvelle table envoi_domaines_parametres_dns, Envoi C4 (PR-10) : paramètres DNS en base, ajout seul (RLS FORCE, REVOKE DELETE/TRUNCATE) ;
    // down() inerte par conception (retirer la table effacerait les résultats de contrôle, un DROP est interdit) ; up() rejouable (IF NOT EXISTS).
    // Numéro 000200 : 000100 est pris par envoi_cles_personnes (déjà dans main).
    '2026_12_22_000200_envoi_domaines_parametres_dns.php',
    // Filet modifié : pourquoi — nouvelle table envoi_cles_personnes, envoi M0 PR-4 : clés de chiffrement par personne, ajout seul (déclencheur DELETE/TRUNCATE refusés, RLS) ; down() inerte par conception (perdre une clé rendrait des données illisibles) ; up() rejouable.
    '2026_12_22_000100_envoi_cles_personnes.php',
    // Filet modifié : pourquoi — ENV-PLAFOND (PR #904) : fonction `envoi_compteur_espace_reserver_v2` et trigger de garde de `plafond.dur_max`,
    // ajout seul ; down() inerte par conception (retirer le trigger rouvrirait l'écriture applicative du plafond dur, un DROP est interdit) ; up() rejouable.
    '2026_12_18_000100_envoi_plafond_dur_v2.php',
    // Filet modifié : pourquoi — CRM v2 lot 3 F10 : `note` ajouté à `activities_kind_check` (NOT VALID puis VALIDATE hors transaction), ajout seul ;
    // down() inerte par conception (reposer l'ancienne liste échouerait dès qu'une ligne `note` existe, ou obligerait à réécrire des lignes) ; up() rejouable.
    '2026_12_22_000400_activities_kind_note.php',
    '2026_12_22_000410_activities_kind_note_validate.php',
    // Filet modifié : pourquoi — nature `contact_pris` ajoutée à `activities_kind_check` (NOT VALID puis VALIDATE hors transaction), ajout
    // seul ; down() inerte par conception (des lignes peuvent porter la nature : reposer l'ancienne liste échouerait) ; up() rejouable.
    '2027_01_02_000960_activities_kind_contact_pris.php',
    '2027_01_02_000961_activities_kind_contact_pris_validate.php',
    '2026_11_10_000011_envoi_journal_commandes.php',
    '2026_11_10_000013_envoi_garde_drapeaux_compteurs.php',
    '2026_11_11_000100_envoi_serveurs.php',
    '2026_11_11_000104_envoi_journal_commande_id.php',
    // K12 : table d'historique des contrôles DNS (ajout seul) ; down() inerte (simple commentaire).
    '2026_11_11_000110_envoi_controles_dns.php',
    // Envoi K15 : relevés de santé et constats, ajout seul (trigger), down() inerte.
    '2026_11_13_000150_envoi_sante.php',
    // Filet modifié : pourquoi — envoi R17 : constats de réputation, ajout seul (trigger, REVOKE), down() inerte par conception (conservation indéfinie).
    '2026_12_02_000170_envoi_reputation_constats.php',
    // Filet modifié : pourquoi — envoi RR-0 : élargit deux listes fermées (canal `releve`, geste `annulation`), contraintes NOT VALID, ajout seul ; down() inerte par conception (un retour arrière reposerait l'ancienne liste et échouerait dès qu'une ligne `releve` ou `annulation` existe).
    '2026_12_11_000100_envoi_retours_reactions.php',
    // Filet modifié : pourquoi — V2-05m : table `referentiel_secteurs`, ajout seul (triggers anti-DELETE/TRUNCATE, REVOKE) ; down() inerte par conception (le référentiel est conservé, jamais de suppression, REGLES-SOCLE S8).
    '2026_12_16_000100_referentiel_secteurs.php',
    // Filet modifié : pourquoi — G3-0 : double authentification par courriel, ajout seul ; down() inerte (un retour arrière désactiverait la double authentification par courriel et effacerait des données de sécurité).
    '2026_12_08_000200_double_auth_courriel.php',
    '2026_11_10_000060_envoi_evenements.php',
    '2026_11_10_000061_envoi_curseurs_imap.php',
    '2026_11_10_000062_envoi_rattachements.php',
    // Filet modifié : pourquoi — envoi R12 : texte chiffré des réponses et classements, ajout seul (trigger, REVOKE), down() inerte par conception (S8).
    '2026_12_02_000120_envoi_reponses.php',
    '2026_12_02_000121_envoi_reponses_classements.php',
    // Filet modifié : pourquoi — envoi R12 : canal d'opposition `reponse` (CHECK élargi NOT VALID, aucune donnée touchée) ; la retirer fausserait le registre ; down() inerte, up() rejouable.
    '2026_12_02_000122_envoi_oppositions_canal_reponse.php',
    // Filet modifié : pourquoi — envoi D1-L1 : accès IMAP chiffrés des boîtes, AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE, droits SELECT+INSERT) ; les retirer effacerait les accès posés ; down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_12_05_000400_envoi_boites_acces_imap.php',
    // Filet modifié : pourquoi — VERDICTS : colonne motif nullable + CHECK NOT VALID ; la retirer effacerait le pourquoi des verdicts ; down() inerte, up() rejouable.
    '2026_12_05_000500_envoi_verdicts_adresse_motif.php',
    // Filet modifié : pourquoi — VERDICTS : REVOKE UPDATE/DELETE du rôle applicatif sur les verdicts (ajout seul) ; rendre ces droits rouvrirait la réécriture des verdicts ; down() inerte, up() rejouable.
    '2026_12_05_000510_envoi_verdicts_adresse_revoke_ud.php',
    '2026_11_10_000063_envoi_echecs_releve.php',
    '2026_11_10_000064_envoi_messages_envoyes.php',
    // Envoi K13 : contrôles de listes noires, ajout seul (trigger), down() inerte.
    '2026_11_11_000120_envoi_controles_listes.php',
    // Filet modifié : pourquoi — K8 : colonne `ressource_type` ajoutée (ajout seul) ; la retirer effacerait la distinction ip/domaine
    // des compteurs. Le down() de 000070 (table recréée à vide) rend en outre un retour réel non rejouable dans ce test.
    '2026_11_13_000145_envoi_chauffe_ressource_type.php',
    // Filet modifié : pourquoi — K8 durcissement : le garde fige aussi ressource_type + CHECK type/clé ; down() inerte (relâcher le garde réouvrirait la falsification).
    '2026_11_14_000150_envoi_chauffe_garde_ressource_type.php',
    // Envoi K18 : versions de configuration (empreinte + statut), ajout seul (trigger), down() inerte.
    '2026_11_30_000100_envoi_config_versions.php',
    // Envoi K1 (suite K2) : trois colonnes NULLABLES ajoutées à envoi_serveurs (époque de la passerelle, blocage du tirage) ;
    // les retirer effacerait la mémoire de désynchronisation : down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_11_30_000310_envoi_serveurs_epoque.php',
    // Envoi P0 L5 (suivi) : état de relance des effets d'opposition, en base (ajout seul) ; down() inerte (corps vide).
    '2026_11_30_000200_envoi_relances_effets.php',
    // Filet modifié : pourquoi — envoi L8-F04 : preuves du feu vert, ajout seul (trigger UPDATE/DELETE/TRUNCATE) ; down() inerte, up() rejouable.
    '2026_12_01_000020_envoi_feu_vert_preuves.php',
    // Envoi L8-F03 : colonne NULLABLE `fournisseur` ajoutée à envoi_temoins (ajout seul) ; la retirer effacerait le fournisseur des témoins ; down() inerte.
    '2026_12_01_000010_envoi_temoins_fournisseur.php',
    // Envoi L8-F15 : journées témoins, AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE, droits SELECT+INSERT) ; la retirer effacerait l'historique des 3 jours ; down() inerte, up() rejouable.
    '2026_12_01_000030_envoi_temoins_journees.php',
    // Envoi L8-F07a : table des reculs de chauffe, AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE, droits SELECT+INSERT) ; la retirer effacerait l'historique des reculs ; down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_12_01_000040_envoi_chauffe_reculs.php',
    // Envoi R14 : règles d'alerte et alertes réglées, AJOUT SEUL (déclencheur, droits SELECT+INSERT) ; les retirer effacerait l'historique ; down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_12_02_000140_envoi_regles_alerte.php',
    '2026_12_02_000141_envoi_alertes_reglees.php',
    '2026_12_02_000142_envoi_identite_versions.php',
    '2026_12_02_000143_envoi_reglages.php',
    // Envoi R15 : rappels DMARC (ajout seul : déclencheur, REVOKE) et CHECK de statut des versions élargi à « prete » (aucune ligne touchée) ; down() inerte, up() rejouable.
    '2026_12_02_000150_envoi_domaines_rappels_dmarc.php',
    // Filet modifié : pourquoi — Envoi L8-F14a : colonne `statut` (défaut `acceptee`, sans UPDATE), index unique des conclusions et fonction
    // de libération (ajouts seuls) ; les retirer effacerait l'état des réservations d'injection ; down() inerte, up() rejouable.
    '2026_12_02_000180_envoi_injection_reservation_statut.php',
    // Envoi R06 : tentatives d'envoi par fournisseur, AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE, droits SELECT+INSERT) ; la retirer effacerait la source du frein « reports » ; down() inerte, up() rejouable.
    '2026_12_02_000060_envoi_tentatives.php',
    // Envoi R08 : modèle de données campagne (campagnes, journal, codes), AJOUT SEUL ou colonnes figées par déclencheur ; les retirer effacerait l'historique ; down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_12_02_000080_envoi_campagnes.php',
    '2026_12_02_000081_envoi_campagnes_journal.php',
    '2026_12_02_000083_envoi_campagne_codes.php',
    // Envoi R08b : modèles de message versionnés, AJOUT SEUL (versions) et archivage par `archive_le` (jamais de suppression) ; down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_12_02_000082_envoi_modeles.php',
    // Filet modifié : pourquoi — envoi D1 : fonction IMMUTABLE + index d'expression sur l'empreinte des contacts (ajout seul, IF NOT EXISTS) ; down() inerte (retirer l'index ne se fait pas dans ce plan), up() rejouable.
    '2026_12_02_000200_contacts_index_empreinte_email.php',
    // Envoi R13 : registre d'opposition manuel, AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE, droits SELECT+INSERT) ; le retirer effacerait des oppositions ; down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_12_02_000130_envoi_oppositions_registre.php',
    // Filet modifié : pourquoi — envoi R07 : colonne `envoi_domaines.flux` (ADD COLUMN IF NOT EXISTS, NULL) + CHECK NOT VALID ; la retirer effacerait l'étiquetage des domaines ; down() inerte, up() rejouable.
    '2026_12_02_000070_envoi_domaines_flux.php',
    // Envoi R09 : colonne `envoi_prevu_le` (ADD COLUMN IF NOT EXISTS, NULL) ; la retirer effacerait les dates prévues ; down() inerte.
    '2026_12_02_000090_envoi_campagnes_date.php',
    // Envoi R16 : accès IMAP des témoins (hôte en liste fermée par CHECK, identifiant chiffré), AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE) ; la retirer effacerait les accès posés ; down() inerte, up() rejouable.
    '2026_12_02_000160_envoi_temoins_acces.php',
    // Envoi R16 : index UNIQUE PARTIEL (auteur releve_auto) sur les journées témoins, ajout d'index seul ; down() inerte, up() rejouable.
    '2026_12_02_000161_envoi_temoins_journees_releve_auto.php',
    // Filet modifié : pourquoi — envoi S1-A : butée de plafond par espace (table + fonction, protégées par les droits), `envoi_injection_liberer` remplacée ; les retirer rouvrirait le dépassement du plafond ; down() inerte, up() rejouable.
    '2026_12_03_000010_envoi_compteur_espace.php',
    // Filet modifié : pourquoi — envoi S1-A : conservation des tentatives (agrégat quotidien en ajout seul, fonction d'archivage, déclencheur d'ajout seul remplacé) ; les retirer effacerait l'historique agrégé ou rouvrirait le DELETE ; down() inerte, up() rejouable.
    '2026_12_03_000060_envoi_tentatives_retention.php',
    // Filet modifié : pourquoi — envoi S1-A : gestes de pause et de reprise des séquences, AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE, droits SELECT+INSERT) ; les retirer effacerait l'historique ; down() inerte, up() rejouable.
    '2026_12_03_000070_envoi_sequences_gestes.php',
    // Filet modifié : pourquoi — envoi S1-B : essais à blanc, AJOUT SEUL (déclencheur UPDATE/DELETE/TRUNCATE, droits SELECT+INSERT) ; les retirer effacerait l'historique ; down() inerte, up() rejouable.
    '2026_12_03_000030_envoi_essais_blanc.php',
    // Filet modifié : pourquoi — envoi S1-B : colonne `adaptateur`, déclencheur de garde sur `envoi_domaines` et fonctions journalisée/lecture ; les retirer rouvrirait le changement direct d'adaptateur (le serveur réel) ; down() inerte, up() rejouable.
    '2026_12_03_000040_envoi_domaines_adaptateur.php',
    // Filet modifié : pourquoi — envoi S1-B : décisions de feu vert, AJOUT SEUL ; les retirer effacerait la trace de qui a accordé l'envoi ; down() inerte, up() rejouable.
    '2026_12_03_000050_envoi_feu_vert_decisions.php',
    // Filet modifié : pourquoi — envoi S1-B : injections locales (AJOUT SEUL) et déclencheur `envoi_verifie_id_injection` élargi ; les retirer ferait refuser le registre des messages envoyés ; down() inerte, up() rejouable.
    '2026_12_03_000080_envoi_injections_locales.php',
    // Filet modifié : pourquoi — envoi S1-C : imports de listes de refus (AJOUT SEUL) et colonne `import_id` du registre ; les retirer effacerait l'historique des imports ou la trace de l'origine d'un refus ; down() inerte, up() rejouable.
    '2026_12_03_000020_envoi_oppositions_imports.php',
    // Filet modifié : pourquoi — envoi X1-L1 : colonne `envoi_sequences.campagne_id`, clé étrangère, index unique partiel et gardes (déclencheurs) du lien campagne -> séquence ; les retirer rouvrirait des séquences sans campagne et des campagnes reliées à n'importe quoi ; down() inerte, up() rejouable.
    '2026_12_04_000010_envoi_sequences_campagne.php',
    // Filet modifié : pourquoi — envoi X1-L1 : état de matérialisation des campagnes (SANS suppression : déclencheur DELETE/TRUNCATE, droits par colonne) ; la retirer effacerait l'avancement des campagnes ; down() inerte, up() rejouable.
    '2026_12_04_000020_envoi_campagnes_materialisations.php',
    // Filet modifié : pourquoi — envoi X1-L1 : clé étrangère campagne -> séquence et garde `envoi_campagnes_garde()` élargie ; remettre l'ancienne garde rouvrirait la pose d'un lien sans contrôle ; down() inerte (corps vide), up() rejouable.
    '2026_12_04_000030_envoi_campagnes_lien_sequence.php',
    // Filet modifié : pourquoi — envoi X1-L1 : index partiel des inscriptions actives (CONCURRENTLY hors transaction), ajout d'index seul ; down() inerte, up() rejouable.
    '2026_12_04_000040_envoi_inscriptions_contact_actif_index.php',
    // Filet modifié : pourquoi — envoi P2-A : colonnes `population` et `personne_id`, deux CHECK, contact/entreprise nullables et déclencheur de garde des inscriptions typées (ajout seul, inerte : aucune ligne « personnes » possible) ; les retirer rouvrirait des inscriptions incohérentes ; down() inerte, up() rejouable.
    '2026_12_05_000100_envoi_inscriptions_population.php',
    // Filet modifié : pourquoi — envoi P2-A : index unique partiel par personne (CONCURRENTLY hors transaction), ajout d'index seul ; down() inerte, up() rejouable.
    '2026_12_05_000110_envoi_inscriptions_personne_index.php',
    // Filet modifié : pourquoi — envoi P2-A : garde de la clé `envoi.population_personnes` (propriétaire seul, true/false) ; la retirer laisserait l'application allumer l'interrupteur ; down() inerte, up() rejouable.
    '2026_12_05_000120_envoi_reglages_interrupteur_population.php',
    // Filet modifié : pourquoi — envoi P2-B : index unique partiel « une inscription active par adresse et par espace » (CONCURRENTLY hors transaction), ajout d'index seul ; s'arrête sans rien corriger s'il existe des doublons ; down() inerte, up() rejouable.
    '2026_12_05_000180_envoi_inscriptions_adresse_active_unique.php',
    // Filet modifié : pourquoi — envoi C1-0 : colonne `id_injection_serveur` (ADD COLUMN IF NOT EXISTS, NULL) + CHECK ; la retirer effacerait les identifiants serveur ; down() inerte, up() rejouable.
    '2026_12_05_000200_envoi_messages_id_injection_serveur.php',
    // Filet modifié : pourquoi — envoi C1-0 : deux index partiels d'`envoi_messages` (CONCURRENTLY hors transaction), ajout d'index seul ; down() inerte, up() rejouable.
    '2026_12_05_000210_envoi_messages_index_injection.php',
    // Filet modifié : pourquoi — envoi C3-0 : boîte des retraits (empreintes, états finals figés, DELETE/TRUNCATE refusés) ; la retirer effacerait des demandes de retrait ; down() inerte, up() rejouable (IF NOT EXISTS).
    '2026_12_05_000300_envoi_retraits_demandes.php',
    // Filet modifié : pourquoi — envoi C3-0 : registre Kumo durable (3 tables, ni DELETE ni TRUNCATE, seq figé, 5xx en ajout seul) ; le retirer effacerait des injections ; down() inerte, up() rejouable.
    '2026_12_05_000310_envoi_registre_kumo.php',
    // Filet modifié : pourquoi — envoi C3-0 : fonction de lecture des couples (espace, domaine, adaptateur) non « faux » pour la pause globale (CREATE OR REPLACE) ; down() inerte (un appelant futur en dépendra), up() rejouable.
    '2026_12_05_000320_envoi_couples_reels_portes.php',
    // Filet modifié : pourquoi — X1-L2-bis : colonne de filtre ajoutée, down() inerte (aucune donnée de campagne ne se perd)
    '2026_12_10_000100_envoi_campagnes_filtre_origine.php',
    // Filet modifié : pourquoi — envoi L6-0 : index partiel d'expression d'`envoi_evenements` (CONCURRENTLY hors transaction), ajout d'index seul ; down() inerte, up() rejouable.
    '2026_12_09_000100_envoi_evenements_index_injection.php',
    // Filet modifié : pourquoi — PONT-LINKEDIN PL-M0A : colonne de filtre mots/guides ajoutée (ajout seul), down() inerte, up() rejouable (aucune donnée de campagne ne se perd).
    '2026_12_09_000110_envoi_campagnes_filtre_origine_contenu.php',
    // Filet modifié : pourquoi — PONT-LINKEDIN PL-M0A : registre d'opposition LinkedIn en ajout seul (DELETE/UPDATE/TRUNCATE refusés) ; le retirer effacerait des oppositions ; down() inerte, up() rejouable.
    '2026_12_09_000120_envoi_oppositions_linkedin.php',
    // Filet modifié : pourquoi — PONT-LINKEDIN PL-M0B : tables pl_prospects et pl_journal (prospect écarté définitif, journal en ajout seul) ; les retirer effacerait des oppositions et des gestes ; down() inerte, up() rejouable.
    '2026_12_09_000130_pl_prospects_journal.php',
    // Filet modifié : pourquoi — V1-20 : journal commun des collectes (DELETE/TRUNCATE refusés, jamais purgé) ; le retirer effacerait l'historique des passages ; down() inerte, up() rejouable.
    '2026_12_14_000100_collecte_passages.php',
    // Filet modifié : pourquoi — V1-35 : sites de collecte (jamais supprimés) et versions de recettes (UPDATE/DELETE/TRUNCATE refusés) ; les retirer effacerait des réglages et des recettes ; down() inerte, up() rejouable.
    '2026_12_14_000200_collecte_sites_recettes.php',
    // Filet modifié : pourquoi — V2-01 : commerciaux collectés (suppression seulement par fusion de doublons, gardée en base) et sources en ajout seul ; les retirer effacerait des commerciaux et leurs pages ; down() inerte, up() rejouable.
    '2026_12_16_000200_commerciaux_collectes.php',
    // Filet modifié : pourquoi — V2-06 : classement des commerciaux collectés (DELETE/TRUNCATE refusés, correction manuelle jamais retirée) ; le retirer effacerait des corrections humaines ; down() inerte, up() rejouable.
    '2026_12_17_120200_commerciaux_collectes_classement.php',
    // Filet modifié : pourquoi — V3-10 : dernière vue des commerciaux collectés (DELETE/TRUNCATE refusés) ; la retirer effacerait des dates ; down() inerte, up() rejouable.
    '2026_12_22_000790_commerciaux_collectes_vues.php',
    // Filet modifié : pourquoi — V2-04 (reste) : origine de chaque information des commerciaux collectés et propositions à décider (DELETE/TRUNCATE refusés) ; les retirer effacerait des décisions humaines ; down() inerte, up() rejouable.
    '2026_12_22_000830_commerciaux_collectes_origines_propositions.php',
    // Filet modifié : pourquoi — V2-10 : portée « telephone » du registre d'opposition (contraintes élargies, ajout seul intact) ; le retirer rejetterait des oppositions déjà inscrites ; down() inerte, up() rejouable.
    '2026_12_17_040100_envoi_oppositions_registre_telephone.php',
    // Filet modifié : pourquoi — V2-46/47/48 : canaux, oppositions et bases légales par canal des commerciaux collectés (ajout seul) ; les retirer effacerait des oppositions ; down() inerte, up() rejouable.
    '2026_12_17_040200_commerciaux_collectes_canaux.php',
    // Filet modifié : pourquoi — V2-14 : segments de prospects (DELETE/TRUNCATE refusés, rangés par archive_le) ; les retirer effacerait des segments ; down() inerte, up() rejouable.
    '2026_12_17_030100_segments_prospects.php',
    // Filet modifié : pourquoi — V1-40 : journal par site des réglages (UPDATE/DELETE/TRUNCATE refusés) ; le retirer effacerait l'historique des réglages ; down() inerte, up() rejouable.
    '2026_12_16_000100_collecte_sites_journal.php',
    // Filet modifié : pourquoi — V2-17b : file des travaux de collecte tirés par l'exécuteur (DELETE/TRUNCATE refusés, jamais purgée) ; la retirer effacerait la file et son historique ; down() inerte, up() rejouable.
    '2026_12_17_090100_collecte_travaux.php',
    // Filet modifié : pourquoi — V2-20 : espace « reseau-apporteurs » et table des apporteurs sous contrat (jamais supprimés : DELETE/TRUNCATE refusés) ; les retirer effacerait des apporteurs ; down() inerte, up() rejouable.
    '2026_12_17_110100_reseau_apporteurs.php',
    // Filet modifié : pourquoi — MC-01m : file « À valider » des contacts transmis (jamais supprimée) et son journal (ajout seul) ; les retirer effacerait des transmissions et des gestes ; down() inerte, up() rejouable.
    '2026_12_17_070100_reseau_enrichissements.php',
    // Filet modifié : pourquoi — V2-35 : table des propositions de rapprochement de candidats (jamais supprimées : DELETE/TRUNCATE refusés) ; les retirer effacerait des décisions humaines ; down() inerte, up() rejouable.
    '2026_12_17_120100_candidats_rapprochements.php',
    // Filet modifié : pourquoi — V2-38 : liste des entreprises à ne pas démarcher (UPDATE/DELETE/TRUNCATE refusés) ; la retirer effacerait des oppositions reçues ; down() inerte, up() rejouable.
    '2026_12_17_110200_entreprises_ne_pas_demarcher.php',
    // Filet modifié : pourquoi — PONT-LINKEDIN PL-M0B : plafonds et arrêt de la voie S en ajout seul ; les retirer effacerait l'historique des arrêts ; down() inerte, up() rejouable.
    '2026_12_09_000140_pl_plafonds_arret.php',
    // Filet modifié : pourquoi — FINI-M0B : attestations du serveur réel, AJOUT SEUL (table, déclencheur, droits) ; la retirer effacerait les attestations ; down() inerte, up() rejouable.
    '2026_12_07_000120_envoi_attestations_serveur_reel.php',
    // Filet modifié : pourquoi — FINI-M0B : boîte figée par inscription (colonne nullable, clé composite), AJOUT SEUL ; la retirer effacerait la boîte posée ; down() inerte, up() rejouable.
    '2026_12_07_000130_envoi_inscriptions_boite.php',
    // Filet modifié : pourquoi — FINI-M0B : codes d'ajout de boîte, AJOUT SEUL (table, déclencheur, droits) ; la retirer effacerait les codes ; down() inerte, up() rejouable.
    '2026_12_07_000140_envoi_boites_codes_ajout.php',
    // Filet modifié : pourquoi — FINI-M0A : inventaire des IP d'envoi, AJOUT SEUL (table, déclencheurs, droits) ; la retirer effacerait l'inventaire ; down() inerte, up() rejouable.
    '2026_12_07_000100_envoi_ips.php',
    // Filet modifié : pourquoi — ENV-POOL-A : pools, membres et affectations d'envoi, AJOUT SEUL (tables, déclencheurs, droits) ; les retirer effacerait les affectations de fils ; down() inerte, up() rejouable.
    '2026_12_17_000100_envoi_pools.php',
    // Filet modifié : pourquoi — FINI-M0A : rattachement domaine → IP (colonne nullable, FK NOT VALID, fonction), AJOUT SEUL ; le retirer effacerait les rattachements posés ; down() inerte, up() rejouable.
    '2026_12_07_000110_envoi_domaines_ip.php',
    // Filet modifié : pourquoi — envoi L0a : colonne repli_generique, CHECK une étape et gardes, AJOUTS SEULS ; il n'y a aucune donnée à défaire et les retirer rouvrirait le repli sans garde ; down() inerte, up() rejouable.
    '2026_12_12_000100_envoi_repli_generique.php',
    // Filet modifié : pourquoi — envoi L0b : index unique partiel « un repli par entreprise », AJOUT D'INDEX SEUL ; le retirer rouvrirait plusieurs messages de repli par entreprise ; down() inerte, up() rejouable.
    '2026_12_12_000110_envoi_inscriptions_repli_entreprise_unique.php',
    // Filet modifié : pourquoi — V2-36m : population « reseau » et colonne reseau_apporteur_id nullable sur envoi_inscriptions, AJOUTS SEULS ; les retirer rejetterait des inscriptions déjà valides ; down() inerte, up() rejouable.
    '2026_12_17_120100_envoi_population_reseau.php',
    // Filet modifié : pourquoi — V2-36dm : la contrainte de envoi_domaines.flux admet aussi « reseau », ÉLARGISSEMENT seul ; la resserrer rejetterait des domaines déjà valides ; down() inerte, up() rejouable.
    '2026_12_17_130100_envoi_flux_reseau.php',
    // Filet modifié : pourquoi — V2-36 : type de cible « tous » admis sur `envoi_campagnes.cible` (contrainte élargie, ajout seul) ; la resserrer rejetterait des campagnes « tous » valides ; down() inerte, up() rejouable.
    '2026_12_22_000100_envoi_campagnes_cible_tous.php',
    // Filet modifié : pourquoi — V2-36c : indicateurs des apporteurs et journal des validations (DELETE/TRUNCATE refusés) ; les retirer effacerait des données ; down() inerte, up() rejouable.
    '2026_12_22_000760_reseau_apporteurs_indicateurs.php',
    // Filet modifié : pourquoi — colonne `origine` de la liste à ne pas démarcher (lecture par origine) ; la retirer effacerait l'origine et rendrait au site le pouvoir d'annuler un STOP ; down() inerte, up() rejouable.
    '2026_12_22_000870_ne_pas_demarcher_origine.php',
    // Filet modifié : pourquoi — EM-12 : une fonction seule (« cette IP est-elle à un autre espace ? »), aucune table ; la retirer laisserait deux espaces inscrire la même IP ; down() inerte, up() rejouable.
    '2026_12_25_000880_envoi_ip_un_seul_espace.php',
];

/**
 * Filet modifié : pourquoi — compteur de dépense Claude : migration NOUVELLE dont le down() est
 * réel quand les tables sont vides, mais REFUSE (exception) d'effacer une dépense déjà écrite,
 * comme `brave_quota_mensuel` (migration ancienne, déjà dans l'instantané). Une migration nouvelle
 * ne peut pas entrer dans l'instantané (il ne peut que baisser) ; liste EXPLICITE et FERMÉE.
 * Pour ces fichiers on exige que le retour soit bien classé « refuse » et on joue quand même
 * l'aller-retour-aller (base de test vide : le retour est alors réel).
 */
const NR17_RETOUR_REFUSE_SI_DONNEES = [
    // Filet modifié : pourquoi — nouvelle table liste_trois_ans (conservation) ; le retour la retire si aucune décision n'existe, REFUSE sinon (jamais d'effacement).
    '2026_12_30_000913_liste_trois_ans.php',
    // Filet modifié : pourquoi — nouvelle table envoi_validations et classe de retour `validation_demandee` ; le retour retire la table vide, mais REFUSE dès qu'une demande existe.
    '2026_12_26_000888_envoi_validations.php',
    // Filet modifié : pourquoi — EM-13 : nouvelle table envoi_serveurs_acces (accès chiffrés au serveur d'envoi) ; le retour retire la table vide, mais REFUSE dès qu'un accès ou une demande existe.
    '2026_12_25_000877_envoi_serveurs_acces.php',
    // Filet modifié : pourquoi — MC-08 : la mini-outbox accepte `reseau_enrichissement_pris_en_compte` ; le retour repose l'ancienne liste, mais REFUSE dès qu'une ligne de ce type existe (jamais d'effacement).
    '2026_12_22_000871_reseau_transmissions.php',
    // Filet modifié : pourquoi — V4-12 : nouvelle table reseau_apporteur_historique (ajout seul) ; le retour la retire si elle est vide, REFUSE dès qu'un événement existe (jamais de purge).
    '2026_12_22_000820_reseau_apporteur_historique.php',
    '2026_12_13_000100_depenses_claude_jour.php',
    // Filet modifié : pourquoi — ENV-L5B : nouvelle table envoi_liens_forcages (trace des forçages, ajout seul) ; le retour retire la table vide, mais REFUSE dès qu'un forçage est tracé.
    '2026_12_22_000770_envoi_liens_forcages.php',
    // Filet modifié : pourquoi — ENV-L5B (suite) : tables envoi_liens_hotes et envoi_liens_controles (état et journal des hôtes de liens) ; le retour retire les tables vides, mais REFUSE dès qu'une ligne existe.
    '2026_12_22_000840_envoi_liens_surveillance.php',
    // Filet modifié : pourquoi — V2-29 : la liste de types de crm_outbound_events est élargie (ajout seul) ; le retour repose l'ancienne liste, mais REFUSE dès qu'une ligne `reseau_apporteur_changed` existe (jamais d'effacement).
    '2026_12_17_060200_crm_outbound_type_reseau_apporteur.php',
    // Filet modifié : pourquoi — V2-26m : portée « reseau » ajoutée aux CHECK de opt_out et crm_outbound_events (élargissement) ; le down() rétrécit les CHECK mais REFUSE s'il existe une ligne « reseau » (trace d'une volonté, jamais effacée ni requalifiée).
    '2026_12_17_110100_portee_reseau_opt_out_et_evenements.php',
    // Filet modifié : pourquoi — V2-36d : flux « reseau » ajouté au CHECK de envoi_ips (élargissement) ; le down() repose l'ancienne liste mais REFUSE s'il existe une IP « reseau » (jamais d'effacement).
    '2026_12_22_000740_envoi_ips_flux_reseau.php',
];

/** @return list<string> noms de fichiers (sans dossier), triés */
function nr17Migrations(): array
{
    $noms = array_map('basename', glob(database_path('migrations/*.php')) ?: []);
    sort($noms);

    return $noms;
}

/** @return 'reel'|'vide'|'refuse' */
function nr17ClasseRetour(string $fichier): string
{
    $jetons = token_get_all((string) file_get_contents(database_path('migrations/' . $fichier)));
    $n = count($jetons);
    for ($i = 0; $i < $n; $i++) {
        if (is_array($jetons[$i]) && $jetons[$i][0] === T_FUNCTION) {
            $j = $i + 1;
            while ($j < $n && is_array($jetons[$j]) && $jetons[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (is_array($jetons[$j] ?? null) && $jetons[$j][1] === 'down') {
                while ($j < $n && $jetons[$j] !== '{') {
                    $j++;
                }
                $profondeur = 0;
                $corps = [];
                for (; $j < $n; $j++) {
                    $t = $jetons[$j];
                    if ($t === '{') {
                        $profondeur++;
                        if ($profondeur === 1) {
                            continue;
                        }
                    }
                    if ($t === '}') {
                        $profondeur--;
                        if ($profondeur === 0) {
                            break;
                        }
                    }
                    if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    $corps[] = $t;
                }
                if ($corps === []) {
                    return 'vide';
                }
                foreach ($corps as $t) {
                    if (is_array($t) && $t[0] === T_THROW) {
                        return 'refuse';
                    }
                }

                return 'reel';
            }
        }
    }

    return 'vide'; // pas de down() du tout
}

/** @return list<string> */
function nr17SansRetour(): array
{
    return array_values(array_filter(
        nr17Migrations(),
        fn (string $f) => nr17ClasseRetour($f) !== 'reel' && ! in_array($f, NR17_RETOUR_INERTE_VOULU, true) && ! in_array($f, NR17_RETOUR_REFUSE_SI_DONNEES, true),
    ));
}

function nr17AllerRetourAller(string $fichier): void
{
    $migration = require database_path('migrations/' . $fichier);
    if (! is_object($migration)) {
        throw new RuntimeException("{$fichier} ne rend pas un objet migration.");
    }
    $migration->down();
    $migration->up();
}

test('NR-17 les migrations anciennes sans retour réel sont celles de la photo (la liste ne peut que baisser)', function () {
    Instantane::verifierContenuDans('nr17-migrations-sans-retour', nr17SansRetour());
    expect(count(nr17Migrations()))->toBeGreaterThanOrEqual(122);
});

test('NR-17 toute migration NOUVELLE a un retour réel et fait aller, retour, aller sans erreur', function () {
    $nouvelles = array_values(array_filter(nr17Migrations(), fn (string $f) => strcmp(substr($f, 0, 17), NR17_DERNIERE_ANCIENNE) > 0));

    foreach ($nouvelles as $fichier) {
        if (in_array($fichier, NR17_RETOUR_INERTE_VOULU, true)) {
            // Retour inerte voulu : down() vide (rien n’est retiré ni effacé), up() rejouable.
            expect(nr17ClasseRetour($fichier))->toBe('vide');
            $migration = require database_path('migrations/' . $fichier);
            $migration->down();
            $migration->up();
            $migration->up();

            continue;
        }
        if (in_array($fichier, NR17_RETOUR_REFUSE_SI_DONNEES, true)) {
            // Refuse si des données existent ; base de test vide : aller-retour-aller réel.
            expect(nr17ClasseRetour($fichier))->toBe('refuse');
            nr17AllerRetourAller($fichier);

            continue;
        }
        expect(nr17ClasseRetour($fichier))->toBe('reel');
        nr17AllerRetourAller($fichier);
    }

    // La clé de 000130, retirée puis reposée par les retours/allers, doit exister de nouveau.
    expect(DB::selectOne("select count(*) as n from pg_constraint where conname = 'envoi_inscriptions_boite_workspace_fk'")->n)->toBe(1);

    expect(true)->toBeTrue(); // aucune migration nouvelle à ce jour : le test garde l’avenir
});

test('NR-17 témoin : l’instrument aller-retour-aller joue sur une migration ancienne réversible', function () {
    // Fichier FIGÉ (une table simple, retour réel) : le témoin ne change pas tout seul
    // quand un lot ajoute une migration.
    $fichier = '2026_10_04_000010_create_partners_idempotence_table.php';
    expect(nr17Migrations())->toContain($fichier)
        ->and(nr17ClasseRetour($fichier))->toBe('reel');
    $src = (string) file_get_contents(database_path('migrations/' . $fichier));
    preg_match("/Schema::create\('([a-z_0-9]+)'/", $src, $m);
    $table = $m[1];

    expect(DB::selectOne('select to_regclass(?) as t', [$table])->t)->not->toBeNull();
    nr17AllerRetourAller($fichier);
    expect(DB::selectOne('select to_regclass(?) as t', [$table])->t)->not->toBeNull();
});

test('NR-17 témoin : un retour réel reste bloqué par une clé étrangère OUBLIÉE', function () {
    DB::statement('CREATE TABLE nr17_temoin_oubli (workspace_id uuid, boite_id uuid, FOREIGN KEY (workspace_id, boite_id) REFERENCES envoi_boites (workspace_id, id))');

    try {
        foreach (['2026_11_10_000040_envoi_boites.php', '2026_11_10_000042_envoi_boites_durcissement_ssrf_fk_composite.php'] as $fichier) {
            $migration = require database_path('migrations/' . $fichier);
            $sqlstate = null;
            try {
                DB::transaction(fn () => $migration->down());
            } catch (QueryException $e) {
                $sqlstate = $e->errorInfo[0] ?? null;
            }
            expect($sqlstate)->toBe('2BP01');
            expect(DB::selectOne("select to_regclass('public.envoi_boites') as t")->t)->not->toBeNull();
            expect((string) file_get_contents(database_path('migrations/' . $fichier)))->not->toContain('CASCADE');
        }
    } finally {
        DB::statement('DROP TABLE IF EXISTS nr17_temoin_oubli');
    }
});

test('NR-17 la liste des retours inertes voulus est fermée : fichiers existants, nouveaux, jamais réels', function () {
    foreach (NR17_RETOUR_INERTE_VOULU as $fichier) {
        expect(nr17Migrations())->toContain($fichier)
            ->and(strcmp(substr($fichier, 0, 17), NR17_DERNIERE_ANCIENNE))->toBeGreaterThan(0)
            ->and(nr17ClasseRetour($fichier))->toBe('vide');
    }
});

test('NR-17 la liste « refuse si données » est fermée : fichiers existants, nouveaux, classés refuse', function () {
    foreach (NR17_RETOUR_REFUSE_SI_DONNEES as $fichier) {
        expect(nr17Migrations())->toContain($fichier)
            ->and(strcmp(substr($fichier, 0, 17), NR17_DERNIERE_ANCIENNE))->toBeGreaterThan(0)
            ->and(nr17ClasseRetour($fichier))->toBe('refuse');
    }
});

test('NR-17 le classement voit bien des retours vides, refusés et réels (témoin de couverture)', function () {
    $classes = array_count_values(array_map('nr17ClasseRetour', nr17Migrations()));

    expect($classes['reel'] ?? 0)->toBeGreaterThan(50)
        ->and(($classes['vide'] ?? 0) + ($classes['refuse'] ?? 0))->toBeGreaterThan(0);
});
