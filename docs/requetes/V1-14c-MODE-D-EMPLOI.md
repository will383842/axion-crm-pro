# V1-14c — Requête de lecture d'une fiche entreprise

Fichier : `docs/requetes/V1-14c-fiche-entreprise.sql` (SELECT uniquement, aucune écriture, aucune migration).

## Avant de lancer
- À lancer par le responsable du projet ou un opérateur ayant l'accès à la production. L'agent qui a écrit ce fichier n'a pas accès à la production et ne l'a pas exécutée : **requête non testée sur données réelles**.
- Les références R3 section 4.4 et la fiche V1-14b ne sont pas dans le dépôt ; les noms de tables viennent des migrations (`entreprises_ne_pas_demarcher`, `companies`, `company_tag`, `tags`, `envoi_drapeaux`, `contacts`, `activities`). À recouper avec la fiche V1-14b.

## Paramètres
- `:siren` : SIREN de l'entreprise signalée (9 chiffres), à saisir au moment du lancement, jamais dans le dépôt.
- `:workspace_id` : UUID de l'espace de travail concerné.

## Lancement (psql, transaction en lecture seule)
```bash
psql "$URL_BASE_LECTURE" -v siren="'<SIREN>'" -v workspace_id="'<UUID>'" <<'SQL'
BEGIN READ ONLY;
SET LOCAL app.current_workspace_id = '<UUID>';  -- exigé par la sécurité par ligne (RLS)
\i docs/requetes/V1-14c-fiche-entreprise.sql
ROLLBACK;
SQL
```
(`SET LOCAL` ne modifie aucune donnée ; `READ ONLY` refuse toute écriture.) Utiliser de préférence un rôle de lecture.

## Lecture du résultat (colonne `bloc`)
- `declaration` : lignes « ne pas démarcher » ; la plus récente par SIRET fait foi ; `fin_le` vide = sans fin. Aucune ligne = aucune déclaration reçue.
- `fiche` : la fiche entreprise ; `client_ref` ≠ `aucun` = fiche client synchronisée depuis la console.
- `etiquette` : étiquettes ; les `src:*` sont des fiches protégées (suppression refusée).
- `drapeau` : `tout_arreter=true` = envoi coupé pour l'espace ; `mode_temoins`, date de feu vert.
- `contacts` : nombre de contacts (aucune donnée personnelle rendue).
- `trace` : 50 derniers événements CRM de la fiche (nature, titre, date).

## Confidentialité
Ne pas coller le résultat ni le SIREN dans une PR, une issue ou un fichier du dépôt (dépôt public).
