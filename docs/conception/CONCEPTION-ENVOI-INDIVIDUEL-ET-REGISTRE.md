# Conception — envoi individuel, à partir du registre des départs

> Document seul : aucun code, aucune migration. Faits relus sur `main` `1109179d`.

## 0. En une minute

- Le **registre existe**. L'envoi individuel l'utilise : **aucune seconde table, aucune migration**.
- Les origines `individuel` et `presse` sont **déjà admises** par la base.
- Manquent : le service, la route, l'écran et le rattachement des retours.
- **Aucun envoi réel** : `ENVOI_REEL_ACTIF=false` (`backend/config/envoi.php`), seul le responsable du projet le pose.

## 1. Faits : le registre

Migrations `2026_12_22_000500_envoi_registre` et `2026_12_22_000600_envoi_registre_masquage` :

| Table | Contenu | Règle |
|---|---|---|
| `envoi_departs` | `workspace_id, user_id` (UUID)`, cle_depart, empreinte_destinataire, empreinte_message, issue, motif_abandon, etape` | `UNIQUE (workspace_id, cle_depart)` ; index unique `envoi_departs_anti_doublon` sur (espace, destinataire, message) tant que l'issue n'est pas `abandonne` ; seules transitions : `en_cours` vers `parti` ou `abandonne` (motif exigé) |
| `envoi_contenus_envoyes` | objet et texte chiffrés | seul le masquage peut être posé |
| `envoi_registre_envois` | `id, workspace_id, depart_id, empreinte_destinataire, parti_le, contenu_id, origine, fournisseur, contact_id, entreprise_id, journaliste_id, media_id, campagne_id, sequence_id, inscription_id, etape` | ajout seul ; `origine` : `campagne`, `sequence`, `individuel`, `presse`, `boite_externe` |
| `envoi_lectures_contenu` | qui a déchiffré quoi, et pourquoi | ajout seul |

- **Réservation** : c'est le départ `en_cours`. La ligne du registre n'est écrite qu'**une fois le message parti** (`Sequenceur::inscrireAuRegistre()`).
- **Empreinte du destinataire** : `EmpreinteRegistre`, HMAC-SHA256 à clé dédiée (`ENVOI_CLE_EMPREINTE_PERSONNES`), dérivée par espace. Jamais un sha256 nu, renversable avec une liste d'adresses. Sans clé : refus.
- **Anti-doublon** : même destinataire **et même message**, sans fenêtre de temps. `GardeDepart` lit le registre (messages partis) ; l'index unique bloque les départs en cours. Rien n'empêche deux messages différents rapprochés.
- **Réglages non appliqués** : `delai_recontact_jours` (30 à 365, défaut 30) et `pression_max_par_organisation_30j` (1 à 10, défaut 3) existent dans `ReglesPrudence`, mais aucun envoi ne les lit.
- Autour : `LectureRegistre` (export, lecture ; `contacts.view_pii` pour `individuel` et `presse`), `MasquageRegistre`, commande `envoi:registre-rattraper` (messages de séquence seulement), routes `backend/routes/envoi/registre.php`.

## 2. Faits : les portes d'un envoi

