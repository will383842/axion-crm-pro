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
| Fiche mise à l'écart | même fichier | 115-118, 119-126 | Si `contacts.metadata ? 'mis_a_l_ecart_le'`, la fiche rend `null` : l'écran n'affiche plus rien (contraire à « mise à l'écart, jamais de disparition »). Retirer ce `return null` NE SUFFIT PAS : `MiseAEcart::contacts()` pose aussi `deleted_at`, et le SELECT principal (l. 119-126) ne prend que `deleted_at IS NULL OR metadata ? 'retire_console_le'`. Il faut aussi élargir ce SELECT (correction 2, fiche F7). |
| Droit d'écrire | même fichier | 131-136, 155-157 | `StatutOpposition::pourLignes()` en échec fermé ; un seul verdict, **pas de détail par canal**. |
| Coordonnées | même fichier | 149, 98-101 | `fiche.email` est DÉJÀ masqué à la source (l. 149). Seuls `subjects` et `data` passent par le post-traitement `MasquageCoordonnees::masquerTableauSiRequis()` (l. 98-101) : risque d'oubli pour un champ ajouté plus tard dans ces deux blocs. |
| Activités | même fichier | 208-235 | Lecture brute de `activities` (`kind`, `title`) : appels (`kind = 'call'`), tâches (`task`), changements d'étape (`stage_changed`). Pas de notes dédiées. |
| CHECK sur `kind` | `backend/database/migrations/2026_10_25_000010_synchro_dossier_client.php`, `2026_10_25_000020_…` | — | `activities_kind_check` est reconstruit à partir de `Taxonomy::ACTIVITY_KINDS` (posé `NOT VALID` dans `000010`, puis `VALIDATE` hors transaction dans `000020`). `note` n'est PAS dans la liste : ajouter une note demande `Taxonomy.php` + deux migrations (fiche F10). |
| Texte des appels | `ContactsGestesController::appel()` | 213-270 | Le compte rendu d'appel est stocké EN CLAIR dans `activities.content`. Les notes le seraient aussi. Seules les réponses (`envoi_reponses`) sont chiffrées. Le titre d'un rappel (`rappel_note`, saisie libre) est déjà exposé dans la chronologie. |
| Appel / rappel | `backend/app/Http/Controllers/Api/Crm/ContactsGestesController.php` | 213-270 | `appel()` et `rappel()` écrivent dans `activities` (anti double clic par `external_ref`). |
| Routes fiche | `backend/routes/api.php` | 656-657, 677 | `POST /crm/persons/{personKey}/appels|rappel` (`companies.update`), `GET /crm/persons/{personKey}/timeline` (`companies.view`), groupe `crm-console`. |
| Réponses intéressées | `backend/app/Envoi/Campagnes/LectureCampagnes.php` | 135 | `'reponses_interessees' => 0` en dur dans `exposer()`. Aussi `par_boite[].reponses = 0` (l. 78) et `derniers_evenements = []` (l. 86), hors lot 3. |
| Compteurs campagne | `backend/app/Envoi/Campagnes/CompteursCampagne.php` | 55-90 | `reponses` vient de `envoi_inscriptions_evenements.evenement = 'reponse'` ; aucun lien vers le classement `interesse`. |
| Réponses | `backend/app/Envoi/Reponses/ServiceReponses.php` | 37-56, 142-160 | Requête `BASE` : dernier geste `classement` OU `annulation` par réponse ; une `annulation` revient au classement précédent (`CASE WHEN c.geste = 'annulation' …`, l. 39-40) ; rattachement `geste = 'fiche'` → `contact_id`. `lire()` déchiffre expéditeur, objet, extrait (`Crypt::decryptString`) **sans journal de lecture**. `lister()` n'a PAS de filtre par contact. |
| Rattachement réponse ↔ envoi | `backend/app/Envoi/Reponses/EffetsClassement.php` | 93-94 | `id_injection` vient de `envoi_evenements.id_injection`, SINON de `envoi_rattachements` (`evenement_id` → `id_injection`, dernière ligne). `envoi_messages.id_injection` est en TEXT, `envoi_evenements.id_injection` en UUID (index `2026_12_05_000210`, `2026_12_09_000100`). |
| Routes réponses | `backend/routes/envoi/reponses.php` | 6-17 | Lecture `users.manage`, gestes `workspaces.manage`. Écran `/envoi/reponses` gardé par `gardeEnvoi` (`users.manage`) dans `routeTree.tsx` l. 481. |
| Registre d'opposition | `backend/app/Envoi/Conformite/RegistreOppositionManuel.php`, `backend/routes/envoi/conformite.php` | 58, 170 ; 32 | `envoi_oppositions_registre`, portée `adresse` (e-mail) ; inscription sous `workspaces.manage` ; prévient le site par `OppositionSortante` (source `registre_manuel`). |
| Oppositions (adresse) | `backend/app/Crm/Opposition/StatutOpposition.php` | 9-24 | Sources : `envoi_oppositions`, `opt_out` (business, lettre, reseau), `rgpd_requests`, `email_suppressions`, `envoi_oppositions_registre`, `personnes.opposition_at`. Sortie `opposee` + `motifs`. |
| Oppositions (canal) | `backend/app/Crm/Collecte/OppositionParCanal.php` | 32, 54, 74, 139 | `CANAUX = ['email','sms','appel']`. Pour un contact CRM, le seul stockage est `envoi_oppositions_registre` : portée `adresse` (e-mail) ou `telephone` (`inscrireTelephone()`, l. 54), et `canauxOpposes()` ferme `appel` ET `sms` ENSEMBLE pour un téléphone. Le registre vraiment « par canal » (`commerciaux_collectes_oppositions_canaux`) ne vaut que pour les commerciaux collectés. `opt_out` ne porte pas de canal. |
| Lettre et réseau | `StatutOpposition.php` l. 27-28, 96-104 ; `MiseAEcart::personnes()` | — | `lettre` : `opt_out` portée `lettre` + `abonnements` (`motif_desabonnement`). `reseau` : `opt_out` portée `reseau`. |
| Mise à l'écart / effacement | `backend/app/Crm/Rgpd/MiseAEcart.php` | 22-63 | Rien n'est supprimé. Contacts : corbeille douce `deleted_at` + `metadata.mis_a_l_ecart_le` + `metadata.motif`. L'EFFACEMENT (art. 17) passe par le MÊME geste, avec `motif = 'demande_effacement'` (`SiteGdprService::MOTIF` l. 88, `GdprErasureService` l. 103-113) ; personnes : `opposition_motif = 'demande_effacement'`, ou `'opposition_puis_effacement'` si elle s'était opposée avant. `EffacementCoordonneesFiches::effacer()` est INTERDIT (lève une exception) : il ne fait que relever. |
| Masquage | `backend/app/Support/MasquageCoordonnees.php` | 43 | `PERMISSION = 'contacts.view_pii'`. |
| Journal | `backend/app/Support/AuditLogger.php` | 39-46 | `AuditLogger::log($action, $context)` → `business_events`. AVALE les erreurs et rend `false`. `business_events` a une RLS mais AUCUN trigger « ajout seul », contrairement à `audit_logs` (chaîné, `AuditHashChain::record()`). |
| Droit `contacts.view_pii` | `2026_11_09_000010_permission_rgpd_view_pii.php` | en-tête | Détenu par `operator`. |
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
`ConsoleV2Test.php`, `PersonnesConsoleTest.php`, `backend/tests/Feature/MasquageFicheDetailleeTest.php` (dans `tests/Feature/`, pas `Crm/`),
`FichesProtegeesTest.php`, `FichesProtegeesSousRlsTest.php`, `tests/Feature/Auth/EffacementDouxAgent35Test.php`, filet NR (NR-06 export, NR-17 migrations, NR-20 routes),
`backend/tests/Feature/GardesPermissionsRoutesTest.php` (il recense les routes par le routeur : AUCUNE fiche ne le modifie, il suffit que chaque nouvelle route porte `permission:`).

