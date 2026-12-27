# Recette finale des versions V1 et V2 (27/12/2026)

Tête testée : `main` à `4666f50d42`. Testeur indépendant : aucun de ces écrans n'a été écrit ni corrigé ici.

**Conclusion**

- **V1 : production ready, oui sauf** les défauts F1 à F4, F6, F7 et F9, tous gênants, et les points du § 5 qui demandent la vraie production.
- **V2 : production ready, oui sauf** les défauts F1, F3, F5 et F8, tous gênants, et la réception des apporteurs, qui n'a pas été jouée (module éteint).
- **Aucun défaut bloquant.** Les corrections du 27/12 tiennent à l'écran ; deux restent partielles : saisie non enregistrée (F1) et joignabilité (F2, F9).

Les numéros V1 et V2 suivent les lots cités dans le code. V2 : prospects, segments, secteurs, médias, réseau des apporteurs. V1 : le reste.

## 1. Montage

- Vraie API sous le rôle `axion_app` (cloisonnement par ligne actif), PostgreSQL 16, Redis, file d'attente, console construite, Chromium piloté par Playwright.
- Données inventées : deux espaces, 130 entreprises, 240 contacts environ, 64 médias, 36 journalistes, 60 prospects, 30 apporteurs. Puis 200 000 entreprises pour les durées.
- Réseau **fermé** : seule la boucle locale existe. `ENVOI_REEL_ACTIF=false`, collecte réelle éteinte, courriels et sources simulés. Rien n'est parti.
- Rôles : « collaborateur » est le rôle Opérateur. Scripts et mode d'emploi : `essais-finale-v1-v2/`.
- « 2 largeurs » : joué à 1440 et à 390 px.

## 2. Parcours

| Parcours | Rôle | Résultat | Preuve |
|---|---|---|---|
| Ouvrir 49 écrans, 2 largeurs | propriétaire, collaborateur, lecteur | ok | 294 ouvertures : aucun débordement, aucune requête extérieure, aucune erreur du serveur sauf 503 « Module éteint », dit à l'écran ; axe : 0 violation (propriétaire) |
| Connexion, refus, retour à l'écran demandé, déconnexion | tous | ok, 2 largeurs | mauvais mot de passe expliqué ; `/settings` rouvert après connexion ; « Précédent » après déconnexion reste à `/login` ; `/login` déjà connecté mène à l'accueil |
| Entreprises : recherche, filtres, pages | propriétaire, 2ᵉ page et retour aussi en collaborateur | ok | 17, puis 6, puis 1 fiche : égal à la base ; filtre gardé au rechargement ; retour de fiche à la page 2 ; export de 130 lignes |
| Entreprises, 200 000 fiches | propriétaire | ok | liste, filtres, pages, recherche : moins de 0,7 s à l'écran |
| Contacts : recherche, onglets, pages | les trois | **partiel** | par SIREN et par nom de famille : ok ; F3 et F4 |
| Contacts : ajout, import, corbeille, retour | propriétaire | ok | import : 1 créée, 2 refusées, dont une adresse opposée ; 1 000 lignes en 19 s ; 3 000 lignes refusées avec la limite écrite |
| Fiche personne : note, rappel, modification | propriétaire ; note en collaborateur | ok, 2 largeurs | double clic : une seule note ; rappel retrouvé dans « Mes tâches » |
| Fiche personne après un STOP par téléphone (bilan § 4, point 6) | propriétaire | ok, 2 largeurs | « Ne pas appeler », SMS opposé, « Noter un appel » retiré |
| Fiche entreprise, « Créer une affaire » (point 2) | collaborateur | ok | une seule affaire au double clic, retrouvée dans Affaires |
| Tâches | propriétaire, collaborateur | ok | ajoutée, cochée, relue |
| Doublons : fusionner puis annuler (point 11) | propriétaire | ok | 1 fiche en corbeille, personne rattachée ; annulée : tout revient ; SIREN différents : refus expliqué |
| Listes : créer, ajouter, retirer, corbeille, restaurer | propriétaire, collaborateur (sans corbeille) | ok, 2 largeurs | relu en base |
| Segments d'entreprises : critères, aperçu, création | propriétaire | ok | 17 entreprises, 33 membres écrits ; adresses non vérifiées exclues, motif et nombre affichés |
| Segment de contacts | propriétaire | ok | 52 joignables, 3 exclus ; double clic : un message (réserve m8 bis levée) |
| Secteurs : ajouter, désactiver, réactiver, renommer | propriétaire | **partiel** | la liste suit, les filtres non : F5 |
| Médias : recherche, type, département, fiche, échange | les trois ; échange en propriétaire et collaborateur | ok | égal à la base ; échange écrit une fois, relu dans « Communiqués envoyés » |
| Journalistes : liste, recherche | les trois | **partiel** | nom de famille ok ; F3 |
| Prospects apporteurs : pages, correction, opposition, rattachement | propriétaire, collaborateur | ok, 2 largeurs | 60 fiches sur deux pages ; numéro faux refusé ; F8 |
| Réseau : apporteurs sous contrat | propriétaire | ok, 2 largeurs | 30 lignes, recherche, statut, fiche ; les autres rôles lisent un refus expliqué |
| Demandes de droits : accès (point 3) | propriétaire | ok, 2 largeurs | lien copié, dossier ouvert sans session, note de la personne présente ; nouveau lien : l'ancien rend 404 |
| Demandes de droits : suppression, opposition, pages, filtres | propriétaire | ok | « Personne effacée », fiche gardée, rien de supprimé ; deux pages ; filtre égal à la base |
| Site de collecte : ajouter, analyser, recette, essai (point 4) | propriétaire | ok, F6 | faux annuaire local : 4 pages lues, puis essai « Réussi · 5 fiches lues », aucune fiche enregistrée. « Lancer en réel » grisé, avec sa raison |
| Utilisateurs : inviter, changer un rôle, déconnecter partout | propriétaire | ok, 2 largeurs | l'écran dit qu'aucun courriel n'est parti ; nouveau rôle effectif tout de suite ; l'autre session retombe à `/login` |
| Mot de passe, service de contrôle injoignable | collaborateur | ok | changement refusé, raison écrite |
| Écritures par appel direct | lecteur | ok | 11 écritures ou exports refusés (403) ; apporteurs : 404 |
| Fiches d'un autre espace | propriétaire de l'espace B | ok | 10 appels sur 10 en 404 ; il ne voit que ses 6 entreprises |
| Journal des actions | propriétaire | ok | vérification : « Rien n'a été modifié » ; fermé au collaborateur et au lecteur |

