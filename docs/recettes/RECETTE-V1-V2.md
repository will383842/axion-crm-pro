# Recette des versions V1 et V2 (24/12/2026)

Base jouée à l'écran : `main` à `9f30779a`. Vraie application montée en local : API Laravel sous le rôle applicatif `axion_app` (cloisonnement par ligne actif),
PostgreSQL 16 (grappes neuves), Redis, interface construite, pilotée à l'écran avec Playwright. Données fictives, trois espaces (A, B, vide),
un compte par rôle. Collectes et courriels simulés ; `ENVOI_REEL_ACTIF` est resté faux ; le serveur n'avait aucun accès au réseau.
Aucun interrupteur du dépôt n'a changé : la console suit le réglage local déjà écrit dans `docker-compose.local.yml`.

**Conclusion : les flux V1 et V2 se jouent de bout en bout. Aucun défaut bloquant.** Un défaut grave, six moyens et un mineur sont corrigés ici ;
dix points sont décrits ; D1 (moyen, annuler une fusion à l'écran), D6 et D10 ont été corrigés depuis.

## 1. Flux joués

« Preuve » : ce qui a été lu à l'écran, dans la réponse ou compté en base.

| # | Flux | Résultat | Preuve | Défaut |
|---|---|---|---|---|
| 1 | Connexion, refus, déconnexion | ok | au clavier seul, 360 px ; mauvais mot de passe expliqué ; sans session, retour à `/login` | non |
| 2 | Menu et recherche | ok | menu à 360 px et recherche `Ctrl K` : Échap ferme ; une entreprise trouvée | non |
| 3 | Tableau de bord | ok | chiffres, « Ma journée », base vide expliquée ; panne : « Chiffre indisponible » | non |
| 4 | Entreprises : liste, filtres, fiche | ok après correctif | 66 fiches, filtres, fiche complète | C4, C8 |
| 5 | Contacts : ajout, modification, corbeille | ok après correctif | créée, modifiée, retirée, restaurée, lu en base ; adresse opposée refusée (422) | C5 |
| 6 | Import de contacts | ok | contrôle sans écriture, puis 2 créées, 2 refusées avec leur motif | non |
| 7 | File d'appels : appel, rappel, note | ok | note écrite ; numéro opposé : appel et rappel refusés (409), note permise | non |
| 8 | Mes tâches | ok après correctif | tâche du 10/02 ajoutée, visible dans « Plus tard », cochée, relue après rechargement | C6 |
| 9 | Affaires (opportunités) | ok | déplacée en « Devis », lu en base ; « Perdu » exige une raison ; Annuler n'écrit rien | non |
| 10 | Segments : constructeur, membres, aperçu | ok après correctif | segment créé avec ses critères ; puces au clavier | C5, D5 |
| 11 | Listes et étiquettes | ok après correctif | liste créée, relue ; fiche de l'espace B refusée (« introuvable ») | C7 |
| 12 | Doublons : fusion, écart, annulation | ok, sauf écran d'annulation | SIREN différents : refus expliqué ; fusion : 1 fiche en corbeille, personne rattachée ; annulée par commande, tout revient | **D1** |
| 13 | Carte de France | ok après correctif | « Prochaine zone conseillée : département 91 » ; un clic sélectionne, ne lance rien | C1 |
| 14 | Collecte : systèmes, passages, sites, collectes | ok | site ajouté en « brouillon », rien n'est lu ; aucun passage lancé | D4 |
| 15 | Médias, podcasts, journalistes | ok après correctif | 5 types dont podcast ; échange consigné et relu | C3, C5, D3 |
| 16 | Envois presse, événements, fédérations | ok après correctif | participation enregistrée | C3, C7, D2 |
| 17 | Demandes RGPD | ok après correctif | 60 demandes, 3 pages ; suppression traitée : statut « Traitée », deux oppositions, fiche gardée, rien d'effacé | **C2**, C7 |
| 18 | Oppositions par canal | ok | téléphone à l'écart : appel et SMS fermés, e-mail ouvert ; prospect opposé à l'appel : 29 au lieu de 30 dans le segment « appel », 30 en SMS | non |
| 19 | Prospects apporteurs | ok après correctif | liste, fiche, opposition définitive confirmée | C7 |
| 20 | Apporteurs sous contrat | ok après correctif | liste et fiche, en lecture | C7, D8 |
| 21 | Réglages, secteurs, utilisateurs | ok après correctif | secteur ajouté puis désactivé, toujours listé ; compte invité créé | C7, D6 |
| 22 | Rôles | ok | matrice du § 2 | non |
| 23 | Cloisonnement entre A et B | ok | matrice du § 2 | non |

Transversal, sur 63 écrans :

- **1280 et 360 px** : aucun débordement de page. Colonnes ou boutons coupés sur 6 écrans : corrigés (C5, C7).
- **axe** (WCAG 2.1 A et AA) : aucune violation, aux deux largeurs.
- **Requêtes** : aucune réponse 5xx pendant la navigation ; aucune requête hors de l'origine. En forçant de faux identifiants : C8.
- **Panne simulée** (toutes les lectures en 500) : dite partout, sauf C2 et C3 (corrigés) et D2 (dite, mais sans alerte ni « Réessayer »).
- **Espace vide** : chaque liste dit qu'elle est vide et quoi faire.

## 2. Droits et cloisonnement

Mesuré sur toutes les routes V1-V2 (hors `envoi` et authentification), sous le rôle applicatif.

| Essai | Résultat |
|---|---|
| Lecteur, toutes les écritures | refusées (403, ou 404 si l'objet n'existe pas) ; seule sa propre cloche reste modifiable |
| Propriétaire de B sur les identifiants de A | 404 partout, corps valides compris ; rien n'est lu ni écrit |
| B ajoute à sa liste une fiche de A | 0 ajoutée, « introuvable » |
| Lecteur, écrans réservés | refus expliqué, jamais une liste vide |

## 3. Défauts corrigés dans cette PR (test rouge d'abord)

| # | Gravité | Défaut | Correctif |
|---|---|---|---|
| C1 | Moyen | La prochaine zone conseillée était toujours « indisponible » : la requête échouait à chaque appel. Une fois lue, elle ignorait la Corse, l'outre-mer et la pause posée par un lancement | `ZoneRotator` : le département le moins couvert, mêmes départements que la carte, pause respectée |
| C2 | Grave | Demandes RGPD : 25 lignes au plus, filtre fait sur ces 25 lignes, lecture ratée affichée « Aucune demande », type en anglais | `RgpdRequestsPage` : pages, filtre du serveur, alerte, type traduit ; pagination gardée en cas de panne, ordre fixe à date égale |
| C3 | Moyen | Média, journaliste, fédération, événement : une panne ou un refus annoncé « introuvable ou supprimé » | « introuvable » réservé au vrai 404 |
| C4 | Mineur | Fiche entreprise : « Exporter » et le menu « Plus d'actions » ne faisaient rien | retirés |
| C5 | Moyen | Contacts, journalistes, segments : vue vide sans explication ; recherche de 44 px à 360 px ; puces choisies dites par la seule couleur | explication et bouton de sortie, retour à la ligne, `aria-pressed` et groupes nommés |
| C6 | Moyen | Une tâche prévue après dimanche n'apparaissait nulle part, et l'écran disait « Toutes vos tâches sont faites » | groupe « Plus tard » |
| C7 | Moyen | À 360 px, filtres RGPD, boutons des secteurs et colonnes de trois tableaux (listes, envois presse, prospects) hors de portée ; apporteurs : tableau vide pendant la lecture | retour à la ligne, défilement au clavier, chargement dit |
| C8 | Moyen | Une adresse mal recopiée (`/companies/abc`) rendait 500 : « Le serveur est en panne » | 404, seulement si la valeur refusée vient de l'adresse ; numéros bornés à 18 chiffres ; caractère nul refusé à l'entrée |

## 4. Points décrits, non corrigés

- **D1. Corrigé ensuite : une fusion s'annule à l'écran.** « Doublons à vérifier » liste les 20 dernières fusions encore annulables, au seul compte qui peut
  supprimer. La fenêtre de confirmation dit ce qui revient et ce qui ne revient pas, d'après un essai à blanc du serveur. Un refus reçu depuis la fusion, même
  sous une adresse corrigée ou plus haut dans une chaîne de fusions, suit la personne qui revient. Les fusions plus anciennes : `php artisan crm:doublons:fusionner --annuler=<n°> --workspace=<espace>`.
- **D2. Mineur : panne dite sans alerte ni « Réessayer ».** `EvenementsPage.tsx:311` et `:387`, `FederationsPage.tsx:233`, `EnvoisPressePage.tsx:156`. Proposé : `QueryErrorState`.
- **D3. Mineur : l'opposition d'un journaliste n'a pas de bouton.** La route `POST /journalists/{id}/opt-out` existe, aucun écran ne l'appelle. Proposé : un bouton
  confirmé dans `JournalistDetailPage.tsx`.
- **D4. Mineur : « Collectes GitHub » demande un rôle à un propriétaire.** Hors de l'espace de prospection, le refus dit « demandez le rôle manquant »
  (`CollectesGithub.tsx:147`). Proposé : ne pas montrer ce bloc, ou dire « réservé à l'espace de prospection ».
- **D5. Mineur : critères affichés en code** (`department_code in [1]`) dans l'aperçu d'un segment, `AudienceBuilderPage.tsx:824`. Proposé : réutiliser `criteres-lisibles.ts`.
- **D6. Corrigé ensuite : les réglages d'IA communs** ne se modifient que par le propriétaire de l'espace principal ; l'écran « Moteurs d'IA » les montre et dit
  pourquoi ils sont en lecture seule. Un espace ne peut plus perdre son dernier propriétaire : le serveur refuse le geste et dit quoi faire.
- **D7. Mineur : quatre tests ont besoin du réseau.** `GardesAuthentificationAgent35Test` (F35-005, F35-006) interroge le vrai service de mots de passe compromis ; sans
  réseau, il rougit. Proposé : simuler la réponse, comme dans les autres tests.
- **D8. Lecture des apporteurs selon l'espace** : corrigé par #1155, dans `main` depuis.
- **D9. Exports et valeurs opposées** : traité par #1159, non touché ici.
- **D10. Corrigé ensuite : les cinq routes d'`envoi/`** bornent leur numéro ; la garde de C8 couvre désormais toutes les routes.

## 5. Écrans non atteints, et pourquoi

| Écran | Raison |
|---|---|
| Vivier de candidats | compte sans accès à cet espace : refus expliqué ; les listes de candidats ne sont pas jouées |
| Origines | module éteint par défaut : « pas disponible » |
| File LinkedIn, désinscriptions, tout l'Envoi | produit non actif sur l'espace ; couvert par `RECETTE-V3-V4.md` |
| Recettes de collecte assistées, propositions de champs, arbitrage | écrans vus vides : aucune donnée à décider |
| Vues sur une base de plusieurs millions de fiches | base locale de 75 fiches : les durées ne sont pas mesurées |

## 6. Ce qui exige la vraie console

1. La durée de « Prochaine zone conseillée » sur la vraie matrice (environ un million de cellules).
2. La réception des courriels : invitation, mot de passe oublié. En local, l'écran dit « l'invitation vient de partir » alors que rien ne part.
3. La double authentification sur un vrai téléphone, et les écrans sur un vrai mobile.
4. Une collecte réelle sur un petit département, après accord : volume, pause de 24 heures, zone suivante.
5. Les demandes RGPD déjà reçues : vérifier que celles au-delà de la 25e ont bien été traitées.

## 7. Non testé

- Collecte réelle, courriels réels, appels à une IA, volume réel : interdits ou sans réseau.
- Double authentification à l'écran (comptes de recette sans elle ; jouée dans la recette V3-V4), lien magique, mot de passe oublié.
- Fusion de deux personnes, import de listes, export de fichiers relus ligne à ligne.
- Firefox, WebKit, lecteur d'écran.
