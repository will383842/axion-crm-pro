# Conception — envoi individuel et registre anti-doublon

> Document de **conception seule** : aucun code, aucune migration dans cette PR.
> Écrit à partir du code de `main` (décembre 2026). Les 16 fiches PR du chantier e-mails
> sont rangées dans un dépôt privé que ce document ne cite pas : quand une hypothèse
> porte sur elles, elle est marquée **(hypothèse)** et doit être vérifiée par le relecteur.

## 0. En une minute

- Le **registre anti-doublon** ne remplace aucune table : il s'appuie sur la clé
  d'idempotence déjà utilisée partout (`envoi_injections_locales`, `envoi_injections_smtp`,
  `envoi_kumo_injections`). Une clé = un seul message, à vie.
- Les séquences gardent leur clé `seq-<inscription>-<rang>`. L'envoi individuel et
  la presse reçoivent **leurs propres préfixes** (`ind-…`, `presse-…`), choisis pour ne
  **jamais** être lus par les expressions régulières qui reconnaissent `seq-`.
- Les origines `individuel` et `presse` arrivent par **une migration neuve** (ajout seul),
  jamais en retouchant une migration déjà jouée.
- Garde-fous inchangés : `ENVOI_REEL_ACTIF=false`, seul le responsable du projet le pose ;
  plafond global borné (`ENVOI_PLAFOND_GLOBAL_BORNE`, défaut 300, max 5000) ; une opposition
  **met à l'écart**, elle n'efface rien ; chaque message porte la désinscription.

---

## 1. Le registre anti-doublon et les tables d'envoi existantes

### 1.1 Ce qui existe déjà sur `main`

| Table | Rôle | Clé qui empêche le doublon | Protection |
|---|---|---|---|
| `envoi_inscriptions` | une personne dans une séquence | `UNIQUE (workspace_id, sequence_id, contact_id)` + index « adresse active unique » | colonnes de population figées (déclencheur) |
| `envoi_messages` | un message par (inscription, étape) | `UNIQUE (inscription_id, etape)`, `etape` 1 à 3 | RLS forcée, pas de DELETE accordé |
| `envoi_injections_locales` | UUID choisi par le CRM avant le réseau | `PRIMARY KEY (workspace_id, cle_idempotence)` | **ajout seul** (déclencheur) |
| `envoi_injections_smtp` | état d'injection par boîte SMTP | `UNIQUE (workspace_id, cle_idempotence)` | aucun effacement (déclencheur) |
| `envoi_kumo_injections` | registre durable de l'adaptateur Kumo | `PRIMARY KEY (workspace_id, cle_idempotence)` | identité et `seq` figés |
| `envoi_messages_envoyes` | Message-ID (empreinte) → injection | `UNIQUE (workspace_id, message_id_empreinte)` | **ajout seul** ; l'`id_injection` doit exister dans `envoi_injections_smtp` **ou** `envoi_injections_locales` (déclencheur `envoi_verifie_id_injection`) |

Le fil commun est la **clé d'idempotence**. Pour une séquence, elle vaut
`seq-<uuid de l'inscription>-<rang>` (`Sequenceur.php`, réservation par
`RegistreInjectionsSequence::reserver()` dans la transaction du « temps A »).
Même clé ⇒ même UUID, à vie.

Lecteurs actuels de la forme `seq-…` (à ne **pas** casser) :

