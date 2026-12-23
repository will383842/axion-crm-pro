# Jour J — procédure ordonnée de bascule vers l'envoi réel (version complète, lot X9-B)

Règle : **le fondateur** est seul à poser `ENVOI_REEL_ACTIF=true`. Aucun agent, aucun lot ne le touche.
Chaque étape = geste, commande exacte, **contrôle qui prouve que l'étape est faite**, retour arrière.
Toutes les commandes citées existent (`php artisan list`) ; un test (`VariablesEnvoiDocumenteesTest`) le vérifie.
Dans toute la procédure, `<ID_ESPACE>` est l'identifiant de l'espace de travail du CRM.

Le dépôt est public : les vraies valeurs ne vont **jamais** dans le dépôt, seulement sur les serveurs. Dans ce document,
chaque valeur à acheter ou à poser est un marqueur : `<DOMAINE_ENVOI_1>` à `<DOMAINE_ENVOI_12>`, `<IP_ENVOI_1>` à `<IP_ENVOI_3>`, `<IP_GESTION>`,
`<SERVEUR_ENVOI>`, `<SELECTEUR_DKIM>`, `<HELO_1>`, `<FOURNISSEUR_TEMOIN>`. Remplacer chaque marqueur par la vraie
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
| 10 | Donner le **feu vert écrit** à l'écran « Feu vert », puis poser `ENVOI_REEL_ACTIF=true` soi-même | — | J0 |

Variables de l'envoi (toutes posées dans le `.env` du serveur du CRM, jamais dans le dépôt ; le modèle est `.env.example`) :
`ENVOI_REEL_ACTIF`, `ENVOI_PLAFOND_JOUR`, `ENVOI_RELEVE_ACTIF`, `ENVOI_FOURRE_TOUT_ESPACE`, `ENVOI_FOURRE_TOUT_BOITES`, `ENVOI_TEMOINS_RELEVE_ACTIF`,
`ENVOI_PLAFOND_GLOBAL_JOUR`, `ENVOI_PLAFOND_GLOBAL_BORNE`, `ENVOI_CHAUFFE_PLAFOND_DOMAINE_JOUR`, `ENVOI_CHAUFFE_PLAFOND_IP_JOUR`, `ENVOI_CLE_EMPREINTE`, `ENVOI_CLE_EMPREINTE_PERSONNES`, `ENVOI_CLES_CODES_CAMPAGNE`, `ENVOI_CLE_CODES_CAMPAGNE_VERSION`,
`ENVOI_CLE_DESINSCRIPTION`, `ENVOI_DESINSCRIPTION_VALIDITE_JOURS`, `ENVOI_DESINSCRIPTION_HOTE`,
`ENVOI_DESINSCRIPTION_URL_APP`, `ENVOI_DESINSCRIPTION_URL_API`, `ENVOI_CONTACT_DESINSCRIPTION`, `ENVOI_K1_ACTIF`,
`ENVOI_SERVEUR_URLS`, `ENVOI_SERVEUR_SECRETS`, `ENVOI_SERVEUR_CLE_ID`, `ENVOI_SERVEUR_CLE_IDS`,
`ENVOI_SERVEUR_CA_PATH`, `ENVOI_SERVEUR_CLIENT_CERT_PATH`, `ENVOI_SERVEUR_CLIENT_KEY_PATH`,
`ENVOI_SERVEUR_EMPREINTE_CLE`, `ENVOI_SERVEUR_CONNECT_TIMEOUT`, `ENVOI_SERVEUR_TIMEOUT`,
`ENVOI_SMTP_DELAI_4XX_MINUTES`, `ENVOI_SMTP_DELAI_BOITE_BLOQUEE_MINUTES`, `ENVOI_DNS_DOMAINES`,
`ENVOI_LISTES_NON_FIABLE_BLOQUE_APRES_MINUTES`, `ENVOI_LISTES_IPS`, `ENVOI_SANTE_ACTIF`.

## J-30 — achats (le fondateur)
- Geste : lignes 1 à 4 du tableau ci-dessus.
- Contrôle : les quatre lignes sont cochées, les références sont notées hors dépôt, et l'hébergeur a confirmé par écrit
  l'ouverture du port 25 sortant.
- Retour arrière : annuler l'achat chez le fournisseur ; rien n'est posé dans le CRM.

