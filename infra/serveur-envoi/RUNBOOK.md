# Runbook — serveur d'envoi (lot K3)

Serveur Hetzner **distinct** de la prod du CRM. Dossier public : aucune IP, aucun secret ici, seulement des marqueurs (`<ip-gestion>`, `<ip-envoi>`, `<ip-crm-prod>`, `<ip-tunnel>`…).

## Décision D7 (ADR) — à respecter
**Aucun tunnel WireGuard vers la prod du CRM, jamais.** Le lien CRM → serveur d'envoi est un **HTTPS signé HMAC**, ouvert par le CRM vers `<ip-gestion>:443` (la passerelle). WireGuard ne sert **qu'à l'administration** : son seul pair est le poste d'administration.

## D5 — quelle IP est la « gestion » (source par défaut)
`<ip-gestion>` est l'**IPv4 principale** du serveur : c'est l'adresse **source par défaut** de tout le trafic de l'hôte (DNS, NTP, HTTPS 443 pour les images et les paquets, WireGuard). Les règles de sortie sont écrites avec `ip saddr <ip-gestion>` : si `<ip-gestion>` n'était pas l'IP source par défaut, ces flux seraient bloqués. L'**IP flottante d'envoi** (`<ip-envoi>`) est **ajoutée en alias sur l'interface** (jamais en route par défaut) : KumoMTA (`network_mode: host`) s'y lie explicitement pour le SMTP sortant. Vérifier : `ip -4 route get <ip-resolveur>` doit afficher `src <ip-gestion>` (jamais `<ip-envoi>`).

## Deux IP
- `<ip-gestion>` : passerelle HTTPS 443 (depuis `<ip-crm-prod>` uniquement) + WireGuard d'administration (UDP).
- `<ip-envoi>` : **aucune entrée** ; sortie limitée au port 25 TCP (SMTP vers les MX).

## Installer (une fois)
**Ubuntu 24.04 uniquement** : l'installateur refuse un autre système (le paquet `docker-compose-v2` n'existe pas sous Debian).
1. Créer `/etc/axion-envoi/valeurs.env` (hors dépôt) : `IP_ENVOI NOMS_ENVOI IP_GESTION IP_CRM_PROD IP_RESOLVEUR IP_TUNNEL IP_TUNNEL_ADMIN PORT_WG CLE_PUBLIQUE_ADMIN`. `NOMS_ENVOI` : le nom du DNS inverse de chaque IP d'envoi, dans l'ordre de `IP_ENVOI`, séparés par des virgules sans espace. **Forme exigée** (sinon refus, rien n'est modifié) : une **IPv4 unique** par valeur, sauf `IP_ENVOI` : une IPv4, ou 2 à 8 séparées par des virgules, sans espace (jamais de `/masque`, de plage, ni adresse générique), `PORT_WG` entier 1–65535, `CLE_PUBLIQUE_ADMIN` clé WireGuard base64 de 44 caractères ; `IP_ENVOI` ≠ `IP_GESTION`.
2. `./installer.sh` (à blanc : valide la forme, **rend les 4 modèles** dans un dossier temporaire et repasse le pare-feu rendu par `tests/verifier-nftables.sh --rendu`), relire, puis `./installer.sh --oui` (qui ajoute `nft -c` avant toute charge). Relançable sans danger : sur relance, `kumomta-envoi` est **redémarré** si `init.lua`, `docker-compose.yml` ou l'unité ont changé, et `wg-quick@wg0` est **rechargé** (sans couper le tunnel) si `wg0.conf` a changé. L'image Docker est tirée **avant** le chargement du pare-feu.
3. Donner au poste d'administration la clé publique du serveur : `wg pubkey < /etc/wireguard/cle-privee` (la clé privée ne quitte jamais le serveur, n'est jamais passée en argument de commande).
4. **Garder la console de secours Hetzner ouverte** tant que SSH-par-tunnel n'est pas vérifié.

### SSH et Ubuntu 24.04 (`ssh.socket`)
Sur Ubuntu 24.04, sshd est lancé par **`ssh.socket`**, qui ignore `ListenAddress`. L'installateur désactive `ssh.socket` et active `ssh.service` (une fois `wg0` monté), et pose un drop-in `After=wg-quick@wg0.service` pour que l'IP du tunnel existe avant le bind de sshd. Vérifier : `ss -ltnp | grep ':22 '` ne doit montrer que `<ip-tunnel>`.

