# Personnes transmises par un apporteur : ce que le CRM dit au site

Exemples **fictifs**. Chaque bloc précédé d'une ligne `exemple:` est comparé au code par
`backend/tests/Feature/Crm/TransmissionsSortantesTest.php`.

**Éteint.** Rien n'est cherché, écrit ni émis tant que `CRM_OUTBOUND_TRANSMISSIONS_ENABLED` est faux (défaut). Il faut aussi
`CRM_OUTBOUND_ENABLED=true` et les adresses de retour. **Le site n'accepte pas encore ces événements** : voir « Ouvrir, dans cet ordre » (§ 4).

Signature, en-têtes et réponses attendues : ceux du § 7 de `reseau-partners-v1.md`. `event_id` identifie l'événement, le site ignore un doublon.

## 1. Opposition ou effacement, vers `SITE_CRM_WEBHOOK_URL`

Une personne transmise s'oppose, ou est effacée, dans le CRM : le site reçoit **un événement par transmission** de cette personne, une seule
fois, que la transmission soit à valider, validée, refusée, remplacée ou annulée.

| `event_type` | Geste au CRM |
|---|---|
| `erasure` | effacement (art. 17), effacement demandé à la console presse |
| `consent_optout` | art. 21, registre d'opposition et son import, lien ou réponse STOP, retour de campagne, opposition presse, refus d'appel, refus posé sur un prospect, numéro inscrit seul au registre |

<!-- exemple: consent_optout -->
```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-0000000000e1",
  "event_type": "consent_optout",
  "person_key": null,
  "email_hash": "<sha256 de l'adresse en minuscules, 64 signes hexadécimaux, ou null>",
  "scope": "business",
  "origin": "crm",
  "occurred_at": "2026-12-21T10:00:00+00:00",
  "subject_ref": "site:transmission:00000000-0000-4000-8000-000000000001"
}
```

<!-- exemple: erasure -->
```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-0000000000e2",
  "event_type": "erasure",
  "person_key": null,
  "email_hash": "<sha256 de l'adresse en minuscules, 64 signes hexadécimaux, ou null>",
  "scope": "business",
  "origin": "crm",
  "occurred_at": "2026-12-21T10:00:00+00:00",
  "subject_ref": "site:transmission:00000000-0000-4000-8000-000000000001"
}
```

- **`subject_ref` suffit** au site pour retrouver la transmission. `email_hash` est l'empreinte de l'adresse **transmise** ; il est nul quand la
  transmission n'en portait pas, même si un humain ou la fiche l'ont complétée depuis, ou quand sa ligne a été vidée.
- Aucune empreinte de numéro n'est émise : la clé n'est pas partagée avec le site, il ne pourrait pas la comparer.
- `occurred_at` : moment du geste.
- Ces lignes s'ajoutent à l'opposition `business` ordinaire, qui n'a pas de `subject_ref` et ne change pas.
- Une opposition venue du site ne lui est jamais renvoyée. Un geste **nouveau** fait au CRM part, même si le site avait déjà opposé l'adresse.
- `erasure` après `consent_optout` part, même si la ligne a été vidée entre les deux ; l'inverse ne part pas.
- Un refus d'appel, un refus posé sur un prospect ou un numéro inscrit seul ne vaut que dans l'espace du CRM où il est fait. Les autres gestes valent
  partout.

### De qui parle-t-on

Même personne : même fiche, même carnet, ou **même nom** à la même adresse ou au même numéro. Une adresse, un numéro ou une clé de fiche partagés ne
relient jamais deux noms. Un **identifiant de fiche** non plus : une ligne de lettre ou de presse reliée à une fiche, ou une décision prise sur une fiche, ne
vaut que si les noms ne se contredisent pas. Corrigée par un humain à la validation, une transmission répond sous
ses **deux** versions, reçue et corrigée ; `email_hash` reste celle de l'adresse reçue, et la correction n'est jamais émise. À une initiale près (« J. Dupuis »), le nom compte s'il n'y a qu'une personne pour y répondre.

