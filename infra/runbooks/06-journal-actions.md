# Runbook — Journal des actions : contrôle, repère, retour arrière

Toutes les commandes se jouent à la main, dans le conteneur `axion-crm-api`.

| Commande | Effet |
|---|---|
| `php artisan audit:diagnostic` | Lecture seule : écritures, état de la chaîne, cause probable |
| `php artisan audit:verify-chain` | Lecture seule : le contrôle de 03:00 |
| `php artisan audit:poser-repere` | Dit ce que le repère couvrirait, n'écrit rien |
| `php artisan audit:poser-repere --confirmer` | Ajoute UNE ligne en fin de chaîne, n'en touche aucune autre |

## Poser un repère

Le contrôle dit « non prouvé » pour les lignes d'ancienne forme dont l'adresse a été réduite après 30 jours.
Un repère scelle leur état présent : tout changement ultérieur devient une rupture. Il ne prouve rien d'avant lui.

1. `audit:diagnostic`, et garder la sortie. Si `ETAT=rompue`, s'arrêter : le repère serait refusé.
2. `audit:poser-repere`, lire le nombre de lignes, puis relancer avec `--confirmer`.
3. Noter hors de la base le numéro de la ligne posée.

Une écriture du journal attend pendant la pose : choisir un moment calme.

## Retour arrière vers une version d'avant le 24/12/2026

L'ancienne version ne connaît pas la forme nouvelle : son contrôle annoncera une rupture dès la première ligne
nouvelle. Ce n'est pas une altération. Ne rien effacer, ne rien réécrire.

1. Avant de revenir : `audit:diagnostic`, et garder la sortie.
2. Revenir à l'ancienne version. Ignorer son contrôle de chaîne tant qu'elle est en place.
3. Une fois la version nouvelle remise : `audit:diagnostic` doit redonner l'état de l'étape 1.
4. Poser un repère **moins de 30 jours après la première ligne écrite pendant le retour arrière**. Sans lui, la réduction
   des adresses rendra ces lignes invérifiables et le contrôle les annoncera rompues, durablement.