## APT et port 80 sortant (fermé)
Le **port 80 sortant est fermé** : les dépôts Ubuntu sont par défaut en `http://`, donc `apt` et `unattended-upgrades` seraient bloqués (et une relance de `installer.sh` échouerait). L'installateur passe donc les sources APT en **https** (`/etc/apt/sources.list` et `sources.list.d/*.list|*.sources`) **avant** tout `apt-get update`, de façon idempotente. Si une source tierce n'offre pas https, ne PAS ouvrir le 80 : la retirer. Les miroirs Ubuntu officiels et ceux de l'hébergeur servent le https sur 443, déjà ouvert depuis `<ip-gestion>`. Vérifier : `grep -rE '^(deb|URIs:).*http://' /etc/apt` ne doit rien afficher.

## IPv6 et résolveur DNS
- **IPv6** : le jeu de règles (`table inet`, politique `drop`, aucune règle ICMPv6/ND) rend **IPv6 inutilisable** : pas de découverte de voisins, donc aucune adresse IPv6 n'est joignable ni utilisable. C'est **voulu** (surface minimale ; IPv4 seul). Ne pas activer l'IPv6 sur l'interface sans ajouter, dans une PR dédiée, seulement l'ICMPv6/ND nécessaire (types 133–137, entrée et sortie).
- **Résolveur** : seul `IP_RESOLVEUR` est joignable en DNS (UDP/TCP 53, depuis `<ip-gestion>`). Faire pointer le résolveur du système dessus : `systemd-resolved` avec `DNS=<ip-resolveur>` et `Domains=~.` dans `/etc/systemd/resolved.conf.d/10-axion.conf` (le stub local de `systemd-resolved` passe par `lo`, déjà accepté), puis `resolvectl status` doit montrer cette seule IP. Un résolveur non listé serait bloqué en silence.

## Surface exposée
Entrée : `<ip-crm-prod>` → `<ip-gestion>:443` ; UDP WireGuard vers `<ip-gestion>` ; SSH (22) uniquement via `wg0` ; **rien** vers `<ip-envoi>`. API KumoMTA : `127.0.0.1:8000` (`trusted_hosts` = localhost).
Sortie : port 25 seulement depuis `<ip-envoi>` ; depuis `<ip-gestion>` seulement WireGuard, DNS, HTTPS 443 et NTP (UDP 123).

**Horloge (NTP)** : la signature HMAC tolère 5 min d'écart. Garder `systemd-timesyncd` (ou chrony) actif ; l'UDP 123 sortant est ouvert pour cela. Vérifier : `timedatectl show -p NTPSynchronized`.

## Sonde externe (à faire après chaque changement de pare-feu)
Depuis un hôte HORS du serveur, aucun port ne doit répondre sauf ceux prévus :
```
# depuis <ip-crm-prod> : seul 443 sur <ip-gestion> ; rien sur <ip-envoi>
nmap -Pn -p- <ip-gestion>      # attendu : 443/tcp seulement
nmap -Pn -p- <ip-envoi>        # attendu : tout filtré
# depuis n'importe où ailleurs : <ip-gestion> ne doit rien montrer en TCP
nmap -Pn -p- <ip-gestion>      # attendu : aucun port TCP ouvert
nmap -Pn -sU -p <port-wg> <ip-gestion>   # WireGuard ne répond pas sans clé (open|filtered)
```

## Redémarrer proprement
`systemctl restart kumomta-envoi` : arrêt (`compose down`, 60 s de grâce pour vider les files), puis relance. L'unité est `Type=simple` (compose au premier plan) avec `Restart=on-failure`, et le conteneur `restart: unless-stopped` : deux niveaux cohérents. Ordre garanti après `wg0` et `nftables`. Vérifier : `curl -fsS http://127.0.0.1:8000/api/check-liveness/v1` (« OK »).

