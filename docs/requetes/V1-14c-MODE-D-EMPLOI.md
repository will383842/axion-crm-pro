# V1-14c — Requête de lecture d'une fiche entreprise

Fichier : `docs/requetes/V1-14c-fiche-entreprise.sql` (SELECT uniquement, aucune écriture, aucune migration).

## Avant de lancer
- À lancer par le responsable du projet ou un opérateur ayant l'accès à la production. L'agent qui a écrit ce fichier n'a pas accès à la production et ne l'a pas exécutée : **requête non testée sur données réelles**.
- Les références R3 section 4.4 et la fiche V1-14b ne sont pas dans le dépôt ; les noms de tables viennent des migrations (`entreprises_ne_pas_demarcher`, `companies`, `company_tag`, `tags`, `envoi_drapeaux`, `contacts`, `activities`). À recouper avec la fiche V1-14b.

## Paramètres
- `:siren` : SIREN de l'entreprise signalée (9 chiffres), à saisir au moment du lancement, jamais dans le dépôt.
- `:workspace_id` : UUID de l'espace de travail concerné.

## Lancement (psql, transaction en lecture seule)
Lancer depuis la racine du dépôt : le chemin de `\i` est relatif au répertoire courant de psql.
```bash
psql "$URL_BASE_LECTURE" -v siren="'<SIREN>'" -v workspace_id="'<UUID>'" <<'SQL'
\set ON_ERROR_STOP on
BEGIN READ ONLY;
SET LOCAL app.current_workspace_id = '<UUID>';  -- exigé par la sécurité par ligne (RLS)
\i docs/requetes/V1-14c-fiche-entreprise.sql
ROLLBACK;
SQL
```
(`SET LOCAL` ne modifie aucune donnée ; `READ ONLY` refuse toute écriture.) Utiliser de préférence un rôle de lecture.

## Lecture du résultat (colonne `bloc`)
Le résultat est trié : colonne `ordre` (rang du bloc), puis le rang dans le bloc. Colonnes : `ordre`, `bloc`, `cle`, `detail`, `en_vigueur`, `fin_le`, `date_ref`.
- `declaration` : lignes « ne pas démarcher », triées par SIRET (SIREN entier d'abord) puis de la plus récente à la plus ancienne (`date_ref` = date de réception). La table est en ajout seul : exclure, lever, ré-exclure donne 3 lignes ; la **première ligne de chaque SIRET et de chaque origine** (`origine=stop` ou `origine=site`, dans `detail`) fait foi, et l'entreprise est exclue si l'une des deux l'exclut. `en_vigueur` = `oui` si `fin_le` est vide ou non échue, `non` sinon. Aucune ligne = aucune déclaration reçue.
- `fiche` : la fiche entreprise ; `client_ref` ≠ `aucun` = fiche client synchronisée depuis la console. Une fiche supprimée est rendue quand même (`supprimee=true`) : dans ce cas, les blocs `etiquette`, `contacts` et `trace` portent aussi sur cette fiche supprimée.
- `etiquette` : étiquettes ; les `src:*` sont des fiches protégées (suppression refusée).
- `drapeau` : `tout_arreter=true` = envoi coupé pour l'espace ; `detail` donne `mode_temoins` et la date de feu vert.
- `contacts` : nombre de contacts (aucune donnée personnelle rendue).
- `trace` : 50 derniers événements CRM de la fiche (nature, titre, date).

## Confidentialité
Ne pas coller le résultat ni le SIREN dans une PR, une issue ou un fichier du dépôt (dépôt public).

## Garde automatique
Un test (`backend/tests/Feature/Docs/RequeteFicheEntrepriseV114cTest.php`) vérifie la forme du fichier (lecture seule, tri, `en_vigueur`, jointures cloisonnées par espace). Il n'exécute pas la requête : sur un espace vide, le résultat attendu est le seul bloc `drapeau` (s'il existe une ligne d'envoi pour l'espace) et le bloc `contacts` avec le compteur `0`.