La suite du dépôt `recette-pile-v1-v2.spec.ts` est verte (12 essais). Son essai t2 cherchait avec `?q=`, un paramètre que la liste ne lit pas : il rougissait au-delà de
100 entreprises. L'essai est corrigé ici (`?search=`) ; l'application n'était pas en cause.

## 3. Corrections du 27/12

| Correction | Résultat | Preuve |
|---|---|---|
| Deux personnes modifient la même chose (#1311) | **tient**, 2 largeurs | réglages, liste, segment, secteur, événement, fédération, site : la seconde lit « modifiée par quelqu'un d'autre », rien n'est écrasé ; après « Recharger », les deux changements sont en base (segment et secteur : la seconde écriture passe). Personne : pareil (point 1). Fiche entreprise : la seconde est prévenue, rien n'est écrasé |
| Saisie non enregistrée (#1311) | **en partie** | note, réglages, personne modifiée, nouvelle collecte : la question est posée et le texte reste. Sept autres saisies : F1 |
| Opposition d'un journaliste (#1311) | **tient** | annulée : rien d'écrit. Panne, hors réseau, session expirée : « pas confirmée » ou « PAS enregistrée », avec « Réessayer ». Fiche quittée pendant l'envoi : l'échec s'affiche quand même. Deux à la fois : ok. Collaborateur et lecteur : pas de bouton, consigne écrite, appel direct 403 |
| Joignabilité (#1311) | **en partie** | adresses opposées : l'entreprise quitte aussitôt la liste filtrée, sa fiche dit « E-mail interdit ». Mais F2 et F9 |
| « Réessayer » sur « À traiter » (#1311) | **tient** | un clic relit tout |
| « Collectes GitHub » (#1311) | **tient** | « Réservé à l'espace de prospection », plus de rôle réclamé |
| Qui a répondu, mode absence (#1308) | non joué | écrans d'Envoi (V3-V4) |
| Rattrapage des oppositions (#1310) | non joué à l'écran | commande serveur, sans écran |
| Tâche du dimanche, pose des index (#1312) | migration seule | elle passe sur une base neuve ; vieille transaction ouverte et vraie base : non rejouées |

## 4. Défauts

Aucun bloquant. Chacun a été vu au moins deux fois, sauf F12 et la fusion de F10, vus une fois.

### Gênants

- **F1. Sept saisies se perdent sans question.** Événement et fédération (« Note »), réglages d'un site de collecte, liste renommée, destinataires d'un segment, nouveau segment, ajout d'un contact.
  *Revoir* : Événements, ouvrir un événement, taper une note, cliquer « Entreprises » dans le menu : page quittée, note perdue. Contacts, « Ajouter un contact », taper un nom, Échap : fenêtre fermée.
  *Attendu* : « Votre saisie n'est pas enregistrée. L'abandonner ? », comme sur la note d'une personne.
- **F2. Contacts : une entreprise qui a tout refusé reste « Joignable : E-mail ».**
  *Revoir* : Demandes RGPD, poser et traiter une opposition pour chaque adresse d'une entreprise ; Contacts, « Tout », la chercher : « E-mail ». Sa fiche dit « E-mail interdit ». Le téléphone, lui, est bien retiré.
  La colonne ne lit pas les oppositions d'adresse (`features/contacts/TableContacts.tsx`, `joignable`).
- **F3. Une personne est introuvable par « Prénom Nom » ou sans accent.** Pour « Pavel Témoin A05 » : « Témoin A05 » trouve ; « Pavel Témoin A05 » et « Temoin A05 » ne trouvent rien.
  *Revoir* : Contacts (« Tout ») et `Ctrl K`. Journalistes : même défaut, et le prénom seul ne trouve rien. `Ctrl K` ne trouve ni journaliste ni média. Les entreprises, elles, se trouvent sans accent.
- **F4. Contacts : la vue de départ cache presque tout.** Les onglets annoncent « Tous 130 », la liste n'a qu'une entreprise. Chercher une personne qui existe rend « Aucun contact dans cette vue ».
  *Revoir* : ouvrir Contacts, chercher le nom d'une personne d'une entreprise à l'étape « Nouveau ». Rien ne dit de cliquer « Tout », à droite des filtres.
- **F5. Un secteur ajouté ou renommé n'apparaît pas dans les filtres**, alors que l'écran parle de « la liste des secteurs du classement et des filtres ».
  *Revoir* : Réglages, Secteurs, ajouter « Essai » et renommer « Automobile » ; Entreprises, « Secteur d'activité » : ni l'un ni l'autre. Les filtres lisent une liste figée à la construction.
- **F6. « Analyser le site » n'existe que dans la fenêtre d'ajout.** Le soir ou le week-end, le bouton y est grisé ; une fois la fenêtre fermée, aucun écran ne le propose plus.
  *Revoir* : un dimanche, Sites de commerciaux, « Ajouter un site », valider, fermer, ouvrir la fiche : pas d'analyse ; rajouter le site : « existe déjà ». La recette s'écrit et s'essaie sans analyse.
- **F7. Un collaborateur qui entend « ne m'appelez plus » n'a ni geste ni consigne.**
  *Revoir* : en collaborateur, ouvrir une personne : les boutons « Mettre … à l'écart » sont absents, sans explication. La fiche d'un journaliste, elle, dit de prévenir le propriétaire.
- **F8. Prospects : un numéro écrit « 06… » ne trouve rien.** Le champ dit « Nom, numéro ou page » ; seul « +336… » trouve. *Revoir* : Prospects apporteurs, chercher `0639980012`, puis `+33639980012`.
- **F9. Une entreprise opposée n'est dans aucun filtre de joignabilité jusqu'au prochain calcul.** Elle quitte « E-mail non vérifié » sans entrer dans « E-mail interdit ». Limite déjà écrite dans #1305 ;
  mais aucune tâche planifiée ne lance `crm:joignabilite:calculer` (lu dans le code). *Revoir* : comme F2, puis Entreprises, filtre « E-mail interdit ». Après la commande, elle y est.

### Cosmétiques

- **F10. Double clic : c'est fait, mais une erreur s'affiche.** Secteurs, « Ajouter » : « Ce secteur existe déjà ». Doublons, « Fusionner » : « déjà à la corbeille ».
- **F11. « 1 affaires ouvertes »**, sur l'écran Affaires avec une seule affaire.
- **F12. Essai lancé pendant une analyse** : « En pause : une autre lecture de ce site était en cours ». Il n'a pas repris pendant l'observation (moins d'une minute). *Revoir* : « Analyser », puis « Lancer un essai » dans les dix secondes.

## 5. Ce qui n'a PAS pu être vérifié

1. **Collecte réelle** : aucun passage lancé, consigne respectée. Donc ni « Pause », ni la liste des passages qui change seule (point 4), ni l'activation d'un site.
2. **Contacts transmis par les apporteurs** : module éteint par défaut, laissé éteint. « Personnes à rattacher », « Propositions » et « Informations à vérifier » : vus vides.
3. **Point 7** : le vrai fond de carte n'est pas dans le dépôt ; l'écran le dit clairement. Durée de « Prochaine zone conseillée » sur la vraie matrice : non mesurée.
4. **Point 8** : aucun vrai téléphone, 390 px simulés. Double authentification et lien magique : non rejoués.
5. **Point 9** : Firefox, Safari et lecteur d'écran.
6. **Point 5** (campagnes) : V3-V4, hors de cette recette.
7. Vrais courriels, vrai Claude, vraies sources publiques ; résultat d'« Enrichir maintenant » (lancé, sources simulées).
8. **Base de production** : 200 000 fiches ici, plus de 4 millions là-bas ; aucun import au-delà de 1 000 lignes, limite de l'écran.
9. Le rôle Administrateur n'a joué que la connexion. Les gestes du collaborateur n'ont été joués qu'à 390 px, sauf l'affaire.
10. Les « deux réglages de confidentialité » du bilan : à voir en privé, non contrôlés.

## 6. Avant d'ouvrir

1. Corriger F2 et F7 d'abord : ils touchent au respect d'un refus.
2. Puis F1 et F3, les plus visibles au quotidien.
3. Planifier le calcul de joignabilité (F9), ou écrire qui le lance.
4. En production : une collecte sur un petit département, un vrai courriel, un vrai téléphone.
