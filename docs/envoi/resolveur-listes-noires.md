# Résolveur DNS dédié aux listes noires

Les listes noires (Spamhaus ZEN et DBL, SURBL) refusent les questions qui passent par un résolveur public. Un conteneur ne voit que le
relais DNS de Docker (`127.0.0.11`), qui passe souvent par un tel résolveur. Le CRM interroge donc lui-même un résolveur dédié, donné
par `LISTES_NOIRES_RESOLVEUR`. Sans lui, le contrôle est rouge et le feu vert reste fermé.

Le déploiement de production n'est pas modifié : poser ce résolveur est un geste du responsable du projet.

## Poser le résolveur

1. Installer un résolveur **récursif** (Unbound, par exemple) sur le serveur du CRM ou dans un conteneur de son réseau privé.
   - Aucun transfert vers un autre résolveur : pas de `forward-zone` pour `.`. Il interroge lui-même les serveurs des listes.
   - Il répond seulement au réseau privé des conteneurs (`access-control`) et n'est jamais ouvert sur Internet.
   - Son adresse est privée et **fixe**. Sortie permise en UDP et TCP 53.

   ```
   server:
     interface: <IP_PRIVEE_RESOLVEUR>
     access-control: <RESEAU_PRIVE_DES_CONTENEURS> allow
     hide-identity: yes
     hide-version: yes
   ```
2. Dans le `.env` du CRM : `LISTES_NOIRES_RESOLVEUR=<IP_PRIVEE_RESOLVEUR>` (ou `<IP_PRIVEE_RESOLVEUR>:<PORT>` ; en IPv6 avec un port,
   `[<IPV6>]:<PORT>`). Un nom d'hôte est refusé.
3. Recréer les conteneurs `api`, `horizon` et `scheduler` : `.env` n'est lu qu'à leur création.

`127.0.0.1` désigne le conteneur lui-même, pas le serveur : cette adresse ne convient que si le CRM tourne hors conteneur.

## Vérifier

Dans un conteneur du CRM : `php artisan envoi:listes-noires:controler`. Le code de sortie 0 et `non_fiables=0` veulent dire que chaque
ressource a été lue. Il faut au moins un domaine d'envoi ou une IP déclarée, sinon rien n'est demandé.

| Raison affichée | Que faire |
| --- | --- |
| `resolveur_absent` | Poser `LISTES_NOIRES_RESOLVEUR` et recréer les conteneurs |
| `resolveur_invalide` | Donner une adresse IP, pas un nom ni une liste |
| `resolveur_relais_docker` | Remplacer `127.0.0.11` par l'adresse du résolveur dédié |
| `resolveur_public` | Donner une adresse privée ou locale |
| `sonde_ko` | Résolveur éteint, filtré, refusé par la liste, ou qui transmet à un résolveur public |
| `sonde_negative_ko` | Résolveur qui invente des réponses pour les noms absents |
| `passage_trop_long` | Résolveur trop lent ou muet : le passage s'arrête après 3 minutes, le reste est « non fiable » |
| `ressource_invalide` | Corriger `ENVOI_LISTES_IPS` : une IPv4 s'écrit en IPv4, jamais dans une IPv6 (`::ffff:…`) |
| `erreur_dns`, `reponse_inattendue` | Panne ou refus passager pour cette ressource ; à suivre si cela dure |

## Ce que le code vérifie

- **L'adresse** est privée ou locale, et n'est pas le relais de Docker.
- **La preuve**, à chaque passage et pour chaque liste : le point de test toujours listé répond « listé », le nom jamais listé répond
  « absent ». Un résolveur qui transmet à un résolveur public échoue ici, car la liste lui répond `127.255.255.254`.
- **Les réponses** : seul « ce nom n'existe pas » (NXDOMAIN), sans aucune adresse, veut dire « non listé ». Une erreur, une réponse vide, tronquée ou
  étrangère à la question donne « non fiable ».
- **Les délais** : 2 secondes par essai, 2 essais par question, 3 minutes par passage.

Retour arrière : vider la variable et recréer les conteneurs. Le contrôle redevient rouge : rien ne peut partir.
