# Runbook K16 — le serveur d'envoi est perdu ou compromis

> **K16 PARTIEL.** Ce runbook et son script couvrent la reconstruction du socle (pare-feu, WireGuard d'administration, KumoMTA, clés DKIM). Les critères du plan 33 (l. 79) ne sont **pas tous tenus** : lots ouverts **avant K17**, listés en fin de document (K16-D1 à D6, sauf D5, soldée) : reconstruction en moins de 2 h sur VM vierge non démontrée (D1), état « à vérifier » non codé (D2), passerelle livrée mais jamais essayée sur un vrai serveur (D4), test « opposition reçue entre sauvegarde et panne » absent (D6), écart avec l'ADR 34 D3 (D3, ESCALADE).

Dépôt public : uniquement des marqueurs (`<domaine-1>`, `<ip-envoi>`, `<ip-gestion>`, `<ip-crm-prod>`). Aucun envoi réel n'est repris par ce document : la reprise est un geste humain, avec feu vert écrit du responsable du projet. La prod du CRM n'est jamais modifiée par ce runbook (ADR D7) : côté CRM, les secrets, l'URL et la source du nouveau serveur passent par la configuration d'environnement ; la seule écriture de données (la ligne `envoi_serveurs` du nouveau serveur, étape 4 ter) est un geste du responsable (`envoi:serveur`), pas du script.

**Quand l'utiliser** : serveur injoignable plus de 15 min sans cause connue (le CRM refuse déjà tout nouveau message ; la file déjà remise au serveur, elle, n'est pas retenue), disque ou VPS détruit, hébergeur qui coupe le compte, ou soupçon d'intrusion (accès inconnu, clé exposée, trafic sortant inattendu).

**Règle d'or** : un serveur compromis est traité comme perdu. On ne le « nettoie » pas : on le coupe et on reconstruit.

## Ce qui est perdu, ce qui ne l'est pas
- **Perdu avec le serveur** : les clés DKIM privées (principale ET secours : elles ne vivent que là, ADR D3), la file d'attente des messages, le journal local d'événements, les mots de passe d'injection, la clé privée WireGuard.
- **Conservé côté CRM** : la liste des envois, les oppositions, les plaintes, le curseur d'événements, le registre des domaines.
- **Conséquence sur le « sélecteur de secours déjà publié »** : sa clé privée est sur le même serveur. Si le serveur est perdu ou compromis, le secours est donc **brûlé aussi**. Il ne sert qu'à une rotation planifiée sur un serveur sain. On repart de NOUVEAUX sélecteurs (étape 4).

## Étapes (dans cet ordre, sans en sauter)

### 1. Arrêter les envois côté CRM (minutes)
- Mettre le module d'envoi en pause (arrêt global) : `php artisan envoi:tout-arreter <workspace> --auteur=<qui>` (par workspace ; la levée est `envoi:reprendre`, étape 5 pour les seuls témoins). Bloc de commandes du CRM à coller d'abord : début de `docs/envoi/JOUR-J.md`. Laisser `ENVOI_REEL_ACTIF=false`. Ne rien lancer d'autre.
- Noter l'heure UTC d'arrêt : c'est le début de la zone à rattraper (étape 6).
- Soupçon d'intrusion : demander à l'hébergeur de couper le réseau du VPS ou l'éteindre depuis sa console ; **conserver le disque** (instantané) pour l'analyse, sans le rebrancher.

### 2. Faire tourner les secrets HMAC (côté CRM, par le canal d'environnement habituel) — OBLIGATOIRE
- Nouveau secret par espace et par serveur ; l'ancien est invalidé tout de suite (pas de période de grâce en cas de compromission).
- Faire tourner aussi l'AC privée et le certificat client si le serveur est compromis (le CRM épingle l'AC : il refusera l'ancienne).
- Sans cette étape, quiconque détient l'ancien secret pourrait signer des réponses au nom du serveur. Cette étape n'est **pas facultative** : le script de reconstruction refuse de tourner sans la confirmation `CONFIRME_HMAC_TOURNE=oui`. Même pour un serveur simplement éteint sans soupçon, la rotation est exigée (le coût est faible, le doute coûte plus cher).

