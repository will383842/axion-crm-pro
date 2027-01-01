# Contrat du réseau d'apporteurs : site ↔ CRM (`partners/v1`)

Exemples **fictifs**. Chaque bloc précédé d'une ligne `exemple:` est rejoué contre le code par
`backend/tests/Feature/Internal/ContratReseauPartnersTest.php` : un exemple faux fait échouer la suite.

**Tout est éteint par défaut** : canal, drapeaux, clés du site, adresses de retour, émission.

## 1. Règles communes aux routes entrantes (site → CRM)

`POST /api/internal/partners/v1/<route>`, corps JSON de 256 Kio au plus.

| En-tête | Valeur |
|---|---|
| `Content-Type` | `application/json`, obligatoire |
| `X-Partners-Timestamp` | secondes Unix, à 300 s près |
| `X-Partners-Kid` | identifiant de la clé du site (`CRM_PARTNERS_SITE_SECRETS`) |
| `Idempotency-Key` | `^[A-Za-z0-9_:-]{8,128}$` |
| `X-Partners-Signature` | `hex(HMAC-SHA256(secret, "<horodatage>.POST <chemin>.<Idempotency-Key>.<corps brut>"))` |

Une clé du site n'ouvre que les routes nommées dans `CRM_PARTNERS_SITE_ROUTES` ; ailleurs elle reçoit le même 401 qu'une clé inconnue.

| Réponse | Sens | Que faire côté site |
|---|---|---|
| 200 `{"ok":true,"resultat":…}` | traité | fini |
| 401 | clé, signature, horloge, route non ouverte, ou copie exacte d'une requête déjà reçue | corriger le réglage ; signer de nouveau avec un horodatage neuf |
| 404 | canal éteint (`CRM_PARTNERS_MODE=off`) | attendre |
| 409 `cle_reutilisee` | même clé, corps différent | défaut côté site |
| 409 `reference_deja_prise` | § 2 seulement : remplacement impossible ; rien n'est écrit ni mémorisé | ne pas insister ; un humain regarde |
| 422 `corps_invalide` | corps refusé, tout champ inconnu compris (sauf § 6 bis : `cle_inconnue`) | défaut côté site |
| 422 `cle_inconnue`, `attestation_absente`, `hors_perimetre` | § 6 bis seulement : champ inconnu ; `attestation_art13` absente ou fausse ; personne transmise avec un média | défaut côté site |
| 422 `apporteur_inconnu`, `apporteur_inactif`, `declaration_inconnue` | rien n'est écrit **ni mémorisé** | réessayer plus tard, même clé et même corps |
| 429 sans `erreur` | plus de 600 requêtes par minute et par IP | attendre une minute |
| 429 `plafond` | § 6 bis seulement : plafond de transmissions d'un même apporteur sur 24 h (`CRM_INGEST_RESEAU_ENRICHISSEMENTS_PLAFOND`, 100 par défaut) ; rien n'est écrit ni mémorisé | réessayer plus tard, même clé : inutile d'insister dans la minute |
| 503 `canal_ferme` | drapeau de la route fermé | attendre, même clé |
| 503 `indisponible` | contrôle des requêtes déjà vues indisponible | réessayer plus tard, même clé, horodatage et signature neufs |
| 500 ou 503 `panne_interne` | §§ 2 et 6 bis seulement : panne de la base (503 : délai dépassé) ; rien n'est écrit ni mémorisé | réessayer plus tard, même clé |
| 503 `espace_absent` | toutes les routes : un espace de travail attendu n'existe pas au CRM ou est à la corbeille (§ 5 ; le § 6 bis exige les deux mêmes) | signaler au responsable du CRM, puis renvoyer, même clé |

### Décisions

- **Idempotence sans limite de durée** : une clé n'expire jamais. Même clé et même corps : la réponse d'origine, avec
  `Idempotent-Replayed: true`. La clé est propre à une route.
- **Limite : 600 requêtes par minute et par IP**, toutes routes du canal réunies.
- **`information_version` : `information-article-14/v5` dès le premier envoi.** Absente, plus ancienne ou d'un autre format, la
  déclaration est reçue, mais la personne n'entre dans aucune campagne.
- **Statut `suspendu` : hors campagnes, déclarations, compléments et contacts transmis (§ 6 bis) refusés** (`apporteur_inactif`). De même
  pour `en_attente` et `termine`. La synchro, les indicateurs et le démenti restent acceptés. Une opposition ou un effacement
  (`site-sync`, `site-sync/gdpr`) n'est **jamais** refusé à cause de l'apporteur.
- **`emis_le`** : date et heure d'émission, ISO 8601 avec fuseau. Pour la synchro et les indicateurs, le plus récent gagne.
  Pour les compléments (§ 5), un envoi plus ancien ne remplace rien.
- **Apporteur `termine` : durée maximale de renvoi.** Un 422 `apporteur_inactif` (§ 4, 5, 6 bis) se réessaie ; si le site sait le contrat
  terminé, il réessaie 30 jours au plus après le premier envoi, puis abandonne et le signale dans sa console. Cela borne seulement le
  renvoi : la réponse du CRM ne change pas.
