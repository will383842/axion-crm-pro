# Contrat de synchro site → CRM Pro

Version du contrat : **2** (amendement PV-6, « Contenus et accords »).
La version 1 reste acceptée telle quelle. Le code de référence est
`backend/app/Crm/Ingest/SiteSyncEvent.php` (schéma strict) ; ce fichier en est la description lisible.

## Principes (inchangés)

- Le plus récent gagne (à la seconde près).
- Aucune suppression ne se propage : un champ absent n'efface rien, une liste plus courte ne retire rien.
- L'opposition gagne partout : la fiche est mise à l'écart de tout envoi, les données sont gardées.
- Un doublon possible va à la liste d'arbitrage existante.
- Le CRM décide de l'espace de destination ; le site ne l'envoie jamais.
- **Jamais** le pseudo de réseau ni le texte des messages : ces clés n'existent pas dans le contrat, donc toute
  tentative de les envoyer est rejetée (`unknown_field`).

## Ce qui change en version 2

Quatre champs facultatifs au premier niveau de la charge (clé de la fiche : l'adresse normalisée, `emailKey`,
portée par `person.person_key` et `person.email`) :

| Champ | Forme | Règles |
|---|---|---|
| `origine_contenu` | objet `{ mot, reseau, guide, date }` | `mot`, `reseau`, `guide` : minuscules, chiffres, `.` `_` `-`, 64 signes au plus ; `date` : ISO 8601 |
| `guides_recus` | liste (50 au plus) d'objets `{ guide, date }` | `guide` comme ci-dessus ; fusion par union, jamais de retrait |
| `consentements` | liste (50 au plus) d'objets `{ nature, date, source, version }` | `nature` ∈ `information`, `optin`, `retrait` ; `source` et `version` : 64 signes au plus, sans espace ni saut de ligne ; fusion par union |
| `opposition` | objet `{ actif, date }` | `actif` booléen ; `date` ISO 8601 facultative. `actif: true` met la fiche à l'écart ; `actif: false` n'annule jamais une opposition déjà reçue |

Tous les champs sont facultatifs et toutes les clés internes sont fermées.

## Tolérance dans les deux sens

- **Ancien site → nouveau CRM** : une charge en version 1, sans ces champs, passe sans changement.
- **Nouveau site → ancien CRM** : l'ancien CRM refuse la version 2 (`unsupported_schema_version`, 422) ;
  la ligne reste côté site. Le site n'émet donc ces champs en version 2 que quand le CRM l'a déployé.
  Un ancien CRM REFUSE ces clés (`unknown_field`, HTTP 422), même dans une charge en version 1 :
  la ligne attend côté site. Le site n'envoie donc les 4 champs qu'une fois ce CRM déployé.
  Le nouveau CRM, lui, les accepte dans une charge en version 1 comme en version 2.
- Les champs ne sont lus que par la branche « personnes » (lettre et guide), derrière
  `CRM_INGEST_PERSONNES_ENABLED`. Pour les autres types d'événements ou drapeau fermé, ils sont validés puis ignorés.

## Exemples

Sans les nouveaux champs (version 1, valide) :

```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-000000000001",
  "event_type": "lead_magnet_requested",
  "occurred_at": "2026-11-02T10:00:00.000Z",
  "subject_ref": "site:guide_request:exemple",
  "person": { "person_key": "<sha256 hex 64>", "email": "exemple@example.test" }
}
```

Avec les nouveaux champs (version 2) :

```json
{
  "schema_version": 2,
  "event_id": "00000000-0000-4000-8000-000000000002",
  "event_type": "lead_magnet_requested",
  "occurred_at": "2026-11-02T10:00:00.000Z",
  "subject_ref": "site:guide_request:exemple",
  "person": { "person_key": "<sha256 hex 64>", "email": "exemple@example.test" },
  "origine_contenu": { "mot": "guide-ia", "reseau": "reseau-a", "guide": "guide-ia", "date": "2026-11-02T09:58:00.000Z" },
  "guides_recus": [ { "guide": "guide-ia", "date": "2026-11-02T10:00:00.000Z" } ],
  "consentements": [
    { "nature": "information", "date": "2026-11-02T10:00:00.000Z", "source": "mot-guide-ia:reseau-a", "version": "M1" }
  ],
  "opposition": { "actif": false }
}
```

