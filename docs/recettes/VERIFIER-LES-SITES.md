# Vérifier les sites des entreprises

## À quoi ça sert
Beaucoup de fiches portent un site deviné. La vérification cherche le SIREN de l'entreprise sur ce site
(accueil ou mentions légales). Preuve trouvée : site « vérifié ». Sinon il reste « non vérifié ». Rien n'est supprimé.

Tout se lance dans GitHub : **Actions → « Entreprises — vérification des sites » → Run workflow**.
Fenêtre : de 08:00 à 19:00, heure de Paris ; en dehors, le lancement est refusé, sauf en mode continu (point 2 bis).

## 1. Essai à blanc de 200
`commande` = `verifier-sites`, `limite` = `200`, `confirmation` vide.
C'est un essai à blanc : les sites sont lus ; aucune fiche ni curseur modifié ; une ligne d'essai au journal des passages.
Lire les compteurs au journal avant tout passage réel.

## 2. Passage réel
Même commande, `confirmation` = `OUI` (exactement). `limite` = `0` pour tout parcourir ; `segment` pour se limiter
à un segment ; `heure` pour s'arrêter avant 19:00. Le passage est détaché : la tâche GitHub se termine en
moins d'une minute, le passage continue. Trois requêtes à la fois par défaut (`concurrence`, de 3 à 24).

## 2 bis. Jour et nuit (mode continu)
`commande` = `verifier-sites`, `continu` = `oui`, `confirmation` = `OUI`, `concurrence` vide (16).
`limite` et `heure` n'ont pas d'effet ; `segment` reste possible. Le passage part du curseur gardé et travaille
jusqu'au bout. Une fiche déjà jugée (même version des règles, même adresse) n'est pas relue, sauf « injoignable »
depuis plus de 30 jours.

- Coupé par une mise en ligne, il reprend seul dans les 5 minutes, au curseur, avec les mêmes options.
- Trois essais de suite sans aucune avancée : il s'arrête et le journal du serveur porte une alerte ; le redemander.
- Il se met en pause un peu avant 15:00 quand l'annuaire officiel doit passer (même verrou), puis reprend seul.
- La sauvegarde et les fusions de nuit ne sont pas retenues : une petite transaction par paquet de 40 fiches,
  attente d'un verrou de 3 secondes au plus, paquet rejoué.
- Pendant ce mode, les autres traitements des sites sont refusés (même verrou) : ne pas les lancer.
- Ne pas lancer de recalcul (`joignabilite`) pendant ce mode : l'atelier le refuse tant que le verrou est tenu.
- `arreter` l'arrête pour de bon : il n'est plus repris. Le redemander pour continuer.

`etat` ajoute : `continu_demande` (1 = en cours), `continu_fiches_vues`, `continu_fiches_restantes`,
`continu_derniere_avancee` (heure de Paris ; 0 = aucune), `continu_termine`, `continu_arret_sur_echecs`.
Le débit : `continu_fiches_par_heure` (moyenne des 30 derniers paquets), `continu_fin_estimee` (heure de Paris,
à ce rythme), `continu_requetes_a_la_fois`, `continu_paliers_descendus`, `continu_delais_depasses` (depuis la
dernière reprise). 0 = pas encore mesuré.

Suivre avec `commande` = `etat` (lecture seule) :
- `reprise possible` : « oui » si un curseur est gardé (du segment saisi, sinon de l'ensemble) ;
- `passage_en_cours` : 1 = une vérification (ou un traitement lourd qui prend son verrou) tourne ;
- `dernier_passage_*` : le dernier passage noté pour « Sites des entreprises » (les autres commandes de sites
  y figurent aussi). `fini` = 0 alors que `passage_en_cours` = 0 : le passage a été coupé ;
  `arrete` = 1 : il a été arrêté proprement (il n'est pas noté « réussi »).

« état inconnu : relancer etat » : la lecture du serveur a échoué, ce qui ne dit rien du passage.
Le journal GitHub ne montre aucun numéro de fiche.

## 2 ter. Débit et frein
- Jamais plus d'une requête à la fois vers un même site, ni plus de deux vers une même adresse de serveur.
- Après chaque paquet, si la charge de la machine dépasse 2 par cœur, ou si plus de 40 % des requêtes ont
  dépassé leur délai, le nombre de requêtes à la fois descend d'un palier (24 → 16 → 8 → 6). Après 10 paquets
  calmes il remonte d'un palier, jamais au-dessus de la demande. S'il doit freiner de nouveau après être
  remonté, il attend 20, puis 40, 80 et 160 paquets calmes : il ne monte et ne descend pas en boucle.
- Aller vite ne change aucun classement : au-delà de 6 à la fois, une requête au délai dépassé est refaite une
  fois, à 6 à la fois, avant de juger le site (« relues au calme » dans les compteurs).
- Une demande continue lancée avant ce réglage (6 à la fois) passe d'elle-même à 16 à sa reprise.

## 3. Reprise
Relancer comme au point 2 : la vérification repart du curseur gardé.
Un **déploiement** recrée le conteneur et coupe le passage : relancer une fois le déploiement fini (le mode
continu, lui, reprend seul).
Seul le lot en cours est à refaire.

## 4. Arrêt
`commande` = `arreter` : le mode continu est clos ; le passage lancé par ce workflow finit son lot, garde son curseur et sort.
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

**Par tranches** (conseillé sur toute la base) : `tranche` = `1/6`, puis `2/6`… jusqu'à `6/6`, à blanc comme avec `OUI`,
l'une après l'autre. Chaque fiche est toujours dans la même tranche. Une mise en ligne coupe la tranche en cours : la
relancer seule, les autres restent acquises. À blanc, additionner les nombres de toutes les tranches ; une tranche
seule n'est jamais un total. Une tranche ne déplace pas la reprise d'un passage entier. Toujours garder le même nombre de tranches.

## À ne pas lancer en même temps
- un déploiement (il coupe le passage) ;
- les autres traitements des sites (recherche de sites, e-mail ou téléphone d'un site vérifié, enrichissement) ;
- `crm:emails:verifier` pendant un recalcul ;
- un second passage : la vérification le refuse (verrou) ; le recalcul est refusé par ce workflow.
