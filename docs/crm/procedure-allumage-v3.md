# Procédure d'allumage des origines v3 (fiche V1-13)

Aucun drapeau n'est posé à `true` par cette fiche. Tout reste éteint tant que le responsable du projet ne décide pas.
Chaque étape est un **déploiement** (variables GitHub `true|false` recopiées par `deploy-direct-ssh.yml`) : un `restart`
ne relit pas l'environnement. Aucune donnée n'est supprimée à aucun moment.

## Les interrupteurs (tous `false` par défaut, `backend/config/origines.php`)
| Ordre | Variable | Effet |
|---|---|---|
| 1 | `ORIGINES_V3_ENABLED` | Charges v3, tableau `origines`, archive. Éteint : 503 `origines_v3_disabled`, la ligne reste en attente côté site. |
| 2 | `ORIGINES_LECTURE_ENABLED` | API de lecture `/crm/origines/*` (404 éteinte). Exige v3 allumé ET la fonction d'espace `origines.lecture`. |
| 3 (dernier) | `ORIGINES_MASQUAGE_COMMENTAIRE_REF_ENABLED` | Met à l'écart (`masque_le`) les références de plus de 12 mois. Sans suppression. Inerte si v3 est éteint. |

`ORIGINES_HMAC_KEY` : clé dédiée créée par le déploiement si absente (jamais affichée, jamais écrasée). Avant le premier déploiement qui la crée, le relevé peut donc afficher `absent (repli APP_KEY)` : c'est normal à l'étape 1, et c'est un avertissement seulement une fois v3 allumé.

## Étapes
1. **Avant** : lancer le relevé en lecture seule, dans le conteneur api :
   `php artisan origines:releve-allumage` (ou le workflow `diag-reception-guide`, plus complet).
   Attendu : `VERDICT=ETEINT`, colonne et table présentes ; clé `pose`, ou `absent (repli APP_KEY)` si le déploiement qui la crée n'est pas encore passé.
   Les comptes sont tous espaces confondus, sans identifiant. Si v3 est allumé et que la colonne ou la table d'archive manque (migration non passée), le verdict est `INCOHERENT`.
2. Poser la variable GitHub `ORIGINES_V3_ENABLED=true`, déployer, relancer le relevé : `VERDICT=ALLUME`.
3. Vérifier qu'une charge v3 est acceptée (plus de 503 `origines_v3_disabled`) : la file d'attente est côté SITE (les lignes y attendent tant que le CRM répond 503), elle se mesure là-bas ; côté CRM, relancer le relevé et constater que `personnes avec origines` et `lignes d'archive` augmentent. Le workflow `diag-reception-guide` (lecture seule, `.github/workflows/diag-reception-guide.yml`) donne le diagnostic de réception plus complet.
4. Plus tard, séparément : `ORIGINES_LECTURE_ENABLED=true` (+ ouvrir `origines.lecture` pour l'espace), puis le masquage.
   Un relevé `VERDICT=INCOHERENT` signale lecture ou masquage allumés sans v3.

## Retour arrière
Remettre la variable à `false` et déployer (dans l'ordre inverse : masquage, lecture, v3). Les données déjà écrites
(`personnes.origines`, archive) restent ; le site rejoue ses lignes en attente.

Le relevé n'imprime que des booléens et des comptes, jamais une valeur de secret.