| Porte | Où |
|---|---|
| Feu vert : dernière décision `accorde` (et non `retire` ou aucune), et aucun point bloquant rouge au moment du départ | `ListeFeuVert::derniereDecision()`, `DecisionFeuVert` ; `AiguilleurServeurEnvoi` l'exige avant un adaptateur réel |
| DNS du jour | `EnvoiAutorise::garderDomaine()` ; `AiguilleurServeurEnvoi::dnsVertDuJour()` lit `envoi_controles_dns` (tâche 05:45 ou bouton « Vérifier DNS ») |
| Destinataire (opposition, verdict d'adresse, pays, article 14, listes noires) | `EnvoiAutorise::verifier()` |
| Arrêt général, témoins, opposition relue, chauffe, plafonds | `PasserelleLocale::injecter()` : **elle réserve elle-même** les compteurs (espace et global, `envoi_compteur_espace_reserver_v2`) ; le service ne compte rien |
| Désinscription | `ComposeurSequenceMessage` + `JetonDesinscription` ; `GardeConformiteSortie` avant un adaptateur réel |
| Injection | `envoi_injections_locales` (`RegistreInjectionsSequence::reserver()`, clé de 200 caractères au plus) puis `ServeurEnvoi::injecter()` ; `ENVOI_REEL_ACTIF` éteint : refus `envoiReelInactif` |

Plafond global du jour : `ENVOI_PLAFOND_GLOBAL_JOUR` (défaut 20), refusé au-delà de la borne `ENVOI_PLAFOND_GLOBAL_BORNE` (défaut 300, 5000 au plus). Une opposition écarte, elle n'efface rien.

**Ce qui n'existe pas pour la presse** : aucune porte d'envoi ne juge la provenance d'une adresse de presse. `Crm/Campagnes/AdressePresseFiable` existe, mais aucun code de `backend/app/Envoi/` ne l'appelle : elle sert aux audiences, au résolveur de destinataires et aux commandes du CRM. Dans l'Envoi, la seule règle est l'exclusion (`LecteurFicheDb::EXCLUSION_PRESSE`, `SelectionDestinataires`). L'envoi `presse` demande donc une **exigence nouvelle** (§3, IND-1).

## 3. Ce que l'envoi individuel écrit

- **Clé** : `ind-<uuid>` ou `presse-<uuid>`, l'UUID étant créé par l'écran pour un geste : un double clic ou un rejeu donne la même clé. Ce préfixe n'est lu par aucun lecteur `seq-` (`RegistreInjectionsSequence`, `EnvoiRetraitsDemandes`, `CompteursCampagne`, `EnvoiTransitionConstat`, `Imap/InscriptionsDuRetour`).
- **Départ** : `envoi_departs`, `user_id` = la personne qui clique, `empreinte_message` = `Sequenceur::empreinteMessage(objet, corps)`, pour qu'un texte identique déjà envoyé par séquence soit refusé. L'empreinte porte sur l'objet et le corps **avant** fusion des variables : un gabarit à variables et le même texte déjà rempli ne se reconnaissent pas.
- **Issue** : parti ⇒ `parti`, contenu chiffré, ligne du registre (`origine`, `contact_id` ou `journaliste_id` / `media_id`). Rien n'est parti à coup sûr (refus, report) ⇒ `abandonne` avec motif, et l'écran prend un nouvel UUID. Issue inconnue ⇒ reste `en_cours`, jamais doublé.
- **Rattachement** : une ligne dans `envoi_messages_envoyes`, avec les calculs de `Sequenceur::enregistrerEnvoye()`, que relit `RegistreMessagesEnvoyesDb`. Aucune de ces deux empreintes n'est le HMAC du registre :
  - `message_id_empreinte` = `hash('sha256', 'mid:' . <Message-ID sans chevrons ni espaces autour>)` ;
  - `empreinte_destinataire` = `ListeSuppression::empreinte(adresse)`, la valeur que porte `envoi_inscriptions.empreinte_adresse`.
- **Presse, exigence nouvelle** : avant toute réservation, l'adresse doit être jugée fiable par `AdressePresseFiable::juger()` ; sinon refus avec son motif, sans rien effacer. Ce contrôle est **à écrire** dans IND-1.
- **Campagnes** : l'exclusion des contacts presse reste ; la presse part un par un.

## 4. Étapes restantes

Une PR par étape, depuis `main`, 400 lignes au plus, test rouge d'abord, **zéro migration**. Si une migration devenait nécessaire, son numéro est donné par la consigne (dernière sur `main` `1109179d` : `2026_12_22_000740` ; d'autres PR peuvent en prendre).

**Avant IND-1** : IND-1 à IND-3 créent un chemin d'envoi, éteint par `ENVOI_REEL_ACTIF`. Les consignes des routines disent « aucune fonction d'envoi réel » : le responsable du projet doit l'autoriser explicitement.

