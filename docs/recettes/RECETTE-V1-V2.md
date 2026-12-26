# Recette des versions V1 et V2 (24/12/2026)

> **Passage du 26/12/2026, tête `7cedd3ea` : les quatre défauts bloquants du 25/12 ont disparu, aucun nouveau (§ 9).** Seul « Analyser un site » reste
> impossible à l'écran ; la recette s'écrit et s'essaie sans lui.
>
> **Passage du 25/12/2026, tête `5e41ad14` : quatre défauts bloquants (§ 8).** La collecte des « Sites de commerciaux » ne marche pas, et une
> demande d'accès ou de portabilité est notée « Traitée » sans que la personne puisse recevoir ses données. Les § 1 à 7 datent du 24/12.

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

## 8. Recette par l'écran du 25/12/2026

Tête testée : `main` à `5e41ad14`. Vraie API sous `axion_app`, PostgreSQL 16 (`max_locks_per_transaction=512`, UTF-8), Redis, file d'attente et console
construite, conduits avec Playwright. Aucune réponse simulée. Les réceptions du réseau sont de vrais appels signés. Le site collecté est un faux annuaire
local en HTTPS. Fonctions allumées dans cette base seulement ; sources publiques, IA et courriels simulés ; `ENVOI_REEL_ACTIF=false`.
Les pannes sont vraies : le droit de lire la table est retiré à l'application pendant l'essai.

**19 parcours joués : 16 verts, 3 rouges. 9 parcours non joués (§ 8.4).** « Vert, m3 » : le parcours aboutit, avec le défaut mineur m3.
Cas : N normal, V vide, E erreur de saisie, P panne, R rôle insuffisant, A autre espace, D double clic, B retour arrière, T 390 et 1440 px.

### 8.1 Parcours

| # | Parcours | Résultat | Cas non joués | Preuve |
|---|---|---|---|---|
| 1 | Connexion, refus, déconnexion | vert | P, A | mauvais mot de passe expliqué ; après déconnexion, « Précédent » ramène à `/login` |
| 2 | Collecte d'entreprises : créer, lancer, pause, reprise | vert, m1, m2 | annuler en cours | statuts lus en base ; annuler une collecte finie : 422 expliqué ; lecteur refusé ; B : 404 |
| 3 | Sites : ajouter, recette à l'écran, versions, réglages | vert, m3, m9 | P sur la recette, B | domaine faux 422, déjà pris 409, départ hors du site refusé, pause trop courte refusée |
| 4 | Sites : analyser et essayer une recette | **rouge** B1, B2 | V, P, B | boutons grisés ; lancé par l'API : « Échec », 0 page lue, deux fois |
| 5 | Sites : passage réel, pause, reprise, arrêt | **rouge** B1, B2 | V, E, P, B | refusé à l'écran. Avec la lecture contournée dans la pile d'essai : 8 fiches créées, un seul passage au double clic |
| 6 | Prospects : recherche, correction, opposition, rattachement | vert, m4, m5, m6 | aucun | numéro faux 422 ; saisie concurrente 409 ; opposition écrite une fois ; fiche de B refusée |
| 7 | Médias, journalistes, envois presse | vert, m7 | E, B | échange écrit une seule fois au double clic, relu dans « Envois et retombées » |
| 8 | Segments d'entreprises et de contacts | vert, m8 | E | 16 membres ; segment « appel » : 10 joignables, l'opposé exclu ; une personne opposée reste membre mais n'est jamais destinataire |
| 9 | Listes et import de fichier | vert, m8 | B | 2 rapprochées, 2 rejetées avec leur ligne ; aucune fiche de B ajoutée |
| 10 | Réseau : réceptions signées (apporteur, déclaration, contact) | vert | P | signature fausse et rejeu 401 ; IBAN, note, attestation absente 422 ; éteint 404 |
| 11 | Contacts à valider : créer, compléter, corriger, refuser, lot, annuler | vert | aucun | lot de 4 validé puis annulé (8 fiches en corbeille) ; double clic : une seule fiche |
| 12 | Apporteurs sous contrat | vert | E, D | liste et fiche ; administrateur et B : refus expliqué |
| 13 | Opposition, par demande et par canal | vert, m1 | A, B | tous les canaux « Opposé » ; opposition arrivée pendant une validation : transmission écartée, 0 contact créé ; renvoi : écarté |
| 14 | Effacement | vert, m1 | A, B | fiche à l'écart, opposition écrite dans les deux univers, rien de supprimé, sortie du segment et de l'export |
| 15 | Accès et portabilité | **rouge** B3, B4 | A, B | statut « Traitée », lien jamais montré ; le lien rendu par le serveur répond 404 |
| 16 | Contacts : ajout, import, corbeille, note, téléphone à l'écart | vert, m8 | B | adresse opposée jamais importée ; retirée puis restaurée |
| 17 | Exports CSV (entreprises, médias) | vert | V, P, R, A, B | 64 lignes ; une personne opposée et une effacée, présentes avant, n'y sont plus après |
| 18 | Journal des actions et journal du CRM | vert, m7, m9 | B | chaîne relue ; une ligne falsifiée dans la base d'essai est détectée ; opérateur 403 ; B ne voit que lui |
| 19 | Doublons, propositions, tâche, événement | vert | E, P, A, B | fusion puis annulation : les deux fiches reviennent ; proposition acceptée une seule fois |