## Stockage côté CRM (additif)

Colonnes ajoutées à `personnes` : `origine_contenu`, `guides_recus`, `consentements` (jsonb),
`opposition_at`, `accords_at` (horodatages). Aucune suppression, aucune purge.

## Affichage

La fiche d'une personne montre un bloc « Contenus et accords » en lecture seule : d'où vient la personne,
quels guides, les consentements d'information (« Information reçue », avec source et version du texte, ex. M1), l'accord
pour de futures campagnes (dernier choix, avec version du texte) et l'opposition en bandeau d'alerte. Texte échappé, rien d'autre que ces champs.

### Lien du guide (le contrat ne transporte pas d'URL)

Le contrat porte seulement l'**identifiant** public du guide (ex. `guide-ia`). Le CRM le traduit en lien à la lecture,
grâce à la table fermée `backend/config/guides.php` : aucune adresse ne vient d'une donnée reçue, rien n'est écrit en base,
et le lien personnel de l'e-mail (`?t=`) n'est jamais affiché ni stocké. Interrupteur `CRM_GUIDE_LIEN_ENABLED`, éteint par
défaut (allumer = déployer). Identifiant inconnu ou profil en lecture seule (sans `contacts.view_pii`) : pas de lien. Seul l'hôte `guides.hote_autorise`
(`CRM_GUIDE_HOTE`, par défaut `axion-ia.com`) est accepté ; l'hôte de test `exemple.invalid` ne l'est qu'en testing, local et
demo. L'adresse réelle (`https://axion-ia.com/fr/guide-ia`, donnée par le fondateur le 18/11) est dans `config/guides.php` ; l'interrupteur se pose par la variable GitHub `CRM_GUIDE_LIEN_ENABLED` (`true`/`false`) au déploiement.
Le message « Aucun lien disponible pour ce guide » est propre à la ligne concernée.

## Version 3 — historique des origines (ADR-CONTRAT-V3-ORIGINE)