### 3. Retirer l'ancienne identité DKIM du DNS
- Pour chaque `<domaine-N>` : supprimer les TXT des anciens sélecteurs, principal ET secours (ou publier `p=` vide pour révoquer). Une clé volée ne doit plus pouvoir signer « valablement ».
- TTL court conseillé en temps normal (1 h) pour que ce retrait agisse vite.
- Rappel : les messages déjà envoyés restent vérifiables jusqu'à ce retrait ; c'est le prix d'une compromission.

### 4. Reconstruire sur un VPS vierge
- Commander/ouvrir le VPS **est une décision d'achat : ESCALADE au responsable du projet** (même hébergeur, projet dédié à l'envoi ; plan B documenté dans l'ADR D1). Le script ne commande rien.
- Ubuntu 24.04 seulement. **Amener le dépôt sur le VPS vierge** : depuis le poste d'administration, `git clone` du dépôt public (accès HTTPS sortant ouvert avant le pare-feu) puis `git checkout <commit>` où `<commit>` est le commit de `main` désigné par le responsable (relever le hash avec `git rev-parse HEAD` et le comparer à celui annoncé) ; à défaut, archive du même commit copiée par `scp`. Jamais une copie d'un autre serveur. Les valeurs réelles ne sont jamais dans le dépôt.
- Poser `/etc/axion-envoi/valeurs.env` (hors dépôt, voir `infra/serveur-envoi/RUNBOOK.md`) avec les nouvelles IP, toutes les IP d'envoi dans `IP_ENVOI` et, dans le même ordre, le nom du DNS inverse de chacune dans `NOMS_ENVOI`.
- **Répétition à blanc de l'installateur** avant tout : `infra/serveur-envoi/installer.sh` SANS option (valide les valeurs, rend les modèles dans un dossier temporaire, ne modifie rien), puis le script de reconstruction à blanc ci-dessous.
- Choisir deux **nouveaux** sélecteurs DKIM (jamais un ancien nom), puis, en root sur le nouveau serveur :
  ```
  export DOMAINES_ENVOI="<domaine-1>,<domaine-2>"
  export SELECTEUR_PRINCIPAL="<selecteur-nouveau-1>" SELECTEUR_SECOURS="<selecteur-nouveau-2>"
  export CONFIRME_ENVOIS_ARRETES=oui CONFIRME_HMAC_TOURNE=oui
  infra/serveur-envoi/reconstruction/reconstruire.sh        # à blanc : relire
  infra/serveur-envoi/reconstruction/reconstruire.sh --oui
  ```
  (les marqueurs ci-dessus sont à remplacer par les vraies valeurs, dans le terminal seulement, jamais dans un fichier du dépôt.) Le script refuse tout marqueur resté, installe le socle K3, génère les clés DKIM **sur place** et ne reprend **pas** l'envoi. Il pose aussi le groupe `axion-dkim` (GID 10025, celui de `docker-compose.yml`) et des clés en `0640 root:axion-dkim` (dossiers `0750`) : des clés `0600 root` seraient illisibles pour KumoMTA, qui refuserait tout en 451. Il vérifie et corrige aussi les clés déjà présentes.
  **Relance.** Après une reconstruction complète, ou un échec *avant* que `/opt/axion-envoi` existe, relancer `--oui` est sans danger. Après un **échec partiel** (socle posé, marque `/etc/axion-envoi/.reconstruit` non écrite), la relance est **refusée** (« serveur non vierge »). Le seul contournement est `AXION_FORCER_NON_VIERGE=oui`, avec ces précautions : (1) lire l'erreur et en corriger la cause ; (2) ne jamais supprimer une clé DKIM existante ; (3) s'assurer que c'est bien le serveur neuf, sans courrier ni file ; (4) relancer avec l'à blanc d'abord. L'installateur est idempotent et un domaine déjà initialisé est sauté (ses droits sont reverifiés).
