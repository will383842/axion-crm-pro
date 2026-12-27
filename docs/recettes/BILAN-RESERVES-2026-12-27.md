# Bilan des réserves de recette, V1 à V4 (27/12/2026)

Tête contrôlée : `5aeb641f` (`origin/main`). Contrôle indépendant : chaque réserve des rapports a été relue dans le code d'aujourd'hui.
Aucun code n'est corrigé ici, rien n'est allumé, rien n'est envoyé.

**Conclusion : 120 lignes contrôlées. 82 sont levées, 19 sont encore vraies, 19 ne se vérifient pas ici.**
Les défauts classés bloquants par les recettes (R1, B1 à B4, U1 à U5, t1 à t3) sont levés. Parmi ce qui reste, le plus gênant est la saisie écrasée sur sept écrans (t3 bis).
Ce bilan ne dit pas que le CRM est prêt pour la production : les 19 lignes non vérifiables et les conditions d'allumage restent à contrôler.

## 1. Rapports lus et méthode

- `docs/recettes/RECETTE-V1-V2.md`, `RECETTE-V3-V4.md` (PR #1158, #1237, #1250), `RECETTE-TRANSVERSALE.md` (PR #1256).
- `docs/envoi/lots/R19.md` (couverture du contrat d'envoi) et `_REPORTS/2026-08-17_CLOTURE-PLAN-CRM-E2E2.md` (dernier verdict « non clos »).
- Limites écrites dans les PR de correction : #1241, #1244, #1253, #1254, #1255, #1257.

Les défauts C1 à C8 (V1-V2) et C1 à C4 (V3-V4), corrigés dans la PR même de leur recette, n'étaient pas des réserves : ils ne sont pas relus.
Une ligne « bis » est le reste d'une réserve levée en partie.

**Sens des classes.** *Levée* : le code a changé et l'essai cité a été joué aujourd'hui et il est vert, sauf mention contraire dans la ligne.
*Encore vraie* : lu dans le code d'aujourd'hui ; le scénario est déduit du code ou repris du rapport, il n'a pas été rejoué à l'écran (sauf D7, joué).
*Non vérifiable ici* : la raison est écrite.

**Ce qui a tourné.** Essais PHP sur PostgreSQL 16 jetable et Redis locaux, un fichier à la fois ; quelques fichiers d'écran avec Vitest, dans un navigateur simulé.
Un seul fichier est rouge : `GardesAuthentificationAgent35Test` (D7). La suite complète, les essais de bout en bout et la pile réelle n'ont pas été joués.

**Chemins abrégés.** `B:` = `backend/app/` ; `R:` = `backend/routes/` ; `L:` = `backend/lang/` ; `TB:` = `backend/tests/Feature/` ;
`F:` = `frontend/src/` ; `TF:` = `frontend/tests/screens/`.

## 2. Tableau des réserves

### Versions V1 et V2 (`RECETTE-V1-V2.md`)

44 lignes : 32 levées, 4 encore vraies, 8 non vérifiables ici.

| N° | Réserve | Classe | Preuve dans le code et essai, ou raison | Scénario ou remarque |
|---|---|---|---|---|
| D1 | Annuler une fusion à l’écran | LEVÉE | `F:features/doublons/DoublonsPage.tsx:17` ; `TB:Crm/DoublonsAnnulerApiTest.php` | — |
| D2 | Panne sans « Réessayer » : événements, fédérations, envois presse | LEVÉE | `F:features/evenements/EvenementsPage.tsx:313` et `F:features/media/EnvoisPressePage.tsx:153` ; `TF:DefautsEcranV1V2.test.tsx` | #1254 |
| D3 | Opposition d’un journaliste sans bouton | **ENCORE VRAIE** | `R:api.php:448` existe ; aucun fichier de `frontend/src/features/media` ne l’appelle | Un journaliste dit non au téléphone : sa fiche n’offre aucun geste pour l’inscrire |
| D4 | « Collectes GitHub » demande un rôle à un propriétaire | **ENCORE VRAIE** | `F:features/collecte-github/CollectesGithub.tsx:165` montre le bloc à tout propriétaire ; `B:Http/Controllers/Api/CollecteGithubController.php:185` le refuse hors de l’espace de prospection | Le propriétaire d’un autre espace ouvre « Collecte » : il lit qu’il lui manque un rôle |
| D5 | Critères d’un segment affichés en code | LEVÉE | `F:features/audiences/AudienceBuilderPage.tsx:284` ; `TF:AudienceBuilderPage.test.tsx` | #1254 |
| D6 | Réglages d’IA communs modifiables par tous | LEVÉE | `B:Http/Controllers/Api/LlmUseCasesController.php:288` ; `TB:Api/ReglagesIaCommunsTest.php` | — |
| D7 | Quatre essais ont besoin du réseau | **ENCORE VRAIE** | `TB:Auth/GardesAuthentificationAgent35Test.php` joué ici sans accès au service : **4 rouges, 21 verts** | Service injoignable : F35-005 (3 essais) et F35-006 rougissent sans que le code soit en cause |
| D8 | Lecture des apporteurs selon l’espace | LEVÉE | `TB:ReseauApporteurs/LectureEspaceNommeTest.php` | #1155 |
| D9 | Exports et valeurs opposées | LEVÉE | `B:Crm/Opposition/OppositionsExport.php:22` ; `TB:Rgpd/ExportsToutesOppositionsTest.php` | travail de #1159 |
| D10 | Numéros non bornés dans l’envoi | LEVÉE | `TB:Api/IdentifiantMalFormeTest.php` | — |
| B1 | Le moteur de collecte lit toutes les pages vides | LEVÉE | `B:Crm/Collecte/Moteur/Transport.php:154` ; `TB:Collecte/LectureVraiServeurTest.php` | #1243 |
| B2 | Un site ne peut être ni essayé ni rendu actif | LEVÉE | `F:features/collecte/sites/ActivationSite.tsx` ; `TB:Collecte/ActivationSiteTest.php` | #1243 |
| B3 | Lien du dossier d’accès jamais montré | LEVÉE | `F:features/rgpd/RgpdRequestsPage.tsx:598` ; `TF:RgpdDossierRemis.test.tsx` | #1239 ; aussi U4 |
| B4 | Ce lien répond 404 sous le rôle applicatif | LEVÉE | `B:Services/Rgpd/GdprPortabilityService.php:481` ; `TB:Rgpd/DossierAccesRemisTest.php` | #1239 ; aussi U4 |
| m1 | Double clic : deux collectes, deux demandes RGPD | LEVÉE | `B:Http/Controllers/Api/ScrapingCampaignsController.php:19` ; `TB:Crm/DoubleClicTest.php` | #1244 |
| m2 | Assistant de collecte : saisie perdue par « Précédent » | LEVÉE | `F:features/collectes/CollecteAssistantPage.tsx:185` ; `TF:RecetteMineursV1V2.test.tsx` | #1244 |
| m3 | Double clic : deux versions de recette | LEVÉE | `F:features/collecte/sites/RecetteEditeur.tsx` ; `F:features/collecte/sites/RecetteEditeur.test.tsx` | #1243 |
| m4 | Prospect corrigé, écran « modifié par quelqu’un d’autre » | LEVÉE | `B:Support/UnSeulGeste.php` ; `TB:Crm/DoubleClicTest.php` | #1244 |
| m5 | Recherche de prospects vide mal dite | LEVÉE | `F:features/prospects-apporteurs/ProspectsApporteursPage.tsx:122` ; `TF:RecetteMineursV1V2.test.tsx` | #1244 |
| m6 | Export des prospects sans bouton | LEVÉE | `F:features/prospects-apporteurs/ProspectsApporteursPage.tsx:63` ; `TF:RecetteMineursV1V2.test.tsx` | #1244 |
| m7 | Panne dite comme une liste vide (médias, journal) | LEVÉE | `TF:etats-erreur.test.tsx` ; `TF:ExploitationEcrans.test.tsx` | #1244 |
| m8 | Double clic, compte rendu faux (import, liste, segment) | LEVÉE | `B:Support/UnSeulGeste.php` ; `TB:Crm/DoubleClicTest.php` | #1244 ; reste : ligne suivante |
| m8 bis | « Segment créé. » s’affiche deux fois | **ENCORE VRAIE** | `F:features/audiences/SegmentContactsCarte.tsx:128` : rien ne retient le second clic ; `TF:RecetteMineursV1V2.test.tsx` montre les deux demandes | Double clic sur « Créer le segment de contacts » : un seul segment, deux messages |
| m9 | Codes techniques (journal, auteur d’une version) | LEVÉE | `F:features/collecte/sites/SiteDetailPage.tsx:137` ; `TF:DefautsEcranV1V2.test.tsx` | #1244 et #1254 |
| n1 | « Analyser » et « Créer avec Claude » grisés à tort | LEVÉE | `F:features/collecte/sites/AjouterSiteModal.tsx:41` ; `TF:DefautsEcranV1V2.test.tsx`, `TB:Collecte/AssistanceVerrousTest.php` | #1254 ; « Créer avec Claude » reste éteint, avec sa raison |
| n2 | Liste des passages figée | LEVÉE | `F:features/collecte/PassagesPage.tsx:97` ; `TF:DefautsEcranV1V2.test.tsx` | #1254 |
| n3 | « Pause » et « Arrêter » sans effet immédiat | LEVÉE | `B:Jobs/PassageRecetteJob.php:235` ; `TB:Collecte/DefautsEcranCollecteTest.php` | #1254 |
| n4 | Double clic sur « Arrêter » | LEVÉE | `TF:DefautsEcranV1V2.test.tsx` | #1254 |
| n5 | Échec d’un passage sans raison | LEVÉE | `F:features/collecte/motifs.ts:17` ; `TF:DefautsEcranV1V2.test.tsx`, `TB:Collecte/DefautsEcranCollecteTest.php` | #1254 |
| n6 | Dossier vide annoncé « prêt » | LEVÉE | `F:features/rgpd/DossierRemis.tsx:48` ; `TF:DefautsEcranV1V2.test.tsx` | #1254 |
| n7 | Département inexistant accepté | LEVÉE | `B:Crm/ReseauSegments/Criteres.php:107` ; `TB:ReseauApporteurs/ReseauSegmentsTest.php` | #1254 |
| n8 | Double clic sur « Rattacher », sur une invitation | LEVÉE | `F:features/crm-console/ArbitragePage.tsx:62` ; `TF:DefautsEcranV1V2.test.tsx` | #1254 |
| n9 | « Réparer avec Claude » payé deux fois | LEVÉE | `F:features/collecte/sites/ReparationClaude.tsx:59` ; `TF:DefautsEcranV1V2.test.tsx`, `TB:Collecte/DefautsEcranCollecteTest.php` | #1254 |
| n10 | « Lien envoyé » alors que rien ne part | LEVÉE | `F:features/auth/MagicLinkPage.tsx:36` ; `TB:Auth/LienConnexionHonneteTest.php` | #1254 |
| n11 | Jours de lecture d’un site non réglables | LEVÉE | `F:features/collecte/sites/SiteDetailPage.tsx:153` ; `TF:DefautsEcranV1V2.test.tsx`, `TB:Collecte/ReglagesSiteTest.php` | #1254 |
| n12 | Mots techniques des recettes | LEVÉE | `F:features/collecte/sites/motsRecette.ts` ; `TF:DefautsEcranV1V2.test.tsx` | #1254 |
| Conf. | Deux réglages signalés à part (§ 9.5) | **NON VÉRIFIABLE ICI** | point de sécurité, à traiter en privé | Le rapport ne les nomme pas ; non contrôlés |
| § 6.1 | Durée de « Prochaine zone conseillée » sur la vraie matrice | **NON VÉRIFIABLE ICI** | production | Le calcul, lui, est gardé par `TB:Coverage/ProchaineZoneConseilleeTest.php` |
| § 6.2 | Réception réelle des courriels (invitation, mot de passe) | **NON VÉRIFIABLE ICI** | production, vraie boîte | — |
| § 6.3 | Double authentification et écrans sur un vrai téléphone | **NON VÉRIFIABLE ICI** | appareil réel | — |
| § 6.4 | Collecte réelle sur un petit département | **NON VÉRIFIABLE ICI** | décision du responsable, production | — |
| § 6.5 | Demandes RGPD déjà reçues au-delà de la 25e | **NON VÉRIFIABLE ICI** | production | — |
| § 9.6 a | Vrai Claude, vrai site, vrai fond de carte | **NON VÉRIFIABLE ICI** | appel payant, réseau, fichier absent du dépôt | — |
| § 9.6 b | Recette à navigateur, tranche de plus de 50 fiches, plafond du jour, réseau coupé | **NON VÉRIFIABLE ICI** | pile complète et navigateur réel | — |

### Versions V3 et V4 (`RECETTE-V3-V4.md`, PR #1158 puis #1237 et #1250)

47 lignes : 33 levées, 7 encore vraies, 7 non vérifiables ici.

| N° | Réserve | Classe | Preuve dans le code et essai, ou raison | Scénario ou remarque |
|---|---|---|---|---|
| R1 | Aucune campagne créable à l’écran | LEVÉE | `B:Envoi/Creation/AssistantCreation.php:1088` ; `TB:Envoi/AssistantCampagneSansBoiteTest.php` | travail de #1156 ; le plafond choisi par campagne reste refusé |
| R2 | L’export des entreprises ignore des oppositions | LEVÉE | `B:Http/Controllers/Api/CompaniesController.php:491` ; `TB:Rgpd/ExportsToutesOppositionsTest.php` | — |
| R3 | Les audiences gardent une organisation opposée | LEVÉE | `B:Crm/Campagnes/ResolveurDestinataires.php` ; `TB:Rgpd/ExportsToutesOppositionsTest.php` | — |
| R4 | Une réponse reconnue paraît inconnue | **ENCORE VRAIE** | `B:Envoi/Reponses/ServiceReponses.php:555` ; la fiche ne vient que du rattachement fait à la main (`B:Envoi/Reponses/ServiceReponses.php:78`) | Une personne d’une campagne répond : l’écran montre son adresse, ni nom, ni organisation, ni campagne |
| R5 | Deux nombres d’opposés dans l’assistant | LEVÉE | `B:Envoi/Creation/AssistantCreation.php:507` ; `TB:Envoi/CreationOpposeesTest.php`, `TB:Envoi/CreationJoignablesTest.php` | — |
| R6 | La liste des campagnes ne dit pas l’envoi fermé ; « 125 % » | LEVÉE | `F:features/envoi/campagnes/CampagnesPage.tsx:106` ; `TF:envoi/RecetteAssistantCampagne.test.tsx` | — |
| R7 | Nom du site en toutes lettres refusé | LEVÉE | `B:Envoi/Message/ControleurContenu.php:126` ; `backend/tests/Unit/Envoi/Message/NomDuSiteTest.php` | tranché : le nom est permis, le lien non |
| R8 | Une panne passe pour « page introuvable » | LEVÉE | `F:features/socle/exigerProduit.ts:38` ; `frontend/tests/components/routes-envoi-gardees.test.tsx` | — |
| R9 | Boutons fermés sans raison | LEVÉE | `F:features/envoi/creation/EtapeDepart.tsx:120` ; `TF:envoi/RecetteAssistantCampagne.test.tsx` | — |
| R10 | Coûts d’enrichissement sans écran | **ENCORE VRAIE** | `B:Console/Commands/CrmEnrichissementRapport.php:25` seulement ; aucun écran | Pour connaître la dépense, il faut lancer une commande sur le serveur |
| R11 | Joignabilité affichée sans l’opposition, sur la fiche | LEVÉE | `B:Http/Controllers/Api/CompaniesController.php:815` ; `TB:Rgpd/ExportsToutesOppositionsTest.php` | — |
| R11 bis | La liste et son filtre lisent le dernier calcul | **ENCORE VRAIE** | `B:Support/CompanyQueryFilters.php:134` lit la colonne enregistrée | Une adresse opposée ce matin : la fiche dit « non joignable », la liste filtrée « joignable » la garde jusqu’au prochain calcul |
| U1 | Champs insérés envoyés tels quels | LEVÉE | `B:Envoi/Message/ComposeurMessage.php:165` ; `TB:Envoi/ChampsMessagesU1Test.php`, `TF:envoi/MessageChampsU1.test.tsx` | #1240 |
| U2 | Onglet « Destinataires » vide | LEVÉE | `B:Http/Controllers/Api/EnvoiCampagnesController.php:66` ; `TB:Envoi/SuiviReelTest.php` | #1255 (porte #1241) |
| U3 | « Chercher un envoi » dit que rien n’est parti | LEVÉE | `B:Envoi/Registre/RechercheEnvois.php:60` ; `TB:Envoi/SuiviReelTest.php`, `TF:envoi/SuiviReel.test.tsx` | #1255 |
| U4 | Dossier d’accès non remis | LEVÉE | voir B3 et B4 ; `TB:Rgpd/DossierAccesRemisTest.php` | #1239 |
| U5 | Impossible de répondre depuis l’écran | LEVÉE | `B:Http/Controllers/Api/EnvoiReponsesController.php:140` ; `TB:Envoi/ReponsesEnvoiTest.php` | #1242 |
| m1 | Feu vert : geste proposé à l’administrateur puis refusé | LEVÉE | `TF:envoi/FeuVertPage.test.tsx` | #1242 |
| m2 | Double clic sur « Mettre en pause » sans effet | LEVÉE | `F:features/envoi/campagnes/composants/GestesCampagne.tsx:108` ; `TF:envoi/SuiviReel.test.tsx` | #1255 |
| m3 | Désinscriptions comptées sans contact | LEVÉE | `B:Envoi/Campagnes/CompteursCampagne.php:116` ; `TB:Envoi/SuiviReelTest.php` | #1255 |
| m4 | Boîte et domaine : 0 envoyé, 0 % de refus | LEVÉE | `B:Envoi/Infrastructure/LectureInfrastructure.php:107` ; `TB:Envoi/SuiviReelTest.php` | #1255 ; reste : ligne suivante |
| m4 bis | Onglet « Par boîte » d’une campagne : toujours 0 | **ENCORE VRAIE** | `B:Envoi/Campagnes/LectureCampagnes.php:102` : zéros écrits en dur (limite dite par #1241) | Campagne partie de deux boîtes : l’onglet annonce 0 envoyé, 0 réponse, 0 refus pour chacune |
| m5 | DMARC « Aucune » en dur ; test du CRM sans résultat | LEVÉE | `B:Envoi/Infrastructure/LectureInfrastructure.php:270` ; `TB:Envoi/SuiviReelTest.php` | #1255 |
| m6 | « Puis-je écrire à… ? » : mauvaise raison | LEVÉE | `TB:Envoi/Conformite/PuisJeEcrireTest.php` | domaine et SIREN couverts |
| m7 | Auteur du traitement RGPD perdu | LEVÉE | `B:Models/RgpdRequest.php:30` ; `TB:Rgpd/DossierAccesRemisTest.php` | #1239 |
| m8 | Assistant : messages types illisibles non dits | LEVÉE | `TF:envoi/NouvelleCampagnePage.test.tsx` | #1240 |
| n1 | Fiche : « Appel » ouvert après un STOP | LEVÉE | `F:features/crm-console/fiche/CanauxFiche.tsx:72` ; `TB:Crm/Fiche/CanauxContactTest.php`, `TF:DefautsEcranV3V4.test.tsx` | #1253 |
| n1 bis | « Lettre » et « Lettre du réseau » restent ouvertes après un STOP | **NON VÉRIFIABLE ICI** | `B:Crm/Fiche/CanauxContact.php:225` : accords séparés, voulu par le code | décision du responsable |
| n2 | Le dossier d’accès oublie nos échanges | LEVÉE | `B:Services/Rgpd/EchangesDuDemandeur.php:28` ; `TB:Rgpd/DossierEchangesEnvoiTest.php` | #1253 |
| n3 | Requêtes sans fin pour un lecteur | LEVÉE | `F:features/envoi/messages/MessageEditeurPage.tsx` ; `TF:DefautsEcranV3V4.test.tsx` | #1253 |
| n4 | Relance au même texte | LEVÉE | `F:features/envoi/creation/EtapeMessage.tsx:69` ; `TB:Envoi/DefautsEcranV3V4Test.php` | #1253 |
| n5 | Domaine non réglé : cause invisible | LEVÉE | `B:Envoi/Campagnes/RaisonBlocage.php:161` ; `TB:Envoi/DefautsEcranV3V4Test.php` | #1253 |
| n6 | Retraits non expliqués dans l’assistant | LEVÉE | `TF:DefautsEcranV3V4.test.tsx` | #1253 ; reste : ligne suivante |
| n6 bis | Personnes ayant déjà répondu comptées joignables | **ENCORE VRAIE** | `B:Envoi/Campagnes/SelectionDestinataires.php:65` : aucun motif « a déjà répondu » | L’assistant annonce 3 personnes ; 2 avaient répondu et sont arrêtées au départ |
| n7 | Mode absence expliqué par « réputation » | LEVÉE | `TB:Envoi/DefautsEcranV3V4Test.php` | #1253 ; reste : ligne suivante |
| n7 bis | Une absence prévue demain coupe l’envoi aujourd’hui | **ENCORE VRAIE** | `B:Envoi/Reglages/DepotReglages.php:102` : pause ouverte à l’instant, sans lire la date de début | Vendredi, on note une absence dès lundi : plus rien ne part vendredi (sens sûr) |
| n8 | Registre : mauvaise origine d’un STOP | LEVÉE | `B:Envoi/Conformite/LecteurOppositions.php:31` ; `TB:Envoi/DefautsEcranV3V4Test.php` | #1253 |
| n9 | Double clic : validation et preuve en double | LEVÉE | `TB:Envoi/DefautsEcranV3V4Test.php` | #1253 |
| n10 | Texte perdu au retour arrière dans l’éditeur | LEVÉE | `F:features/envoi/messages/MessageEditeurPage.tsx:207` ; `TF:DefautsEcranV3V4.test.tsx` | #1253 |
| n11 | Tuile « À rattacher » 0, filtre 1 | **ENCORE VRAIE** | `B:Envoi/Reponses/ServiceReponses.php:191` compte les réponses non reliées ; le filtre compte celles sans classement (`F:features/envoi/reponses/composants/FiltreClasses.tsx:6`) | Réponse reliée mais non reconnue par le classement : tuile à 0, bouton « À rattacher (1) » |
| n12 | Même domaine d’envoi dans deux espaces | **NON VÉRIFIABLE ICI** | `B:Envoi/Infrastructure/EcrituresInfrastructure.php:59` : unicité par espace seulement, toujours possible | décision du responsable |
| n13 | Deux nombres de points bloquants au feu vert | LEVÉE | `TF:DefautsEcranV3V4.test.tsx` | #1253 |
| § 7.5 a | Vrai DNS, vraie boîte, vrai serveur d’envoi | **NON VÉRIFIABLE ICI** | production, réseau | — |
| § 7.5 b | Mise à l’écart après un rebond définitif (période d’observation) | **NON VÉRIFIABLE ICI** | vrai serveur d’envoi | — |
| § 7.5 c | Message d’information (article 14) à blanc seulement | **NON VÉRIFIABLE ICI** | décision du responsable, production | — |
| § 7.5 d | Autres navigateurs, lecteur d’écran | **NON VÉRIFIABLE ICI** | navigateur réel | vaut aussi pour V1-V2 et la transversale |
| § 4 | Conditions d’allumage, étapes 0 à 17 | **NON VÉRIFIABLE ICI** | production, décision du responsable | rien n’a été allumé ni contrôlé ici |

### Recette transversale V4-24 (`RECETTE-TRANSVERSALE.md`)

25 lignes : 15 levées, 8 encore vraies, 2 non vérifiables ici.

| N° | Réserve | Classe | Preuve dans le code et essai, ou raison | Scénario ou remarque |
|---|---|---|---|---|
| t1 | Rôle affiché faux | LEVÉE | `F:features/users/UsersPage.tsx:432` ; `TB:DefautsTransversaleTest.php`, `TF:DefautsTransversale.test.tsx` | #1257 |
| t2 | Aucune affaire créable à l’écran | LEVÉE | `F:features/crm/affaires/CreerAffaire.tsx:27` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t3 | Saisie écrasée sur les fiches personne et entreprise | LEVÉE | `B:Http/Controllers/Api/Crm/ContactsGestesController.php:53` ; `TB:DefautsTransversaleTest.php`, `TF:DefautsTransversale.test.tsx` | #1257 ; reste : ligne suivante |
| t3 bis | Même défaut sur sept autres écrans | **ENCORE VRAIE** | aucun n’envoie la version lue : `F:features/settings/SettingsPage.tsx:189`, `F:features/listes/ListeManuelleDetailPage.tsx:79`, `F:features/audiences/AudienceDetailPage.tsx:449`, `F:features/reglages/SecteursPage.tsx:31`, `F:features/collecte/sites/api.ts:22`, `F:features/evenements/EvenementDetailPage.tsx:125`, `F:features/federations/FederationDetailPage.tsx:177` | A et B ouvrent la même démarche d’événement ; A écrit une note, B change la date et enregistre : la note de A disparaît sans un mot (secteurs : seul le libellé est en jeu) |
| t4 | Déconnexion pendant une panne | LEVÉE | `F:components/layout/UserMenu.tsx:67` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t5 | Menu Envoi montré à qui n’y a pas droit | **ENCORE VRAIE** | `F:components/layout/navigationEnvoi.tsx:38` ne lit aucun droit. Le bouton de création, lui, est masqué (`F:components/layout/Header.tsx:109`) | Un lecteur ouvre l’espace Envoi : dix entrées, chacune mène à un refus |
| t6 | Refus dit comme une panne, six écrans d’Envoi | **ENCORE VRAIE** | `F:features/envoi/pilotage/composants/Etats.tsx:29` ne distingue pas le refus ; ex. `F:features/envoi/pilotage/ResultatsPage.tsx:76` | Un opérateur ouvre Résultats : « Lecture impossible, réessayez », sans fin |
| t7 | Boutons sans effet | LEVÉE | `TF:DefautsTransversale.test.tsx` | #1257 |
| t8 | Changer l’e-mail fait « disparaître » la fiche | LEVÉE | `TB:DefautsTransversaleTest.php` | #1257 |
| t9 | Aucun lien vers la personne | LEVÉE | `F:features/companies/components/ContactsCard.tsx:58` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t10 | Recherche au pluriel | LEVÉE | `F:components/layout/recherchePages.ts` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t11 | Saisie effacée sans avertissement | **ENCORE VRAIE** | `useBlocker` présent dans l’envoi, la collecte et l’éditeur de messages, absent de `F:features/crm-console/fiche/NoteFiche.tsx` et de `F:features/settings/SettingsPage.tsx` | On tape une longue note, on touche Échap : tout est perdu |
| t12 | Messages en double au double clic | LEVÉE | `F:features/listes/ListesManuellesPage.tsx:32` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t13 | Refus sans raison (RGPD, contact) | LEVÉE | `F:features/rgpd/RgpdRequestsPage.tsx:204` ; `TF:DefautsTransversale.test.tsx` | #1257 ; la partie RGPD est lue, sans essai propre trouvé |
| t14 | Noms de champs techniques | LEVÉE | `L:fr/validation.php:58` ; `TB:DefautsTransversaleTest.php` | #1257 |
| t15 | Textes techniques : journal, carte | **ENCORE VRAIE** | `F:features/rgpd/AuditLogsPage.tsx:104` montre l’adresse brute ; `F:features/coverage/FranceCoverageMap.tsx:378` montre l’erreur brute | Fond de carte absent : l’écran affiche un message d’erreur en anglais |
| t16 | Emoji cassé dans une pastille | LEVÉE | `F:components/ui/Avatar.tsx` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t17 | « Actions » d’un passage au clavier | LEVÉE | `F:features/scraping/ScraperRunsPage.tsx` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t18 | Onglets aux flèches | LEVÉE | `F:components/ui/Tabs.tsx:22` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t19 | Date de création trompeuse | LEVÉE | `F:features/companies/CompanyDetailPage.tsx:318` ; `TF:DefautsTransversale.test.tsx` | #1257 |
| t20 | `/login` affiché alors qu’on est connecté | **ENCORE VRAIE** | `F:app/routeTree.tsx:177` : aucune redirection | Déjà connecté, on ouvre `/login` : le formulaire s’affiche |
| t21 | Boîte ou domaine introuvable : « Rien à afficher » | **ENCORE VRAIE** | `F:features/envoi/infrastructure/composants/Etats.tsx:37` | Lien vers une boîte d’un autre espace : l’écran promet que « les éléments apparaîtront ici » |
| § 3 | « Réessayer » ne relance qu’un bloc sur « À traiter » | **ENCORE VRAIE** | `F:features/a-traiter/ATraiterPage.tsx:88` ne relit que les compteurs | Après une panne, les compteurs reviennent ; le reste attend un autre clic |
| § 6 a | Très gros volume, import de milliers de lignes | **NON VÉRIFIABLE ICI** | pile complète et volume réel | — |
| § 6 b | Fusion de deux personnes, accès et opposition par l’écran | **NON VÉRIFIABLE ICI** | navigateur réel | la fusion côté serveur est gardée par `TB:Crm/DoublonsAnnulerApiTest.php` |

### Couverture et ancien rapport de clôture (17/08)

4 lignes : 2 levées, 0 encore vraies, 2 non vérifiables ici.

| N° | Réserve | Classe | Preuve dans le code et essai, ou raison | Scénario ou remarque |
|---|---|---|---|---|
| R19 | 19 routes d’envoi sans code (`docs/envoi/lots/R19.md`) | LEVÉE | `TB:Envoi/CouvertureContratEnvoiTest.php` : 0 trou | joué : 4 verts, 1 essai sans assertion |
| 8.2-5 | « Différent de » et « pas dans » : deux sens pour un champ vide | LEVÉE | `B:Services/Audiences/AudienceBuilderService.php:1282` : même règle pour les deux ; `TB:Audiences/SymetrieEvaluateursTest.php` | — |
| §F.6 | Liste de plus de 100 000 fiches en moins de 500 ms | **NON VÉRIFIABLE ICI** | volume réel | — |
| 10.3 | Chatbot, opposition et droits venus du site, quatre pannes | **NON VÉRIFIABLE ICI** | accès au site, décision du responsable | — |

## 3. À coder

Effort : **P** = petit (moins de 150 lignes, essais compris) ; **M** = moyen (150 à 400 lignes). Ordre conseillé.

| Lot | Réserves | Fichiers concernés | Effort |
|---|---|---|---|
| 1. Ne plus écraser la saisie d'un collègue : réglages, listes, segments, secteurs | t3 bis | `SettingsPage`, `ListeManuelleDetailPage`, `AudienceDetailPage`, `SecteursPage` ; le serveur sait déjà refuser | M |
| 2. Même protection : site de collecte, événement, fédération | t3 bis | `sites/api.ts`, `EvenementDetailPage`, `FederationDetailPage`, `CollecteSitesController`, `EvenementsController`, `FederationsController` | M |
| 3. Réponses : nom, organisation, campagne ; compteur « À rattacher » | R4, n11 | `ServiceReponses`, `ReponsesPage`, `FiltreClasses` | M |
| 4. Opposition d'un journaliste à l'écran | D3 | `JournalistDetailPage` (la route existe) | P |
| 5. Envoi : menu selon les droits, refus et « introuvable » bien dits | t5, t6, t21 | `navigationEnvoi`, `Sidebar`, `pilotage/composants/Etats`, `infrastructure/composants/Etats`, les six écrans de Santé et Résultats | M |
| 6. Mode absence : attendre la date de début | n7 bis | `DepotReglages`, lecture des pauses | M |
| 7. Chiffres d'une campagne : par boîte, déjà répondu | m4 bis, n6 bis | `LectureCampagnes`, `SelectionDestinataires`, `AssistantCreation` | M |
| 8. Avertir avant de perdre une saisie | t11 | `NoteFiche`, `SettingsPage`, fenêtres de saisie | M |
| 9. Liste des entreprises : joignabilité à jour des oppositions | R11 bis | `CompanyQueryFilters`, `Joignabilite` | M |
| 10. Petites finitions d'écran | D4, m8 bis, t15, t20, § 3 | `CollectesGithub`, `SegmentContactsCarte`, `AuditLogsPage`, `FranceCoverageMap`, `routeTree`, `ATraiterPage` | M |
| 11. Essais sans réseau | D7 | `GardesAuthentificationAgent35Test` : simuler la réponse, sans affaiblir l'essai | P |
| 12. Coûts d'enrichissement à l'écran | R10 | nouvelle lecture côté serveur et un écran | M |

## 4. À contrôler dans le navigateur

Sur une base d'essai, envoi réel fermé.

1. **Fiche d'une personne** : l'ouvrir dans deux navigateurs, changer la fonction dans l'un, le prénom dans l'autre. Le second doit lire « modifiée ailleurs ».
2. **Fiche entreprise, « Créer une affaire »** : créer, puis la retrouver dans Affaires.
3. **Demandes RGPD** : créer un accès, « Traiter », copier le lien, l'ouvrir en navigation privée. Le fichier doit contenir aussi les échanges.
4. **Sites de commerciaux** : ajouter un site, « Analyser », « Essayer », activer, lancer, puis « Pause ». La liste des passages doit changer seule.
5. **Campagne, étapes 1 à 5** : aller jusqu'au code, puis annuler. Lire l'onglet « Destinataires » et « Chercher un envoi » après un départ d'essai.
6. **Fiche d'une personne après un STOP** : « Appel » doit dire « Ne pas appeler ».
7. **Carte de France**, sur le serveur : le vrai fond s'affiche ; mesurer la durée de « Prochaine zone conseillée ».
8. **Téléphone réel** : connexion avec double authentification, liste des entreprises, menu.
9. **Autres navigateurs et lecteur d'écran** : connexion, recherche `Ctrl K`, fiche entreprise.
10. **Base de grande taille** : liste des entreprises avec filtres au-delà de 100 000 fiches, import de plusieurs milliers de lignes.
11. **Deux personnes en double** : « À traiter », Doublons, fusionner, puis annuler.

## 5. Attend une décision

1. **n1 bis** : un STOP de prospection doit-il aussi fermer « Lettre » et « Lettre du réseau » ? Aujourd'hui non.
2. **n12** : un même domaine d'envoi peut-il servir à deux espaces ? Aujourd'hui oui.
3. **Allumages** (`RECETTE-V3-V4.md`, § 4, étapes 0 à 17) : dans l'ordre, un à la fois. L'envoi réel dépend du responsable du projet seul (`docs/envoi/JOUR-J.md`).
4. **Collecte réelle** sur un petit département, et essai d'un vrai site avec Claude (appel payant).
5. **Message d'information** (article 14) : texte et date du premier passage.
6. **Demandes RGPD déjà reçues** : vérifier en production que celles au-delà de la 25e ont été traitées.
7. **Accès au site** pour rejouer l'opposition, les droits et les quatre pannes du rapport du 17/08.
8. **Deux réglages de confidentialité** signalés par la recette V1-V2 : point de sécurité, à traiter en privé.