Balayage : 37 écrans garnis en 390 et 1440 px, aucun débordement, aucun bouton coupé, aucune réponse 5xx.

### 8.2 Défauts BLOQUANTS (chacun reproduit au moins deux fois)

- **B1. Le moteur de collecte lit toutes les pages vides.** `app/Crm/Collecte/Moteur/Transport.php:139` libère le tampon avant la lecture du corps, plus bas dans la
  même fonction. Le `robots.txt` est lu vide lui aussi : ses interdictions ne sont donc pas vues. Les tests ne le voient pas, car `Http::fake` n'écrit pas dans ce tampon.
  Revoir : site avec un plan de 8 pages, recette juste, `POST /collecte/sites/{id}/passages` en `essai` : « Échec », 0 page. Tampon gardé jusqu'à la lecture : 5 pages, « Réussi ».
- **B2. À l'écran, un site ne peut être ni essayé ni rendu actif.** « Analyser », « Essayer » et « Créer avec Claude » sont grisés par deux constantes
  (`features/collecte/sites/api.ts:43` et `:46`) qui disent le moteur absent ; il est dans `main`. Aucun bouton ne passe un site de « Brouillon » à « Actif ».
  Revoir : Sites de commerciaux, Ajouter un site, l'ouvrir, onglet Essai (grisé), puis « Lancer en réel » : « le site n'est pas actif ».
- **B3. Le lien d'accès ou de portabilité n'est montré nulle part.** Le serveur le rend une seule fois ; `RgpdRequestsPage.tsx` l'ignore et dit « Requête traitée ».
  Revoir : Demandes RGPD, Nouvelle requête, « Portabilité », Créer, Traiter, Marquer comme traitée.
- **B4. Ce lien répond 404 sous le rôle applicatif.** `GdprPortabilityService::retrieve()` cherche la demande sans espace courant : le cloisonnement la cache.
  4 liens valides sur 4 en 404 sous `axion_app` ; les mêmes s'ouvrent sous le rôle propriétaire. Aucune donnée n'est exposée.

### 8.3 Défauts MINEURS

- **m1. Un double clic crée deux objets** : « Créer et lancer » lance deux collectes, « Créer en brouillon » en crée deux, « Créer » enregistre deux demandes RGPD.
- **m2. Assistant de collecte** : « Précédent » du navigateur fait perdre la saisie, sans avertissement.
- **m3. Recette** : un double clic sur « Enregistrer une nouvelle version » crée deux versions identiques.
- **m4. Prospect, double clic sur « Enregistrer la correction »** : c'est enregistré, mais l'écran dit « modifiée par quelqu'un d'autre ».
- **m5. Prospects, recherche sans résultat** : « Aucun prospect pour l'instant » au lieu de « rien ne correspond ».
- **m6. Prospects** : l'export existe côté serveur, aucun bouton ne le propose.
- **m7. Panne dite comme une liste vide** : « Aucun média pour l'instant » et « Aucun journal d'audit », sans alerte ni « Réessayer ».
- **m8. Double clic, compte rendu faux** : import de contacts « 0 fiche créée » (1 créée), import dans une liste « Ajoutées : 0 » (1 ajoutée), segment de contacts « non créé » (créé).
- **m9. Codes techniques à l'écran** : auteur d'une version et « par : » du journal en identifiant ; `liste_manuelle.creee`, `audience.refreshed`.

