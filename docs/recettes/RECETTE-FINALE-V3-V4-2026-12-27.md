# Recette finale des versions V3 et V4 (27/12/2026)

Tête testée : `4666f50d425133f26e2c8a03b30f3877c565074c` (`main`). Testeur indépendant : aucun code de l'application n'est corrigé ici.

**Conclusion.** Envoi : **non**, tant que D1 à D3 ne sont pas réglés. V3 : **oui sauf** l'envoi et D3. V4 : **oui sauf** les points du § 5.
Ce qui protège les personnes au départ est solide : sur 89 messages reçus par le faux moteur, aucun n'est arrivé à une **adresse** après son refus.
Mais une **personne** qui avait dit STOP a été recontactée à une autre adresse, par une fiche en double (D3).

## 1. Montage

- Vraie API sous le rôle `axion_app` (cloisonnement actif), PostgreSQL 16, Redis, file d'attente, console construite, Chromium par Playwright, 1440 et 390 px.
- Vraie passerelle PHP du dépôt avec TLS mutuel, vrai relais des retours, vraies relèves IMAP et vrais contrôles DNS par le code de l'application.
- **Simulés, en local** : moteur KumoMTA, zone DNS, serveur IMAP, courriel des codes. Espace réseau fermé : rien ne pouvait sortir. Aucun e-mail, SMS ni appel réel.
- Horloge du banc du 28/12/2026 au 07/01/2027. Tâches planifiées lancées à la main, dans l'ordre.
- Posé par script ou commande : entreprises et comptes (inventés), preuves du feu vert sauf quatre, constats des témoins, sortie du mode témoins, âge du domaine (D4).
- **Le segment « entreprises » a été ouvert directement en base** : la commande prévue refuse toujours de l'ouvrir (D2).

## 2. Parcours joués

P = propriétaire, A = administrateur, O = opérateur, L = lecteur. « Collaborateur » = A et O. 390 = téléphone.

| # | Parcours | Rôle | Résultat | Preuve |
|---|---|---|---|---|
| 1 | Connexion avec double authentification, 5 comptes | P A O L | vert | session ouverte ; trop d'essais : 429 |
| 2 | Ajouter un domaine, deux boîtes (code reçu), les réactiver | P | vert | créées en pause, puis actives après code |
| 3 | Identité de l'expéditeur | P | **rouge, D1** | aucun champ pour le bloc d'information |
| 4 | Trois jours de témoins, feu vert, double clic sur l'accord | P | vert, D5 | 6 témoins sur 6 chaque jour ; une seule décision |
| 5 | Messages types : balise fausse, écriture, validation | P | vert | balise inconnue refusée avec sa correction |
| 6 | Assistant en 5 étapes, code faux, code juste, double clic | P, 390 | vert, D6, D7 | 33 joignables sur 42, chaque retrait expliqué ; code faux 422 |
| 7 | Mode témoins encore allumé | P | vert | campagne validée : 0 personne servie |
| 8 | Départ et relances | P | vert, D4 | champs remplacés, aucune accolade ; 25 relances dans le même fil ; jamais deux fois le même texte |
| 9 | Fenêtre et jours ouvrés | — | vert | départs entre 9 h et 16 h ; rien le 1er janvier ni le week-end |
| 10 | Refus arrivé entre l'inscription et le départ | P | vert | 0 message reçu |
| 11 | Pause au double clic, reprise, code faux | P, 390 | vert | rien ne part pendant la pause |
| 12 | Absence prévue demain | P | vert | « Prévu » ; l'envoi continue le jour même ; le lendemain rien ne part et la campagne dit pourquoi ; levée à l'écran |
| 13 | Plafond du jour | P | vert, D8 | réglé à 7 : 7 messages, le reste reporté au jour ouvré suivant |
| 14 | Frein automatique | P | vert | « Mise en pause par le frein : 4 oppositions sur 9 personnes » |
| 15 | Panne du moteur (503) pendant 30 minutes | — | vert | rien perdu, aucun doublon |
| 16 | Réponses : intéressé, absence automatique, collègue, inconnu | P, 390 | vert, D10 | nom, organisation et campagne affichés (R4 levé) ; l'absence garde la relance |
| 17 | Répondre depuis l'écran, double clic | P | vert | un seul message, même fil, même boîte ; pendant « Tout arrêter » : refusé et dit |
| 18 | STOP, STOP étendu à l'organisation, lien, un clic (POST) | P, 390 | vert | relances arrêtées ; lien falsifié refusé ; ouvrir la page n'écrit rien |
| 19 | Rebond par courriel, rebond du serveur, plainte | — | vert, D9 | suite arrêtée |
| 20 | « À rattacher » : créer la fiche | P | **orange, D10** | aboutit seulement avec une organisation connue |
| 21 | « Tout arrêter », puis reprise par commande | P | vert | plus rien ne part ; le faux moteur reçoit la suspension, puis sa levée ; reprise journalisée |
| 22 | Résultats par boîte | P | **rouge, D9** | onglet de la campagne juste ; écran Résultats faux |
| 23 | Écrans d'envoi | A | orange, D11 | lecture complète ; gestes refusés après coup |
| 24 | Écrans d'envoi | O L | vert, D11 | refus expliqué, jamais présenté comme une panne (t6 levé) ; menu sans l'espace Envoi (t5 levé) |
| 25 | 34 écrans à 390 px | P A O | vert | aucun débordement, aucune exception |
| 26 | Deux personnes modifient la même fiche, la même liste | P et A | vert | « modifiée par quelqu'un d'autre », rien d'écrasé (t3, t3 bis pour les listes) |
| 27 | Entreprise vers affaire, double clic | P | vert | une seule affaire, retrouvée dans Affaires |
| 28 | Note commencée puis Échap ; déjà connecté sur `/login` ; boîte inconnue | P | vert | avertissement ; redirection ; « introuvable » (t11, t20, t21 levés) |
| 29 | Demande d'accès (RGPD) | P | vert | le dossier contient notre message, la réponse reçue et la nôtre ; lien falsifié 404 |
| 30 | Export des entreprises | P | vert | aucune adresse opposée ; domaine opposé vidé ; organisations opposées ou à ne pas démarcher absentes |
| 31 | Segment (audience) : aperçu, création, mise à jour | P | vert | personnes opposées non lues ; 11 exclues, avec la raison |
| 32 | « À traiter » : doublons, effacements | P | vert | trois fusions, une quatrième annulée |
| 33 | Journal du CRM, journal des actions | P A | vert, D12 | O et L : refus expliqué |
| 34 | Couverture | P | vert | 48 entreprises, prochaine zone proposée ; fond de carte absent, dit en français |