| Le geste donne | Le site reçoit |
|---|---|
| une adresse qu'une seule personne porte | un avis pour chacune de ses transmissions |
| une adresse que **plusieurs personnes** partagent, sans nom | `consent_optout` pour les seules transmissions qui portent exactement cette adresse. **Jamais `erasure`** : le journal porte `crm.outbound.transmission_effacement_a_traiter`, et un humain refait la demande avec l'adresse propre de la personne |
| une adresse partagée **et un nom** (presse, prospect) | un avis pour cette personne seule |
| un refus d'appel sur une clé de fiche que deux noms portent | `consent_optout` pour chacun : le CRM a fermé les appels des deux fiches |
| un numéro seul | `consent_optout` si une seule personne le porte dans l'espace, file des transmissions comprise. Si une transmission le donne à un **autre nom**, il y a doute : le numéro est fermé au CRM, aucun avis ne part, ni pour l'un ni pour l'autre, sur le moment comme au rattrapage. Rien non plus si c'est celui d'une entreprise |
| un refus sur un prospect que quelqu'un a fusionné avec un autre nom | `consent_optout` pour chacun : le CRM a fermé les deux. Un effacement ne passe jamais de l'un à l'autre |

Limites, toujours du côté de ne pas effacer quelqu'un d'autre :

- Un nom contenu dans un autre (« Dupuis », « Jeanne Dupuis ») à la même adresse est un doute : traité comme deux personnes.
- Deux homonymes au même numéro, ou à la même adresse, ne se distinguent pas : ils comptent pour une personne.
- Un carnet vaut un interlocuteur, même si l'apporteur y a changé le nom.
- Un numéro partagé avec une personne dont la ligne est déjà vidée paraît n'appartenir qu'à l'autre : l'opposition part, jamais un effacement.
- Une transmission annulée ne suit la fiche où elle avait été rattachée que si le nom est le même.
- Une transmission annulée **puis vidée** n'a plus de nom : un geste fait par la personne de cette fiche lui vaut `consent_optout`, jamais `erasure`. Sa
  propre personne s'est déjà opposée, l'avis est donc juste dans les deux cas.
- L'art. 17 de la personne d'une fiche efface aussi, **au site**, une transmission validée dessus sous un autre nom : un humain l'a rattachée à cette
  fiche. Si c'était par erreur, il faut annuler le lot **avant** l'effacement ; une fois annulée, elle ne reçoit plus rien de cette fiche. **Dans le
  CRM**, cette transmission n'est ni montrée ni mise à l'écart pour la personne de la fiche : elle porte le nom d'une autre (`a_verifier`).
- Une transmission **validée** sur la fiche d'un autre nom suit cette fiche, mais ne relie pas les deux personnes : le geste de l'une ne dit rien des
  autres transmissions de l'autre. Si c'était la même personne sous deux noms (mariage), ces autres transmissions ne sont pas prévenues : une
  opposition à refaire sous l'autre nom ou l'autre adresse.
- Une transmission corrigée sous un **autre nom** est aux deux : le geste de l'une ou de l'autre lui vaut l'avis. Les autres transmissions restent
  chacune à son nom, et le carnet à la personne reçue. Si l'humain n'avait corrigé qu'une faute, une transmission sous l'ancienne orthographe
  et une **autre adresse** n'est pas prévenue : opposition à refaire avec cette adresse. **Sans adresse**, dans le même carnet, aucun geste ne pourrait
  la viser : elle reçoit `consent_optout`, jamais `erasure`. Si le carnet a porté plusieurs orthographes, chacune compte.
- Rattrapage d'un refus d'appel marqué sur une fiche où une transmission d'un autre nom a été annulée ou vidée : la marque peut venir du refus de cette
  autre personne. Elle n'est reprise que si le numéro de la fiche a été refusé lui-même.