- Mettre à jour : PTR/HELO/A de la nouvelle `<ip-envoi>`, les deux nouveaux TXT DKIM publiés, et le SPF des domaines : **ajouter** la nouvelle `<ip-envoi>` ET **RETIRER l'ancienne** (sinon, une fois réattribuée à un tiers, l'ancienne IP enverrait au nom de nos domaines avec un SPF valide et un DMARC aligné). Le contrôle DNS du jour (K12) doit être vert pour chaque couple (domaine, IP).
- Une nouvelle IP n'a pas de réputation : la chauffe repart au palier 1 (K8). Ne pas reprendre le volume d'avant.

### 4 bis. Remettre la passerelle sur le nouveau serveur
Sur le nouveau serveur, en root. Gestes, contrôles et retours arrière détaillés : `docs/envoi/JOUR-J.md`, sections J-21, dans cet ordre :
1. « passerelle » : `installer-passerelle.sh` à blanc, puis `--oui`. Il crée sur place une NOUVELLE AC privée et ses certificats ; ne jamais recopier `/etc/passerelle` de l'ancien serveur. Poser dans `PASSERELLE_CLES` les NOUVEAUX secrets de l'étape 2 (32 octets au moins), remettre au CRM la nouvelle AC, le certificat client et sa clé, puis effacer cette clé du serveur. `ENVOI_REEL_ACTIF=false` ne change pas ;
2. « garde-fous » : poser `limites.json`, contrôler `limites_version` depuis le CRM, puis seulement poser `PASSERELLE_KUMO_URL` ;
3. « retours du serveur d'envoi » : le log hook.