---

## 2. Fiche cible, bloc par bloc

Une seule page : `/console/personnes/$personKey`. Chaque bloc lit UNE source ; rien n'est recopié.

### 2.1 Identité
- Prénom, nom, fonction (`contacts.role`), provenance (`discovery_source`), étiquette « Proposé par un apporteur » si présente.
- Source : `contacts`. Un même `person_key` peut avoir PLUSIEURS lignes `contacts` (plusieurs entreprises) : l'identité affichée vient de la plus récente (non retirée d'abord, puis retirée, puis mise à l'écart : SELECT l. 119-126 élargi aux lignes `metadata ? 'mis_a_l_ecart_le'`), mais la chronologie (§2.4) et les canaux (§2.3) AGRÈGENT tous les `contact_id` du `person_key`.
- État RGPD, une seule règle (lue sur toutes les lignes du `person_key`) :
  - `efface` = une ligne porte `metadata->>'motif' = 'demande_effacement'` (constante à créer : `MiseAEcart::MOTIF_EFFACEMENT`, égale à `SiteGdprService::MOTIF` et au littéral de `GdprErasureService`) ;
  - `ecart` = une ligne porte `metadata ? 'mis_a_l_ecart_le'` avec un autre motif → `{le, motif}` ;
  - `efface` l'emporte sur `ecart`.
- Si mis à l'écart : bandeau « Mis à l'écart le … », identité visible, **toutes les actions fermées**.
- Si effacé : identité remplacée par « Personne effacée » (masquage, la ligne existe toujours), textes refusés en 410.
- Indicateur « existe aussi dans le vivier » : booléen seul (comportement actuel, l. 85-90), aucun contenu.

### 2.2 Entreprise
- Dénomination, SIREN, étape (`companies.lifecycle_stage`), lien vers `/companies/$companyId`.
- « Cliente » uniquement si `lifecycle_stage = 'client'` (posé à la première facture par `DossierClientIngest`) ; la fiche ne pose jamais cette étape.
- Aucun montant, aucune affaire chiffrée.

