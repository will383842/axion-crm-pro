# V3-17 et V3-18 : recherche, arbitrage et extraction par Claude, codés en avance et ÉTEINTS

- V3-17 A : `crm:entreprises:chercher-site-claude`. Claude propose des adresses, seule la preuve par le SIREN écrit le site.
- V3-17 B et C : `crm:entreprises:arbitrer-site-claude`. B ouvre une proposition, jamais une écriture. C relève un e-mail générique ou un téléphone, retenu seulement s'il est tel quel dans la page.
- V3-18 : `crm:enrichissement:avancer` (paquets de 40) et `crm:enrichissement:rapport` (lecture seule).

Interrupteurs, tous à `false` : `CRM_CLAUDE_RECHERCHE_WEB_ACTIVE`, `CRM_CLAUDE_ARBITRAGE_ACTIF`, chacun en plus de `CRM_ENRICHISSEMENT_PAYANT_ACTIF`. Éteintes, les commandes n'acceptent que `--dry-run`, qui ne fait aucun appel. Aucune migration, rien au planificateur.

Codes de sortie : 0 fini, 1 refus ou erreur, 3 budget, 4 disque, 5 erreur API, 6 plus aucune clé.

## Corrigé après la première relecture

- **Panne ou jugement.** Une page en panne (503, délai, DNS en panne, robots.txt illisible) ne marque jamais la fiche. Dix fiches de suite sans une seule page lue arrêtent l'étape (code 1).
- **Une réponse n'est payée qu'une fois.** A écrit les adresses payées dès leur arrivée (`metadata.recherche_claude_payee`) et ne refait ensuite que la preuve. B garde les avis déjà payés (`avis`) quand un autre candidat est en panne.
- **Essais (`EssaisFiche`).** L'essai est compté avant l'envoi. Une fiche déjà essayée passe après les autres ; après trois essais, elle est au repos trente jours, puis reprise. Elle n'est jamais jugée pour autant.
- **Opposition.** Relue juste avant chaque envoi (nouvel essai après un 429 et changement de clé compris), puis sous verrou avant chaque écriture. L'étape gratuite la relit aussi.
- **Extraction C.** Seules partent les lignes portant une adresse générique ou un numéro. Le contexte est réduit à une liste fermée de mots : ni nom, ni coordonnée opposée (`ExtraitCoordonnees`).
- **`avancer`.** Chaque fiche est lue une seule fois par exécution ; le lot est fini quand il n'y a plus de fiche nouvelle.

## Corrigé après la deuxième relecture

- **Tête de file.** En A, les fiches les moins essayées d'abord, puis les réponses déjà payées : des sites en panne ne tiennent plus la tête. Une fiche déjà connue en panne ne compte plus dans la série de dix qui arrête l'étape.
- **Étape gratuite.** Elle avait le même blocage. Elle compte ses pannes (`metadata.recherche_site_pannes`, une par jour) ; `avancer` fait passer ces fiches après les autres, puis les laisse au repos comme en A.
- **Extraction C.** Une ligne de plus de 2 000 caractères est tronquée entre deux valeurs, au lieu de vider l'extrait.

Le tableau étape × événement est joué par `EnrichissementClaudeTableauTest`.

## Raccord avec les suites du gratuit (#1089)

- Étape C : une organisation opposée par son SIREN écarte aussi le numéro (`ValeurOpposee::telephones` reçoit le SIREN), avant l'envoi, après la réponse et sous verrou.
- Étape gratuite : une seule ligne de bilan pour les oppositions ; site vidé à la main ou déclaré jamais relu.
- Médias par région : une proposition refusée pour opposition est comptée en opposition, plus en « déjà proposés ».
- Téléphone : « Ce site a été entièrement réalisé par… » annonce un tiers.
