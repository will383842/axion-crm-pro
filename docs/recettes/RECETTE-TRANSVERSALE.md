# Recette transversale par l'écran (fiche V4-24, 26/12/2026)

Tête testée : `1937f80336530858660a5507629af0e248ad277d` (PR #1254). Ce que `RECETTE-V1-V2.md` et `RECETTE-V3-V4.md` couvrent déjà n'est pas rejoué, sauf en passant.

Montage : vraie API sous `axion_app`, PostgreSQL 16 (`max_locks_per_transaction=512`), Redis, file d'attente, console construite, Chromium conduit par Playwright.
Le tout tourne dans un espace réseau **fermé** : aucune sortie possible. Données inventées, `ENVOI_REEL_ACTIF=false`. Courriels écrits au journal local. La réponse du service
des mots de passe connus est posée dans le cache. Espaces : A (333 entreprises, 130 contacts), B (12), un espace vide. Un compte par rôle.

**Conclusion : le socle est solide au balayage, mais trois défauts bloquants sortent des parcours croisés (t1, t2, t3).** Aucune donnée d'un espace n'a été vue depuis un autre.

## 1. Balayage

120 adresses (les 117 routes du routeur et 3 adresses fausses) ouvertes avec 5 comptes, à 390 et 1440 px : **1 200 ouvertures**. Puis 240 dans l'espace vide.

| Relevé | Résultat |
|---|---|
| Page blanche, exception, erreur de console propre à l'écran | aucune |
| Débordement horizontal, bouton coupé | aucun, même avec un nom de 230 caractères |
| Chargement sans fin | aucun |
| Réponse 500 | une route, `/envoi/reponses` dans A : la ligne d'essai n'était pas chiffrée, défaut du jeu de données. L'écran dit la panne et propose « Réessayer » ; dans B, rien |
| Menu qui mène à un refus | t5, t6 |
| Bouton sans effet | t7 |
| Texte technique ou anglais | t14, t15 |

### Route x rôle (même résultat aux deux largeurs)

`ok` : l'écran s'affiche. `R` : refus expliqué. `P` : refus présenté comme une panne (t6). `F` : module éteint, dit. `404` : « introuvable », dit. `→` : redirection.

| Routes | Propr. | Admin. | Opér. | Lecteur | Propr. de B |
|---|---|---|---|---|---|
| `/login` `/2fa` `/magic-link` `/magic-link/verify` `/password-reset` | ok | ok | ok | ok | ok |
| `/` `/taches` `/affaires` `/a-traiter` `/companies` `/console/contacts` `/listes` `/tags` `/compte` | ok | ok | ok | ok | ok |
| `/media` `/medias` `/journalists` `/presse/envois` `/federations` `/evenements` | ok | ok | ok | ok | ok |
| `/collectes` `/collecte/sites` `/collecte/passages` `/coverage` `/audiences` `/origines` | ok | ok | ok | ok | ok |
| `/prospects-apporteurs` `…/a-verifier` `/console/lettre-et-guide` | ok | ok | ok | ok | ok |
| `/apporteurs` `/console/vivier` | ok | R | R | R | R |
| `/rgpd/requests` `/rgpd/ai-act` `/llm/router` `/llm/proxy-providers` `/llm/rotations` `/admin/observability` | ok | ok | ok | ok | ok |
| `/envoi/sante/chercher` `…/feu-vert` `…/reputation/lot` `/console/personnes/$personKey` | ok | ok | ok | ok | ok |
| Fiches : `/companies/$id` `/evenements/$id` `/federations/$id` `/media/$id` `/journalists/$id` `/listes/$id` `/audiences/$id` | ok | ok | ok | ok | 404 |
| Fiches : `/collectes/$id` `/collecte/sites/$id` `/prospects-apporteurs/$id` `/console/lettre-et-guide/$id` | ok | ok | ok | ok | 404 |
| `/collecte/systemes/$cle` `/collectes/new` `/audiences/new` | ok | ok | ok | R | ok |
| `/collecte` (la carte « GitHub » refuse le propriétaire : point D4 déjà connu) | ok, R partiel | ok | ok | R | ok, R partiel |
| `/settings` (réglages de l'espace en lecture seule hors propriétaire) | ok | ok | ok | ok | ok |
| `/reglages/secteurs` | ok | R | R | R | ok |
| `/audit-logs` `/users` `/console/journal` `/console/droits` | ok | ok | R | R | ok |
| `/contacts-a-valider` `…/journal` `…/$id` | F | R | R | R | F |
| `/prospection-linkedin` | F | R | R | R | F |
| `/envoi/campagnes` `…/calendrier` `…/nouvelle` `…/messages` `…/destinataires` | ok | ok | R | R | ok |
| `/envoi/campagnes/$id` `…/messages/$id` `/envoi/sequences/$id` | ok | ok | R | R | 404 |
| `/envoi/boites/$id` `/envoi/domaines/$id` (B : 404 du serveur, mais l'écran dit « Rien à afficher », t21) | ok | ok | R | R | 404 |
| `/envoi/reponses` (A : jeu de données, voir plus haut) | 500 dit | 500 dit | R | R | ok |
| `/envoi/reponses/a-rattacher` `…/traitees` `/envoi/boites` `…/adresses` `/envoi/domaines` | ok | ok | R | R | ok |
| `/envoi/serveurs` `…/configuration` `/envoi/chauffe` `/envoi/sequences` `/envoi/desinscriptions` `/envoi/alertes` | ok | ok | R | R | ok |
| `/envoi/reglages` `…/identite` `…/alertes` `…/regles` `…/connexion-crm` | ok | ok | R | R | ok |
| `/envoi/campagnes/resultats` `/envoi/sante` `…/reputation` `…/mise-en-route` `…/inscriptions` `/envoi/desinscriptions/ecartees` | ok | ok | P | P | ok |
| `/contacts` `/crm` `/international/roumanie` `/doublons` `/scraper-runs` `/rgpd/effacements` `/campaigns` `…/new` `…/$id` | → | → | → | → | → |
| `/console/arbitrage` `/console/propositions` `/cold-email` `/linkedin` `/pas-encore-livre` `/analytics` `/envoi` | → | → | → | → | → |
| `/apporteurs/$id` `/reseau/lien/$uuid` (aucun apporteur semé), adresses fausses | 404 | 404 | 404 | 404 | 404 |

Dans aucune page ouverte depuis B, un nom de fiche de A n'a été trouvé (recherche automatique dans le texte).

## 2. Parcours joués

| # | Parcours | Résultat |
|---|---|---|
| 1 | Connexion, échec, compte inconnu (même phrase), trop d'essais, retour à la page voulue | vert |
| 2 | Mot de passe oublié : inconnu, connu, nouveau, lien rejoué, lien tronqué, ancien mot de passe refusé | vert |
| 3 | Déconnexion, « Précédent », autre compte dans le même navigateur | vert ; serveur ou réseau en panne : t4 |
| 4 | Session expirée en pleine recherche | vert : retour à la recherche après connexion |
| 5 | Utilisateurs : inviter, adresse prise ou fausse, fermer | vert |
| 6 | Utilisateurs : voir et changer un rôle | **rouge, t1** |
| 7 | Réglages de l'espace : nom long, budget énorme, vide, valide, onglets | vert ; t14 |
| 8 | Recherche globale : page, entreprise, contact, SIREN, emoji, rien | vert ; t9, t10 |
| 9 | Contact vers note, appel, rappel, tâche cochée | vert |
| 10 | Entreprise vers contact | contournement : t9 |
| 11 | Entreprise vers affaire | **rouge, t2** |
| 12 | Affaire : déplacer, « Perdu » demande une raison | vert |
| 13 | Modifier une personne : e-mail faux, nom de 300 caractères, nouvel e-mail | t8, t14 |
| 14 | Corbeille et retour : contact, liste | vert : la note est toujours là |
| 15 | Import de contacts : vide, image, colonnes inconnues, bon fichier | vert : 1 créée, 2 refusées |
| 16 | Export CSV des entreprises | vert |
| 17 | Doublons : fusionner, écarter, annuler la fusion | vert |
| 18 | Listes et entreprises : filtres, pagination, retour, rechargement, page 9999 ou -1 | vert ; aucun tri au clic n'est proposé sur les entreprises |
| 19 | Journal des actions, journal du CRM, droits par rôle | vert ; t15 |
| 20 | Demande RGPD : adresse fausse, double clic | une seule demande ; t13 |
| 21 | Notifications : 12 non lues, tout lire, Échap, ouvrir | vert |

## 3. Cas limites et accessibilité

- **Double clic** : un seul objet créé partout (note, rappel, tâche, liste, compte, demande RGPD, contact, import) ; messages en trop : t12.
- **Retour arrière, rechargement** : la page et les filtres de la liste sont gardés ; une saisie en cours est perdue sans avertissement : t11.
- **Deux onglets** : fiche retirée ailleurs, la note est refusée et le texte reste. Même fiche modifiée deux fois : **t3**.
- **Serveur en 500 puis revenu** (réponse simulée dans le navigateur) : sur 10 écrans, la panne est dite et « Réessayer » est proposé. La relecture aboutit sur 8 ;
  sur l'accueil et « À traiter », un seul des blocs a été relancé. Ajout d'un contact : saisie gardée, second envoi juste, une fiche.
- **Réseau coupé** : « nous ne savons pas si c'est enregistré », rien d'écrit.
- **Liste vide, 333 lignes, nom de 230 caractères, accents, balises, emoji** : corrects ; t16.
- **axe** (WCAG 2.1 A et AA), 42 pages à 390 et 1440 px : une seule violation, `/collecte/passages` (t17).
- **Clavier seul** : lien d'évitement, fenêtre qui garde le focus puis le rend, ouverture d'une entreprise, menu du compte : corrects. t17, t18.

## 4. Défauts BLOQUANTS

- **t1. Utilisateurs : le rôle affiché est faux.** Réglages, Utilisateurs. La colonne « Rôles » montre « — » pour tous et le sélecteur dit « Lecteur » même pour un administrateur.
  Étapes : inviter un administrateur, recharger : « Lecteur ». Choisir « Lecteur » pour un opérateur n'envoie rien, puisqu'il est déjà affiché : le ramener en lecture seule est
  impossible en un geste. De même, la double authentification est dite « Non activé » pour un compte qui l'a. Cause vue : `GET /users` ne rend pas `roles`, et rend
  `two_factor_enabled` quand l'écran lit `totp_enabled_at` (`UsersController::index`, `UsersPage.tsx`).
- **t2. Aucune affaire ne peut être créée à l'écran.** L'écran Affaires dit : « Passez une entreprise en « Opportunité » pour créer une affaire. » Étapes : fiche entreprise, Étape
  « Opportunité », Enregistrer (« Relation enregistrée »), Affaires : rien, et rien en base. Deux entreprises essayées. Ni bouton, ni entrée dans « Créer ».
  La route `POST /crm/affaires` existe, aucun écran ne l'appelle.
- **t3. Deux personnes modifient la même fiche : la première saisie est perdue, sans un mot.** Le propriétaire et l'opérateur ouvrent « Modifier » sur la même personne. Le premier change la
  fonction et enregistre ; le second ne change que le prénom et enregistre : l'ancienne fonction revient, les deux lisent « Fiche enregistrée ». Trois fois sur trois.
  Les prospects, eux, sont protégés (409). Fichier : `PersonTimelinePage.tsx` (tous les champs sont renvoyés).

## 5. Autres défauts

| # | Gravité | Page | Constat et étapes |
|---|---|---|---|
| t4 | Moyen | Menu du compte | Déconnexion pendant une panne : l'écran de connexion s'affiche alors que la session n'est pas fermée, sans le dire |
| t5 | Moyen | Menu | Opérateur et lecteur voient l'espace Envoi : les entrées de son menu mènent à un refus. Lecteur : « Créer » ne propose que deux gestes refusés |
| t6 | Mineur | 6 écrans d'Envoi | Opérateur et lecteur : le refus est dit « Lecture impossible, réessayez » (lignes `P` du tableau) |
| t7 | Moyen | Fiche entreprise | « Exporter (vCard / VCF) » et « Marquer obsolète » ne font rien, pour tous les rôles. De même « Voir la documentation » (Serveurs relais, liste vide) |
| t8 | Moyen | Fiche personne | Changer l'e-mail : « Fiche enregistrée », puis « Aucune fiche dans les bases ». Rien n'est perdu : la fiche se retrouve par la liste, avec ses notes |
| t9 | Moyen | Recherche, fiche entreprise | Un contact trouvé par Ctrl+K ouvre son entreprise, et la fiche entreprise n'a aucun lien vers la personne : il faut passer par Contacts |
| t10 | Mineur | Ctrl+K | « Doublons » ou « Corbeille » ne trouvent rien ; « doublon » trouve la page |
| t11 | Mineur | Fenêtres, réglages | Échap, retour ou rechargement effacent une note ou un formulaire commencé, sans avertissement |
| t12 | Mineur | Double clic | Message de succès en double (note, tâche, RGPD) ; à la création d'une liste, « Une liste porte déjà ce nom » à côté du succès |
| t13 | Mineur | RGPD, ajout d'un contact | Adresse fausse : « Erreur création requête », sans raison. Contact sans organisation : refusé (« Entreprise introuvable »), alors que le champ n'est pas marqué obligatoire |
| t14 | Mineur | Réglages, fiche personne | « Le champ cost cap eur… », « Le champ last name… » |
| t15 | Mineur | Journal, carte, fiche effacée | `PUT api/v1/users/…` en clair ; carte sans fond : « Unexpected token '<' » ; date brute `2026-12-26 07:31:22+01` après t8 |
| t16 | Mineur | Listes | Nom commençant par un emoji : la pastille montre un caractère cassé |
| t17 | Moyen | Passages | Au clavier, Entrée sur « Actions » ouvre le détail et jamais le menu (à la souris, le menu s'ouvre). Bouton dans un bouton, relevé par axe |
| t18 | Mineur | Onglets | Les flèches ne changent pas d'onglet (Tab le fait) |
| t19 | Mineur | Fiche entreprise | « Date création », sous « Identité légale », est la date d'entrée dans le CRM |
| t20 | Mineur | `/login` | Déjà connecté, l'écran de connexion reste affiché |
| t21 | Mineur | Boîte, domaine d'envoi | Fiche introuvable (404) : « Rien à afficher pour le moment », au lieu de « introuvable » |

## 6. Non joué

- Lien magique reçu, double authentification jouée jusqu'au bout, sessions et appareils (« Mon compte ») : seules les pages sont ouvertes. Déjà couvert par `RECETTE-V1-V2.md`, § 9.
- Vrai lecteur d'écran, Firefox, WebKit, vrai téléphone. axe ne remplace pas une écoute.
- Candidats, apporteurs, contacts à valider : ouverts sans données ou module éteint.
- Chaque bouton de chaque page : seuls les boutons sans action dans le code et ceux des parcours ont été cliqués.
- Accès et portabilité, opposition : par l'essai e2e existant seulement. Fusion de deux personnes : non.
- Très gros volume (plus de 333 fiches), import de plusieurs milliers de lignes.
- Panne réelle du serveur : les 500 sont simulées dans le navigateur.

## 7. Essais ajoutés

- `recette-pile-v1-v2.spec.ts` : contact, panne puis reprise, note, corbeille, retour avec l'historique. 9 verts, deux fois, en 36 s au plus, contre cette pile.
- `companies.spec.ts` (joué en CI) : la page 2 tient au rechargement et au retour arrière. 18 verts (9 essais, deux fois).
- Correctifs : voir § 8.

## 8. Correctifs du 26/12/2026

- **t1, t2, t3 corrigés**, rejoués à l'écran contre la vraie pile (trois essais de plus dans `recette-pile-v1-v2.spec.ts`).
- Corrigés aussi : t4, t7, t8, t9, t10, t12, t13, t14 (champs cités), t16, t17, t18, t19. Essais : `DefautsTransversaleTest.php`, `DefautsTransversale.test.tsx`.
- Suites : t5, t6, t11, t15, t20, t21.
- Même défaut que t3, non traité : réglages de l'espace, liste manuelle, réglage d'un segment, secteurs, réglages d'un site de collecte,
  démarche d'un événement, démarche d'une fédération.