- `apporteur_ref` et `reference_externe` valent `site:apporteur:<uuid>`, **uuid en minuscules**, toujours écrit de même. Le CRM admet d'autres formes, mais ses événements
  sortants (§ 7) ne savent désigner que celle-là.

## 2. `reseau-apporteur-synchro` — la fiche de l'apporteur

Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO`. `type` : `particulier` ou `societe`. `statut` : `en_attente`, `actif`, `suspendu` ou
`termine`. Les deux dates du contrat (`AAAA-MM-JJ`) sont facultatives. Aucun IBAN, adresse, téléphone ni commission.
L'uuid de `reference_externe` est en minuscules : le CRM garde la référence telle quelle, et une autre casse serait un autre apporteur.

<!-- exemple: demande reseau-apporteur-synchro -->
```json
{
  "reference_externe": "site:apporteur:00000000-0000-4000-8000-000000000001",
  "type": "particulier",
  "statut": "actif",
  "contrat_signe_le": "2026-11-02",
  "contrat_fin_le": null,
  "emis_le": "2026-12-01T09:00:00Z"
}
```

`resultat` : `cree`, `mis_a_jour`, ou `ignore` (message pas plus récent, ou contredit une correction faite au CRM : écart noté).

<!-- exemple: reponse reseau-apporteur-synchro -->
```json
{ "ok": true, "resultat": "cree" }
```

### Par étape (ajout du 28/12/2026, noms de champs en cours d'accord)

Tout est facultatif : le message ci-dessus reste accepté et reçoit la même réponse. **Le CRM d'abord** : un CRM plus ancien refuse ces champs (422).

| Champ | Règle |
|---|---|
| `etape` | une des huit étapes ci-dessous, cohérente avec `statut`, sinon 422 |
| `etape_le` | date de l'étape, `AAAA-MM-JJ`, seulement avec `etape` |
| `remplace_ref` | l'ancienne référence de la même personne : `site:candidat:<identifiant>`, 128 signes au plus (`A-Z a-z 0-9 _ : -`) ; toute autre référence ne se remplace pas : 409 |
| `prenom`, `nom` | 100 signes au plus : lettres, accents, espace, apostrophe, point, tiret ; **clé absente : rien ne change ; `null` : à vider** |
| `empreintes` | 5 au plus par message : sha256 (64 signes hexadécimaux, minuscules) de l'adresse sans espace autour et en minuscules, comme `email_hash` (§ 7) |

| `etape` | `statut` |
|---|---|
| `prospect`, `rendez_vous`, `contrat_envoye`, `contrat_signe` | `en_attente` |
| `actif`, `suspendu`, `termine` | le même mot |
| `sans_suite` | `en_attente` si la personne n'a jamais été sous contrat, sinon `termine` |

- **`type`** peut manquer tant que `statut` vaut `en_attente`. Un type déjà connu n'est jamais effacé.
- **Ordre** : `emis_le` décide. Un message plus ancien ne change ni l'étape ni le nom ; un retour en arrière est permis s'il est plus récent.
- **Toujours envoyer `empreintes` avec `prenom` et `nom`.** Une fiche sans aucune empreinte ne reçoit pas de nom : il est ignoré, le reste du message est pris.
  `null` reste accepté sans empreinte.
- **Nom mal formé** : ignoré, l'autre valeur aussi (un `null` reste pris, et `pris_en_compte` le dit), et un écart est noté sans la valeur. L'étape et le statut avancent quand même.
- **Empreintes** : elles s'ajoutent et ne se retirent jamais, même venues d'un message en retard. Une ancienne adresse reste bloquée.
- **`remplace_ref`** garde la même ligne avec la nouvelle référence. Un prospect porte une référence opaque, `site:candidat:<identifiant>`. Le site peut
  répéter le champ dans les messages suivants : c'est sans effet. Un message en retard sous l'ancienne référence rend `ignore` et ne crée pas de ligne ; s'il
  est plus récent que la fiche, un écart est noté : après un remplacement, seule la nouvelle référence compte.
- **Ancienne référence inconnue du CRM** : rien à fusionner, le message est traité normalement, que la nouvelle ait déjà sa ligne ou non.
- **Remplacements en chaîne** reçus dans le désordre : un écart est noté. Les envoyer dans l'ordre.
- **409 `reference_deja_prise`** : l'ancienne et la nouvelle ont chacune leur ligne, l'ancienne a été remplacée par une autre, ou ce n'est pas un candidat.
  Rien n'est écrit ni mémorisé, rien n'est fusionné, un écart est noté : un humain regarde.
- **Personne effacée** (art. 17) : son nom ne revient pas, même renvoyé. Toute fiche qui partage une de ses adresses perd aussi le sien. L'étape et les
  empreintes continuent d'être prises.
- **Adresse partagée** par des fiches de noms différents, ou dont une est sans nom : un effacement arrête la prospection mais ne vide aucun nom tout seul, et un
  humain regarde. Tant que la demande est ouverte, ces noms ne changent plus ; le site peut les vider avec `null`. Une fois la demande close, un
  nom envoyé pour cette adresse reste refusé : celui qu'un humain a laissé demeure, mais il ne peut plus être corrigé que vers `null`.

<!-- exemple: prospect-etape reseau-apporteur-synchro -->
```json
{
  "reference_externe": "site:candidat:exemple-0001",
  "statut": "en_attente",
  "etape": "rendez_vous",
  "etape_le": "2026-12-18",
  "empreintes": ["0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"],
  "emis_le": "2026-12-15T09:00:00Z"
}
```

Dès qu'un message porte un de ces champs, la réponse dit ce qui a été pris, jamais une valeur : `pris_en_compte` contient `etape`, `etape_le`,
`nom` (prénom ou nom), `empreintes` et `remplace_ref`, ou rien.

<!-- exemple: reponse-etape reseau-apporteur-synchro -->
```json
{ "ok": true, "resultat": "cree", "pris_en_compte": ["etape", "etape_le", "empreintes"] }
```

## 3. `reseau-apporteur-indicateurs` — ventes et cooptations

Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_INDICATEURS`. L'apporteur doit être connu (§ 2). `departement` est facultatif.