## J-21 — serveur installé
1. Geste : suivre `infra/serveur-envoi/RUNBOOK.md` (installation, puis DKIM, puis la ligne `PASSERELLE_KUMO_URL`).
2. Poser sur le serveur du CRM : `ENVOI_SERVEUR_URLS`, `ENVOI_SERVEUR_SECRETS`, `ENVOI_SERVEUR_CLE_ID`,
   `ENVOI_SERVEUR_CLE_IDS`, `ENVOI_SERVEUR_CA_PATH`, `ENVOI_SERVEUR_CLIENT_CERT_PATH`, `ENVOI_SERVEUR_CLIENT_KEY_PATH`,
   `ENVOI_SERVEUR_EMPREINTE_CLE`, `ENVOI_SERVEUR_CONNECT_TIMEOUT`, `ENVOI_SERVEUR_TIMEOUT`.
- Contrôle : `curl -s https://<SERVEUR_ENVOI>/v1/sante` répond (passerelle servie) ; sur le serveur d'envoi,
  `curl -s http://127.0.0.1:8000/api/check-liveness/` répond.
- Retour arrière : arrêter le service sur le serveur ; `ENVOI_SERVEUR_URLS` reste vide.

## J-21 — ordre de mise en service : la passerelle AVANT le CRM

Toujours dans cet ordre, et de même à chaque mise à jour qui touche les deux. `ENVOI_REEL_ACTIF` reste `false` des deux côtés.

1. **Serveur d'envoi** : `/etc/axion-envoi/sources.json`, puis `limites.json`, puis le code de la passerelle.
2. **Contrôle** : `/v1/sante` répond depuis le serveur du CRM. Avec les garde-fous, `limites_version` doit y figurer ; absent = fichier manquant ou refusé.
3. **CRM** ensuite.

Pourquoi : dans l'ordre inverse, le CRM parlerait à un serveur sans garde-fou.
**Aucun envoi entre les étapes 1 et 3** : un CRM pas encore à jour ne reconnaît pas un refus comme `lien_interdit`. Il le compte comme un échec, et arrête le contact au dixième, au lieu d'attendre.
Si l'envoi réel tourne déjà : `php artisan envoi:tout-arreter <ID_ESPACE>` avant l'étape 1, `php artisan envoi:reprendre <ID_ESPACE>` après l'étape 3.
Retour arrière : « Tout arrêter », puis le CRM d'abord, la passerelle ensuite.

### Liste `hotes_liens` (fichier `limites.json`)