Points du § 4 revus : D3, D4 et D5 sont toujours là ; D2 l'est pour les événements.

### 8.4 Non joués, et pourquoi

1. Transmissions du CRM vers le site : aucun site d'essai monté pour les recevoir.
2. Indicateurs du réseau et segment d'apporteurs calculé : le corps d'essai a été refusé (422), non repris ; seuls les critères ont été vus.
3. Candidats : écran vu vide, aucune donnée semée.
4. Personnes à rattacher : écran vu vide, aucune donnée semée.
5. Prospects « Informations à vérifier » : vu vide et en panne, aucune proposition semée.
6. Création et réparation d'une recette avec Claude : appel payant.
7. Fond de la carte de France : fichier servi par le serveur web, absent du dépôt. Les chiffres de l'écran sont lus.
8. Courriels, lien magique reçu, double authentification : rien ne part.
9. Collectes planifiées et passages automatiques : éteints par défaut.

### 8.5 Rejouer

`frontend/tests/e2e/recette-pile-v1-v2.spec.ts` (25 s) joue connexion, liste, opposition, journal, rôles et 390 / 1440 px contre une vraie pile locale. Il faut
les espaces `axion-ia` et un second, les comptes fictifs `proprietaire`, `operateur`, `lecteur` et `proprietaire-b` en `@exemple.test`, et l'entreprise
« Société Fictive A07 ». La CI ne le joue pas (elle ne monte pas la pile) ; elle joue `demo/dm6-recette-v1-v2.spec.ts` (7 s).

## 9. Recette par l'écran du 26/12/2026

Tête testée : `main` à `7cedd3ea`. Même montage qu'au § 8 (`axion_app`, `max_locks_per_transaction=512`, file d'attente, console construite, Playwright), dans un
espace réseau **fermé** : aucune sortie possible. Le faux annuaire HTTPS, le faux site qui reçoit les transmissions, le faux Claude et la boîte aux lettres
sont locaux et inventés. `ENVOI_REEL_ACTIF=false`. Les pannes sont vraies : le droit de lire ou d'écrire la table est retiré pendant l'essai.
Chaque parcours est joué deux fois, à 1440 puis à 390 px. Aucun débordement de page.

### 9.1 Parcours rouges du 25/12, rejoués en entier

| # | Parcours | Résultat | Preuve |
|---|---|---|---|
| 4 | Essayer une recette de site | **vert** | recette écrite à l'écran ; essai « Réussi · 4 fiches lues » ; la page interdite par `robots.txt` n'est jamais demandée ; aucune fiche enregistrée ; double clic : un essai |
| 4 | Analyser un site | **rouge**, non bloquant (n1) | bouton grisé ; la route du serveur, elle, répond |
| 5 | Passage réel, pause, reprise, arrêt | **vert**, n2 à n5 | refusé avant activation ; double clic : un passage ; pause gardée après rechargement ; la reprise poursuit le même passage : 11 fiches sur 12, la 12e étant interdite ; arrêt écrit |
| 15 | Accès et portabilité | **vert**, n6 | lien montré et copié ; `gdpr-export.json` téléchargé sans session, avec la seule personne demandée ; nouveau lien : l'ancien rend 404 ; expiré ou faux : 404 |

Cas joués sur ces trois parcours :

- **Vide** : site sans recette, sans essai ; personne inconnue (dossier vide, n6). **Adresse partagée par deux personnes** : l'écran fait choisir, l'autre n'est pas dans le fichier.
- **Panne** : dite partout avec « Réessayer » ou un message ; une demande dont le dossier échoue reste « En attente », jamais « Traitée ».
- **Site qui tombe, `robots.txt` qui interdit tout, page refaite** : passage en « Échec », rien d'enregistré.
- **Retour arrière** : l'état est relu ; le lien du dossier n'est pas réaffiché.
- **Droits** : administrateur et opérateur essaient, mettent en pause et arrêtent, mais ne lancent ni ne reprennent un passage réel (403) ; lecteur : tout est
  refusé (403). Les demandes RGPD ne se traitent que par le propriétaire ; opérateur et lecteur voient l'adresse masquée.
