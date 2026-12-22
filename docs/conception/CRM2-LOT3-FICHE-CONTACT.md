# CRM v2 — Lot 3 : la fiche contact (plan d'exécution, aucun code)

> Document de CONCEPTION. Il ne contient aucun code applicatif : il fixe l'état actuel, la cible,
> le contrat d'API, les migrations, le découpage en fiches de code (≤ 400 lignes chacune, tests
> compris) et les questions qui restent pour le responsable du projet.
> Lu avant rédaction : `CLAUDE.md`, `backend/AGENTS.md`, le code cité ci-dessous (état de `main` au 22/12/2026).

## 0. Décisions déjà prises (rappel, non rediscutées)

1. Un seul endroit par information : la fiche LIT, elle ne recopie rien (pas de colonne « dernier envoi »,
   pas de compteur stocké, pas de second écran des retours).
2. Les affaires au CRM = la prospection, jusqu'à la première demande. AUCUN montant n'est affiché ni saisi
   depuis la fiche.
3. Une entreprise devient « cliente » à la première facture (`DossierClient::estClient()`,
   `backend/app/Crm/Ingest/DossierClient.php` l. 247, posé par `DossierClientIngest`).
4. Les apporteurs vivent sur leur espace du site, pas au CRM : la fiche n'affiche que l'étiquette
   existante « Proposé par un apporteur » (V3-07), aucun bloc apporteur.
5. L'adresse générique `contact@` d'une entreprise ne sert qu'en dernier recours, toujours avec
   désinscription (`envoi_inscriptions.repli_generique`).
6. Charte bleue du CRM (mêmes composants que la console : `Button`, `Modal`, tons `StatusTone`).
7. Un seul écran des retours : `/envoi/reponses` (`EnvoiReponsesController`). La fiche y RENVOIE pour
   classer, rattacher ou créer une fiche ; elle ne duplique aucun de ces gestes.
8. Le suivi par e-mail d'un contact est une donnée personnelle : lecture sous `contacts.view_pii`,
   chaque lecture de TEXTE journalisée, opposition = mise à l'écart (jamais de suppression),
   effacement = masquage.

---

## 1. État actuel (fichiers et lignes)

### 1.1 Backend