**`ventes[]` = totaux par jour**, une ligne par jour au plus, 3 660 lignes au plus :

- `jour` = date du **paiement intégral de la commande** ;
- `nombre` = nombre de **commandes entièrement payées** ce jour-là (pas de factures) ;
- `ca_centimes` = leur total **hors taxes, net des avoirs, plafonné à la base de la commande**, en centimes, entier.

Chaque message porte l'**état complet**, qui **remplace** le précédent : un jour absent n'a plus de vente. `[]` = aucune vente.

<!-- exemple: demande reseau-apporteur-indicateurs -->
```json
{
  "reference_externe": "site:apporteur:00000000-0000-4000-8000-000000000001",
  "departement": "69",
  "cooptations": 2,
  "ventes": [
    { "jour": "2026-11-20", "nombre": 1, "ca_centimes": 150000 },
    { "jour": "2026-12-04", "nombre": 3, "ca_centimes": 420000 }
  ],
  "emis_le": "2026-12-05T02:00:00Z"
}
```

<!-- exemple: reponse reseau-apporteur-indicateurs -->
```json
{ "ok": true, "resultat": "cree" }
```

`resultat` : `cree`, `mis_a_jour` ou `ignore` (pas plus récent).

## 4. `reseau-apporteur-declaration` — une entreprise et son contact

Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION`. Apporteur `actif` seulement.

- `declaration_ref` : 1 à 200 signes, stable ; le démenti (§ 6) la reprend.
- `entreprise` : `siret` ou `siren` obligatoire ; facultatifs : `denomination`, `address`, `postcode`, `city`, `phone`.
- `contact` : facultatif. Champs `prenom`, `nom`, `email`, `telephone`, `fonction`, tous facultatifs ; sans `nom`, une personne inconnue
  n'est pas créée. **L'exemple ne montre ni `nom` ni `prenom`** (dépôt public) : ils s'ajoutent à côté de `email`.

<!-- exemple: demande reseau-apporteur-declaration -->
```json
{
  "apporteur_ref": "site:apporteur:00000000-0000-4000-8000-000000000001",
  "declaration_ref": "00000000-0000-4000-8000-000000000003",
  "emis_le": "2026-12-10T10:00:00Z",
  "information_version": "information-article-14/v5",
  "entreprise": { "siret": "12345678200010", "denomination": "Société Fictive", "city": "Lyon" },
  "contact": { "email": "contact.fictif@example.test", "telephone": "0100000001", "fonction": "Direction" }
}
```

Réponse, `nom` et `prenom` ajoutés :

<!-- exemple: reponse reseau-apporteur-declaration -->
```json
{ "ok": true, "resultat": "entreprise_creee:contact_cree" }
```

`resultat` : `entreprise_creee` ou `entreprise_rapprochee`, puis `:` et l'un de `contact_cree`, `contact_rapproche`, `sans_contact`,
`contact_sans_nom`, `contact_oppose`, `contact_a_la_corbeille` ; ou `fiche_a_la_corbeille` seul. Rien n'est jamais écrasé : une valeur
différente devient une proposition à valider. Organisation opposée (SIREN au registre des oppositions) : l'entreprise est enregistrée sans
son téléphone, et le contact rend `contact_oppose`.

## 5. `reseau-complement-entreprise` — compléter une entreprise

Drapeau `CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE`. Apporteur `actif` seulement, entreprise déjà connue, aucune personne.
`type` : `telephone`, `adresse`, `code_postal`, `ville` ou `page_linkedin` (page d'entreprise), une fois chacun.

<!-- exemple: demande reseau-complement-entreprise -->
```json
{
  "apporteur_ref": "site:apporteur:00000000-0000-4000-8000-000000000001",
  "complement_ref": "complement-fictif-0001",
  "emis_le": "2026-12-11T10:00:00Z",
  "siret": "12345678200010",
  "complements": [
    { "type": "code_postal", "valeur": "69001" },
    { "type": "ville", "valeur": "Villeurbanne" }
  ]
}
```

<!-- exemple: reponse reseau-complement-entreprise -->
```json
{ "ok": true, "resultat": "entreprise_rapprochee:2_rempli_0_proposee" }
```

`resultat` : `entreprise_inconnue`, `fiche_a_la_corbeille`, ou `entreprise_rapprochee:<n>_rempli_<n>_proposee`.
`rempli` compte les champs **écrits** sur la fiche (vides ou remplacés), `proposee` les valeurs qui attendent une validation au CRM.

**Une seule validation** : le site n'émet un complément qu'après sa validation par une personne dans sa console. Le CRM applique
donc aussitôt une valeur différente et garde l'ancienne, lisible dans la proposition acceptée. Restent en attente, sans rien
écraser : champ déclaré, corrigé à la main, saisi dans le dossier client ou venu d'une source officielle (INSEE, FINESS, annuaire
de l'administration) ; adresse, code postal ou ville dont la fiche ne dit pas d'où ils viennent (un officiel a pu les poser sans le
marquer) ; fiche protégée ; numéro opposé, reçu ou en place ; organisation opposée (rien n'y est remplacé). Une valeur déjà
refusée pour ce champ n'est ni reproposée ni appliquée ; une valeur écartée par une demande d'effacement n'est jamais appliquée.
La même valeur déjà en attente pour un apporteur est acceptée à la réception.
Une valeur identique déjà en attente d'une **autre** origine garde sa validation : rien n'est écrit, la réponse est
`entreprise_rapprochee:0_rempli_0_proposee`.

**Ordre** : `emis_le` est retenu champ par champ. Une valeur d'un envoi plus ancien ne remplace rien : si le champ est rempli, elle attend
une validation au CRM (comptée dans `proposee`).

### Champs

`Content-Type: application/json` est obligatoire (§ 1) : sans lui, les textes vides ne sont pas traités comme absents.

Tout champ non listé ici, à la racine ou dans une ligne de `complements`, est refusé (422 `corps_invalide`). Les espaces de début et de
fin d'un texte sont retirés avant contrôle ; un texte vide compte comme absent. Un tableau ou un nombre à la place d'un texte est refusé.

| Champ | Règle |
|---|---|
| `apporteur_ref` | obligatoire, `^[A-Za-z0-9_:-]{8,128}$` |
| `complement_ref` | obligatoire, texte de 1 à 64 signes |
| `emis_le` | obligatoire, `AAAA-MM-JJThh:mm:ss`, fraction facultative (6 chiffres au plus), puis `Z` ou `±hh:mm` ; au plus un jour après l'heure de réception |
| `siret` | 14 chiffres ; `siret` ou `siren` obligatoire |
| `siren` | 9 chiffres ; avec `siret`, ses 9 premiers chiffres |
| `complements` | obligatoire, 1 à 5 lignes `{"type":…,"valeur":…}`, chaque type une fois au plus |
| `complements[].valeur` | obligatoire, texte de 200 signes au plus, puis la règle de son type |

| `type` (liste fermée) | `valeur` |
|---|---|
| `telephone` | 1 à 40 signes : chiffres, espaces, `+ ( ) . -` |
| `adresse` | 1 à 200 signes |
| `code_postal` | 5 chiffres |
| `ville` | 1 à 100 signes |
| `page_linkedin` | `https://linkedin.com/company/<nom>`, sous-domaine de 2 ou 3 lettres admis, `/` final admis ; `linkedin.com/company/` et le sous-domaine en minuscules ; `<nom>` : 1 à 150 signes `A-Z a-z 0-9 _ % . -` |