### 2.3 Coordonnées et oppositions par canal
Une ligne par canal : `email`, `appel`, `sms`, `lettre` (abonnement), `reseau` (lettre du réseau, lecture seule).
- Valeur : masquée sans `contacts.view_pii`, masquage fait À LA SOURCE dans le service (comme `fiche.email` l. 149 aujourd'hui).
- État : `ouvert` / `oppose` (motifs `stop`, `art21`, `liste_refus`, `registre`) / `inconnu` (échec fermé = traité comme opposé).
- Agrégat : tous les `contact_id` du `person_key` (une opposition sur l'adresse d'une ligne vaut pour la personne).
- Sources, une par canal (aucune nouvelle table) :

| Canal | Source lue | Granularité réelle |
|---|---|---|
| `email` | `StatutOpposition::pourLignes()` (dont `envoi_oppositions_registre` portée `adresse`) | adresse |
| `appel` | `envoi_oppositions_registre` portée `telephone` via `OppositionParCanal::canauxOpposes()` | téléphone : `appel` ET `sms` ensemble |
| `sms` | même source que `appel` | idem, PAS de `sms` seul |
| `lettre` | `opt_out` portée `lettre` + `abonnements.motif_desabonnement` | adresse |
| `reseau` | `opt_out` portée `reseau` | adresse, lecture seule |

- `opt_out` ne porte pas de canal : il n'est jamais utilisé pour distinguer `appel` de `sms`.
- Adresse générique de l'entreprise : affichée à part, libellé « dernier recours, avec désinscription », jamais proposée comme coordonnée du contact.
- Geste « Mettre à l'écart » (jamais « supprimer »), sans retour arrière depuis l'écran, limité à la granularité RÉELLE :
  - `email` → `RegistreOppositionManuel::inscrire()` portée `adresse` (prévient le site par `OppositionSortante`, source `registre_manuel`, lot L5) ;
  - « téléphone (appel et SMS) » → `OppositionParCanal::inscrireTelephone()` : l'écran le dit en toutes lettres, un seul bouton pour les deux ;
  - `sms` seul, `appel` seul, `lettre` : **ESCALADE E1** (stockage nouveau ou non, lié à Q7). Rien n'est codé tant qu'elle n'est pas tranchée.
- Permission du geste : `workspaces.manage`, ALIGNÉE sur l'inscription au registre (`routes/envoi/conformite.php` l. 32), car le geste est irréversible depuis l'API. (Le plan précédent disait `companies.update` : retiré.)
- Effets en aval :
  - propagation vers le site : OUI pour l'e-mail (déjà faite par `RegistreOppositionManuel`, ligne `crm_outbound_events`) ; NON pour le téléphone (`inscrireTelephone()` n'émet rien aujourd'hui, comportement inchangé, écrit dans la fiche F5) ;
  - demandes de retrait des messages déjà en file (C3-3, `EnvoiRetraitsDemandes`) : NON déclenchées par ce geste (aucun appel existant depuis le registre manuel). F5 ajoute un test qui prouve qu'un message `reserve` d'un contact mis à l'écart n'est pas envoyé (garde au moment de l'envoi, échec fermé). Si ce test ne peut pas passer sans retrait : ESCALADE E3, rien n'est codé de plus.

### 2.4 Chronologie unifiée
Un seul fil trié par instant (règle D29-008 conservée), paginé par curseur, sur TOUS les `contact_id` du `person_key` et sur la `personne_id` de même `person_key` (`personnes.person_key`, unique par espace). Genres :

| Genre | Source | Contenu exposé sans clic |
|---|---|---|
| `envoi` | `envoi_messages` via `envoi_inscriptions.contact_id` (population `contacts`) OU `envoi_inscriptions.personne_id` (population `personnes`, `contact_id` NULL) | étape (1-3), état (`en_file`/`parti`/`refuse`/`annule`), campagne (nom), date. Jamais le corps. |
| `reponse` | `envoi_reponses` rattachée par l'un des TROIS chemins : `envoi_evenements.id_injection`, `envoi_rattachements` (`evenement_id` → `id_injection`, dernière ligne), ou `envoi_reponses_classements.geste = 'fiche'` (`contact_id`) | date, classement courant (règle `CASE … annulation` de `ServiceReponses::BASE`, reprise telle quelle), lien vers l'écran des retours (§2.6). **Objet et extrait : NON** (§2.4.1). |
| `rebond` / `opposition` | `envoi_inscriptions_evenements` | type, date. |
| `appel` | `activities.kind = 'call'` | date, auteur ; compte rendu à la demande. |
| `note` | `activities.kind = 'note'` (nouveau genre, F10) | date, auteur ; texte à la demande. |
| `tache` | `activities.kind = 'task'` | échéance, fait/non fait ; titre de rappel (`rappel_note`) déjà exposé aujourd'hui, inchangé. |
| `etat` | `activities.kind = 'stage_changed'` + mise à l'écart + retrait/restauration | ancien → nouvel état. |

Jointure `envoi_messages.id_injection` (TEXT) ↔ `envoi_evenements.id_injection` (UUID) : cast EXPLICITE du côté UUID vers TEXT (`e.id_injection::text = m.id_injection`), jamais l'inverse, pour garder l'index texte de `envoi_messages` (`2026_12_05_000210`) ; le côté `envoi_evenements` est lu par `id` (index `2026_12_09_000100`). Toujours avec `workspace_id` des deux côtés.

#### 2.4.1 Lecture d'un texte
« Lire » appelle une route dédiée. Ce que la route rend :
- `reponse` : objet et extrait, stockés CHIFFRÉS (`envoi_reponses`), déchiffrés par `LectureTexte` ;
- `appel` et `note` : `activities.content`, stocké EN CLAIR (rien à déchiffrer ; la route ne fait que le LIRE et journaliser). Le mot « déchiffre » ne vaut que pour les réponses.
- **ESCALADE E2** : chiffrer `activities.content` (comptes rendus d'appel et notes) au repos ? Décision production/juridique, hors lot 3. Le lot 3 n'aggrave pas l'existant : la note est rangée comme l'appel.

Règles :
- Permissions (en attendant l'arbitrage Q2) : `reponse` exige `users.manage` ET `contacts.view_pii` (sinon on ouvrirait aux opérateurs des textes réservés aujourd'hui à `users.manage`) ; `appel` et `note` exigent `contacts.view_pii`.
- Journal : UNE ligne par lecture (qui, quoi, quand ; jamais le texte). Le journal FERME en cas d'échec : si l'écriture du journal échoue (`AuditLogger::log()` rend `false`, ou exception), la route rend 503 et AUCUN texte.
- Où journaliser (Q9) : recommandation `audit_logs` via `AuditHashChain::record()` (chaîné, ajout seul), plutôt que `business_events` (RLS mais aucun trigger ajout seul). `LectureTexte` passe par UN SEUL point d'écriture (`JournalLectures`), pour que la réponse à Q9 ne change qu'une ligne.
- 404 si l'id n'appartient à aucun `contact_id` du `person_key` ; 410 si la personne est effacée ; 410 `{raison: 'texte_non_conserve'}` si `envoi_reponses.conserver_jusqu_au` est dépassé ou si le texte a été purgé (champ chiffré NULL).

### 2.5 État de prospection (dérivé, jamais stocké)
Calculé à la lecture, ordre de priorité :
`efface` > `ecarte` (mise à l'écart, ou opposition sur tous les canaux) > `cliente` (entreprise `client`) > `demande` (première demande reçue : réponse classée `interesse` ou `question` selon Q5, ou affaire au moins `rendez_vous`) > `repondu` > `contacte` (au moins un message `envoye`) > `en_file` (inscription active) > `a_contacter`.
Les étapes `devis`/`gagne` et les montants restent hors fiche (décision 2).

### 2.6 Actions
- Noter un appel, planifier un rappel (existant), **ajouter une note** (nouveau, F10).
- Mettre à l'écart l'e-mail, ou le téléphone (appel et SMS ensemble) (§2.3, `workspaces.manage`).
- Lien « Ouvrir l'écran des retours filtré sur ce contact » : demande un filtre `contact_id` côté API et un paramètre de recherche côté route (fiche F11) ; le lien est CACHÉ sans `users.manage` (l'écran est gardé par `gardeEnvoi`). Aucun classement depuis la fiche.
- Modifier, retirer, restaurer (existant, `ContactsGestesController`).
- Aucune action « envoyer » : `ENVOI_REEL_ACTIF=false`, et l'inscription en campagne se fait depuis les campagnes.

Notes et gestes selon l'état :
- Aujourd'hui `contactPourGeste()` rend `null` → **404** (et non 409) pour un contact écarté OU opposé (une seule opposition e-mail suffit). Les routes existantes `appels`/`rappel` restent ainsi (hors lot).
- Note (nouvelle route) : proposition, en attendant Q10 : PERMISE sur un contact opposé (une note interne n'est pas un contact sortant) ; REFUSÉE en **409** `{raison: 'ecarte'|'efface'}` sur un contact mis à l'écart ou effacé ; 404 seulement si le `person_key` n'existe pas. F10 n'utilise donc PAS `contactPourGeste()` pour la note, mais un résolveur qui distingue ces cas.

---

## 3. Contrat d'API

Toutes sous `api/v1/crm`, groupe `crm-console`, contexte d'espace business via `WorkspaceContext::run()`,
`personKey` contraint par `^[0-9a-f]{64}$` (404 sinon, comme l. 41).
Contrat OpenAPI (Q6 résolue par le dépôt) : les contrats vivent dans `backend/openapi/` (ex. `backend/openapi/envoi/reponses.yaml`) ; `docs/contrats/` ne contient que du Markdown. Nouveau fichier : `backend/openapi/crm/fiche-contact.yaml`, créé par la première fiche qui ajoute une route (F3) et complété par F4, F5, F10.

| Méthode, chemin | Permission | Réponse (forme) |
|---|---|---|
| `GET /persons/{personKey}/timeline` (existant, étendu) | `companies.view` | inchangé + `fiche.canaux[]`, `fiche.etat_telephone` (`ouvert`, `oppose`, `inconnu` : l'appel et le rappel ne sont acceptés que sur `ouvert`), `fiche.motif_telephone` (`personne` : elle a refusé ; `numero` : seul ce numéro est opposé), `fiche.etat_prospection`, `fiche.ecart: {le, motif}|null`, `fiche.efface: bool`, `fiche.envois[]` rempli (5 derniers). Fiche rendue aussi si mise à l'écart. `data[]` = 1re page de la chronologie (compatibilité). |
| `GET /persons/{personKey}/chronologie?avant=<curseur>&par_page=50` | `companies.view` | `{data: EntreeChronologie[], suivant: string|null}` ; `EntreeChronologie = {id: string, genre, le (ISO Z), titre, etat?, campagne?, reponse_id?, texte_disponible: bool}` ; `par_page` ≤ 100. |
| `GET /persons/{personKey}/textes/reponse/{id}` | `users.manage` ET `contacts.view_pii` (deux middlewares `permission:`) | `{objet, texte, le}` ; journalisé, 503 si le journal échoue ; 404 / 410 (§2.4.1). Throttle `fiche-texte`. |
| `GET /persons/{personKey}/textes/{genre}/{id}` (`genre` ∈ `appel`, `note`) | `contacts.view_pii` | `{texte, le}` ; mêmes règles. Throttle `fiche-texte`. |
| `GET /persons/{personKey}/canaux` | `companies.view` | `{canaux: [{canal, valeur (masquée selon PII), etat, motifs[], ecartable: 'email'|'telephone'|null}], generique: {valeur, dernier_recours: true}|null}` |
| `POST /persons/{personKey}/canaux/{cible}/ecarter` (`cible` ∈ `email`, `telephone`) | `workspaces.manage` | 201 `{cible, canaux: [...], etat: 'oppose'}` ; 409 si déjà opposé ; jamais de levée par l'API. |
| `POST /persons/{personKey}/notes` | `companies.update` | 201 `{id}` ; corps `{texte: string ≤ 5000}` ; `external_ref` anti double clic (modèle `appel()`) ; 409 si écarté/effacé (§2.6). |
| `GET /envoi/reponses?contact_id=<id>` (existant, étendu, F11) | `users.manage` (inchangé) | même forme ; filtre sur les trois chemins de rattachement (§2.4). |
| Campagnes : `GET /envoi/campagnes…` (existant) | inchangé | `reponses_interessees` réel (dernier classement `interesse`, règle `annulation` comprise). |

Limiteur : un limiteur DÉDIÉ `fiche-texte` (ex. 30/min par utilisateur) plutôt que `scraper-list` (limiteur de collecte) ; il se déclare dans `backend/app/Providers/RouteServiceProvider.php`, fichier listé dans F4.

Nouvelles classes (noms proposés) — UN contrôleur par fiche, pour qu'aucune fiche ne crée un fichier qu'une autre modifie :
- `App\Crm\Fiche\ChronologieContact` + `App\Http\Controllers\Api\Crm\FicheChronologieController` (F3).
- `App\Crm\Fiche\EnvoisContact` — envois et réponses d'un contact, trois chemins de rattachement (F2).
- `App\Crm\Fiche\LectureTexte` + `App\Crm\Fiche\JournalLectures` + `FicheTexteController` (F4).
- `App\Crm\Fiche\CanauxContact` + `FicheCanauxController` (F5).
- `App\Crm\Fiche\EtatProspection` — fonction pure (entrées → état), testable sans base (F7).

---

## 4. Migrations (ajout seul)

Aucune nouvelle table de données métier (décision 1). Deux fiches seulement ont une migration :

**F1 — index.** Patron EXACT de `2026_12_04_000040_envoi_inscriptions_contact_actif_index.php` :
`CONCURRENTLY` seulement si `DB::transactionLevel() === 0`, sinon sans (le test NR-17 tourne dans la transaction de `RefreshDatabase`) ; nettoyage d'un index resté INVALIDE avant de le recréer ; `down()` réel (`DROP INDEX IF EXISTS`), donc conforme à la règle 1 de NR-17 sans toucher `Nr17MigrationsTest.php`.
1. `idx_envoi_inscriptions_contact_hist ON envoi_inscriptions (workspace_id, contact_id, inscrite_le DESC)`.
2. `idx_envoi_inscriptions_personne_hist ON envoi_inscriptions (workspace_id, personne_id) WHERE personne_id IS NOT NULL`.
3. `idx_envoi_rep_class_contact ON envoi_reponses_classements (workspace_id, contact_id) WHERE contact_id IS NOT NULL`.
4. `idx_activities_person_chrono ON activities (workspace_id, person_key, occurred_at DESC, id DESC) WHERE person_key IS NOT NULL`.

Un index ne modifie ni NR-07 (tâches planifiées) ni NR-08 (tâches sous RLS) : AUCUN instantané n'est régénéré par F1.

**F10 — `note` dans `activities_kind_check`.** Le CHECK existe (`2026_10_25_000010`/`000020`). Donc :
- ajouter `'note'` à `Taxonomy::ACTIVITY_KINDS` ;
- migration A : reconstruit `activities_kind_check` depuis `Taxonomy::ACTIVITY_KINDS`, posé `NOT VALID` ;
- migration B : `VALIDATE CONSTRAINT` hors transaction (`$withinTransaction = false`) ;
- `down()` INERTE par conception (revenir à l'ancienne liste échouerait ou obligerait à toucher des lignes `note`) : les deux fichiers sont ajoutés à `NR17_RETOUR_INERTE_VOULU` (`tests/Feature/NonRegression/Nr17MigrationsTest.php`), avec « Filet modifié : pourquoi » ; `up()` rejouable deux fois (exigence de cette liste).

Autres points :
- Opposition par canal : AUCUNE colonne ajoutée dans ce lot (ESCALADE E1).
- RLS : pas de table nouvelle → pas de policy nouvelle.
- NR-20 (`nr20-routes.json`) : figé « au moins » côté backend, donc ajouter une route n'oblige pas à le régénérer ; mais la garde frontend (`frontend/tests/non-regression/routes.test.ts`) l'exige dès qu'un écran appelle la route. Il est régénéré par F8 puis par F9 (en série), et par AUCUNE autre fiche.

---

## 5. Graphe et ordre de lancement

Graphe UNIQUE (les fiches §8 disent la même chose) :

| Fiche | Attend (fusionnées) | Raison |
|---|---|---|
| F1, F2, F6, F10, F11 | — | aucun fichier commun : vague 1, en parallèle |
| F3 | F2, F10 | service F2 ; `routes/api.php` |
| F4 | F3 | `routes/api.php`, contrat OpenAPI |
| F5 | F4 | `routes/api.php`, contrat OpenAPI |
| F7 | F2, F5 | services lus par la fiche |
| F8 | F3, F4, F11 | routes appelées ; filtre des retours |
| F9 | F7, F8, F10 | `PersonTimelinePage.tsx`, `nr20-routes.json` ; routes appelées |

F1 n'est qu'un gain de performance : aucune fiche ne l'attend.

- Vague 1, en parallèle (aucun fichier commun) : `F1`, `F2`, `F6`, `F10`, `F11`.
- Puis `F3` (après `F2` et `F10` : `F10` touche `routes/api.php` à côté des routes `appels`/`rappel`, `F3` à côté de `timeline`).
- Puis `F4` (après `F3`), puis `F5` (après `F4`) : les trois ajoutent des lignes contiguës dans `routes/api.php` près de l. 677, donc EN SÉRIE, chacune repartant de `main` après la fusion de la précédente.
- Puis `F7` (après `F2` et `F5`).
- Puis `F8` (après `F3`, `F4`, `F11`), puis `F9` (après `F7`, `F8`, `F10`) : `F8` et `F9` touchent `PersonTimelinePage.tsx` et `nr20-routes.json`, donc EN SÉRIE.
- `routeTree.tsx` n'est touché que par `F11`. `GardesPermissionsRoutesTest.php` n'est touché par AUCUNE fiche.

---

## 6. Risques et points à faire auditer

### Données personnelles
- Le texte des réponses, des comptes rendus d'appel et des notes est une donnée personnelle : jamais dans la chronologie, seulement via `LectureTexte`. Seules les réponses sont chiffrées ; appels et notes sont en clair (E2). **Audit** : aucun autre `Crypt::decryptString` ajouté hors `ServiceReponses` et `LectureTexte`.
- Masquer à la source (service), pas par post-traitement (risque actuel limité à `subjects` et `data`, l. 98-101). **Audit** : test qui parcourt récursivement la réponse sans PII et refuse toute chaîne contenant `@` ou un numéro E.164.
- Journal fermé en cas d'échec (503) ; destination tranchée par Q9 ; jamais le texte lu dans le journal.
- Mise à l'écart : aucune suppression ; aucune route de levée d'opposition. Effacement : masquage, `410` sur les textes.
- Export RGPD (art. 15, NR-06) : le nouveau `kind = 'note'` doit sortir dans l'export (`activities` est déjà exportée par ligne ; F10 ajoute un cas à son propre test qui le prouve, sans toucher `Nr06ExportRgpdTest.php` ni ses instantanés).

### Cloisonnement par espace
- Toutes les lectures dans `WorkspaceContext::run()` ; tests RLS via la connexion applicative (rôle propriétaire SUPERUSER, cf. `tests/Feature/RlsTest.php`).
- Le vivier ne fuit qu'un booléen ; la chronologie ne lit le vivier que si `ConsoleAccess::isMemberOf()`.
- Jointures par `id_injection` : `workspace_id` des deux côtés, cast explicite (§2.4).

### Performances (500 000 fiches)
- Requêtes par contact uniquement, toutes indexées (§4) ; aucun `count(*)` global sur la fiche.
- Pagination par curseur `(occurred_at, id)` à la place du `limit 200` + tri PHP.
- Une requête par genre et par page (≤ 7), fusion en mémoire sur ≤ 7 × 50 lignes.
- **Audit** : `EXPLAIN (ANALYZE, BUFFERS)` sur un jeu de 500 000 contacts (`load-tests/`) pour la chronologie et les canaux ; cible < 150 ms au 95e centile. (Pas d'`EXPLAIN` dans les tests unitaires : instable sur une petite base.)

---

## 7. Questions et escalades pour le responsable du projet

- Q1. La fiche « lettre et guide » (`PersonneDetailPage`, table `personnes`) doit-elle fusionner dans cette fiche ou rester à part ? (Le lot 3 lit déjà les inscriptions `personnes` par `person_key`, §2.4.)
- Q2. Lire le texte d'une réponse depuis la fiche : en attendant, `users.manage` ET `contacts.view_pii` (§2.4.1). Faut-il assouplir ?
- Q3. Un contact mis à l'écart : ses textes restent-ils lisibles (journalisés) ? (Proposition : oui ; effacé : non, 410.)
- Q4. Durée de conservation du journal des lectures de texte ?
- Q5. « Première demande » : une réponse classée `question` compte-t-elle ?
- Q6. Résolue par le dépôt : `backend/openapi/crm/fiche-contact.yaml`.
- Q7. Le canal `lettre` doit-il pouvoir être mis à l'écart depuis la fiche, ou seulement lu ? (Lié à E1.)
- Q8. `devis`/`gagne` et `montant` de `AffairesController` : masqués seulement sur la fiche, ou retirés de l'écran des affaires plus tard ?
- Q9. Journal des lectures de texte : `audit_logs` (chaîné, ajout seul, recommandé) ou `business_events` (sans trigger ajout seul) ?
- Q10. Note interne sur un contact OPPOSÉ : permise (proposition) ? Et code d'erreur sur un contact écarté : 409 (proposition, nouvelle route) en gardant 404 sur les routes existantes ?
- **ESCALADE E1** — Opposition `sms` seul / `appel` seul / `lettre` pour un contact CRM : aucun stockage ne le permet aujourd'hui (registre par téléphone = appel + SMS ensemble). Créer un stockage (ajout seul) ou garder la granularité actuelle ?
- **ESCALADE E2** — Chiffrer au repos `activities.content` (comptes rendus d'appel, notes) ?
- **ESCALADE E3** — (seulement si le test de F5 l'exige) déclencher une demande de retrait C3-3 quand un contact est mis à l'écart alors qu'un message est en file.

---

## 8. Fiches de code

Règles communes à TOUTES les fiches : branche créée depuis `main` (jamais sur une autre PR) ; ≤ 400 lignes tests compris ; seuls les fichiers listés sont touchés ; tests ROUGES d'abord ; aucune suppression de test ; migrations en ajout seul ; `ENVOI_REEL_ACTIF=false` ; ne PAS toucher `GardesPermissionsRoutesTest.php` (chaque route porte `permission:`) ; aucun instantané hors ceux nommés.

### F1 — Index de la fiche contact (migration seule)
- Branche : `crm2/lot3-f1-index-fiche` · Taille visée : ~120 lignes.
- Fichiers autorisés : `backend/database/migrations/2026_12_2x_000100_fiche_contact_index.php`, `backend/tests/Feature/Crm/FicheContactIndexTest.php`.
- Tests rouges : les 4 index existent ET leur définition (`pg_indexes.indexdef` : colonnes, ordre `DESC`, prédicat `WHERE`) est celle attendue ; la migration rejouée ne casse pas (`IF NOT EXISTS`) ; un index invalide laissé par un `CONCURRENTLY` interrompu est nettoyé puis recréé. Pas de test `EXPLAIN`.
- Dépendances : aucune.
- Migration : OUI (index seuls, `down()` réel ; aucun instantané).

### F2 — Envois et réponses d'un contact (service, sans route)
- Branche : `crm2/lot3-f2-envois-contact` · ~350 lignes.
- Fichiers autorisés : `backend/app/Crm/Fiche/EnvoisContact.php`, `backend/tests/Feature/Crm/Fiche/EnvoisContactTest.php`.
- Tests rouges : un message `envoye` → `parti` ; `refuse` → `refuse` ; inscription arrêtée sans message → `annule` ; réponse rattachée par `envoi_evenements.id_injection`, par `envoi_rattachements` (événement sans `id_injection`), et par `geste = 'fiche'` ; réponse classée `interesse` puis `annulation` → classement précédent ; inscription population `personnes` (`contact_id` NULL) retrouvée par `person_key` ; deux `contact_id` du même `person_key` (deux entreprises) agrégés ; réponse d'un AUTRE espace invisible (RLS, connexion applicative) ; aucun champ `*_chiffre` ni texte en sortie ; repli générique marqué `dernier_recours`.
- Dépendances : aucune (F1 = performance seulement).
- Migration : NON.

### F3 — Chronologie unifiée paginée
- Branche : `crm2/lot3-f3-chronologie` · ~380 lignes.
- Fichiers autorisés : `backend/app/Crm/Fiche/ChronologieContact.php`, `backend/app/Http/Controllers/Api/Crm/FicheChronologieController.php`, `backend/routes/api.php` (1 ligne, juste après la route `timeline` l. 677), `backend/openapi/crm/fiche-contact.yaml` (création), `backend/tests/Feature/Crm/Fiche/ChronologieContactTest.php`.
- Tests rouges : tri par instant à travers les genres (cas du 25/10 02:30, D29-008) ; curseur stable à égalité d'instant ; `par_page > 100` → 422 ; vivier jamais mélangé sans appartenance ; plusieurs `contact_id` agrégés ; `personKey` invalide → 404 ; sans `companies.view` → 403.
- Dépendances : F2 (fusionnée), F10 (fusionnée : `routes/api.php`).
- Migration : NON.

### F4 — Lecture d'un texte, journalisée (fermée en cas d'échec)
- Branche : `crm2/lot3-f4-lecture-texte` · ~350 lignes.
- Fichiers autorisés : `backend/app/Crm/Fiche/LectureTexte.php`, `backend/app/Crm/Fiche/JournalLectures.php`, `backend/app/Http/Controllers/Api/Crm/FicheTexteController.php`, `backend/routes/api.php` (2 lignes, après la ligne de F3), `backend/app/Providers/RouteServiceProvider.php` (limiteur `fiche-texte`), `backend/openapi/crm/fiche-contact.yaml`, `backend/tests/Feature/Crm/Fiche/LectureTexteTest.php`.
- Tests rouges : `reponse` sans `users.manage` (opérateur avec `contacts.view_pii`) → 403 et aucune ligne de journal ; `appel`/`note` sans `contacts.view_pii` → 403 ; avec → texte + exactement une ligne de journal sans le texte ; journal en échec (`log()` rend `false` / exception simulée) → 503 et aucun texte ; id d'un autre contact → 404 ; personne effacée → 410 ; `conserver_jusqu_au` dépassé ou texte purgé → 410 `texte_non_conserve` ; contact mis à l'écart → lecture permise (Q3) et journalisée ; 31e lecture dans la minute → 429.
- Dépendances : F3 (fusionnée : `routes/api.php`, contrat), F2. Réponse à Q9 souhaitée (sinon `audit_logs`, recommandation).
- Migration : NON.

### F5 — Canaux et mise à l'écart (e-mail, téléphone)
- Branche : `crm2/lot3-f5-canaux` · ~390 lignes.
- Fichiers autorisés : `backend/app/Crm/Fiche/CanauxContact.php`, `backend/app/Http/Controllers/Api/Crm/FicheCanauxController.php`, `backend/routes/api.php` (2 lignes, après celles de F4), `backend/openapi/crm/fiche-contact.yaml`, `backend/tests/Feature/Crm/Fiche/CanauxContactTest.php`.
- Tests rouges : STOP e-mail → `email` opposé, `appel` ouvert ; registre `telephone` → `appel` ET `sms` opposés ensemble ; `opt_out` `lettre` et `abonnements` désabonné → `lettre` opposée ; `opt_out` `reseau` → `reseau` opposé ; art. 21 → tous opposés ; erreur de lecture → `inconnu` traité comme opposé ; `ecarter` sans `workspaces.manage` → 403 ; `ecarter email` écrit une ligne `envoi_oppositions_registre` ET une ligne `crm_outbound_events` (site prévenu) et n'efface aucune ligne (comptes avant/après) ; `ecarter telephone` → registre `telephone`, rien vers le site ; `cible = sms` → 422 (E1) ; second `ecarter` → 409 ; message `reserve` d'un contact écarté non envoyé (E3) ; valeur masquée sans PII ; aucune route de levée (test de source).
- Dépendances : F4 (fusionnée : `routes/api.php`, contrat). E1 n'est PAS bloquante (seules `email` et `telephone` sont codées).
- Migration : NON.

### F6 — `reponses_interessees` réel
- Branche : `crm2/lot3-f6-reponses-interessees` · ~180 lignes.
- Fichiers autorisés : `backend/app/Envoi/Campagnes/CompteursCampagne.php`, `backend/app/Envoi/Campagnes/LectureCampagnes.php` (l. 135), `backend/tests/Feature/Envoi/CompteursCampagneInteresseesTest.php`.
- Tests rouges : `interesse` puis reclassée `refus` → ne compte pas ; `interesse` puis `annulation` → revient au classement précédent (règle `CASE … annulation` de `ServiceReponses::BASE`) ; zéro sans séquence ; une requête pour toute la page.
- Dépendances : aucune.
- Migration : NON.

### F7 — Fiche : identité, entreprise, canaux, état de prospection (API)
- Branche : `crm2/lot3-f7-fiche-api` · ~380 lignes.
- Fichiers autorisés : `backend/app/Crm/Fiche/EtatProspection.php`, `backend/app/Crm/Rgpd/MiseAEcart.php` (ajout de la seule constante `MOTIF_EFFACEMENT`), `backend/app/Http/Controllers/Api/Crm/PersonTimelineController.php` (`fiche()` : retrait du `return null` l. 115-118 ET élargissement du SELECT l. 119-126 aux lignes mises à l'écart ; `envois` réel via F2, `canaux` via F5, `etat_prospection`, `ecart`, `efface`), `backend/tests/Unit/Crm/EtatProspectionTest.php`, `backend/tests/Feature/Crm/Fiche/FicheTimelineTest.php`.
- Tests rouges : table de vérité de `EtatProspection` (8 états, priorités) ; entreprise `client` → `cliente` ; jamais de clé `montant`/`value_eur` ; contact mis à l'écart (`deleted_at` posé par `MiseAEcart::contacts()`) → fiche RENDUE avec `ecart = {le, motif}` ; `motif = 'demande_effacement'` → `efface = true`, identité masquée ; `MOTIF_EFFACEMENT === SiteGdprService::MOTIF` ; `MasquageFicheDetailleeTest` reste vert.
- Dépendances : F2, F5 (fusionnées).
- Migration : NON.

### F8 — Écran : chronologie et lecture de texte
- Branche : `crm2/lot3-f8-ecran-chronologie` · ~390 lignes.
- Fichiers autorisés : `frontend/src/features/crm-console/PersonTimelinePage.tsx` (liste l. 175 remplacée par le composant), `frontend/src/features/crm-console/fiche/ChronologieFiche.tsx`, `frontend/src/features/crm-console/fiche/LireTexte.tsx`, `frontend/src/features/crm-console/types.ts`, `frontend/tests/screens/ChronologieFiche.test.tsx`, `backend/tests/Feature/NonRegression/instantanes/nr20-routes.json` (régénéré : routes `chronologie`, `textes`).
- Tests rouges : « Lire » absent sans `contacts.view_pii` ; « Lire » d'une réponse absent sans `users.manage` ; pagination « Voir plus » ; lien « Ouvrir dans les retours » vers `/envoi/reponses?contact_id=…` et CACHÉ sans `users.manage` ; aucun texte rendu avant clic ; 503 → message « lecture impossible, réessayez » sans texte ; 410 → « texte non conservé ».
- Dépendances : F3, F4, F11 (fusionnées).
- Migration : NON.

### F9 — Écran : blocs identité / entreprise / canaux / état et actions
- Branche : `crm2/lot3-f9-ecran-fiche` · ~390 lignes.
- Fichiers autorisés : `frontend/src/features/crm-console/PersonTimelinePage.tsx` (`EtatDesMessages` l. 247-284, `PeutOnEcrire` l. 229-245, `ActionsFiche`), `frontend/src/features/crm-console/fiche/CanauxFiche.tsx`, `frontend/src/features/crm-console/fiche/EtatProspectionBadge.tsx`, `frontend/src/features/crm-console/fiche/NoteFiche.tsx`, `frontend/src/features/contacts/ajout-rapide/types.ts` (l. 130-170), `frontend/tests/screens/FicheBlocs.test.tsx`, `backend/tests/Feature/NonRegression/instantanes/nr20-routes.json` (régénéré : `canaux`, `ecarter`, `notes`).
- Tests rouges : bandeau « mis à l'écart » ferme toutes les actions ; « Personne effacée » ; bouton « Mettre le téléphone à l'écart (appel et SMS) » unique, avec confirmation, sans annulation, absent sans `workspaces.manage` ; aucun bouton `sms` seul ; note refusée (409) → message clair ; aucun montant affiché ; charte bleue (tons existants, aucune couleur en dur).
- Dépendances : F7, F8, F10 (fusionnées).
- Migration : NON.

### F10 — Notes (genre `note`)
- Branche : `crm2/lot3-f10-notes` · ~300 lignes.
- Fichiers autorisés : `backend/app/Crm/Taxonomy.php` (`'note'` dans `ACTIVITY_KINDS`), `backend/database/migrations/2026_12_2x_000200_activities_kind_note.php` (CHECK `NOT VALID`), `backend/database/migrations/2026_12_2x_000210_activities_kind_note_validate.php` (`VALIDATE` hors transaction), `backend/tests/Feature/NonRegression/Nr17MigrationsTest.php` (AJOUT des deux fichiers dans `NR17_RETOUR_INERTE_VOULU`, « Filet modifié : pourquoi »), `backend/app/Http/Controllers/Api/Crm/ContactsGestesController.php` (méthode `note` + résolveur distinct de `contactPourGeste()`), `backend/routes/api.php` (1 ligne, juste après `rappel` l. 657), `backend/tests/Feature/Crm/ContactsFicheGestesTest.php` (ajouts seulement).
- Tests rouges : une note s'insère (le CHECK l'accepte) ; un `kind` inconnu reste refusé ; double clic → une seule note ; texte > 5000 → 422 ; contact OPPOSÉ (STOP e-mail) → note acceptée (Q10) ; contact mis à l'écart → 409 `ecarte` ; effacé → 409 `efface` ; `personKey` inconnu → 404 ; la note sort dans l'export RGPD (art. 15) ; `up()` des deux migrations rejouable deux fois.
- Dépendances : aucune.
- Migration : OUI (CHECK élargi en ajout, `down()` inerte déclaré).

### F11 — Écran des retours filtré par contact
- Branche : `crm2/lot3-f11-retours-par-contact` · ~250 lignes.
- Fichiers autorisés : `backend/app/Envoi/Reponses/ServiceReponses.php` (`lister()` : filtre `contact_id` optionnel, trois chemins de rattachement), le contrôleur de lecture des réponses (`backend/app/Http/Controllers/Api/EnvoiReponsesController.php`, validation du paramètre), `backend/openapi/envoi/reponses.yaml`, `frontend/src/app/routeTree.tsx` (l. 481 : `validateSearch` `contact_id` sur `/envoi/reponses`), `frontend/src/features/envoi/reponses/ReponsesPage.tsx` (lecture du paramètre, mention « filtré sur un contact » + « tout voir »), `backend/tests/Feature/Envoi/ReponsesFiltreContactTest.php`, `frontend/tests/screens/envoi/ReponsesFiltreContact.test.tsx`.
- Tests rouges : `?contact_id=` ne rend que ses réponses (trois chemins) ; `contact_id` d'un autre espace → liste vide ; valeur non numérique → 422 ; sans `users.manage` → 403 (inchangé) ; l'écran affiche le filtre et « tout voir » le retire.
- Dépendances : aucune.
- Migration : NON.