## 3. Une personne opposée revient-elle ?

| Refus posé par | Retirée de la campagne | Export, segment | Nouvel ajout ou import à la même adresse |
|---|---|---|---|
| Registre : adresse, domaine, organisation | oui | oui | refusé pour le domaine |
| Import d'une liste de refus | oui | oui | non joué |
| Demande RGPD : opposition, effacement | oui | oui | refusé pour l'effacement (ajout et import) |
| Effacement reçu du site | oui | oui | refusé |
| « À ne pas démarcher » | oui | oui | non joué |
| Fiche : « Mettre l'e-mail à l'écart » | oui | oui | non joué |
| STOP, lien, un clic, plainte | oui | oui (STOP, lien, plainte) | non joué |
| Téléphone seul | non, voulu : appel et SMS fermés | sans objet | sans objet |

Après une fusion puis son annulation, le refus reste en place. **Mais** le refus suit l'adresse, pas la personne : voir D3.

## 4. Défauts

### Bloquants

- **D1. Aucun message ne peut partir d'un espace neuf réglé à l'écran.** Chaque message exige un « bloc d'information (art. 14) » ; l'écran le montre mais n'offre aucun champ pour l'écrire.
  *Revoir* : espace neuf, Réglages d'envoi, Identité de l'expéditeur, tout remplir, enregistrer (« Identité enregistrée »), puis `envoi:temoins-envoyer` : « non envoyé » pour les 6.
  L'assistant ne prévient pas : « Identité de l'expéditeur : non évalué à la création ». Contourné ici par un appel direct à l'API. Fichiers : `IdentitePage.tsx`, `SourceExpeditionDb.php`.
- **D2. La prospection des entreprises ordinaires ne peut pas être ouverte.** `envoi:segment-entreprises <espace> ouvrir` répond toujours « Ouverture refusée », sans condition à remplir. C'est un verrou écrit
  exprès (apporteurs à ne pas démarcher), mais aucun autre chemin n'existe : en production, une campagne vers ces entreprises ne servirait personne. À décider, puis à coder.
- **D3. Une personne qui a dit STOP peut être recontactée par une fiche en double.** Vu, avec un vrai départ vers le faux moteur.
  *Revoir* : une personne répond « STOP » ; la même (même nom, même téléphone, même profil) existe sur une fiche en double de son entreprise, avec une autre adresse et un autre SIREN. Nouvelle campagne sur cette fiche :
  « joignable », et le message part. Cinq doubles sur six étaient joignables, dont celui d'une personne effacée. L'écran de cette dernière dit « Appel : opposé, registre » mais « E-mail : ouvert ».
  Sans SIREN, ces doubles restaient « hors de tout segment », donc non joignables. La fusion n'aide pas : elle est refusée (« Deux personnes homonymes […] : à régler à la main d'abord »), sans geste proposé.
  Attendu : au minimum, retenir un envoi quand le nom et le téléphone (ou le profil) sont ceux d'une personne opposée.

### Gênants

- **D4. Domaine de moins de 21 jours : tout est retenu, en silence.** La campagne reste « En cours », chaque personne « En attente du départ », le domaine « Bon », le feu vert « prêt ». L'âge compte depuis l'ajout dans
  le CRM, sans champ pour l'achat. Après dix reports, chaque inscription est arrêtée pour de bon (lu dans le code). *Revoir* : ajouter un domaine, lancer une campagne la même semaine.
  Même silence le 06/01, dix messages reportés par la passerelle, rien à l'écran de la campagne. Cause probable, non prouvée :
  les boîtes témoins n'avaient pas été relues ce jour-là dans le banc ; tout est reparti le lendemain après leur relève.
