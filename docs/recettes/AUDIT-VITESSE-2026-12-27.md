# Audit de vitesse à volume réel (27/12/2026)

Code contrôlé : `4666f50d` (`origin/main`). Aucun code de l'application n'est modifié. Toutes les données sont inventées.

**Conclusion : douze points sont à corriger.** Le plus grave touche l'envoi : au volume réel, une campagne ne peut pas choisir ses destinataires (point C1).
Deux causes expliquent la plupart des lenteurs des listes. De simples statistiques PostgreSQL, sans changer le code, en règlent une grande partie.
Elles ralentissent aussi quelques lectures : il faut les livrer avec les correctifs C6 et C8 (voir § 3).

## 1. Comment c'est mesuré

- **Base** : 4,4 M d'entreprises dans 3 espaces (4,32 M dans un seul), 1,31 M de contacts, 67 500 médias, 50 000 journalistes, 6 M d'étiquettes posées, 2,5 M de passages de collecte. 11 % d'entreprises fermées, 67 % de contacts sans e-mail, 18 650 oppositions. `VACUUM ANALYZE` fait.
- **Serveur** : PostgreSQL 16, réglages par défaut, limité à 4 Go de mémoire et 2 processeurs, rôle applicatif soumis au cloisonnement. La production n'a pas été consultée : ses temps peuvent différer.
- **Mesure** : près de 400 appels aux vraies routes, une fois chacun, cache de l'application vidé avant chaque appel. Les temps varient d'un passage à l'autre : seuls les grands écarts comptent. Le délai SQL était allongé pour lire la durée réelle.
- **Envoi** : 60 campagnes, 283 000 inscriptions et 565 000 messages. C'est une hypothèse : l'envoi réel est éteint.
- **Le navigateur abandonne à 30 s** (`frontend/src/lib/api.ts:12`), sauf pour l'import de contacts et le dossier RGPD. Les délais serveur de 120 s (aperçus) et 300 s (exports) ne servent donc pas à l'écran.

Classes : **à corriger** = dépasse le délai du serveur ou les 30 s du navigateur, ou bloque d'autres accès. *À surveiller* = plus de 2 s, ou proche du délai. Bon = moins de 2 s.

## 2. Tableau

| N° | Lecture | Temps | Délai | Classe | Après correctif |
|---|---|---|---|---|---|
| C1 | Envoi : choix des destinataires (« tous », étiquette répandue, liste de 20 000) | 3,3 à 42 s | 3 s | **à corriger** | 0,3 à 1,8 s |
| C2 | Envoi : cibles proposées (`/envoi/creation/cibles`) | coupé, erreur 503 | 3 s | **à corriger** | 1,8 s pour la plus grosse étiquette |
| C3 | Envoi : destinataires d'une campagne | 23 à 33 s | 15 s | **à corriger** | 1,7 s |
| C4 | `/contacts`, page 1, filtres et tris | 13 à 74 s | 15 s | **à corriger** | 0,9 à 2,4 s sur les 4 vues rejouées |
| C5 | Entreprises et hub : étiquette très répandue | coupé à 30 s (entreprises) et 45 s (hub) | 15 s | **à corriger** | 1,1 s et 0,2 s |
| C6 | Entreprises : pages lointaines, qualité « basique », nom de 2 lettres | 13 s à plus de 30 s | 15 s | **à corriger** | 0,01 à 2,5 s ; 2 lettres : à refuser |
| C7 | Listes manuelles : membres | 31 s, page 400 en erreur | 15 s | **à corriger** | 0,1 s la page, 2,6 à 6,9 s le total |
| C8 | Segments : aperçu et destinataires | 17 à 81 s | 30 s (navigateur) | **à corriger** | partiel, voir le détail |
| C9 | Tableau de bord, cache vide | 73 s | 30 s (navigateur) | **à corriger** | 20 s |
| C10 | Journalistes à rattacher (400 médias distincts) | 113 s | 30 s (navigateur) | **à corriger** | non mesuré |
| C11 | Exports : entreprises 86 s, origines 118 s, journalistes 33 s, médias 30 s | 30 à 118 s | 30 s (navigateur) | **à corriger** | durée inchangée, fichier reçu |
| C12 | Tâche horaire de couverture : l'écran Couverture est bloqué pendant 27 s | 27 s de verrou | 15 s | **à corriger** | écran servi en 5 s |
| | Envoi : adresses écartées | 24 s | 15 s par requête (la plus longue : 14 s) | *à surveiller* | 7 s par passage au lieu de 3 passages |
| | Entreprises : tri par nom ou enrichissement (aucun écran ne le propose) | 13 s | 15 s | *à surveiller* | |
| | Entreprises : priorité, effectif 51, étiquette « PME » | 8 à 12 s | 15 s | *à surveiller* | 1,2 à 1,8 s, sauf effectif 51 (12 à 14 s) et priorité « gelée », sans aucune fiche (8 s) |
| | Recherche globale | 0,1 à 2,9 s ; 20 s pour un mot porté par 20 % des noms | 30 s | *à surveiller* | |
| | Choix d'une entreprise (`/crm/entreprises/choix`) | 1,9 s ; erreur 503 pour ce même mot | 8 s | *à surveiller* | |
| | Hub des contacts, autres filtres | 3,5 à 8,2 s | 15 s | *à surveiller* | 0,2 à 1,6 s, sauf presse |
| | Fiche contact : canaux, chronologie | 4,4 à 4,6 s | 15 s | *à surveiller* | 0,4 à 1,3 s |
| | Doublons, dernières pages | 5 à 8 s | 15 s | *à surveiller* | 3,4 à 4,1 s |
| | Origines : liste des personnes | 4 s | 120 s | *à surveiller* | |
| | Médias, dernière page | 6 s | 15 s | *à surveiller* | 0,2 s |
| | Journalistes : liste | 2,8 à 4,5 s | 15 s | *à surveiller* | |
| | « À traiter » : compteurs | 3,1 s à froid, « doublons » alors vide ; 1,6 s ensuite | 3 s | *à surveiller* | 1,1 s |
| | Passages de collecte, page 5 000 | 4,7 s | 15 s | *à surveiller* | |
| | Couverture (hors tâche horaire) | 1,6 à 3,9 s | 15 s | *à surveiller* | |
| | Campagnes d'envoi : liste, détail | 2 à 6,4 s | 15 s | *à surveiller* | |
| | Export des personnes | 14 s | 30 s (navigateur) | *à surveiller* | |
| | Totaux recalculés après la réponse : entreprises 18 à 27 s, hub 14 s | 14 à 27 s | 60 s par requête | *à surveiller* | |
| | Événements, personnes, candidats, tâches, affaires, propositions, journal, notifications, réponses, résultats, oppositions, réglages d'envoi | moins de 2 s, sauf compteurs des personnes (2,9 s), désinscriptions (2,5 s) et export des oppositions (2,1 s) | 15 s et plus | bon | |