Avec `siret`, seul l'établissement de ce SIRET est rapproché (jamais de repli sur le SIREN). Avec `siren` seul, le CRM choisit UNE
fiche active de l'entreprise : donner le `siret` dès qu'il est connu.

### Renvoyer sans doubler

`complement_ref` **ne dédoublonne pas** : c'est une référence gardée avec la proposition. Le dédoublonnage, c'est `Idempotency-Key` :
pour un même envoi, la garder stable et renvoyer le **même corps, à l'octet près** (seuls l'horodatage et la signature changent).

`entreprise_inconnue` et `fiche_a_la_corbeille` sont des **200 mémorisés** : la même clé rendra toujours la même réponse, même après
création ou restauration de la fiche. Pour réessayer, prendre une clé neuve.

### Toutes les réponses

| Réponse | Sens | Réessayer ? |
|---|---|---|
| 200 `entreprise_rapprochee:…` | traité (les valeurs identiques, déjà proposées, refusées ou écartées ne sont comptées dans aucun des deux nombres) | non |
| 200 `entreprise_inconnue`, `fiche_a_la_corbeille` | rien n'est écrit sur une fiche ; mémorisé | non avec la même clé ; plus tard avec une clé neuve |
| 401 `non_autorise` | signature, horloge, clé, route non ouverte, corps de plus de 256 Kio, ou copie exacte d'une requête déjà reçue | oui, après correction, signé avec un horodatage neuf |
| 404 | canal éteint | oui, à l'ouverture, même clé |
| 409 `cle_reutilisee` | clé déjà servie pour un autre corps | non avec cette clé : défaut côté site |
| 422 `corps_invalide` | corps refusé | non : corriger le corps |
| 422 `apporteur_inconnu`, `apporteur_inactif` | non mémorisé | oui, même clé, quand l'apporteur est connu et `actif` |
| 429 | plus de 600 requêtes par minute et par IP | oui, après une minute, même clé |
| 429 `plafond` | l'apporteur a atteint son plafond de compléments (100 par 24 heures, réglable) ; non mémorisé, un rejeu ne compte pas | oui, le lendemain, même clé |
| 503 `indisponible` | contrôle des requêtes déjà vues indisponible | oui, plus tard, même clé |
| 503 `canal_ferme` | drapeau de la route fermé | oui, à l'ouverture, même clé |
| 503 `espace_absent` | le CRM ne trouve pas l'espace des apporteurs (`reseau-apporteurs`) ou l'espace des entreprises (`CRM_INGEST_BUSINESS_WORKSPACE`) : réglage du CRM, rien à voir avec l'entreprise ; rien n'est écrit ni mémorisé | oui, même clé, une fois le CRM corrigé |
| autre 5xx, ou pas de réponse | panne | oui, plus tard, même clé et même corps |