| Sujet | Fichier | Lignes | Constat |
|---|---|---|---|
| Chronologie « 360° » | `backend/app/Http/Controllers/Api/Crm/PersonTimelineController.php` | 37-103 | `show()` fusionne `activities` business + vivier par `person_key`, tri par instant (l. 188-203), coupe à `MAX_ACTIVITIES = 200` (l. 35) **sans pagination**. |
| Envois vides | même fichier | 105-108, 158 | Le docbloc l. 108 le dit : « Aucune table `envoi_*` n'est lue ». `'envois' => []` en dur l. 158. La chronologie ne contient donc ni envois, ni réponses, ni rebonds. |
| Fiche mise à l'écart | même fichier | 115-118 | Si `contacts.metadata ? 'mis_a_l_ecart_le'`, la fiche rend `null` : l'écran n'affiche plus rien (contraire à « mise à l'écart, jamais de disparition »). |
| Droit d'écrire | même fichier | 131-136, 155-157 | `StatutOpposition::pourLignes()` en échec fermé ; un seul verdict, **pas de détail par canal**. |
| Coordonnées | même fichier | 251-252, 273-274, 98-101 | `email` et `phone` lus en clair puis masqués en bloc par `MasquageCoordonnees::masquerTableauSiRequis()` ; le masquage dépend d'un post-traitement (risque d'oubli au prochain champ). |
| Activités | même fichier | 208-235 | Lecture brute de `activities` (`kind`, `title`) : appels (`kind = 'call'`), tâches (`task`), changements d'étape (`stage_changed`). Pas de notes dédiées. |
| Appel / rappel | `backend/app/Http/Controllers/Api/Crm/ContactsGestesController.php` | 213-270 | `appel()` et `rappel()` écrivent dans `activities` (anti double clic par `external_ref`). |
| Routes fiche | `backend/routes/api.php` | 656-657, 677 | `POST /crm/persons/{personKey}/appels|rappel` (`companies.update`), `GET /crm/persons/{personKey}/timeline` (`companies.view`), groupe `crm-console`. |
| Réponses intéressées | `backend/app/Envoi/Campagnes/LectureCampagnes.php` | 135 | `'reponses_interessees' => 0` en dur dans `exposer()`. Aussi `par_boite[].reponses = 0` (l. 78) et `derniers_evenements = []` (l. 86), hors lot 3. |
| Compteurs campagne | `backend/app/Envoi/Campagnes/CompteursCampagne.php` | 55-90 | `reponses` vient de `envoi_inscriptions_evenements.evenement = 'reponse'` ; aucun lien vers le classement `interesse`. |
| Réponses | `backend/app/Envoi/Reponses/ServiceReponses.php` | 37-56, 142-160 | Requête `BASE` : dernier classement par réponse (`envoi_reponses_classements`), rattachement `geste = 'fiche'` → `contact_id`. `lire()` déchiffre expéditeur, objet, extrait (`Crypt::decryptString`) **sans journal de lecture**. |
| Routes réponses | `backend/routes/envoi/reponses.php` | 6-17 | Lecture `users.manage`, gestes `workspaces.manage`. |
| Oppositions (adresse) | `backend/app/Crm/Opposition/StatutOpposition.php` | 9-24 | Sources : `envoi_oppositions`, `opt_out` (business, lettre, reseau), `rgpd_requests`, `email_suppressions`, `envoi_oppositions_registre`, `personnes.opposition_at`. Sortie `opposee` + `motifs`. |
| Oppositions (canal) | `backend/app/Crm/Collecte/OppositionParCanal.php` | 32, 74, 139 | `CANAUX = ['email','sms','appel']`, `canauxOpposes()`, `peutContacter()` : aujourd'hui branché aux commerciaux collectés, pas aux contacts CRM. |
| Mise à l'écart | `backend/app/Crm/Rgpd/MiseAEcart.php` | en-tête | Seul geste RGPD : rien n'est supprimé. |
| Masquage | `backend/app/Support/MasquageCoordonnees.php` | 43 | `PERMISSION = 'contacts.view_pii'`. |
| Journal | `backend/app/Support/AuditLogger.php` | 39 | `AuditLogger::log($action, $context)` → `business_events` (distinct de `audit_logs` chaîné). |
| Affaires | `backend/app/Crm/Affaires/Affaires.php`, `AffairesController.php` | 25, 106-124 ; 34 | `ETAPES` va jusqu'à `devis`/`gagne` et porte `montant` (`deals.value_eur`) : contraire à la décision 2 côté fiche. |
| Étapes entreprise | `backend/app/Crm/Taxonomy.php` | 259-266 | `nouveau, qualifie, opportunite, client, dormant, perdu`. |

Registre d'envoi utilisable par contact (tables en ajout seul, RLS par `app.current_workspace_id`) :
`envoi_inscriptions` (`contact_id`, `personne_id`, `statut`, `motif_arret`, `repli_generique`) →
`envoi_messages` (`inscription_id`, `etape`, `statut` ∈ reserve/envoye/refuse/reporte, `id_injection`) →
`envoi_evenements` (`id_injection`, `classe`) → `envoi_reponses` (textes chiffrés) →
`envoi_reponses_classements` (`classement`, `contact_id` si `geste = 'fiche'`) ;
`envoi_inscriptions_evenements` (`reponse`, `stop`, `opposition`, `rebond_dur`).

Index existants utiles / manquants :
- `envoi_inscriptions` : `idx_envoi_inscriptions_contact_actif (workspace_id, contact_id) WHERE statut = 'active'` seulement →
  **aucun index pour l'historique (statuts terminés ou arrêtés) d'un contact**.