### Tâches planifiées

| Tâche | Temps | Classe |
|---|---|---|
| `coverage:refresh-matrix` (chaque heure) | 27 s, verrou exclusif sur la vue | **à corriger** (C12) |
| `audiences:full-refresh` | 170 s pour lancer 19 segments, puis 1 à 2 s par lot de 5 000 | *à surveiller* |
| `prospection:score-email-confidence --limit=20000` | 78 s, écritures de 2 s au plus | *à surveiller* |
| `media:sync-from-companies` | 43 s | *à surveiller* |
| `media:extract-from-companies` | 35 s la lecture quand il n'y a rien à créer ; premier passage arrêté par moi avant la fin | *à surveiller* |
| `rgpd:anonymize-ips` | 16 s pour 870 000 lignes au premier passage | *à surveiller* |
| `crm:sonde-non-diffusibles` | 12 s | bon pour une tâche de nuit |
| `crm:entreprises:rechauffer-cache` (au déploiement) | 81 s sur 240 s permises | bon |
| Autres tâches médias, purges, sondes, freins, matérialisation, verdicts | 0,1 à 5,3 s, souvent avec peu à traiter | bon |

## 3. Les causes communes

**A. La règle de cloisonnement fausse les estimations.** Elle compare `workspace_id::text`. PostgreSQL ne sait pas estimer cette expression : il prévoit 879 contacts et en lit 141 300. Il choisit alors de mauvais plans.
- **Correctif** : une migration `CREATE STATISTICS … ON (workspace_id::text)` puis `ANALYZE` sur les grandes tables. La règle de sécurité ne change pas. La pose et l'`ANALYZE` ont pris 15 s ici.
- **Risque mesuré** : certaines lectures ralentissent. Les aperçus de segments passent de 17 à 30 s, de 20 à 32 s et de 28 à 59 s. Les destinataires d'un segment passent de 25 à 59 s. Le hub « presse + un nom » passe de 3,6 s à plus de 30 s. La page 10 000 des entreprises passe de 17 s à plus de 30 s. Il faut livrer C6 et C8 en même temps, et contrôler ce filtre du hub.

**B. Sous cloisonnement, plusieurs index ne servent pas.** PostgreSQL refuse un index si l'opérateur n'est pas déclaré sûr. C'est le cas de l'égalité d'adresse (`citext`), de `regexp_replace` sur les téléphones, de la ressemblance de noms, et d'une jointure sur `COALESCE(...)`.
- **Correctif** : le modèle déjà utilisé dans le dépôt, une fonction `SECURITY DEFINER` qui vérifie l'espace, comme `contacts_recherche_ids`.

