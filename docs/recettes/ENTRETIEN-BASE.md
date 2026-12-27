# Entretien de la base à la main

Bouton : GitHub → Actions → « Entretien de la base » → *Run workflow*, branche `main`. Rien ne part tout seul.

| Action | Ce qu'elle fait | Confirmation |
|---|---|---|
| `voir` (défaut) | Liste les transactions ouvertes depuis plus de 6 h. N'écrit rien. | aucune |
| `arreter` | Annule **une** instruction UPDATE ouverte depuis plus de 6 h. | `OUI` |
| `poser-index-listes` | Pose les index des listes que le déploiement n'a pas pu poser. Demande la version qui contient `crm:listes:poser-index` (PR #1339). | `OUI` |

## Arrêter une instruction restée ouverte

1. Lancer `voir`. Continuer seulement si une ligne dit « instruction UPDATE », « état active » et, pour le cas connu,
   « rattachement des médias aux entreprises : oui ».
2. Lancer `arreter` avec `OUI`. La commande demande l'annulation, attend 30 s, et ne ferme la session que si la même instruction
   tourne encore.
3. Lire la dernière ligne : « Résultat : arrêtée » (coche verte) ou « Résultat : toujours là » (croix rouge).
4. Relancer `voir` : la ligne a disparu. Lancer ensuite `poser-index-listes` si des index manquent.
5. Relancer `voir` le lendemain : un programme lancé avant la correction peut enchaîner sur l'espace suivant. Dans ce cas, reprendre à 1.

## Ce que disent les autres réponses

- « REFUS : … il y en a 0 » : plus rien à arrêter. « … il y en a 2 » : la commande ne choisit pas ; attendre, puis relancer `voir`.
- « ÉCHEC : erreur de la base » : relancer `voir` pour connaître l'état avant tout autre geste.
- « Commande absente » : la version en production ne la contient pas encore.
- « Pas encore posé » : une longue transaction gêne encore la pose. Relancer plus tard, sans danger.

## Est-ce que des données se perdent ?

Non. PostgreSQL annule l'instruction en entier : aucune ligne n'est modifiée à moitié, et tout ce qui était déjà enregistré reste.
Le travail annulé est refait par la tâche du dimanche.

`arreter` ne touche jamais une lecture, une sauvegarde, un COPY, une création d'index, un nettoyage automatique ni une réplication, ni
une transaction de moins de 2 h (plancher écrit dans le code). Chaque passage est noté dans le journal de l'application, sans texte
de requête.