## Vérifier le durcissement (`cap_drop: ALL` + trois capacités)
Au premier démarrage : `docker inspect --format '{{.HostConfig.CapDrop}} {{.HostConfig.CapAdd}}' <conteneur>` doit afficher `[ALL]` et les seules `SETGID`, `SETUID`, `NET_BIND_SERVICE` (le lanceur démarre en root puis passe à `kumod`), puis la liveness ci-dessus doit répondre. Toute autre capacité : PR dédiée (jamais `privileged`).

## « Tout arrêter » survit au redémarrage
Les suspensions de KumoMTA sont **en mémoire** : perdues à chaque redémarrage. L'arrêt est donc aussi écrit dans `/var/lib/axion-arret/etat` (`axion-arret 1`, un espace par ligne, `fin <nombre>`), que la passerelle écrit et que KumoMTA lit (dossier monté en lecture seule).
- **Arrêt** : le fichier est écrit (remplacement atomique, vidé sur le disque) **avant** l'appel du moteur et la réponse au CRM. Moteur en panne ou envoi éteint : 502, le CRM renvoie, mais le fichier est déjà là.
- **Moteur** : `kumomta/arret.lua` relit le fichier avant de donner sa configuration à chaque file, donc avant tout départ de la file relue au démarrage. Une file arrêtée va vers un pool sans source : elle reste sur le disque, réessayée toutes les 20 minutes environ, sans connexion.
- **Reprise** : le fichier n'est effacé qu'après la réponse du moteur. Après un redémarrage, les messages repartent dans les 20 minutes environ. Une reprise renvoyée après un arrêt plus récent est refusée (409 `reprise_depassee`).
- **Première installation** : `installer.sh` écrit l'état « rien d'arrêté », une seule fois, et seulement si ni politique, ni dossier d'état, ni file n'existent déjà. Une relance n'y touche jamais.
- **Fichier absent, illisible ou abîmé, dossier vide ou non monté** : **tous les espaces sont arrêtés**, alerte `arret_incertain`. Ne pas créer, effacer ni éditer le fichier à la main. Chercher la cause (disque, droits), puis reprendre **chaque espace voulu** depuis le CRM : `envoi:reprendre <espace>` ; s'il répond « rien à reprendre » (le CRM ne savait pas l'espace arrêté), lancer `envoi:tout-arreter <espace>` puis `envoi:reprendre <espace>`. Une reprise ne rouvre que son espace ; l'alerte dure tant qu'un espace reste arrêté par doute.
- **Après une relance `installer-passerelle.sh --oui`** : si un arrêt a été demandé pendant le doute (alerte `arret_incertain`), **le relancer immédiatement** (`envoi:tout-arreter <espace>`). Cet arrêt n'est que dans la base de la passerelle ; `--oui` rend ses droits au fichier, donc sa valeur à l'**ancien** état, qui ne le contient pas.
- **Alerte `arret_non_ecrit`** : l'arrêt ne tient pas à un redémarrage. **Ne pas redémarrer KumoMTA.** Vérifier l'espace disque et les droits (`installer-passerelle.sh --verifier` : dossier `0755`, `etat` `0644`, tous deux à `axion-passerelle`), puis relancer l'arrêt ; sinon, le contrôle de santé suivant réécrit le fichier.
- **Serveur reconstruit** (`reconstruction/reconstruire.sh`) : aucun état n'est posé, tout est arrêté jusqu'à la reprise depuis le CRM.
- **Dossier `/var/lib/axion-arret` perdu en entier** : tout est arrêté. `installer.sh --oui` (avec `--avec-loghook` si le log hook est posé), puis `installer-passerelle.sh --oui` le recréent, sans état ; `systemctl restart axion-passerelle.service kumomta-envoi.service` (chacun garde sinon l'ancien dossier), puis reprise comme ci-dessus.
- **Essais internes d'une file arrêtée** : chacun peut remonter au CRM comme un `report`, rangé mais compté nulle part (ni contre l'adresse, ni contre la boîte). Un message **expiré** pendant un long arrêt remonte, lui, en `rebond_mou` : visible dans l'activité de la boîte, sans écarter l'adresse.
- **Durée** : KumoMTA abandonne un message après 7 jours en file (sa valeur par défaut) ; un long arrêt en fait donc expirer, sans envoi.
- **Domaine ou boîte en pause** : cette pause vit dans la base du CRM, qui n'envoie plus rien pour eux ; `domaines_suspendus` (`limites.json`) refuse les nouveaux messages. Un redémarrage n'y change rien, mais aucune des deux ne retient ce qui est **déjà** en file : pour cela, « Tout arrêter ».

