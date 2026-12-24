# Ne pas démarcher : compter les entreprises dont la dernière ligne est une levée

Fichier : `docs/requetes/ne-pas-demarcher-levees.sql` (un seul SELECT, aucune écriture). **Jamais lancée en production** : seulement sur des données fictives, par son test.

## Pourquoi
Avant la migration `2026_12_22_000870`, la table ne disait pas d'où venait une ligne : une levée envoyée par le site a pu annuler un STOP reçu par le CRM. La migration ne rouvre et ne referme rien : une entreprise déjà levée le reste. Cette requête dit combien sont dans ce cas, **avant** d'ouvrir `CRM_NE_PAS_DEMARCHER_ENABLED`.

## Lancement
Par le responsable du projet ou un opérateur ayant l'accès à la production, depuis la racine du dépôt :
```bash
psql "$URL_BASE_LECTURE" <<'SQL'
\set ON_ERROR_STOP on
BEGIN READ ONLY;
SET LOCAL row_security = off;  -- un rôle qui ne voit pas tout reçoit une ERREUR, pas un faux zéro
SET LOCAL statement_timeout = '60s';  -- borne la durée en production
\i docs/requetes/ne-pas-demarcher-levees.sql
ROLLBACK;
SQL
```
- Erreur « row-level security policy » : le rôle ne voit pas tous les espaces. Prendre un rôle qui a BYPASSRLS ; ne pas retirer la ligne `row_security`, le résultat serait zéro sans prévenir.
- Erreur « statement timeout » : la requête a dépassé 60 s, elle n'a rien rendu et rien changé. La relancer à une heure calme, ou augmenter la durée.
- Erreur « column n.origine does not exist » : la migration `000870` n'est pas passée. Ne pas ouvrir le canal.

## Lecture du résultat (une ligne, des nombres de SIREN)
- `sirens_connus` : SIREN présents dans la table.
- `derniere_ligne_levee` : ceux dont la dernière ligne reçue est une levée, soit `dont_encore_fermees` + `dont_ouvertes`.
- `dont_encore_fermees` : une autre origine, ou un établissement, les ferme encore. C'est la règle voulue.
- `dont_ouvertes` : démarchables aujourd'hui.
- `a_verifier` : **compte à part, pas une part des nombres précédents**. Entreprises qui ont eu une exclusion `stop` sans date de fin sur tout le SIREN, et dont le STOP **n'est plus en vigueur** : une ligne `stop` plus récente l'a levé ou lui a donné une date de fin. **Un STOP a peut-être été annulé.** La table ne permet pas de trancher : une exclusion d'avant la migration a pu aussi venir du site.

`a_verifier` compte aussi des entreprises **encore fermées aujourd'hui** : par une date de fin à venir, elles s'ouvriront sans nouvel événement ; par le site seul, elles s'ouvriront dès qu'il lèvera sa ligne.

C'est `a_verifier` qui sert à décider. À zéro : toute entreprise qui a eu une exclusion `stop` sans fin en a encore une en vigueur, qu'aucune levée du site ne peut ouvrir.

## Si `a_verifier` n'est pas à zéro
Pour savoir quelles entreprises regarder, dans la même transaction en lecture seule, remplacer le dernier `SELECT` de la requête (après `par_siren`) par :
```sql
SELECT siren FROM par_siren WHERE NOT stop_en_vigueur AND a_eu_un_stop_sans_fin ORDER BY siren;
```
Cette liste ne va **jamais** dans ce dépôt public, ni dans une PR ou une issue. Pour chaque SIREN, chercher un STOP étendu à l'organisation dans les réponses classées, et l'étendre de nouveau : le geste ajoute une ligne `stop`, rien n'est effacé.

### Conclure quand `a_verifier` ne revient jamais à zéro
C'est normal : une exclusion venue du site avant la migration, puis levée par lui à bon droit, reste comptée pour toujours. Ne pas l'étendre de nouveau pour faire baisser le nombre : ce serait fermer une entreprise qui n'a rien demandé.

La condition d'ouverture n'est donc pas « zéro », mais **chaque SIREN de la liste vérifié** :
1. Hors de ce dépôt, noter pour chaque SIREN la date et la conclusion : « STOP retrouvé, étendu de nouveau » ou « aucun STOP retrouvé, levée du site ». Dans le doute, étendre de nouveau.
2. Relancer la liste juste avant l'ouverture. Les SIREN étendus de nouveau n'y sont plus ; tous ceux qui restent doivent porter la seconde conclusion.
3. Un SIREN absent de la note est nouveau : le vérifier avant d'ouvrir. Comparer les SIREN, pas seulement les nombres : un entrant et un sortant donnent le même total.

## Avant d'ouvrir le canal
Vérifier que la migration `000870` est passée **et que l'ancien code ne tourne plus nulle part**. Il écrit sans origine, donc `stop` par défaut : une levée du site passée par lui annulerait un STOP. Relancer la requête juste avant l'ouverture.