- **Autre espace** : 404 partout, rien de montré.

### 9.2 Les neuf parcours non joués du § 8.4

| # | Parcours | Résultat | Preuve, ou ce qui manque |
|---|---|---|---|
| 1 | Transmissions du CRM vers le site | **vert** | opposition posée à l'écran, reçue par le faux site, signature juste ; site fermé (503) : gardée sans perdre d'essai, puis envoyée une seule fois |
| 2 | Indicateurs du réseau et segment d'apporteurs | **vert**, n7 | trois apporteurs reçus ; département et chiffre d'affaires sur une période : comptes justes ; contrat terminé jamais compté ; IBAN 422, signature fausse 401 |
| 3 | Candidats | **vert** | 60 candidats, la suite sans doublon, onglets, recherche, fiche ; comptes sans accès à cette base : 403 |
| 4 | Personnes à rattacher | **vert**, n8 | rattachée : une seule fiche personne ; écartée avec motif, rien d'effacé ; lecteur 403, autre espace 404 |
| 5 | Prospects « Informations à vérifier » | **vert** | numéros changés sur le faux site : garder, remplacer, plus tard, fusionner ; aucune fiche effacée ; lecteur 403, autre espace 404 |
| 6 | Recette avec Claude : réparer | **vert**, n9 | contre un faux Claude local : proposition, essai, validation. La qualité des réponses du vrai Claude n'est pas mesurée |
| 6 | Recette avec Claude : créer | **non joué** | bouton grisé dans l'écran, même cause que n1 |
| 7 | Carte de France | **vert** avec un fond inventé | couleurs, survol, clic, chiffres du département. Le vrai fond `departements.geojson` manque : il n'est pas dans le dépôt |
| 8 | Courriels, lien magique, double authentification | **vert**, n10 | invitation et mot de passe oublié reçus dans la boîte locale ; lien magique lu au journal local, utilisable une fois ; double authentification activée, code demandé à la connexion. Non joués : un vrai téléphone, une vraie boîte |
| 9 | Collectes planifiées, passages automatiques | **vert** | rien avant l'heure, un seul départ ; date dépassée de 3 jours : en pause, avec son motif ; sites actifs lus une fois par jour. Les commandes du planificateur sont lancées à la main |

### 9.3 Défauts BLOQUANTS

Aucun. B1, B2, B3 et B4 ont disparu, chacun vérifié deux fois. B2 garde un reste, non bloquant : n1.

### 9.4 Défauts mineurs du § 8.3 et points du § 4

| Défaut | Le 26/12 |
|---|---|
| m1 double clic : deux collectes, deux brouillons, deux demandes RGPD | disparu |
| m2 assistant : saisie perdue par « Précédent » | disparu : l'écran demande avant |
| m3 double clic : deux versions de recette | disparu |
| m4 correction d'un prospect : « modifiée par quelqu'un d'autre » | disparu |
| m5 recherche de prospects sans résultat | disparu |
| m6 export des prospects sans bouton | disparu : fichier CSV téléchargé |
| m7 panne dite comme une liste vide (médias, journal d'audit) | disparu |
| m8 double clic, compte rendu faux (import, liste, segment) | disparu ; « Segment créé. » s'affiche deux fois pour un seul segment |
| m9 codes techniques | **en partie** : le journal du CRM est lisible ; l'auteur d'une version de recette est toujours un identifiant |
| D2 panne sans « Réessayer » | **encore là** : événements, fédérations, envois presse |
| D3 opposition d'un journaliste sans bouton | **encore là** |
| D4 « Collectes GitHub » demande un rôle à un propriétaire | **encore là** |
| D5 critères affichés en code | **encore là** : `prospection_status in [1]` |

### 9.5 Défauts MINEURS nouveaux

- **n1. « Analyser le site » et « Créer avec Claude » grisés.** Sites de commerciaux, Ajouter un site. Attendu : l'analyse se lance. Obtenu : grisé, avec un motif qui cite
  la « PR #872 ». Appelée directement, l'analyse répond 200. Fichier : `features/collecte/sites/api.ts`, `ASSISTANCE_DISPONIBLE`.
- **n2. La liste des passages ne se met pas à jour.** Un passage fini reste « En cours » jusqu'au rechargement. Fichier : `features/collecte/PassagesPage.tsx` (l'onglet Essai, lui, se relit).
- **n3. « Pause » et « Arrêter » n'arrêtent pas la lecture tout de suite.** L'écran dit « Passage mis en pause », puis « Passage arrêté » ; le site est encore lu jusqu'à la fin de
  la tranche (50 fiches, environ 2 min 30 au rythme par défaut), et ces fiches sont jetées. L'écran promet pourtant de ne « rien perdre de ce qui a déjà été lu ». Fichier : `app/Jobs/PassageRecetteJob.php`.