Le statut de l'apporteur est contrôlé avant la relecture d'une réponse mémorisée : un renvoi peut donc recevoir 422 `apporteur_inactif`
alors que le premier envoi a été traité.

## 6. `reseau-apporteur-dementi` — présentation démentie

Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_DEMENTI`. L'entreprise ou la personne déclarée dit que la présentation n'a pas eu lieu.
Les quatre champs sont obligatoires, aucun autre n'est admis : ni nom, ni adresse, ni texte libre.

| Champ | Règle |
|---|---|
| `apporteur_ref` | celui de la déclaration |
| `declaration_ref` | celui de la déclaration, à l'identique |
| `dementi_par` | `entreprise` ou `personne` |
| `emis_le` | date et heure du démenti |

<!-- exemple: demande reseau-apporteur-dementi -->
```json
{
  "apporteur_ref": "site:apporteur:00000000-0000-4000-8000-000000000001",
  "declaration_ref": "00000000-0000-4000-8000-000000000003",
  "dementi_par": "personne",
  "emis_le": "2026-12-20T10:00:00Z"
}
```

<!-- exemple: reponse reseau-apporteur-dementi -->
```json
{ "ok": true, "resultat": "presentation_dementie" }
```

- **Effet** : le contact déclaré sort de toute campagne et de la file d'appels ; l'historique montre « Présentation démentie ».
  Rien n'est supprimé, et **aucune opposition n'est écrite** : si la personne s'oppose aussi, le site l'envoie par son canal habituel.
- **Second signalement** de la même déclaration : 200, `resultat` = `deja_dementie`, rien ne change.
- **Inconnu** : 422 `{"erreur":"declaration_inconnue"}`. La déclaration n'est pas arrivée, ou aucun contact n'a été enregistré avec
  elle (`sans_contact`, `contact_sans_nom`, `contact_oppose`…) : il n'y a alors personne à écarter. Non mémorisé.
- Accepté quel que soit le statut de l'apporteur. Il n'existe pas d'annulation.

## 6 bis. `reseau-enrichissement-contact` — un contact transmis par un apporteur

Drapeau `CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED`, faux par défaut : la route répond 503. Un second verrou, écrit dans le code, la garderait fermée si
la copie ou l'effacement des données d'une personne cessaient de chercher dans ces contacts.
Apporteur `actif` seulement, comme aux § 4 et 5.

**Copie et effacement (décision du 24/12/2026).** Quand une personne demande une copie ou l'effacement de ses données, au CRM ou par le site, le CRM la
cherche aussi dans les contacts transmis, corrigés ou non, appliqués ou non, et dans leur journal :

- la copie montre ce qui la concerne (`transmissions_apporteurs`), jamais l'apporteur, une référence, la décision prise, ni les données d'une autre
  personne ou d'un autre espace. Au doute (adresse que plusieurs noms partagent, carnet dont le nom a changé, nom et adresse corrigés ensemble), rien n'est montré : `a_verifier` donne le
  nombre de transmissions qu'un humain doit regarder ;
- l'effacement met à l'écart, comme partout au CRM : rien n'est supprimé, et une transmission n'est **jamais vidée à cause d'un effacement**, ni sur le
  moment ni plus tard (validation, annulation d'un lot, nouvelle réception). Seule une opposition vide. Il n'écarte que la personne : si l'apporteur a
  changé le nom dans le même carnet, l'autre personne reste à la décision humaine. Retransmise dans ce carnet sous une autre adresse, la personne
  effacée est refusée : la ligne vide garde une empreinte à clé de son nom, propre au carnet. Si le nom ne suffit pas à trancher (initiale, autre nom, adresse
  partagée, ou adresse à laquelle le CRM ne connaissait aucun nom), la ligne attend, l'écran la signale (`effacement_dans_le_carnet`) et rien n'est créé
  sans qu'un humain confirme (`confirme_autre_personne`). La confirmation est gardée dans la ligne (`confirmation_humaine` : le compte, la date et l'alerte
  levée, ni nom ni coordonnée), tant qu'une opposition ne la vide pas. L'écran ne montre plus la personne, une transmission encore en file
  passe à `opposee`, et la fiche qu'elle a créée à ce nom va à la corbeille avec la marque de la demande. Un humain traite la demande, comme avant.
- **Opposition (art. 21)** : une fiche que seule une transmission relie à l'adresse donnée (elle a rebondi, ou un humain l'a corrigée) refuse les appels
  elle aussi. Ses autres adresses sont opposées au CRM si personne d'autre ne les porte, dans aucun espace ; sinon elles
  sont comptées à vérifier, sans dire où ; le site n'en est pas informé. Une ligne douteuse à l'une de ces adresses (sans nom, un seul mot, une
  initiale, adresse générique d'une entreprise ou d'un média) suffit : l'adresse est comptée à vérifier, jamais opposée, et cette ligne n'est pas marquée.
- **Une demande d'opposition compte dès son dépôt** : la réception, la validation ou l'annulation qui la voit vide les transmissions de la personne. Juste
  avant, dans la même transaction, elle ferme ce que ces lignes seules reliaient à elle (fiches, autres adresses, numéros) : le traitement, plus tard, ne le
  pourrait plus. Aucune coordonnée n'est gardée pour cela. Au doute, rien n'est marqué ; le nombre va au journal technique. Un numéro que
  porte quelqu'un d'autre (candidat ou média compris), ou un standard, n'est pas refusé : il est compté aussi. Un candidat ou un média n'empêche
  jamais de refuser un numéro lu sur une fiche de la personne (contact, `personnes`, fiche presse, candidature), dans
  n'importe quel espace. Une fiche presse ou une candidature à son adresse est un doute sous un autre nom, sous une
  initiale, ou dès que deux noms y sont connus sans qu'une transmission dise le sien : comptée, rien n'est refusé à cause d'elle. Quand une transmission est vidée ou refusée avant le
  traitement, la demande d'opposition le retient par deux oui ou non (`transmission_videe`, `autre_nom_a_l_adresse`), sans nom ni coordonnée : une fiche presse ou une
  candidature créée après la demande est alors un doute, et toutes le sont si un autre nom était connu à l'adresse ; le numéro que donne une transmission encore en
  file aussi. Dès qu'une transmission a disparu, le numéro qu'apporte la suivante, vidée ou refusée, est compté, jamais refusé, même si c'est la même personne.
  Vidée à une adresse encore ouverte, la ligne garde seulement le numéro interne des fiches presse et candidatures de cette adresse qui portent un autre nom
  (`fiches_d_un_autre_nom`, ni nom ni coordonnée) : si l'adresse est opposée plus tard, ces fiches sont un doute, compté. **Limite connue** : une fiche créée, ou une
  transmission arrivée, après cette disparition n'est pas couverte ; seule connue à l'adresse, elle passe pour celle de la personne.
  Sans demande où le retenir (adresse liée à la personne, demande d'un autre espace, personne mise à l'écart), c'est un doute dès la première.
  Si cette fermeture échoue, tout est annulé (`panne_interne`) : la ligne n'est pas vidée, le même envoi refait le geste. Limite : un carnet déjà fermé ne
  dit plus qui s'est opposé ; une transmission qui y arrive ensuite sous une autre adresse est refusée, mais elle ne ferme rien de plus.
- **Rebond ou syntaxe invalide** : l'adresse est fermée, pas la personne. La transmission est mise en file entière ; à la validation, l'adresse n'est
  écrite sur aucune fiche.
- **Numéro refusé** par un contact de l'entreprise, ou par son homonyme connu d'une fusion de fiches : il n'est ni écrit, ni proposé, ni remis par une
  annulation. La personne transmise n'est pas opposée.

- `subject_ref` : la transmission. `carnet_ref` : l'interlocuteur, le même d'une transmission à l'autre. `sequence` : la plus grande gagne.
- `personne` : facultative. Champs `prenom`, `nom` (obligatoire si `personne` est là), `fonction`, `email`, `telephone` ; l'un des deux derniers est
  obligatoire. **L'exemple n'en montre pas** (dépôt public).
- Tout champ inconnu est refusé (422 `cle_inconnue`). `siren` et `siret` : clé de contrôle vérifiée.

<!-- exemple: demande reseau-enrichissement-contact -->
```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-0000000000f1",
  "event_type": "reseau_enrichissement_contact",
  "occurred_at": "2026-12-20T10:00:00Z",
  "sequence": 1,
  "subject_ref": "site:transmission:00000000-0000-4000-8000-000000000001",
  "carnet_ref": "site:carnet-interlocuteur:00000000-0000-4000-8000-000000000001",
  "apporteur_ref": "site:apporteur:00000000-0000-4000-8000-000000000001",
  "entreprise": { "siren": "123456782", "denomination": "Société Fictive", "ville": "Lyon", "est_media": false },
  "attestation_art13": true,
  "information_art14": { "version": "information-article-14/v5" }
}
```

<!-- exemple: reponse reseau-enrichissement-contact -->
```json
{ "status": "queued" }
```

`status` : `queued`, `noop_idempotent` (déjà reçue) ou `opposee`. ⚠️ `opposee` est pour le site seul : il ne doit jamais le montrer à l'apporteur.

Mise en file « À valider » : aucune fiche n'est créée. Ce que le CRM dit ensuite au site : `reseau-transmissions-sortant-v1.md`.

### Apporteur inconnu ou non actif

| Réponse | Sens | Réessayer ? |
|---|---|---|
| 422 `apporteur_inconnu` | aucune fiche à cette `apporteur_ref` : la synchro (§ 2) n'est pas passée ; le CRM note l'écart | oui, **même clé et même corps**, après la synchro |
| 422 `apporteur_inactif` | l'apporteur est `en_attente`, `suspendu` ou `termine` | oui, **même clé et même corps**, quand il est `actif` |

<!-- exemple: refus apporteur-inconnu -->
```json
{ "erreur": "apporteur_inconnu" }
```

<!-- exemple: refus apporteur-inactif -->
```json
{ "erreur": "apporteur_inactif" }
```

Rien n'entre dans la file, rien n'est mémorisé, et le plafond n'est pas entamé. **Le site ne doit pas classer ces deux 422 comme des
refus définitifs** : la transmission serait perdue. Comme au § 5, le statut est contrôlé avant la relecture d'une réponse mémorisée : un
renvoi peut recevoir 422 `apporteur_inactif` alors que le premier envoi a été traité. Les autres réponses sont au § 1.

**Avant chaque renvoi**, le site vérifie que la personne ne s'est ni opposée ni fait effacer depuis ; sinon il abandonne la transmission et
ne la renvoie jamais.

## 7. Événements sortants (CRM → site)

Émis par `crm:flush-outbound`, si `CRM_OUTBOUND_ENABLED=true` **et** si l'adresse est posée. En-têtes `X-Crm-Timestamp` et
`X-Crm-Signature` = `hex(HMAC-SHA256(SITE_SYNC_HMAC_SECRET, "<horodatage>.<corps brut>"))`.

Réponses attendues : 2xx = reçu ; 422 = refus définitif, abandonné ; 401, 408, 429, 502, 503, 504 ou site injoignable = réessayé sans
limite ; autre = 8 essais. `event_id` identifie l'événement : le site doit ignorer un doublon.

### `consent_optout`, vers `SITE_CRM_WEBHOOK_URL`

Portées `business` et `vivier` : huit champs, inchangés. **Portée `reseau` : les mêmes, plus `subject_ref`** ; `person_key` est `null`.

<!-- exemple: sortant consent_optout -->
```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-0000000000e1",
  "event_type": "consent_optout",
  "person_key": null,
  "email_hash": "<sha256 de l'adresse en minuscules, 64 signes hexadécimaux>",
  "scope": "reseau",
  "origin": "crm",
  "occurred_at": "2026-12-21T10:00:00+01:00",
  "subject_ref": "site:apporteur:00000000-0000-4000-8000-000000000001"
}
```

- Émis quand un apporteur se désinscrit d'une campagne du réseau ou y répond STOP. Émis aussi, **en plus** de `business`, quand il
  s'oppose à tout (art. 21, effacement, registre d'opposition), **même si son adresse était déjà opposée à la prospection**, y compris
  par le site : `business` ne repart alors pas, `reseau` part. Se désinscrire de la prospection reste `business` seul.
- Le CRM ne connaît pas l'adresse des apporteurs (au plus son empreinte, § 2) : il les reconnaît par leurs inscriptions aux campagnes du réseau. Pour une adresse
  jamais inscrite, seule la portée `business` part, et le site rapproche par `email_hash`.
- Une opposition reçue du site ne lui est jamais renvoyée.

### `reseau_apporteur_changed`, vers `SITE_CRM_RESEAU_WEBHOOK_URL`

Changement d'abonnement à la lettre du réseau. **`newsletter_reseau` : nom définitif, booléen, à la racine.** Aucune adresse, aucun hash.

<!-- exemple: sortant reseau_apporteur_changed -->
```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-0000000000e2",
  "event_type": "reseau_apporteur_changed",
  "subject_ref": "site:apporteur:00000000-0000-4000-8000-000000000001",
  "newsletter_reseau": false,
  "origin": "crm",
  "occurred_at": "2026-12-21T10:00:00+01:00"
}
```

Une émission par changement réel, écrite dans la même transaction que lui. Le seul changement que le CRM sache faire aujourd'hui est la
désinscription : `false` accompagne donc chaque `consent_optout` de portée `reseau`. `true` est réservé.

## 8. Lien « Voir dans le CRM Pro » (console du site → écran du CRM)

`https://app.axion-crm-pro.com/reseau/lien/<uuid>`, où `<uuid>` est celui de `site:apporteur:<uuid>`, en minuscules. Rien d'autre dans
l'adresse : ni nom, ni e-mail, ni paramètre. C'est un lien pour une personne : ni signature, ni drapeau, ni appel de serveur à serveur.

