# Ordre de fusion des PR avec migration — 2026-12-17

Préparé automatiquement (tâche planifiée). **Rien n'est fusionné** : chaque PR attend son relecteur.
Aucune suppression de données, aucun envoi réel.

## 1. Migrations par PR

| PR | Base | Migration ajoutée | Table(s) touchée(s) |
|----|------|-------------------|---------------------|
| #887 | `main` | `2026_12_17_000100_envoi_pools.php` | crée `envoi_pools`, `envoi_pool_membres`, `envoi_affectations` (FK vers `envoi_ips`, `envoi_domaines`, `envoi_boites`, `envoi_inscriptions`) |
| #884 | `main` | `2026_12_17_050100_media_type_podcast.php` | `media` (CHECK `media_media_type_check`) |
| #896 | `main` | `2026_12_17_060200_crm_outbound_type_reseau_apporteur.php` | `crm_outbound_events` (CHECK `crm_outbound_events_event_type_check`) |
| #879 | `main` | `2026_12_17_070100_entreprises_ne_pas_demarcher.php` | crée `entreprises_ne_pas_demarcher` + fonction `ne_pas_demarcher_exclues` |
| #885 | `main` | `2026_12_17_090100_collecte_travaux.php` | crée `collecte_travaux` (FK `collecte_sites`) |
| #894 | `main` | `2026_12_17_110100_portee_reseau_opt_out_et_evenements.php` | `opt_out` et `crm_outbound_events` (CHECK `*_scope_check`) |
| #895 | `main` | `2026_12_17_120100_candidats_rapprochements.php` | crée `candidats_rapprochements` (FK `candidates`) |
| #918 | #894 | `2026_12_17_120100_envoi_population_reseau.php` | `envoi_inscriptions` (colonne `reseau_apporteur_id`, FK `reseau_apporteurs`) |
| #917 | `main` | `2026_12_17_120100_permission_scraping_assist.php` | données de droits : `permissions`, `roles`, `role_has_permissions` |
| #901 | `main` | `2026_12_17_120200_commerciaux_collectes_classement.php` | crée `commerciaux_collectes_classement` |
| #930 | #922 → #883 → `main` | `2026_12_17_030100_segments_prospects.php` | crée `segments_prospects` |

Toutes les tables référencées existent déjà sur `main` (dont `reseau_apporteurs`, `2026_12_17_110100`).

## 2. Conflits détectés

- **Même horodatage `2026_12_17_120100`** : #895, #918, #917. Les noms de fichier diffèrent
  (pas de collision), Laravel les joue dans l'ordre alphabétique :
  `candidats_rapprochements` → `envoi_population_reseau` → `permission_scraping_assist`.
  Les trois sont indépendantes ; l'ordre de fusion ci-dessous suit cet ordre d'exécution.
- **Même table `crm_outbound_events`** : #896 (contrainte `event_type_check`) et #894
  (contrainte `scope_check`). Contraintes distinctes, pas de recouvrement ; #896 (060200) avant #894 (110100).
- **`envoi_inscriptions`** : #918 y ajoute une colonne, #887 y pose une FK depuis `envoi_affectations`.
  Pas de conflit de schéma.
- **Horodatages antérieurs à la dernière migration de `main` (`110100`)** : #887, #930, #884, #896, #879, #885.
  Sans conséquence pour une base à jour (Laravel joue toute migration en attente), mais à noter.
- **Conflits texte** : presque toutes les PR modifient `tests/Feature/NonRegression/Nr17MigrationsTest.php`
  (liste `NR17_RETOUR_INERTE_VOULU`) et souvent `tests/Support/SemeurTablesScopees.php`.
  Après chaque fusion, la PR suivante doit refaire `git merge origin/main` (union des listes, sans rien perdre).
- **#930** dépend de #922 puis #883 (hors liste). Les migrations de #883 sont déjà sur `main` à l'identique ;
  #883 et #922 doivent quand même être fusionnées (ou #930 rebasée sur `main`) avant #930.

## 3. Ordre proposé (suit l'ordre d'exécution des fichiers)

| Rang | PR | Après |
|------|----|-------|
| 1/11 | #887 ENV-POOL-A | `main` (tête) |
| 2/11 | #884 médias podcast | #887 |
| 3/11 | #896 retour réseau (event_type) | #884 |
| 4/11 | #879 ne pas démarcher | #896 |
| 5/11 | #885 collecte_travaux | #879 |
| 6/11 | #894 portée « reseau » | #885 |
| 7/11 | #895 rapprochement candidats | #894 |
| 8/11 | #918 population « reseau » (base #894) | #895 |
| 9/11 | #917 Train 2 (droit scraping.assist) | #918 |
| 10/11 | #901 classement commerciaux | #917 |
| 11/11 | #930 segments (base #922 → #883) | #901, et après #883 puis #922 |

## 4. Tête d'ordre : #887

- `git merge origin/main` fait sur `claude/env-pool-a` (commit de fusion, sans force-push).
- Conflit unique : `tests/Support/SemeurTablesScopees.php` (`APPEND_SEUL_AVEC_FK`) — résolu par **union**
  (liste de `main` + `envoi_pools`, `envoi_pool_membres`, `envoi_affectations`).
- Pint : OK. PHPStan (périmètre `phpstan.neon`) : 0 erreur.
- Tests ciblés PostgreSQL 16 (`MigrationPoolEnvoiTest`, `Nr17MigrationsTest`, `RlsTest`) : **échecs
  déjà présents avant la fusion** (même résultat sur la branche d'origine, CI de la PR déjà rouge) :
  - NR-17 : le `down()` réel de `2026_11_10_000040_envoi_boites` bute sur les FK de `envoi_pool_membres`
    et `envoi_affectations` vers `envoi_boites` (même cas que `envoi_inscriptions_boite_workspace_fk`,
    traité dans ce `down()`).
  - POOL-A 7 : le test attend `23503` (FK) mais le déclencheur BEFORE INSERT répond `23514` d'abord.
  - POOL-A 8 : droits du rôle applicatif plus larges qu'attendu sur les tables de pool (constaté en local, à confirmer en CI).
  - Tests d'affectation (POOL-A 9, 14…) : jeu de test — deux inscriptions actives avec la même `empreinte_adresse`
    (index unique `envoi_inscriptions_adresse_active_unique`).
  À corriger dans #887 avant sa fusion.
