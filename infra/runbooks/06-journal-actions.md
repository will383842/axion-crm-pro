# Runbook — Journal des actions : contrôle, repère, retour arrière

Toutes les commandes se jouent à la main, dans le conteneur `axion-crm-api`.

| Commande | Effet |
|---|---|
| `php artisan audit:diagnostic` | Lecture seule : écritures, état de la chaîne, cause probable |
| `php artisan audit:verify-chain` | Lecture seule : le contrôle de 03:00 |
| `php artisan audit:verify-chain --max=N` | Lecture seule, les N premières lignes. « Lecture arrêtée avant un repère » n'est ni un succès ni une rupture : relancer sans `--max` |
| `php artisan audit:poser-repere` | Dit ce que le repère couvrirait, n'écrit rien |
| `php artisan audit:poser-repere --confirmer` | Ajoute UNE ligne en fin de chaîne, n'en touche aucune autre |

## Poser un repère

Le contrôle dit « non prouvé » pour les lignes d'ancienne forme dont l'adresse a été réduite après 30 jours.
Un repère scelle leur état présent : tout changement ultérieur devient une rupture. Il ne prouve rien d'avant lui.

1. `audit:diagnostic`, et garder la sortie. Si `ETAT=rompue`, s'arrêter : le repère serait refusé.
2. `audit:poser-repere`, lire le nombre de lignes, puis relancer avec `--confirmer`.
3. Noter hors de la base le numéro et la date de la ligne posée, à la suite des précédents.

### Quand en poser un

- **Après chaque mise en ligne qui change la forme des lignes (dont celle du 24/12/2026), et avant 30 jours.** Pendant la
  bascule, un service encore à l'ancienne version peut écrire une ligne après la première ligne nouvelle. Sans repère, la
  réduction des adresses la rendra invérifiable au bout de 30 jours : un journal sain sera annoncé rompu, durablement, et
  le repère sera alors refusé. Attendre que tous les services tournent sur la version nouvelle.
- Après un retour arrière : voir plus bas.

### Durée de la pose sur un gros journal

Toutes les écritures du journal attendent pendant la pose, et une requête web est coupée à 15 s
(`DB_STATEMENT_TIMEOUT_WEB_MS`) : **une écriture coupée est perdue** (comptée dans `ECHECS_ECRITURE_7J`).
Mesuré au banc : 6,6 s pour 300 000 lignes, soit une limite vers 650 000 lignes (extrapolation, le serveur peut différer).

1. Mesurer d'abord sans rien bloquer : `time php artisan audit:poser-repere`. La pose dure à peu près autant.
2. Moins de 10 s : poser, à un moment calme.
3. 10 s ou plus : ne pas poser pendant que la console et le site écrivent. Prévoir une coupure, décidée par le responsable du projet.
4. Après la pose, `audit:diagnostic` : `ECHECS_ECRITURE_7J` ne doit pas avoir augmenté.

## Comparer les repères notés (à chaque pose, et au moins une fois par mois)

Le contrôle ne connaît que les repères qu'il lit : si l'un d'eux a été retiré ou changé directement dans la base, il peut
rester « non prouvé », sans annoncer de rupture. Seule la note gardée hors de la base le montre.

1. Lister les repères présents, avec un rôle qui voit tout le journal :
   `SELECT id, created_at FROM audit_logs WHERE event_type = 'audit.repere' ORDER BY id;`
2. Chaque numéro noté doit y être, à la même date, et `REPERES` (`audit:diagnostic`) doit valoir le nombre de repères notés.
3. **Un repère noté qui n'apparaît plus, ou un compte plus petit, se traite comme une rupture**, même si le contrôle ne
   l'annonce pas : ne rien effacer, ne poser aucun nouveau repère, garder la sortie de `audit:diagnostic`, prévenir le responsable du projet.
4. Un repère présent mais non noté : chercher qui l'a posé avant de l'ajouter à la note.

## Retour arrière vers une version d'avant le 24/12/2026

L'ancienne version ne connaît pas la forme nouvelle : son contrôle annoncera une rupture dès la première ligne
nouvelle. Ce n'est pas une altération. Ne rien effacer, ne rien réécrire.

1. Avant de revenir : `audit:diagnostic`, et garder la sortie.
2. Revenir à l'ancienne version. Ignorer son contrôle de chaîne tant qu'elle est en place.
3. Une fois la version nouvelle remise : `audit:diagnostic` doit redonner l'état de l'étape 1.
4. Poser un repère **moins de 30 jours après la première ligne écrite pendant le retour arrière**. Sans lui, la réduction
   des adresses rendra ces lignes invérifiables et le contrôle les annoncera rompues, durablement.