## 4. Détail des points à corriger

**C1. Choix des destinataires d'un envoi.**
- Plan : la garde des fiches clientes (`GardeConsoleClient::exclues`) lit les 438 000 contacts avec e-mail pour chaque lot de 200 (432 000 blocs lus, 3 à 23 s). Avec une étiquette très répandue, la lecture des membres coûte elle aussi 23 s.
- Effet : la sélection répond « La lecture a pris trop de temps », donc la campagne ne se prépare pas.
- Correctif : lire ces adresses par une fonction `SECURITY DEFINER` (cause B), plus les statistiques (cause A).
- Gain : tous les lots passent sous 1,9 s. Mesuré en déclarant l'opérateur sûr sur le banc, ce qui imite la fonction.
- Risque : moyen, car c'est une garde de sécurité. Il faut un test d'étanchéité entre espaces.

**C2. Cibles proposées pour une campagne.**
- Cause : `AssistantCreation::compter` compte chaque étiquette, une par une. Celle de 3,2 M de fiches prend 4,5 s, et un seul dépassement fait échouer tout l'écran.
- Correctif : compter par `tag_id`, sans jointure (4,5 s devient 1,8 s), ou reprendre les nombres déjà en cache de l'écran Étiquettes. Un nombre manquant ne doit plus bloquer l'écran.
- Risque : faible.

**C3. Destinataires d'une campagne.**
- Plan : `opt_out` est relue en entier pour chacun des 4 943 destinataires (92 millions de lignes), car aucun index ne commence par `email_hash`.
- Correctif : `CREATE INDEX CONCURRENTLY … ON opt_out (email_hash) WHERE email_hash IS NOT NULL` (1,3 Mo).
- Gain : 31 s devient 1,7 s. Risque : très faible.