**Joué sur le vrai moteur** par le banc sans sortie (`infra/banc-envoi/lancer-moteur.sh`, K10-8 et K10-9, à chaque PR qui touche le moteur ou la passerelle) : un message en file, « Tout arrêter », moteur tué puis redémarré : rien ne part ; après la reprise, il part une seule fois. De même sans fichier `etat`. Le fichier `etat` **abîmé** n'est pas joué par ce banc. Le banc force l'essai suivant au lieu d'attendre les 20 minutes.

**Nom annoncé par chaque IP** : `/etc/axion-envoi/sources.json` = `{"ip-1": {"ip": "<ip-envoi>", "ehlo": "<nom>"}}`, une entrée par IP. `ehlo` est celui du DNS inverse de cette IP, et son enregistrement A y revient. `installer.sh` crée le fichier depuis `IP_ENVOI` et `NOMS_ENVOI`, ne le modifie jamais ensuite, et signale tout écart. Un fichier sans nom (ancienne forme) est refusé : rien ne part tant qu'il n'est pas complété. Contrôle : `php artisan envoi:controle-dns` sur le CRM, liaison allumée.

**Après tout changement de `/etc/axion-envoi/sources.json`** : `systemctl restart kumomta-envoi.service`. D'ici là, les envois concernés attendent. Un arrêt en cours est conservé.

Si `pause` répond 502 et que la passerelle alerte `sources_invalides` : les sources lisibles ou déjà vues sont suspendues, mais `/etc/axion-envoi/sources.json` est faux. Le corriger, relancer `pause`, puis vérifier la file.

## `flush ruleset`
`nftables.conf` commence par `flush ruleset` : il efface **tout** le jeu de règles, y compris celles de Docker (iptables-nft). Sans impact ici (`network_mode: host`, aucun port publié). Si un port est publié un jour, relancer docker après le chargement du pare-feu.

## Changer l'image
Relever la nouvelle empreinte `sha256:`, la remplacer dans `docker-compose.yml`, relancer `tests/lancer-tests.sh`, PR, puis `installer.sh --oui`.

## DKIM (K5) : clés, groupe, rotation

Le serveur signe seul (`kumomta/dkim.lua`, chargé par `init.lua`) ; le CRM ne détient aucune clé privée. Sans clé lisible, le message est refusé en 451 (jamais envoyé non signé). Un message injecté qui porte déjà une `DKIM-Signature` est refusé en 550 par l'écouteur d'injection.

