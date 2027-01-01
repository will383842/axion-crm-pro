# Passerelle du serveur d'envoi (lot K2)

PHP 8.3 sans framework (ADR K0, D6). Stockage SQLite local. **Aucun envoi réel** : KumoMTA est derrière l'interface `Kumo` ; les tests utilisent `FauxKumo`, le défaut est `KumoInactif` (refuse tout).

## Contrat (aligné sur le client K1 — K1 est la source de vérité)
Source : `backend/app/Envoi/Serveur/SignatureEnvoi.php`, `ClientServeurEnvoiHmac.php`, `RejoueurCommandes.php` (PR #446) et `envoi-serveur/contrat/vecteurs-hmac.json`.
- En-têtes de requête : `X-Envoi-Workspace` (UUID), `X-Envoi-Timestamp` (fenêtre ±300 s), `X-Envoi-Nonce` (UUID, retenu 10 min, persistant), `X-Envoi-Signature` = `k=<id>,sha256=<hex>` (les formes `sha256=<hex>` et hex nu restent lues, comme K1).
- Charge signée (HMAC-SHA256, hex) : `METHODE \n chemin \n horodatage \n nonce \n workspace_id \n corps`. Le chemin est SANS requête ; pour un GET, « corps » est la chaîne de requête exacte. L'espace est dans la charge : changer l'en-tête invalide la signature.
- Réponse signée dans `X-Envoi-Signature` (`k=<id>,sha256=<hex>`) sur `REPONSE \n nonce \n workspace_id \n statut \n corps` ; le JSON contient `workspace_id`.
- Clés par espace, lues de l'environnement : `PASSERELLE_CLES='{"<uuid-espace>":"<clé>"}'` (identifiant `1`) ou, pendant une **rotation**, `{"<uuid-espace>":{"1":"<ancienne>","2":"<nouvelle>"}}` : au plus **deux clés actives** par espace, choisies par `k=<id>` de l'en-tête (sans `k`, seulement s'il n'y a qu'une clé ; la réponse est signée avec la clé choisie). **Longueur minimale 32 octets** ; clé plus courte, vide ou plus de deux clés = écartée. Base : `PASSERELLE_BASE`.
- **Nonce rejoué = 409** (contrat 26 § 1.5, comme `VerificateurHmacEnvoi`), et non 401 ; le nonce est retenu 600 s, plus que la fenêtre ±300 s (un nonce signé à +300 s est encore refusé à +599 s).
- `POST /v1/commandes/{pause|reprise|retrait}` avec le corps `{"commande_id":"<uuid>","commande":"<nom du chemin>"}` — pas de `workspace_id` (l'espace vient de la signature). Le `commande_id` est **réservé avant** l'appel KumoMTA (table `commandes_etat`) : deux requêtes concurrentes de même identifiant ne font qu'un seul appel et reçoivent la même réponse (la seconde attend, puis 503 réessayable si la première n'a pas fini). Rejouée = même réponse sans refaire l'action ; autre commande sous le même identifiant = 409. Un échec KumoMTA (502) laisse l'état « echec » : K1 rejoue avec le **même** identifiant, ce qui relance l'action. Une réservation abandonnée (processus disparu, 60 s) se reprend. L'extinction des témoins est refusée (403).
- `GET /v1/evenements?curseur=<N|vide>&depuis=<ISO 8601>&limite=1..500` : `curseur` vide au premier tirage (tout ce qui reste après la borne de purge ; `depuis` n'a d'effet que dans ce cas). Réponse : `epoque` et `evenements[]` = `{event_id, seq, type, id_injection}` avec `event_id = <espace>:<époque>:<seq>` (≤ 128 octets, format libre pour K1), et `curseur_suivant` (chaîne, jamais inférieur au curseur reçu). Les `donnees` des événements ne sortent pas. Séquence par espace sans trou ; rejeu sur 72 h (410 + `curseur_minimal` au-delà). **Reprise** : le paramètre signé `reprise=1` (seule valeur admise, sinon 400) lève la borne des 72 h pour un curseur explicite ; celle de la purge reste (410 si le curseur est sous le dernier numéro purgé). Le CRM ne l'envoie que sur `envoi:tirer-evenements <espace> --reprendre=<source>`, lancé par un humain. **Désynchronisation (B1)** : un curseur supérieur au dernier numéro, ou un paramètre `epoque` différent de celle de la base, reçoit **409** `curseur_desynchronise` (avec `epoque` et `dernier`) et une alerte de dérive. L'**époque** (16 hexadécimaux au hasard) est tirée à la création de la base et incluse dans `event_id`. **K1 mémorise l'époque reçue et la renvoie (`epoque=`) à chaque tirage** : c'est ce paramètre qui détecte une base recréée dont le compteur a rattrapé l'ancien curseur (le seul numéro ne suffirait pas). Sur 409, K1 lève une alerte critique et arrête le tirage de ce serveur (jamais d'oubli silencieux ; déblocage humain). Le tout premier tirage (aucune époque mémorisée) n'envoie pas `epoque`. `depuis` est en ISO 8601 strict (`AAAA-MM-JJThh:mm:ss[.f](Z|±hh:mm)`), sinon 400.
- Journal des commandes terminées en ajout seul (déclencheurs SQLite). Les erreurs ne donnent aucun détail.

## Vecteurs communs
`tests/contrat/vecteurs-hmac-k1.json` est une copie **octet pour octet** du fichier de K1 (`envoi-serveur/contrat/vecteurs-hmac.json`), figée par son empreinte SHA-256 dans `test_vecteurs_communs_k1_octet_pour_octet` ; dès que K1 est fusionné, le même test compare la copie au fichier partagé du dépôt. `tests/contrat/vecteurs-hmac-passerelle.json` ne contient que des cas supplémentaires propres à la passerelle (calculés en Python, indépendamment du code PHP). Le test `test_vecteur_k1_accepte_de_bout_en_bout` fait accepter par la passerelle une requête du fichier de K1.

## Rétention et purge — INACTIVE par défaut
Les `donnees` des événements peuvent contenir des adresses e-mail (données de personnes). **Règle de rétention à valider par le responsable du projet avant activation** (règle S8). Tant que `PASSERELLE_PURGE_ACTIVE` n'est pas exactement `true`, `Stockage::purger()` ne fait rien. Une fois activée, la purge supprime par **numéro** (préfixe contigu le plus ancien des événements de plus de 30 jours, jamais de trou au milieu) et mémorise le dernier numéro purgé par espace (`purge_borne`, qui ne recule jamais) : un curseur inférieur reçoit 410 au lieu d'un 200 qui sauterait des numéros. La date d'un événement est toujours celle de l'horloge, jamais fournie par l'appelant. Aucune tâche ne l'appelle encore.

## Exploitation et sécurité
- **php-fpm** : les clés viennent de l'environnement ; par défaut php-fpm vide l'environnement des workers (`clear_env = yes`). Régler `clear_env = no` dans le pool dédié (ou déclarer `env[PASSERELLE_CLES]`), avec un fichier d'environnement en `0600`, propriété du compte du pool, hors dépôt.
- **`ENVOI_REEL_ACTIF` sous php-fpm** : comme `clear_env = yes` vide l'environnement, déclarer la variable dans le pool (`env[ENVOI_REEL_ACTIF] = false` tant qu'aucun envoi réel n'est prévu, `true` ensuite) ; sinon elle est absente et la garde TLS exige un certificat client vérifié (comportement sûr, mais il faut le savoir).
- **Droits du fichier** : le code pose lui-même `0600` (umask `0077` à la création, puis `chmod` du fichier SQLite, de `-wal` et `-shm`). Le processus ne tourne pas en root.
- **TLS mutuel et AC privée** : `public/index.php` refuse (401) toute requête sans `SSL_CLIENT_VERIFY=SUCCESS` dès que `ENVOI_REEL_ACTIF` ne vaut pas explicitement `false` (variable **absente, vide**, `0` ou douteuse = envoi supposé actif). C'est une défense en profondeur ; nginx (K2-nginx / K3) reste la première barrière.
- **Commande interdite** : une commande hors liste blanche (ex. extinction des témoins) signée valablement renvoie 403 **et** déclenche une alerte de dérive (26 § 1.8, `error_log` par défaut, injectable).
- **Base illisible** : ouverte à la demande dans le `try` de `traiter()` ; 500 signé, sans détail.
- **Condition BLOQUANTE pour K4c** : la durée du client KumoMTA doit être **nettement plus courte** que `Stockage::DELAI_RESERVATION` (60 s), sinon une réservation « en_cours » est reprise pendant que le premier appel court encore et la commande s'exécute deux fois. Garde en code : `Kumo::DELAI_MAX_SECONDES` (20) et `Kumo::delaiMaximal()` ; `Passerelle` refuse un client dont le délai est ≥ `DELAI_RESERVATION`, et un test parcourt toutes les implémentations de `src/` (le futur client K4c y est pris automatiquement).
- **Contrôle de la séquence** : `Stockage::trous()` est un contrôle SQL (`COUNT(*) = dernier - dernier_purge`, `MIN = purge + 1`, `MAX = dernier`) ; les plages exactes ne sont calculées (SQL, fenêtre `LAG`) qu'en cas d'anomalie. `evenements_cree_le` (index couvrant) sert `curseurMinimal`, `curseurDepuis` et la purge.
- **Kit de conformité (26 § 3.5)** : `infra/serveur-envoi/tests/conformite/` — suite PHPUnit indépendante du code de la passerelle, paramétrée par `PASSERELLE_URL`, `PASSERELLE_WORKSPACE`, `PASSERELLE_CLE` (clé de TEST), `PASSERELLE_CLE_ID`, `PASSERELLE_CURSEUR_PURGE`. `lancer.sh` la lance en CI contre une passerelle locale (`php -S`, faux KumoMTA, base jetable). Cas : signature fausse 401, horodatage à ±6 min 401, nonce rejoué 409, commande rejouée = même réponse, curseur trop grand 409, 410 sous la borne de purge, réponse signée avec le nonce. **Dette nommée** (hors kit pour l'instant) : cas de rotation de clé `k=<id>`, corps de commande invalide (400), commande interdite (403), concurrence de `commande_id`, limite/`depuis` invalides, TLS mutuel (relève de nginx, K2-nginx/K3), exécution contre le banc K3.
- **Sens des flux (plan 33, l. 69)** : « pousse ⇒ tirage » : la passerelle ne pousse rien vers le CRM ; K1 **tire** (`GET /v1/evenements`) et ouvre toutes les connexions.

## Garde-fous locaux (lot 1 bis) — à déployer AVANT `ENVOI_REEL_ACTIF`
`/etc/axion-envoi/passerelle/limites.json` (modèle : `limites.example.json`), `root:root 0644`, monté en **lecture seule** ; le CRM n'a aucune route pour l'écrire. Absent, invalide, modifiable par le groupe ou les autres, ou appartenant au compte de la passerelle (`posix_geteuid()`) : **503** `limites_indisponibles`.
- **422** `from_interdit` (domaine From/Return-Path hors liste, suspendu ou interdit) ou `lien_interdit` (lien ou image hors `hotes_liens`, partie illisible). `hotes_liens` doit contenir l'hôte de désinscription de chaque domaine.
- **Une seule forme de message est admise**, celle de `ComposeurMessage` : `multipart/alternative` à frontière entre guillemets, `text/plain` puis `text/html` en `charset=UTF-8` et quoted-printable strict, noms d'en-tête stricts, ni CR/LF nu ni octet ESC. Pièce jointe, autre type ou autre encodage : refus. Changer le composeur impose de changer `ControleAbus` et `tests/contrat/message-composeur.eml`.
- Le HTML est lu par un analyseur HTML5 (`masterminds/html5`, extensions PHP `dom` et `iconv`). **Refusés d'office** : balisage bancal, `<style>` et attribut `style`, toute balise `meta` autre que `<meta charset="UTF-8">`, `<script>`, `<svg>`, `<math>`, `<noscript>`, `<template>`, `<iframe>`, `<?…?>`, CDATA. Les gabarits du CRM doivent donc être bien formés.
- **Bornes de temps** du HTML : 200 000 octets, 5 000 balises, 2 000 attributs, 100 niveaux ; au-delà, `lien_interdit`.
- **429** `plafond` : jour (civil, Europe/Paris) et heure par espace, jour par domaine expéditeur, jour global. Pose une **pause** (`pause_abus`) que la reprise du CRM ne lève pas : `php bin/lever-pause-abus.php <uuid-espace>` sur le serveur, après avoir relevé le plafond.
- **429** `debit` : simple freinage à la minute (tous espaces), sans pause.
- Monter un palier = éditer `limites.json` (et `version`, visible dans `GET /v1/sante`). Les plafonds du serveur restent supérieurs ou égaux à ceux du CRM.
- Reste à faire : `GET /v1/compteurs` et le rapprochement horaire côté CRM.

## Clés DKIM à la demande de la console (EM-14)
`POST /v1/commandes/dkim_generer` (contrat : `envoi-serveur/contrat/README.md`). Éteint tant que `/etc/axion-envoi/passerelle/dkim-domaines.json`
(modèle : `dkim-domaines.example.json`) n'existe pas : `{"<uuid-espace>": ["domaine", …]}`, `root:root 0644`, un domaine pour un seul espace. Le CRM ne
peut ni la lire, ni l'étendre ; invalide, modifiable par d'autres ou appartenant au compte de la passerelle : 503.
Les clés naissent dans `/var/lib/passerelle/dkim/<domaine>/` (`0700`, clés `0600`, compte de la passerelle), avec la disposition de
`dkim/generer-dkim.sh`. KumoMTA ne lit pas ce dossier : root les pose avec `dkim/poser-dkim-console.sh` (RUNBOOK, « DKIM (K5) »). Autres chemins, pour
un essai : `PASSERELLE_DKIM` et `PASSERELLE_DKIM_DOMAINES`.

## Arrêt durable (« Tout arrêter »)
`src/Arret.php` écrit `/var/lib/axion-arret/etat` (`PASSERELLE_ARRET` pour un essai), lu par `kumomta/arret.lua` avec les mêmes règles ; exploitation : `../RUNBOOK.md`.
La base donne l'ordre (`arrets_ordre`, ajout seul) : une pause prend un rang à chaque exécution, une reprise garde celui de sa première réception et ne
lève que les pauses d'avant, sinon **409** `reprise_depassee`. Double d'une commande déjà réussie : même réponse, sans effet. Pause ou reprise en cours sur le
même espace : la reprise attend puis rend 503 `commande_en_cours` ; la pause suspend quand même, puis rend 502 pour être renvoyée. `GET /v1/sante` réécrit
un fichier en retard sur la base et n'ouvre jamais rien.
Après un redémarrage du moteur, ses suspensions sont inconnues (404) : la reprise demande alors la liste (`GET /api/admin/suspend/v1`) et lève celles
de l'espace. Forme de liste inattendue : 502, l'arrêt reste.

## Tests
```bash
cd infra/serveur-envoi/passerelle && composer install && vendor/bin/phpunit
```
Exécutés par le workflow dédié `.github/workflows/passerelle-envoi.yml` (filtré par chemin, `contents: read`).

## Limites connues
- Pas encore de client KumoMTA réel (K4c), ni d'ingestion du log hook (K7) : `Stockage::ajouterEvenement` est le point d'entrée prévu (type `^[a-z][a-z0-9_]{0,63}$`, `id_injection` chaîne ≤ 128 octets).
- nginx, php-fpm, AC privée et TLS mutuel : `deploiement/` (voir `../RUNBOOK.md`, « Passerelle ») ; nftables : K3. Un `DROP TABLE` par un accès direct au fichier n'est pas bloquable en SQL : droits `0600`, processus non root.
- `infra/serveur-envoi/tests/lancer-tests.sh` ignore, pour le scanner de littéraux, le seul fichier `passerelle/composer.lock` (URL de paquets générées par Composer, non éditables) ; `vendor/` n'est pas versionné.

## Étiquettes d'envoi (ENV-L1-ETIQ)
`POST /v1/injections` accepte un champ facultatif `source` : le nom d'une source, ou son IP. La passerelle compose `X-Tenant: <espace>.<source>.<ip>` (IP écrite avec des tirets) et
`X-Campaign: <id_injection>` et `X-Nom-Annonce: <nom de l'IP>` ; `kumomta/etiquettes.lua` les vérifie puis les retire avant la signature DKIM (un message
qui les porte déjà : 422). Sources : `/etc/axion-envoi/sources.json`, `{"ip-1": {"ip": "<ip>", "ehlo": "<nom>"}}`, 8 au plus (`PASSERELLE_SOURCES`
pour un autre chemin). Liste invalide : 503 `sources_invalides` ; plusieurs sources sans champ : 503 `source_requise` ;
inconnue : 422 `source_inconnue` ; espace suspendu : 503 `espace_en_pause`. Pause : une suspension par source.
**Pause et liste fausse** : la pause suspend toute source lisible (même si son IP est fausse) et toute source déjà vue, avec son IP, dans une liste
valide (table `sources_vues`, ajout seul : fichier illisible, source renommée, IP changée), PUIS répond 502 et alerte
`sources_invalides` ; K1 rejoue. Seul un fichier illisible jamais lu auparavant ne suspend rien. `sources.lua` contrôle les
IP comme PHP (cas communs : `../tests/cas-ip.txt`).
**Nom annoncé** : `ehlo` est le nom que KumoMTA annonce (EHLO, `ehlo_domain` de la source) depuis cette IP : celui de son DNS inverse, un par IP,
jamais partagé, obligatoire même avec une seule IP. Sans lui, la liste est invalide. `GET /v1/sante` rend ces noms (`noms_annonces`), le contrôle DNS
du CRM les compare au DNS inverse. KumoMTA refuse (451) un message si SA liste donne un autre nom : ce que le CRM contrôle est ce qui est annoncé.
Cas communs : `../tests/cas-noms.txt`.
**Reprise du même `id_injection`** : après un 429 ou un 503 où rien n'est parti (pause, sources, connexion refusée), la
réservation est rendue et un message recomposé est accepté. Délai dépassé ou coupure APRÈS connexion au moteur, ou processus
disparu en cours d'appel : 504 `issue_incertaine`, jamais rendue, jamais renvoyée. Issue connue ou en cours et autre corps : 409.
Le CRM envoie l'IP liée au domaine d'envoi (`envoi:domaine-ip`) dès que l'espace a connu plusieurs IP ; avec une seule, il n'envoie pas
le champ. Une IP absente de la liste est refusée, jamais remplacée par une autre.
**Changer l'IP d'une source** : KumoMTA compare l'IP de l'étiquette à SA liste, à l'entrée puis au départ. Tant qu'il lit l'ancien
fichier, il refuse (451, donc 503 `indisponible` et attente côté CRM) ; après `systemctl restart kumomta-envoi`, tout repart. Un message
resté en file pour l'ancienne IP attend et ne part jamais par la nouvelle ; il expire si l'ancienne IP ne revient pas. `installer.sh`
signale un KumoMTA à redémarrer. Passerelle et politique Lua vont ensemble : si une seule est à jour, tout attend, rien ne part.
Côté CRM, `espace_en_pause`, `source_requise`, `source_inconnue`, `sources_invalides`, `indisponible` et `injection_en_cours` sont une
attente (sans compteur) ; hors pause, une alerte par espace, par cause et par heure.
Reprise : un 404 du moteur (suspension expirée, remplacée ou perdue) compte comme levée.
`sources.json` est monté dans KumoMTA comme fichier seul : après l'avoir REMPLACÉ (`mv`, `install`, la plupart des
éditeurs), le conteneur garde l'ancien alors que la passerelle lit le nouveau. Redémarrer `kumomta-envoi.service`.
Retrait : un rebond `campaign=<id>` sans tenant, seulement pour une cible injectée par l'espace.