`schema_version` accepte 1, 2 et 3 (4 : réservée à l'événement du réseau, voir plus bas). Tout le traitement v3 est derrière l'interrupteur
`ORIGINES_V3_ENABLED` (`config/origines.php`), **éteint par défaut** : éteint, une charge v3 reçoit un
**503** `origines_v3_disabled` (la ligne reste en attente côté site) ; v1 et v2 sont inchangées.

Champ ajouté (v3 seulement ; en v1/v2 c'est un champ inconnu, 422) : `origines`, liste de 20 entrées au plus
(`too_many_origines` au-delà). Clés fermées : `mot`, `reseau`, `guide`, `date` (requise), `post_ref`, `post_url`,
`canal` (`commentaire` | `message_prive`, ce dernier refusé pour LinkedIn et TikTok), `famille` + `detail`
(paire du dictionnaire `backend/resources/dictionnaire-origine.v1.json`, test d'empreinte), `compte`,
`version_texte`, `utm_campaign`, `commentaire_ref` (stocké en empreinte HMAC, jamais en clair). Toute autre clé
(pseudo, nom, texte…) est refusée `unknown_field`. `origine_contenu` reste « la plus récente gagne ».

Stockage (additif) : `personnes.origines` (jsonb) en **union sans retrait**, dédoublonnée sur
(`post_ref`, `canal`, `date`) — sans `post_ref` : (`mot`, `reseau`, `guide`, `date`). Au-delà de 50 entrées par
personne, la plus ancienne est **déplacée** (même transaction, verrou de ligne) vers `personne_origines_archive`
(ajout seul : ni UPDATE, ni DELETE, ni TRUNCATE pour le rôle applicatif). Rien n'est supprimé.

API des personnes (lecture seule, présente seulement si l'interrupteur est allumé) : `origine` (la plus
récente) et `origines_nombre` dans la liste ; `origines` (historique) dans la fiche ; filtres
`origine_famille` et `origine_detail` (422 si hors dictionnaire).

## Version 4 — historique des apporteurs (`reseau_attribution_historique`)

La version 4 ne vaut que pour cet événement, et cet événement n'existe qu'en version 4 (sinon 422
`unsupported_schema_version`). Code de référence : `backend/app/Crm/Ingest/ReseauAttributionIngest.php`.
Interrupteur `CRM_INGEST_RESEAU_ENABLED`, **éteint par défaut** : éteint, le CRM répond **503**
`reseau_ingest_disabled` et la ligne reste en attente côté site. À ouvrir après `migrate`.

Tous les champs sont obligatoires sauf `siret`. Les deux niveaux sont **fermés** : tout champ en trop
(nom, montant, commission…) est refusé, 422 `unknown_field`, et rien n'est écrit.

| Champ | Règle |
|---|---|
| `event_id` | présentation + état : 8 à 128 signes parmi lettres, chiffres, `_` `:` `.` `-` |
| `occurred_at` | date d'émission, ISO 8601 (contrôlée, non gardée) |
| `subject_ref` | préfixe `site:` (contrôlé, non gardé) |
| `payload.siren` | 9 chiffres |
| `payload.siret` | facultatif ; 14 chiffres, de ce SIREN |
| `payload.etat` | `declaree`, `reservee`, `validee`, `echue`, `reprise`, `etendue`, `affectee` ou `forcee` |
| `payload.le` | date de l'état : ISO 8601 avec fuseau, ou jour seul (`AAAA-MM-JJ`, heure de Paris) |
| `payload.apporteur_ref` | `site:apporteur:<uuid>` |

```json
{
  "schema_version": 4,
  "event_id": "00000000-0000-4000-8000-000000000003:declaree",
  "event_type": "reseau_attribution_historique",
  "occurred_at": "2026-12-20T10:00:05Z",
  "subject_ref": "site:presentation:00000000-0000-4000-8000-000000000003",
  "payload": {
    "siren": "123456782",
    "siret": "12345678200010",
    "etat": "declaree",
    "le": "2026-12-20T10:00:00Z",
    "apporteur_ref": "site:apporteur:00000000-0000-4000-8000-000000000001"
  }
}
```

- **Rejeu** : même `event_id`, même contenu = 200 `noop_idempotent`, sans effet.
- **Conflit** : même `event_id`, contenu différent = 422 `event_id_contenu_different` ; la première ligne reste.
- **Ordre libre** : une ligne reçue avant la fiche de l'apporteur est gardée (« apporteur inconnu » et sa référence à
  l'écran). De même si la fiche de l'apporteur porte une référence d'une autre forme : la jointure est exacte.
- **Fin d'une période** : la date de l'état suivant du même apporteur pour ce SIREN. Une ligne sans SIRET se ferme
  au prochain état, quel que soit son SIRET ; une ligne avec SIRET se ferme au prochain état du même SIRET **ou**
  sans SIRET. Deux SIRET différents restent séparés.
- **Même date** : le rang de l'état départage, puis l'ordre d'arrivée. Rang, **à confirmer avec le site** :
  `declaree` < `reservee` < `validee` < `etendue` < `affectee` < `forcee` < `echue` < `reprise`
  (ouverture, puis prolongation ou réattribution, puis fin).
- **Stockage** : `reseau_apporteur_historique`, espace « reseau-apporteurs », ajout seul, RLS forcée.
- **Lecture** : `GET /api/v1/companies/{id}/historique-apporteurs`, rôle owner seulement, une entreprise à la
  fois. Jamais de compte, d'agrégat ni de liste par apporteur. Contrat : `backend/openapi/crm/historique-apporteurs.yaml`.
- **Lien vers la console du site (V3-09)** : la même réponse porte `lien_console`,
  `<CONSOLE_SITE_URL>/apporteurs/entreprises?siren=<9 chiffres>`, construit par le serveur. Variable vide, base qui
  n'est pas en https, SIREN absent ou faux (9 chiffres et clé de Luhn) : la clé est absente, sans erreur. Le CRM
  n'appelle jamais cette adresse. Côté site, la page doit exister à ce chemin et vérifier elle-même les droits.