- **Préparer** : `install -d -m 0755 /etc/axion-envoi` (l'installeur le fait). Créer un groupe dédié de GID `10025` (le même que `group_add` dans `docker-compose.yml`) : `groupadd -g 10025 axion-dkim`.
- **Créer** : `dkim/generer-dkim.sh --domaine D --selecteur S --secours S2 --groupe axion-dkim`. Clés `0640 root:axion-dkim`, dossiers `0750` ; sans `--groupe` : `0600` / `0700`. Les TXT publics (noms absolus, point final) sont affichés ; publier les DEUX avant d'envoyer.
- **Créer depuis la console** (EM-14, éteint par défaut) : écrire `/etc/axion-envoi/passerelle/dkim-domaines.json` (`root:root 0644`, modèle `passerelle/dkim-domaines.example.json`), sans y mettre un domaine qui a déjà ses clés dans `/etc/axion-envoi/dkim`. Le propriétaire crée les deux clés dans la console et publie les deux TXT. Puis, ici, en root : `dkim/poser-dkim-console.sh --domaine D` (à blanc : affiche les TXT), puis `--oui`. Avant cette pose, KumoMTA ne signe pas avec ces clés. Après la pose, **et seulement après** : page « Feu vert » de la console, marquer fait le point « Clés DKIM » (le CRM ne voit pas la pose), refaire un essai à blanc, puis accorder ; un essai antérieur ne compte pas. Le script n'écrase rien. Rotation : `generer-dkim.sh --rotation`, comme ci-dessous. Clé publique perdue côté CRM : le passage à blanc la réaffiche.
- **Dossier** : le script ne change les droits QUE de ce qu'il crée. Un `--repertoire` existant doit être vide ou déjà géré par le script (marqueur `.axion-dkim`), sinon refus. Un nom de dossier commençant par « - » s'écrit `./-nom`.
- **Rotation** : `dkim/generer-dkim.sh --rotation --domaine D --secours NOUVEAU [--groupe axion-dkim]`. En rotation, le mode et le groupe sont repris du dossier existant (jamais `0600 root` par défaut) ; un `--groupe` incohérent avec le dossier est refusé. Le secours déjà publié devient principal, UN nouveau secours est généré (publier son TXT), le principal actuel n'est pas régénéré. L'ancienne clé principale reste sur disque : la supprimer à la main après expiration du TTL DNS.
- **Concurrence / panne** : création de dossier atomique (un seul lancement gagne), écriture sans écrasement (`noclobber`), en cas d'échec tout ce que le lancement a créé est retiré (aucune clé ni fichier temporaire, y compris `.principal.nouveau` / `.secours.nouveau`).
- **Banc** : l'accepteur de la liste `h=` répétée (sur-signature de From, Subject, List-Unsubscribe) dépend de la version de KumoMTA : à vérifier au banc avec un vérificateur DKIM indépendant avant tout envoi.
- **I1 (banc)** : vérifier au banc que `kumod` lit bien une clé depuis le conteneur (`docker compose exec kumod head -c1 /etc/axion-envoi/dkim/D/S.pem`). `group_add` peut être perdu si l'image change d'utilisateur ou de GID.
- **I3 (banc)** : la sur-signature KumoMTA (liste `h=` répétée) est à valider au banc avec un vérificateur DKIM indépendant, version de KumoMTA figée.
- **M3 (lots K4)** : tout lot K4 qui touche `smtp_server_message_received` / `http_message_generated` doit se greffer sur `kumomta/dkim.lua` (pas de second handler concurrent qui court-circuiterait la signature).

## Passerelle : nginx, php-fpm et AC privée (`passerelle/deploiement/`)

Deux écoutes, jamais d'adresse générique :
- `<ip-gestion>:443` (D7) : TLS 1.3 et certificat client obligatoires, même avec `ENVOI_REEL_ACTIF=false`. Le pare-feu n'y admet que `<ip-crm-prod>`. Sans certificat, avec un certificat d'une autre AC ou expiré : 401 de nginx, PHP n'est pas appelé.
- `127.0.0.1:8081` : le relais du log hook y dépose rebonds et livraisons (`loghook/INSTALLATION.md`). Sans lui, aucun retour ne remonterait au CRM. Il exige le secret partagé.

- **Installer** (après `./installer.sh --oui`) : `passerelle/deploiement/installer-passerelle.sh` (à blanc), puis `--oui`. Relançable : rien ne redémarre si rien n'a changé.
  Il masque `nginx.service` et `php8.3-fpm.service` d'Ubuntu et pose deux unités dédiées : `axion-passerelle` (php-fpm, compte `axion-passerelle` sans droits) et `axion-passerelle-web` (nginx).
- **Secrets**, créés sur le serveur, jamais dans Git : `/etc/passerelle/passerelle.env` (`0600 root`, jamais réécrit), `ac/ac.key`, `tls/serveur.key`, `client/client.key`.
  Poser `PASSERELLE_CLES` dans `passerelle.env` avec un éditeur (`openssl rand -hex 32`, même clé dans `ENVOI_SERVEUR_SECRETS`), puis `systemctl restart axion-passerelle`.
- **À remettre au CRM**, par le tunnel d'administration : `tls/ac.pem` (`ENVOI_SERVEUR_CA_PATH`), `client/client.pem` et `client/client.key` (`..._CLIENT_CERT_PATH`, `..._CLIENT_KEY_PATH`). Emplacement et droits côté CRM : `docs/envoi/JOUR-J.md`, « passerelle », étape 4. Effacer ensuite `client/client.key` du serveur.
- **Vérifier** : `--verifier` ne change rien ; code 1 s'il y a un « DEFAUT » ou un certificat expiré. Il dit « envoi reel : ALLUME » ou « ETEINT », ou refuse si `passerelle.env` a changé depuis le démarrage du service (redémarrage à faire) ou n'est pas écrit sous la forme stricte (« a reecrire ») : `ENVOI_REEL_ACTIF` une seule fois, `=true` ou `=false`, sans espace ; guillemets fermés ; pas de `\` en fin de ligne. Plus de cinq redémarrages en dix secondes : systemd refuse le suivant (`start-limit-hit`) et la passerelle reste arrêtée ; `systemctl reset-failed axion-passerelle`, puis redémarrer. Il se sert d'un certificat jetable de 5 minutes, effacé aussitôt : la clé du CRM n'est pas nécessaire. Si `PASSERELLE_CLES` est posée, il envoie aussi une vraie requête signée.
- **Revenir en arrière** : `--retour` remet la version précédente ; si elle ne fonctionne pas, l'actuelle est gardée. Une mise à jour dont le contrôle échoue revient seule. Relancer la même version la répare sans rien retirer. Passage coupé en pleine bascule : `--verifier` le signale (code 1) ; `--oui` reprend, `--retour` remet la version qui servait. Après une première pose, ou pour tout arrêter : `systemctl disable --now axion-passerelle-web axion-passerelle`.
- **Journaux** : `journalctl -t axion_passerelle` (route, code, durée, taille) et `-t axion_passerelle_php` (alertes) ; ni adresse, ni paramètre, ni contenu.
- **Certificats** : AC 10 ans, certificats 1 an. À moins de 30 jours, `--verifier` avertit (sans jamais annuler une mise à jour) ; `/v1/sante` donne `certificat_jours`. Renouveler :
  `--renouveler serveur` (même clé : une empreinte épinglée reste bonne) ; `--renouveler client` (clé neuve à remettre au CRM ; l'ancien certificat reste accepté jusqu'à son échéance). L'ancien fichier reste en `.precedent`.
- **Clé compromise** : aucun mécanisme de révocation. Déplacer `ac/`, `tls/` et `client/` hors de `/etc/passerelle`, relancer `--oui` (nouvelle AC), puis tout remettre au CRM.

## Brancher la passerelle sur KumoMTA (`PASSERELLE_KUMO_URL`)

À poser dans `/etc/passerelle/passerelle.env` (serveur d'envoi, jamais dans le dépôt), après la passerelle (section précédente) et `limites.json`, puis `systemctl restart axion-passerelle` :

```
PASSERELLE_KUMO_URL=<URL_KUMO_LOCALE>
ENVOI_REEL_ACTIF=<true_ou_false_decide_par_le_fondateur>
```

- `<URL_KUMO_LOCALE>` : l'API d'administration de KumoMTA, **locale seulement** (`http://127.0.0.1:8000`, voir « Surface exposée »). Un hôte non local est refusé au démarrage.
- La passerelle n'utilise KumoMTA (`KumoHttp`) que si `PASSERELLE_KUMO_URL` est non vide **et** `ENVOI_REEL_ACTIF` vaut exactement `true` ; sinon elle reste inactive (`KumoInactif`). Tant que le fondateur n'a pas posé `true`, rien ne part.
- Contrôle : `curl -fsS http://127.0.0.1:8000/api/check-liveness/v1` répond « OK », puis, depuis `<ip-crm-prod>`, le contrôle **signé** de `/v1/sante` avec le certificat client (`docs/envoi/JOUR-J.md`, section `limites.json`) rend 200. Un simple `curl` sans certificat est refusé : c'est voulu.
- Retour arrière, **après** « Tout arrêter » côté CRM (sinon la file déjà acceptée part quand même) : vider `PASSERELLE_KUMO_URL` (ou remettre `ENVOI_REEL_ACTIF` à autre chose que `true`), puis `systemctl restart axion-passerelle` (c'est elle qui lit ces variables).
- Suite : `docs/envoi/JOUR-J.md` (procédure complète du jour J).

## Hors périmètre K3 (restant)
(La passerelle et son AC privée sont livrées : section « Passerelle ».) Injection CRM→KumoMTA, DKIM/SPF/DMARC, réputation et chauffe de l'IP, supervision.
