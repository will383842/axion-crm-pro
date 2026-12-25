# Runbook — la base a été restaurée depuis une sauvegarde

**Pourquoi.** Une sauvegarde a jusqu'à 24 h de retard. Après restauration, la base a oublié ce qui s'est passé depuis : les refus reçus, les messages déjà partis, les pauses posées. Sans rattrapage, on réécrirait à des personnes qui ont dit STOP, et on enverrait deux fois le même message.

**Règle.** Tout ce qui n'est pas prouvé repris garde l'envoi fermé.

**Ce qui protège déjà, sans rien faire.** Un fichier du volume `storage`, hors de la base, garde l'identité de la dernière base constatée saine. Une base restaurée par `restore-postgres.sh` n'a plus la même identité : l'envoi se ferme tout seul. Fichier absent ou illisible : fermé aussi. La relève des boîtes et le tirage des événements attendent également. Une alerte critique est écrite au journal chaque heure tant que l'envoi est demandé.

**Ce que cette protection ne voit PAS** (déclarer à la main, étape 1) :
- une restauration partielle : quelques tables, ou les données seules ;
- une copie physique de PostgreSQL (dossier de données remis en place) ;
- un retour arrière de toute la machine (instantané du disque).

Toutes les commandes sont LOCALES, à lancer dans le conteneur `api`. Aucune n'envoie de message.

## Étapes, dans l'ordre

### 1. Déclarer la restauration, AVANT de restaurer
Date de la sauvegarde : elle est dans le nom de l'archive (`axion_crm_20260131T030000Z` → `2026-01-31T03:00:00Z`).
```bash
php artisan envoi:restauration-declarer --sauvegarde-le=2026-01-31T03:00:00Z --auteur=<qui>
```
Ferme l'envoi, arme « Tout arrêter » et met le serveur d'envoi en pause. Un avertissement (« en échec pour N espace(s) ») n'empêche pas de continuer : l'envoi est fermé, l'étape 4 recommencera. Oubliée avant une restauration complète : l'étape 4 rattrape l'oubli.

> **Toute la machine revient en arrière** : le témoin et le journal hors base reviennent avec elle. Déclarer alors APRÈS le retour, avant de rallumer l'API, les files et le planificateur (`docker compose run --rm --no-deps api php artisan …`), puis ajouter `--machine-entiere` à l'étape 4 : le journal sera compté comme un trou.

### 2. Restaurer la base
Suivre `infra/runbooks/04-restore-dr.md`. **Ne pas toucher au volume `storage`** : le dossier `storage/app/envoi-hors-base` contient le témoin et le journal hors base. Garder la même `APP_KEY`, ou l'ancienne dans `APP_PREVIOUS_KEYS`, sinon le journal est illisible.

### 3. Fermer le site jusqu'à la fin de l'étape 5
```bash
php artisan down
```
Les visiteurs reçoivent une page « indisponible » (503) et le planificateur s'arrête ; les commandes ci-dessous marchent quand même. Un lien de désinscription créé après la sauvegarde ne marche de nouveau qu'une fois le rattrapage fait.

### 4. Rattraper
La relève et le serveur d'envoi doivent être joignables, donc `ENVOI_REEL_ACTIF`, `ENVOI_RELEVE_ACTIF` et `ENVOI_K1_ACTIF` gardent leur valeur habituelle : la porte reste fermée quand même.
```bash
php artisan envoi:restauration-rattraper --auteur=<qui>        # ajouter --sauvegarde-le=… si l'étape 1 a été sautée
```
La commande, dans cet ordre :
1. dans chaque espace, arme « Tout arrêter », redemande la pause du serveur d'envoi, **rallume le mode témoins** (un retour aux témoins fait après la sauvegarde serait oublié), puis met en pause toutes les campagnes en cours et toutes les séquences actives ;
2. reprend le journal hors base : les refus lus par la porte d'envoi (désinscriptions, oppositions, article 21, LinkedIn, entreprises à ne pas démarcher, réponses et arrêts) et les messages partis ;
3. relit les boîtes IMAP depuis 30 jours avant la sauvegarde ;
4. relit les événements du serveur d'envoi.

Elle peut être relancée autant de fois que nécessaire.

### 5. Lire le bilan
**Le premier passage finit toujours en échec** (code 1) : il annonce au moins ce que le journal ne suit pas.

