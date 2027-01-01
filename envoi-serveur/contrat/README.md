# Contrat CRM ↔ serveur d'envoi (vecteurs HMAC communs)

`vecteurs-hmac.json` est partagé par le CRM (PHP) et le serveur d'envoi : chaque côté doit retrouver
exactement les signatures du fichier (secret de vecteur publiable, sans valeur).

## Charge signée (HMAC-SHA256, hexadécimal)

- Requête : `MÉTHODE \n chemin \n horodatage \n nonce \n workspace_id \n corps`
  (GET : `corps` = chaîne de requête exacte). En-tête : `k=<id de clé>,sha256=<hex>`.
- Réponse : `REPONSE \n nonce \n workspace_id \n statut \n corps` (liée au nonce de la requête).

## Changement de contrat (v2) — `workspace_id` dans la charge signée de la requête

Avant : `MÉTHODE \n chemin \n horodatage \n nonce \n corps`. Maintenant, `workspace_id` s'insère entre
`nonce` et `corps`. Raison (audit sécurité, PR #446) : l'en-tête `X-Envoi-Workspace` n'était pas couvert par la
signature ; un intermédiaire pouvait le changer sans invalider la requête. Le serveur DOIT recalculer la
signature avec le `workspace_id` de l'en-tête (UUID canonique ; absent ou invalide = 401). Le nonce anti-rejeu
est consommé par couple (source, workspace_id, nonce).

Les signatures du fichier ont été recalculées INDÉPENDAMMENT en Python (`hmac` + `hashlib`, sans le code PHP),
puis comparées par le test Pest `vecteurs HMAC communs`.

## `GET /v1/sante` — mesures de santé du serveur (K15)

Lu par le CRM toutes les 5 minutes (`envoi:supervision-sante`). Même signature HMAC que le reste du contrat (GET : la « chaîne
de requête » signée est vide), réponse signée liée au nonce, `workspace_id` dans le corps. Aucune écriture, aucun effet de bord.

```json
{
  "workspace_id": "<uuid>",
  "mesures": {
    "file_age_s": 12,
    "disque_libre_pct": 63.5,
    "memoire_libre_pct": 41.0,
    "certificat_jours": 58,
    "tunnel_ok": true,
    "ntp_synchro": true,
    "horloge_unix": 1780000000
  }
}
```

| Champ | Type et unité | Plage acceptée par le CRM | Qui le calcule |
| --- | --- | --- | --- |
| `file_age_s` | entier, secondes | 0 à 31 536 000 | la passerelle : `maintenant − date du plus ancien message en file` (0 si la file est vide) |
| `disque_libre_pct` | nombre, % | 0 à 100 | la passerelle : octets libres du volume du dossier de la base / octets totaux × 100 |
| `memoire_libre_pct` | nombre, % | 0 à 100 | la passerelle : `MemAvailable` / `MemTotal` de `/proc/meminfo`, × 100. **Si `MemTotal` est nul ou illisible : la division est interdite, la clé est alors OMISE (ou `null`), jamais 0, NaN ni INF.** |
| `certificat_jours` | entier, jours entiers restants avant l'échéance du plus proche certificat (TLS du serveur ou client) | −36 500 à 36 500 (négatif = expiré) | la passerelle |
| `tunnel_ok` | booléen | — | la passerelle : le lien d'administration répond |
| `ntp_synchro` | booléen | — | la passerelle : l'horloge est synchronisée (NTP) |
| `horloge_unix` | entier, secondes UTC, lu au moment de la réponse | 0 à 4 102 444 800 | la passerelle |

Règles de lecture côté CRM :

- Types **stricts** : une chaîne (`"12"`), un nombre à décimales pour un champ entier (`900.9`) ou un flottant hors plage (`1e30`) n'est
  pas une mesure ; elle est traitée comme **absente** (constat « mesure_absente_… », attention).
- Une réponse signée **sans aucune mesure lisible** (clé `mesures` absente, vide, ou entièrement invalide) est une **sonde en échec** :
  elle compte comme silence pour l'homme mort (pas de « vert » par défaut).
- Écart d'horloge : le CRM compare `horloge_unix` à sa propre heure prise juste avant la sonde ; > 60 s attention, > 300 s critique.
  Or la passerelle refuse déjà toute requête dont l'horodatage s'écarte de plus de 300 s : au-delà, la sonde n'obtient pas de mesure.
  La passerelle DOIT alors répondre `401` **signé** (la signature est vérifiée avant le contrôle d'horloge) avec le corps
  `{"erreur":"horloge_hors_fenetre","workspace_id":"<uuid de l'en-tête>"}` (comme toute réponse signée, `workspace_id` est EXIGÉ : le CRM refuse une réponse
  sans lui, ce 401 compris, et la traite alors comme un refus ordinaire) ; le CRM classe ce refus « horloge » critique (pas « serveur muet »). Un `401` non signé reste un refus ordinaire.

`noms_annonces` (facultatif, à côté de `mesures`) : `{"192.0.2.1": "mx1.example.test"}`, le nom que le serveur annonce (EHLO) depuis chaque IP d'envoi. Lu par
`envoi:controle-dns`, comparé au DNS inverse. Absent si la liste des sources est refusée : le CRM ne déclare alors prêt aucun domaine qui part par ce serveur.

Livré (C2-1) : la passerelle répond à `GET /v1/sante` et rend le `401` signé `horloge_hors_fenetre`. `file_age_s` et `tunnel_ok` sont omis tant que l'API d'administration KumoMTA n'est pas liée (le CRM les classe « mesure absente », jamais vert).

## `POST /v1/injections` — injection d'un message (C2-2, faux serveur seulement)

Charge signée comme toute requête (corps exact). L'espace vient de la **signature** : un `workspace_id` dans le corps est refusé (`400 corps`).
Corps JSON, exactement ces quatre clés, plus `source` facultative (adresses d'exemple : `*.example.test`) :

```json
{ "id_injection": "<uuid>", "mail_from": "rb-<42 hex>@bounce.exemple.example.test", "rcpt_to": "contact@client.example.test", "message": "<RFC 5322 en base64>" }
```

| Contrôle | Refus |
| --- | --- |
| JSON, clés, types | `400 corps` |
| `id_injection` UUID minuscule | `400 id_injection` |
| `mail_from` VERP `rb-<42 hex>@bounce.<domaine>` | `400 mail_from` |
| `rcpt_to` : UNE adresse ASCII nue (ni virgule, ni nom, ni CR/LF) | `400 rcpt_to` |
| `message` base64 strict ; décodé ≤ 1 048 576 octets | `400 message` / `400 message_trop_gros` |
| fins de ligne CRLF seulement (LF nu ou CR nu refusé : anti « SMTP smuggling ») | `400 fin_de_ligne` |
| aucun `X-Envoi-*`, aucun `DKIM-Signature` ; `List-Unsubscribe` ET `List-Unsubscribe-Post: List-Unsubscribe=One-Click` | `422 conformite` |
| domaine de `From:` = parent de `bounce.<domaine>` du `mail_from` | `422 alignement` |
| `source` (chaîne) : nom d'une source du serveur d'envoi, ou son IP | `400 corps` / `422 source_inconnue` |
| sans `source` : le serveur d'envoi n'a qu'une source | `503 source_requise` |

`source` : le CRM y met l'IP liée au domaine de l'expéditeur (inventaire, `envoi:domaine-ip`) dès que l'espace a connu plusieurs IP
(retirées comprises). Un domaine sans IP active n'est alors pas envoyé du tout. Avec une seule IP, la clé est absente et rien ne change.
Aucun message ne part par une autre IP que celle demandée : le moteur la vérifie aussi, et refuse (`503 indisponible`, rejouable) si sa
propre liste diffère. `422 source_inconnue` et `503 source_requise` rendent la réservation :
le même `id_injection` repart, même avec un autre corps. Déploiement : la passerelle AVANT le CRM (une ancienne passerelle refuse une IP
par `422 source_inconnue` ; rien ne part, rien n'est perdu).

Plafond avant authentification : 1 500 000 octets pour ce seul chemin (2 × 65 536 ailleurs) ; au-delà, `401` non signé.

Idempotence : la passerelle réserve `(espace, id_injection)` AVANT d'appeler le moteur. Même id et même corps exact (empreinte
SHA-256) ⇒ réponse rejouée, un seul appel ; même id et autre corps ⇒ `409 id_injection_deja_utilise` ; un espace n'en voit jamais un
autre. Succès : `202 {"id_injection", "etat": "en_file"}`. Moteur injoignable avant acceptation : `503 indisponible`, réservation rendue
(rejouable). La table ne garde ni adresse ni message, et n'est jamais vidée. Le message n'est jamais journalisé ni rendu.
`POST /v1/commandes/injecter` reste `404`.

Traduction des réponses du moteur (C2-3, ADR K0 D7) :

| Moteur | Réponse | État gardé |
| --- | --- | --- |
| refus SMTP 4xx | `429` + `Retry-After: 900` + `{"code_smtp": 451}` | aucun (réservation rendue : rejouable) |
| refus SMTP 5xx | `422 {"erreur":"refus_definitif","code_smtp":550}` | `refuse` (rejoué, jamais ré-exécuté) |
| injoignable avant acceptation | `503 indisponible` | aucun (rejouable) |
| plus de 20 s (`Kumo::DELAI_MAX_SECONDES`) après l'envoi | `504 issue_incertaine` | `incertain` (rejoué, JAMAIS renvoyé) |

`code_smtp` est le code rendu par le moteur (451 et 550 ne sont que des exemples).

## `GET /v1/injections/{id}` — état d'une injection (C2-3)

Chaîne de requête vide (sinon `400 requete`) ; autre méthode : `405`. Réponse `200 {"id_injection", "etat"}` avec `etat` dans
`en_file | refuse | incertain | retire | inconnu`. Une ligne absente, une simple réservation ou l'identifiant d'un autre espace donnent
`inconnu` (jamais `404` : l'existence dans un autre espace n'est pas révélée). Lecture seule : aucune écriture, aucun appel au moteur.

## `POST /v1/commandes/retrait` — contrat v3 (C3-1, faux serveur seulement)

Corps : `{"commande_id": "<uuid>", "commande": "retrait", "cibles": ["<id_injection>", …]}` : 1 à 100 identifiants d'injection
distincts (UUID canoniques en minuscules). Sans `cibles` : `400 cibles_exigees` (un retrait sans cible n'a aucun sens sûr, ce n'est
plus accepté) ; `cibles` invalide (vide, plus de 100, doublon, non UUID, pas une liste) : `400 cibles`. `pause` et `reprise` n'acceptent
toujours pas `cibles` (`400 corps`). L'espace vient de la signature, jamais du corps.

- Empreinte de la commande : `sha256("retrait\n<commande_id>\n<cibles triées, jointes par ,>")`. Même `commande_id` avec d'autres
  cibles : `409 commande_id_deja_utilise` ; mêmes cibles dans un autre ordre : même corps, réponse rejouée.
- Liste de retrait : chaque cible est inscrite (ajout seul, jamais effacée) AVANT l'appel du moteur, puis le moteur reçoit
  `retrait` avec `cibles`. Un moteur en panne rend `502 {"statut":"echec"}` (rejouable avec le même `commande_id`), mais les cibles
  sont déjà inscrites : l'échec est fermé. Succès : `200`, `resultat.retirees` = nombre de cibles de la commande.
- Une injection (`POST /v1/injections`) dont l'identifiant est dans la liste de l'espace depuis moins de 30 jours reçoit
  `409 {"erreur":"retire"}` AVANT toute réservation et tout appel du moteur, y compris pour le rejeu d'une injection déjà acceptée ;
  `GET /v1/injections/{id}` rend `retire`. Un espace n'affecte jamais l'autre.
- Le retrait RÉEL dans la file du moteur (API d'administration KumoMTA) reste à faire : lot C4.

## `POST /v1/commandes/dkim_generer` — création d'une clé DKIM sur le serveur (EM-14)

Corps, exactement ces cinq clés (vecteur `commande_dkim_generer`) :

```json
{"commande_id": "<uuid>", "commande": "dkim_generer", "domaine": "envoi.example.test", "selecteur": "axion", "role": "principal"}
```

`role` : `principal` ou `secours` (deux clés par domaine). La clé privée RSA 2048 est créée SUR le serveur, fichier `0600`, et n'apparaît dans
aucune réponse, aucune base, aucun journal. Succès : `200`, `{"workspace_id", "commande_id", "statut": "ok", "resultat": {"selecteur", "publique"}}`,
`publique` = clé publique (DER en base64), à publier dans `v=DKIM1; k=rsa; p=<publique>`. Aucune commande ne relit, ne remplace ni n'efface une clé.

| Refus | Cause |
| --- | --- |
| `400 corps` | clés, types, `commande_id`, forme du domaine (minuscules, 253 caractères avec le sélecteur) ou du sélecteur (`a-z`, `0-9`, `-`, 32 au plus) |
| `409 cle_deja_presente` | ce sélecteur a déjà une clé pour ce domaine, y compris si deux demandes arrivent au même instant (une seule gagne) |
| `409 role_deja_pris` | cette place a déjà un autre sélecteur |
| `409 commande_id_deja_utilise` | même `commande_id`, autre corps |
| `422 domaine_non_autorise` | domaine absent de la liste du serveur POUR CET ESPACE (alerte de dérive) |
| `503 dkim_non_disponible` | liste absente, invalide ou modifiable par la passerelle : fonction éteinte |
| `503 dkim_occupe`, `503 commande_en_cours` | à refaire avec le même `commande_id` |

Réponse perdue : refaire la demande avec le MÊME `commande_id` rend la même clé publique. Une passerelle ancienne répond `404 introuvable`.

Déploiement : mettre à jour la passerelle AVANT le CRM. Un CRM ancien (retrait sans `cibles`) reçoit `400 cibles_exigees`.
