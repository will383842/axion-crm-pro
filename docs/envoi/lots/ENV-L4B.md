# ENV-L4B — Droits fins et confirmation forte des gestes d'envoi

Aucune migration, aucun envoi : `ENVOI_REEL_ACTIF=false` inchangé.

## Fait
- **Droits** (`App\Envoi\Droits\DroitsEnvoi`, déclarés en `Gate`) : `envoi.lancer`, `envoi.forcer`, `envoi.relever_plafond`. Chacun s'appuie sur `workspaces.manage` : le propriétaire seul, comme avant. Les séparer par rôle demanderait une permission en base, donc une migration.
- **Confirmation forte** (`confirmation-forte:<droit>`) : un code de la double authentification existante, propre au geste, dans l'en-tête `X-Code-Confirmation`. Application ou code de secours, ou code « geste » par courriel selon la méthode du compte. Avoir franchi la 2FA à la connexion ne suffit pas.
- Changer la double authentification d'un compte où elle est active exige la même preuve forte (même en-tête, mêmes essais comptés). Un premier enrôlement reste inchangé.
- Un code ne sert qu'une fois, tous usages confondus (connexion, enrôlement, geste) : la mémoire des codes servis est dans `TwoFactorService`. Après la connexion, un geste demande donc le code suivant ; 5 essais par compte et par 10 minutes ; chaque réussite et chaque échec est journalisé (`envoi.confirmation.*`), jamais le code.
- L'écran ouvre une fenêtre de code et rejoue la même requête (même clé de rejeu).

| Geste | Droit |
|---|---|
| `POST /envoi/campagnes/{id}/lancer` et `/reprise`, `POST /envoi/sequences/{id}/reprise` | `envoi.lancer` |
| `POST /envoi/boites/{id}/reactiver` | `envoi.forcer` |

Arrêter, mettre en pause et suspendre ne demandent jamais de code : le stop gagne.

## À savoir
- **Un propriétaire sans double authentification ne peut plus lancer** (403 `double_auth_requise`) : il doit d'abord l'activer.
- **Relever un plafond reste impossible par l'API** : `ReglesPrudence` ne sait que durcir, et `plafond.dur_max` est refusé au rôle applicatif par un déclencheur en base. Le droit est prêt, aucune route ne l'utilise ; un test vérifie que même un bon code n'ouvre rien.
- Non couverts : le feu vert (`/envoi/feu-vert/decision`, qui a son propre `If-Match`), les commandes locales `envoi:*`, la prospection LinkedIn.