**C4. `/contacts`.** Les pages lointaines sont traitées ailleurs ; ici, ce sont la page 1, les filtres et les tris.
- Plan 1 : le total « hors fermées » cherche l'entreprise de chaque contact (1,27 million de recherches, 16 s). Au-delà de 15 s, la liste s'affiche vide.
- Plan 2 : pour chaque téléphone affiché, l'état « opposé » relit les 118 000 contacts qui ont un téléphone (1,1 s par numéro). Au-delà du délai, tous les numéros passent en « inconnu ».
- Correctifs : statistiques de la cause A ; `CREATE STATISTICS` sur l'expression `COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le')` ; index `companies (id) INCLUDE (workspace_id) WHERE insee_ferme_le IS NOT NULL` (19 Mo).
- Gain : page 1 de 28 à 1,4 s ; tri par date de 26 à 2,4 s ; fermées seules de 48 à 0,9 s ; 15 numéros de plus de 15 s à moins de 1 ms. Avec les statistiques seules, le filtre « prêt à contacter » reste à 10 s (74 s avant).
- Risque : faible.

**C5. Étiquette très répandue (entreprises et hub).**
- Cause : cause A. Correctif : les statistiques, y compris sur `company_tag`. Sans cette table, le défaut reste.
- Gain : plus de 30 s devient 1,1 s (entreprises) ; plus de 45 s devient 0,2 s (hub). La page 400 des entreprises reste coupée : il lui faut C6.
- Risque : ralentissements décrits au § 3.

**C6. Liste des entreprises.**
- Plan : lecture complète de la table (1,08 million de blocs) et tri sur disque de 190 Mo par processus.
- Correctifs : index `companies (workspace_id, quality_score DESC, id DESC) WHERE deleted_at IS NULL AND insee_ferme_le IS NULL` (184 Mo) ; lire d'abord les identifiants de la page, puis les 100 fiches ; traduire le filtre de qualité en bornes de `quality_score` ; refuser un nom de moins de 3 lettres, comme le fait déjà le choix d'une entreprise.
- Gain, mesuré en SQL : page 10 000 à 0,8 s ; page 38 000 à 2,5 s (26 s avant) ; « basique » à 0,01 s (16 s avant).
- Au passage : le tri par défaut n'a pas de second critère. Beaucoup de fiches ont la même note, donc une fiche peut apparaître sur deux pages. Ajouter `id` règle aussi ce point.
- Risque : faible ; l'index occupe de la place et ralentit un peu les écritures.

**C7. Membres d'une liste manuelle.**
- Plan : la jointure sur `coalesce(m.company_id, ct.company_id)` empêche l'index (cause B). Les 4,4 M d'entreprises sont relues deux fois, même pour une petite liste.
- Correctif : écrire `CASE WHEN m.company_id IS NOT NULL THEN m.company_id ELSE ct.company_id END` dans `ListesManuellesController` (lignes 219, 394 et 395) et `AssistantCreation` (ligne 711).
- Gain : la page passe de 22 à 0,1 s, le total de 7 à 14 s devient 2,6 s (6,9 s au premier passage). Mesuré avec les statistiques de la cause A. Risque : très faible, le sens est identique.

**C8. Aperçu et destinataires d'un segment.**
- Plan de l'aperçu : trois exclusions d'étiquettes sont recalculées pour 427 000 fiches, dans trois requêtes successives.
- Plan des destinataires : chaque lot de 1 000 relit environ 258 000 fiches par la clé primaire.
- Correctifs : lire d'abord les identifiants des 5 étiquettes protégées, puis faire une seule exclusion ; pour les destinataires, relever une fois les identifiants du segment, puis lire les lots par clé.
- Gain, mesuré en SQL : segment « avec e-mail » de 81 à 10 s ; petite étiquette de 20 à 0,6 s ; **aucun gain** pour « département + secteur » (17 s). Destinataires : 3,2 s de relevé et 0,13 s par lot, soit environ 5 s par calcul au lieu de 45 s.
- Risque : moyen, car ces exclusions protègent des fiches. Il faut comparer les nombres avant et après.

**C9. Tableau de bord.**
- Plan : une dizaine de comptages successifs ; celui des entreprises fermées et enrichies lit 450 000 blocs (20 s).
- Correctif : statistiques de la cause A, index de C4 et index `companies (workspace_id) INCLUDE (size_category, sector_main, relation_type, lifecycle_stage, enriched_at) WHERE insee_ferme_le IS NOT NULL AND deleted_at IS NULL` (40 Mo). Ajouter aussi ce tableau à `crm:entreprises:rechauffer-cache`, qui l'oublie.
- Gain : 73 s devient 20 s. Risque : faible.

**C10. Journalistes à rattacher.**
- Cause : l'écran cherche les médias ressemblants de tous les groupes (400 recherches de 0,3 s) pour n'en montrer que 25.
- Correctif : calculer le classement en tâche de fond et le garder en cache ; ne chercher en direct que les 25 groupes affichés. L'index ne suffit pas : une recherche passe seulement de 0,31 à 0,16 s.
- Gain : non mesuré. Risque : faible. Les noms inventés se ressemblent beaucoup, ce qui alourdit cette mesure.

**C11. Exports.**
- Cause : le serveur accorde 300 s, le navigateur coupe à 30 s. Un export de 50 000 fiches prend 86 s : l'utilisateur voit une erreur.
- Correctif : `timeout: 300_000` sur ces appels, comme l'import de contacts. Vérifier aussi la limite de Cloudflare et de Caddy, non testée ici.
- Gain : l'export aboutit ; sa durée ne change pas. Risque : très faible.

**C12. Tâche horaire de couverture.**
- Cause : `routes/console.php:105` lance la commande sans `--concurrent`. La vue est verrouillée 27 s chaque heure.
- Correctif : ajouter `--concurrent`, l'option existe et l'index unique aussi.
- Gain : pendant la tâche, l'écran répond en 5,2 s au lieu d'être coupé à 15 s. La tâche dure 43 s au lieu de 27 s. Risque : très faible.

## 5. Ordre conseillé

1. C3, C11 et C12 : très courts et presque sans risque.
2. C1 et C2 : avant toute campagne réelle.
3. Statistiques (§ 3 A), avec C4, C5, C6, C7 et C8 dans la même série.
4. C9 et C10.

## 6. Ce qui n'a pas été mesuré

- **La production** : ni ses réglages, ni ses plans, ni ses temps.
- **Les lectures simultanées** : chaque route a été appelée seule.
- **Les tâches qui vont sur internet** : imports de médias, émissions, blogs, journalistes, INSEE, annuaire, fédérations, vérification des e-mails, DNS, listes noires, liens, relèves de courriel ; et les deux reprises mensuelles d'entreprises.
- **Les tâches fermées par un interrupteur ou un secret** : cycle d'envoi, santé et supervision de l'envoi, tirage des événements, agrégats vers l'Usine, chaîne d'audit, `db:partman-maintenir` (refusée au rôle applicatif).
- **Les écrans vides sur ce banc**, dont le temps ne prouve rien : fédérations, envois de presse, sites de collecte, prospects apporteurs, réseau d'apporteurs, demandes RGPD, résultats par campagne.
- **Les exports** de toutes les entreprises, des entreprises éligibles, des contacts et du registre d'envoi ; la tendance des origines ; l'estimation d'un brouillon d'envoi ; le choix des destinataires sur un segment.
- **Les correctifs** : aucun n'est codé. Les gains viennent d'index et de statistiques posés sur le banc, ou de requêtes réécrites à la main.
- Un mot présent dans 20 % des noms a été essayé (« garage »). C'est un cas extrême, il ne sert pas à classer.