- **D5. Feu vert : la « batterie fraîche » est rouge environ 45 minutes par heure**, même juste après avoir relancé les contrôles comme l'écran le demande. *Revoir* : relancer `envoi:controle-dns` et
  `envoi:listes-noires:controler` à 14 h 02, 14 h 12, 14 h 22 : toujours « À faire » ; vert à 14 h 50. Cause : un état inchangé des listes n'est réécrit qu'une fois par heure (`DepotControlesDb`).
  Bloque aussi l'essai aux témoins avant le feu vert.
- **D6. « Dès la validation » ne fait rien partir.** Après le code, la campagne reste « Programmée » ; il faut encore l'ouvrir et cliquer « Lancer », avec un second code. Ni l'assistant ni la liste ne le disent.
- **D9. Résultats : la boîte est faussée.** Écran Résultats, « Par boîte » : 0 réponse et 0 % de refus pour chaque boîte, 2 réponses et 1 plainte sous « Retours non rattachés à une boîte ». L'onglet « Par boîte » de la
  campagne donne, lui, 2 réponses et 1 refus. Sur la fiche de campagne : « Rebonds 3 durs » mais « Refusés 1 » ; l'onglet « Par message » et « Envoyés par jour » restent vides (listes vides en dur, `LectureCampagnes::fiche`).
- **D10. « À rattacher » : la création échoue sans la raison.** Avec une organisation inconnue du CRM, le serveur demande « une organisation déjà connue », l'écran dit « Vérifiez les champs ». L'organisation n'est pas marquée obligatoire.
- **D11. Gestes proposés puis refusés.** L'administrateur voit « Reprendre », « Terminer », « Arrêter », « STOP » ; tout est refusé après confirmation. Pour STOP, l'écran dit « Réessayez » au lieu de dire qu'il n'a pas le droit :
  un refus reçu par ce collaborateur n'est pas enregistré. « Tout arrêter » est montré à l'opérateur et au lecteur ; refusé au lecteur.

### Cosmétiques

- **D7. Durée annoncée trop belle** : l'assistant dit « 80 par jour, 1 jour pour tout envoyer » ; l'étape 4 dit 30, la page Chauffe 20. La « fin prévue » ne compte pas les relances.
- **D8.** Page Boîtes : « 7 envoyés sur 40 possibles » alors que le plafond du jour, 7, est atteint ; « En chauffe : 0 » quand la page Chauffe en compte 2.
- **D12.** Registre : une adresse ajoutée ou importée à la main est notée « Demande RGPD ». Journal : « champs › 0 : first_name », `envoi.brouillon.valider`. DMARC « rejet » sur Domaines, « inconnu » sur Santé.
  « Puis-je écrire à… ? » dit « adresse pas connue » pour une entreprise à ne pas démarcher. Campagnes : « Programmées 1 » avec « Rien de programmé ». Couverture : « 1 zones ».

## 5. Pas vérifié

- **Vrais** DNS, boîtes, serveur d'envoi, listes noires, courriels ; arrivée en boîte de réception ; vraie carte de France.
- Vrai téléphone, Firefox, WebKit, lecteur d'écran ; très gros volume (bilan § 4, points 8 à 10).
- LinkedIn : une personne ajoutée est restée hors de la file ; le refus par profil n'a pas été rejoué. Canaux du site : seuls l'effacement et « à ne pas démarcher » l'ont été.
- Contrôle des liens et autorisation, campagne vers les apporteurs, message d'information, coffre des candidats, SMS : pas rejoués.
- Même saisie écrasée (t3 bis) : seules la personne et la liste ont été rejouées, pas réglages, secteurs, segments, sites, événements, fédérations. D3 du bilan (journaliste) : pas rejoué.
- Alertes par courriel (éteintes dans le banc). Séparation des espaces A et B : pas rejouée. Suite d'essais du dépôt : pas lancée, seuls des documents changent.

## 6. Prêt pour la production ?

| Version | Réponse | Pourquoi |
|---|---|---|
| Module d'envoi | **non** | D1 empêche tout départ, D2 la prospection des entreprises ordinaires ; D3 peut recontacter une personne opposée. D4 à D6 à régler avant le jour J |
| V3 | **oui sauf** l'envoi, D3 et D10 | fiche, canaux, dossier d'accès, export et segments : vus fonctionner |
| V4 | **oui sauf** D11, D12 et ce que le § 5 liste | affaires, « à traiter », fusion, journal, couverture et téléphone (émulé) : vus fonctionner |

## 7. Scripts

`docs/recettes/banc-finale-v3-v4/` : navigation avec double authentification (`nav.js`), faux courriels reçus (`courrier.py`), avance de l'horloge (`courir`), contrôle « qui a reçu quoi après son refus »
(`controle.py`). Ils supposent un banc local dans `/srv/recette/banc` ; ils ne le montent pas.
