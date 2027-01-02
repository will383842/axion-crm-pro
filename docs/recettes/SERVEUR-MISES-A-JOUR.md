# Mises à jour de sécurité et redémarrage du serveur

Bouton : GitHub → Actions → « Serveur — mises à jour de sécurité et redémarrage » → *Run workflow*, branche `main`. Rien ne part tout seul.

| Action | Ce qu'elle fait | Confirmation |
|---|---|---|
| `etat` (défaut) | Lit les gardes. N'installe rien, n'arrête rien. | aucune |
| `appliquer` | Installe seulement ce qui vient du dépôt de sécurité d'Ubuntu. Aucun paquet retiré, fichiers de configuration locaux gardés. | `OUI` |
| `redemarrer` | Arrêt propre, redémarrage, puis attente du retour (10 minutes au plus). | `OUI` |

Ordre : `etat`, `appliquer`, `etat`, `redemarrer`. Refusé de 02:30 à 04:15 UTC. Ne pas lancer quand une mise en ligne attend déjà son tour :
GitHub n'en garde qu'une en attente et annulerait l'autre.

## Si c'est refusé

`appliquer` et `redemarrer` ne font rien tant qu'une ligne n'est pas bonne :

- « calcul long en cours : oui » : attendre la fin, ou arrêter le passage par son propre atelier, puis relancer `etat`. La vérification continue
  des sites ne bloque pas : elle s'arrête proprement et reprend d'elle-même.
- « conteneurs relancés au démarrage : non » : un conteneur n'a pas la bonne politique, ou Docker le tient pour « arrêté à la main ».
  Une mise en ligne normale recrée ceux de l'application ; pour un autre, `docker restart <nom>` efface la marque.
- « mises à jour de sécurité en attente : inconnu » : le plan d'installation est illisible, retire un paquet ou sort du dépôt de sécurité.
- « paquets en ordre : non » : une installation est restée à moitié faite. Ne pas redémarrer. Sur le serveur : `dpkg --configure -a`, puis
  `apt-get check`.
- « amorce du démarrage en ordre : non » : le nouveau noyau est incomplet, ou l'ancien manque. Ne pas redémarrer. Sur le serveur :
  `update-initramfs -u -k all`, puis `update-grub`.
- « accès distant en ordre : non » : après un redémarrage, le serveur serait injoignable. Sur le serveur, `sshd -t` dit la ligne à corriger.
- « réglages réseau attendus : non » : refaire une mise en ligne normale, puis relancer `etat`.
- « des travaux ne finissent pas » : rien n'a été redémarré, les files ont repris. Relancer plus tard.

Atelier annulé ou connexion coupée avant « redémarrage programmé » : les files repartent d'elles-mêmes, au plus tard 30 minutes après leur pause.

Docker, containerd et PostgreSQL de l'hôte ne sont jamais mis à jour ici : l'atelier dit seulement s'il y en a en attente.
Le détail d'une installation reste sur le serveur, jamais dans GitHub.

## Ports et conteneurs arrêtés

- « conteneurs arrêtés qui repartiraient seuls : oui » : signalé, sans bloquer. Un redémarrage les relancerait. Une mise en ligne normale
  traite celui qui est connu pour être inutile ; sinon, le retour dira si un port de trop s'est ouvert.
- « ports publiés attendus : non » après le redémarrage : un port est ouvert en trop, un port manque, ou la lecture a échoué. L'atelier finit
  en rouge. Sur le serveur, depuis le dossier du projet : `bash infra/scripts/verifier-ports-publies.sh` dit lequel ; `docker ps` dit quel
  conteneur. Puis refaire une mise en ligne normale.

## Si le serveur ne revient pas

L'atelier finit en rouge avec « retour incomplet ». Attendre 5 minutes, puis lancer `etat`. S'il ne répond toujours pas :

1. Ouvrir la **console de l'hébergeur** (le site où le serveur est loué), choisir le serveur, puis sa console à l'écran.
2. Écran figé ou éteint : le redémarrer depuis cette page (« Power cycle » ou « Reset »), une seule fois, et attendre 5 minutes.
3. Le démarrage s'arrête sur une erreur : au menu de démarrage, « Advanced options for Ubuntu », puis l'avant-dernier noyau de la liste.
4. Le serveur répond, mais pas l'application. Se connecter, puis :

   ```bash
   systemctl start docker
   docker ps -a --format '{{.Names}} : {{.Status}}'
   docker start axion-crm-postgres axion-crm-redis
   docker start axion-crm-api axion-crm-app axion-crm-horizon axion-crm-scheduler
   docker restart axion-crm-caddy
   docker exec axion-crm-horizon php artisan horizon:continue
   ```

5. « réglages réseau attendus : non » après le retour : à traiter tout de suite, `ufw enable`, puis `ufw status`.
6. « serveur redémarré : non » : la machine ne s'est pas éteinte. Docker est rallumé tout seul après 2 minutes ; lancer `etat`.

Ne jamais recréer la base ni effacer un volume pour faire repartir un conteneur.