- `RegistreInjectionsSequence` : `^seq-<uuid>-([1-3])$` ;
- `EnvoiRetraitsDemandes` : `'^seq-' || i.id::text || '-[1-3]$'` ;
- `CompteursCampagne` et `EnvoiTransitionConstat` : jointure `'seq-' || inscription || '-' || etape` ;
- `Imap/InscriptionsDuRetour` (« forme 3 » du rattachement d'un retour).

### 1.2 Ce que le registre ajoute

Le registre répond à **une seule question**, avant toute réservation :
« ce destinataire a-t-il déjà reçu (ou est-il en train de recevoir) un message de ce type
dans la fenêtre interdite ? ». Les tables ci-dessus empêchent le **même message** de partir
deux fois ; le registre empêche **deux messages différents** (une séquence ET un envoi
individuel, par exemple) d'arriver à la même adresse trop près l'un de l'autre.

Forme proposée (hypothèse : à rapprocher de la fiche qui crée le registre) :

```
envoi_registre_envois
  workspace_id           UUID      NOT NULL  (RLS forcée par espace)
  cle_idempotence        TEXT      NOT NULL  (même valeur que dans envoi_injections_locales / _smtp)
  empreinte_destinataire CHAR(64)  NOT NULL  (SHA-256, jamais l'adresse en clair)
  origine                TEXT      NOT NULL  CHECK (origine IN (...))
  cree_le                TIMESTAMPTZ NOT NULL DEFAULT now()
  PRIMARY KEY (workspace_id, cle_idempotence)
  INDEX (workspace_id, empreinte_destinataire, cree_le)
```

Règles :

1. **Ajout seul** (déclencheur qui refuse UPDATE, DELETE, TRUNCATE), comme
   `envoi_injections_locales`. Une ligne n'est jamais retirée.
2. La ligne du registre est écrite **dans la même transaction** que la réservation
   de la clé (`envoi_injections_locales` ou `envoi_injections_smtp`). Pas de registre
   sans réservation, pas de réservation sans registre.
3. Pour une séquence, la clé du registre **est** `seq-<inscription>-<rang>` : aucune
   nouvelle forme, la jointure avec `envoi_messages` reste
   `'seq-' || m.inscription_id || '-' || m.etape`.
4. Le registre se lit par **empreinte** : il ne stocke aucune adresse ni aucun contenu.
5. Une séquence qui reprend après une coupure relit sa clé existante
   (`insertOrIgnore`) : la ligne du registre est déjà là, ce n'est pas un doublon.
   Le contrôle anti-doublon doit donc **exclure la clé en cours** de sa recherche.

---

## 2. Ajouter l'envoi individuel et les origines `individuel` et `presse`

Aucune des 16 fiches ne crée ces deux origines (constat de départ de la commande).
On les ajoute **après** que la fiche du registre est fusionnée, en trois PR courtes.

### 2.1 Pourquoi pas une « séquence d'une seule étape »

Réutiliser `envoi_inscriptions` serait tentant, mais :

- `UNIQUE (workspace_id, sequence_id, contact_id)` interdirait un deuxième envoi
  individuel à la même personne, même des mois plus tard ;
- la cohérence de `population` (entreprises / personnes / reseau) n'a pas de case pour
  un journaliste ou un envoi ponctuel ;
- les lecteurs `seq-…` (§1.1) compteraient ces envois comme des étapes de campagne.

On crée donc une table **à part**, qui passe par **les mêmes portes** que la séquence.

### 2.2 Table `envoi_envois_individuels` (proposition)

```
id                     UUID PK
workspace_id           UUID NOT NULL (RLS forcée, FK composite comme envoi_messages)
origine                TEXT NOT NULL CHECK (origine IN ('individuel', 'presse'))
contact_id / personne_id   (l'un des deux, CHECK de cohérence)
empreinte_destinataire CHAR(64) NOT NULL
statut                 TEXT CHECK (statut IN ('reserve','envoye','refuse','reporte'))
refus                  TEXT
message_id             TEXT NOT NULL
auteur_id              BIGINT NOT NULL (qui a cliqué « Envoyer »)
cree_le, maj_le
```

Pas de DELETE accordé au rôle applicatif ; `down()` réel (table neuve) ou, si la
table reçoit un déclencheur d'ajout seul, inscrite dans `NR17_RETOUR_INERTE_VOULU`
avec sa raison.

### 2.3 Clés d'idempotence

| Origine | Clé | Exemple de forme |
|---|---|---|
| séquence (existant) | `seq-<uuid inscription>-<1..3>` | inchangée |
| individuel | `ind-<uuid de envoi_envois_individuels>` | `ind-0000…` |
| presse | `presse-<uuid de envoi_envois_individuels>` | `presse-0000…` |

- Longueur < 200 caractères (CHECK existant sur `cle_idempotence`).
- Le préfixe ne commence **jamais** par `seq-` : les regex du §1.1 ne les voient pas,
  donc les compteurs de campagne et les retraits de séquence ne changent pas.
- Un double clic ou un rejeu réutilise le **même** UUID de ligne ⇒ même clé ⇒ même
  injection (aucun second message).

### 2.4 Chemin d'un envoi individuel (dans l'ordre)

1. Écran « Envoyer un e-mail » sur la fiche (nouvelle route **avec** `permission:`).
2. **Feu vert** : refus si la décision de `/envoi/feu-vert` n'est pas « vert » pour l'espace.
3. **DNS du domaine** : refus si le domaine n'est pas marqué vérifié ce jour par le contrôle
   K12 (tâche planifiée `ControleDnsCommande`, 05:45, ou bouton « Vérifier DNS » →
   `POST /envoi/domaines/{id}/dns/verifier`, déjà limité en débit). L'envoi individuel
   **lit** ce résultat ; il ne déclenche pas lui-même de contrôle DNS.
4. **Gardes de destinataire** : `EnvoiAutorise` (opposition, verdict d'adresse, RGPD en cours).
   Pour la presse, en plus `Crm/Campagnes/AdressePresseFiable`.
5. **Registre anti-doublon** (§1.2) : refus « doublon » si l'empreinte a déjà une ligne
   dans la fenêtre interdite, toutes origines confondues.
6. **Plafonds** : réservation dans le compteur de l'espace **et** le compteur global
   (`PasserelleLocale`, `envoi_compteur_espace_reserver_v2`). Un envoi individuel
   **compte** comme les autres : il n'existe pas de file prioritaire hors plafond.
7. Réservation de la clé (`ind-…` / `presse-…`) + ligne du registre, **même transaction**.
8. Composition par le même composeur que la séquence (lien de désinscription en pied).
   Avant tout adaptateur réel, `GardeConformiteSortie` exige un seul `List-Unsubscribe`
   (`https://` **et** `mailto:`) et `List-Unsubscribe-Post: List-Unsubscribe=One-Click` ;
   sinon refus `conformite_sortie` et le message est reporté (rien ne part).
9. Injection par la passerelle : **refus tant que `ENVOI_REEL_ACTIF=false`** (statut `refuse`
   ou `reporte`, jamais d'envoi).
10. `envoi_messages_envoyes` reçoit l'empreinte du Message-ID (rattachement des réponses
    et rebonds), exactement comme pour une séquence.

### 2.5 Retours (réponses, rebonds, désinscription)

- `InscriptionsDuRetour` ne sait rattacher que `seq-…`. Il faut **un lecteur de plus**
  pour `ind-…` / `presse-…` qui retrouve la ligne de `envoi_envois_individuels` ; les
  lecteurs `seq-` ne sont pas touchés.
- Une désinscription venue d'un envoi individuel crée une opposition comme aujourd'hui
  (`envoi_oppositions`) : elle s'applique ensuite à **toutes** les origines.
- `EnvoiRetraitsDemandes` reste limité aux clés `seq-` ; si un retrait doit couvrir les
  envois individuels, c'est une PR distincte avec ses propres tests.

### 2.6 Campagnes et origine `presse`

`SelectionDestinataires` exclut aujourd'hui les contacts presse des campagnes
(motif `presse`). On **garde** cette exclusion : la presse ne part qu'un par un, par
l'envoi individuel d'origine `presse`. Aucun élargissement de `filtre_origine`.

---

## 3. Ordre des migrations et fichiers partagés

### 3.1 Règles

- **Ajouts seuls** : `CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`, nouvelles
  fonctions en `_v2` (l'ancienne reste). Jamais de `DROP TABLE`/`DROP COLUMN`, jamais de
  `DELETE` de données.
- **Jamais modifier une migration déjà jouée** (présente sur `main`). Pour élargir un
  CHECK d'origine, une **nouvelle** migration fait, comme `2026_12_17_120100_envoi_population_reseau.php` :
  `DROP CONSTRAINT IF EXISTS` → `ADD CONSTRAINT … NOT VALID` → `VALIDATE CONSTRAINT`.
  La nouvelle liste **contient toujours** les anciennes valeurs (on élargit, on ne retire rien).
- Horodatage du nom de fichier **postérieur** à toutes les migrations de `main` **et** des PR
  ouvertes qui touchent l'envoi (dernière sur `main` aujourd'hui : `2026_12_17_120200_…` ;
  PR ENV-PLAFOND : `2026_12_18_000100_…`). Vérifier juste avant de pousser.
- Chaque nouvelle migration a un `down()` réel, sauf si elle pose une protection d'ajout
  seul : elle est alors inscrite dans `NR17_RETOUR_INERTE_VOULU` avec sa raison.

### 3.2 Ordre proposé

| # | PR | Migration | Dépend de |
|---|---|---|---|
| 1 | fiche « registre anti-doublon » (dans les 16) | crée `envoi_registre_envois` | ENV-PLAFOND fusionnée |
| 2 | ORIG-1 | `…_envoi_registre_origines_individuel_presse.php` : élargit le CHECK `origine` | 1 |
| 3 | IND-1 | `…_envoi_envois_individuels.php` : table + RLS + droits | 2 |
| 4 | IND-2 | aucune : service d'envoi individuel (§2.4) + tests, sans route | 3 |
| 5 | IND-3 | aucune : route API + écran (`routeTree.tsx`) | 4 |
| 6 | IND-4 | aucune : lecteur de retours `ind-`/`presse-` | 4 |

Une PR = une migration au plus. Fusion **dans cet ordre**, chaque branche recréée depuis
`main` après la fusion de la précédente (pas d'empilement).

### 3.3 Fichiers partagés à risque de conflit

| Fichier | Pourquoi il bouge | Conduite |
|---|---|---|
| `backend/tests/Feature/NonRegression/Nr17MigrationsTest.php` | toute migration à `down()` inerte s'ajoute à `NR17_RETOUR_INERTE_VOULU` | ajouter **une ligne en fin de liste**, jamais réordonner ; ne jamais régénérer l'instantané `nr17-migrations-sans-retour` ; en cas de conflit, garder les deux lignes |
| `backend/tests/Support/SemeurTablesScopees.php` | chaque table neuve avec `workspace_id` doit y recevoir une ligne semée ; les tables en ajout seul vont dans la liste que `nettoyer()` saute | IND-1 seule touche ce fichier ; ajout en fin de bloc |
| `frontend/src/app/routeTree.tsx` | nouvel écran « Envoyer un e-mail » | IND-3 seule ; une route ajoutée, rien de déplacé |
| `backend/tests/Feature/GardesPermissionsRoutesTest.php` | toute route neuve doit porter `permission:` (sinon le test rougit) | donner `permission:` à la route d'IND-3 : **aucune** ligne ajoutée à ce test |

Règle pratique : avant de pousser, `git fetch origin main` puis rebase ; si l'un de ces
quatre fichiers est en conflit, **résoudre en gardant les deux ajouts**, relancer le test
concerné, et le signaler dans la description de la PR.

---

## 4. Garde-fous (non négociables)

1. **`ENVOI_REEL_ACTIF` reste `false`** (`backend/config/envoi.php`). Aucune PR de ce
   chantier ne le change, ni dans `.env.example`, ni dans un test hors `APP_ENV=testing`.
   **Seul le responsable du projet le pose**, en configuration d'exploitation ; aucune route
   d'API ne peut l'ouvrir. L'envoi individuel s'arrête à l'étape 9 du §2.4 tant qu'il est faux.
2. **Plafond global** : `ENVOI_PLAFOND_GLOBAL_BORNE`, défaut **300**, ramené à **5000**
   au-delà par le code (PR ENV-PLAFOND). Le relever est une décision du responsable du
   projet. L'envoi individuel et la presse **consomment** ce plafond ; aucune dérogation.
   Le plafond d'un espace ne peut que resserrer.
3. **Jamais de suppression de données de personnes.** Une opposition **met à l'écart**
   (`envoi_oppositions`, règle S8) : l'inscription passe `arretee` avec un motif, l'envoi
   individuel est refusé, mais la fiche, l'historique et le registre restent. Tables du
   registre et des injections : ajout seul, DELETE et TRUNCATE refusés par déclencheur.
4. **Désinscription présente** dans chaque message (en-têtes et lien), contrôlée par
   `GardeConformiteSortie` avant tout adaptateur réel. Clé `ENVOI_CLE_DESINSCRIPTION` vide
   ⇒ aucun jeton émis ni accepté : l'envoi individuel doit alors **refuser** plutôt que
   partir sans lien valide (test à écrire). Limite connue : le bloc d'information
   « article 14 » n'est pas encore contrôlé par la garde (ESCALADE ouverte côté C3-4).
5. **Dépôt public** : aucune adresse en clair dans les tables du registre (empreintes
   SHA-256), aucun secret, aucun vrai domaine dans les tests ni dans la doc.

### Tests à écrire en rouge d'abord (par PR)

- ORIG-1 : le CHECK accepte `individuel`/`presse` **et** toutes les anciennes valeurs ;
  aller-retour-aller NR-17.
- IND-1 : RLS (deux espaces), DELETE refusé, semis dans `SemeurTablesScopees`.
- IND-2 : `ENVOI_REEL_ACTIF=false` ⇒ aucun appel réseau ; doublon refusé entre une
  séquence et un envoi individuel vers la même empreinte ; plafond atteint ⇒ refus ;
  opposition ⇒ refus sans effacement ; message sans désinscription ⇒ refus.
- IND-3 : route avec `permission:` (le test des gardes reste inchangé).
- IND-4 : une réponse à `ind-…` est rattachée ; les compteurs de campagne (`seq-`) ne bougent pas.

## 5. Points à trancher par le responsable du projet

- Durée de la **fenêtre interdite** du registre (ex. 30 jours) entre deux messages à la
  même empreinte, toutes origines confondues.
- Qui a le droit d'envoyer à la presse (permission dédiée ou même permission que l'envoi
  individuel).