- L'écran demande `GET /api/v1/crm/reseau/lien/<uuid>` (session, mêmes droits que la fiche de l'apporteur, 60 demandes par minute) et
  reçoit `{"data":{"id":"<identifiant de la fiche>"}}`, puis ouvre la fiche à la place du lien. Rien n'est écrit.
- Sans session : connexion, second facteur, puis retour au lien.
- Inconnu, mal formé, d'un autre espace ou sans droit : le même 404 `{"erreur":"introuvable"}`. L'écran dit « Cet apporteur n'est pas
  encore dans le CRM ». Le site peut donc montrer le bouton avant que la synchro (§ 2) soit passée.

## 9. Deux autres canaux du réseau, hors `partners/v1`

Ils suivent la signature de `site-sync`, pas celle du § 1.

### `POST /api/internal/ne-pas-demarcher` — entreprises à ne pas démarcher (V2-39)

Code de référence : `NePasDemarcherController` et `NePasDemarcher`. Drapeau `CRM_NE_PAS_DEMARCHER_ENABLED`, éteint par défaut.

- **Signature** : `X-Site-Timestamp` (secondes Unix, à 300 s près par défaut) et `X-Site-Signature` =
  `hex(HMAC-SHA256(SITE_SYNC_HMAC_SECRET, "<horodatage>.<corps brut>"))`. La copie exacte d'une requête déjà reçue est refusée (401),
  même si la première a reçu 503 `canal_ferme` : signer chaque nouvel essai avec un horodatage neuf.