| TROU | Quoi faire |
|---|---|
| non suivi depuis la sauvegarde | revoir à la main la liste ci-dessous, puis relancer avec `--reste-verifie` |
| boîte non relue | rétablir l'accès IMAP, relancer |
| serveur d'envoi non relu | rétablir le serveur, relancer |
| serveur d'envoi non mis en pause | rétablir le serveur, relancer |
| mode témoins non rallumé, « Tout arrêter » non armé | un autre geste est en cours ou la base refuse : relancer |
| tirage arrêté | `envoi:tirer-evenements <espace> --reprendre=<source>`, relancer |
| réponses hostiles ou plaintes sans message retrouvé | les traiter dans la file « à rattacher » (opposer l'adresse), relancer |
| campagne ou séquence : pause impossible | la mettre en pause à l'écran, relancer |
| ligne illisible | vérifier `APP_KEY` et `APP_PREVIOUS_KEYS`, relancer |
| journal absent ou incomplet, machine revenue en arrière, événements perdus, message ou refus non repris | rien à relire : « Trou impossible à combler » |

**À revoir avant `--reste-verifie`** (depuis la date de la sauvegarde) :
- fiches retirées ou corrigées à la main ;
- entreprises fermées, non diffusibles ou devenues clientes : relancer les synchronisations habituelles ;
- étiquettes, et fiches apportées par un tiers ;
- demandes RGPD autres que l'opposition (accès, effacement, portabilité, rectification) : elles ne sont pas au journal, les ressaisir ;
- refus écrits hors de l'application (directement en SQL) : le journal ne les voit pas ;
- rendez-vous pris ;
- domaines, boîtes et freins mis en pause ; adresses jugées invalides ;
- réglages abaissés, segments fermés.

Code 0, « Rattrapage constaté » : rouvrir le site avec `php artisan up`, puis étape 6.

**Trou impossible à combler.** Une seule sortie, qui est une décision du responsable du projet :
```bash
php artisan envoi:restauration-rattraper --auteur=<qui> --reste-verifie --ecarter-personnes-touchees --reprise-le=<date UTC>
```
- Toute personne **connue de la base restaurée** qui a une inscription ou un lien de désinscription est mise à l'écart pour de bon (liste de suppression, source `restauration`). Rien n'est effacé.
- Les personnes **inconnues de cette base** (ajoutées après la sauvegarde) ne peuvent pas être écartées. Elles ont pu refuser, ou déjà recevoir le message. L'envoi reste fermé jusqu'à `--reprise-le`. Mettre ce délai à profit : relire les boîtes, demander au site ses refus, consulter le serveur d'envoi, et inscrire chaque refus retrouvé.
- **Passé cette date, une campagne recréée peut renvoyer le même message à ces personnes.** Confirmer la date, c'est accepter ce risque.
- Même risque pour une personne connue mais jamais inscrite à une séquence, si son refus n'est pas retrouvé avant cette date : écarter tous les contacts de la base n'aurait pas de sens.

### 6. Rouvrir, le LENDEMAIN au plus tôt
Les compteurs de chauffe et de plafond du jour ne sont pas tous reconstruits : attendre le jour suivant.
1. `php artisan envoi:reprendre <espace> --auteur=<qui>`. Refus « le feu vert ne permet pas de continuer » : l'espace n'a pas de feu vert en vigueur, suivre l'étape 6 bis avant de continuer.
2. Sortir du mode témoins, si l'envoi réel était ouvert : le rattrapage l'a rallumé partout, jusque-là aucun vrai destinataire ne reçoit rien. Il faut un **nouveau** feu vert, puis `php artisan envoi:temoins-off <espace> --auteur=<qui>` (`JOUR-J.md`, « Revenir aux témoins »).
3. Relever **chaque campagne une par une**, à l'écran. Avant chacune, vérifier qu'elle n'avait pas été arrêtée ou mise en pause après la sauvegarde : la base ne le sait plus.

### 6 bis. Espace SANS feu vert : rouvrir aux seuls témoins
Sans cette étape, on tourne en rond : la reprise exige un feu vert, le feu vert exige des messages reçus par les témoins, et ces messages attendent car le serveur est en pause. La base restaurée ne sait plus ce que contient la file du serveur d'envoi : **c'est à un humain de le regarder**.

1. `envoi:reprendre` (étape 6) a déjà levé « Tout arrêter » ; le serveur, lui, est resté en pause. C'est voulu.
2. **Regarder la file sur le serveur d'envoi**, dans le conteneur `kumomta` : `/opt/kumomta/sbin/kcli queue-summary`. Aucune ligne pour cet espace = file vide. *(Commande à confirmer sur le vrai serveur : jamais jouée ici.)*
   - File **non vide** : ne pas attester. Ces messages partiraient à la reprise, peut-être vers des personnes qui ont refusé depuis. Attendre leur abandon par le serveur (7 jours), ou les faire rejeter sur le serveur : c'est une décision du responsable du projet.
3. Vérifier sans rien changer, puis attester :
   ```bash
   php artisan envoi:restauration-file-vide <espace> --auteur=<qui> --motif="<comment la file a été vérifiée>"
   php artisan envoi:restauration-file-vide <espace> --auteur=<qui> --motif="<comment la file a été vérifiée>" --file-vide
   ```
4. Code 0 : seuls les **essais aux témoins inscrits** passent (`php artisan envoi:temoins-envoyer <espace> --auteur=<qui>`). Tout autre message reste en pause.
5. Trois jours verts, feu vert accordé : `php artisan envoi:reprendre <espace> --auteur=<qui>`, cette fois jusqu'au code 0. C'est cette reprise normale, et elle seule, qui rouvre le reste. Continuer à l'étape 6, point 2.

Le geste, son auteur et son motif sont écrits au journal des commandes. La commande **refuse** dans le doute :

| REFUSÉ | Quoi faire |
|---|---|
| base restaurée ou jamais constatée saine, date de reprise pas atteinte, rattrapage en cours | finir les étapes 4 et 5, ou attendre |
| « Tout arrêter » est armé | `envoi:reprendre` d'abord |
| le serveur ne répond pas, ou sa réponse n'est pas reconnue | rétablir le serveur, relancer |
| la file n'est pas vide (mesurée par le serveur, tous espaces confondus) | voir le point 2 |
| message(s) remis depuis moins de 8 jours sans livraison ni rebond définitif connus | lancer `envoi:tirer-evenements`, sinon attendre que les 8 jours passent |
| envoi(s) commencé(s) sans issue connue | attendre une heure |
| à corriger avant d'écrire aux témoins | corriger les points cités |
| le serveur n'a pas confirmé sa reprise, un arrêt a été demandé entre-temps | rien n'est ouvert ; relancer dans deux minutes |

**Tout arrêt referme** : « Tout arrêter », même d'un autre espace, pause automatique, nouveau rattrapage. Vérifier la file de nouveau, puis relancer la commande.

## L'envoi est fermé alors que rien n'a été restauré
Arrêter reste possible dans tous les cas : `envoi:tout-arreter` met le serveur d'envoi en pause même quand la porte est fermée.

La raison est dans l'alerte critique du journal (`envoi.restauration_non_rattrapee`), et dans la réponse de `envoi:temoins-envoyer`, `envoi:reprendre` et `envoi:sante`.

| Raison | Cause probable | Quoi faire |
|---|---|---|
| `temoin_absent`, jamais d'envoi réel | premier démarrage | « Tout premier démarrage » ci-dessous |
| `temoin_absent` ou `temoin_illisible`, envois déjà faits | fichier perdu ou abîmé | rattrapage à la date du moment |
| `base_changee` | base recréée ou déplacée volontairement | rattrapage à la date de la copie |
| `rattrapage_a_faire` | restauration déclarée par erreur, ou rattrapage interrompu | rattrapage |
| `reprise_future` | date de reprise confirmée pas encore atteinte | attendre |

```bash
php artisan envoi:restauration-rattraper --auteur=<qui> --sauvegarde-le=<maintenant, en UTC> --reste-verifie
```
Il met aussi les campagnes en pause et arme « Tout arrêter » : les relever comme à l'étape 6. **Si une restauration a pu avoir lieu, ne pas utiliser la date du moment** : elle cacherait le trou.

## Tout premier démarrage (une seule fois)
Avant le premier envoi réel, sur une base qui n'a jamais été restaurée ni n'a jamais envoyé :
```bash
php artisan envoi:restauration-rattraper --premiere-pose --auteur=<qui>
```
Sans cela, l'envoi reste fermé. Des refus déjà reçus n'empêchent rien. La commande refuse si un témoin existe ou si un message est déjà parti.

> **Jamais après la perte d'un serveur.** Si la sauvegarde date d'avant le tout premier envoi, la commande ne peut pas savoir que des messages sont partis depuis : elle accepterait. Prendre le rattrapage normal.

## Dossier hors base
`storage/app/envoi-hors-base` :
- `temoin-base.json` : identité de la base, sans donnée personnelle ;
- `journal.chiffre` : ajout seul, chiffré avec `APP_KEY`, environ 3 Ko par message. Il contient des adresses, des empreintes et des numéros de personnes qui ont refusé, sans limite de durée : **à inscrire au registre des traitements** ;
- `journal-incomplet` : présent seulement si un refus n'a pas pu être noté ce jour-là. Vide (disque plein), il compte quand même, à la date du fichier. Le refus lui-même est bien dans la base ; c'est sa copie hors base qui manque.

**« Journal hors base : verrou tenu trop longtemps, aucun message ne part »** : un processus du CRM est figé au milieu d'une écriture. Au bout de `ENVOI_JOURNAL_VERROU_SECONDES` (5 par défaut, 30 au plus), chaque envoi est abandonné sans partir et sera retenté. Trouver le processus qui tient `journal.chiffre` (`fuser` ou `lsof` sur l'hôte), redémarrer son conteneur : son verrou est rendu, les envois reprennent seuls. Un refus reçu pendant ce temps est bien en base, mais compte comme un trou (`journal-incomplet`) si une restauration a lieu ensuite.

Ce dossier n'entre jamais dans une image Docker (`.dockerignore`).

Ne jamais supprimer ni modifier ces fichiers à la main. Serveur entier perdu = volume perdu : le journal manque, et seule la mise à l'écart permet de rouvrir. Une copie de ce dossier hors de la machine réglerait la cause ; elle n'existe pas aujourd'hui.
