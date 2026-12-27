# Entretien de la base à la main

Bouton : GitHub → Actions → « Entretien de la base » → *Run workflow*, branche `main`. Rien ne part tout seul.

| Action | Ce qu'elle fait | Confirmation |
|---|---|---|
| `voir` (défaut) | Liste les transactions ouvertes depuis plus de 6 h. N'écrit rien. | aucune |
| `arreter` | Annule **une** instruction UPDATE, désignée par son repère, ouverte depuis plus de 6 h. | `OUI` et le repère |
| `poser-index-listes` | Pose les index des listes que le déploiement n'a pas pu poser. Demande la version qui contient `crm:listes:poser-index` (PR #1339). | `OUI` |

## Arrêter une instruction restée ouverte

Ne pas lancer pendant un déploiement. Si le résultat d'un passage est inconnu, relancer `voir` avant tout autre geste.

1. Lancer `voir`. Continuer seulement si une ligne dit « instruction UPDATE », « état active » et, pour le rattachement des médias,
   « rattachement des médias aux entreprises : oui ».
   Si la ligne dit « non », ne pas arrêter avant d'avoir identifié l'opération : ce peut être une migration, que la commande ne
   sait pas reconnaître.
2. Recopier le repère de cette ligne (par exemple `12345-1766780000`) dans l'entrée « repere », puis lancer `arreter` avec `OUI`.
   La transaction **et** l'instruction en cours doivent avoir plus de 6 h. La commande demande l'annulation, attend 30 s, et ne ferme
   la session que si la même instruction tourne encore.
3. Lire la dernière ligne : « Résultat : plus ouverte » (coche verte) ou « Résultat : toujours là » (croix rouge).
4. Relancer `voir` : la ligne a disparu.
5. Lancer `poser-index-listes` seulement après un `voir` vide : sinon la pose peut bloquer les écritures quelques secondes par index.
6. Relancer `voir` le lendemain : un programme lancé avant la correction peut enchaîner sur l'espace suivant. Dans ce cas, reprendre à 1.

## Ce que disent les autres réponses

- « REFUS : … il y en a 0 » : plus rien à arrêter. « … il y en a 2 » : la commande n'agit pas ; attendre, puis relancer `voir`.
- « REFUS : aucune UPDATE active ne correspond au repère » : le repère vient d'un ancien `voir` ou d'une autre ligne. Relancer `voir`.
- « REFUS : aucune annulation demandée » : l'instruction a changé ou s'est terminée entre-temps. Relancer `voir`.
- « ÉCHEC : erreur de la base » : relancer `voir` pour connaître l'état avant tout autre geste.
- « Commande absente » : la version en production ne la contient pas encore.
- « Pas encore posé » : une longue transaction gêne encore la pose. Relancer plus tard, sans danger.

## Est-ce que des données se perdent ?

PostgreSQL annule l'instruction en entier : aucune ligne n'est modifiée à moitié. Ce qui a été validé reste. Si l'instruction faisait
partie d'une transaction, les instructions précédentes non validées sont aussi défaites.

Pour le rattachement des médias, et pour lui seul, le travail annulé est refait par la tâche du dimanche. Pour une autre instruction,
rien ne le relance.

Après une grosse annulation, les anciennes versions de lignes restent jusqu'au prochain nettoyage automatique.

`arreter` ne touche jamais une lecture, une sauvegarde, un COPY, une création d'index, un nettoyage automatique ni une réplication, ni
une transaction ou une instruction de moins de 2 h (plancher écrit dans le code). Chaque passage est noté dans le journal de
l'application, sans texte de requête, quand ce journal peut être écrit.
