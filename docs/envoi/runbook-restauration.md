# Runbook — la base a été restaurée depuis une sauvegarde

**Pourquoi.** Une sauvegarde a jusqu'à 24 h de retard. Après restauration, la base a oublié ce qui s'est passé depuis : les oppositions reçues et les messages déjà partis. Sans rattrapage, on réécrirait à des personnes qui ont dit STOP, et on enverrait deux fois le même message.

**Ce qui protège déjà, sans rien faire.** L'envoi se ferme tout seul : un fichier du volume `storage`, hors de la base, garde l'identité de la dernière base constatée saine. Une base restaurée n'a plus la même identité. Fichier absent ou illisible : fermé aussi. La relève des boîtes et le tirage des événements attendent également. Une alerte critique est écrite au journal chaque heure.

Toutes les commandes sont LOCALES, à lancer dans le conteneur `api`. Aucune n'envoie de message.

## Étapes, dans l'ordre

### 1. Déclarer la restauration, AVANT de restaurer
Date de la sauvegarde : elle est dans le nom de l'archive (`axion_crm_20260131T030000Z` → `2026-01-31T03:00:00Z`).
```bash
php artisan envoi:restauration-declarer --sauvegarde-le=2026-01-31T03:00:00Z --auteur=<qui>
```
Ferme l'envoi et arme « Tout arrêter ». Oubliée, ou application arrêtée : l'étape 4 rattrape l'oubli.

> **Si TOUTE la machine revient en arrière** (instantané du disque, copie du serveur), le témoin et le journal hors base reviennent avec elle : rien ne peut le voir. Déclarer alors APRÈS le retour, avant de rallumer l'API, les files et le planificateur (`docker compose run --rm --no-deps api php artisan …`), puis ajouter `--machine-entiere` à l'étape 4 : le journal sera compté comme un trou.

### 2. Restaurer la base
Suivre `infra/runbooks/04-restore-dr.md`. **Ne pas toucher au volume `storage`** : le dossier `storage/app/envoi-hors-base` contient le témoin et le journal hors base. Garder la même `APP_KEY`, sinon le journal est illisible.

### 3. Garder le site public fermé jusqu'à la fin de l'étape 4
Un lien de désinscription créé après la sauvegarde ne marche de nouveau qu'une fois le rattrapage fait.

### 4. Rattraper
La relève et le serveur d'envoi doivent être joignables, donc `ENVOI_REEL_ACTIF`, `ENVOI_RELEVE_ACTIF` et `ENVOI_K1_ACTIF` gardent leur valeur habituelle : la porte reste fermée quand même.
```bash
php artisan envoi:restauration-rattraper --auteur=<qui>        # ajouter --sauvegarde-le=… si l'étape 1 a été sautée
```
La commande reprend, dans cet ordre : le journal hors base (désinscriptions par le lien, toutes les autres oppositions, messages partis), les boîtes IMAP depuis 30 jours avant la sauvegarde, puis les événements du serveur d'envoi. Elle peut être relancée autant de fois que nécessaire.

### 5. Lire le bilan
- **Code 0, « Rattrapage constaté »** : passer à l'étape 6.
- **Code 1, lignes « TROU »** : l'envoi reste fermé. Corriger, puis relancer la même commande.

| TROU | Quoi faire |
|---|---|
| boîte non relue | rétablir l'accès IMAP, relancer |
| serveur d'envoi non relu | rétablir le serveur, relancer |
| tirage arrêté | `envoi:tirer-evenements <espace> --reprendre=<source>`, relancer |
| réponses hostiles ou plaintes sans message retrouvé | les traiter dans la file « à rattacher » (opposer l'adresse), relancer |
| ligne illisible | vérifier `APP_KEY`, relancer |
| journal hors base absent, machine revenue en arrière, événements perdus, message ou opposition non repris | rien à relire : voir ci-dessous |

**Trou impossible à combler.** Une seule sortie, qui est une décision du responsable du projet :
```bash
php artisan envoi:restauration-rattraper --auteur=<qui> --ecarter-personnes-touchees
```
Toute personne à qui l'espace a écrit, ou a pu écrire pendant le trou, est mise à l'écart pour de bon (liste de suppression, source `restauration`). Rien n'est effacé. L'envoi rouvre pour les autres.

### 6. Rouvrir, le LENDEMAIN au plus tôt
Les compteurs de chauffe et de plafond du jour ne sont pas tous reconstruits : attendre le jour suivant.
```bash
php artisan envoi:reprendre <espace> --auteur=<qui>
```

## Ce que le rattrapage ne retrouve jamais
- Les contacts, campagnes et inscriptions créés après la sauvegarde : à recréer. Le même message ne repartira pas vers une personne qui l'a déjà reçu.
- Les réponses écrites à la main dans la console : relire la boîte d'envoi avant de répondre de nouveau.
- Une opposition dont l'écriture au journal a échoué : une alerte critique « journal hors base » l'a dit ce jour-là.
- Si le serveur entier est perdu, le volume `storage` l'est aussi : le journal manque, et seule la mise à l'écart permet de rouvrir.

## Tout premier démarrage (une seule fois)
Avant le premier envoi réel, sur une base qui n'a jamais été restaurée ni n'a jamais envoyé :
```bash
php artisan envoi:restauration-rattraper --premiere-pose --auteur=<qui>
```
Sans cela, l'envoi reste fermé. La commande refuse si un témoin ou un journal existe, ou si la base a déjà envoyé.

## Dossier hors base
`storage/app/envoi-hors-base` : `temoin-base.json` (identité, sans donnée personnelle) et `journal.chiffre` (ajout seul, chiffré avec `APP_KEY`, environ 3 Ko par message). Ne jamais supprimer ni modifier ces fichiers à la main.
