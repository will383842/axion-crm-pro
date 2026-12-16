# Consignes des routines (16/12)

## Règles communes

Dépôt axion-crm-pro (PUBLIC : aucun secret, aucune donnée personnelle, aucune valeur réelle). Lis AGENTS.md / CLAUDE.md du dépôt. Spécification : les fiches citées (titres ci-dessous) ; cherche dans docs/ du dépôt leur détail, sinon déduis-le du code existant et écris tes hypothèses dans la PR. Branche partie de origin/main (ou de la branche d'une PR ouverte dont tu dépends : dis-le dans la PR et mets-la en base). Si le travail existe déjà dans une branche ou sur main, complète-le sans le refaire. Test d'abord, tests PHP/frontend ajoutés, aucun test affaibli. Migrations : additives, RLS forcée, down(), jamais d'effacement de données, ajoutées au filet NR-17. Aucune fonction d'envoi réel, aucun appel téléphonique. Ne touche pas .github. Ouvre UNE PR en BROUILLON, ne la fusionne pas. Commits terminés par 'Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>', description de PR terminée par '🤖 Generated with [Claude Code](https://claude.com/claude-code)'.

## ingestion-v2-03-04

V2-03 et V2-04 : recevoir les prospects collectés (ingestion dans commerciaux_collectes et commerciaux_collectes_sources, PR #868 comme base si non fusionnée) : normalisation, dédoublonnage, provenance, oppositions respectées, rien n'est jamais effacé. Branche claude/v2-03-04-ingestion. Préfixe de migration 2026_12_17_01xxxx.

## prospects-api-ecrans

V2-07 puis V2-08 : API des prospects apporteurs d'affaires (liste, fiche, corriger, rattacher, exporter) puis rubrique « Prospects apporteurs d'affaires » (liste par site de collecte), permissions, menu, cloisonnement par workspace. Base : branche de la PR #868. Préfixe 2026_12_17_02xxxx.

## segments

V2-13, V2-49 : segments de prospects avec canal (e-mail, téléphone, sms préparé), migration puis critère « canal disponible » ; puis V2-14 : écran des segments, bandeau « les appels viendront plus tard ». Préfixe 2026_12_17_03xxxx.

## canaux-opposition

V2-46, V2-48, V2-10, V2-47, V2-11 : champs dérivés canaux_disponibles ; base légale et consentement par canal ; opposition « telephone » (migration seule dans son propre commit) ; opposition par canal (e-mail, SMS, appel) contrôlée à l'ingestion. Une opposition ne supprime rien. Base : branche de la PR #868. Préfixe 2026_12_17_04xxxx.

## medias-podcast

V2-51, V2-52m, V2-52 : liste des catégories de médias dans le code, nouveau type « podcast » (migration de la contrainte), Taxonomy, import, rattrapage. Puis V2-53 (filtres par catégorie et compteurs). Préfixe 2026_12_17_05xxxx.

## medias-ecrans

V2-58, V2-56, V2-54, V2-55 : écran Médias à onglets (dont communiqués envoyés = /presse/envois), fiche média à onglets avec échanges, « journalistes à rattacher » (3 piles) sur l'API existante, entrée de menu derrière drapeau. N'utilise que les API existantes. Aucune donnée personnelle dans les tests.

## reseau-apporteurs

V2-18, V2-19, V2-20 : ADR « l'apporteur sous contrat entre au CRM Pro » ; garde de test « un seul calculateur de commission » (le CRM ne calcule aucune commission) ; espace « reseau-apporteurs » et table des apporteurs (RLS forcée, jamais d'IBAN ni de pièce d'identité). Puis V2-21 : réception signée « reseau_apporteur_synchro » (drapeau fermé = 503). Préfixe 2026_12_17_06xxxx.

## ne-pas-demarcher

V2-38, V2-39 : table des entreprises à ne pas démarcher (migration), réception signée de la liste (SIREN/SIRET + date de fin, sans motif, drapeau fermé = 503) et exclusion à la sélection dans l'Envoi. Préfixe 2026_12_17_07xxxx.

## confort-kanban-opportunites

V4-19, V4-20, V4-21, V4-22 : compléter l'existant frontend/src/features/crm (Kanban, opportunités complètes, rendez-vous Calendly visibles). Lis d'abord ce qui existe, ne refais rien. Préfixe 2026_12_17_08xxxx.

## executeur-collecte

V2-17b puis V2-17c : canal signé collecte/v1 (travail tiré par l'exécuteur, résultats renvoyés, rejeu refusé, drapeau fermé par défaut) puis exécuteur Node + Playwright dans workers/ (tirage, respect de robots.txt, anti-SSRF, rythme limité). Aucun passage réel. Préfixe 2026_12_17_09xxxx.

## qualite-menage

V4-25 (champs de suivi des tentatives de contact), V1-14 (ménage en 4 temps sans rien effacer : archive datée, aucune suppression) et V1-06 (trouve pourquoi le contrôle « Security » échoue, issue #180, et corrige les dépendances ou le code, sans .github). Trois PR séparées, toutes en brouillon. Préfixe 2026_12_17_10xxxx.

## reglages-notice

V2-12 (notice d'information publique des personnes collectées et mention au registre des traitements, texte à faire valider par Williams) et V4-14 (éditeur de recette à l'écran, formulaire vers recette.v2 ; base : branche de la PR #873). Deux PR séparées.