### 4 ter. Relier le CRM au nouveau serveur
« Tout arrêter » reste armé (étape 1). Avec le feu vert du responsable :
1. le nouveau serveur est une **nouvelle `source`** : l'ajouter à `ENVOI_SERVEUR_URLS` (`https://<ip-gestion>`, l'adresse du certificat, jamais un nom d'hôte) et à `ENVOI_SERVEUR_SECRETS`, poser les trois fichiers dans le volume `storage` du CRM et leurs chemins (`docs/envoi/JOUR-J.md`, « passerelle » étape 4 et « CRM réglé »), puis `recreer` : `.env` n'est lu qu'à la création des conteneurs. Le CRM épingle la nouvelle AC (l'ancienne est abandonnée) ;
2. « Tout arrêter » étant armé, `php artisan envoi:serveur <espace> desactiver <ancienne-source> --auteur=<qui>` (refusée s'il reste des demandes de retrait en attente ; serveur perdu : ajouter `--malgre-retraits`, et ne jamais relancer sa file), puis `php artisan envoi:serveur <espace> inscrire <nouvelle-source> https://<ip-gestion> --auteur=<qui>` (un second serveur actif est refusé) ;
3. contrôle : `php artisan envoi:serveur <espace> lister` montre la seule nouvelle source « actif », configuration « complète ».

### 5. Mode témoins d'abord (après les étapes 4 bis et 4 ter)
« Tout arrêter » retient aussi les messages aux témoins, et la passerelle neuve est éteinte. Dans cet ordre :
1. `php artisan envoi:temoins-on <espace> --auteur=<qui> --motif="<motif>"`, jusqu'au **code 0** : plus aucun vrai destinataire ne peut recevoir. Toujours code 1, « encore en route », plus de 60 minutes après l'arrêt : un envoi a été tué en plein travail, et rien ne le périme tant que `ENVOI_REEL_ACTIF` est faux ; lancer `php artisan envoi:perimer-reservations`, puis relancer ;
2. **le fondateur, lui seul**, pose `ENVOI_REEL_ACTIF=true` dans `/etc/passerelle/passerelle.env` du nouveau serveur, `systemctl restart axion-passerelle`, puis dans le `.env` du CRM, `recreer` (contrôles : `docs/envoi/JOUR-J.md`, J0, étapes 4 et 5) ;
3. `php artisan envoi:reprendre <espace> --auteur=<qui>` : lève « Tout arrêter » **pour les témoins seulement**, le mode témoins restant actif. Faire l'étape 7 avant l'étape 8 reste obligatoire.
- Vérifier : en-tête `Received` avec `<ip-envoi>` et jamais `<ip-gestion>`, SPF/DKIM/DMARC verts sur un message témoin, injection d'un message déjà signé refusée.

### 6. Rattraper les événements manquants — état « à vérifier », sans accusé
Le serveur perdu emportait ses événements non tirés. Le CRM ne doit **pas** deviner :
- **Tout message sans événement final** (livré, rebond, plainte) passe à **« à vérifier »**, **sans borne de temps** : ni « entre deux dates », ni « plus vieux que N heures ». Un message différé (4xx) encore en file sur le serveur perdu ne doit pas rester « en cours » pour toujours.
- « À vérifier » n'est **ni livré ni échoué** : aucun accusé de livraison, aucun compteur de succès, aucun rebond supposé. Pas de réinjection automatique (risque de doublon chez le destinataire).
- Compléter par la boîte de réception D2 (rebonds, plaintes ARF, réponses) via la relève IMAP : un rebond ou une plainte qui arrive après coup se rattache par son VERP et remplace l'état « à vérifier ».
- Au bout de 7 jours sans signe, la personne responsable décide, message par message ou par lot, de la suite (clore sans accusé, ou relancer à la main). Jamais automatique.
- **Curseur d'événements.** Le client refuse un curseur qui recule (`ClientServeurEnvoiHmac`) et bloque le tirage si l'époque de la passerelle change (409, intervention humaine). Donc **jamais de remise à zéro manuelle** du curseur de l'ancien serveur. Chemin : le nouveau serveur est une **nouvelle `source`** (nouvelle ligne `envoi_serveurs`, nouvelle URL et nouveau secret dans l'environnement), avec son propre curseur (vide au premier tirage) et sa propre époque ; l'ancienne source est désactivée et gardée en lecture pour l'historique. Commandes : étape 4 ter.
- **Une ligne `envoi_serveurs` active par passerelle**, pas par IP : la passerelle sert les événements par espace. Deux sources actives vers la même passerelle sont refusées au tirage (alerte, aucun événement lu) : en désactiver une (`envoi:serveur <espace> desactiver <source>`).
- **Tirage arrêté** (410 après 72 h, ou époque changée) : les envois de l'espace sont arrêtés et l'alerte est rappelée toutes les heures. Ordre : vérifier le serveur ; `envoi:tirer-evenements <espace> --reprendre=<source>` (vide tout le retard, puis débloque) ; `envoi:reprendre`. Lever l'arrêt avant la reprise ne sert à rien : il est réarmé à la minute. Même époque mais compteur revenu en arrière (base restaurée d'une copie) : reprise refusée, recréer la base de la passerelle. Une seule reprise à la fois par source : lancée deux fois, la seconde est refusée (« déjà en cours ») sans rien faire ; attendre la fin de la première. Si la commande annonce des événements perdus, ou si une alerte « définitivement perdus » arrive, des rebonds durs peuvent manquer : le noter avant de lever « Tout arrêter ».

