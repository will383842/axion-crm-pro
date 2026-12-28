# ADR V2-18 — l'apporteur sous contrat entre au CRM Pro

**Statut** : proposé (à relire par le responsable du projet) · **Date** : 2026-12-17
**Complété** le 2026-12-28 par l'ADR V2-61 : les points 1 et 2 ci-dessous (« sous contrat » seulement, aucun nom) sont remplacés.

## Contexte

Axion Partners gère les apporteurs d'affaires : contrat, pièces, coordonnées bancaires, barème et calcul de la commission.
Le CRM Pro a besoin de connaître les apporteurs **sous contrat** pour rattacher les prospects qu'ils apportent et pour
savoir qui est actif. Il n'a pas besoin de leurs données sensibles.

## Décision

1. Un apporteur sous contrat **entre au CRM Pro** sous forme d'une ligne minimale dans la table `reseau_apporteurs`,
   rangée dans un espace dédié (`workspaces.slug = 'reseau-apporteurs'`), isolée par RLS forcée comme toute table d'espace.
2. Le CRM ne stocke que : référence donnée par Partners, type (particulier ou société), statut, dates de contrat.
   **Jamais** d'IBAN, de pièce d'identité, d'adresse, de montant. Le corps reçu est à clés fermées : toute autre clé est refusée (422).
3. **Un seul calculateur de commission : Axion Partners.** Le CRM n'en calcule aucune, n'en stocke aucune.
   Une garde de test (V2-19) lit le code et refuse tout calculateur, colonne ou barème de commission.
4. L'entrée se fait par la réception signée `POST /api/internal/partners/v1/reseau-apporteur-synchro` (V2-21),
   sur le canal Partners existant (HMAC v2, anti-rejeu, idempotence). Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO`
   fermé par défaut : réponse 503.
5. Rien n'est supprimé : un apporteur qui part passe en statut `termine` ; DELETE et TRUNCATE sont refusés.

6. **Ordre des messages** : le contrat porte `emis_le` (date-heure d'émission côté Partners). Une ligne n'est mise à jour
   que par un message strictement plus récent ; un message ancien ou rejoué est ignoré. L'écriture est un seul
   `INSERT … ON CONFLICT DO UPDATE` atomique.
7. **Espace inactif** : l'espace `reseau-apporteurs` est créé inactif (`is_active = false`). Les tâches qui parcourent les
   espaces (collecte, envoi, budgets) ne lisent que des tables que cet espace ne remplit pas ; rien ne dépend de lui.

## Anonymisation et conservation (à valider)

- **Voie d'anonymisation** : `UPDATE` seulement, jamais de suppression (DELETE et TRUNCATE restent refusés). Pour un
  apporteur à anonymiser, la référence externe est remplacée par une valeur neutre non réversible (`anonyme:` suivi d'une
  empreinte), le statut passe à `termine`, les dates de contrat sont conservées ou arrondies à l'année. Le lien avec
  Partners est ainsi coupé sans effacer la ligne. Cette voie reste à écrire (migration/commande, tests d'abord).
- **Durée de conservation : À VALIDER par le responsable du projet** (avec le conseil juridique), au regard de la durée
  du contrat et des obligations légales de Partners. Proposition de départ, non décidée : durée du contrat + 5 ans, puis
  anonymisation par la voie ci-dessus. Aucune anonymisation automatique ne tourne tant que cette durée n'est pas validée.

## Conséquences

- Les données sensibles restent chez Partners : une fuite du CRM n'expose ni coordonnées bancaires ni pièces.
- Une évolution du barème ne touche pas le CRM.
- Ouvrir le drapeau est une décision de mise en production du responsable du projet, après accord du contrat côté Partners.

## Hypothèses (fiches V2-18 à V2-21 absentes du dépôt)

Noms de colonnes, statuts (`en_attente`, `actif`, `suspendu`, `termine`) et nom de route déduits du canal Partners existant (N11) ;
à ajuster à la fiche si elle diffère.
