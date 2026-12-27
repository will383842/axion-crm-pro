# Audit de vitesse à volume réel (27/12/2026)

**RAPPORT PARTIEL.** Les mesures continuent : les tâches planifiées, les aperçus de segments et les exports ne sont pas encore mesurés.

Code contrôlé : `4666f50d` (`origin/main`). Aucun code de l'application n'est modifié. Les données sont inventées.

## 1. Banc

PostgreSQL 16 aux réglages par défaut (`shared_buffers` 128 Mo, `work_mem` 4 Mo), limité à 4 Go de mémoire et 2 processeurs, rôle applicatif sous RLS, `VACUUM ANALYZE` fait.
Base : 4,4 M d'entreprises (dont 4,32 M dans un espace), 1,31 M de contacts, 67 500 médias, 50 000 journalistes, 6 M d'étiquettes posées.
Chaque route est appelée une fois, avec le cache de l'application vidé. Le délai SQL est relevé pour connaître la durée réelle.

## 2. Premiers constats

| Lecture | Temps | Délai SQL | Classe |
|---|---|---|---|
| Destinataires d'une campagne (`/envoi/campagnes/{id}/destinataires`) | 23 à 33 s | 15 s | **à corriger** |
| Cibles proposées pour une campagne (`/envoi/creation/cibles`) | coupé à 3 s, écran en erreur 503 | 3 s | **à corriger** |
| Journalistes à rattacher (`/journalists/rattachement`) | 113 s (1 210 requêtes) | 15 s par requête, mais 30 s dans le navigateur | **à corriger** |
| Tableau de bord, cache vide | 73 s | 120 s, mais 30 s dans le navigateur | **à corriger** |
| `/contacts`, page 1, cache vide | 13 à 60 s | 15 s | **à corriger** |
| Entreprises : étiquette très répandue, ou nom contenant « sa » | plus de 30 s, écran vide | 15 s | **à corriger** |
| Entreprises : pages lointaines, qualité « basique » | 13 à 26 s | 15 s | **à corriger** |
| Entreprises : tri par nom ou par date d'enrichissement, priorité, effectif 51 | 10 à 14 s | 15 s | à surveiller |

## 3. Deux causes communes déjà prouvées

1. **La règle de cloisonnement trompe PostgreSQL.** Elle compare `workspace_id::text` : l'estimation est environ 200 fois trop basse (879 lignes prévues, 141 300 lues). PostgreSQL choisit alors de mauvais plans.
2. **L'état « opposé » d'un numéro de téléphone relit tous les contacts qui ont un téléphone, une fois par numéro affiché** (1,1 s par numéro). Des statistiques sur l'expression ramènent la lecture de 15 numéros à moins de 1 ms, sans toucher au code.

Pour les destinataires d'une campagne, un index sur `opt_out (email_hash)` fait passer la page de 31 s à 1,7 s sur ce banc.