### 7. Opposition rattrapée AVANT toute reprise (bloquant)
- Vider la file « à rattacher » de la relève IMAP (revue humaine L8) : un STOP, une plainte, une réponse hostile qui s'y trouve n'est **pas appliqué** tant qu'une personne ne l'a pas traité.
- Lancer la relève IMAP sur toute la fenêtre depuis l'heure d'arrêt (rattrapage 30 jours déjà prévu) et vérifier : zéro retour « à rattacher » de classe désinscription ou hostile en attente.
- Vérifier le registre de suppression côté CRM : chaque opposition connue est bien exclue de la prochaine campagne. **Tant que ce contrôle n'est pas vert, ne pas reprendre.**

### 8. Reprise (geste humain, feu vert écrit)
- Les deux `ENVOI_REEL_ACTIF` (passerelle et CRM) sont restés allumés depuis l'étape 5 ; sinon, le fondateur les rallume, passerelle d'abord. Pour couper : `docs/envoi/JOUR-J.md`, « Coupure ».
- Commande : accorder un **nouveau** feu vert, puis `php artisan envoi:temoins-off <espace> --auteur=<qui>` (local, journalisé, jamais par API). Si « Tout arrêter » a été réarmé entre-temps : `envoi:reprendre` d'abord.
- Conditions : étapes 1 à 7 faites (dont 4 bis et 4 ter) ; 3 jours de témoins verts sur le nouveau serveur ; DNS vert ; file « à rattacher » vide ; réputation (Postmaster/SNDS) consultée.
- Reprendre à un volume réduit (palier 1), par le responsable. Surveiller 48 h.
- Compromission : conserver l'instantané du disque, noter la chronologie, et se demander si les domaines sont à renouveler (décision du responsable, jamais automatique).

## Tableau rapide
| Cas | Étapes |
|---|---|
| Serveur éteint, rien de suspect | 1, 2 (jamais facultative), 4 à 8 (3 : retrait DKIM si les clés ne sont pas récupérables) |
| Disque perdu | 1 à 8 |
| Intrusion probable | 1 à 8, couper le réseau, garder l'instantané |
| Hébergeur coupe le compte | 1, ESCALADE (plan B Scaleway, ADR D1), 2 à 8 |

## Lots ouverts avant K17 (K16 partiel)
Critères du plan 33 (l. 79) **non tenus** ; chacun est un lot à ouvrir :
- **K16-D1 — reconstruction en moins de 2 h sur VM vierge** : non démontrée. Le banc K10 (`infra/banc-envoi`) n'est pas un Ubuntu complet avec systemd ; le script n'y est pas rejoué de bout en bout. Testé : refus sans marqueurs, à blanc, idempotence, droits des clés DKIM, shellcheck. À faire : essai chronométré sur un VPS jetable décidé par le responsable (achat) ; c'est aussi l'exercice réel, jamais répété (ancienne dette D4).
- **K16-D2 — état « à vérifier »** : défini ici, **pas codé** côté CRM (aucun état de ce nom dans `backend/app/Envoi`). Lot : état, vue de revue, test « aucun accusé », règle « sans événement final, sans borne de temps ».
- **K16-D3 — secours DKIM / ADR 34 D3** : l'ADR donne comme parade un « sélecteur de secours publié d'avance » ; ses clés vivent sur le serveur et sont perdues avec lui (voir plus haut). L'ADR n'est pas modifié ici ; option à trancher par le responsable (sauvegarde chiffrée hors serveur du secours seul, contraire au principe D3 actuel). ESCALADE.
- **K16-D4 — passerelle** : livrée (étape 4 bis). Reste à prouver sur un vrai serveur : systemd, pare-feu chargé, liaison avec le CRM. Bloquant pour les témoins et la reprise.
- **K16-D5 — source et curseur du nouveau serveur** : **SOLDÉE**. `envoi:serveur` inscrit, liste et désactive une source (local, journalisé, un seul actif par espace) ; le curseur par source est tenu par `TirageEvenements` (plus grand numéro rangé, par source et par époque).
- **K16-D6 — test « opposition reçue entre la sauvegarde et la panne »** : absent. Doit prouver que ce cas bloque la reprise (étape 7).
