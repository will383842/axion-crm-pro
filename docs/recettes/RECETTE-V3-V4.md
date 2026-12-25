# Recette des versions V3 et V4 (24/12/2026)

Base : `main` à `2055830e`. Vraie application montée en local : API Laravel sous le rôle applicatif `axion_app` (cloisonnement par ligne actif),
PostgreSQL 16, Redis, interface construite, pilotée à l'écran avec Playwright. Données fictives, trois espaces (A, B, vide), un compte par rôle
avec double authentification. Le moteur d'envoi est **simulé** (`FauxServeurEnvoi`) ; `ENVOI_REEL_ACTIF` est resté faux partout, le serveur n'avait
aucun accès au réseau. Un faux site local signait les appels et recevait les événements.

Chaque flux est joué **éteint** (configuration par défaut), puis **allumé** dans l'environnement local seulement.

**Suite du 25/12/2026** : la section 6 rejoue ces versions **par l'écran**, jusqu'au faux serveur. Cinq parcours y sont rouges (U1 à U5).

**Conclusion : ne rien allumer encore.** R1 (créer une campagne à l'écran, #1156), R2, R3 et R11 ont été corrigés depuis cette recette.

## 1. Flux joués

« Preuve » : ce qui a été lu à l'écran, dans la réponse ou compté en base avant et après.

| # | Flux | Éteint | Allumé (local) | Preuve | Défaut |
|---|---|---|---|---|---|
| 1 | Campagne : lancer, pause, reprise, dupliquer, arrêter | ok | ok | « Envoi réel fermé : rien ne part » ; `envoi:cycle` répond « porte fermée » ; code faux refusé, campagne inchangée | R6, C3 |
| 2 | Campagne : assistant en 5 étapes | **bloqué** | **bloqué** | étape 4 : « Choisissez au moins une boîte », case grisée à l'étape 3 | **R1**, R5, R9 |
| 3 | Séquence, moteur simulé | aucun message | 8 messages, puis 2 relances sur 8 | les 6 autres arrêtées : 2 dès l'opposition, 4 par la porte juste avant l'envoi | non |
| 4 | Tout arrêter, puis reprise par commande | ok | ok | « Envois : arrêtés » dans A seul ; reprise journalisée | non |
| 5 | Messages types et contrôle des liens | ok | en partie | raccourcisseur et site principal refusés à la création | R7 |
| 6 | Boîtes, adresses, domaines, serveurs, IP | ok | lecture et fenêtres d'ajout | état, quota et palier affichés ; B reçoit 404 sur la boîte et le domaine de A | non |
| 7 | Chauffe et freins | ok, rien en chauffe | un constat « mauvaise » ouvre une pause et une alerte | `envoi_pauses` 0 → 1 | non |
| 8 | Réputation, inscriptions, feu vert, mise en route | ok | ok | 6 points sur 49 verts, chaque blocage nommé | C4 |
| 9 | Désinscription par le lien (page et un clic) | lien « non valide », rien écrit | ok | ouvrir la page n'écrit rien ; rejeu sans effet ; jeton falsifié 404 ; axe et 360 px verts | non |
| 10 | Registre : adresse, domaine, SIREN, téléphone, import | ok | ok | simulation sans écriture, puis import ; propriétaire seul (403 ailleurs) | C4 |
| 11 | Réponses reçues : STOP, réponse, rebond, STOP étendu | rien relevé | ok | STOP classé seul ; extension à l'organisation proposée et appliquée | R4 |
| 12 | Puis-je écrire à… ? | ok | ok | opposé : non ; inconnu : même réponse neutre | non |
| 13 | Enrichissement et tableau de coûts | « interrupteur éteint », rien lancé | sans clé : « Plus aucune clé utilisable » | `crm:enrichissement:rapport` : appels, compté, réel | R10 |
| 14 | Annuaire de l'espace apporteur | 404 vide | ok | ni personne ni coordonnée ; fiche opposée : 404 vide ; rejeu 409 ; débit et plafond du jour 429 | non |
| 15 | Site → CRM : `site-sync` v1 et v4, effacement | 401 sans clé, 503 clé posée | ok | signature fausse, horodatage périmé, champ inconnu, rejeu : refusés, rien écrit | non |
| 16 | Canal Partners : 5 routes et `ping` | 404, puis 503 `canal_ferme` | ok | mêmes refus ; clé du site refusée sur `ping` ; plus de 256 Kio : 401 | non |
| 17 | CRM → site : oppositions | file gardée, aucun appel | ok | site en 500 : rejouable, puis envoyé une seule fois ; aucune adresse en clair | non |
| 18 | Historique des apporteurs | carte visible, vide | ok | propriétaire seul : 403 au lecteur, 404 depuis B | non |
| 19 | Ne pas démarcher : exclure, lever, rejeu | 401 ou 503, rien écrit | ok | 1 001 lignes, motif, liste vide, JSON illisible : 422 | C1 |
| 20 | File LinkedIn | « Module éteint » | ok | file relue après correctif | C1 |
| 21 | Fiche entreprise d'une personne opposée | sans objet | ok après correctif | mention « opposée », plus de lien e-mail | C2 |
| 22 | Origines, prospects apporteurs, apporteurs, À traiter | « pas disponible » pour les origines | listes vides correctes | 57 écrans ouverts | non |

Transversal, sur 57 écrans :

- **1280 et 360 px** : aucun débordement. **axe** : aucune violation critique ; 5 tableaux non défilables au clavier (C4).
- **Requêtes** : aucune réponse 5xx de l'application hors pannes simulées, aucune requête hors de l'origine.
- **Panne simulée** (toutes les lectures en 500) : chaque écran dit la panne et propose de réessayer, sauf R8.
- **Droits** : le lecteur reçoit un refus expliqué, jamais une liste vide. **Cloisonnement** : aucune donnée de A lue depuis B (404).

## 2. Une opposition coupe-t-elle tous les canaux ?

O = canal encore ouvert, x = coupé, mesuré sous le rôle applicatif, correctif C1 compris.

| Opposition reçue | Envoi (porte et relance) | Nouvelle campagne | Appel | LinkedIn | Annuaire | Site prévenu |
|---|---|---|---|---|---|---|
| Lien de désinscription | x | x | x | x | x | oui |
| STOP par réponse | x | x | x | x | x | oui |
| Adresse au registre | x | x | x | x | x | oui |
| Téléphone au registre | O (voulu : par canal) | O (voulu) | x | O (voulu) | x | sans objet |
| SIREN au registre | x | x | x | x | x | sans objet |
| Effacement demandé par le site | x | x | x | x | x | non (il vient du site) |
| Ne pas démarcher, STOP étendu | x | x | x | x (C1) | x | sans objet |

**Refus par le profil LinkedIn.** Décision du responsable du projet (24/12/2026) : une personne qui refuse par son profil LinkedIn est opposée **partout**, pas
seulement sur LinkedIn. Elle sort des exports, des listes et des audiences, de la liste des destinataires, et la porte d'envoi la refuse
(`opposition_registre_manuel`). Une seule personne opposée derrière une adresse suffit à la fermer. Registre illisible : rien ne part. Un lien illisible
(page d'entreprise) ne prouve aucun refus. Dans les fichiers, l'adresse et le numéro de cette personne ne ressortent ni par sa fiche ni sous le nom d'un
collègue. Le geste « opposition » de la file LinkedIn inscrit aussi l'adresse des autres contacts du même profil, sauf si quelqu'un d'autre la porte. Le refus du profil est enregistré d'abord :
une adresse que le registre n'accepte pas, ou une recherche trop lente, ne l'annule jamais.

**Levées.** Une levée du site rend l'entreprise que lui seul excluait. Elle n'annule ni un STOP reçu, ni une adresse ou un SIREN au registre, ni un STOP
étendu à l'organisation : vérifié pour chacun, avec les bons codes de réponse.

## 3. Défauts

### Corrigés dans cette PR (test rouge d'abord)

| # | Gravité | Défaut | Correctif |
|---|---|---|---|
| C1 | Grave | La file LinkedIn proposait une entreprise « à ne pas démarcher », y compris après un STOP étendu à l'organisation | `ControlesProspect` : motif `ne_pas_demarcher`, non définitif ; SIREN du prospect et de sa fiche ; le geste rend 409 |
| C2 | Grave | La fiche entreprise offrait un lien pour écrire à une personne opposée, sans le dire, refus par LinkedIn compris | `CompaniesController::show` et `ContactsCard` |
| C3 | Moyen | 4 refus sur 14 affichés « 0,3 % · limite 0 % » au lieu de 28,6 % : le serveur rend une part de 0 à 1. La démo rendait un pourcentage et cachait l'erreur | `CampagneSuiviPage`, démo alignée |
| C4 | Mineur | 5 tableaux non défilables au clavier à 360 px ; « Adresse ou domaine » demandé quand il faut un SIREN | Santé, Réputation, Résultats, Registre |

### À corriger (décrits, non corrigés ici)

**Suite du 24/12/2026** : R1, R5, R6, R7, R8 et R9 sont corrigés par la PR #1156 (branche `crm2/assistant-campagne`). Leur description
ci-dessous est gardée telle qu'elle a été constatée. R7 est tranché : le nom du site écrit en toutes lettres est permis, un lien ou une adresse
vers lui reste refusé. L'étape 14 du tableau ci-dessous garde ses autres conditions ; rien n'est allumé.

**R1. Bloquant : aucune campagne ne peut être créée à l'écran.**
`backend/app/Envoi/Creation/AssistantCreation.php:829` bloque tant qu'aucune boîte n'est choisie. Or `RaisonBlocage::REGLAGES_APPLIQUES` est faux
(`backend/app/Envoi/Campagnes/RaisonBlocage.php:25`), donc l'étape 3 grise les boîtes. Forcée par l'API, la campagne est validée puis bloquée :
« Boîtes ou plafond choisis : l'envoi ne sait pas encore les appliquer […] recréez-la sans eux ».
Proposé : tant que `reglagesAppliques()` est faux, aucune boîte choisie et au moins une boîte active dans l'espace = « à surveiller » ; aucune boîte
active = toujours bloquant. Non corrigé ici : c'est un verrou de l'envoi, il demande une relecture dédiée.

**R2. Grave : l'export des entreprises ne suivait pas les règles de l'écran. CORRIGÉ depuis.**
Tous les exports passent par `OppositionsExport`, par lots de 500 : organisation ou personne opposée = retirée ; adresse ou numéro opposé = vidé. Le fichier
est écrit en entier avant de partir : oppositions illisibles = refus en 503 avec sa raison, jamais un fichier partiel. **Condition** : la clé
`CRM_OPT_OUT_PHONE_HMAC_KEY` doit être posée, sinon les exports d'entreprises, de médias et de journalistes qui contiennent un numéro sont refusés.
Mesuré : 50 000 fiches et 75 000 contacts fictifs en 36 s, contre 8 s avant.

**R3. Moyen : les audiences gardaient une organisation opposée. CORRIGÉ depuis.**
L'aperçu d'une audience et `crm:campagne:destinataires` lisent le registre (adresse, domaine, SIREN, profil LinkedIn) et « ne pas démarcher », avec la même
fonction, et les comptent sous `opposition`. Les membres déjà inscrits par un rafraîchissement restent en base ; ils ne se lisent plus.

**R4. Moyen (dossier `reponses`, non touché) : une réponse reconnue paraît inconnue.**
`backend/app/Envoi/Reponses/ServiceReponses.php:221` ne lit que le rattachement fait à la main : une réponse reliée par son message s'affiche sans nom,
organisation ni campagne (`campagne_id` toujours nul), avec « À rattacher (0 %) ». Proposé : reprendre le contact et la campagne par `id_injection`, comme
le fait déjà `filtreContact`.

**R5. Moyen : deux nombres d'opposés dans le même assistant.**
Étape 1 : 4 ; étape 4 : 1. Pour une liste d'entreprises, `compterOpposees` (`AssistantCreation.php:651`) lit l'adresse générale et non celle du contact retenu.
Proposé : réutiliser le résultat d'`estimerJoignables`.

**R6. Mineur : la liste des campagnes ne dit pas que l'envoi est fermé.** Seule la fiche le dit (`CampagneSuiviPage.tsx:419`) ; l'en-tête affiche « Envois :
inconnus ». Proposé : le même bandeau dans `CampagnesPage`. La fiche affiche aussi « 10 envoyés sur 8 · 125 % » : des messages comparés à des personnes.

**R7. Mineur : le nom du site écrit en toutes lettres est refusé.** `ControleurContenu.php:81` refuse le texte comme le lien, alors que le plan d'envoi autorise le
texte dès le premier message. Ce contrôle bloque aussi quand `ENVOI_CONTROLE_LIENS=avertir`. À trancher.

**R8. Mineur : une panne passe pour une page absente.** Si `/config/features` échoue, tout l'Envoi affiche « 404 Page introuvable »
(`frontend/src/features/socle/exigerProduit.ts:50`). Fermer est voulu ; le message trompe. Proposé : distinguer l'échec de lecture du produit absent.

**R9. Mineur : boutons fermés sans raison.** Étape 3 de l'assistant : « Continuer » reste gris tant qu'aucun départ n'est choisi, sans le dire (`EtapeDepart.tsx:189`).

**R10. Mineur : le tableau des coûts d'enrichissement n'a pas d'écran.** Il ne se lit que par commande.

**R11. Mineur : la joignabilité ne suivait pas l'opposition. CORRIGÉ depuis, sur la fiche** : l'état affiché tient compte des oppositions du moment, et le
calcul lit aussi le registre et « ne pas démarcher ». La liste des entreprises et son filtre lisent encore l'état du dernier calcul.

## 4. Conditions avant d'allumer, dans l'ordre

Une étape ne commence que si la précédente est contrôlée. Un allumage = un déploiement ; retour arrière = remettre à faux et redéployer.
Aucune valeur de clé, de plafond ni de budget n'est écrite ici.

| Ordre | Interrupteur | Conditions à remplir |
|---|---|---|
| 0 | *(aucun)* | R2 corrigé et mesuré ; sauvegarde restaurée à blanc ; `CRM_DB_APP_ROLE_ENABLED` et `CRM_GARDE_ROLE_APPLICATIF` actifs ; clés `CRM_OPT_OUT_PHONE_HMAC_KEY` et `CRM_PERSON_KEY_SECRET` posées |
| 1 | `ALERTES_CONSOLE_EMAIL_ACTIVES` | destinataire posé, une alerte de test reçue. Sans elle, les alertes des étapes suivantes restent dans un journal |
| 2 | `CRM_INGEST_ENABLED` | clé partagée posée des deux côtés ; horloges à moins de 300 s ; un appel signé répond 503 avant, 200 après |
| 3 | `CRM_NE_PAS_DEMARCHER_ENABLED` | étape 2 ; première liste relue ; C1 déployé ; R3 corrigé avant toute audience |
| 4 | `CRM_OUTBOUND_ENABLED` | adresse du site posée ; le site accepte et déduplique `consent_optout` ; `crm:outbound-rattraper` lu à blanc |
| 5 | `CRM_INGEST_PERSONNES_ENABLED`, puis `CRM_INGEST_DEMANDES_PERSONNE_ENABLED`, `CRM_INGEST_CANDIDATES_ENABLED`, `CRM_INGEST_DOSSIER_ENABLED` | étapes 2 à 4 ; un à la fois ; une opposition envoyée par le site ferme bien la fiche |
| 6 | `ORIGINES_V3_ENABLED`, `ORIGINES_LECTURE_ENABLED`, puis `ORIGINES_MASQUAGE_COMMENTAIRE_REF_ENABLED` | suivre `docs/crm/procedure-allumage-v3.md` ; relevé `VERDICT=ALLUME` entre chaque |
| 7 | `CRM_INGEST_RESEAU_ENABLED` | étape 2 ; un historique reçu se lit sur la fiche du propriétaire, et de lui seul |
| 8 | `CRM_PARTNERS_MODE` : `essai`, puis `actif` | clés propres au canal ; `ping` signé accepté, clé fausse refusée ; liste des routes ouvertes au site relue |
| 9 | `CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO`, puis `…_DECLARATION`, `…_DEMENTI`, `CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE`, `…_INDICATEURS` | étape 8 ; la synchro d'abord (un apporteur inconnu est refusé) ; `…_DEMENTI` ouvert le même jour que `…_DECLARATION` ; texte d'information validé |
| 10 | `CRM_ESPACE_APPORTEUR_MODE` : `essai`, puis `actif` | clé propre ; plafond du jour choisi ; étape 3 stable, pour que l'annuaire cache les exclues ; recherche mesurée sur le volume réel |
| 11 | `PROSPECTION_LINKEDIN_ACTIVE` | C1 déployé ; adresse de la politique de confidentialité posée ; arrêt d'urgence essayé |
| 12 | `CRM_RECHERCHE_SITE_ACTIVE` | essai `--dry-run` relu ; débit poli vérifié ; oppositions relues avant écriture |
| 13 | `CRM_ENRICHISSEMENT_PAYANT_ACTIF`, avec `CRM_CLAUDE_RECHERCHE_WEB_ACTIVE` ou `CRM_CLAUDE_ARBITRAGE_ACTIF` | clés valides ; plafonds par jour, par exécution et par poste posés par le responsable du projet ; un petit lot, puis tableau des coûts comparé à la facture |
| 14 | Préparer l'envoi (rien ne part) | **R1 et R5 corrigés** ; clés de désinscription, d'empreinte et de codes de campagne ; adresses de désinscription en `https` ; `MAIL_MAILER_AUTH` sûr, sinon aucun code n'arrive ; la page de désinscription répond depuis l'extérieur |
| 15 | `ENVOI_LIENS_SURVEILLANCE_ACTIVE` et `ENVOI_LIENS_SONDE_ACTIVE`, puis `ENVOI_CONTROLE_LIENS=bloquer` | étape 14 ; R7 tranché ; une heure de relevés |
| 16 | `ENVOI_REEL_ACTIF`, par le responsable du projet seul | tout `docs/envoi/JOUR-J.md` ; feu vert complet et signé ; trois jours de témoins verts ; « Tout arrêter » et reprise essayés |
| 17 | `ENVOI_K1_ACTIF`, `ENVOI_RELEVE_ACTIF`, `ENVOI_TEMOINS_RELEVE_ACTIF`, `ENVOI_SANTE_ACTIF` | sans effet avant l'étape 16 : les poser dans le **même** déploiement, sinon les rebonds et les STOP reçus par courriel ne remontent pas |

## 5. Non testé

- Envoi réel, vrai serveur d'envoi, vraie boîte (IMAP, SMTP), DNS, listes noires : interdits ou sans réseau.
- Appels réels à une IA, collecte réelle, volume réel ; coûts vus avec une ligne fictive.
- Ajout complet d'une boîte et d'un domaine (fenêtres ouvertes, non validées), reculs de chauffe (rien en chauffe), brouillon par l'IA.
- Fichier de `crm:campagne:destinataires`, exports des médias et des journalistes.
- Contacts transmis (PR #1141), fusions de fiches et écrans de réponses : d'autres travaux sont en cours, lecture seule.
- Firefox, WebKit, lecteur d'écran.

## 6. Recette par l'écran du 25/12/2026

Tête testée : `6958b28a` (`main` d'alors, plus #1233, #1230 et #1228). Vrai backend sous `axion_app` (cloisonnement actif), PostgreSQL 16, Redis, interface
construite, Chromium. **Aucune réponse du serveur n'est simulée dans le navigateur.** La vraie chaîne d'envoi est jouée (séquenceur, passerelle, aiguilleur,
client signé) ; seule la passerelle distante est remplacée, dans le processus, par un faux serveur qui note chaque message reçu. Domaines en `.test`,
aucun accès au réseau, interrupteurs allumés dans la base d'essai seulement.

**Ce que le banc remplace** : contrôles DNS et listes noires écrits en base (pas de DNS ici), boîte de réception en mémoire, horloge avancée du 4 au
11 janvier 2027 pour les relances. Une preuve du feu vert a été déposée à l'écran, les autres et les journées de témoins par script ou commande.

### Déjà prouvé avant, et ce qui manquait

- **Prouvé le 24/12** (section 1) : flux 1, 3 à 22, le moteur d'envoi étant remplacé en entier par `FauxServeurEnvoi`.
- **Sans preuve jusqu'ici** : une campagne créée à l'écran puis menée jusqu'au départ ; essai aux témoins ; accord du feu vert ; accès au serveur avec code (nouveau) ;
  contenu réel du message reçu ; remise du dossier d'une demande d'accès ; message d'information (nouveau) ; vraie panne de la base.

### Parcours joués

Rouge = au moins un défaut bloquant. Vert = le parcours aboutit ; les défauts mineurs sont cités. Cas : N normal, V vide, E erreur de saisie, P panne, R rôle
insuffisant, A autre espace, D double clic, B retour arrière, T téléphone 390 px, O ordinateur 1440 px. **Seuls les cas écrits ont été joués.**

| # | Parcours | Cas | Résultat | Preuve |
|---|---|---|---|---|
| 1 | Connexion avec double authentification, 6 comptes | N O | vert | session ouverte pour chaque rôle et chaque espace |
| 2 | Registre : adresse, domaine, SIREN, numéro | N V E P R A D T O | vert (m6) | 4 lignes en base ; double clic : une seule |
| 3 | Import d'une liste de refus | N E D O | vert | simulation sans écriture ; 1 inscrite, 1 déjà présente, 1 refusée |
| 4 | Messages types : écrire, valider | N V E P R D T O | **rouge, U1** | texte reçu par le faux serveur |
| 5 | Créer une campagne en 5 étapes, code, annulation | N V E P R A D B T O | vert | 5 opposées retirées sur 14 ; code faux refusé ; annulée = brouillon |
| 6 | Accès au serveur, code du propriétaire | N V E P R D T O | vert | http, clé d'un autre, secret court et code faux refusés ; rien en clair en base |
| 7 | Refus du feu vert | N P R T O | vert | bouton fermé tant qu'un point est rouge ; appel forcé et liste changée : 412 ; le cycle saute l'espace |
| 8 | Accord puis retrait du feu vert | N E D O | vert (m1) | une décision par geste, double clic compris |
| 9 | Essai aux témoins | N E | vert | 6 témoins, 1 message chacun ; relancé : aucun de plus |
| 10 | Départ de la campagne | N E P R A D O | vert | mode témoins allumé : 0 vrai destinataire ; éteint : un message par personne ; passerelle en 503 : reporté, un seul message accepté |
| 11 | Pause et reprise | N D T | vert (m2) | rien ne part pendant la pause ; reprise avec code |
| 12 | Personne opposée entre l'inscription et le départ | N | vert | inscription arrêtée, 0 message reçu |
| 13 | Désinscription par le lien reçu | N E D B T | vert | ouvrir n'écrit rien ; confirmer écrit une fois ; lien falsifié 404 ; aucune relance |
| 14 | Réponses : STOP, STOP étendu, intéressé, inconnu | N V P R D T O | vert | STOP : suite arrêtée, organisation exclue ; intéressé : relance arrêtée |
| 15 | Répondre depuis l'écran | N D O | **rouge, U5** | 409 deux fois, envoi ouvert |
| 16 | Rebond définitif venu du serveur | N | vert | adresse écartée, relance refusée |
| 17 | Relance | N | vert | une seule personne sur 7 y avait droit, elle seule l'a reçue |
| 18 | « Tout arrêter », puis reprise par commande | N R D T | vert | arrêt de l'espace A seul ; lecteur refusé, message affiché |
| 19 | Suivi d'une campagne | N P R A T O | **rouge, U2** (m3) | onglet « Destinataires » |
| 20 | Chercher un envoi | N E P T O | **rouge, U3** | deux personnes servies, dites jamais contactées |
| 21 | Registre des envois : lire un texte envoyé | N O | vert | lecture journalisée (0 puis 1) ; 7 envois au registre, 7 acceptés par le faux serveur |
| 22 | Domaines, boîtes, chauffe, règles, résultats | N E P R T O | vert (m4, m5) | assouplir une règle est refusé, durcir est gardé |
| 23 | Demande d'accès aux données | N E P R D O | **rouge, U4** | jeton rendu par le serveur, absent de l'écran |
| 24 | Opposition (art. 21) et effacement | N P R O | vert (m7) | personne en corbeille douce, plus joignable, données gardées |
| 25 | Entreprises : recherche, fiche, export | N V P R A T O | vert | export : organisations opposées absentes, adresses et numéros opposés vidés |
| 26 | Annuaire de l'espace apporteur (canal signé, sans écran) | N E | vert | éteint et clé fausse : 404 ; rejeu 409 ; les 11 fiches opposées, exclues, effacées ou en rebond : 404 |
| 27 | « Ne pas démarcher » (canal signé) | N V E | vert | l'entreprise sort du public d'une nouvelle campagne |
| 28 | Message d'information (article 14) | N E | vert | 1 message reçu ; personne opposée fermée ; relancé : aucun de plus |
| 29 | Cloisonnement entre A, B et l'espace vide | V A | vert | 404 sur la campagne et les fiches de A ; B ne voit que sa liste |
| 30 | 41 écrans, propriétaire | N T O | vert | aucun débordement, aucune erreur, aucune requête en échec |
| 31 | Vraie panne : base qui refuse la lecture, 32 écrans | P O | vert (m8) | l'écran dit qu'il n'a pas pu lire, jamais « rien » ; un seul écran muet |

**31 joués : 26 verts, 5 rouges.** Qui a reçu quoi : 6 témoins (1 message chacun), 5 personnes de la campagne (6 messages, dont 1 relance), 1 personne informée.
Aucune personne opposée, désinscrite, en rebond ou sur messagerie grand public n'a rien reçu après son refus.

### Défauts bloquants (chacun vu au moins deux fois)

- **U1. Les champs insérés à l'écran partent tels quels.** Les boutons écrivent `{prénom}` ; l'envoi ne connaît que `{{prenom|repli}}`. Les cinq personnes ont reçu
  « Bonjour {prénom}, un mot pour {entreprise | votre entreprise} ». Le contrôle « Valeur de repli » dit pourtant « En règle ». Le modèle proposé d'office contient `{prénom}` et `{signature}`.
  *Revoir* : Messages types, Nouveau message, « Insérer le champ prénom », enregistrer : l'aperçu garde `{prénom}`. Code : `BlocsReutilisables.tsx`, `MessageEditeurPage.tsx`, `ComposeurMessage::rendre`.
- **U2. L'onglet « Destinataires » reste vide.** Il annonce 7 personnes, puis « Pas encore de destinataire ». La route rend toujours une liste vide (`EnvoiCampagnesController::destinataires`), limite
  notée dans `docs/envoi/lots/L6-B.md` ; la démo, elle, montre des noms et cache le défaut. *Revoir* : ouvrir une campagne partie, onglet Destinataires.
- **U3. « Chercher un envoi » affirme à tort que rien n'est parti.** Il ne lit que les retours (`envoi_evenements`), pas les départs : une personne servie qui n'a pas répondu est dite « n'a reçu aucun message ».
  *Revoir* : Santé, Chercher un envoi, adresse d'une personne servie sans retour.
- **U4. Le dossier d'une demande d'accès n'est pas remis.** « Marquer comme traitée » fabrique le dossier et ferme la demande, mais l'écran ne montre pas le lien, rendu une seule fois. De plus, sous le rôle
  applicatif, ce lien répond 404 même avec le bon jeton : la route n'a pas d'espace courant, donc aucune ligne n'est lisible. Avec le rôle propriétaire, le même jeton est lu.
  *Revoir* : Demandes RGPD, créer un accès, Traiter. Code : `RgpdRequestsPage.tsx`, `GdprPortabilityService::retrieve`.
- **U5. Impossible de répondre à une personne.** « Envoyer la réponse » dit « L'envoi est fermé » même quand il est ouvert : le départ n'est pas branché (`EnvoiReponsesController::repondre`).
  *Revoir* : envoi ouvert dans une base d'essai, ouvrir une réponse, écrire, envoyer.

### Défauts mineurs

- **m1.** L'administrateur voit « Marquer fait » au feu vert, écrit sa preuve, puis reçoit un refus : le geste est réservé au propriétaire.
- **m2.** Double clic sur « Mettre en pause » : la fenêtre s'ouvre et se referme, la campagne n'est pas en pause et rien ne le dit (390 et 1440 px).
- **m3.** « Désinscriptions » d'une campagne compte aussi les personnes opposées sans avoir été contactées : 3 pour 3 touchées, « 100 % », au lieu de 2.
- **m4.** Boîte et domaine affichent 0 envoyé (jour et 30 jours) et 0 % de refus, alors que 7 messages sont partis et qu'une adresse a été refusée. Dans Résultats, la boîte est nommée par son identifiant.
- **m5.** Fiche d'un domaine : « Aucune (none) », puis « Politique la plus stricte atteinte : rien d'autre à faire ». DMARC est écrit en dur (`LectureInfrastructure`). « Tester la connexion » au CRM reste sur « Connexion inconnue ».
- **m6.** « Puis-je écrire à… ? » : la réponse est bien « Non » pour un domaine ou un SIREN opposé, mais la raison dite est « adresse pas connue », pas l'opposition.
- **m7.** Une demande RGPD traitée ne garde pas qui l'a traitée : `processed_by` manque dans `RgpdRequest::$fillable`, la valeur est perdue sans bruit.
- **m8.** Assistant de campagne, étape 1 : si les messages types ne se lisent pas, rien ne le dit avant l'étape suivante.

Observation non expliquée : le 8 janvier du banc, la relance a été reportée une fois au jour ouvré suivant (`reporte_par_la_passerelle`), puis est partie. Sens sûr, cause non cherchée.

### Non joué, et pourquoi

- Ajouter un domaine valable, vérifier le DNS, ajouter une boîte jusqu'au bout, vraie relève : ni DNS ni messagerie ici ; les domaines en `.test` sont refusés, à raison.
- Plainte d'une messagerie, rebond reçu par courriel, contrôle des hôtes de liens et forçage, mode absence, campagne vers les apporteurs : pas joués cette fois.
- File LinkedIn, site vers CRM, canal Partners, contacts transmis : module ou canal resté éteint ; preuves du 24/12 en section 1.
- Vrai serveur d'envoi, Firefox, WebKit, lecteur d'écran.

### Essais ajoutés à la suite

`frontend/tests/e2e/demo/dm6-recette-ui.spec.ts` (4 essais, environ 10 secondes, joués par `demo.yml`) : accès au serveur avec code à 1440 et 390 px, registre (saisie refusée, double clic), pause au
téléphone. Ils tournent sur la démo : U2 à U5 n'y sont pas visibles et demandent des essais côté serveur, à écrire avec leurs corrections.
