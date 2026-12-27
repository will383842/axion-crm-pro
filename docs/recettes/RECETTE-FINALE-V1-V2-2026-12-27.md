# Recette finale des versions V1 et V2 (27/12/2026)

> **Rapport PARTIEL**, en cours d'écriture. Tête testée : `main` à `4666f50d`. Aucune conclusion avant la fin.

Déjà joué dans un vrai navigateur, contre la vraie application, réseau extérieur coupé :

- 49 écrans ouverts en propriétaire, collaborateur et lecteur, en 1440 et 390 px : aucun débordement, aucune erreur 5xx hors module éteint, aucune requête extérieure.
- Deux personnes modifient la même chose sur sept écrans : la seconde est prévenue, rien n'est écrasé.
- Opposition d'un journaliste : normale, serveur en panne, hors réseau, session expirée, deux personnes à la fois.

Défauts déjà vus : saisies perdues sans question sur sept écrans ; recherche d'une personne par « Prénom Nom » ou sans accent sans résultat ;
secteurs ajoutés absents des filtres.
