# V3-17 et V3-18 : recherche, arbitrage et extraction par Claude, codés en avance et ÉTEINTS

- V3-17 A : `crm:entreprises:chercher-site-claude`. Claude propose des adresses, seule la preuve par le SIREN écrit le site.
- V3-17 B et C : `crm:entreprises:arbitrer-site-claude`. B ouvre une proposition, jamais une écriture. C relève un e-mail générique ou un téléphone, retenu seulement s'il est tel quel dans la page.
- V3-18 : `crm:enrichissement:avancer` (paquets de 40) et `crm:enrichissement:rapport` (lecture seule).

Interrupteurs, tous à `false` : `CRM_CLAUDE_RECHERCHE_WEB_ACTIVE`, `CRM_CLAUDE_ARBITRAGE_ACTIF`, chacun en plus de `CRM_ENRICHISSEMENT_PAYANT_ACTIF`. Éteintes, les commandes n'acceptent que `--dry-run`, qui ne fait aucun appel. Aucune migration, rien au planificateur.

Codes de sortie : 0 fini, 1 refus ou erreur, 3 budget, 4 disque, 5 erreur API, 6 plus aucune clé.
