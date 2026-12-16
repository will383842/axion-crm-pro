# ADR V2-18 — l'apporteur sous contrat entre au CRM Pro

**Statut** : proposé (à relire par le responsable du projet) · **Date** : 2026-12-17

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

## Conséquences

- Les données sensibles restent chez Partners : une fuite du CRM n'expose ni coordonnées bancaires ni pièces.
- Une évolution du barème ne touche pas le CRM.
- Ouvrir le drapeau est une décision de mise en production du responsable du projet, après accord du contrat côté Partners.

## Hypothèses (fiches V2-18 à V2-21 absentes du dépôt)

Noms de colonnes, statuts (`en_attente`, `actif`, `suspendu`, `termine`) et nom de route déduits du canal Partners existant (N11) ;
à ajuster à la fiche si elle diffère.
