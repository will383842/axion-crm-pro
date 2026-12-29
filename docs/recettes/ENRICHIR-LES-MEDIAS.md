# Enrichir les médias d'une région (atelier `enrichissement-medias`)

Pour les médias d'une région qui n'ont **ni site ni e-mail** : cherche le site (retenu seulement s'il est
prouvé), l'e-mail de rédaction et le téléphone. N'écrase rien, ne crée ni ne supprime aucun média.

GitHub → Actions → **Médias — enrichissement par région** → *Run workflow*. Rien ne part tout seul.

## Ce que cela coûte
**0 dollar.** La commande n'appelle aucun service payant (ni recherche web, ni IA) : elle lit les sites
candidats elle-même et vérifie les domaines par le DNS. Le champ `plafond` (200 par défaut, 1 à 500) est un
garde-fou transmis à la commande : il n'a rien à limiter aujourd'hui.

## Avant le premier passage réel
L'interrupteur `CRM_MEDIAS_ENRICHIR_ACTIF` doit être à `true` dans la configuration du serveur, et les
services recréés. Il est **éteint par défaut** et aucun atelier ne l'allume. `etat` dit où il en est
(`interrupteur_allume : 0` ou `1`). Éteint, `a-blanc` marche quand même ; `reel` est refusé.

Les passages se lancent entre **08:00 et 19:00, heure de Paris** ; un passage encore en cours à 19:00 s'arrête
proprement.

## 1. À blanc
`commande` = `a-blanc` (défaut), `region`, `limite` (1 à 500, 200 par défaut), sans confirmation.
Les sites sont lus ; **rien n'est écrit**, pas même au journal des passages.

## 2. Lire le résultat
Le journal ne montre que des nombres : médias lus, sites prouvés, e-mails et téléphones qui **auraient** été
écrits, médias sans site prouvé, pannes (repris plus tard), refus pour opposition, puis le compte des médias
de la région avant et après (identique à blanc).

## 3. En réel
`commande` = `reel`, `confirmation` = `OUI` exactement. Commencer petit (`limite` = 20), contrôler à l'écran,
puis `limite` = 0 pour toute la région. Le passage continue sur le serveur après la fin de la tâche ; un
passage réel repart du curseur, il ne relit pas les médias déjà passés.

## 4. Suivre
`commande` = `etat` (lecture seule) : interrupteur, `reprise possible`, traitement en cours, médias de la
région déjà passés (site écrit, à valider, sans site), compteurs du dernier passage fini, passages lancés
d'ici. Les compteurs du dernier passage ne distinguent pas la région.

## 5. Arrêter
`commande` = `arreter` : le paquet en cours (20 médias au plus) se termine, le curseur est gardé. Relancer
`reel` pour reprendre. Un déploiement coupe le passage : le paquet en cours est refait à la relance, et la
ligne du journal des passages peut rester « en cours ».

## Revenir en arrière
Sur le serveur : `php artisan crm:medias:enrichir-region --annuler=<identifiant du lot>` (ajouter `--dry-run`
pour voir d'abord). L'identifiant du lot n'est pas affiché dans le journal public : il se lit sur le serveur
(journal de l'application, `crm.medias.enrichir_region`).

## À savoir
- Un seul traitement de sites à la fois : `reel` est refusé si la vérification des sites des entreprises tourne,
  si elle est demandée en continu (`verification_continue_demandee : 1` dans `etat`, même entre deux reprises),
  ou si un recalcul tourne. Attendre sa fin, ou l'arrêter avec l'atelier `entreprises-verifier-sites`.
- Chaque site est lu poliment : son `robots.txt` est respecté, une requête à la fois, 1,5 seconde au moins entre
  deux requêtes.
- Les oppositions sont relues au moment d'écrire ; une fiche protégée ou une valeur saisie à la main reçoit
  une proposition à valider, jamais un écrasement.