- **Corps** : `{"entreprises":[{"siren":"123456782","fin_le":"2027-06-30"},{"siret":"12345678200010"}]}`, 1 à 1 000 lignes. Par ligne :
  `siren` (9 chiffres), `siret` (14 chiffres, de ce SIREN) ou les deux ; `fin_le` (`AAAA-MM-JJ`) facultative, absente = sans fin. Aucun
  autre champ, jamais de motif. Une seule ligne fausse : tout le message est refusé, rien n'est écrit.
- **Une ligne est un ajout, pas un état complet** : une entreprise absente du message reste comme elle était. La clé est le couple
  (SIREN, SIRET ou aucun) ; sa dernière ligne reçue fait foi. Une ligne qui répète la dernière `fin_le` de sa clé n'est pas réécrite.
- **`fin_le` est incluse** : l'entreprise est encore exclue ce jour-là (jour UTC).
- **Levée** : la même clé avec une `fin_le` passée (hier ou avant). Une ligne avec SIRET exclut tout le SIREN ; lever le SIREN seul ne lève
  donc pas une ligne reçue avec un SIRET, et inversement.
- **Une levée du site ne lève pas un STOP reçu par le CRM.** Le CRM garde l'origine de chaque ligne (`stop` ou `site`) ; la dernière
  ligne fait foi **par origine**, et l'entreprise est exclue si l'une des deux l'exclut. La réponse 200 est la même, et ne le dit pas.
  Les lignes d'avant cette règle comptent comme des STOP : le site ne peut plus les lever. L'origine n'est pas un champ du message
  (422 si elle est envoyée).

| Réponse | Sens |
|---|---|
| 200 `{"recues":2,"ajoutees":1}` | lignes du message, lignes réellement écrites |
| 401 `stale_signature`, `bad_signature` | horodatage absent, hors délai ou requête déjà reçue ; signature fausse |
| 422 `invalid_payload`, `invalid_entry` | corps refusé ; ligne refusée (son rang, à partir de 0, est dans `message`) |
| 429 | plus de 600 requêtes par minute et par IP, compteur commun à **toutes** les routes `throttle:internal` : `site-sync`, `site-sync/gdpr`, `ne-pas-demarcher`, `email/zeptomail`, `collecte/v1/tirer` et `collecte/v1/resultat` |
| 503 `canal_ferme`, `workspace_introuvable`, `replay_guard_unavailable` | rien n'est écrit : réessayer plus tard, signé de nouveau |
| autre 5xx, ou pas de réponse | une partie a pu être écrite : renvoyer le même corps, signé de nouveau ; les lignes déjà écrites ne sont pas doublées |

### `reseau_attribution_historique` — historique des présentations

Événement de `POST /api/internal/site-sync`, `schema_version` 4. Contrat complet : `synchro-site-crm.md`, « Version 4 ».
