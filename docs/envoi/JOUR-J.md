# Jour J — procédure ordonnée de bascule vers l'envoi réel (version complète, lot X9-B)

Règle : **le fondateur** est seul à poser `ENVOI_REEL_ACTIF=true`. Aucun agent, aucun lot ne le touche.
Chaque étape = geste, commande exacte, **contrôle qui prouve que l'étape est faite**, retour arrière.
Toutes les commandes citées existent (`php artisan list`) ; un test (`VariablesEnvoiDocumenteesTest`) le vérifie.
Dans toute la procédure, `<ID_ESPACE>` est l'identifiant de l'espace de travail du CRM.

Le dépôt est public : les vraies valeurs ne vont **jamais** dans le dépôt, seulement sur les serveurs. Dans ce document,
chaque valeur à acheter ou à poser est un marqueur : `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_12>`, `<IP_ENVOI_1>` à `<IP_ENVOI_3>`, `<IP_GESTION>`,
`<SOURCE>`, `<AUTEUR>`, `<SELECTEUR_DKIM>`, `<HELO_1>`, `<FOURNISSEUR_TEMOIN>`. Remplacer chaque marqueur par la vraie
valeur sur le serveur, jamais dans une PR. Exemples : `*.example.test`, `192.0.2.0/24`.

**Cible : 12 domaines d'envoi et 3 IP** (4 domaines par IP : `<DOMAINE_ENVOI_1>` à `_4` sur `<IP_ENVOI_1>`, `_5` à `_8` sur
`<IP_ENVOI_2>`, `_9` à `_12` sur `<IP_ENVOI_3>`). Un seul domaine et une seule IP restent possibles : les mêmes étapes, une seule ligne.
Les gestes répétés se font **en lot** (section « Commandes en lot ») et se cochent dans le **tableau de suivi** (section finale,
à copier HORS dépôt).

## À ACHETER / À FAIRE PAR LE FONDATEUR

Aucun prix, aucun secret, aucune référence d'achat dans cette liste. Cocher chaque ligne (hors dépôt) avant l'étape citée.