- **n4. Double clic sur « Arrêter »** : l'arrêt est fait, mais l'écran peut dire « Action refusée : le passage est « arrete_manuel » : arret impossible » (1 fois sur 2).
  Fichiers : `PassagesPage.tsx`, `CollectePassagesController.php`.
- **n5. Un échec ne dit pas pourquoi.** Site en panne, `robots.txt` qui interdit tout, page refaite : même texte, « Échec (fiches disparues non signalées : lecture incomplète) » ;
  à l'essai, « Échec · 0 fiche lue ». Fichiers : `PassageRecetteJob.php`, `EssaiRecetteJob.php`, `features/collecte/motifs.ts`.
- **n6. Dossier vide annoncé comme prêt.** Accès demandé par une adresse inconnue : « Le dossier est prêt », sans dire qu'aucune donnée n'a été trouvée. Fichier : `features/rgpd/DossierRemis.tsx`.
- **n7. Segment d'apporteurs, département inexistant** (« 99Z ») : « 0 apporteur » au lieu de « ce département n'existe pas ». Fichier : `features/audiences/apporteurs/criteres.ts`.
- **n8. Double clic sur « Rattacher », ou sur l'invitation d'un compte** : c'est fait une fois, mais une erreur s'affiche à côté du succès (« déjà rattaché », « adresse déjà
  utilisée »). Fichiers : `crm-console/ArbitragePage.tsx`, `users/UsersPage.tsx`.
- **n9. Double clic sur « Réparer avec Claude » : deux appels payants**, deux propositions (1 fois sur 2 ; l'autre fois, un refus s'affiche alors que la proposition est faite). La dépense
  est écrite en « micro-unités ». Éteint par défaut. Fichier : `features/collecte/sites/ReparationClaude.tsx`.
- **n10. « Lien envoyé » alors que rien ne part.** Avec `MOCK_MAIL=false` et `MOCK_MODE=true`, invitations et mots de passe oubliés partent, le lien magique non. Fichier : `app/Services/Auth/MagicLinkService.php`.
- **n11. Jours de lecture d'un site non réglables à l'écran.** Un samedi, l'essai est refusé pour « ses jours autorisés », qu'aucun champ ne montre ni ne change. Fichier : `SiteDetailPage.tsx`.
- **n12. Mots techniques** : « Il vous manque la permission scraping.config. », « decouverte.depart : … », état « brouillon » d'une version en service.

Deux réglages touchant à la confidentialité, sans effet dans la configuration par défaut, sont signalés à part au responsable du projet.

### 9.6 Non vérifié

- Vrai Claude, vrai site, vrais courriels, vrai fond de carte, vrai téléphone : interdits ou absents.
- Les 16 parcours verts du § 8.1 ne sont pas rejoués en entier ; seuls leurs défauts mineurs le sont.
- Recettes à navigateur, tranche de plus de 50 fiches, plafond du jour atteint, réseau coupé pendant un geste.
- Fusion de prospects : jouée une seule fois, à 1440 px.

### 9.7 Rejouer

Comme au § 8.5. La suite `recette-pile-v1-v2.spec.ts` compte un essai de plus (accès : lien, fichier, ancien lien fermé) : 8 verts, deux fois de suite, en 35 s. Poser
`AUDIT_HASH_CHAIN_SECRET` **avant** de semer la base : sans lui, l'essai du journal rougit. Le faux site doit répondre sur une adresse que la garde des adresses internes
accepte (ici `192.0.2.10`, posée sur la boucle locale). Hors des jours ouvrés, changer `collecte_sites.jours` en base (n11).