- Refus d'appel marqué sur une fiche **sans numéro lisible**, quand une autre personne est en jeu (clé partagée, ligne de lettre ou de presse d'un autre
  nom, transmission annulée) : rien ne dit qui a refusé, il n'est pas rattrapé. La commande le compte « origine douteuse ». Sur le moment, l'avis part.
- De même, une ligne de lettre ou de presse reliée à la fiche d'un autre nom : le CRM oppose aussi l'adresse de cette fiche quand le geste vient de la
  console presse, et le site l'apprend par l'opposition ordinaire ; les transmissions de l'autre nom, elles, ne reçoivent rien.
- Un numéro seul que le registre d'opposition lie déjà à une adresse inconnue : cette adresse est peut-être celle d'un collègue. Rien ne part au site ;
  l'opposition reste acquise au CRM, et s'envoie en refaisant le geste avec l'adresse de la personne.
- Rattrapage d'un refus d'appel quand deux personnes partagent à la fois l'adresse et le numéro : le CRM a fermé les appels de leurs fiches à toutes les
  deux et rien ne dit plus laquelle a refusé. Rien ne part, la commande les compte « origine douteuse ». Sur le moment, l'avis part pour la bonne personne.
- **Le registre ne garde que la première opposition d'un numéro.** Si un numéro a d'abord été opposé seul, puis que la personne refuse les appels sur sa
  fiche pendant que l'émission est fermée, ce second refus n'y est pas daté : le rattrapage peut manquer son avis, et compte la fiche « origine
  douteuse ». L'opposition, elle, est acquise au CRM. **Marche à suivre**, émission ouverte : refaire le geste sur la fiche de la personne (« ne pas
  appeler »), ou inscrire son adresse au registre ; l'avis part alors aussitôt.
- **Numéro corrigé à la main avant le rattrapage.** Un numéro est refusé pendant que l'émission est fermée, puis un humain corrige celui de la fiche : la
  fiche ne porte plus le numéro refusé. Le rattrapage retrouve encore la personne si sa transmission porte l'ancien numéro ou si sa fiche garde la marque
  « ne pas appeler » et que rien ne la conteste ; sinon il ne la relie plus, et aucun avis ne part. Même marche à suivre. Mieux : jouer le rattrapage
  avant de corriger des numéros.
- Rattrapage d'une opposition de presse quand plusieurs journalistes partagent l'adresse et que rien ne dit lequel : comme une adresse sans nom.
- Le lien STOP ne connaît que l'empreinte : une fiche à la corbeille, jamais transmise, n'y aide pas à retrouver une transmission au numéro seul.

## 2. Retour neutre `reseau_enrichissement_pris_en_compte`, vers `SITE_CRM_RESEAU_WEBHOOK_URL`

La transmission est arrivée. **Ces six champs et rien d'autre.** Il ne dit jamais acceptée, refusée, opposée ou déjà connue.

<!-- exemple: reseau_enrichissement_pris_en_compte -->
```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-0000000000e3",
  "event_type": "reseau_enrichissement_pris_en_compte",
  "subject_ref": "site:transmission:00000000-0000-4000-8000-000000000001",
  "origin": "crm",
  "occurred_at": "2026-12-22T05:00:00+00:00"
}
```

Le délai ne dit rien non plus : toutes les transmissions reçues un même jour (heure de Paris) partent ensemble, le lendemain à partir de 6 h,
**décidées ou non**. Une fois par transmission. Le site ne doit pas en déduire qu'une décision est prise.

### Migration

`2026_12_22_000871_reseau_transmissions.php` ajoute ce type à la contrainte `crm_outbound_events_event_type_check`. Aucune ligne
n'est touchée, la table n'est ni réécrite ni bloquée longtemps, et elle n'est jamais sans contrainte. Le retour arrière repose l'ancienne liste, et
**refuse** dès qu'une ligne du nouveau type existe : on n'efface rien pour revenir en arrière.

Le même fichier pose aussi ce que la réception demande (deux fonctions de recherche et deux index), sans bloquer les écritures sur `companies`.