| # | À acheter ou à faire | Marqueur de la valeur obtenue | Étape |
|---|---|---|---|
| 1 | Acheter les **12 domaines d'envoi** (distincts du domaine principal) | `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_12>` | J-30 |
| 2 | Acheter le **serveur d'envoi** (Ubuntu 24.04, distinct de la prod du CRM) | `<IP_GESTION>` | J-30 |
| 3 | Obtenir **3 IP d'envoi dédiées** (IPv4 uniques, hors route par défaut) | `<IP_ENVOI_1>` à `<IP_ENVOI_3>` | J-30 |
| 4 | Faire **ouvrir le port 25 sortant** chez l'hébergeur (réponse écrite de l'hébergeur) | — | J-30 |
| 5 | Publier chez le registraire : **SPF, DKIM, DMARC** de chacun des 12 domaines (le SPF d'un domaine liste son IP) | `<SELECTEUR_DKIM>` | J-21 |
| 6 | Faire poser chez l'hébergeur le **PTR** (DNS inverse) de chaque IP (`<IP_ENVOI_1>` à `_3`) vers son nom (`<HELO_1>` à `<HELO_3>`), puis publier le A de chaque nom | `<HELO_1>` à `<HELO_3>` | J-21 |
| 7 | S'inscrire à **Postmaster Tools** (Google) et à **SNDS / JMRP** (Microsoft) pour les 12 domaines et les 3 IP | — | J-21 |
| 8 | Créer les **boîtes témoins** chez les fournisseurs à tester (jamais d'adresse dans le dépôt) | `<FOURNISSEUR_TEMOIN>` | J-20 |
| 9 | Prendre la **décision juridique D11** (adresses générales, repli) : écrite, datée ; sans elle `envoi.repli_generique` reste éteint | — | avant J0 |
| 10 | Poser `ENVOI_REEL_ACTIF=true` soi-même, **mode témoins actif** (voir « Écrire aux témoins AVANT le feu vert ») ; puis, trois jours verts plus tard, donner le **feu vert écrit** à l'écran « Feu vert » | — | J-3, puis J0 |

Variables de l'envoi (toutes posées dans le `.env` du serveur du CRM, jamais dans le dépôt ; le modèle est `.env.example`) :
`ENVOI_REEL_ACTIF`, `ENVOI_PLAFOND_JOUR`, `ENVOI_RELEVE_ACTIF`, `ENVOI_FOURRE_TOUT_ESPACE`, `ENVOI_FOURRE_TOUT_BOITES`, `ENVOI_TEMOINS_RELEVE_ACTIF`,
`ENVOI_PLAFOND_GLOBAL_JOUR`, `ENVOI_PLAFOND_GLOBAL_BORNE`, `ENVOI_CHAUFFE_PLAFOND_DOMAINE_JOUR`, `ENVOI_CHAUFFE_PLAFOND_IP_JOUR`, `ENVOI_CLE_EMPREINTE`, `ENVOI_CLE_EMPREINTE_PERSONNES`, `ENVOI_CLES_CODES_CAMPAGNE`, `ENVOI_CLE_CODES_CAMPAGNE_VERSION`,
`ENVOI_CLE_DESINSCRIPTION`, `ENVOI_DESINSCRIPTION_VALIDITE_JOURS`, `ENVOI_DESINSCRIPTION_HOTE`,
`ENVOI_DESINSCRIPTION_URL_APP`, `ENVOI_DESINSCRIPTION_URL_API`, `ENVOI_CONTACT_DESINSCRIPTION`, `ENVOI_K1_ACTIF`,
`ENVOI_SERVEUR_URLS`, `ENVOI_SERVEUR_SECRETS`, `ENVOI_SERVEUR_CLE_ID`, `ENVOI_SERVEUR_CLE_IDS`,
`ENVOI_SERVEUR_CA_PATH`, `ENVOI_SERVEUR_CLIENT_CERT_PATH`, `ENVOI_SERVEUR_CLIENT_KEY_PATH`,
`ENVOI_SERVEUR_EMPREINTE_CLE`, `ENVOI_SERVEUR_CONNECT_TIMEOUT`, `ENVOI_SERVEUR_TIMEOUT`, `ENVOI_SERVEUR_ACCES_CLE`,
`ENVOI_SMTP_DELAI_4XX_MINUTES`, `ENVOI_SMTP_DELAI_BOITE_BLOQUEE_MINUTES`, `ENVOI_DNS_DOMAINES`,
`ENVOI_LISTES_NON_FIABLE_BLOQUE_APRES_MINUTES`, `ENVOI_LISTES_IPS`, `ENVOI_SANTE_ACTIF`.

## J-30 — achats (le fondateur)
- Geste : lignes 1 à 4 du tableau ci-dessus.
- Contrôle : les quatre lignes sont cochées, les références sont notées hors dépôt, et l'hébergeur a confirmé par écrit
  l'ouverture du port 25 sortant.
- Retour arrière : annuler l'achat chez le fournisseur ; rien n'est posé dans le CRM.

## J-21 — serveur installé
Suivre les sections J-21 **dans l'ordre du document** : la passerelle AVANT le CRM, à l'installation comme à chaque mise à jour.
**Aucun envoi entre les deux** : un CRM pas encore à jour compte un refus de la passerelle comme un échec, et arrête le contact au dixième.
Si l'envoi réel tourne déjà : `php artisan envoi:tout-arreter <ID_ESPACE>` avant, `php artisan envoi:reprendre <ID_ESPACE>` après.
- Geste : `infra/serveur-envoi/RUNBOOK.md`, « Installer (une fois) », puis « DKIM (K5) ». S'arrêter là : la suite est ci-dessous.
- Contrôle, sur le serveur d'envoi : `curl -s http://127.0.0.1:8000/api/check-liveness/` répond.
- Retour arrière : `systemctl disable --now kumomta-envoi` sur le serveur d'envoi ; rien n'est encore posé dans le CRM.

## J-21 — passerelle (nginx, php-fpm, AC privée)

Le CRM la joint à une **seule adresse, partout la même : `https://<IP_GESTION>`**. Le certificat est émis pour cette IP : un nom d'hôte serait refusé.
Le pare-feu n'y admet que le CRM. Détail : `infra/serveur-envoi/RUNBOOK.md`, « Passerelle ».
1. Sur le serveur d'envoi, en root, depuis `infra/serveur-envoi/passerelle/deploiement` : `./installer-passerelle.sh` (à blanc), puis `./installer-passerelle.sh --oui`.
2. Créer la clé HMAC de l'espace (`openssl rand -hex 32`) et l'écrire avec un éditeur dans `/etc/passerelle/passerelle.env` :
   `PASSERELLE_CLES='{"<ID_ESPACE>":"<CLE_HMAC>"}'`, puis `systemctl restart axion-passerelle`. Laisser `PASSERELLE_KUMO_URL` vide et `ENVOI_REEL_ACTIF=false`.
3. Copier sur le serveur du CRM, par le poste d'administration, `/etc/passerelle/tls/ac.pem`, `/etc/passerelle/client/client.pem` et
   `/etc/passerelle/client/client.key`, lisibles par le seul compte du CRM. Puis, sur le serveur d'envoi : `rm /etc/passerelle/client/client.key`.
- Contrôle, sur le serveur d'envoi : `./installer-passerelle.sh --verifier` rend le code 0, avec « requete signee acceptee ». Seul avertissement admis ici : `limites.json` absent.
- Contrôle, depuis le serveur du CRM : `curl -sS --cacert <CHEMIN_AC> https://<IP_GESTION>/v1/sante` affiche `{"erreur":"certificat_client_requis"}`.
  La passerelle est joignable et refuse un appel sans certificat, comme prévu. Aucune réponse : pare-feu ou `IP_CRM_PROD` faux.
- Retour arrière après une **première pose** : `systemctl disable --now axion-passerelle-web axion-passerelle` (les secrets restent dans `/etc/passerelle`).
  Après une mise à jour : `./installer-passerelle.sh --retour`.

## J-21 — garde-fous du serveur d'envoi (`limites.json`), AVANT `PASSERELLE_KUMO_URL`

Le serveur d'envoi refuse seul ce qui sort de ce fichier, même si le CRM se trompe. Sans lui, ou s'il est invalide, il répond 503
`limites_indisponibles` : rien ne part, rien n'est perdu. Le CRM ne peut ni l'écrire ni le lire.

**1. Préparer** `/root/limites.json` sur le serveur d'envoi, à partir de `infra/serveur-envoi/passerelle/limites.example.json`. Toutes les
clés sont obligatoires, aucune autre n'est admise ; les nombres sont des entiers ; les noms sont en minuscules, sans `https://` ni `*`.

| Clé | Contenu |
|---|---|
| `version` | entier, à augmenter à **chaque** modification : c'est lui qu'on relit au contrôle |
| `domaines_from` | les domaines d'envoi `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_12>` |
| `hotes_liens` | **tous** les hôtes de liens et d'images admis (liste ci-dessous) |
| `domaines_interdits` | domaines jamais admis, sous-domaines compris. L'emporte sur `hotes_liens` : ne pas y mettre un domaine dont dépend l'hôte de désinscription |
| `domaines_suspendus` | domaines d'envoi à arrêter tout de suite, sans toucher au CRM |
| `plafonds` | `jour` et `heure` par espace, `domaine_jour` par domaine d'envoi, `global_jour` pour tout le serveur |
| `debit_minute` | messages par minute, tous espaces confondus ; 1 au moins (à 0, le fichier est refusé : pour tout couper, voir « Coupure ») |

`hotes_liens`, nom **exact** (un domaine n'admet pas ses sous-domaines ; `www.` se déclare à part) :
- l'hôte du lien de désinscription, présent dans **chaque** message : celui de `ENVOI_DESINSCRIPTION_URL_APP` ou `ENVOI_DESINSCRIPTION_URL_API`
  (selon `ENVOI_DESINSCRIPTION_HOTE`) ; si `ENVOI_DESINSCRIPTION_PAR_DOMAINE=true`, **un hôte par domaine**, `<PRÉFIXE>.<DOMAINE_ENVOI_1>` à
  `<PRÉFIXE>.<DOMAINE_ENVOI_12>` (`<PRÉFIXE>` = `ENVOI_DESINSCRIPTION_PREFIXE`) ;
- tout hôte cité dans le **pied de message** (identité et bloc d'information, écran « Réglages → Identité ») : un seul oubli bloque tous les messages ;
- les hôtes des liens et images des campagnes. Un lien autorisé dans le CRM (« Autoriser ces liens ») reste sans effet tant que son hôte n'est pas ici.

Plafonds : **supérieurs ou égaux** à ceux du CRM (`ENVOI_PLAFOND_JOUR`, `ENVOI_PLAFOND_GLOBAL_JOUR`), qui doivent freiner les premiers.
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
Depuis le serveur du CRM, seul admis par le pare-feu ; la clé est saisie à l'invite, jamais en argument. Le CRM lui-même n'interroge pas
le serveur tant que `ENVOI_REEL_ACTIF` est faux :

```bash
read -rsp 'Clé HMAC de la source : ' CLE; export CLE; echo
WS=<ID_ESPACE>; TS=$(date +%s); NONCE=$(cat /proc/sys/kernel/random/uuid)
SIG=$(printf 'GET\n/v1/sante\n%s\n%s\n%s\n' "$TS" "$NONCE" "$WS" | php -r 'echo hash_hmac("sha256", stream_get_contents(STDIN), getenv("CLE"));')
curl -sS --cacert <CHEMIN_AC> --cert <CHEMIN_CERTIFICAT_CLIENT> --key <CHEMIN_CLE_CLIENT> \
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
  - `ENVOI_SERVEUR_CA_PATH`, `ENVOI_SERVEUR_CLIENT_CERT_PATH`, `ENVOI_SERVEUR_CLIENT_KEY_PATH` : les trois fichiers copiés à l'étape « passerelle » ;
  - à laisser par défaut sauf besoin : `ENVOI_SERVEUR_CLE_ID`, `ENVOI_SERVEUR_CLE_IDS`, `ENVOI_SERVEUR_EMPREINTE_CLE`, `ENVOI_SERVEUR_CONNECT_TIMEOUT`,
    `ENVOI_SERVEUR_TIMEOUT`.
- Puis `php artisan config:clear`.
- Contrôle : relancer le contrôle signé de `/v1/sante` (section `limites.json`) avec ces trois chemins et cette clé : statut 200.
- Retour arrière : retirer `<SOURCE>` de `ENVOI_SERVEUR_URLS` et de `ENVOI_SERVEUR_SECRETS`, puis `php artisan config:clear`.

## J-21 — serveur d'envoi inscrit dans le CRM
Sans cette étape, tout envoi par `kumo` est refusé (`source_ambigue`) : il faut **exactement un** serveur actif par espace.
- Avant : la section précédente est faite (sinon la configuration sera dite incomplète).
- Commande : `php artisan envoi:serveur <ID_ESPACE> inscrire <SOURCE> https://<IP_GESTION> --auteur=<AUTEUR>`. L'auteur est un nom, jamais une
  adresse e-mail. L'adresse doit être celle de `ENVOI_SERVEUR_URLS`. Jamais le secret en argument. Rejouer la commande ne crée pas de doublon.
- Contrôle : `php artisan envoi:serveur <ID_ESPACE> lister` montre une seule ligne « actif », configuration « complète ». Cela ne prouve pas que le
  serveur répond (aucune connexion) : c'est le rôle du contrôle signé de `/v1/sante` ci-dessus.
- `desactiver` est **refusée tant que des demandes de retrait attendent** (oppositions) : elles partiraient vers le serveur suivant, alors que le
  message est peut-être dans la file de celui-ci. Lancer `php artisan envoi:retraits:envoyer`, puis recommencer. Serveur perdu ou injoignable
  seulement : ajouter `--malgre-retraits` (le nombre de demandes est consigné au journal), et vider ou couper la file de l'ancien serveur.
- Retour arrière : `php artisan envoi:serveur <ID_ESPACE> desactiver <SOURCE> --auteur=<AUTEUR>`. Rien n'est supprimé ; `inscrire` réactive. Si l'envoi
  réel tourne déjà, `php artisan envoi:tout-arreter <ID_ESPACE>` d'abord : un serveur inactif ne remonte plus ni livraisons ni rebonds.

## J-21 — DNS publiés
- Geste : publier SPF, DKIM, DMARC, PTR et HELO (lignes 5 et 6 du tableau) ; poser `ENVOI_DNS_DOMAINES`
  (`{"<DOMAINE_ENVOI_1>":{"selecteur":"<SELECTEUR_DKIM>","helo":"<HELO_1>","ip":"<IP_ENVOI_1>"}}`).
- Commande : `php artisan envoi:controle-dns` (sans argument : elle lit `ENVOI_DNS_DOMAINES` et contrôle tous les domaines d'envoi ; elle est aussi planifiée chaque jour).
- Contrôle : tous les contrôles DNS verts, aucun écart signalé. Un seul rouge : ne pas poursuivre.
- Retour arrière : retirer les enregistrements chez le registraire ; vider `ENVOI_DNS_DOMAINES`.

## J-21 — IP inscrites et domaines reliés
- Commandes : `php artisan envoi:ip-inventaire <ID_ESPACE> ajouter <IP_ENVOI_1> --flux=prospection` (`--flux=lettre` pour une IP de la lettre ; sans `--flux`, la commande refuse), puis
  `php artisan envoi:domaine-ip <ID_ESPACE> <DOMAINE_ENVOI_1> <IP_ENVOI_1>`. Pour 12 domaines et 3 IP : voir « Commandes en lot ».
- Ou depuis la console : Réglages d'envoi, « Adresses IP et domaines d'envoi » (un code au propriétaire par changement, trois codes au plus par quart
  d'heure ; chaque changement retire le feu vert). Pour beaucoup de domaines, les commandes en lot sont plus rapides. Dans les deux cas, l'IP doit
  aussi être dans `IP_ENVOI` et `sources.json` du serveur d'envoi, et dans `ENVOI_LISTES_IPS`.
- Une IP inscrite par un espace, même mise hors service, est refusée à tous les autres.
- Poser `ENVOI_LISTES_IPS` (`<IP_ENVOI_1>@<ID_ESPACE>`) et `ENVOI_LISTES_NON_FIABLE_BLOQUE_APRES_MINUTES`.
- Contrôle : chaque IP d'envoi est inscrite, chaque domaine est relié à une IP, puis
  `php artisan envoi:listes-noires:controler` ne signale aucune IP listée.
- Retour arrière : « Tout arrêter » (`php artisan envoi:tout-arreter <ID_ESPACE>`). Ne PAS vider `ENVOI_LISTES_IPS` : une IP non déclarée n'est plus surveillée par la garde des listes noires (`GardeListes.php:12`), vider la liste ouvre la garde au lieu de la fermer.

## Commandes en lot (12 domaines, 3 IP)
À lancer depuis `backend/` sur le serveur du CRM, **après** avoir remplacé les marqueurs. Chaque commande est répétée sans variante :
elle refuse seule un doublon ou une IP inconnue. S'arrêter à la première erreur (`set -e`), jamais « passer au suivant ».
Les listes ci-dessous sont des exemples : les vraies valeurs ne sont que dans le terminal du serveur.

```bash
set -e
ESPACE=<ID_ESPACE>
IPS="<IP_ENVOI_1> <IP_ENVOI_2> <IP_ENVOI_3>"
# Inscrire les 3 IP (prospection).
for ip in $IPS; do php artisan envoi:ip-inventaire "$ESPACE" ajouter "$ip" --flux=prospection; done
# Relier chaque domaine à son IP : 4 domaines par IP (paires « domaine ip »).
while read -r domaine ip; do php artisan envoi:domaine-ip "$ESPACE" "$domaine" "$ip"; done <<'PAIRES'
<DOMAINE_ENVOI_1> <IP_ENVOI_1>
<DOMAINE_ENVOI_2> <IP_ENVOI_1>
<DOMAINE_ENVOI_3> <IP_ENVOI_1>
<DOMAINE_ENVOI_4> <IP_ENVOI_1>
<DOMAINE_ENVOI_5> <IP_ENVOI_2>
<DOMAINE_ENVOI_6> <IP_ENVOI_2>
<DOMAINE_ENVOI_7> <IP_ENVOI_2>
<DOMAINE_ENVOI_8> <IP_ENVOI_2>
<DOMAINE_ENVOI_9> <IP_ENVOI_3>
<DOMAINE_ENVOI_10> <IP_ENVOI_3>
<DOMAINE_ENVOI_11> <IP_ENVOI_3>
<DOMAINE_ENVOI_12> <IP_ENVOI_3>
PAIRES
```

- `ENVOI_LISTES_IPS` : une entrée par IP, `<IP_ENVOI_1>@<ID_ESPACE>,<IP_ENVOI_2>@<ID_ESPACE>,<IP_ENVOI_3>@<ID_ESPACE>`.
- `ENVOI_DNS_DOMAINES` : un objet par domaine (`selecteur`, `helo`, `ip`), les 12 entrées dans le même JSON.
- Contrôle du lot : `php artisan envoi:controle-dns` (les 12 domaines verts) puis `php artisan envoi:listes-noires:controler`
  (aucune des 3 IP listée). Un seul rouge : ne pas poursuivre, corriger la ligne du tableau de suivi.
- Retour arrière du lot : `php artisan envoi:ip-inventaire <ID_ESPACE> retirer <IP_ENVOI_n>` pour une IP, après
  « Tout arrêter » ; ne pas vider `ENVOI_LISTES_IPS` (voir plus haut).
- Bascule du J0, en lot : après le feu vert et la pose de `ENVOI_REEL_ACTIF=true` par le fondateur, **un domaine d'abord** ;
  les 11 autres seulement après la confirmation de réception du premier :

```bash
php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo   # premier domaine, seul
```
  Chaque domaine suivant (cocher le tableau de suivi entre deux) : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_n> kumo`, un à la fois.
  Arrêt d'un domaine : même commande avec `faux`.

## Facultatif : désinscription sur chaque domaine d'envoi

Lien `<PRÉFIXE>.<DOMAINE_ENVOI_n>` au lieu de l'hôte `app` ou `api`. Faux par défaut : rien ne change.
Dans cet ordre, avant d'allumer :

1. Un CNAME `<PRÉFIXE>.<DOMAINE_ENVOI_n>` vers le serveur du CRM, pour chaque domaine.
2. Un certificat TLS et un bloc Caddy par hôte, qui ne sert QUE `/desinscription/*`.
3. Ouvrir une adresse `https://<PRÉFIXE>.<DOMAINE_ENVOI_n>/desinscription/essai` : page « Lien non valide ».
4. Poser `ENVOI_DESINSCRIPTION_PREFIXE`, puis `ENVOI_DESINSCRIPTION_PAR_DOMAINE=true`.

Ne jamais changer le préfixe ni retirer un CNAME ensuite : les liens déjà envoyés en dépendent,
même pour un domaine qu'on n'utilise plus.

## J-20 — attestation du serveur réel et preuves des 22 points
- Commande : `php artisan envoi:serveur-reel-attester <ID_ESPACE> atteste --motif="<motif de 10 à 500 caractères, sans adresse>"`,
  puis fournir les preuves des 22 points à l'écran « Feu vert ».
- Contrôle : la liste de feu vert est complète sauf le feu vert final.
- Retour arrière : `php artisan envoi:serveur-reel-attester <ID_ESPACE> retire` ; le feu vert reste refusé.

## J-20 — boîtes fourre-tout
- Une boîte fourre-tout par domaine d'envoi (12 au plus), relevée par la même relève IMAP que les témoins (mêmes interrupteurs, éteints par défaut).
- Dans le `.env` du serveur uniquement : `ENVOI_FOURRE_TOUT_ESPACE` (identifiant de l'espace) et `ENVOI_FOURRE_TOUT_BOITES`
  (JSON `{"domaine":"identifiant-de-boîte"}`). Jamais de valeur réelle dans le dépôt ; les accès IMAP restent chiffrés (`DepotAccesImap`).
- Variables vides : aucune boîte relevée.

## J-20 — témoins
- Commandes : `php artisan envoi:temoin-ajouter <ID_ESPACE> <FOURNISSEUR_TEMOIN>` puis
  `php artisan envoi:temoins-acces <ID_ESPACE> <FOURNISSEUR_TEMOIN>` (adresse et mot de passe saisis à l'invite, jamais en argument).
- Poser ensuite `ENVOI_TEMOINS_RELEVE_ACTIF=true`, `ENVOI_RELEVE_ACTIF=true`, `ENVOI_SANTE_ACTIF=true`
  (la route `/v1/sante` doit répondre).
- Contrôle : `php artisan envoi:temoins-lister <ID_ESPACE>` montre chaque témoin ; `php artisan envoi:sante` est vert.
- Retour arrière : remettre les trois interrupteurs à `false`. **Jamais `envoi:temoins-off` ici** : cette commande ouvre l'envoi aux vrais destinataires (étape 9 du J0) ; elle est refusée sans feu vert accordé.

## J-3 — trois jours témoins verts
- Commande, chaque jour : `php artisan envoi:temoins-journee <ID_ESPACE> <FOURNISSEUR_TEMOIN> --reception=inbox --auth-alignee --bouton-vu --post-effectif`
  (retirer l'option qui n'est pas constatée ; `--reception=indesirables` ou `absent` si le message n'est pas en boîte de réception).
- Contrôle : journée verte trois jours de suite, vue avec `php artisan envoi:temoins-lister <ID_ESPACE>`.
- Retour arrière : toute journée rouge remet le compte à zéro ; ne pas poursuivre.
- Poser aussi `ENVOI_CONTACT_DESINSCRIPTION`, `ENVOI_CLE_DESINSCRIPTION`, `ENVOI_DESINSCRIPTION_HOTE`,
  `ENVOI_DESINSCRIPTION_URL_APP`, `ENVOI_DESINSCRIPTION_URL_API`, `ENVOI_DESINSCRIPTION_VALIDITE_JOURS`,
  `ENVOI_CLE_EMPREINTE`, `ENVOI_CLE_EMPREINTE_PERSONNES` (clé dédiée des empreintes de personnes du coffre de clés : secrète, 32 caractères au moins, stable, jamais `APP_KEY` ; la changer rend les clés existantes introuvables ; vide, le coffre refuse), `ENVOI_CLES_CODES_CAMPAGNE`, `ENVOI_CLE_CODES_CAMPAGNE_VERSION`,
  `ENVOI_SMTP_DELAI_4XX_MINUTES`, `ENVOI_SMTP_DELAI_BOITE_BLOQUEE_MINUTES`, `ENVOI_PLAFOND_JOUR`, `ENVOI_PLAFOND_GLOBAL_JOUR`,
  `ENVOI_JOURNAL_VERROU_SECONDES` (5 ; attente du verrou du journal hors base, 30 au plus), `ENVOI_PLAFOND_GLOBAL_BORNE` (300, borne du plafond global ; jamais plus de 5000 ; la relever est une décision du responsable du projet).
- Contrôle de la pose : chaque variable est présente dans le `.env` du serveur du CRM (jamais dans le dépôt).

## J-1 — essai à blanc
- Commandes : `php artisan envoi:valider-tableau <ID_ESPACE>` puis `php artisan envoi:essai-a-blanc <ID_ESPACE>`, campagne témoin,
  À faire **avant** de poser `ENVOI_REEL_ACTIF` (J-3) : un essai vaut 7 jours. Au-delà, le refaire ; il n'emprunte jamais le vrai serveur.
- Contrôle : aucune injection réelle dans le journal ; tout est « ATTENTE ».
- Retour arrière : rien n'est parti ; ne rien supprimer, mettre la campagne en pause.

## J-1 — contrôle des liens en « bloquer »
Le blocage s'impose de lui-même dès que `ENVOI_REEL_ACTIF` est vrai. **L'onglet « Liens » reste vide jusque-là** : seul un vrai cycle d'envoi le
remplit. Un onglet vide la veille ne prouve donc rien ; le contrôle se fait à la main.
1. Relire les liens de chaque campagne prête : chaque hôte est voulu et figure dans `hotes_liens` (`limites.json`).
2. Allumer `ENVOI_LIENS_SURVEILLANCE_ACTIVE` **et** `ENVOI_LIENS_SONDE_ACTIVE` au moins une heure avant (voir « Contrôle des liens »), puis
   lancer `php artisan envoi:liens:listes` et `php artisan envoi:liens:sonde`. Attendu : `listés=0 douteux=0`, puis `sans_réponse=0`. Le code 0
   seul ne suffit pas, et « éteinte » n'est pas un contrôle.
   Elles contrôlent d'avance **tous** les hôtes des messages à venir des campagnes **programmées** (validées, pas seulement en brouillon) : corps,
   pied de message et lien de désinscription. Sous les compteurs, elles nomment les hôtes `listés`, `douteux` ou `sans réponse`, avec la raison.
   Une ligne « lien de désinscription non calculable » : corriger `ENVOI_DESINSCRIPTION_*`, ou activer une boîte sur un domaine de prospection, puis relancer.
   Pied de message, réglage de désinscription ou boîte modifiés ensuite, ou campagne validée ensuite : relancer les deux commandes.
3. Poser `ENVOI_CONTROLE_LIENS=bloquer`, puis `php artisan config:clear && php artisan queue:restart`.
- Contrôle : l'onglet « Liens » n'affiche plus la mention du mode « avertir » ; les compteurs de l'étape 2 sont à zéro.
- Retour arrière : `ENVOI_CONTROLE_LIENS=avertir`, sans effet une fois `ENVOI_REEL_ACTIF` vrai.

## J0 — bascule (le fondateur, lui seul)
0. Relire `limites_version` (réponse signée de `/v1/sante`, section « garde-fous ») : absente ou inattendue, stop.
1. Avant tout : la ligne 9 (décision juridique D11) et la ligne 10 (feu vert écrit) du tableau sont faites. Sinon, stop.
2. Relancer la batterie des preuves à l'écran « Feu vert » (moins de 15 minutes avant le feu vert) : tout vert.
3. Accorder le feu vert à l'écran.
   **Une seule fois, au tout premier démarrage**, si la base n'a jamais été restaurée et n'a jamais envoyé :
   `php artisan envoi:restauration-rattraper --premiere-pose --auteur=<QUI>`. Sans ce témoin, l'envoi reste fermé (`runbook-restauration.md`).
4. Poser `ENVOI_REEL_ACTIF=true` et `ENVOI_K1_ACTIF=true` dans le `.env` du serveur du CRM, **par le fondateur**.
5. Redémarrer les services (`php artisan config:clear && php artisan queue:restart`).
6. Commande : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo`.
7. Premier cycle : `php artisan envoi:cycle` (il tourne ensuite chaque minute, planifié, tant que la porte est ouverte).
8. Aussitôt après ce premier cycle, onglet « Liens » de chaque campagne active. Un message retenu n'est pas perdu : il est réessayé plus tard.
   - Motif « n'a pas de contrôle récent » : **anormal** pour une campagne déjà programmée à la veille, même au premier cycle, car ses hôtes sont contrôlés
     d'avance (J-1, étape 2) : la surveillance ne passe plus, ou un réglage a changé depuis. Normal pour une campagne validée après ce contrôle. Rien à autoriser : lancer `php artisan envoi:liens:listes` et `php artisan envoi:liens:sonde`,
     corriger ce qu'elles nomment ; les messages repartent seuls à l'essai suivant (deux heures).
   - Autres motifs : corriger le message, ou autoriser le lien **et** ajouter son hôte à `hotes_liens`. L'autorisation est refusée (409) tant que
     l'hôte est suspendu, injoignable ou pas encore contrôlé.
9. **Sortie du mode témoins**, seulement quand le contrôle ci-dessous est vert : `php artisan envoi:temoins-off <ID_ESPACE> --auteur=<QUI>`.
   Jusque-là, seuls les témoins peuvent recevoir. Geste humain, local, journalisé avec le feu vert qui l'autorise. Refusé, raisons affichées, si aucun
   feu vert n'est en vigueur, si un point du groupe « témoins » **n'est plus vert** (six témoins, trois jours verts et alignés, relève branchée, arrivée
   prouvée), ou si le feu vert date d'avant le dernier retour aux témoins. Sortir le jour même de l'accord, ou garder la journée des témoins à jour.
- Contrôle : première injection de 1 message à une adresse témoin ; plafonds `ENVOI_PLAFOND_JOUR` respectés ; la réception
  est confirmée par `php artisan envoi:temoins-lister <ID_ESPACE>`.
- Retour arrière : `php artisan envoi:temoins-on` (section « Revenir aux témoins ») ou « Coupure ». Pour un domaine seulement : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> faux`.

## Après la sortie des témoins : ce qui doit rester vrai chaque jour
Accorder n'est plus demandé ; **continuer** l'est, à chaque cycle et à chaque message (`PLAN-FIN-ENVOI.md`, D12 bis). L'envoi s'arrête seul si :
- le contrôle DNS (5 h 45) n'est pas passé ou n'est pas vert : `php artisan envoi:controle-dns` ;
- une ressource est listée, ou son contrôle de listes a plus de 75 minutes : `php artisan envoi:listes-noires:controler` ;
- le dernier essai à blanc réussi a plus de 7 jours : `php artisan envoi:essai-a-blanc <ID_ESPACE>` **chaque semaine** ;
- la supervision, la relève, un frein, la désinscription ou la séparation des flux n'est plus en place, ou une preuve est annulée.

La raison est dans le journal du CRM : « envoi.cycle : espace sauté », champ `points`. La journée des six témoins n'est plus à saisir chaque jour
pour continuer ; un message en indésirables chez un témoin met toujours en pause.

## Écrire aux témoins AVANT le feu vert (J-3, trois jours de suite)
`php artisan envoi:temoins-envoyer <ID_ESPACE> --auteur=<QUI>` : un message d'essai par témoin et par jour (six au plus), par la vraie chaîne. Geste humain :
jamais planifié, jamais à l'écran. Un prospect, un contact ou une adresse opposée ne reçoit rien par ce chemin, et les campagnes attendent toujours le feu vert.

1. Une fois, avant le premier jour : tous les points de l'écran « Feu vert » verts, **sauf** ceux que seuls ces messages prouvent (trois journées, arrivée en
   boîte, bouton de désinscription, rapports DMARC) ; `php artisan envoi:essai-a-blanc <ID_ESPACE>` (il vaut 7 jours) ; aucune fiche du CRM, dans aucun espace, à l'adresse d'un témoin.
2. `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo`. Puis **le fondateur** pose `ENVOI_REEL_ACTIF=true` et `ENVOI_K1_ACTIF=true`, comme au J0
   (étapes 4 et 5 ; ce jour-là, elles seront déjà faites). Le mode témoins reste actif : ne pas lancer `envoi:temoins-off`. Attendre cinq minutes (premier contrôle `envoi:sante`).
   **Cet interrupteur allume aussi, dès maintenant** : la relève des boîtes, des fourre-tout et des témoins, le tirage des événements et la supervision (chacun si
   le sien est posé), le blocage des liens, les **vrais courriels de code de connexion**, et la **prospection LinkedIn réelle** si son propre interrupteur est allumé. Vérifier ce dernier avant.
3. Chaque jour, entre 8 h et 19 h : `php artisan envoi:controle-dns && php artisan envoi:listes-noires:controler`, puis la commande **dans les 15 minutes**.
4. Dans chaque boîte : dossier de réception, authentification, bouton de désinscription, **cliquer**. Relancer la commande : elle ne renvoie rien et donne l'heure de
   chaque désinscription reçue. Puis saisir la journée réelle (`envoi:temoins-journee`, section « J-3 »). Ce clic est noté au journal et n'oppose personne : le témoin
   doit recevoir le lendemain, et le registre d'opposition ne compte que de vraies personnes. Répondre « STOP », en revanche, oppose vraiment le témoin.
- Contrôle : **code 0**, six lignes « envoyé ». Sinon le tableau dit la raison ; corriger et relancer, un témoin déjà servi ne reçoit pas deux fois.
- Ces messages ne comptent ni comme prospection, ni comme information donnée, ni dans la montée en charge ; ils comptent dans le plafond du jour.
- Limite : seul le premier domaine de prospection avec une boîte active est éprouvé, celui par lequel partent les campagnes.
- Retour arrière : `php artisan envoi:tout-arreter <ID_ESPACE>`. `envoi:reprendre` fonctionne sans feu vert tant que l'espace n'est jamais sorti des témoins.

## Revenir aux témoins (à tout moment)
`php artisan envoi:temoins-on <ID_ESPACE> --auteur=<QUI> --motif="<10 à 500 caractères, sans adresse>"`

- Toujours permis, sans condition de fond, et rejouable. Plus aucun message ne part du CRM vers un vrai destinataire, même déjà en file dans le CRM :
  ces messages attendent, rien n'est perdu. Les témoins reçoivent encore.
- Contrôle : **code 0**. La commande attend la fin des envois déjà commencés (60 secondes ; `--attente=` de 0 à 600). Code 1 et « encore en route » : le mode
  témoins est actif, mais l'issue d'un envoi n'est pas connue ; la relancer jusqu'au code 0. Code 1 et « NON FAIT » : rien n'est changé ; relancer.
- **Un message déjà remis au serveur d'envoi n'est pas rappelé.** Pour le retenir : `php artisan envoi:tout-arreter <ID_ESPACE>`.
- Ressortir : accorder un **nouveau** feu vert (tous les points verts, batterie de moins de 15 minutes), puis `envoi:temoins-off`. L'ancien ne suffit plus,
  même si la commande a été lancée alors que le mode témoins était déjà actif.

## Coupure (à tout moment)
**Arrêt provisoire : « Tout arrêter ».** Après avoir « retiré » le feu vert, un nouvel accord exige d'abord de revenir aux témoins (section ci-dessus).
1. **« Tout arrêter » d'abord** : `php artisan envoi:tout-arreter <ID_ESPACE>` (ou le bouton à l'écran).
2. Le drapeau ensuite : remettre `ENVOI_REEL_ACTIF=false`, redémarrer (`PLAN-FIN-ENVOI.md`, section 9).
3. Reprise : commande locale seule (jamais par l'écran), **après** avoir rallumé `ENVOI_REEL_ACTIF` (le fondateur) et redémarré :
   `php artisan envoi:reprendre <ID_ESPACE> --auteur=<QUI>`.
- Contrôle de l'arrêt : plus aucune injection dans le journal.
- Contrôle de la reprise : **code 0 et « Reprise complète »**. La commande relit l'état du serveur et du registre local, ligne par ligne :

| Ligne | Sens | Quoi faire |
|---|---|---|
| `REPRIS` | constaté repris | rien |
| `RESTE EN PAUSE` | rien ne part ; la raison suit (drapeau éteint, feu vert, DNS, serveur, boîte) | corriger la raison, relancer la même commande |
| `ÉTAT INCONNU` | réponse du serveur perdue, illisible ou en échec | relancer après deux minutes ; `envoi:rejouer-commandes` renvoie aussi la demande tout seul, pendant une heure. Ensuite, une alerte invite à relancer à la main |
| `HORS SERVICE` | serveur désactivé, laissé en pause | rien, sauf s'il doit resservir |

  Elle se relance autant de fois que nécessaire, même quand « Tout arrêter » n'est plus armé, et ne touche que `<ID_ESPACE>`.
- **Un arrêt demandé après le début d'une reprise gagne toujours**, qu'il vise cet espace ou un autre : la reprise est refusée, ou une pause est renvoyée au
  serveur. Le rejeu automatique suit la même règle. Relancer `envoi:reprendre` quand l'arrêt n'est plus voulu.
- **« Tout arrêter » met en pause le serveur de TOUS les espaces.** Chaque autre espace se reprend par sa propre commande `envoi:reprendre`.
- Une pause `plafond` posée par le serveur d'envoi lui-même n'est pas visible d'ici : voir « Après une pause `plafond` ».

## Lever la pause d'un domaine ou d'une boîte
Un frein met un domaine ou une boîte en pause seul ; **rien ne lève cette pause tout seul**. Traiter la cause, relancer les contrôles, puis :

```bash
php artisan envoi:controle-dns && php artisan envoi:listes-noires:controler
php artisan envoi:domaine-lever-pause <ID_ESPACE> <DOMAINE_ENVOI_1> --auteur=<QUI> --motif="<10 à 500 caractères, sans adresse>"
php artisan envoi:boite-lever-pause <ID_ESPACE> <ID_BOITE> --auteur=<QUI> --motif="<10 à 500 caractères, sans adresse>"
```

- Refus (code 1, raisons affichées, rien n'est changé) si : « Tout arrêter » est armé ; le DNS n'est pas vert ou son contrôle a plus de 26 heures ; le
  domaine ou une IP déclarée de l'espace est listé, non fiable ou contrôlé depuis plus de 75 minutes ; le domaine dépasse encore un seuil (rebonds,
  plaintes, refus, « STOP » ; rebonds et refus du jour comptés sur 24 heures glissantes) ; **les retours ne sont plus lus** : événements d'un serveur actif
  arrêtés, ou pas lus **jusqu'au bout** depuis 45 minutes, même règle pour chaque boîte du domaine à accès IMAP, domaine relié sans serveur actif ; pour une boîte, son domaine est en pause ou son serveur vient de refuser (dix minutes).
- « Retard en cours de lecture » : des rebonds restent à lire ; attendre la fin de la lecture, qui avance chaque minute, puis relancer.
- « Un message de la boîte n'a pas pu être lu » : il est mis à l'écart au troisième essai, puis la boîte ne bloque plus. S'il échoue encore, son numéro est
  dans le journal (« message en échec ») : le traiter à la main, puis le sortir de la boîte de réception.
- Un message arrivé en indésirables chez un témoin ne se mesure pas : le motif doit dire ce qui a été vérifié.
- Une suspension faite à la main se lève aussi par l'écran ou `envoi:boite-reprendre`. Une pause de tout l'espace : `envoi:lever-pause`.
- Contrôle : code 0 ; la levée est au journal (`pause_domaine_levee`, `pause_boite_levee`) avec l'auteur et le motif.
- **Pause de liste noire** (domaine, ou IP déclarée de l'espace) : `envoi:domaine-lever-pause` la lève aussi, avec n'importe quel domaine sain de l'espace pour
  une IP. Il faut que le retrait soit constaté : au moins deux contrôles complets « non listé », à une heure d'écart, sans échec ni réponse illisible entre
  les deux, et le dernier de moins de 75 minutes. Leurs dates doivent se suivre, sans trou de plus de 75 minutes : après une surveillance arrêtée ou une
  horloge fausse, l'heure se compte de nouveau. Compter donc un peu plus d'une heure après le retrait. Journal : `pause_liste_noire_levee`.
- Ligne « RESTE BLOQUÉ » : la pause du domaine est levée, mais le retrait d'une liste noire n'est pas encore constaté. Relancer plus tard.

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
| 9 | `<DOMAINE_ENVOI_9>` | `<IP_ENVOI_3>` | | | | | | | | |
| 10 | `<DOMAINE_ENVOI_10>` | `<IP_ENVOI_3>` | | | | | | | | |
| 11 | `<DOMAINE_ENVOI_11>` | `<IP_ENVOI_3>` | | | | | | | | |
| 12 | `<DOMAINE_ENVOI_12>` | `<IP_ENVOI_3>` | | | | | | | | |

Une ligne par IP, à part : `<IP_ENVOI_1>`, `<IP_ENVOI_2>`, `<IP_ENVOI_3>` — inscrite (`ip-inventaire`), dans `ENVOI_LISTES_IPS`, PTR posé, non listée.

## Contrôle des liens (ENV-L5B)

- `ENVOI_CONTROLE_LIENS` : `avertir` (défaut, journalise) ou `bloquer`. Dès que `ENVOI_REEL_ACTIF` est vrai, le blocage s'impose, quelle que soit cette valeur.
- `ENVOI_LIENS_SITE_PRINCIPAL`, `ENVOI_LIENS_HOTES_LISTES` (hôtes signalés), `ENVOI_LIENS_DOMAINES_CLIENTS` (domaines réservés aux clients).
- `ENVOI_OPERATEURS_PLATEFORME` : identifiants des opérateurs autorisés à forcer (vide = personne).
- `ENVOI_LIENS_SURVEILLANCE_ACTIVE` (faux) : DBL et SURBL toutes les 15 minutes, site principal compris. Hôte listé = messages qui le portent suspendus, alerte, reprise manuelle par un opérateur. L'éteindre ne lève pas une suspension et rend la reprise impossible : une alerte critique le rappelle tant que des messages attendent ; la rallumer, attendre un passage favorable, puis reprendre. Exige un résolveur DNS LOCAL (ni le relais DNS de Docker, ni un résolveur public) : sinon tout est « douteux » et les messages avec lien attendent. À allumer au moins une heure avant le premier départ, puis vérifier `envoi:liens:listes` (code 0). Un passage en échec donne une alerte critique (une par heure au plus) ; si plus aucun contrôle favorable n'arrive, le séquenceur alerte aussi quand des messages attendent, en citant les hôtes de tous les messages retenus du cycle.
- `ENVOI_LIENS_SONDE_ACTIVE` (faux) : sonde HTTP horaire (`envoi:liens:sonde`). `ENVOI_LIENS_SONDE_ECHECS_MAX` (3) échecs de suite = « lien injoignable », alerte critique (une par panne, puis une par campagne qui attend cet hôte), nouvel essai toutes les 2 heures. Un lien de DÉSINSCRIPTION injoignable retient le message même en `avertir`. Un passage dure dix minutes au plus ; au-delà, les hôtes restants passent les premiers au suivant.
- Éteindre la surveillance ne lève PAS une suspension : seule la reprise manuelle le fait, et elle exige un contrôle favorable de moins de 45 minutes, postérieur à la suspension : la surveillance doit donc être allumée.

## Message d'information seul (article 14 du RGPD)

- `ENVOI_INFORMATION_ACTIVE` (faux) : message d'information seul (article 14) aux personnes gardées 30 jours ou plus sans avoir été informées ; exige aussi la notice validée. Voir `message-information.md`.