**Arrive avec le lot ENV-L1B (PR #1013, reprise dans le lot D #1058).** Tant qu'il n'est pas déployé, ce fichier n'est lu par personne.

- Fichier `/etc/axion-envoi/passerelle/limites.json`, à écrire d'après `infra/serveur-envoi/passerelle/limites.example.json` : `root:root`, `0644`, lecture seule pour la passerelle. Le CRM ne peut pas l'écrire.
- Clés toutes obligatoires, aucune autre admise : `version`, `domaines_from`, `hotes_liens`, `domaines_interdits`, `domaines_suspendus`, `plafonds` (`jour`, `heure`, `domaine_jour`, `global_jour`), `debit_minute`.
- `hotes_liens` : noms d'hôtes seuls, en minuscules, sans `https://`. Y mettre l'hôte de **désinscription** de chaque domaine d'envoi, les hôtes du **pied de message**, et tout hôte autorisé à l'écran « Liens » d'une campagne : une autorisation du CRM est sans effet si l'hôte manque ici.
- Hôte absent de la liste : refus 422 `lien_interdit`. Fichier absent, invalide ou modifiable par d'autres : refus 503 `limites_indisponibles`. Dans les deux cas rien ne part, et les messages attendent.
- Après un plafond atteint : relever le plafond, puis `php bin/lever-pause-abus.php <ID_ESPACE>` dans le dossier de la passerelle. La reprise du CRM ne lève pas cette pause.

## J-21 — retours du serveur (log hook)

Sans lui, aucun rebond ne remonte au CRM. **Éteint par défaut.** Procédure complète : `infra/serveur-envoi/loghook/INSTALLATION.md`.

- **Règle d'accès** : `loghook.php` est servi sur `127.0.0.1` seulement, par un bloc nginx à part (`listen 127.0.0.1:8081`), jamais sur le 443. Le code refuse aussi toute autre adresse, et tout appel sans le bon secret.
- **Règles de classement** : `loghook/rebonds/*.toml`. La première qui correspond gagne ; `defaut_bounce` et `defaut_transitoire` sont obligatoires.
- **Correspondance des espaces (`carte_espaces`)** : ce n'est pas une table de la base, mais un fichier JSON du serveur d'envoi, `{"étiquette":"<ID_ESPACE>"}`, dont le **chemin** est donné par `AXION_LOGHOOK_CARTE` dans `/etc/axion-loghook/relais.env`. Inutile pour les messages venus de la passerelle : l'étiquette y est déjà l'identifiant de l'espace (`kumomta/etiquettes.lua`). À remplir seulement si une étiquette n'est pas un identifiant ; sinon le retour est mis de côté (`sans_espace`), sans être perdu, et rejoué une fois le fichier corrigé et le relais redémarré.
- Commande : `./installer.sh --oui --avec-loghook`, à garder à **chaque** relance (sans ce drapeau, le hook s'éteint).
- Contrôle : sur le serveur d'envoi, `curl -fsS http://127.0.0.1:2580/sante` répond sans erreur.
- Retour arrière : `./installer.sh --oui` ; le relais vide sa file.

## J-21 — DNS publiés
- Geste : publier SPF, DKIM, DMARC, PTR et HELO (lignes 5 et 6 du tableau) ; poser `ENVOI_DNS_DOMAINES`
  (`{"<DOMAINE_ENVOI_1>":{"selecteur":"<SELECTEUR_DKIM>","helo":"<HELO_1>","ip":"<IP_ENVOI_1>"}}`).
- Commande : `php artisan envoi:controle-dns` (sans argument : elle lit `ENVOI_DNS_DOMAINES` et contrôle tous les domaines d'envoi ; elle est aussi planifiée chaque jour).
- Contrôle : tous les contrôles DNS verts, aucun écart signalé. Un seul rouge : ne pas poursuivre.
- Retour arrière : retirer les enregistrements chez le registraire ; vider `ENVOI_DNS_DOMAINES`.

## J-21 — IP inscrites et domaines reliés
- Commandes : `php artisan envoi:ip-inventaire <ID_ESPACE> ajouter <IP_ENVOI_1> --flux=prospection` (`--flux=lettre` pour une IP de la lettre ; sans `--flux`, la commande refuse), puis
  `php artisan envoi:domaine-ip <ID_ESPACE> <DOMAINE_ENVOI_1> <IP_ENVOI_1>`. Pour 12 domaines et 3 IP : voir « Commandes en lot ».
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
- Retour arrière : `php artisan envoi:temoins-off <ID_ESPACE>` ; remettre les trois interrupteurs à `false`.

## J-3 — trois jours témoins verts
- Commande, chaque jour : `php artisan envoi:temoins-journee <ID_ESPACE> <FOURNISSEUR_TEMOIN> --reception=inbox --auth-alignee --bouton-vu --post-effectif`
  (retirer l'option qui n'est pas constatée ; `--reception=indesirables` ou `absent` si le message n'est pas en boîte de réception).
- Contrôle : journée verte trois jours de suite, vue avec `php artisan envoi:temoins-lister <ID_ESPACE>`.
- Retour arrière : toute journée rouge remet le compte à zéro ; ne pas poursuivre.
- Poser aussi `ENVOI_CONTACT_DESINSCRIPTION`, `ENVOI_CLE_DESINSCRIPTION`, `ENVOI_DESINSCRIPTION_HOTE`,
  `ENVOI_DESINSCRIPTION_URL_APP`, `ENVOI_DESINSCRIPTION_URL_API`, `ENVOI_DESINSCRIPTION_VALIDITE_JOURS`,
  `ENVOI_CLE_EMPREINTE`, `ENVOI_CLE_EMPREINTE_PERSONNES` (clé dédiée des empreintes de personnes du coffre de clés : secrète, 32 caractères au moins, stable, jamais `APP_KEY` ; la changer rend les clés existantes introuvables ; vide, le coffre refuse), `ENVOI_CLES_CODES_CAMPAGNE`, `ENVOI_CLE_CODES_CAMPAGNE_VERSION`,
  `ENVOI_SMTP_DELAI_4XX_MINUTES`, `ENVOI_SMTP_DELAI_BOITE_BLOQUEE_MINUTES`, `ENVOI_PLAFOND_JOUR`, `ENVOI_PLAFOND_GLOBAL_JOUR`,
  `ENVOI_PLAFOND_GLOBAL_BORNE` (300, borne du plafond global ; jamais plus de 5000 ; la relever est une décision du responsable du projet).
- Contrôle de la pose : chaque variable est présente dans le `.env` du serveur du CRM (jamais dans le dépôt).

## J-1 — essai à blanc
- Commandes : `php artisan envoi:valider-tableau <ID_ESPACE>` puis `php artisan envoi:essai-a-blanc <ID_ESPACE>`, campagne témoin,
  `ENVOI_REEL_ACTIF` toujours `false`.
- Contrôle : aucune injection réelle dans le journal ; tout est « ATTENTE ».
- Retour arrière : rien n'est parti ; ne rien supprimer, mettre la campagne en pause.

## J0 — bascule (le fondateur, lui seul)
1. Avant tout : la ligne 9 (décision juridique D11) et la ligne 10 (feu vert écrit) du tableau sont faites. Sinon, stop.
2. Relancer la batterie des preuves à l'écran « Feu vert » (moins de 15 minutes avant le feu vert) : tout vert.
3. Accorder le feu vert à l'écran.
4. Poser `ENVOI_REEL_ACTIF=true` et `ENVOI_K1_ACTIF=true` dans le `.env` du serveur du CRM, **par le fondateur**.
5. Redémarrer les services (`php artisan config:clear && php artisan queue:restart`).
6. Commande : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> kumo`.
7. Premier cycle : `php artisan envoi:cycle` (il tourne ensuite chaque minute, planifié, tant que la porte est ouverte).
- Contrôle : première injection de 1 message à une adresse témoin ; plafonds `ENVOI_PLAFOND_JOUR` respectés ; la réception
  est confirmée par `php artisan envoi:temoins-lister <ID_ESPACE>`.
- Retour arrière : voir « Coupure ». Pour un domaine seulement : `php artisan envoi:domaine-adaptateur <ID_ESPACE> <DOMAINE_ENVOI_1> faux`.

## Coupure (à tout moment)
1. **« Tout arrêter » d'abord** : `php artisan envoi:tout-arreter <ID_ESPACE>` (ou le bouton à l'écran).
2. Le drapeau ensuite : remettre `ENVOI_REEL_ACTIF=false`, redémarrer (`PLAN-FIN-ENVOI.md:456`).
3. Reprise : commande locale `php artisan envoi:reprendre <ID_ESPACE>` seule (jamais par l'écran).
- Contrôle : plus aucune injection dans le journal après l'arrêt.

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
- **Passer `ENVOI_CONTROLE_LIENS` à `bloquer`**, avant J-1, pour voir les refus pendant l'essai et non au premier vrai départ :
  1. en `avertir`, corriger d'abord ce que le journal signale (`envoi.liens_signales`, `envoi.liens_injoignables`, `envoi.liens_a_verifier`) ;
  2. poser `ENVOI_CONTROLE_LIENS=bloquer` dans le `.env` du CRM, puis `php artisan config:clear && php artisan queue:restart` ;
  3. contrôle : l'onglet « Liens » d'une campagne n'affiche plus la mention du mode « avertir ». Toute valeur autre que `avertir` bloque, même mal écrite.
  Retour arrière : remettre `avertir` ; sans effet dès que `ENVOI_REEL_ACTIF` est vrai.
- Hôte injoignable : une alerte quand la sonde le constate, puis une par campagne qui l'attend (jamais une à chaque essai).
- « Autoriser ces liens » est refusé tant qu'un des hôtes est suspendu, injoignable ou sans contrôle récent : attendre, puis recommencer.
- `ENVOI_LIENS_SITE_PRINCIPAL`, `ENVOI_LIENS_HOTES_LISTES` (hôtes signalés), `ENVOI_LIENS_DOMAINES_CLIENTS` (domaines réservés aux clients).
- `ENVOI_OPERATEURS_PLATEFORME` : identifiants des opérateurs autorisés à forcer (vide = personne).
- `ENVOI_LIENS_SURVEILLANCE_ACTIVE` (faux) : DBL et SURBL toutes les 15 minutes, site principal compris. Hôte listé = messages qui le portent suspendus, alerte, reprise manuelle par un opérateur. Exige un résolveur DNS LOCAL (ni le relais DNS de Docker, ni un résolveur public) : sinon tout est « douteux » et les messages avec lien attendent. À allumer au moins une heure avant le premier départ, puis vérifier `envoi:liens:listes` (code 0). Un passage en échec donne une alerte critique (une par heure au plus) ; si plus aucun contrôle favorable n'arrive, le séquenceur alerte aussi quand des messages attendent.
- `ENVOI_LIENS_SONDE_ACTIVE` (faux) : sonde HTTP horaire (`envoi:liens:sonde`). `ENVOI_LIENS_SONDE_ECHECS_MAX` (3) échecs de suite = « lien injoignable », alerte critique, nouvel essai toutes les 2 heures. Un lien de DÉSINSCRIPTION injoignable retient le message même en `avertir`. Un passage dure dix minutes au plus ; au-delà, les hôtes restants passent les premiers au suivant.
- Éteindre la surveillance ne lève PAS une suspension : seule la reprise manuelle le fait, et elle exige un contrôle favorable de moins de 45 minutes, postérieur à la suspension : la surveillance doit donc être allumée.
