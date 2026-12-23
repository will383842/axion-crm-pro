# Personnes transmises par un apporteur : ce que le CRM dit au site

Exemples **fictifs**. Chaque bloc précédé d'une ligne `exemple:` est comparé au code par
`backend/tests/Feature/Crm/TransmissionsSortantesTest.php`.

**Éteint.** Rien n'est cherché, écrit ni émis tant que `CRM_OUTBOUND_TRANSMISSIONS_ENABLED` est faux (défaut). Il faut aussi
`CRM_OUTBOUND_ENABLED=true` et les adresses de retour. **Le site n'accepte pas encore ces événements** : l'ouvrir d'abord côté site.

Signature, en-têtes et réponses attendues : ceux du § 7 de `reseau-partners-v1.md`. `event_id` identifie l'événement, le site ignore un doublon.

## 1. Opposition ou effacement, vers `SITE_CRM_WEBHOOK_URL`

Une personne transmise s'oppose, ou est effacée, dans le CRM : le site reçoit **un événement par transmission** de cette personne, une seule
fois, que la transmission soit à valider, validée, refusée, remplacée ou annulée.

| `event_type` | Geste au CRM |
|---|---|
| `erasure` | effacement (art. 17), effacement demandé à la console presse |
| `consent_optout` | art. 21, registre d'opposition et son import, lien ou réponse STOP, retour de campagne, opposition presse, refus d'appel, refus posé sur un prospect |

<!-- exemple: consent_optout -->
```json
{
  "schema_version": 1,
  "event_id": "00000000-0000-4000-8000-0000000000e1",
  "event_type": "consent_optout",
  "person_key": null,
  "email_hash": "<sha256 de l'adresse en minuscules, 64 signes hexadécimaux, ou null>",
  "telephone_hash": "<HMAC-SHA256 du numéro, 64 signes hexadécimaux, ou null>",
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
  "telephone_hash": null,
  "scope": "business",
  "origin": "crm",
  "occurred_at": "2026-12-21T10:00:00+00:00",
  "subject_ref": "site:transmission:00000000-0000-4000-8000-000000000001"
}
```

- **`subject_ref` suffit** au site pour retrouver la transmission. Les deux empreintes sont celles des coordonnées **transmises** ; chacune peut
  manquer, les deux aussi.
- **`telephone_hash`** : HMAC-SHA256 du numéro au format international (`+33…`), avec `CRM_OPT_OUT_PHONE_HMAC_KEY`. Un sha256 sans clé
  s'inverse en quelques minutes. Le site ne peut le comparer que s'il détient la même clé ; sinon il l'ignore.
- `occurred_at` : moment du geste.
- Ces lignes s'ajoutent à l'opposition `business` ordinaire, qui n'a pas de `subject_ref` et ne change pas.
- Une opposition venue du site ne lui est jamais renvoyée. Un geste **nouveau** fait au CRM part, même si le site avait déjà opposé l'adresse.
- `erasure` après `consent_optout` part ; l'inverse ne part pas.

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

### Migration nécessaire, non écrite

La base refuse ce type : contrainte `crm_outbound_events_event_type_check`. Sans elle, le code ne met rien en file et le journal porte
`crm.outbound.accuse_transmission_impossible`. Elle élargit la liste, sans toucher aux lignes :

```sql
ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS crm_outbound_events_event_type_check;
ALTER TABLE crm_outbound_events ADD CONSTRAINT crm_outbound_events_event_type_check CHECK (event_type IN ('consent_optout', 'consent_optin', 'erasure', 'reseau_apporteur_changed', 'reseau_enrichissement_pris_en_compte'));
```

Aucune autre contrainte ne bloque : `consent_optout`, `erasure` et la portée `business` sont déjà admis.

## 3. Délais

| Quand | Quoi |
|---|---|
| 24 h après la mise en file, sans réponse 2xx | une alerte (cloche et courriel si `ALERTES_CONSOLE_EMAIL_ACTIVES`, journal toujours), une fois par message |
| 72 h après le geste | une ligne de journal `crm.outbound.transmission_suivi_72h` par message : `acquitte`, `en_attente` ou `abandonne`, et le nombre d'heures |

Aucune donnée personnelle dans les deux. Ce qui n'a pas pu être mis en file se reprend avec `crm:outbound-rattraper --depuis=… --appliquer`.