- `envoi_messages` : `UNIQUE (inscription_id, etape)` → suffit.
- `envoi_reponses_classements` : index `(reponse_id, id DESC)` seulement → **rien sur `contact_id`**.
- `activities` : `idx_activities_workspace_person_key (workspace_id, person_key)` sans ordre → tri en mémoire au-delà de quelques milliers de lignes.

### 1.2 Frontend

| Sujet | Fichier | Lignes | Constat |
|---|---|---|---|
| Route fiche | `frontend/src/app/routeTree.tsx` | 311 | `/console/personnes/$personKey` → `PersonTimelinePage`. |
| Fiche | `frontend/src/features/crm-console/PersonTimelinePage.tsx` | 46-197, 229-284, 312-470 | En-tête, `PeutOnEcrire`, `EtatDesMessages` (lit `fiche.envois`, toujours vide), `ActionsFiche` (modifier, retirer, appel, rappel). La chronologie (l. 175) affiche `title ?? kind`. |
| Types | `frontend/src/features/contacts/ajout-rapide/types.ts` | 130-170 | `EtatEnvoi`, `EnvoiFiche`, `FicheDetail` (pas de canaux, pas d'état de prospection). |
| Types timeline | `frontend/src/features/crm-console/types.ts` | 165-195 | `TimelineEntry` (sans genre « envoi »/« réponse »). |
| Entrées vers la fiche | `frontend/src/features/crm-console/ContactsHubPage.tsx` | 400-403 | Lien par `person_key`. `frontend/src/features/contacts/ContactsListPage.tsx` (403 l.) : à vérifier qu'il mène aussi à la fiche. |
| Fiche « lettre et guide » | `frontend/src/features/crm-console/PersonneDetailPage.tsx` | 1-305 | Seconde fiche (table `personnes`) : à ne PAS dupliquer ; la cible la rejoint par `person_key` (question Q1). |

Tests existants à garder verts : `backend/tests/Feature/Crm/ContactsFicheGestesTest.php`,
`ConsoleV2Test.php`, `PersonnesConsoleTest.php`, `MasquageFicheDetailleeTest.php`,
`FichesProtegeesTest.php`, `FichesProtegeesSousRlsTest.php`, `tests/Feature/Auth/EffacementDouxAgent35Test.php`, filet NR (NR-20 routes).

---

## 2. Fiche cible, bloc par bloc

Une seule page : `/console/personnes/$personKey`. Chaque bloc lit UNE source ; rien n'est recopié.

### 2.1 Identité
- Prénom, nom, fonction (`contacts.role`), provenance (`discovery_source`), étiquette « Proposé par un apporteur » si présente.
- Source : `contacts` (le plus récent non retiré, logique actuelle l. 119-126).
- Si mis à l'écart : bandeau « Mis à l'écart le … », identité visible, **toutes les actions fermées**.
- Si effacé : identité remplacée par « Personne effacée » (masquage, la ligne existe toujours).
- Indicateur « existe aussi dans le vivier » : booléen seul (comportement actuel, l. 85-90), aucun contenu.

### 2.2 Entreprise
- Dénomination, SIREN, étape (`companies.lifecycle_stage`), lien vers `/companies/$companyId`.
- « Cliente » uniquement si `lifecycle_stage = 'client'` (posé à la première facture par `DossierClientIngest`) ; la fiche ne pose jamais cette étape.
- Aucun montant, aucune affaire chiffrée.

### 2.3 Coordonnées et oppositions par canal
Une ligne par canal : `email`, `appel`, `sms`, `lettre` (abonnement), `reseau` (lettre du réseau, lecture seule).
- Valeur : masquée sans `contacts.view_pii` (masquage fait À LA SOURCE dans le service, pas en post-traitement).
- État : `ouvert` / `oppose` (motifs `stop`, `art21`, `liste_refus`) / `inconnu` (échec fermé = traité comme opposé).
- Sources : `StatutOpposition::pourLignes()` (adresse) + `OppositionParCanal::canauxOpposes()` (téléphone, canaux).
- Adresse générique de l'entreprise : affichée à part, libellé « dernier recours, avec désinscription », jamais proposée comme coordonnée du contact.
- Geste « Mettre ce canal à l'écart » (jamais « supprimer »), sans retour arrière depuis l'écran.

### 2.4 Chronologie unifiée
Un seul fil trié par instant (règle D29-008 conservée), paginé par curseur, genres :

| Genre | Source | Contenu exposé sans clic |
|---|---|---|
| `envoi` | `envoi_messages` via `envoi_inscriptions.contact_id` | étape (1-3), état (`en_file`/`parti`/`refuse`/`annule`), campagne (nom), date. Jamais le corps. |
| `reponse` | `envoi_reponses` rattachée (par `id_injection` ou `geste = 'fiche'`) | date, classement courant, lien « ouvrir dans l'écran des retours ». **Objet et extrait : NON** (chiffrés, lus seulement à la demande, §2.4.1). |
| `rebond` / `opposition` | `envoi_inscriptions_evenements` | type, date. |
| `appel` | `activities.kind = 'call'` | date, auteur ; compte rendu à la demande (texte = donnée personnelle). |
| `note` | `activities.kind = 'note'` (nouveau genre, §3) | date, auteur ; texte à la demande. |
| `tache` | `activities.kind = 'task'` | échéance, fait/non fait. |
| `etat` | `activities.kind = 'stage_changed'` + mise à l'écart + retrait/restauration | ancien → nouvel état. |

#### 2.4.1 Lecture d'un texte
Un clic « Lire » appelle une route dédiée : permission `contacts.view_pii`, une ligne `AuditLogger::log('fiche.texte_lu', …)` PAR lecture (qui, quoi, quand ; jamais le texte), refus 410 si le contact est effacé (masqué).

### 2.5 État de prospection (dérivé, jamais stocké)
Calculé à la lecture, ordre de priorité :
`ecarte` (opposition tous canaux) > `cliente` (entreprise `client`) > `demande` (première demande reçue : réponse classée `interesse` ou `question`, ou affaire au moins `rendez_vous`) > `repondu` > `contacte` (au moins un message `envoye`) > `en_file` (inscription active) > `a_contacter`.
Les étapes `devis`/`gagne` et les montants restent hors fiche (décision 2).

### 2.6 Actions
- Noter un appel, planifier un rappel (existant), **ajouter une note** (nouveau).
- Mettre un canal à l'écart.
- Ouvrir l'écran des retours filtré sur ce contact (aucun classement depuis la fiche).
- Modifier, retirer, restaurer (existant, `ContactsGestesController`).
- Aucune action « envoyer » : `ENVOI_REEL_ACTIF=false`, et l'inscription en campagne se fait depuis les campagnes.

---

## 3. Contrat d'API

Toutes sous `api/v1/crm`, groupe `crm-console`, contexte d'espace business via `WorkspaceContext::run()`,
`personKey` contraint par `^[0-9a-f]{64}$` (404 sinon, comme l. 41). Contrat OpenAPI à ajouter :
`docs/contrats/` n'a pas de fichier CRM fiche → nouveau `spec/` ou `docs/contrats/fiche-contact.yaml` (Q6).

| Méthode, chemin | Permission | Réponse (forme) |
|---|---|---|
| `GET /persons/{personKey}/timeline` (existant, étendu) | `companies.view` | inchangé + `fiche.canaux[]`, `fiche.etat_prospection`, `fiche.ecart: {le, motif}|null`, `fiche.efface: bool`, `fiche.envois[]` rempli (5 derniers). `data[]` = 1re page de la chronologie (compatibilité). |
| `GET /persons/{personKey}/chronologie?avant=<curseur>&par_page=50` | `companies.view` | `{data: EntreeChronologie[], suivant: string|null}` ; `EntreeChronologie = {id: string, genre, le (ISO Z), titre, etat?, campagne?, reponse_id?, texte_disponible: bool}` ; `par_page` ≤ 100. |
| `GET /persons/{personKey}/textes/{genre}/{id}` (`genre` ∈ `reponse`, `appel`, `note`) | `contacts.view_pii` | `{objet?, texte, le}` ; journalisé ; 404 si l'id n'appartient pas au contact ; 410 si effacé. Throttle `scraper-list`. |
| `GET /persons/{personKey}/canaux` | `companies.view` | `{canaux: [{canal, valeur (masquée selon PII), etat, motifs[]}], generique: {valeur, dernier_recours: true}|null}` |
| `POST /persons/{personKey}/canaux/{canal}/ecarter` | `companies.update` | 201 `{canal, etat: 'oppose'}` ; idempotent ; 409 si déjà opposé ; jamais de levée par l'API. |
| `POST /persons/{personKey}/notes` | `companies.update` | 201 `{id}` ; corps `{texte: string ≤ 5000}` ; `external_ref` anti double clic (modèle `appel()`). |
| Campagnes : `GET /envoi/campagnes…` (existant) | inchangé | `reponses_interessees` réel (dernier classement `interesse`). |

Ordre des routes : segments fixes (`chronologie`, `canaux`, `notes`, `textes`) déclarés près de l'existant l. 656-677 de `routes/api.php`. Chaque nouvelle route appelée par le frontend → régénérer `tests/Feature/NonRegression/instantanes/nr20-routes.json`.

Nouvelles classes (noms proposés) :
- `App\Crm\Fiche\ChronologieContact` — fusion paginée, lecture seule.
- `App\Crm\Fiche\EnvoisContact` — envois et réponses d'un contact (requête unique, index §4).
- `App\Crm\Fiche\CanauxContact` — façade sur `StatutOpposition` + `OppositionParCanal`.
- `App\Crm\Fiche\EtatProspection` — fonction pure (entrées → état), testable sans base.
- `App\Crm\Fiche\LectureTexte` — déchiffre + journalise, un seul point d'entrée.
- `App\Http\Controllers\Api\Crm\FicheContactController` — les nouvelles routes (évite de grossir `PersonTimelineController`, 424 l.).

---

## 4. Migrations (ajout seul)

Aucune nouvelle table de données métier n'est nécessaire (décision 1). Une seule migration d'INDEX,
`CREATE INDEX CONCURRENTLY IF NOT EXISTS` (modèle : migration `idx_envoi_inscriptions_contact_actif`), avec `down()` réel (NR-17) :

1. `idx_envoi_inscriptions_contact_hist ON envoi_inscriptions (workspace_id, contact_id, inscrite_le DESC)` — historique complet par contact.
2. `idx_envoi_inscriptions_personne_hist ON envoi_inscriptions (workspace_id, personne_id) WHERE personne_id IS NOT NULL`.
3. `idx_envoi_rep_class_contact ON envoi_reponses_classements (workspace_id, contact_id) WHERE contact_id IS NOT NULL`.
4. `idx_activities_person_chrono ON activities (workspace_id, person_key, occurred_at DESC, id DESC) WHERE person_key IS NOT NULL` — rend la pagination par curseur indexée.

Points :
- `activities.kind = 'note'` : vérifier s'il existe un CHECK sur `kind` ; si oui, l'élargir par une migration en ajout (nouvelle contrainte `NOT VALID` puis `VALIDATE`), sinon rien.
- Opposition par canal d'un contact CRM : réutiliser `opt_out` (portée `business`, empreinte de téléphone pour `appel`/`sms`) — à confirmer à l'audit ; si `opt_out` ne peut pas porter le canal, ajouter une colonne nullable `canal` (ajout seul) plutôt qu'une table.
- RLS : pas de table nouvelle → pas de policy nouvelle ; si une table devait apparaître, policy sur `app.current_workspace_id` + `SemeurTablesScopees::semer()`/`ORDRE` (+ `APPEND_SEUL`).
- Instantanés NR-07, NR-08, NR-17, NR-20 à régénérer (« Filet modifié : pourquoi » dans la PR).

---

## 5. Découpage en fiches de code (≤ 400 lignes, tests compris)

Graphe : `F1` → (`F2`, `F3`, `F4`, `F5`) ; `F6` indépendante ; `F7` après `F2`+`F3`+`F5` ; `F8` après `F7` + `F4` ; `F9` après `F7` + `F5`.

### F1 — Index de la fiche (migration seule) ~150 l.
- Fichiers autorisés : `backend/database/migrations/2026_12_2x_000100_fiche_contact_index.php`, `backend/tests/Feature/NonRegression/instantanes/*` (régénérés), `backend/tests/Feature/Crm/FicheContactIndexTest.php`.
- Tests rouges : les 4 index existent ; `EXPLAIN` d'une chronologie (contact seedé) passe par `idx_activities_person_chrono` ; aller-retour-aller (NR-17).
- Dépendances : aucune. Parallèle : `F6`.

### F2 — Envois et réponses d'un contact (service) ~350 l.
- Fichiers : `backend/app/Crm/Fiche/EnvoisContact.php`, `backend/tests/Feature/Crm/Fiche/EnvoisContactTest.php`.
- Tests rouges : un message `envoye` apparaît en `parti` ; `refuse` → `refuse` ; inscription arrêtée sans message → `annule` ; réponse rattachée par `id_injection` ET par `geste = 'fiche'` ; réponse d'un AUTRE espace invisible (RLS, connexion applicative) ; aucun champ `*_chiffre` ni texte en sortie ; repli générique marqué `dernier_recours`.
- Dépendances : `F1` (perf, pas fonctionnelle). Parallèle : `F3`, `F4`, `F5`.

### F3 — Chronologie unifiée paginée ~380 l.
- Fichiers : `backend/app/Crm/Fiche/ChronologieContact.php`, `backend/app/Http/Controllers/Api/Crm/FicheContactController.php` (méthode `chronologie`), `backend/routes/api.php` (1 ligne), `backend/tests/Feature/Crm/Fiche/ChronologieContactTest.php`.
- Tests rouges : tri par instant à travers les genres (cas du 25/10 02:30, D29-008) ; curseur stable à égalité d'instant ; `par_page > 100` refusé (422) ; vivier jamais mélangé sans appartenance ; `personKey` invalide → 404 ; sans `companies.view` → 403.
- Dépendances : `F2` (genres envoi/réponse injectables : la fiche peut partir avec un adaptateur vide puis brancher). Parallèle : `F4`, `F5`.

### F4 — Lecture d'un texte, journalisée ~250 l.
- Fichiers : `backend/app/Crm/Fiche/LectureTexte.php`, `FicheContactController.php` (méthode `texte`), `backend/routes/api.php`, `backend/tests/Feature/Crm/Fiche/LectureTexteTest.php`.
- Tests rouges : sans `contacts.view_pii` → 403 ET aucune ligne de journal ; avec → texte + exactement une ligne `fiche.texte_lu` sans le texte dedans ; id d'un autre contact → 404 ; contact effacé → 410 ; contact mis à l'écart → lecture permise (Q3) et journalisée.
- Dépendances : `F2` (rattachement réponse ↔ contact). Parallèle : `F5`.

### F5 — Canaux et mise à l'écart par canal ~380 l.
- Fichiers : `backend/app/Crm/Fiche/CanauxContact.php`, `FicheContactController.php` (`canaux`, `ecarter`), `backend/routes/api.php`, `backend/tests/Feature/Crm/Fiche/CanauxContactTest.php`.
- Tests rouges : STOP e-mail → `email` opposé, `appel` ouvert ; art. 21 → tous opposés ; erreur de lecture → `inconnu` traité comme opposé (échec fermé) ; `ecarter` n'efface aucune ligne (comptes avant/après) ; second `ecarter` → 409 ; valeur masquée sans PII ; aucune route de levée (test de source).
- Dépendances : `F1`. Parallèle : `F2`, `F3`, `F4`.

### F6 — `reponses_interessees` réel ~180 l.
- Fichiers : `backend/app/Envoi/Campagnes/CompteursCampagne.php`, `backend/app/Envoi/Campagnes/LectureCampagnes.php` (l. 135), `backend/tests/Feature/Envoi/CompteursCampagneInteresseesTest.php`.
- Tests rouges : une réponse classée `interesse` puis reclassée `refus` ne compte pas ; une annulation revient au classement précédent ; zéro sans séquence ; une requête pour toute la page (pas une par campagne).
- Dépendances : aucune. Parallèle : tout.

### F7 — Fiche : identité, entreprise, canaux, état de prospection (API) ~350 l.
- Fichiers : `backend/app/Crm/Fiche/EtatProspection.php`, `backend/app/Http/Controllers/Api/Crm/PersonTimelineController.php` (méthode `fiche()` : `envois` réel, `canaux`, `etat_prospection`, `ecart`, `efface` ; suppression du `return null` l. 116-118 au profit d'un bandeau), `backend/tests/Unit/Crm/EtatProspectionTest.php`, `backend/tests/Feature/Crm/Fiche/FicheTimelineTest.php`.
- Tests rouges : table de vérité de `EtatProspection` (7 états, priorités) ; entreprise `client` → `cliente` ; jamais de clé `montant`/`value_eur` dans la réponse ; contact mis à l'écart → fiche rendue, `ecart` rempli ; effacé → identité masquée. Garder `MasquageFicheDetailleeTest` vert.
- Dépendances : `F2`, `F5`.

### F8 — Écran : chronologie et lecture de texte ~380 l.
- Fichiers : `frontend/src/features/crm-console/PersonTimelinePage.tsx` (remplacer la liste l. 175 par un composant), `frontend/src/features/crm-console/fiche/ChronologieFiche.tsx`, `frontend/src/features/crm-console/fiche/LireTexte.tsx`, `frontend/src/features/crm-console/types.ts`, tests Vitest associés, `nr20-routes.json`.
- Tests rouges : « Lire » absent sans PII ; pagination « Voir plus » ; lien « Ouvrir dans les retours » vers `/envoi/reponses` ; aucun texte rendu avant clic.
- Dépendances : `F3`, `F4`.

### F9 — Écran : blocs identité/entreprise/canaux/état et actions ~380 l.
- Fichiers : `PersonTimelinePage.tsx` (`EtatDesMessages` l. 247-284, `PeutOnEcrire` l. 229-245, `ActionsFiche`), `frontend/src/features/crm-console/fiche/CanauxFiche.tsx`, `frontend/src/features/crm-console/fiche/EtatProspectionBadge.tsx`, `frontend/src/features/contacts/ajout-rapide/types.ts` (l. 130-170), tests Vitest, `nr20-routes.json`.
- Tests rouges : bandeau « mis à l'écart » ferme toutes les actions ; « Mettre ce canal à l'écart » demande confirmation et n'offre pas d'annulation ; aucun montant affiché ; charte bleue (tons existants, pas de couleur codée en dur hors jeton).
- Dépendances : `F7`, `F10`.

### F10 — Notes ~200 l.
- Fichiers : `backend/app/Http/Controllers/Api/Crm/ContactsGestesController.php` (méthode `note`, modèle `appel()`), `backend/routes/api.php`, `backend/tests/Feature/Crm/ContactsFicheGestesTest.php` (ajout de cas, aucun retrait).
- Tests rouges : double clic → une seule note ; texte > 5000 → 422 ; contact mis à l'écart → 409 ; note visible en chronologie sans texte, texte via `F4`.
- Dépendances : aucune (CHECK `kind` à vérifier, §4). Parallèle : `F2`-`F6`.

Lots pouvant partir le même jour : `F1`, `F6`, `F10` ; puis `F2`, `F5` ; puis `F3`, `F4` ; puis `F7` ; puis `F8`, `F9`.

---

## 6. Risques et points à faire auditer

### Données personnelles
- Le texte des réponses, des comptes rendus d'appel et des notes est une donnée personnelle : jamais dans la chronologie, seulement via `LectureTexte` (un seul point de déchiffrement côté fiche). **Audit** : aucun autre `Crypt::decryptString` ajouté hors `ServiceReponses` et `LectureTexte`.
- Masquer à la source (service) et non par post-traitement (risque actuel l. 98-101 : un champ ajouté plus tard échappe au masquage). **Audit** : test qui parcourt récursivement la réponse sans PII et refuse toute chaîne contenant `@` ou un numéro E.164.
- Journal : `AuditLogger` écrit dans `business_events`. **Audit** : vérifier RLS, ajout seul et durée de conservation de `business_events` ; le journal ne contient jamais le texte lu.
- Mise à l'écart : aucune suppression ; aucune route de levée d'opposition. Effacement : masquage, `410` sur les textes.

### Cloisonnement par espace
- Toutes les lectures dans `WorkspaceContext::run()` ; tests RLS via la connexion applicative (rôle propriétaire SUPERUSER, cf. `tests/Feature/RlsTest.php`).
- Le vivier ne fuit qu'un booléen (comportement actuel) ; la nouvelle chronologie ne lit le vivier que si `ConsoleAccess::isMemberOf()`.
- Jointure `envoi_evenements` ↔ `envoi_messages` par `id_injection` : toujours avec `workspace_id` des deux côtés.

### Performances (500 000 fiches)
- Requêtes par contact uniquement, toutes indexées (§4) ; aucun `count(*)` global sur la fiche.
- Pagination par curseur `(occurred_at, id)` à la place du `limit 200` + tri PHP.
- Une requête par genre et par page (≤ 7), fusion en mémoire sur ≤ 7 × 50 lignes.
- `StatutOpposition` en lot (déjà une requête par source).
- **Audit** : `EXPLAIN (ANALYZE, BUFFERS)` sur un jeu de 500 000 contacts (`load-tests/`) pour la chronologie et les canaux ; cible < 150 ms au 95e centile.

---

## 7. Questions pour le responsable du projet

- Q1. La fiche « lettre et guide » (`PersonneDetailPage`, table `personnes`) doit-elle fusionner dans cette fiche (un seul endroit) ou rester à part ?
- Q2. Lire le texte d'une réponse depuis la fiche : `contacts.view_pii` suffit-il, ou faut-il `users.manage` comme l'écran des retours ?
- Q3. Un contact mis à l'écart : ses textes restent-ils lisibles (journalisés) ou deviennent-ils masqués comme un effacé ?
- Q4. Durée de conservation du journal des lectures de texte (`business_events`) ?
- Q5. « Première demande » : une réponse classée `question` compte-t-elle, ou seulement `interesse` et le rendez-vous ?
- Q6. Où ranger le contrat d'API de la fiche : nouveau `docs/contrats/fiche-contact.yaml` ou un fichier existant ?
- Q7. Le canal `lettre` (abonnement) doit-il pouvoir être mis à l'écart depuis la fiche, ou seulement lu ?
- Q8. Les étapes `devis`/`gagne` et le champ `montant` de `AffairesController` : les masquer seulement sur la fiche, ou les retirer de l'écran des affaires dans un lot suivant ?
