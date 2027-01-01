# Jour J — procédure ordonnée de bascule vers l'envoi réel (version complète, lot X9-B)

Règle : **le fondateur** est seul à poser `ENVOI_REEL_ACTIF=true`. Aucun agent, aucun lot ne le touche.
Chaque étape = geste, commande exacte, **contrôle qui prouve que l'étape est faite**, retour arrière.
Toutes les commandes citées existent (`php artisan list`) ; un test (`VariablesEnvoiDocumenteesTest`) le vérifie.
Dans toute la procédure, `<ID_ESPACE>` est l'identifiant de l'espace de travail du CRM.

Le dépôt est public : les vraies valeurs ne vont **jamais** dans le dépôt, seulement sur les serveurs. Dans ce document,
chaque valeur à acheter ou à poser est un marqueur : `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_10>`, `<IP_ENVOI_1>` à `<IP_ENVOI_3>`, `<IP_GESTION>`,
`<SOURCE>`, `<AUTEUR>`, `<SELECTEUR_DKIM>`, `<BOITE_RAPPORTS_DMARC>`, `<HELO_1>`, `<FOURNISSEUR_TEMOIN>`. Remplacer chaque marqueur par la vraie
valeur sur le serveur, jamais dans une PR. Exemples : `*.example.test`, `192.0.2.0/24`.

**Cible : 10 domaines de prospection et 3 IP.** « Prospection » désigne ici tous les domaines achetés pour écrire à froid :

| Domaines | Rôle | Flux dans le CRM | IP |
|---|---|---|---|
| `<DOMAINE_ENVOI_1>` à `_4` | entreprises | `prospection` | `<IP_ENVOI_1>` |
| `<DOMAINE_ENVOI_5>` à `_7` | entreprises | `prospection` | `<IP_ENVOI_2>` |
| `<DOMAINE_ENVOI_8>` | secours, sans campagne | `prospection` | `<IP_ENVOI_2>` |
| `<DOMAINE_ENVOI_9>` et `_10` | réseau d'apporteurs | `reseau`, dans son propre espace | `<IP_ENVOI_3>` |

**Une campagne = un public, un texte, UN SEUL domaine.** À l'étape « Départ », choisir les boîtes d'un seul domaine : la campagne part de lui
seul, et s'il est indisponible elle attend. Sans boîte choisie, elle part du premier domaine prêt : ne pas le laisser au hasard.

**Le réseau d'apporteurs n'a pas encore de départ** sur `main` : une campagne adressée au réseau ne se valide pas et le séquenceur ne lit que les
inscriptions « entreprises ». Ses deux domaines restent verrouillés jusqu'à ce que ce lot existe. Les gestes ci-dessous portent sur les domaines 1 à 8.