### IND-1 — service, sans route
- Fichiers : `backend/app/Envoi/Individuel/EnvoiIndividuel.php` (neuf), `backend/app/Envoi/Registre/` (écriture d'un départ non séquencé : `reserverDepart` et `inscrireAuRegistre` attendent une inscription). Appel **nouveau** à `AdressePresseFiable::juger()` pour l'origine `presse`, la classe elle-même n'étant pas modifiée.
- Test : `backend/tests/Feature/Envoi/Individuel/EnvoiIndividuelTest.php` — `ENVOI_REEL_ACTIF=false` ⇒ aucun appel au serveur ; même clé deux fois ⇒ un départ ; même texte déjà envoyé par séquence ⇒ refus ; feu vert non `accorde`, DNS non vérifié, opposition, clé de désinscription absente ⇒ refus sans effacement ; plafond ⇒ `abandonne` ; origine `presse` : site deviné ou journaliste sans accès ⇒ refus avec motif et aucun départ, adresse fiable ⇒ contrôle passé ; ligne de `envoi_messages_envoyes` retrouvée par `RegistreMessagesEnvoyesDb::retrouver()`. `SequenceurRegistreTest` reste vert.

### IND-2 — route
- Fichiers : `backend/routes/envoi/individuel.php` (neuf), `backend/routes/envoi.php` (ajouter `individuel` à la liste, donc sous `produit-envoi`), un contrôleur, son contrat `backend/openapi/envoi/`, `backend/tests/Feature/NonRegression/instantanes/nr20-routes.json`, l'instantané de `backend/tests/Feature/Envoi/Routes/`.
- La route porte `permission:workspaces.manage` **et** `confirmation-forte:envoi.lancer` (#1008), comme lancer une campagne : envoyer est un geste du propriétaire, avec un code de double authentification.
- Test : sans produit ⇒ 404 ; sans droit ⇒ 403 ; sans code ⇒ refus ; `GardesPermissionsRoutesTest` et NR-20 verts, sans exemption.

### IND-3 — écran
- Fichiers : `frontend/src/features/envoi/individuel/` (neuf), `frontend/src/app/routeTree.tsx` (une route ajoutée), types générés, démo.
- Test : `frontend/tests/screens/envoi/` — le code est demandé ; un double clic envoie le même UUID ; un refus est affiché avec son motif.

### IND-4 — retours
- Fichiers : `backend/app/Envoi/Imap/` (un lecteur de plus, à côté de `InscriptionsDuRetour`).
- Test : réponse et rebond d'un `ind-` / `presse-` rattachés au contact ; les compteurs de campagne ne bougent pas ; la désinscription vaut pour toutes les origines.

## 5. Travaux voisins

L'état de ces PR change : lire `main` au moment de coder, pas ce paragraphe.

- **#980** (`exclure_deja_recus`) : option de **campagne**, qui écarte à la préparation les personnes déjà au registre pour le même message. IND-1 n'en dépend pas : `GardeDepart` et l'index unique restent la barrière de l'envoi individuel. Règle commune à tout code qui lit ou écrit le registre : destinataire = `EmpreinteRegistre::calculer()`, message = `Sequenceur::empreinteMessage()`. Avec d'autres empreintes, aucune ligne n'est reconnue.
- **#1013** (ENV-L1B) : refus venant du serveur d'envoi (`from_interdit`, `lien_interdit`, `plafond`), classés en attente (`EnvoiRefuse::ATTENTE`). IND-1 traite toute attente comme un report.
- **#1014** (ENV-L5B) : contrôle des liens sur le message final, branché dans `Sequenceur`. S'il est sur `main` au moment d'IND-1, le service appelle le même contrôle, avec son test.
- **#1016** (désinscription par domaine) est sur `main` : `JetonDesinscription::url()` prend le domaine d'envoi en troisième argument, ignoré tant que `ENVOI_DESINSCRIPTION_PAR_DOMAINE` est éteint. `ComposeurSequenceMessage` le passe déjà.

## 6. À trancher par le responsable du projet

- Autoriser le chemin d'envoi d'IND-1 à IND-3 (§4).
- Appliquer `delai_recontact_jours` entre deux messages différents à une même personne, toutes origines confondues ? Aujourd'hui, non.
- Qui envoie à la presse : le propriétaire seul (proposé) ou une permission dédiée.