Tant qu'elle n'est pas jouée, le code ne met rien en file et le journal porte, une fois, `crm.outbound.accuse_transmission_impossible`. Aucune autre
contrainte ne bloque : `consent_optout`, `erasure` et la portée `business` étaient déjà admis.

## 3. Délais

| Quand | Quoi |
|---|---|
| 24 h après la mise en file, sans réponse 2xx | une alerte (cloche et courriel si `ALERTES_CONSOLE_EMAIL_ACTIVES`, journal toujours), une fois par message |
| 72 h après le geste | une ligne de journal `crm.outbound.transmission_suivi_72h` par message : `acquitte`, `en_attente` ou `abandonne`, et le nombre d'heures |

Aucune donnée personnelle dans les deux. Ce qui n'a pas pu être mis en file se reprend avec `crm:outbound-rattraper --depuis=… --appliquer`.

L'alerte est marquée faite quand elle est partie : absorbée par le regroupement ou en panne, elle est rejouée au passage suivant. Son titre distingue
les oppositions des retours neutres.

## 4. Ouvrir, dans cet ordre

**Le site d'abord, le CRM ensuite.** Un 422 est définitif : un site qui ne connaît pas encore ces événements les refuserait, et le CRM ne les
renverrait plus.

**Au CRM, l'émission (ce document) s'ouvre avant la réception des transmissions, ou en même temps, jamais après.** Une transmission reçue pendant que
l'émission est fermée peut être opposée puis vidée sans que le site l'apprenne : le rattrapage ne saurait plus de qui il s'agit.

1. Le site, avant toute ouverture :
   - à la réception d'`erasure`, il **efface vraiment** la transmission désignée par `subject_ref` ;
   - il accepte `email_hash` nul ;
   - il montre à l'apporteur **le même texte et le même délai dans tous les cas**, et jamais la réponse `opposee` que le CRM lui rend à la réception :
     elle reste entre serveurs ;
   - dès cette réponse `opposee`, il réduit ce qu'il garde de la personne au strict nécessaire.
2. La migration du § 2, pour le retour neutre (jouée au déploiement).
3. `CRM_OUTBOUND_TRANSMISSIONS_ENABLED=true` au CRM. **Tout l'historique devient dû d'un coup** : un retour neutre par transmission déjà reçue. Le
   nombre de messages par passage (toutes les 5 minutes) est plafonné par `CRM_OUTBOUND_BATCH` (100 par défaut) : le baisser avant d'ouvrir si le site ne
   tient pas ce rythme. Les oppositions passent toujours devant les retours neutres.
4. Les oppositions faites pendant que c'était fermé : `crm:outbound-rattraper --depuis=…`, d'abord sans `--appliquer` pour compter, puis avec
   `--appliquer --limit=…` (500 par défaut), par lots.

## 5. Ce que le CRM garde après un effacement

La ligne de `crm_outbound_events` reste, comme preuve de l'avis et pour retrouver la transmission si la personne revient. Elle garde dans `payload`,
sans jamais les émettre et sans rien en clair :

- `personne_email_hash`, `personne_empreintes` : sha256 de l'adresse transmise et des adresses connues de la personne. **Sans clé** : qui connaît déjà une
  adresse peut vérifier qu'elle y est ;
- `personne_au_numero`, `personne_a_l_adresse` : son nom lié à son numéro, ou à son adresse. Empreintes à clé, illisibles sans elle. Si la clé
  de l'application change, deux lignes vidées d'une même adresse ne se distinguent plus : c'est alors un doute, donc jamais un effacement.

Une transmission d'un autre nom, reçue ou corrigée, garde toujours SES traces : jamais celles de la personne dont le geste l'a touchée. Quand elle porte
deux noms, `personne_deux_noms` le dit : elle répond aux deux, sans servir à passer de l'un à l'autre. Une transmission refusée à l'arrivée parce que la
personne est effacée ne garde qu'une empreinte à clé de son nom (`nom_efface`), propre au carnet. Aucune purge n'est prévue : la durée de
conservation reste à fixer par le responsable du projet. L'export de la personne montre ces avis.