**Le segment « entreprises » est FERMÉ** tant que le fondateur ne l'ouvre pas. Fermé, les domaines 1 à 8 ne portent que les campagnes vers les
organisateurs d'événements et les fédérations : une entreprise sans étiquette d'un de ces deux segments ne reçoit rien. Préparer les
campagnes du J0 en conséquence. **Les médias ne reçoivent aucune campagne**, que le segment soit ouvert ou non (c'est voulu) : on les contacte
un par un. Pour l'ouvrir, d'abord faire confirmer par le site que la liste des apporteurs est complète, puis (30 jours au plus après) :

```bash
php artisan envoi:segment-entreprises <ID_ESPACE> ouvrir --auteur="<AUTEUR>" --motif="Ouverture décidée après confirmation du site" --confirmation="la liste des apporteurs est complète" --confirmee-par="<AUTEUR>" --confirmee-le=<AAAA-MM-JJ>
```

Si la liste est reçue en entier mais que des apporteurs sans SIREN sont acceptés, la phrase est `"la liste des apporteurs est reçue en entier, exceptions sans SIREN acceptées"`
et `--exceptions-acceptees-par="<QUI>"` est obligatoire. La même chose se lance depuis l'atelier « Type entreprises » (`docs/envoi/ALLUMAGE-PARTENAIRES.md`).

`--confirmee-par` : la personne qui a confirmé la liste, sans adresse e-mail. La commande refuse, en disant pourquoi, si une pièce manque, si le CRM
ne connaît aucun apporteur ou si l'un d'eux n'a pas d'adresse connue. **Contrôle** : elle répond « OUVERT (journalisé) ». L'adresse d'un apporteur
reste toujours écartée ; son entreprise ne l'est que si le CRM connaît une adresse qui la désigne (`docs/envoi/ALLUMAGE-PARTENAIRES.md`). **Retour arrière**, à tout moment : la même commande avec `fermer`, `--auteur` et `--motif` ; les inscriptions attendent.

Un seul domaine et une seule IP restent possibles : les mêmes étapes, une seule ligne. Les gestes répétés se font **en lot** (section « Commandes
en lot ») et se cochent dans le **tableau de suivi** (section finale, à copier HORS dépôt).

## Avant de commencer : deux machines, et comment taper les commandes

- **Serveur d'envoi** : en root, commandes `systemctl` et `installer-passerelle.sh`.
- **Serveur du CRM** : le CRM y tourne en **conteneurs**. À chaque session, coller d'abord ce bloc (en root). Toutes les commandes `php artisan` et
  `recreer` de ce document s'y collent ensuite telles quelles :

```bash
cd /opt/axion-crm-pro
export COMPOSE_FILE="docker-compose.yml:docker-compose.prod.yml"   # sans lui, une recréation publierait les ports de la base
php() { if [ -t 0 ]; then docker compose exec api php "$@"; else docker compose exec -T api php "$@"; fi; }
recreer() ( set -e   # fait relire .env ; mêmes gestes qu'un déploiement, sans changer de version
  . infra/scripts/arret-propre-files.sh
  verrouiller_mise_en_ligne
  arreter_files_avant_maj axion-crm-horizon axion-crm-scheduler
  docker compose up -d --no-build --force-recreate --no-deps api horizon scheduler
  desarmer_relance_files
  docker compose restart caddy
)
docker compose exec -T postgres psql -U axion -d axion_crm -c 'select id, name from workspaces where deleted_at is null'   # <ID_ESPACE>
```

- **Un nom ou un motif se colle entre guillemets doubles** (`--auteur="<AUTEUR>"`, `--motif="…"`) : sans eux, une espace coupe la valeur et une
  apostrophe bloque le terminal. Entre ces guillemets : apostrophes et espaces admises, mais ni guillemet double, ni `$`, ni accent grave, ni `\`, ni `!`.
- **Les nombres s'écrivent sans espace** (`5000`, jamais `5 000`) : un nombre écrit avec une espace n'est lu que jusqu'à l'espace (ici `5`).
- **`.env`** : `/opt/axion-crm-pro/.env`. Il n'est lu qu'à la **création** des conteneurs : après **chaque** modification, lancer `recreer`, seul sur sa
  ligne. Vider le cache de configuration ne suffit pas. Coupure de quelques secondes ; l'attente des travaux en cours peut durer 20 minutes.
- Contrôle après chaque `recreer`, pour chaque variable non secrète changée (jamais un secret : il s'afficherait) :
  `for s in api horizon scheduler; do docker compose exec -T $s printenv ENVOI_REEL_ACTIF; done` : trois fois la valeur voulue.
- Un déploiement garde les réglages `ENVOI_*` de `.env` et le volume `storage`. Il **efface tout autre fichier** posé dans un conteneur.

## À ACHETER / À FAIRE PAR LE FONDATEUR

Aucun prix, aucun secret, aucune référence d'achat dans cette liste. Cocher chaque ligne (hors dépôt) avant l'étape citée.

| # | À acheter ou à faire | Marqueur de la valeur obtenue | Étape |
|---|---|---|---|
| 1 | Acheter les **10 domaines d'envoi** (distincts du domaine principal) et les **verrouiller** aussitôt (section « Point de départ ») | `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_10>` | J-30 |
| 2 | Acheter le **serveur d'envoi** (Ubuntu 24.04, distinct de la prod du CRM) | `<IP_GESTION>` | J-30 |
| 3 | Obtenir **3 IP d'envoi dédiées** (IPv4 uniques, hors route par défaut) | `<IP_ENVOI_1>` à `<IP_ENVOI_3>` | J-30 |
| 4 | Faire **ouvrir le port 25 sortant** chez l'hébergeur (réponse écrite de l'hébergeur) | — | J-30 |
| 5 | Mettre en service chez le registraire **chaque domaine prêt** (SPF, DKIM, DMARC, rebond : section « Mettre un domaine en service ») | `<SELECTEUR_DKIM>` | J-21 |
| 6 | Faire poser chez l'hébergeur le **PTR** (DNS inverse) de chaque IP (`<IP_ENVOI_1>` à `_3`) vers son nom (`<HELO_1>` à `<HELO_3>`), puis publier le A de chaque nom | `<HELO_1>` à `<HELO_3>` | J-21 |
| 7 | S'inscrire à **Postmaster Tools** (Google) et à **SNDS / JMRP** (Microsoft) pour les domaines en service et leurs IP | — | J-21 |
| 8 | Créer les **boîtes témoins** chez les fournisseurs à tester (jamais d'adresse dans le dépôt) | `<FOURNISSEUR_TEMOIN>` | J-20 |
| 9 | Prendre la **décision juridique D11** (adresses générales, repli) : écrite, datée ; sans elle `envoi.repli_generique` reste éteint | — | avant J0 |
| 10 | Poser `ENVOI_REEL_ACTIF=true` soi-même, **sur les deux serveurs** (passerelle, puis CRM), **mode témoins actif** (voir « Écrire aux témoins AVANT le feu vert ») ; puis, trois jours verts plus tard, donner le **feu vert écrit** à l'écran « Feu vert » | — | J-3, puis J0 |

Variables de l'envoi (toutes posées dans le `.env` du serveur du CRM, jamais dans le dépôt ; le modèle est `.env.example`) :
`ENVOI_REEL_ACTIF`, `ENVOI_PLAFOND_JOUR`, `ENVOI_RELEVE_ACTIF`, `ENVOI_FOURRE_TOUT_ESPACE`, `ENVOI_FOURRE_TOUT_BOITES`, `ENVOI_TEMOINS_RELEVE_ACTIF`,
`ENVOI_PLAFOND_GLOBAL_JOUR`, `ENVOI_PLAFOND_GLOBAL_BORNE`, `ENVOI_JOURNAL_VERROU_SECONDES`, `ENVOI_CHAUFFE_PALIER_MAX`, `ENVOI_CLE_EMPREINTE`, `ENVOI_CLE_EMPREINTE_PERSONNES`, `ENVOI_CLES_CODES_CAMPAGNE`, `ENVOI_CLE_CODES_CAMPAGNE_VERSION`,
`ENVOI_CLE_DESINSCRIPTION`, `ENVOI_DESINSCRIPTION_VALIDITE_JOURS`, `ENVOI_DESINSCRIPTION_HOTE`,
`ENVOI_DESINSCRIPTION_URL_APP`, `ENVOI_DESINSCRIPTION_URL_API`, `ENVOI_CONTACT_DESINSCRIPTION`, `ENVOI_K1_ACTIF`,
`ENVOI_SERVEUR_URLS`, `ENVOI_SERVEUR_SECRETS`, `ENVOI_SERVEUR_CLE_ID`, `ENVOI_SERVEUR_CLE_IDS`,
`ENVOI_SERVEUR_CA_PATH`, `ENVOI_SERVEUR_CLIENT_CERT_PATH`, `ENVOI_SERVEUR_CLIENT_KEY_PATH`,
`ENVOI_SERVEUR_EMPREINTE_CLE`, `ENVOI_SERVEUR_CONNECT_TIMEOUT`, `ENVOI_SERVEUR_TIMEOUT`, `ENVOI_SERVEUR_ACCES_CLE`,
`ENVOI_SMTP_DELAI_4XX_MINUTES`, `ENVOI_SMTP_DELAI_BOITE_BLOQUEE_MINUTES`, `ENVOI_DNS_DOMAINES`,
`ENVOI_LISTES_NON_FIABLE_BLOQUE_APRES_MINUTES`, `ENVOI_LISTES_IPS`, `LISTES_NOIRES_RESOLVEUR`, `ENVOI_SANTE_ACTIF`.

## J-30 — achats (le fondateur)
- Geste : lignes 1 à 4 du tableau ci-dessus.
- Contrôle : les quatre lignes sont cochées, les références sont notées hors dépôt, et l'hébergeur a confirmé par écrit
  l'ouverture du port 25 sortant.
- Retour arrière : annuler l'achat chez le fournisseur ; rien n'est posé dans le CRM.

## J-30 — point de départ : chaque domaine est verrouillé

Tant qu'un domaine n'envoie pas, personne ne doit pouvoir écrire en son nom. Dès l'achat, pour les 10 domaines :

| Nom | Type | Valeur |
|---|---|---|
| `<DOMAINE_ENVOI_n>` | TXT (SPF) | `v=spf1 -all` |
| `_dmarc.<DOMAINE_ENVOI_n>` | TXT (DMARC) | `v=DMARC1; p=reject; sp=reject; adkim=s; aspf=s` |

- Un domaine **non prêt reste verrouillé** : c'est aussi l'état des domaines du réseau.
- **Domaines 1 à 8 : les ajouter au CRM le jour de l'achat** (section suivante). Un domaine n'envoie qu'après **21 jours comptés depuis son AJOUT
  au CRM**, pas depuis son achat : ajouté à J-21, il ne serait pas prêt au J-3 des témoins. L'ajout n'envoie rien.
- **Ne pas les mettre dans `ENVOI_DNS_DOMAINES` ni dans `limites.json`** avant leur mise en service (J-21). Les domaines du réseau ne sont **pas**
  ajoutés au CRM.
- **Sur un espace qui envoie déjà** : ne pas ajouter un domaine resté verrouillé (un domaine du CRM sans contrôle DNS vert arrête l'envoi de tout
  l'espace). Faire sa mise en service le jour même de son ajout ; il attendra ensuite ses 21 jours sans gêner les autres.
- Contrôle : une interrogation DNS publique des deux noms rend exactement ces deux valeurs.
- Retour arrière d'une mise en service : remettre ces deux valeurs, après `php artisan envoi:tout-arreter <ID_ESPACE>` si le domaine envoyait.

## J-30 — produit Envoi actif et domaines ajoutés au CRM
- Commande, une fois : `php artisan produits:activer <ID_ESPACE> envoi` (sans le produit, tous les écrans « Envoi » répondent « introuvable »).
- Même geste sans terminal : GitHub, « Actions », « Envoi — produit de l'espace », action `activer`, confirmation `OUI` (envoi réel et relève éteints,
  sinon refusé). Contrôle : action `etat`, le journal dit « produit envoi : actif ». Retour arrière : action `suspendre`, confirmation `OUI`.
- Geste : écran Envoi, « Domaines », « Ajouter un domaine », pour `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_8>` (flux `prospection`).
- Contrôle : les huit domaines sont dans la liste. Noter hors dépôt la date du jour + 21 jours : aucun message ne part de ces domaines avant.
- Attendu jusqu'à la mise en service, envoi éteint : le journal rappelle une fois par jour (avertissement) que le résolveur des listes noires et la configuration DNS de ces domaines manquent.
- Retour arrière : aucun retrait, rien n'est effacé ; un domaine ajouté et jamais mis en service reste verrouillé chez le registraire et n'envoie rien.
  Le produit : `php artisan produits:suspendre <ID_ESPACE> envoi`.

## J-21 — serveur installé
Suivre les sections J-21 **dans l'ordre du document**. **La passerelle est mise à jour AVANT le CRM**, à l'installation comme à chaque mise à jour.
**Aucun envoi entre les deux** : un CRM pas encore à jour compte un refus de la passerelle comme un échec, et arrête le contact au dixième.
Si l'envoi réel tourne déjà : `php artisan envoi:tout-arreter <ID_ESPACE>` avant ; après, `php artisan envoi:reprendre <ID_ESPACE> --auteur="<QUI>"`
(elle lève aussi « Tout arrêter » : s'il était déjà armé avant la mise à jour et reste voulu, ne pas la lancer ; section « Coupure »).
- Geste : `infra/serveur-envoi/RUNBOOK.md`, « Installer (une fois) », puis « DKIM (K5) ». S'arrêter là : la suite est ci-dessous.
- Contrôle, sur le serveur d'envoi : `curl -fsS http://127.0.0.1:8000/api/check-liveness/v1` répond « OK ».
- Retour arrière : `systemctl disable --now kumomta-envoi` sur le serveur d'envoi ; rien n'est encore posé dans le CRM.

## J-21 — passerelle (nginx, php-fpm, AC privée)

Le CRM la joint à une **seule adresse, partout la même : `https://<IP_GESTION>`**. Le certificat est émis pour cette IP : un nom d'hôte serait refusé.
Le pare-feu n'y admet que le CRM. Détail : `infra/serveur-envoi/RUNBOOK.md`, « Passerelle ».
1. Sur le serveur d'envoi, en root, depuis `infra/serveur-envoi/passerelle/deploiement` : `./installer-passerelle.sh` (à blanc), puis `./installer-passerelle.sh --oui`.
2. Créer la clé HMAC de l'espace (`openssl rand -hex 32`) et l'écrire avec un éditeur dans `/etc/passerelle/passerelle.env` :
   `PASSERELLE_CLES='{"<ID_ESPACE>":"<CLE_HMAC>"}'`, puis `systemctl restart axion-passerelle`. Laisser `PASSERELLE_KUMO_URL` vide et `ENVOI_REEL_ACTIF=false`.
3. Copier par le poste d'administration, dans `/root/passerelle-crm/` (dossier `0700`) du serveur du CRM : `/etc/passerelle/tls/ac.pem`,
   `/etc/passerelle/client/client.pem` et `/etc/passerelle/client/client.key`.
4. Sur le serveur du CRM, les poser dans le volume `storage`, le seul que voient `api`, `horizon` et `scheduler` (dossier `0700`, fichiers `0600`,
   compte `www-data` du conteneur). Ailleurs sur l'hôte, le CRM ne les voit pas ; ailleurs dans le conteneur, un déploiement les efface :

```bash
docker compose exec -T -u root api install -d -m 0700 -o www-data -g www-data storage/envoi-serveur
for f in ac.pem client.pem client.key; do
  docker compose exec -T api sh -c "umask 077; cat >storage/envoi-serveur/$f.tmp && mv storage/envoi-serveur/$f.tmp storage/envoi-serveur/$f" </root/passerelle-crm/$f
done
for s in api horizon scheduler; do docker compose exec -T $s sh -c 'cd storage/envoi-serveur && cat ac.pem client.pem client.key >/dev/null' && echo "$s : lisibles"; done
```

   Attendu : trois fois « lisibles ». Effacer ensuite **toutes** les copies de passage : `/root/passerelle-crm/`, les fichiers restés sur le
   poste d'administration (`client.key` surtout) et, sur le serveur d'envoi, `/etc/passerelle/client/client.key`.
   Ces fichiers ne sont pas dans la sauvegarde de la base : volume perdu (`down -v`, serveur refait) = `--renouveler client`, puis cette étape.
- Contrôle, sur le serveur d'envoi : `./installer-passerelle.sh --verifier` rend le code 0, avec « requete signee acceptee ». Seul avertissement admis ici : `limites.json` absent.
- Contrôle, depuis un conteneur du CRM : `docker compose exec -T api curl -sS --cacert storage/envoi-serveur/ac.pem https://<IP_GESTION>/v1/sante`
  affiche `{"erreur":"certificat_client_requis"}`.
  La passerelle est joignable et refuse un appel sans certificat, comme prévu. Aucune réponse : pare-feu ou `IP_CRM_PROD` faux.
- Retour arrière après une **première pose** : `systemctl disable --now axion-passerelle-web axion-passerelle` (les secrets restent dans `/etc/passerelle`).
  Après une mise à jour : `./installer-passerelle.sh --retour`.

## J-21 — identité de l'expéditeur (AVANT `limites.json`)
Sans raison sociale, adresse postale et bloc d'information, **aucun message ne se compose**, essais aux témoins compris.
- Geste : écran Envoi, « Réglages », « Identité de l'expéditeur ». Saisir l'entité, l'adresse postale, la signature et, dans le champ
  « Texte placé sous chaque message (obligatoire) », le texte entier : qui écrit, pourquoi, **d'où vient l'adresse**, et comment s'opposer. Puis « Enregistrer ».
  Tant que le champ est vide, l'écran propose un texte : il n'est repris qu'à la demande, et tous ses passages « [à compléter …] » doivent être
  remplacés avant l'enregistrement. Aucune accolade ; 4 000 caractères au plus. Le texte se colle tel quel, apostrophes et guillemets compris.
- Contrôle : « Identité enregistrée. », puis **recharger la page et relire le bloc EN ENTIER** dans le champ (le faire défiler jusqu'à la
  dernière ligne) et le comparer à l'original. Les hôtes des liens cités iront dans `limites.json`.
- Retour arrière : rien n'est effacé (chaque enregistrement ajoute une version) ; enregistrer de nouveau le bon texte, la dernière version fait foi.

## J-21 — garde-fous du serveur d'envoi (`limites.json`), AVANT `PASSERELLE_KUMO_URL`

Le serveur d'envoi refuse seul ce qui sort de ce fichier, même si le CRM se trompe. Sans lui, ou s'il est invalide, il répond 503
`limites_indisponibles` : rien ne part, rien n'est perdu. Le CRM ne peut ni l'écrire ni le lire.

**1. Préparer** `/root/limites.json` sur le serveur d'envoi, à partir de `infra/serveur-envoi/passerelle/limites.example.json`. Toutes les
clés sont obligatoires, aucune autre n'est admise ; les nombres sont des entiers ; les noms sont en minuscules, sans `https://` ni `*`.

| Clé | Contenu |
|---|---|
| `version` | entier, à augmenter à **chaque** modification : c'est lui qu'on relit au contrôle |
| `domaines_from` | les domaines d'envoi **en service** (au départ `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_8>`) |
| `hotes_liens` | **tous** les hôtes de liens et d'images admis (liste ci-dessous) |
| `domaines_interdits` | domaines jamais admis, sous-domaines compris. L'emporte sur `hotes_liens` : ne pas y mettre un domaine dont dépend l'hôte de désinscription |
| `domaines_suspendus` | domaines d'envoi à arrêter tout de suite, sans toucher au CRM |
| `plafonds` | `jour` et `heure` par espace, `domaine_jour` par domaine d'envoi, `global_jour` pour tout le serveur |
| `debit_minute` | messages par minute, tous espaces confondus ; 1 au moins (à 0, le fichier est refusé : pour tout couper, voir « Coupure ») |

`hotes_liens`, nom **exact** (un domaine n'admet pas ses sous-domaines ; `www.` se déclare à part) :
- l'hôte du lien de désinscription, présent dans **chaque** message : celui de `ENVOI_DESINSCRIPTION_URL_APP` ou `ENVOI_DESINSCRIPTION_URL_API`
  (selon `ENVOI_DESINSCRIPTION_HOTE`) ; si `ENVOI_DESINSCRIPTION_PAR_DOMAINE=true`, **un hôte par domaine**, `<PRÉFIXE>.<DOMAINE_ENVOI_1>` à
  `<PRÉFIXE>.<DOMAINE_ENVOI_8>` (`<PRÉFIXE>` = `ENVOI_DESINSCRIPTION_PREFIXE`) ;
- tout hôte cité dans le **pied de message** (identité et bloc d'information, écran « Réglages → Identité ») : un seul oubli bloque tous les messages ;
- les hôtes des liens et images des campagnes. Un lien autorisé dans le CRM (« Autoriser ces liens ») reste sans effet tant que son hôte n'est pas ici.

Plafonds : **supérieurs ou égaux** à ceux du CRM (`ENVOI_PLAFOND_JOUR`, `ENVOI_PLAFOND_GLOBAL_JOUR`, ce dernier ne pouvant dépasser
`ENVOI_PLAFOND_GLOBAL_BORNE`), qui doivent freiner les premiers.
Atteindre un plafond du serveur met l'espace en **pause** jusqu'à un geste humain. Dépasser `debit_minute` ne met rien en pause : le CRM
réessaie après le délai demandé par le serveur (60 secondes), et donne une alerte par heure au plus.

**2. Poser**, en `root:root 0644`. Le fichier est refusé s'il est modifiable par le groupe ou les autres, ou s'il **appartient au compte de la passerelle** :

```bash
install -d -o root -g root -m 0755 /etc/axion-envoi/passerelle
python3 -m json.tool /root/limites.json >/dev/null && install -o root -g root -m 0644 /root/limites.json /etc/axion-envoi/passerelle/limites.json
stat -c '%U:%G %a' /etc/axion-envoi/passerelle/limites.json   # attendu : root:root 644
```

Le fichier est relu à chaque requête : aucun redémarrage. Un autre chemin se donne par `PASSERELLE_LIMITES`. Dans un conteneur : montage en lecture seule.

**3. Contrôler** `limites_version` dans une réponse **signée** de `/v1/sante` (une réponse sans signature est un 401 et ne prouve rien).
Depuis un **conteneur** du CRM : ouvrir `docker compose exec api bash`, y coller ce bloc, puis `exit`. Un contrôle depuis l'hôte peut être vert alors
que le CRM ne voit pas ses fichiers. La clé est saisie à l'invite. Le CRM lui-même n'interroge pas le serveur tant que `ENVOI_REEL_ACTIF` est faux :

```bash
D=/var/www/html/storage/envoi-serveur
read -rsp 'Clé HMAC de la source : ' CLE; export CLE; echo
WS=<ID_ESPACE>; TS=$(date +%s); NONCE=$(cat /proc/sys/kernel/random/uuid)
SIG=$(printf 'GET\n/v1/sante\n%s\n%s\n%s\n' "$TS" "$NONCE" "$WS" | php -r 'echo hash_hmac("sha256", stream_get_contents(STDIN), getenv("CLE"));')
curl -sS --cacert $D/ac.pem --cert $D/client.pem --key $D/client.key \
  -H "X-Envoi-Workspace: $WS" -H "X-Envoi-Timestamp: $TS" -H "X-Envoi-Nonce: $NONCE" -H "X-Envoi-Signature: k=1,sha256=$SIG" \
  -D - https://<IP_GESTION>/v1/sante; unset CLE
```

- Remplacer `k=1` par la valeur de `ENVOI_SERVEUR_CLE_ID` si elle diffère. Relancer tout le bloc à chaque essai (un nonce ne sert qu'une fois).
- Contrôle : statut 200, en-tête `X-Envoi-Signature` présent, et `"limites_version"` égal à la `version` du fichier. Clé absente de la
  réponse = fichier refusé (contenu, droits ou propriétaire) : **ne pas poser `PASSERELLE_KUMO_URL`**.
- Seulement ensuite : poser `PASSERELLE_KUMO_URL` dans `/etc/passerelle/passerelle.env` (RUNBOOK, « Brancher la passerelle sur KumoMTA »), puis
  `systemctl restart axion-passerelle`. Rien ne part : `ENVOI_REEL_ACTIF` y reste `false`.
- Retour arrière : renommer `limites.json` refuse tout de suite chaque nouveau message (503) ; ceux déjà en file partent encore (`pause` les retient). Pour revenir à des limites antérieures, reposer l'ancien contenu avec une `version` plus grande.

**Après une pause `plafond`** : comprendre pourquoi le plafond est atteint, relever `limites.json` si c'est voulu, puis, sur le serveur d'envoi,
sous le compte de la passerelle (la base est en `0600`) :
`sudo -u axion-passerelle php /opt/axion-envoi/passerelle/bin/lever-pause-abus.php <ID_ESPACE>`.
La commande affiche le nombre de pauses levées. La reprise du CRM ne lève **jamais** cette pause.

## J-21 — retours du serveur d'envoi (log hook)

Sans lui, ni les rebonds ni les livraisons ne remontent au CRM. Désactivé par défaut.
- Geste : `infra/serveur-envoi/loghook/INSTALLATION.md` en entier, puis `./installer.sh --oui --avec-loghook`. **Garder `--avec-loghook` à
  chaque relance** : sans lui, le hook est désactivé.
- Règles de classement : `loghook/rebonds/rebonds.toml`, première règle qui correspond = gagnante. Un rebond sans règle est « inconnu », jamais
  « dur » ; seul un `5.1.x` peut être dur. Après toute modification, depuis `infra/serveur-envoi/loghook` :
  `python3 -m axion_loghook.valider_toml rebonds/rebonds.toml` (code 0), puis relancer l'installateur.
- Table `carte_espaces` (étiquette vers UUID d'espace) : **rien à poser**. `kumomta/etiquettes.lua` donne déjà l'UUID de l'espace. Elle ne sert que si
  un message porte une autre étiquette : `AXION_LOGHOOK_CARTE` = chemin d'un fichier JSON `{"<étiquette>":"<ID_ESPACE>"}`, puis redémarrer `axion-loghook`.
- `AXION_LOGHOOK_SOURCE` (défaut `kumo-envoi`) doit figurer dans `PASSERELLE_LOGHOOK_SOURCES`.
- Contrôle : `curl -fsS http://127.0.0.1:2580/sante` répond `ok` ; `ecartes` à 0 (sinon des retours attendent la carte des espaces).
- Retour arrière : `./installer.sh --oui` sans le drapeau ; la file déjà reçue continue de se vider.

## J-21 — CRM réglé pour joindre le serveur d'envoi
- Geste, dans le `.env` du serveur du CRM :
  - `ENVOI_SERVEUR_URLS` = `{"<SOURCE>":"https://<IP_GESTION>"}` et `ENVOI_SERVEUR_SECRETS` = `{"<SOURCE>":"<CLE_HMAC>"}` (la clé de `PASSERELLE_CLES`).
    `<SOURCE>` : 1 à 64 caractères, a-z, 0-9, `_`, `-` ;
  - les trois fichiers posés à l'étape « passerelle », par leur chemin **dans le conteneur** :
    `ENVOI_SERVEUR_CA_PATH=/var/www/html/storage/envoi-serveur/ac.pem`,
    `ENVOI_SERVEUR_CLIENT_CERT_PATH=/var/www/html/storage/envoi-serveur/client.pem`,
    `ENVOI_SERVEUR_CLIENT_KEY_PATH=/var/www/html/storage/envoi-serveur/client.key` ;
  - à laisser par défaut sauf besoin : `ENVOI_SERVEUR_CLE_ID`, `ENVOI_SERVEUR_CLE_IDS`, `ENVOI_SERVEUR_EMPREINTE_CLE`, `ENVOI_SERVEUR_CONNECT_TIMEOUT`,
    `ENVOI_SERVEUR_TIMEOUT`.
- Dans le même `.env`, tout de suite (l'ajout d'une boîte et celui d'un témoin échouent sans ces clés) : `ENVOI_CONTACT_DESINSCRIPTION`, `ENVOI_CLE_DESINSCRIPTION`, `ENVOI_DESINSCRIPTION_HOTE`,
  `ENVOI_DESINSCRIPTION_URL_APP`, `ENVOI_DESINSCRIPTION_URL_API`, `ENVOI_DESINSCRIPTION_VALIDITE_JOURS`,
  `ENVOI_CLE_EMPREINTE`, `ENVOI_CLE_EMPREINTE_PERSONNES` (clé dédiée des empreintes de personnes du coffre de clés : secrète, 32 caractères au moins, stable, jamais `APP_KEY` ; la changer rend les clés existantes introuvables ; vide, le coffre refuse), `ENVOI_CLES_CODES_CAMPAGNE`, `ENVOI_CLE_CODES_CAMPAGNE_VERSION`,
  `ENVOI_SMTP_DELAI_4XX_MINUTES`, `ENVOI_SMTP_DELAI_BOITE_BLOQUEE_MINUTES`, `ENVOI_PLAFOND_JOUR`, `ENVOI_PLAFOND_GLOBAL_JOUR`,
  `ENVOI_JOURNAL_VERROU_SECONDES` (5 ; attente du verrou du journal hors base, 30 au plus),
  `ENVOI_PLAFOND_GLOBAL_BORNE` (300, borne du plafond global ; jamais plus de 5000 ; la relever est une décision du responsable du projet).
- Puis `recreer`.
- Contrôle : `for s in api horizon scheduler; do docker compose exec -T $s sh -c 'cat "$ENVOI_SERVEUR_CA_PATH" "$ENVOI_SERVEUR_CLIENT_CERT_PATH" "$ENVOI_SERVEUR_CLIENT_KEY_PATH" >/dev/null && echo lisibles'; done` :
  trois fois « lisibles ». Puis relancer le contrôle signé de `/v1/sante` (section `limites.json`) : statut 200.
- Retour arrière : retirer `<SOURCE>` de `ENVOI_SERVEUR_URLS` et de `ENVOI_SERVEUR_SECRETS`, puis `recreer`.

## J-21 — serveur d'envoi inscrit dans le CRM
Sans cette étape, tout envoi par `kumo` est refusé (`source_ambigue`) : il faut **exactement un** serveur actif par espace.
- Avant : la section précédente est faite (sinon la configuration sera dite incomplète).
- Commande : `php artisan envoi:serveur <ID_ESPACE> inscrire <SOURCE> https://<IP_GESTION> --auteur="<AUTEUR>"`. L'auteur est un nom, jamais une
  adresse e-mail. L'adresse doit être celle de `ENVOI_SERVEUR_URLS`. Jamais le secret en argument. Rejouer la commande ne crée pas de doublon.
- Contrôle : `php artisan envoi:serveur <ID_ESPACE> lister` montre une seule ligne « actif », configuration « complète ». Cela ne prouve pas que le
  serveur répond (aucune connexion) : c'est le rôle du contrôle signé de `/v1/sante` ci-dessus.
- `desactiver` est **refusée tant que des demandes de retrait attendent** (oppositions) : elles partiraient vers le serveur suivant, alors que le
  message est peut-être dans la file de celui-ci. Lancer `php artisan envoi:retraits:envoyer`, puis recommencer. Serveur perdu ou injoignable
  seulement : ajouter `--malgre-retraits` (le nombre de demandes est consigné au journal), et vider ou couper la file de l'ancien serveur.
- Retour arrière : `php artisan envoi:serveur <ID_ESPACE> desactiver <SOURCE> --auteur="<AUTEUR>"`. Rien n'est supprimé ; `inscrire` réactive. Si l'envoi
  réel tourne déjà, `php artisan envoi:tout-arreter <ID_ESPACE>` d'abord : un serveur inactif ne remonte plus ni livraisons ni rebonds.

## J-21 — mettre un domaine en service (DNS)
Le jour où un domaine est mis en service, et seulement s'il est prêt (IP, PTR et HELO posés), dans cet ordre :
1. Il est dans le CRM depuis son achat (sinon l'ajouter : il attendra 21 jours) : écran Envoi, « Domaines », sa fiche montre le **plan DNS**. Puis ses
   boîtes d'envoi, « Boîtes », « Ajouter une boîte » (réservé au propriétaire). **Une boîte ajoutée naît suspendue** : la réactiver au point 8.
   Un domaine absent du CRM ne peut être ni contrôlé, ni relié à une IP.
2. **Remplacer** le SPF `v=spf1 -all` par celui du plan DNS. Un seul enregistrement SPF par nom : ne pas en ajouter un second.
3. **Ajouter DKIM** (`infra/serveur-envoi/RUNBOOK.md`, « DKIM (K5) »).
4. **Ajouter le sous-domaine de rebond** `bounce.<DOMAINE_ENVOI_n>` : son MX et son SPF, tels que le plan les donne. Sans eux, les rebonds sont perdus.
5. **Assouplir l'alignement SPF et ajouter l'adresse des rapports DMARC** :
   `v=DMARC1; p=reject; sp=reject; adkim=s; aspf=r; rua=mailto:<BOITE_RAPPORTS_DMARC>`. L'alignement souple est nécessaire : le chemin de retour
   porte `bounce.<DOMAINE_ENVOI_n>`. Le plan affiché propose `p=none` : le contrôle du CRM accepte aussi `reject`. Si la boîte des rapports est sur
   un autre domaine, celui-ci doit publier l'autorisation correspondante (RFC 7489, § 7.1), sinon aucun rapport n'arrive.
6. MTA-STS et TLS-RPT du plan : recommandés, un manque ne donne qu'un avertissement.
7. Ajouter le domaine à `ENVOI_DNS_DOMAINES` (`{"<DOMAINE_ENVOI_1>":{"selecteur":"<SELECTEUR_DKIM>","helo":"<HELO_1>","ip":"<IP_ENVOI_1>"}}`), puis `recreer`.
8. **Une fois le contrôle DNS ci-dessous vert**, réactiver chaque boîte d'envoi : écran « Boîtes », ouvrir la boîte, « Réactiver » ; ou
   `php artisan envoi:boite-reprendre <ID_ESPACE> <ID_BOITE>`. Sans boîte active, un domaine n'envoie rien. **La boîte fourre-tout, elle, reste
   suspendue.** Contrôle : la boîte n'est plus « Suspendue » à l'écran. Retour arrière : « Suspendre » sur la même fiche.

- Commande : `php artisan envoi:controle-dns` (sans argument : elle lit `ENVOI_DNS_DOMAINES` et contrôle tous les domaines d'envoi ; elle est aussi planifiée chaque jour).
- Contrôle : tous les contrôles DNS verts, aucun écart signalé. Un seul rouge : ne pas poursuivre.
- Tant que la liaison avec le serveur d'envoi est éteinte, « PTR = HELO » reste un avertissement : le nom vraiment annoncé n'est pas encore lu. **Relancer
  cette commande une fois la liaison allumée** : le nom annoncé par chaque IP est alors comparé à son DNS inverse, et un écart ferme le domaine.
- **Après la chauffe**, revenir à un DMARC strict : remettre `aspf=s` et garder `rua`. Le SPF n'est alors plus aligné (chemin de retour sur
  `bounce.`) : seul DKIM porte DMARC, donc ne le faire qu'avec les rapports DKIM au vert.
- Retour arrière : remettre les deux valeurs de verrouillage (section « Point de départ ») ; retirer le domaine de `ENVOI_DNS_DOMAINES` seulement
  s'il n'est pas encore dans le CRM, où rien n'est supprimé et où un domaine sans contrôle récent arrête l'envoi.

## J-21 — certificats de `mta-sts.` et `go.` de chaque domaine
Le point « Certificat TLS réel de mta-sts.<domaine> et go.<domaine> » du feu vert demande les deux, pour chaque domaine en service.
**Rien dans ce dépôt ne les installe.** Un bloc ajouté à la main au serveur web du CRM serait effacé à la mise en ligne suivante : les servir
par un hébergement web distinct qui fournit le certificat tout seul (ou faire ajouter ces noms au dépôt par un lot à part).
- Geste, pour `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_8>` :
  1. chez le registraire, faire pointer `mta-sts.<DOMAINE_ENVOI_n>` et `go.<DOMAINE_ENVOI_n>` vers cet hébergement ;
  2. y déclarer les deux noms et attendre le certificat ;
  3. sur `mta-sts.`, publier `/.well-known/mta-sts.txt`, sans redirection, avec ces quatre lignes : `version: STSv1`, `mode: testing`,
     `mx: <HOTE_MX_DU_DOMAINE>`, `max_age: 86400`. Puis publier le TXT `_mta-sts.` du plan DNS.
- Contrôle, pour chaque domaine, les deux sans erreur de certificat :
  `curl -sS https://mta-sts.<DOMAINE_ENVOI_n>/.well-known/mta-sts.txt` affiche les quatre lignes ;
  `curl -sS -o /dev/null https://go.<DOMAINE_ENVOI_n>/` ne dit rien. Puis, à l'écran « Feu vert », déposer la preuve constatée.
- Retour arrière : retirer les enregistrements DNS. Les certificats se renouvellent seuls ; un certificat expiré annule la preuve à la main.

## J-21 — IP inscrites et domaines reliés
- Commandes : `php artisan envoi:ip-inventaire <ID_ESPACE> ajouter <IP_ENVOI_1> --flux=prospection --auteur="<AUTEUR>"` (`--flux=lettre` pour une IP de la lettre ; sans `--flux`, la commande refuse), puis
  `php artisan envoi:domaine-ip <ID_ESPACE> <DOMAINE_ENVOI_1> <IP_ENVOI_1> --auteur="<AUTEUR>"`. Pour tous les domaines en service : voir « Commandes en lot ».
- Ou depuis la console : Réglages d'envoi, « Adresses IP et domaines d'envoi » (un code au propriétaire par changement, trois codes au plus par quart
  d'heure ; chaque changement retire le feu vert). Pour beaucoup de domaines, les commandes en lot sont plus rapides. Dans les deux cas, l'IP doit
  aussi être dans `IP_ENVOI` et `sources.json` du serveur d'envoi, et dans `ENVOI_LISTES_IPS`.
- Une IP inscrite par un espace, même mise hors service, est refusée à tous les autres.
- Poser `ENVOI_LISTES_IPS` (`<IP_ENVOI_1>@<ID_ESPACE>`) et `ENVOI_LISTES_NON_FIABLE_BLOQUE_APRES_MINUTES`.
- Poser le résolveur dédié et `LISTES_NOIRES_RESOLVEUR=<IP_PRIVEE_RESOLVEUR>` (`docs/envoi/resolveur-listes-noires.md`), puis `recreer`. Sans lui, le contrôle
  reste rouge et le feu vert fermé.
  - **À prévoir plusieurs jours avant** : selon Spamhaus, ses miroirs publics refusent aussi les questions venant d'une IP au nom inverse générique, ce qui
    est courant chez les hébergeurs. Un résolveur bien posé donne alors `sonde_ko`. Donner d'abord à l'IP de sortie du résolveur un nom inverse propre.
  - Si cela ne suffit pas, il reste leur service DQS, que le CRM ne sait pas encore interroger. Sa clé fait partie du nom demandé : elle ne doit aller ni
    dans la base, ni au journal. C'est un lot à part, pas un réglage.
- Contrôle : chaque IP d'envoi est inscrite, chaque domaine est relié à une IP, puis
  `php artisan envoi:listes-noires:controler` rend le code 0, avec `listés=0` et `non_fiables=0`.
- Retour arrière : « Tout arrêter » (`php artisan envoi:tout-arreter <ID_ESPACE>`). Ne PAS vider `ENVOI_LISTES_IPS` : une IP non déclarée n'est plus surveillée par la garde des listes noires (`GardeListes.php:12`), vider la liste ouvre la garde au lieu de la fermer.

## Commandes en lot (domaines de prospection 1 à 8)
D'abord, sur le serveur d'envoi, avec plusieurs IP : dans `/etc/axion-envoi/valeurs.env`, `IP_ENVOI=<IP_ENVOI_1>,<IP_ENVOI_2>,<IP_ENVOI_3>` et,
dans le même ordre, `NOMS_ENVOI=<HELO_1>,<HELO_2>,<HELO_3>` (le nom du DNS inverse de chaque IP ; obligatoire, même avec une seule), sans espace, puis
`installer.sh --oui` (avec `--avec-loghook` si le log hook est posé). `/etc/axion-envoi/sources.json` doit contenir les mêmes IP et les mêmes noms ; s'il existait déjà, le corriger à la main,
puis `systemctl restart kumomta-envoi.service`. Chaque domaine part ensuite par l'IP qui lui est reliée ci-dessous ; un domaine sans IP n'envoie rien.

À lancer sur le serveur du CRM, après le bloc du début, **une fois** les marqueurs remplacés. Chaque commande est répétée sans variante :
elle refuse seule un doublon ou une IP inconnue. S'arrêter à la première erreur (`set -e`, entre parenthèses pour ne pas fermer la session), jamais « passer au suivant ».
Les listes ci-dessous sont des exemples : les vraies valeurs ne sont que dans le terminal du serveur.

```bash
( set -e
ESPACE=<ID_ESPACE>
IPS="<IP_ENVOI_1> <IP_ENVOI_2>"
# Inscrire les 2 IP de la prospection.
for ip in $IPS; do php artisan envoi:ip-inventaire "$ESPACE" ajouter "$ip" --flux=prospection --auteur="<AUTEUR>" </dev/null; done
# Relier chaque domaine à son IP : 4 domaines par IP (paires « domaine ip »).
while read -r domaine ip; do php artisan envoi:domaine-ip "$ESPACE" "$domaine" "$ip" --auteur="<AUTEUR>" </dev/null; done <<'PAIRES'
<DOMAINE_ENVOI_1> <IP_ENVOI_1>
<DOMAINE_ENVOI_2> <IP_ENVOI_1>
<DOMAINE_ENVOI_3> <IP_ENVOI_1>
<DOMAINE_ENVOI_4> <IP_ENVOI_1>
<DOMAINE_ENVOI_5> <IP_ENVOI_2>
<DOMAINE_ENVOI_6> <IP_ENVOI_2>
<DOMAINE_ENVOI_7> <IP_ENVOI_2>
<DOMAINE_ENVOI_8> <IP_ENVOI_2>
PAIRES
)
```

- `ENVOI_LISTES_IPS` : une entrée par IP en service, `<IP_ENVOI_1>@<ID_ESPACE>,<IP_ENVOI_2>@<ID_ESPACE>`.
- `<IP_ENVOI_3>` est réservée au réseau : quand son départ existera, l'inscrire depuis SON espace (`--flux=reseau`), jamais dans celui de la
  prospection (une IP inscrite par un espace est refusée aux autres), puis l'ajouter à `ENVOI_LISTES_IPS` avec cet espace.
- `ENVOI_DNS_DOMAINES` : un objet par domaine (`selecteur`, `helo`, `ip`), les 8 entrées dans le même JSON.
- Contrôle du lot : `php artisan envoi:controle-dns` (les 8 domaines verts) puis `php artisan envoi:listes-noires:controler`
  (aucune des IP listée). Un seul rouge : ne pas poursuivre, corriger la ligne du tableau de suivi.
- Retour arrière du lot : `php artisan envoi:ip-inventaire <ID_ESPACE> retirer <IP_ENVOI_n> --auteur="<AUTEUR>"` pour une IP, après
  « Tout arrêter » ; ne pas vider `ENVOI_LISTES_IPS` (voir plus haut).
- Bascule du J0, en lot : après le feu vert et la pose de `ENVOI_REEL_ACTIF=true` par le fondateur sur les deux serveurs, **un domaine d'abord** ;
  les 6 autres domaines d'entreprises seulement après la confirmation de réception du premier :

```bash
php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo --auteur="<AUTEUR>"   # premier domaine, seul
```
  Chaque domaine suivant (cocher le tableau de suivi entre deux) : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_n> kumo --auteur="<AUTEUR>"`, un à la fois.
  Le secours et le réseau restent sans `kumo`. Arrêt d'un domaine : même commande avec `faux`.

## Facultatif : désinscription sur chaque domaine d'envoi

Lien `<PRÉFIXE>.<DOMAINE_ENVOI_n>` au lieu de l'hôte `app` ou `api`. Faux par défaut : rien ne change.
Dans cet ordre, avant d'allumer :

1. Un CNAME `<PRÉFIXE>.<DOMAINE_ENVOI_n>` vers le serveur du CRM, pour chaque domaine.
2. Un certificat TLS et un bloc Caddy par hôte, qui ne sert QUE `/desinscription/*`.
3. Ouvrir une adresse `https://<PRÉFIXE>.<DOMAINE_ENVOI_n>/desinscription/essai` : page « Lien non valide ».
4. Poser `ENVOI_DESINSCRIPTION_PREFIXE`, puis `ENVOI_DESINSCRIPTION_PAR_DOMAINE=true`.

Ne jamais changer le préfixe ni retirer un CNAME ensuite : les liens déjà envoyés en dépendent,
même pour un domaine qu'on n'utilise plus.

## J-20 — alertes (cloche et courriel), avec une alerte vraiment reçue
Sans ces réglages, une alerte reste dans le journal du serveur : personne ne la voit.
- Avant : un compte du CRM a pour adresse `ALERTES_EMAIL_DESTINATAIRE` (sans lui, la cloche reste vide).
- **Depuis GitHub, sans terminal** : atelier « Alertes par courriel — réglage » (`alertes-reglage.yml`), lancé depuis `main`.
  1. Poser les secrets GitHub `ALERTES_MAIL_*` (la liste et leur réglage sont en tête du fichier de l'atelier).
  2. `etat`, puis `a-blanc` : rien n'est écrit ; ce qui changerait et ce qui manque sont nommés.
  3. `poser` (confirmation `OUI`), `allumer` (`OUI`), puis `essai` (`OUI`) : un seul courriel marqué « ESSAI ».
     L'essai demande les alertes allumées. S'il échoue, `eteindre`, corriger, puis recommencer.
  4. Retour arrière : `eteindre`, qui marche toujours.
  - Le lien magique et l'invitation gardent leur transport. S'ils passent déjà par un serveur de courriel, ses réglages ne sont pas remplacés.
    S'ils sont réglés en `smtp` sans serveur posé, ils partiront par celui-ci : `a-blanc` le dit.
  - « pas encore chargé » : un réglage est écrit au fichier du serveur mais les services ne l'ont pas relu. `poser` et `allumer` refusent,
    `eteindre` s'écrit sans relancer les services ; vérifier ce réglage d'abord.
- Rafale : au plus 20 courriels d'alerte par heure ; la cloche et le journal gardent tout.
- À défaut de l'atelier, dans le `.env` du serveur du CRM :
  - `ALERTES_CONSOLE_EMAIL_ACTIVES=true`, `ALERTES_EMAIL_DESTINATAIRE`, `ALERTES_EMAIL_SECONDE_ADRESSE` (hors du domaine principal) ;
  - `MAIL_MAILER=smtp` (avec `log`, la valeur de départ, aucun courriel ne part). Si `GARDES_DEMARRAGE_AUTH=true` et
    `MAIL_MAILER_AUTH=smtp`, écrire `MAIL_MAILER=failover` : deux fois `smtp` empêcherait le CRM de démarrer ;
  - `MAIL_HOST`, `MAIL_PORT` (587 ; pour 465, ajouter `MAIL_SCHEME=smtps`), `MAIL_USERNAME`, `MAIL_PASSWORD="<jeton>"` (entre guillemets),
    `MAIL_FROM_ADDRESS` (d'un domaine vérifié chez le service de courriel, jamais un domaine d'envoi), `MAIL_FROM_NAME`.
  - Le script `infra/scripts/configure-prod-env.sh` ne remplace jamais un `MAIL_MAILER` déjà posé ; `MAIL_MAILER=smtp bash configure-prod-env.sh` le pose.
- Puis `recreer`.
- Commande : `php artisan envoi:alerte-essai` : une alerte marquée « ESSAI », au seul destinataire des alertes. Ce n'est pas un envoi de prospection.
- Contrôle : **code 0** (« Cloche : écrite. » et « Courriel : remis »), **et** le message est vraiment dans la boîte (regarder aussi les indésirables),
  **et** la cloche de l'écran le montre. Sinon la commande dit quel réglage manque.
- Retour arrière : `MAIL_MAILER=log` et `ALERTES_CONSOLE_EMAIL_ACTIVES=false`, puis `recreer`.

## J-20 — un refus né dans le CRM doit partir vers le site
Un lien de désinscription ou un refus saisi dans le CRM est mis en attente. **Il ne part vers le site que si `CRM_OUTBOUND_ENABLED` est allumé** ;
sinon le site peut réécrire à une personne qui a refusé.
- Avant : le site accepte ces événements (le secret partagé y est posé).
- Geste, dans le `.env` du serveur du CRM, les trois ensemble : `CRM_OUTBOUND_ENABLED=true`, `SITE_CRM_WEBHOOK_URL` (adresse de réception du site,
  `https://<SITE>/api/internal/crm-webhook`), `SITE_SYNC_HMAC_SECRET` (le même que le sens site vers CRM). Puis `recreer`.
  Tout ce qui attendait part, par lots, toutes les 5 minutes.
- Contrôle : `php artisan crm:canaux:etat` ne signale rien sur l'envoi vers le site ; dix minutes plus tard, `php artisan crm:flush-outbound --dry-run`
  ne liste plus d'événement dû. Puis un refus d'essai sur une adresse à soi : il apparaît sur le site.
- Retour arrière : `CRM_OUTBOUND_ENABLED=false`, puis `recreer` : les refus restent en attente, rien n'est perdu.

## J-20 — attestation du serveur réel et preuves des points manuels
- Commande : `php artisan envoi:serveur-reel-attester <ID_ESPACE> atteste --auteur="<AUTEUR>" --motif="<10 à 500 caractères, sans adresse>"`,
  puis fournir à l'écran « Feu vert » la preuve de chaque point manuel déjà constaté. **Ne jamais déposer une preuve non constatée.**
  Six ne se constatent qu'avec des messages partis : arrivée en boîte, bouton de désinscription, rapports DMARC, textes des rebonds, délais des
  rebonds, homme mort et « Tout arrêter » : section « Preuves que seuls les messages d'essai donnent ». Tous les autres doivent être faits avant le
  premier essai aux témoins.
- Contrôle : à l'écran, chaque preuve déposée est « fait ». Restent normalement rouges à cette date : ces six preuves, le mode témoins (étape suivante),
  les témoins, l'essai à blanc, la batterie fraîche.
- Retour arrière : `php artisan envoi:serveur-reel-attester <ID_ESPACE> retire --auteur="<AUTEUR>" --motif="<10 à 500 caractères, sans adresse>"` ; le feu vert reste refusé.

## J-20 — accès de lecture : un par boîte
**Chaque boîte d'envoi a son PROPRE accès de lecture, jamais un accès partagé entre boîtes** (ni identifiant ni mot de passe communs). Un accès
perdu ou bloqué ne touche alors qu'une boîte, et chaque retour se rattache à la bonne.
- Commande, une fois par boîte : `php artisan envoi:boite-secret <ID_ESPACE> <ID_BOITE> <HOTE_IMAP>` (identifiant et mot de passe saisis à l'invite).
- Le fournisseur de réception doit être dans la liste fermée des hôtes : `imap.gmail.com`, `imap.mail.yahoo.com`, `imap.orange.fr`,
  `imap.mail.ovh.net`, `ssl0.ovh.net`, `imap.zoho.com`, `imappro.zoho.com`, `imap.zoho.eu`, `imappro.zoho.eu`, `mail.infomaniak.com`.
  Un autre demande un changement de code : à vérifier AVANT d'acheter les boîtes.
- Gmail et Yahoo demandent un « mot de passe d'application », pas le mot de passe habituel du compte.
- Microsoft (`outlook.office365.com`) n'est plus proposé : il n'accepte plus la connexion par mot de passe. Un accès déjà posé se retire avec `--retirer`.
- Contrôle : une fois la relève allumée, `php artisan envoi:releve-imap` finit avec `echecs=0` ; une boîte sans accès compte en échec.
- Retour arrière : même commande avec `--retirer` (une ligne inactive est ajoutée, rien n'est effacé).

## J-20 — boîtes fourre-tout
- Une boîte fourre-tout par domaine d'envoi (30 au plus), relevée chaque minute, à tour de rôle, par la même relève IMAP que les témoins (mêmes interrupteurs, éteints par défaut).
- **Elle reste SUSPENDUE** : elle est relevée quand même. Active, elle pourrait servir d'expéditeur. Ajoutée à l'écran, elle naît suspendue : ne pas
  la réactiver. Créée par `envoi:boite-creer`, elle naît **active** : ouvrir aussitôt sa fiche, « Suspendre ».
- Dans le `.env` du serveur uniquement : `ENVOI_FOURRE_TOUT_ESPACE` (identifiant de l'espace) et `ENVOI_FOURRE_TOUT_BOITES`
  (JSON `{"domaine":"identifiant-de-boîte"}`). Jamais de valeur réelle dans le dépôt ; les accès IMAP restent chiffrés : `php artisan envoi:boite-secret <ID_ESPACE> <ID_BOITE> <HOTE_IMAP>`. Puis `recreer`.
- Variables vides : aucune boîte relevée.
- Contrôle : chaque boîte fourre-tout est « Suspendue » à l'écran et figure dans `ENVOI_FOURRE_TOUT_BOITES`.
- Retour arrière : retirer les deux variables (les laisser vides), puis `recreer` : plus aucune boîte fourre-tout n’est relevée.

## J-20 — mode témoins posé (obligatoire sur un espace neuf)
Sur un espace neuf, aucun réglage n'est enregistré : sans ce geste, aucun essai aux témoins ne part (la commande d'essai et `envoi:sante` nomment les
points rouges, avec la commande à lancer).
- Commande : `php artisan envoi:temoins-on <ID_ESPACE> --auteur="<AUTEUR>" --motif="Première mise en place du mode témoins"`
- Contrôle : **code 0** ; à l'écran « Feu vert », « Mode témoins actif » et « Aucune signature de feu vert » sont « fait ».
- Retour arrière : aucun à faire. Ce mode est le sens sûr : seuls les témoins peuvent recevoir. Il ne se quitte que par le J0 (`envoi:temoins-off`).

## J-20 — témoins
- Commandes : `php artisan envoi:temoin-ajouter <ID_ESPACE> <FOURNISSEUR_TEMOIN>` puis
  `php artisan envoi:temoins-acces <ID_ESPACE> <FOURNISSEUR_TEMOIN>` (adresse et mot de passe saisis à l'invite, adresse seule pour Microsoft, jamais en argument).
  Une fois par fournisseur, **six en tout** : `gmail`, `google_workspace`, `outlook_com`, `microsoft_365`, `yahoo`, `orange`.
- **Microsoft (`outlook_com`, `microsoft_365`) : l'adresse seule est demandée. Ne pas donner le mot de passe au CRM** (le garder dans un coffre).
  Aucune lecture automatique : ouvrir la boîte dans un navigateur et saisir ce qui est vraiment vu (`envoi:temoins-journee`). La relève les saute ;
  l'essai leur est envoyé comme aux autres. Un mot de passe Microsoft déposé auparavant reste en base mais n'est plus utilisé.
- Poser ensuite `ENVOI_TEMOINS_RELEVE_ACTIF=true`, `ENVOI_RELEVE_ACTIF=true`, `ENVOI_SANTE_ACTIF=true`, puis `recreer`.
  Sans effet tant que `ENVOI_REEL_ACTIF` est faux.
- Boîte témoin perdue : `php artisan envoi:temoins-remplacer <ID_ESPACE> <FOURNISSEUR_TEMOIN>` (nouvelle adresse à l'invite), puis `envoi:temoins-acces` pour elle ; l'historique est gardé, et ce fournisseur reprend ses trois jours à zéro.
  **Après la sortie des témoins, déposer l'accès tout de suite** : entre le remplacement et ce dépôt, **tout l'espace** s'arrête, essai aux témoins compris
  (point « Frein témoins branché »), pas la seule famille.
  « Trois jours à zéro » vaut pour **accorder** le feu vert. Après la sortie, pour que la famille reparte, il faut pour le nouveau témoin : l'accès, puis une
  lecture réussie et un essai livré ; pour Microsoft, un essai livré et le constat (les autres témoins de la famille doivent eux aussi être mesurés).
  L'essai du nouveau témoin peut devoir attendre le lendemain : le plafond de six essais par jour compte celui de l'ancien. La preuve manuelle
  « arrivée en boîte », donnée avec l'ancienne boîte, est à refaire.
- Contrôle : `php artisan envoi:temoins-lister <ID_ESPACE>` montre les six témoins. `php artisan envoi:sante` répond « KO : aucun adaptateur
  réel » tant que `ENVOI_REEL_ACTIF` est éteint : c'est normal. Il doit passer au vert dès l'allumage de J-3, les essais aux témoins en ont besoin.
- Retour arrière : remettre les trois interrupteurs à `false`, puis `recreer`. **Jamais `envoi:temoins-off` ici** : cette commande ouvre l'envoi aux vrais destinataires (étape 9 du J0) ; elle est refusée sans feu vert accordé.

## Lecture prouvée des témoins (avant le premier essai)
Le point « Frein « témoins » branché » reste **rouge** tant que Gmail, Google Workspace, Yahoo et Orange n'ont pas été lus avec succès, aujourd'hui ou
hier, avec l'accès actuellement déposé **sur la boîte du témoin inscrit** (nouveau mot de passe = nouvelle lecture). Une erreur sur un dossier = pas de preuve.
Dans l'ordre : allumer les interrupteurs, `php artisan envoi:temoins-releve` (ou attendre 15 minutes), vérifier le vert, puis envoyer l'essai.
Jour d'allumage : `envoi:sante` reste « KO » jusqu'à cette première lecture ; compter 20 minutes, pas 5.
Après la levée d'une pause « indésirables » : sortir d'abord le message du dossier, sinon la relève rouvre la pause dans les 15 minutes.

Après une panne de la relève de plus de 7 jours, les jours les plus anciens ne sont pas relus (avertissement au journal) : regarder à la main le dossier d'indésirables de chaque témoin, ou refaire un essai, avant de compter sur le vert.

## J-4 — adresses vérifiées (et avant CHAQUE campagne)
Une campagne préparée avec des contacts jamais vérifiés **les arrête définitivement, sans rien envoyer** (`garde:non_verifiee`). La vérification
planifiée du dimanche est éteinte par défaut (`CRM_EMAILS_VERIFICATION_PLANIFIEE=false`).
- Commandes, après chaque import et **avant de préparer** une campagne : d'abord
  `php artisan crm:emails:verifier --workspace=<ID_ESPACE> --dry-run` (rien n'est écrit), puis la même sans `--dry-run`.
- Contrôle : la commande finit avec le code 0 ; relancée avec `--dry-run --seulement-jamais-verifies`, elle n'examine plus aucune adresse.
- Retour arrière : rien à défaire, aucune fiche n'est supprimée ; relancer la commande recalcule les verdicts.

## J-4 — essai à blanc (AVANT les trois jours de témoins)
- Commandes : `php artisan envoi:valider-tableau <ID_ESPACE>` puis `php artisan envoi:essai-a-blanc <ID_ESPACE> --auteur="<AUTEUR>"` (données fictives, faux serveur).
  Il se joue envoi, surveillance et sonde des liens allumés, et avec `ENVOI_CONTROLE_LIENS=bloquer` : ne rien éteindre.
- Un essai vaut **7 jours** : passé ce délai, plus aucun essai aux témoins ni campagne. Le refaire chaque semaine, à jour fixe ; il n'emprunte jamais le
  vrai serveur. Une alerte prévient la veille, une autre quand il est périmé, seulement si `ENVOI_REEL_ACTIF`, `ENVOI_K1_ACTIF`, `ENVOI_SANTE_ACTIF` et
  les alertes sont allumés et qu'un serveur est actif : ne pas compter sur elle pour tenir le calendrier.
- Contrôle : « Essai à blanc réussi », code 0.
- Retour arrière : rien n'est parti ni conservé.

## J-3 — preuve des rebonds (AVANT les trois jours de témoins)
Les témoins reçoivent normalement : sans rebond provoqué, les textes et délais des rebonds ne se constatent pas. Le provoquer par la chaîne normale.

**Préparer** : un des six témoins est une boîte **à nous**, que nous pouvons suspendre chez son fournisseur, et dont la suspension fait **refuser** le
courrier (bloquer la seule connexion ne suffit pas toujours : le vérifier chez le fournisseur). L'inscrire dès J-20 ; sinon
`php artisan envoi:temoins-remplacer <ID_ESPACE> <FOURNISSEUR_TEMOIN>` puis `php artisan envoi:temoins-acces <ID_ESPACE> <FOURNISSEUR_TEMOIN>`. Si cette
boîte est lue automatiquement, elle doit avoir été lue avec succès avant la suspension. Se joue après les points 1 et 2 de « Écrire aux témoins AVANT
le feu vert » (envoi allumé, mode témoins actif), un jour où l'essai n'est pas encore parti.

**Mettre d'abord le serveur d'envoi à jour** : le journal ne se suit en direct que si `installer.sh --oui` a été relancé avec la version du dépôt qui
porte `max_segment_duration`. Avant l'étape 1, sur le serveur d'envoi, depuis `infra/serveur-envoi` à jour : `./installer.sh --oui` (avec `--avec-loghook`
si le log hook est posé), puis la passerelle (`passerelle/deploiement/installer-passerelle.sh --oui`). KumoMTA redémarre quand `init.lua` a changé.
Un « Tout arrêter » en cours est conservé (RUNBOOK, « Tout arrêter » survit au redémarrage). Sur un serveur installé **avant** cet arrêt durable, la mise à
jour laisse au contraire **tout arrêté**, et rien ne partirait à l'étape 3 : sur le serveur du CRM, `php artisan envoi:tout-arreter <ID_ESPACE> --auteur="<QUI>"`
puis `php artisan envoi:reprendre <ID_ESPACE> --auteur="<QUI>"`, seulement si aucun arrêt n'est voulu. Ne pas mettre à jour entre les étapes 1 et 4. Contrôle :
`grep max_segment_duration /opt/axion-envoi/kumomta/init.lua` affiche la ligne, et `curl -fsS http://127.0.0.1:8000/api/check-liveness/v1` répond « OK ».

1. Sur le serveur d'envoi, dans un second terminal, suivre le journal du moteur et le laisser ouvert (commande du moteur KumoMTA, pas du CRM ;
   `Ctrl+C` pour sortir) : `cd /opt/axion-envoi && docker compose exec --user kumod kumomta /opt/kumomta/sbin/tailer --tail /var/log/kumomta`.
   Le compte `kumod` est nécessaire : sans lui, l'accès au journal est refusé. **Si la commande échoue, ne pas suspendre la boîte.**
   Les lignes arrivent avec quelques secondes de retard (une dizaine environ), pas à l'instant de l'envoi.
2. Chez le fournisseur, **suspendre** cette boîte pour un jour (suspendre, jamais supprimer). Attendre que la suspension soit effective.
3. Sur le serveur du CRM : `php artisan envoi:controle-dns && php artisan envoi:listes-noires:controler`, puis
   `php artisan envoi:temoins-envoyer <ID_ESPACE> --auteur="<QUI>"`. La boîte suspendue est dite « envoyé » : le rejet vient ensuite, du destinataire.
4. Dans le journal, pour ce message : la ligne de réception (`Reception`) et la ligne de rejet (`Bounce`). **La preuve = le code et le texte de la
   réponse, et les deux heures**, recopiés tels qu'ils sont lus, **sans aucune adresse**. Pas de ligne `Bounce` : rien n'est constaté.
   Une ligne `TransientFailure` est un refus **temporaire** (le moteur réessaiera), **pas un rebond** : une boîte suspendue peut répondre ainsi. Ne rien
   déposer sur cette seule ligne.
5. Réactiver la boîte chez le fournisseur ; si elle est lue automatiquement, redéposer son accès au besoin (`envoi:temoins-acces`) puis
   `php artisan envoi:temoins-releve`, avant l'essai suivant. Pour ce fournisseur, ce jour n'est pas vert (le saisir tel quel : `envoi:temoins-journee … --reception=absent`,
   ou ne rien saisir) : **le témoin repart à zéro**, et les trois jours commencent au plus tôt le lendemain.

**Limites, à écrire avec la preuve** : un seul fournisseur ; un rejet immédiat (rien sur les rebonds tardifs ni sur les plaintes) ; le témoin suspendu
repart à zéro. **Une preuve non constatée n'est jamais acceptée.** Ce que cet essai montre est partiel : déposer `manuel.textes_rebonds` ou
`manuel.delais_rebonds` avec une preuve partielle demande une **décision écrite du responsable du projet**, datée, qui dit ce qui manque. Sans elle,
ne rien déposer : le feu vert attend.

## J-3 — trois jours témoins verts
Les messages de ces trois jours partent par la section « Écrire aux témoins AVANT le feu vert ». Ne jamais saisir une journée sans message réellement
reçu : ces saisies ouvrent l'envoi. Ce sont trois jours **de calendrier** qui se suivent, finissant la veille ou le jour du feu vert. **Ouverture un
lundi : envoyer et saisir le vendredi, le samedi et le dimanche** (mercredi à vendredi ne compteraient plus).
- Avant le premier de ces jours : la « preuve des rebonds » ci-dessus.
- Commande, chaque jour, pour chacun des six fournisseurs : `php artisan envoi:temoins-journee <ID_ESPACE> <FOURNISSEUR_TEMOIN> --reception=inbox --auth-alignee --bouton-vu --post-effectif`
  (retirer l'option qui n'est pas constatée ; `--reception=indesirables` ou `absent` si le message n'est pas en boîte de réception).
  `inbox` n'est accepté qu'avec un essai **livré ce jour-là** à la boîte du témoin inscrit (attendre une à deux minutes après l'envoi).
- Contrôle : écran « Feu vert », le point « Les 6 témoins sont verts 3 jours de suite » est « fait ».
- Retour arrière : toute journée rouge remet le compte à zéro ; ne pas poursuivre.

## Preuves que seuls les messages d'essai donnent (entre le premier essai et le feu vert)
Elles bloquent le feu vert, donc tout envoi à de vraies personnes, mais pas l'essai aux témoins. Déposer chacune à l'écran « Feu vert » **après** l'avoir
constatée sur le vrai serveur :
- arrivée en boîte de réception, bouton de désinscription, rapports DMARC : boîtes témoins et boîte des rapports ;
- textes et délais des rebonds : section « preuve des rebonds » ci-dessus (ou ce que le log hook remonte d'un vrai rebond). **Sans rebond constaté, ne
  rien déposer** : le feu vert attend. Une preuve partielle n'est déposée que sur décision écrite du responsable du projet ;
- « Tout arrêter » : un matin où l'essai aux témoins du jour **n'est pas encore parti** (sinon il répond « déjà envoyé » et ne prouve rien). **L'arrêt met
  en pause le serveur de TOUS les espaces** : prévenir, et reprendre ensuite chacun d'eux.
  1. `php artisan envoi:controle-dns && php artisan envoi:listes-noires:controler` (sans les contrôles du jour, la reprise répond « le feu vert ne permet
     pas de continuer ») ;
  2. **armer d'abord** : `php artisan envoi:tout-arreter <ID_ESPACE> --auteur="<QUI>"` ;
  3. lancer l'essai : `php artisan envoi:temoins-envoyer <ID_ESPACE> --auteur="<QUI>"`. Attendu : code 1, « Tout arrêter » nommé, aucune ligne « envoyé » ;
  4. quand l'arrêt n'est plus voulu, lever d'abord toute autre pause de tout l'espace (`envoi:lever-pause`, section « Lever la pause »), puis
     `php artisan envoi:reprendre <ID_ESPACE> --auteur="<QUI>"` (elle lève « Tout arrêter » et reprend le serveur) ; même commande pour chaque autre espace ;
  5. relancer l'essai du jour ;
- homme mort : sans contrôle `envoi:sante` réussi depuis 15 minutes, **le CRM refuse tout nouveau message**, dans tous les espaces. Le serveur d'envoi
  ne se met **pas** en pause, et la file déjà remise à KumoMTA **n'est pas retenue** : la preuve porte sur le CRM seul, l'écrire ainsi. Le refus tombe
  seul au contrôle réussi suivant. À jouer entre 8 h et 19 h (heure de Paris), un jour où l'essai aux témoins **n'est pas encore parti** :
  1. `docker compose stop scheduler`, puis attendre **plus de 15 minutes** (20 par prudence). Ne pas lancer `envoi:sante` pendant ce temps : à la main
     aussi, un contrôle réussi remet le délai à zéro ;
  2. `php artisan envoi:controle-dns && php artisan envoi:listes-noires:controler`, puis `php artisan envoi:temoins-envoyer <ID_ESPACE> --auteur="<QUI>"`.
     Attendu : code 1 ; chaque témoin « reporté », avec « serveur sans contrôle récent (envoi:sante) » ; puis « 0 témoin(s) servi(s) sur 6 ». **La
     preuve = cette sortie et l'heure.** Une autre raison, ou une ligne « envoyé » : ne rien déposer ;
  3. `docker compose start scheduler`, dans tous les cas ;
  4. `php artisan envoi:sante` : « OK » ;
  5. relancer les commandes de l'étape 2 : l'essai du jour part, code 0.

  `envoi:reprendre` n'est pas nécessaire ici. Seulement si `envoi:sante` affiche « serveur d'envoi en pause » (autre cause, à régler d'abord) : suivre la
  commande qu'elle donne, `php artisan envoi:reprendre <ID_ESPACE> --auteur="<QUI>"`, en sachant qu'**elle lève aussi « Tout arrêter »** ;
- Contrôle : les six points sont « fait ». Retour arrière : « Tout arrêter », et ne pas accorder le feu vert.

## J-1 — contrôle des liens en « bloquer »
Le blocage s'impose de lui-même dès que `ENVOI_REEL_ACTIF` est vrai. **L'onglet « Liens » reste vide jusque-là** : seul un vrai cycle d'envoi le
remplit. Un onglet vide la veille ne prouve donc rien ; le contrôle se fait à la main.
1. Relire les liens de chaque campagne prête : chaque hôte est voulu et figure dans `hotes_liens` (`limites.json`).
2. Allumer `ENVOI_LIENS_SURVEILLANCE_ACTIVE` **et** `ENVOI_LIENS_SONDE_ACTIVE` au moins une heure avant (voir « Contrôle des liens »), `recreer`, puis
   lancer `php artisan envoi:liens:listes` et `php artisan envoi:liens:sonde`. Attendu : `listés=0 douteux=0`, puis `sans_réponse=0`. Le code 0
   seul ne suffit pas, et « éteinte » n'est pas un contrôle.
   Elles contrôlent d'avance **tous** les hôtes des messages à venir des campagnes **programmées** (validées, pas seulement en brouillon) : corps,
   pied de message et lien de désinscription. Sous les compteurs, elles nomment les hôtes `listés`, `douteux` ou `sans réponse`, avec la raison.
   Une ligne « lien de désinscription non calculable » : corriger `ENVOI_DESINSCRIPTION_*`, ou activer une boîte sur un domaine de prospection, puis relancer.
   Pied de message, réglage de désinscription ou boîte modifiés ensuite, ou campagne validée ensuite : relancer les deux commandes.
3. Poser `ENVOI_CONTROLE_LIENS=bloquer`, puis `recreer`.
- Contrôle : l'onglet « Liens » n'affiche plus la mention du mode « avertir » ; les compteurs de l'étape 2 sont à zéro.
- Retour arrière : `ENVOI_CONTROLE_LIENS=avertir`, sans effet une fois `ENVOI_REEL_ACTIF` vrai.

## À vérifier avant d'ouvrir
Cocher hors dépôt. Une ligne non faite : ne rien allumer de plus.
1. **Les alertes sont actives** : `ALERTES_CONSOLE_EMAIL_ACTIVES=true`, `ALERTES_EMAIL_DESTINATAIRE` et `ALERTES_EMAIL_SECONDE_ADRESSE` (hors du
   domaine principal) posés dans `.env`, `recreer`, puis le contrôle des trois conteneurs. `ALERTES_REGROUPEMENT_MINUTES` (15) groupe les répétitions.
   **Une alerte d'essai a été reçue** : `php artisan envoi:alerte-essai` rend le code 0 (section « J-20 — alertes »).
2. **L'accord écrit de l'hébergeur** porte sur les deux points : le port d'envoi ouvert, et la prospection entre professionnels admise.
3. **La réception est choisie** : où arrivent réponses, rebonds et rapports DMARC, chez un fournisseur de la liste fermée (section « accès de lecture »).
4. **La version en ligne est la bonne** : elle contient le frein propre à chaque campagne, l'équité entre campagnes dans un cycle et la mise de
   côté, dès la sélection, des fiches qui doivent d'abord être informées.
5. **Le refus né dans le CRM part vers le site** : `CRM_OUTBOUND_ENABLED=true` et contrôle fait (section « J-20 — un refus né dans le CRM »).

## Liste d'allumage (dans l'ordre)
Une ligne à la fois ; la suivante attend que le contrôle soit bon. Après un changement dans `.env` : `recreer`. Tout est éteint au départ.

| # | Interrupteur | Ce qu'il ouvre | Comment vérifier | Comment revenir en arrière |
|---|---|---|---|---|
| 1 | `ALERTES_CONSOLE_EMAIL_ACTIVES=true` | alertes par la cloche et par e-mail | `printenv` dans les trois conteneurs | `false` |
| 2 | `PASSERELLE_KUMO_URL` (passerelle, après `limites.json`) | la passerelle peut remettre à KumoMTA | réponse signée de `/v1/sante`, `installer-passerelle.sh --verifier` | la vider, redémarrer `axion-passerelle` |
| 3 | `./installer.sh --oui --avec-loghook` (serveur d'envoi) | retours du serveur (livraisons, rebonds) | `curl -fsS http://127.0.0.1:2580/sante` | relancer sans `--avec-loghook` |
| 4 | `LISTES_NOIRES_RESOLVEUR`, `ENVOI_LISTES_IPS` | surveillance des listes noires | `php artisan envoi:listes-noires:controler` | « Tout arrêter » ; ne jamais vider la liste |
| 5 | `ENVOI_TEMOINS_RELEVE_ACTIF`, `ENVOI_RELEVE_ACTIF`, `ENVOI_SANTE_ACTIF` | lecture des témoins et des boîtes, santé (rien avant la ligne 12) | après la ligne 12 : `php artisan envoi:sante`, `php artisan envoi:releve-imap` | `false` |
| 6 | `ENVOI_FOURRE_TOUT_ESPACE`, `ENVOI_FOURRE_TOUT_BOITES` | lecture des fourre-tout (avec la relève) | après la ligne 12 : `php artisan envoi:releve-fourre-tout` | les vider |
| 7 | `ENVOI_LIENS_SURVEILLANCE_ACTIVE`, `ENVOI_LIENS_SONDE_ACTIVE` | contrôle des hôtes des liens | `php artisan envoi:liens:listes` et `php artisan envoi:liens:sonde` | `false` (ne lève aucune suspension) |
| 8 | `ENVOI_CONTROLE_LIENS=bloquer` | un lien fautif retient le message | onglet « Liens » | `avertir` (sans effet après la ligne 12) |
| 9 | Selon décision écrite : `ENVOI_INFORMATION_ACTIVE`, `ENVOI_CHAUFFE_PALIER_MAX` (le segment « entreprises » ne s'ouvre pas : voir le début) | information (art. 14), montée au-delà de 75 | `php artisan envoi:information` (sans `--appliquer`), section « palier maximal » | `false` ; `3` |
| 10 | `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo --auteur="<AUTEUR>"` | ce domaine passe par le serveur d'envoi | `php artisan envoi:serveur <ID_ESPACE> lister` | même commande avec `faux` |
| 11 | `ENVOI_K1_ACTIF=true` | le CRM parle au serveur d'envoi (avec la ligne 12) | après la ligne 12 : `php artisan envoi:sante` | `false` |
| 12 | `ENVOI_REEL_ACTIF=true`, **posé par le propriétaire seul, en dernier** : passerelle d'abord, puis CRM | l'envoi réel, d'abord vers les seuls témoins | `--verifier` affiche « envoi reel : ALLUME » ; `printenv` ; `php artisan envoi:sante` | `php artisan envoi:tout-arreter <ID_ESPACE>`, puis section « Coupure » |

- **Seul un témoin inscrit reçoit avant le feu vert.** Les vrais destinataires ne sont ouverts qu'après le feu vert écrit ET `envoi:temoins-off`
  (section J0). Les messages d'information attendent aussi ; leurs 15 jours comptent à partir de la livraison.
- **La purge reste éteinte** : `CRM_PURGE_ENABLED=false`. Aucune ligne de cette liste ne l'allume.

## J0 — bascule (le fondateur, lui seul)
0. Relire `limites_version` (réponse signée de `/v1/sante`, section « garde-fous ») : absente ou inattendue, stop.
1. Avant tout : la ligne 9 du tableau (décision juridique D11) est faite et les trois jours de témoins (J-3) sont verts. Sinon, stop. Le feu vert écrit se donne à l'étape 3.
2. Relancer la batterie des preuves à l'écran « Feu vert » (moins de 15 minutes avant le feu vert) : tout vert.
3. Accorder le feu vert à l'écran.
4. **Le fondateur allume, dans cet ordre.** Fait dès J-3 pour les témoins : au J0, refaire seulement les contrôles.
   - **Une seule fois, au tout premier démarrage**, si la base n'a jamais été restaurée et n'a jamais envoyé :
     `php artisan envoi:restauration-rattraper --premiere-pose --auteur="<QUI>"`. Sans ce témoin, l'envoi reste fermé, essais aux témoins compris (`runbook-restauration.md`).
   - Ensuite la passerelle, puis le CRM. Passerelle éteinte, chaque message est refusé (503) : rien ne part, rien n'est perdu.
   - Serveur d'envoi : la ligne exactement `ENVOI_REEL_ACTIF=true`, une seule fois et sans espace, dans `/etc/passerelle/passerelle.env`, puis `systemctl restart axion-passerelle`. Contrôle :
     `./installer-passerelle.sh --verifier` rend 0 et affiche « envoi reel : ALLUME », sans avertissement sur `PASSERELLE_KUMO_URL`.
     « a reecrire » : corriger les lignes citées. « redemarrage a faire » : relancer le service. À J-3, rien ne part encore : le CRM est éteint. Au J0, il est déjà allumé.
   - Serveur du CRM : `ENVOI_REEL_ACTIF=true` et `ENVOI_K1_ACTIF=true` dans `.env`.
5. Sur le serveur du CRM : `recreer`, puis le contrôle des trois conteneurs (début du document) pour ces deux variables.
6. Commande : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo --auteur="<AUTEUR>"`. Puis `php artisan envoi:sante` : « OK ».
7. Une campagne validée est « Programmée, à lancer » : l'ouvrir et cliquer « Lancer » (code de double authentification), sinon rien n'en part.
   Puis premier cycle : `php artisan envoi:cycle` (il tourne ensuite chaque minute, planifié, tant que la porte est ouverte).
8. Aussitôt après ce premier cycle, onglet « Liens » de chaque campagne active. Un message retenu n'est pas perdu : il est réessayé plus tard.
   - Motif « n'a pas de contrôle récent » : **anormal** pour une campagne déjà programmée à la veille, même au premier cycle, car ses hôtes sont contrôlés
     d'avance (J-1, étape 2) : la surveillance ne passe plus, ou un réglage a changé depuis. Normal pour une campagne validée après ce contrôle. Rien à autoriser : lancer `php artisan envoi:liens:listes` et `php artisan envoi:liens:sonde`,
     corriger ce qu'elles nomment ; les messages repartent seuls à l'essai suivant (deux heures).
   - Autres motifs : corriger le message, ou autoriser le lien **et** ajouter son hôte à `hotes_liens`. L'autorisation est refusée (409) tant que
     l'hôte est suspendu, injoignable ou pas encore contrôlé.
9. **Sortie du mode témoins**, seulement quand le contrôle ci-dessous est vert : `php artisan envoi:temoins-off <ID_ESPACE> --auteur="<QUI>"`.
   Jusque-là, seuls les témoins peuvent recevoir. Geste humain, local, journalisé avec le feu vert qui l'autorise. Refusé, raisons affichées, si aucun
   feu vert n'est en vigueur, si un point du groupe « témoins » **n'est plus vert** (six témoins, trois jours verts et alignés, relève branchée, arrivée
   prouvée), ou si le feu vert date d'avant le dernier retour aux témoins. Sortir le jour même de l'accord, ou garder la journée des témoins à jour.
- Contrôle : première injection de 1 message à une adresse témoin ; plafonds `ENVOI_PLAFOND_JOUR` respectés ; la réception
  est constatée dans la boîte du témoin.
- Retour arrière : `php artisan envoi:temoins-on` (section « Revenir aux témoins ») ou « Coupure ». Pour un domaine seulement : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> faux --auteur="<AUTEUR>"`.

## Après la sortie des témoins : ce qui doit rester vrai chaque jour
Accorder n'est plus demandé ; **continuer** l'est, à chaque cycle et à chaque message (`PLAN-FIN-ENVOI.md`, D12 bis). L'envoi s'arrête seul si :
- le contrôle DNS (5 h 45) n'est pas passé ou n'est pas vert : `php artisan envoi:controle-dns` ;
- une ressource est listée, ou son contrôle de listes a plus de 75 minutes : `php artisan envoi:listes-noires:controler` ;
- le dernier essai à blanc réussi a plus de 7 jours : `php artisan envoi:essai-a-blanc <ID_ESPACE> --auteur="<AUTEUR>"` **chaque semaine** ;
- la supervision, la relève, un frein, la désinscription ou la séparation des flux n'est plus en place, ou une preuve est annulée ;

La raison est dans le journal du CRM : « envoi.cycle : espace sauté », champ `points`.

**Seule la famille non mesurée attend** (Google, Microsoft, ou Yahoo + Orange + les autres). Au moins **tous les trois jours** : envoyer l'essai, ouvrir
les deux boîtes Microsoft, saisir ce qui est vraiment vu (`envoi:temoins-journee`). Une famille est mesurée tant que TOUS ses témoins le sont :
- Gmail, Google Workspace, Yahoo, Orange : boîte lue aujourd'hui ou hier, et un essai livré il y a trois jours au plus ;
- Microsoft : dernier constat de trois jours au plus, « inbox » et authentification alignée.

Un constat du vendredi vaut jusqu'au lundi inclus. Destinataire de messagerie inconnue : retenu dès qu'une famille n'est pas mesurée. Ce frein-là ne retient ni l'essai
ni les réponses écrites à la main (ils restent soumis aux autres motifs d'arrêt) ; un message retenu repart au jour ouvré suivant. Une alerte part le dernier jour valable, puis à l'arrêt.
Rien à lever : la famille repart dès que la mesure revient, y compris après « Tout arrêter » (quand il n'est plus voulu : `envoi:reprendre`, qui le
lève ; puis essai, puis constat).
« inbox » est refusé sans essai livré ce jour-là à cette boîte : si l'essai vient de partir, attendre une à deux minutes.

Un message en indésirables met en pause automatiquement chez les quatre fournisseurs relevés ; chez les deux Microsoft, seulement si
le constat est saisi (`envoi:temoins-journee … --reception=indesirables`) : continuer à ouvrir ces deux boîtes.

**L'essai aux témoins continue après la sortie** : `php artisan envoi:temoins-envoyer <ID_ESPACE> --auteur="<QUI>"`, entre 8 h et 19 h. Aucune exception au
feu vert : il ne part que si **continuer** est permis (mêmes motifs d'arrêt que ci-dessus, « Tout arrêter » compris), et aux seuls témoins inscrits.
Un essai rejeté par la boîte d'un témoin ne met pas son adresse à l'écart ; les freins, eux, jouent.
Un seul domaine au DNS rouge bloque l'essai sur tous les domaines, comme les campagnes : le corriger avant de relancer.

## Écrire aux témoins AVANT le feu vert (J-3, trois jours de suite)
`php artisan envoi:temoins-envoyer <ID_ESPACE> --auteur="<QUI>"` : un message d'essai par témoin et par jour (six au plus), par la vraie chaîne. Geste humain :
jamais planifié, jamais à l'écran. Un prospect, un contact ou une adresse opposée ne reçoit rien par ce chemin, et les campagnes attendent toujours le feu vert.

1. Une fois, avant le premier jour : tous les points de l'écran « Feu vert » verts, **sauf** ceux que seuls ces messages prouvent (trois journées, arrivée en
   boîte, bouton de désinscription, rapports DMARC, textes et délais des rebonds, homme mort et « Tout arrêter ») ; `php artisan envoi:essai-a-blanc <ID_ESPACE> --auteur="<AUTEUR>"` (il vaut 7 jours, section « J-4 ») ; le mode témoins est posé (section « J-20 ») ; aucune fiche du CRM, dans aucun espace, à l'adresse d'un témoin.
2. `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo --auteur="<AUTEUR>"`. Puis **le fondateur** pose `ENVOI_REEL_ACTIF=true` et `ENVOI_K1_ACTIF=true`, comme au J0
   (étapes 4 et 5 ; ce jour-là, elles seront déjà faites). Le mode témoins reste actif : ne pas lancer `envoi:temoins-off`. Attendre cinq minutes (premier contrôle `envoi:sante`).
   **Cet interrupteur allume aussi, dès maintenant** : la relève des boîtes, des fourre-tout et des témoins, le tirage des événements et la supervision (chacun si
   le sien est posé), le blocage des liens, les **vrais courriels de code de connexion**, et la **prospection LinkedIn réelle** si son propre interrupteur est allumé. Vérifier ce dernier avant.
3. Chaque jour, entre 8 h et 19 h : `php artisan envoi:controle-dns && php artisan envoi:listes-noires:controler`, puis la commande **dans les 15 minutes**.
4. Dans chaque boîte : dossier de réception, authentification, bouton de désinscription, **cliquer**. Relancer la commande : elle ne renvoie rien et donne l'heure de
   chaque désinscription reçue. Puis saisir la journée réelle (`envoi:temoins-journee`, section « J-3 »). Ce clic est noté au journal et n'oppose personne : le témoin
   doit recevoir le lendemain, et le registre d'opposition ne compte que de vraies personnes. Répondre « STOP », en revanche, oppose vraiment le témoin.
- Contrôle : **code 0**, six lignes « envoyé ». Sinon le tableau dit la raison ; corriger et relancer, un témoin déjà servi ne reçoit pas deux fois.
- Ces messages ne comptent ni comme prospection, ni comme information donnée, ni dans la montée en charge ; ils comptent dans le plafond du jour.
- Limite : un seul domaine est éprouvé par jour, le premier domaine de prospection avec une boîte active, sans pause et au DNS vert du jour. Un essai déjà
  réservé garde son domaine jusqu'au lendemain.
- Retour arrière : `php artisan envoi:tout-arreter <ID_ESPACE>`. `envoi:reprendre` (qui lève ce « Tout arrêter » : seulement quand il n'est plus voulu)
  fonctionne sans feu vert tant que l'espace n'est jamais sorti des témoins.

## Monter au-delà de 75 par jour et par domaine (palier maximal)

`ENVOI_CHAUFFE_PALIER_MAX` vaut 3 par défaut (10, 18 puis 25 par boîte ; 75 par domaine). De 4 à 12, le domaine suit sa
montée jusqu'à 500 par jour et ses boîtes se partagent ce volume ; chaque IP a en permanence son propre plafond, même sans
recul. Une valeur illisible ou hors de 3 à 12 vaut 3. Réglage du serveur seulement.

**Le réglage se pose UNE fois, à sa valeur finale.** La montée est ensuite automatique et progressive : elle part du jour du
relèvement journalisé, 5 jours effectifs par palier (100, puis 150, puis 200 par domaine…), l'histoire d'avant ne comptant
que jusqu'au palier 3 ; il n'y a jamais de saut le jour même. **Tout nouveau relèvement, même de 8 à 12, fait repartir la
montée de 75 par domaine** : les volumes redescendent puis remontent. **Le jour du relèvement, chaque IP est plafonnée à
50 par jour**, même si elle envoyait davantage au palier 3 (où elle n'a pas de plafond sans recul). Tant que le relèvement
n'est pas au journal (ou si le journal est illisible ou incohérent), les volumes restent ceux du palier 3.

Après CHAQUE changement du réglage (`<ID_ESPACE>` : voir « Avant de commencer ») :
1. `recreer`, puis vérifier que les conteneurs ont bien reçu la valeur ; une ligne absente ou différente = le réglage vaut
   3 : `for s in api horizon scheduler; do docker compose exec -T $s printenv ENVOI_CHAUFFE_PALIER_MAX </dev/null; done`
2. lancer l'évaluation des freins, qui journalise le changement :
   `docker compose exec -T scheduler php artisan envoi:evaluer-freins <ID_ESPACE>`
3. vérifier la ligne au journal (`apres` doit porter la nouvelle valeur) :
   `docker compose exec -T postgres psql -U axion -d axion_crm -c "select jour, details from envoi_journal_commandes where workspace_id = '<ID_ESPACE>' and commande = 'chauffe_palier_max' order by id desc limit 1"`

Le tableau donne le plafond **en fin de montée** :

| Palier maximal | Boîte (4 boîtes) | Domaine | IP |
|---|---|---|---|
| 3 | 25 | 75 | aucun plafond sans recul |
| 5 | 37 | 150 | 150 |
| 8 | 75 | 300 | 300 |
| 12 | 125 | 500 | 1 500 |

Ces plafonds se relèvent ENSEMBLE, chacun par décision écrite du responsable du projet, après une semaine sans journée
rouge. Dans cet ordre :
1. les limites du serveur d'envoi (`limites.json` : jour, heure, domaine, global), au moins égales à la cible, sinon le
   serveur met l'espace en pause ;
2. le plafond dur de l'espace (300 tant que rien n'est posé : section suivante), **puis** `ENVOI_PLAFOND_JOUR`,
   `ENVOI_PLAFOND_GLOBAL_JOUR` et `ENVOI_PLAFOND_GLOBAL_BORNE` ;
3. `ENVOI_CHAUFFE_PALIER_MAX`.

Retour arrière : remettre `ENVOI_CHAUFFE_PALIER_MAX=3` rend les plafonds d'origine. Les freins ne changent à aucun palier.

**Revenir aussi sur le plafond global** (`ENVOI_PLAFOND_GLOBAL_JOUR` et `ENVOI_PLAFOND_GLOBAL_BORNE`, tous espaces) : noter
les deux valeurs **avant** de les changer. Au retour, baisser `ENVOI_PLAFOND_GLOBAL_JOUR` d'abord, la borne ensuite, puis
`recreer` : si `ENVOI_PLAFOND_GLOBAL_JOUR` dépasse la borne (5000 au plus, même si la borne écrite est plus haute) ou est
négatif, **chaque** message est refusé. Si l'ancienne valeur notée ne convient pas, ne pas la recopier :
- `ENVOI_PLAFOND_GLOBAL_JOUR` illisible (vide, ou du texte) : elle est lue `0`, rien ne partait. Écrire `0` pour rester à
  l'arrêt, ou `20` (la valeur par défaut) pour reprendre : c'est alors un envoi qui redémarre ;
- `ENVOI_PLAFOND_GLOBAL_JOUR` au-dessus de la borne : tout était refusé. Écrire au plus la borne (`300` si
  `ENVOI_PLAFOND_GLOBAL_BORNE` n'est pas posée) ;
- `ENVOI_PLAFOND_GLOBAL_BORNE` illisible : elle vaut alors 1. Écrire `300` (la valeur par défaut).

## Changer le plafond dur quotidien d'un espace

C'est le maximum de messages par jour et par espace que **la base** accepte (réglage `plafond.dur_max`) : 300 tant que
rien n'est posé, ou si la valeur est illisible ; jamais plus de 5000. Il n'existe ni écran, ni route, ni commande
`php artisan` : le rôle applicatif (`axion_app`) se voit refuser l'écriture par la base.

**Qui** : le responsable du projet, seul, après sa décision écrite. Il faut un accès en root au serveur du CRM et le
compte propriétaire de la base (`axion`). Aucun agent, aucun lot.

**Ne jamais** : supprimer la ligne (pour revenir, on écrit `300`) ; désactiver ou retirer le déclencheur de garde ;
donner au rôle applicatif des droits de propriétaire ; corriger à la main les compteurs du jour (`envoi_compteur_espace`)
ou le journal ; poser `ENVOI_PLAFOND_JOUR` au-dessus de 300 **et** du plafond dur (plus **aucun** message ne part) ; noter
un secret ou une adresse dans `qui`.

### Lire la valeur actuelle

```bash
docker compose exec -T postgres psql -U axion -d axion_crm <<'SQL'
SELECT w.id, w.name,
       coalesce(d.valeur, '(aucune : 300)') AS plafond_dur, d.auteur, d.mis_a_jour_le,
       coalesce(r.valeur, '(aucune)') AS reglage_prudence
FROM workspaces w
LEFT JOIN envoi_reglages d ON d.workspace_id = w.id AND d.cle = 'plafond.dur_max'
LEFT JOIN envoi_reglages r ON r.workspace_id = w.id AND r.cle = 'regles.plafond_jour'
WHERE w.deleted_at IS NULL ORDER BY w.name;
SQL
```

Noter **hors dépôt** la ligne de l'espace visé avant de changer. `plafond_dur` seul ne suffit pas : le plafond réel est le
plus petit de `ENVOI_PLAFOND_JOUR`, `reglage_prudence` (s'il y en a un) et `plafond_dur`, sans compter la montée en
charge, le plafond global et les limites du serveur d'envoi. `reglage_prudence` se durcit à l'écran mais ne s'y relève
pas : s'il est sous la cible, relever le plafond dur ne change rien (décision à part).

### Changer (exemple : 500)

Remplacer `<ID_ESPACE>` (colonne `id` ci-dessus), la valeur et l'auteur. Un seul geste écrit le réglage **et** la ligne
de journal : les deux, ou rien.

```bash
docker compose exec -T postgres psql -U axion -d axion_crm -v ON_ERROR_STOP=1 \
  -v ws='<ID_ESPACE>' -v valeur='500' -v qui="responsable du projet" <<'SQL'
WITH avant AS (
    SELECT valeur FROM envoi_reglages WHERE workspace_id = :'ws' AND cle = 'plafond.dur_max'
), pose AS (
    INSERT INTO envoi_reglages (workspace_id, cle, valeur, auteur)
    SELECT :'ws'::uuid, 'plafond.dur_max', :'valeur', :'qui'
    WHERE :'valeur' ~ '^([1-9][0-9]{0,2}|[1-4][0-9]{3}|5000)$'
    ON CONFLICT (workspace_id, cle) DO UPDATE SET valeur = EXCLUDED.valeur, auteur = EXCLUDED.auteur, mis_a_jour_le = now()
    RETURNING workspace_id, valeur, auteur
)
INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details)
SELECT workspace_id, 'plafond_dur_max', auteur, json_build_object('avant', (SELECT valeur FROM avant), 'apres', valeur)::text FROM pose;
SQL
```

- Réponse attendue : `INSERT 0 1`. `INSERT 0 0` : valeur refusée (entier de 1 à 5000), **rien** n'est écrit. Une erreur
  (espace inconnu, auteur vide) : rien n'est écrit non plus.
- Effet immédiat, sans `recreer`. Les messages déjà comptés aujourd'hui restent comptés.
- Si la cible dépasse 300, poser ensuite les variables `ENVOI_PLAFOND_*` (ordre : section précédente), puis `recreer`.

### Contrôler

Relancer la requête de lecture : `plafond_dur` porte la nouvelle valeur, avec l'auteur et l'heure. Puis le journal :

```bash
docker compose exec -T postgres psql -U axion -d axion_crm -v ws='<ID_ESPACE>' <<'SQL'
SELECT cree_le, auteur, details FROM envoi_journal_commandes
WHERE workspace_id = :'ws' AND commande = 'plafond_dur_max' ORDER BY id DESC LIMIT 5;
SQL
```

**Trace** : la ligne de `envoi_reglages` ne garde que le dernier changement (`auteur`, `mis_a_jour_le`) ; l'histoire est
dans `envoi_journal_commandes`, que la base interdit de modifier ou d'effacer. Elle n'y est que si l'on passe par la
requête ci-dessus. Après une restauration de la base, relire la valeur : elle est revenue à celle de la sauvegarde.

### Revenir en arrière

1. Si `ENVOI_PLAFOND_JOUR` dépasse 300 et la valeur à remettre : le baisser d'abord, puis `recreer` (sinon plus rien ne
   part).
2. Rejouer la requête « Changer » avec la valeur notée avant ; s'il n'y en avait aucune, avec `300` (même effet).
   Si la requête la refuse (`INSERT 0 0` : la valeur relevée **reste en place**), écrire ce que la base appliquait :
   - au-dessus de la butée (1 à 5 chiffres, plus de 5000) : `5000` ; précédée de zéros : la même sans les zéros ;
   - illisible (texte, vide, `0`, 6 chiffres ou plus) : `300`.
3. Contrôler comme ci-dessus.

## Retour arrière de l'application (la mise en ligne s'arrête en rouge, ou casse un écran)
Une mise en ligne en échec ne revient pas seule à la version d'avant. Revenir en arrière ne retire **aucune** donnée : les migrations
n'ajoutent que des colonnes et des tables. **Ne jamais lancer `migrate:rollback`.**
1. Si l'envoi réel est allumé : `php artisan envoi:tout-arreter <ID_ESPACE>`.
2. **Voie normale** (le temps le permet) : sur GitHub, ouvrir la PR fusionnée en cause, « Revert », faire relire et fusionner. La mise en ligne
   repart seule. C'est fini : passer au point 6.
3. **Voie urgente**, sur le serveur du CRM, après le bloc du début. Noter la version en place, puis choisir la dernière qui marchait :
   `git rev-parse HEAD` puis `git log --oneline -15` (dans GitHub, « Actions », la dernière mise en ligne verte donne son commit).
   `git status --short --untracked-files=no` doit être vide : sinon, noter ces changements avant, ils seraient perdus.
4. Remettre cette version (remplacer `<COMMIT_QUI_MARCHAIT>`) :

```bash
( set -e
. infra/scripts/arret-propre-files.sh
verrouiller_mise_en_ligne
git reset --hard <COMMIT_QUI_MARCHAIT>
docker compose build api app horizon scheduler caddy
arreter_files_avant_maj axion-crm-horizon axion-crm-scheduler
docker compose up -d --force-recreate --no-deps api app horizon scheduler
desarmer_relance_files
docker compose up -d --no-deps caddy
docker compose restart caddy
docker compose exec -T api php artisan crm:cache:vider-au-deploiement
)
```

5. **Aussitôt après**, annuler la PR en cause sur GitHub (point 2) : sans cela, la mise en ligne suivante remet la version fautive.
   Ne rien fusionner d'autre entre-temps.
6. Contrôle : `git rev-parse HEAD` rend la version voulue ; `docker compose ps` : tout « running », rien « unhealthy » ; la page `/up` de
   l'API répond ; se connecter et ouvrir « Entreprises ». Si l'envoi doit repartir : `php artisan envoi:reprendre <ID_ESPACE> --auteur="<QUI>"`.

## Revenir aux témoins (à tout moment)
`php artisan envoi:temoins-on <ID_ESPACE> --auteur="<QUI>" --motif="<10 à 500 caractères, sans adresse>"`

- Toujours permis, sans condition de fond, et rejouable. Plus aucun message ne part du CRM vers un vrai destinataire, même déjà en file dans le CRM :
  ces messages attendent, rien n'est perdu. Les témoins reçoivent encore.
- Contrôle : **code 0**. La commande attend la fin des envois déjà commencés (60 secondes ; `--attente=` de 0 à 600). Code 1 et « encore en route » : le mode
  témoins est actif, mais l'issue d'un envoi n'est pas connue ; la relancer jusqu'au code 0. Toujours « encore en route » après 60 minutes (envoi tué en plein
  travail) : `php artisan envoi:perimer-reservations`, puis la relancer. Code 1 et « NON FAIT » : rien n'est changé ; relancer.
- **Un message déjà remis au serveur d'envoi n'est pas rappelé.** Pour le retenir : `php artisan envoi:tout-arreter <ID_ESPACE>`.
- Ressortir : accorder un **nouveau** feu vert (tous les points verts, batterie de moins de 15 minutes), puis `envoi:temoins-off`. L'ancien ne suffit plus,
  même si la commande a été lancée alors que le mode témoins était déjà actif.

## Coupure (à tout moment)
**Arrêt provisoire : « Tout arrêter ».** Après avoir « retiré » le feu vert, un nouvel accord exige d'abord de revenir aux témoins (section ci-dessus).
1. **« Tout arrêter » d'abord** : `php artisan envoi:tout-arreter <ID_ESPACE>` (ou le bouton à l'écran).
   Toujours en premier : une fois un drapeau éteint, la demande de pause n'atteint plus le serveur, et ce qu'il a en file part quand même.
2. Les drapeaux ensuite, dans cet ordre : CRM (`ENVOI_REEL_ACTIF=false` dans `.env`, `recreer`), puis passerelle (`ENVOI_REEL_ACTIF=false` dans
   `/etc/passerelle/passerelle.env`, `systemctl restart axion-passerelle` ; `./installer-passerelle.sh --verifier` affiche « envoi reel : ETEINT »). Tout de suite et sans le CRM : `systemctl stop kumomta-envoi` sur le
   serveur d'envoi ; sa file est gardée.
   **Redémarrage de KumoMTA ou du serveur d'envoi pendant un arrêt** (voulu, plantage, nuit) : suivre `infra/serveur-envoi/RUNBOOK.md`, qui dit ce que
   devient « Tout arrêter » et quoi contrôler avant et après. Relancer `php artisan envoi:tout-arreter <ID_ESPACE>` est toujours sans risque.
3. Reprise : commande locale seule (jamais par l'écran). **`envoi:reprendre` lève aussi « Tout arrêter »** : tant que l'arrêt est voulu, ne pas la lancer.
   D'abord lever les autres pauses de tout l'espace (`envoi:lever-pause`, section « Lever la pause »). Ensuite, **après** que le fondateur a rallumé
   `ENVOI_REEL_ACTIF` sur la passerelle, puis sur le CRM (J0, étapes 4 et 5), et relancé `kumomta-envoi` s'il était arrêté :
   `php artisan envoi:reprendre <ID_ESPACE> --auteur="<QUI>"`.
- Contrôle de l'arrêt : plus aucune injection dans le journal.
- Contrôle de la reprise : **code 0 et « Reprise complète »**. La commande relit l'état du serveur et du registre local, ligne par ligne :

| Ligne | Sens | Quoi faire |
|---|---|---|
| `REPRIS` | constaté repris | rien |
| `RESTE EN PAUSE` | rien ne part ; la raison suit (drapeau éteint, feu vert, DNS, serveur, boîte) | corriger la raison, relancer la même commande si l'arrêt n'est plus voulu |
| `ÉTAT INCONNU` | réponse du serveur perdue, illisible ou en échec | relancer après deux minutes, si l'arrêt n'est plus voulu ; `envoi:rejouer-commandes` renvoie aussi la demande tout seul, pendant une heure. Ensuite, une alerte invite à relancer à la main |
| `HORS SERVICE` | serveur désactivé, laissé en pause | rien, sauf s'il doit resservir |

  Elle se relance autant de fois que nécessaire, même quand « Tout arrêter » n'est plus armé, et ne touche que `<ID_ESPACE>`. **Chaque lancement
  lève « Tout arrêter » s'il est armé** : vérifier d'abord que l'arrêt n'est plus voulu.
- **Un arrêt demandé après le début d'une reprise gagne toujours**, qu'il vise cet espace ou un autre : la reprise est refusée, ou une pause est renvoyée au
  serveur. Le rejeu automatique suit la même règle. Relancer `envoi:reprendre` seulement quand l'arrêt n'est plus voulu : elle le lève.
- **« Tout arrêter » met en pause le serveur de TOUS les espaces.** Chaque autre espace se reprend par sa propre commande `envoi:reprendre` (qui lève
  aussi son propre « Tout arrêter » : ne pas la lancer pour un espace qui veut rester arrêté).
- Une pause `plafond` posée par le serveur d'envoi lui-même n'est pas visible d'ici : voir « Après une pause `plafond` ».

## Lever la pause d'un domaine ou d'une boîte
Un frein met un domaine ou une boîte en pause seul ; **rien ne lève cette pause tout seul**. Traiter la cause, relancer les contrôles, puis :

```bash
php artisan envoi:controle-dns && php artisan envoi:listes-noires:controler
php artisan envoi:domaine-lever-pause <ID_ESPACE> <DOMAINE_ENVOI_1> --auteur="<QUI>" --motif="<10 à 500 caractères, sans adresse>"
php artisan envoi:boite-lever-pause <ID_ESPACE> <ID_BOITE> --auteur="<QUI>" --motif="<10 à 500 caractères, sans adresse>"
```

- Refus (code 1, raisons affichées, rien n'est changé) si : « Tout arrêter » est armé ; le DNS n'est pas vert ou son contrôle a plus de 26 heures ; le
  domaine ou une IP déclarée de l'espace est listé, non fiable ou contrôlé depuis plus de 75 minutes ; le domaine dépasse encore un seuil (rebonds,
  plaintes, refus, « STOP » ; rebonds et refus du jour comptés sur 24 heures glissantes) ; **les retours ne sont plus lus** : événements d'un serveur actif
  arrêtés, ou pas lus **jusqu'au bout** depuis 45 minutes, même règle pour chaque boîte du domaine à accès IMAP, domaine relié sans serveur actif ; pour une boîte, son domaine est en pause ou son serveur vient de refuser (dix minutes).
- « Retard en cours de lecture » : des rebonds restent à lire ; attendre la fin de la lecture, qui avance chaque minute, puis relancer.
- « Un message de la boîte n'a pas pu être lu » : il est mis à l'écart au troisième essai, puis la boîte ne bloque plus. S'il échoue encore, son numéro est
  dans le journal (« message en échec ») : le traiter à la main, puis le sortir de la boîte de réception.
- Un message arrivé en indésirables chez un témoin ne se mesure pas : le motif doit dire ce qui a été vérifié.
- Une suspension faite à la main se lève aussi par l'écran ou `envoi:boite-reprendre`.
- **Une pause de tout l'espace** (supervision, frein), dans cet ordre :
  1. régler la cause ;
  2. trouver son numéro : `docker compose exec -T postgres psql -U axion -d axion_crm -c "select id, motif, declenchee_le from envoi_pauses where workspace_id = '<ID_ESPACE>' and levee_le is null"`,
     puis `php artisan envoi:lever-pause <ID_ESPACE> <ID_PAUSE> --auteur="<QUI>"` (une fois par ligne) ;
  3. si la commande dit que le serveur d'envoi est encore en pause (elle ne le reprend jamais, et le serveur ne se reprend pas seul) : lever d'abord
     toute autre pause qui retient tout l'espace. **`envoi:reprendre` lève aussi « Tout arrêter »** : s'il est armé et encore voulu, ne pas la lancer.
     Ensuite seulement : `php artisan envoi:reprendre <ID_ESPACE> --auteur="<QUI>"` ;
  4. vérifier avec `php artisan envoi:sante` : plus aucune ligne « en pause ».
  Tant que le serveur reste en pause, l'écran « Santé des envois » est rouge et `envoi:sante` le dit ; une alerte part, une par heure au plus, quand le
  serveur répond « en pause » sans pause locale (alertes allumées).
  Contrôle : « Reprise complète ». Retour arrière : `php artisan envoi:tout-arreter <ID_ESPACE>`.
- Contrôle : code 0 ; la levée est au journal (`pause_domaine_levee`, `pause_boite_levee`) avec l'auteur et le motif.
- **Pause de liste noire** (domaine, ou IP déclarée de l'espace) : `envoi:domaine-lever-pause` la lève aussi, avec n'importe quel domaine sain de l'espace pour
  une IP. Il faut que le retrait soit constaté : au moins deux contrôles complets « non listé », à une heure d'écart, sans échec ni réponse illisible entre
  les deux, et le dernier de moins de 75 minutes. Leurs dates doivent se suivre, sans trou de plus de 75 minutes : après une surveillance arrêtée ou une
  horloge fausse, l'heure se compte de nouveau. Compter donc un peu plus d'une heure après le retrait. Journal : `pause_liste_noire_levee`.
- Ligne « RESTE BLOQUÉ » : la pause du domaine est levée, mais le retrait d'une liste noire n'est pas encore constaté. Relancer plus tard.

## Campagne mise en pause par le frein

`envoi:evaluer-freins` (toutes les 5 minutes) met en pause une campagne « en cours » dont les destinataires donnent trop d'adresses mortes, d'oppositions ou de plaintes, et envoie une alerte. Il ne fait que cela : il n'arrête, ne termine ni ne reprend rien, et ne lève aucune pause.

- Ouvrir la campagne : le bandeau dit le motif. Vérifier la liste (et le message) **avant** « Reprendre » ; la fenêtre rappelle combien de fois le frein l'a déjà mise en pause.
- Après la reprise, seuls les nouveaux retours comptent. Une pause puis une reprise à la main ne remettent rien à zéro.
- Alerte « Évaluation des freins en panne » : des envois peuvent ne pas être freinés. Lire le journal technique ; au besoin, mettre les campagnes en pause à la main.
- Vérifier que les alertes sont allumées (`ALERTES_CONSOLE_EMAIL_ACTIVES`) : éteintes, elles restent au journal technique.

## Tableau de suivi (modèle à copier HORS dépôt)
Copier ce tableau dans un fichier privé (jamais dans une PR) ; remplacer les marqueurs par les vraies valeurs **là seulement**.
Cocher (`x`) chaque case quand le **contrôle** de l'étape est vert. Un domaine ne passe à `kumo` que si toute sa ligne est cochée.

| # | Domaine | IP | SPF/DKIM/DMARC | PTR + A | Postmaster / SNDS | `domaine-ip` | `controle-dns` vert | Liste noire OK | Témoins verts | `kumo` posé |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | `<DOMAINE_ENVOI_1>` | `<IP_ENVOI_1>` | | | | | | | | |
| 2 | `<DOMAINE_ENVOI_2>` | `<IP_ENVOI_1>` | | | | | | | | |
| 3 | `<DOMAINE_ENVOI_3>` | `<IP_ENVOI_1>` | | | | | | | | |
| 4 | `<DOMAINE_ENVOI_4>` | `<IP_ENVOI_1>` | | | | | | | | |
| 5 | `<DOMAINE_ENVOI_5>` | `<IP_ENVOI_2>` | | | | | | | | |
| 6 | `<DOMAINE_ENVOI_6>` | `<IP_ENVOI_2>` | | | | | | | | |
| 7 | `<DOMAINE_ENVOI_7>` | `<IP_ENVOI_2>` | | | | | | | | |
| 8 | `<DOMAINE_ENVOI_8>` | `<IP_ENVOI_2>` | | | | | | | | |
| 9 | `<DOMAINE_ENVOI_9>` (réseau, verrouillé) | `<IP_ENVOI_3>` | | | | | | | | |
| 10 | `<DOMAINE_ENVOI_10>` (réseau, verrouillé) | `<IP_ENVOI_3>` | | | | | | | | |

Une ligne par IP, à part : `<IP_ENVOI_1>`, `<IP_ENVOI_2>`, `<IP_ENVOI_3>` — inscrite (`ip-inventaire`), dans `ENVOI_LISTES_IPS`, PTR posé, non listée.

## Contrôle des liens (ENV-L5B)

- `ENVOI_CONTROLE_LIENS` : `avertir` (défaut, journalise) ou `bloquer`. Dès que `ENVOI_REEL_ACTIF` est vrai, le blocage s'impose, quelle que soit cette valeur.
- `ENVOI_LIENS_SITE_PRINCIPAL`, `ENVOI_LIENS_HOTES_LISTES` (hôtes signalés), `ENVOI_LIENS_DOMAINES_CLIENTS` (domaines réservés aux clients : ils n'expédient jamais de prospection ; un sous-domaine se déclare à part). Avant de réserver un domaine déjà en service, laisser finir ou clore ses campagnes : leurs relances attendraient sans fin, sans raison affichée.
- `ENVOI_OPERATEURS_PLATEFORME` : identifiants des opérateurs autorisés à forcer (vide = personne).
- `ENVOI_LIENS_SURVEILLANCE_ACTIVE` (faux) : DBL et SURBL toutes les 15 minutes, site principal compris. Hôte listé = messages qui le portent suspendus, alerte, reprise manuelle par un opérateur. L'éteindre ne lève pas une suspension et rend la reprise impossible : une alerte critique le rappelle tant que des messages attendent ; la rallumer, attendre un passage favorable, puis reprendre. Exige le résolveur dédié (`LISTES_NOIRES_RESOLVEUR`, section « IP inscrites ») : sinon tout est « douteux » et les messages avec lien attendent. À allumer au moins une heure avant le premier départ, puis vérifier `envoi:liens:listes` (code 0). Un passage en échec donne une alerte critique (une par heure au plus) ; si plus aucun contrôle favorable n'arrive, le séquenceur alerte aussi quand des messages attendent, en citant les hôtes de tous les messages retenus du cycle.
- `ENVOI_LIENS_SONDE_ACTIVE` (faux) : sonde HTTP horaire (`envoi:liens:sonde`). `ENVOI_LIENS_SONDE_ECHECS_MAX` (3) échecs de suite = « lien injoignable », alerte critique (une par panne, puis une par campagne qui attend cet hôte), nouvel essai toutes les 2 heures. Un lien de DÉSINSCRIPTION injoignable retient le message même en `avertir`. Un passage dure dix minutes au plus ; au-delà, les hôtes restants passent les premiers au suivant.
- Éteindre la surveillance ne lève PAS une suspension : seule la reprise manuelle le fait, et elle exige un contrôle favorable de moins de 45 minutes, postérieur à la suspension : la surveillance doit donc être allumée.

## Message d'information seul (article 14 du RGPD)

- `ENVOI_INFORMATION_ACTIVE` (faux) : message d'information seul (article 14) aux personnes gardées 30 jours ou plus sans avoir été informées ; exige aussi la notice validée. Voir `message-information.md`.
