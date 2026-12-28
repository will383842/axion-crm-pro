# Vérifier les sites des entreprises

## À quoi ça sert
Beaucoup de fiches portent un site deviné. La vérification cherche le SIREN de l'entreprise sur ce site
(accueil ou mentions légales). Preuve trouvée : site « vérifié ». Sinon il reste « non vérifié ». Rien n'est supprimé.

Tout se lance dans GitHub : **Actions → « Entreprises — vérification des sites » → Run workflow**.
Fenêtre : de 08:00 à 19:00, heure de Paris ; en dehors, le lancement est refusé.

## 1. Essai à blanc de 200
`commande` = `verifier-sites`, `limite` = `200`, `confirmation` vide.
C'est un essai à blanc : les sites sont lus ; aucune fiche ni curseur modifié ; une ligne d'essai au journal des passages.
Lire les compteurs au journal avant tout passage réel.

## 2. Passage réel
Même commande, `confirmation` = `OUI` (exactement). `limite` = `0` pour tout parcourir ; `segment` pour se limiter
à un segment ; `heure` pour s'arrêter avant 19:00. Le passage est détaché : la tâche GitHub se termine en
moins d'une minute, le passage continue. Trois requêtes à la fois, non réglable.

Suivre avec `commande` = `etat` (lecture seule) :
- `reprise possible` : « oui » si un curseur est gardé (du segment saisi, sinon de l'ensemble) ;
- `passage_en_cours` : 1 = une vérification (ou un traitement lourd qui prend son verrou) tourne ;
- `dernier_passage_*` : le dernier passage noté pour « Sites des entreprises » (les autres commandes de sites
  y figurent aussi). `fini` = 0 alors que `passage_en_cours` = 0 : le passage a été coupé ;
  `arrete` = 1 : il a été arrêté proprement (il n'est pas noté « réussi »).

« état inconnu : relancer etat » : la lecture du serveur a échoué, ce qui ne dit rien du passage.
Le journal GitHub ne montre aucun numéro de fiche.

## 3. Reprise
Relancer comme au point 2 : la vérification repart du curseur gardé.
Un **déploiement** recrée le conteneur et coupe le passage : relancer une fois le déploiement fini.
Seul le lot en cours est à refaire.

## 4. Arrêt
`commande` = `arreter` : le passage lancé par ce workflow finit son lot, garde son curseur et sort.
Vérifier ensuite avec `etat`. Un passage lancé à la main sur le serveur n'est pas touché.

## 5. Recalcul ensuite
La vérification recalcule au fil de l'eau la joignabilité des fiches qu'elle vérifie. Le recalcul général qui
suit reste conseillé (il rattrape un recalcul en panne ou plafonné), mais n'est plus indispensable.
Quand la vérification est finie : `commande` = `joignabilite`, d'abord sans confirmation (à blanc, au premier
plan), puis avec `OUI` (détaché). `limite`, `segment` et `heure` n'ont pas d'effet sur le recalcul.
Compter plusieurs heures sur toute la base. Un lot qui bute sur un verrou est rejoué seul (compteur
`lots_rejoues`). S'il est coupé, le relancer avec `OUI` : il repart de son dernier lot s'il date de moins de
24 heures, sinon du début, sans réécrire ce qui n'a pas changé.
Après un recalcul INTERROMPU depuis moins de 24 heures, un nouveau lancement ne repasse donc pas sur le début :
pour repartir de zéro, attendre ce délai, ou laisser finir puis relancer.

## À ne pas lancer en même temps
- un déploiement (il coupe le passage) ;
- les autres traitements des sites (recherche de sites, e-mail ou téléphone d'un site vérifié, enrichissement) ;
- `crm:emails:verifier` pendant un recalcul ;
- un second passage : la vérification le refuse (verrou) ; le recalcul est refusé par ce workflow.
