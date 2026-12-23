# Consignes des routines (16/12)

## Règles communes

Dépôt axion-crm-pro (PUBLIC : aucun secret, aucune donnée personnelle, aucune valeur réelle). Lis AGENTS.md / CLAUDE.md du dépôt. Spécification : les fiches citées (titres ci-dessous) ; cherche dans docs/ du dépôt leur détail, sinon déduis-le du code existant et écris tes hypothèses dans la PR. Branche partie de origin/main (ou de la branche d'une PR ouverte dont tu dépends : dis-le dans la PR et mets-la en base). Si le travail existe déjà dans une branche ou sur main, complète-le sans le refaire. Test d'abord, tests PHP/frontend ajoutés, aucun test affaibli. Migrations : additives, RLS forcée, down(), jamais d'effacement de données, ajoutées au filet NR-17. Aucune fonction d'envoi réel, aucun appel téléphonique. Ne touche pas .github. Ouvre UNE PR en BROUILLON, ne la fusionne pas. Commits terminés par 'Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>', description de PR terminée par '🤖 Generated with [Claude Code](https://claude.com/claude-code)'.

## ingestion-v2-03-04

V2-03 et V2-04 : recevoir les prospects collectés (ingestion dans commerciaux_collectes et commerciaux_collectes_sources, PR #868 comme base si non fusionnée) : normalisation, dédoublonnage, provenance, oppositions respectées, rien n'est jamais effacé. Branche claude/v2-03-04-ingestion. Préfixe de migration 2026_12_17_01xxxx.

## prospects-api-ecrans

V2-07 puis V2-08 : API des prospects apporteurs d'affaires (liste, fiche, corriger, rattacher, exporter) puis rubrique « Prospects apporteurs d'affaires » (liste par site de collecte), permissions, menu, cloisonnement par workspace. Base : branche de la PR #868. Préfixe 2026_12_17_02xxxx.

## segments

V2-13, V2-49 : segments de prospects avec canal (e-mail, téléphone, sms préparé), migration puis critère « canal disponible » ; puis V2-14 : écran des segments, bandeau « les appels viendront plus tard ». Préfixe 2026_12_17_03xxxx.

## canaux-opposition

V2-46, V2-48, V2-10, V2-47, V2-11 : champs dérivés canaux_disponibles ; base légale et consentement par canal ; opposition « telephone » (migration seule dans son propre commit) ; opposition par canal (e-mail, SMS, appel) contrôlée à l'ingestion. Une opposition ne supprime rien. Base : branche de la PR #868. Préfixe 2026_12_17_04xxxx.

## medias-podcast

V2-51, V2-52m, V2-52 : liste des catégories de médias dans le code, nouveau type « podcast » (migration de la contrainte), Taxonomy, import, rattrapage. Puis V2-53 (filtres par catégorie et compteurs). Préfixe 2026_12_17_05xxxx.

## medias-ecrans

V2-58, V2-56, V2-54, V2-55 : écran Médias à onglets (dont communiqués envoyés = /presse/envois), fiche média à onglets avec échanges, « journalistes à rattacher » (3 piles) sur l'API existante, entrée de menu derrière drapeau. N'utilise que les API existantes. Aucune donnée personnelle dans les tests.

## reseau-apporteurs

V2-18, V2-19, V2-20 : ADR « l'apporteur sous contrat entre au CRM Pro » ; garde de test « un seul calculateur de commission » (le CRM ne calcule aucune commission) ; espace « reseau-apporteurs » et table des apporteurs (RLS forcée, jamais d'IBAN ni de pièce d'identité). Puis V2-21 : réception signée « reseau_apporteur_synchro » (drapeau fermé = 503). Préfixe 2026_12_17_06xxxx.

## ne-pas-demarcher

V2-38, V2-39 : table des entreprises à ne pas démarcher (migration), réception signée de la liste (SIREN/SIRET + date de fin, sans motif, drapeau fermé = 503) et exclusion à la sélection dans l'Envoi. Préfixe 2026_12_17_07xxxx.

## confort-kanban-opportunites

V4-19, V4-20, V4-21, V4-22 : compléter l'existant frontend/src/features/crm (Kanban, opportunités complètes, rendez-vous Calendly visibles). Lis d'abord ce qui existe, ne refais rien. Préfixe 2026_12_17_08xxxx.

## executeur-collecte

V2-17b puis V2-17c : canal signé collecte/v1 (travail tiré par l'exécuteur, résultats renvoyés, rejeu refusé, drapeau fermé par défaut) puis exécuteur Node + Playwright dans workers/ (tirage, respect de robots.txt, anti-SSRF, rythme limité). Aucun passage réel. Préfixe 2026_12_17_09xxxx.

## qualite-menage

V4-25 (champs de suivi des tentatives de contact), V1-14 (ménage en 4 temps sans rien effacer : archive datée, aucune suppression) et V1-06 (trouve pourquoi le contrôle « Security » échoue, issue #180, et corrige les dépendances ou le code, sans .github). Trois PR séparées, toutes en brouillon. Préfixe 2026_12_17_10xxxx.

## reglages-notice

V2-12 (notice d'information publique des personnes collectées et mention au registre des traitements, texte à faire valider par Williams) et V4-14 (éditeur de recette à l'écran, formulaire vers recette.v2 ; base : branche de la PR #873). Deux PR séparées.

## lots-23-12 (consignes du 23/12, PC 3)

Règles : FRANÇAIS ; dépôt PUBLIC (aucun secret, aucune donnée personnelle ; tests en *.example/*.test, 192.0.2.0/24) ; aucun envoi réel (ENVOI_REEL_ACTIF reste false) ; rien n'est supprimé (S8) ; nouvelle route = GardesPermissionsRoutesTest + nr20-routes.json ; nouveau workflow = instantané nr18 ; PHPStan 8 ; une migration au plus par PR, numéro donné dans la consigne ; PR en BROUILLON ; une seule poussée ; tsc/lint/tests ciblés avant.

### V2-04 : Ingestion 2/2 : provenance par champ, propositions sur conflit, fusion proposée (jamais automatique)
Vous savez d'où vient chaque information. En cas de désaccord ou de doublon, la console propose et vous décidez.

### V2-36c : CRM : recevoir les indicateurs (`reseau_apporteur_indicateurs`, 503 tant que fermé) et constructeur de segments libre (K-quater), critères DÉCLARÉS DANS UN REGISTRE (nom, type, source : en ajouter un = une entrée, pas de refonte de l'écran ; les critères d'usage de l'espace restent refusés par une liste d'interdits) : critères combinables CA sur une période choisie entre X et Y €, nombre de ventes, « actif » (≥ 1 €), nombre de cooptations, date de contresignature, département, état du contrat ; X, Y et la période saisis à chaque campagne ; garde-fous révisés G1, G2, G5, G7, G8, G9, G12, G14-G17 (`11-VERIFICATION-CROISEE-FINALE.md` §5) : garde de CONTENU (aucun objectif chiffré imposé, aucune obligation), validation journalisée par Will, désinscription en un clic, aucun envoi déclenché par un critère ; population = apporteurs au contrat contresignés seulement (Q2)
Vous combinez des critères (ventes sur une période, cooptations, département, etc.) à chaque campagne, sans déclencher d'envoi automatique.

### ENV-L1-ETIQ : Lot 1 : étiquettes d'envoi (convention tenant <espace>.<source>, un seul handler Lua, sources.json, rebase #910 refaite)
Chaque message porte son espace et sa source IP, vérifiés côté serveur d'envoi, sans aucune fuite d'en-tête.

### ENV-L1B : Lot 1 bis : plafonds et garde-fous côté serveur d'envoi (limites.json hors de portée du CRM)
Le serveur d'envoi refuse seul ce qui dépasse les plafonds, même si le CRM se trompe. À déployer avant ENVOI_REEL_ACTIF.

### ENV-L1-BANC : Lot 1 : banc d'essai KumoMTA (sans envoi réel)
Un banc local reçoit les messages de test : aucun e-mail réel ne part.

### ENV-L1-EVT : Lot 1 : événements du serveur d'envoi (table M-E1 alignée sur les types réels, empreinte HMAC)
Livrés, rebonds, reports remontent au CRM sans jamais garder l'adresse en clair.

### ENV-L5B : Lot 5 bis : contrôle des liens, type de campagne déduit, forçage tracé
Le premier mail à froid est bloqué s'il contient des liens à risque ; le forçage est réservé à l'opérateur.

### Plan d'envoi (extrait)
# Plan d'implémentation : envoi grand volume, CRM Pro (17/12/2026)

Statut : plan de conception (agent concepteur Opus, version condensée par la session CRM). Rien n'est codé. Dépôt CRM PUBLIC : ce plan reste dans le dépôt privé, aucun secret.
Source : PLAN-ETUDE-V5.md §13, rapports 1 à 12 (le rapport 10 fait foi sur les chiffres ; le rapport 11 se trompe sur DMARC : LecteurRapportDmarc n'a aucun appelant). Code relu sur origin/main 9dfc1ee (17/12).
Verrous : seul Will pose ENVOI_REEL_ACTIF (config/envoi.php:19), ainsi que ENVOI_RELEVE_ACTIF, ENVOI_TEMOINS_RELEVE_ACTIF, ENVOI_K1_ACTIF, ENVOI_SANTE_ACTIF. Aucun envoi réel avant la fusion du lot 1 bis ET le banc KumoMTA (lot 1). Règle S8 : rien n'est supprimé, une opposition écarte.

## 2. Lots
**Lot 0 (S)** cadrage : annonce, rebasage des 5 PR empilées. Sonnet.

**Lot 1 sécurité de l'envoi (conception détaillée, audit Opus)**
- 1.a ENV-L1-ETIQ (infra, sans migration) : `id_injection` envoyé (Passerelle.php:367) ; `etiquettes.lua` appelé par UN SEUL handler commun dans dkim.lua (en Lua KumoMTA un second handler remplace le premier) : lit X-Tenant/X-Campaign, pose les métas (tenant=espace, campaign=id_injection), RETIRE les en-têtes, puis signe DKIM. Point d'audit : une file par message à 10 000 (sinon campaign = campagne CRM + liste de retrait de la passerelle). À fusionner avec #910 (X-Envoi-Source). Tests : PHPUnit via Passerelle::injecter ; banc : le puits ne reçoit ni X-Tenant ni X-Campaign, suspend et bounce effectifs.
- 1.b ENV-L1-EVT (avec M-E1) : relais loghook avec point d'entrée (éteint par défaut) ; commande `envoi:tirer-evenements` chaque minute (withoutOverlapping, onOneServer) via TireurEvenements ; curseur = max(sequence) ; changement d'époque = alerte + reprise ; `rebond_dur` → email_suppressions + AppliquerRetour ; interrupteur ENVOI_K1_ACTIF. Pas de DSN générés.
- 1.c ENV-L1-DESINSC (sans migration) : `JetonDesinscription::url($ws,$ref,$domaineEnvoi)` ; hôte `<prefixe>.<domaineEnvoi>` accepté seulement si le domaine est dans `envoi_domaines` (liste fermée) ; opposition toujours GLOBALE ; garde d'hôte limitée à la route désinscription ; interrupteur ENVOI_DESINSCRIPTION_PAR_DOMAINE (faux par défaut) ; CNAME et TLS faits par Will.
- 1.d ENV-L1-BANC (infra) : service kumomta + passerelle + relais dans le banc ; scénarios K10-1 à K10-7 (pas de X-Tenant, suspend, bounce, 5.1.1 remonté, report, DKIM échec fermé, zéro sortie Internet).
- ENV-L1-FLUX (S) : api.ts envoie `flux` + test.
Taille M chacun ; Sonnet + concepteur/auditeur Opus pour 1.a, 1.b, 1.c.

**Lot 1 bis anti-abus côté serveur (conception détaillée, audit Opus OBLIGATOIRE)**
Fichier LOCAL `/etc/axion-envoi/passerelle/limites.json` (root, 0644, lecture seule dans le conteneur ; le CRM ne peut pas l'écrire) : domaines_from, hotes_liens, domaines_interdits, plafonds jour/heure/domaine/global, débit minute, domaines_suspendus. Absent ou invalide = 503 (échec fermé). Classes `Limites` et `ControleAbus` appelées dans `injecter` après validation, avant `reserverInjection` : From/Return-Path dans la liste (sinon 422 + alerte) ; liens décodés (QP, base64, ≤1 Mo), hôtes autorisés seulement ; compteurs SQLite BEGIN IMMEDIATE ; dépassement = 429 + pause tenant + alerte ; place rendue si le moteur répond 4xx. A4 : GET /v1/compteurs + commande CRM horaire `envoi:rapprocher-volumes` (écart >2 % ou >20 → ToutArreter). Aucune migration, aucun interrupteur : garde toujours active, à déployer AVANT ENVOI_REEL_ACTIF. Monter un palier = Will édite limites.json (1 000, 2 000, 5 000, 10 000). Taille M+. Audit : multipart imbriqué, IDN, entités HTML, course entre requêtes, plafond serveur ≥ plafond CRM.

**Lot 2 plafonds (L, M-E2)** : reprise de #904 ; une source `PlafondsEnvoi` remplace chaque 300 (liste du rapport 1 §3) ; plafond matériel = min(IP, domaines, boîtes) puis MIN avec plafond dur ; unifier 125/150/25 ; PALIER_MAX, BOITES_MAX, fourre-tout réglables ; `POST /envoi/plafonds/demande-montee` = DEMANDE journalisée, appliquée par Will. Test d'architecture : plus de `300` hors PlafondsEnvoi.
**Lot 3 freins (L, après 1.b)** : reprise de #906 ; frein humain proportionnel (plancher n≥20), reports réels, recul/reprise après 3 jours verts, règles R1 à R21 en table pure, levée de pause journalisée. ENVOI_SANTE_ACTIF.
**Lot 4 pool et rotation (L)** : reprise de #902/#903/#910/#911 ; SourceExpeditionDb + ChoixCouple + affectations (même couple 30 jours par entreprise) ; domaine clients exclu à froid ; `get_egress_pool` par source ; shaping par fournisseur ; R15 ; routes GET /envoi/pools, POST membres (confirmation forte).
**Lot 4 bis droits fins et 2FA forte (M+, M-E3, conception détaillée, audit Opus)** : permissions envoi.view / reponses.traiter / campagnes.lancer / infra.gerer ; « opérateur plateforme » = liste d'identifiants dans ENVOI_OPERATEURS_PLATEFORME posée par Will (jamais une permission, vide = fermé) ; `POST /envoi/confirmation-forte` (TOTP seulement, pas code de secours ni courriel, même code refusé deux fois, session régénérée) ; middleware `confirmation-forte:5` ; jetons API refusés ; journal en ajout seul. Doit précéder les gestes des lots 2, 3, 4, 5, 5 bis.
**Lot 5 console (L, 6 à 8 PR)** : témoins 14 jours, listes noires sur la cloche Socle, pauses visibles, palier borné, bandeau « mesure partielle », échéances J-90/60/30/7 (M-E6), empreinte DNS, lecture DMARC (Opus : zip bomb, XML), Spamhaus DQS (clé en environnement), assistant « ajouter un domaine », écrans Accueil/Chauffe/Alertes/Carte/Journal/Glossaire ; pages en lazy, limite 75 Ko gzip par route en CI ; contrats OpenAPI d'abord, MSW contrôlé contre l'OpenAPI (aurait attrapé le bug `flux`) ; a11y.
**Lot 5 bis liens, type de campagne, forçage (L, M-E4, conception détaillée, audit Opus)** : type déduit des données (relance = tous ont répondu ; clients = statut client + domaine réservé ; contenu_demande = preuve datée ; sinon prospection_froid), jamais déclaré ; `ControleurLiens` déterministe sur le message FINAL : niveau 1 non forçable (raccourcisseur, traqueur, hôte listé DBL/SURBL, lien injoignable), niveau 2 forçable (lien dans le 1er mail à froid, hôte hors domaine d'envoi, lien vers le site principal), niveau 3 avertissement ; ControleurContenu l.78-81 remplacé par ReglesDomainesInterdits : le TEXTE « Axion-IA.com » autorisé dès le 1er mail, un LIEN vers axion-ia.com seulement en `clients` ou forcé ; « Grenoble » inchangé ; forçage = opérateur + confirmation forte + pas de jeton API, lié à (campagne, version, empreinte des liens), revérifié à chaque message ; surveillance DBL/SURBL toutes les 15 min (dont axion-ia.com), sonde HTTP horaire, suspension automatique, reprise manuelle ; interrupteur ENVOI_CONTROLE_LIENS (avertir puis bloquer).
**Lot 6 vérification d'adresses (L, M-E7)** couches C0 à C6 (verdict en INSERT seul) ; sonde SMTP sur serveur séparé, jamais d'IP d'envoi ; ENVOI_SONDE_ACTIF ; registre RGPD art. 30.
**Lot 7 variantes (L, M-E8)** blocs versionnés, choix déterministe, rédaction via ClientClaude/BudgetClaude (poste `redaction`), validation de Will bloc par bloc.
**Lot 8 CRM (L, M-E9)** partie bloquante avant 1 000/j : repos entre campagnes, mémoire des refus (12 mois) et du « pas maintenant » (90 j), pression par entreprise ; avant 10 000/j : journal des oppositions copié hors base et rejoué après restauration ; ensuite attribution des réponses, journal unique, conservation DOCUMENTÉE sans purge (S8), test de charge 10 000.
**Hors CRM (Will)** : serveur d'envoi (IP contiguës, PTR, port 25 ~1 mois chez Hetzner), serveur de sonde, boîtes témoins (Orange, Free, SFR), boîte DMARC, vrai site par domaine, Cloudflare lecture, second canal d'alerte, achat des domaines ≥30 jours avant.

## 7. Audit Opus du 17/12 (lots 1, 1 bis, 4 bis, 5 bis) : CORRECTIFS A APPLIQUER AU PLAN
BLOQUANTS
- 1.a : #910 pose `tenant` = source IP alors que pause/retrait visent `tenant = ws` (KumoHttp.php:66-73) : une seule convention (ex. `tenant = ws:source`, pause/retrait en boucle sur les sources) a trancher par concepteur Opus AVANT de fusionner #910.
- 1.a : deux chemins d'injection (ecouteur SMTP Python de #910 vs passerelle PHP). Porter #910 dans Passerelle.php/KumoHttp.php, declarer l'ecouteur Python retire ou le soumettre au 1 bis.
- 1.a : Validateur.php:71 refuse x-envoi-* mais pas X-Tenant/X-Campaign : 422 si presents dans le message ; Lua rejette absent ou double.
- 1.b : types serveur = reception, livre, rebond_dur, rebond_mou, report, inconnu, alerte_config (Ingestion.php:12) : aligner le CHECK de M-E1 (sinon curseur bloque).
- 4 bis : FAILLE SUR MAIN : /auth/2fa/setup exempte du controle 2FA (EnsureTwoFactorPassed.php:41) et startEnrolment remplace totp_secret meme si la 2FA est active (TwoFactorService.php:53-55). Corriger tout de suite : refuser setup/confirm si totp_enabled_at pose ; re-enrolement par confirmation forte + alerte.
IMPORTANTS
- 1.a/1.b : etiquettes.lua pose aussi `id_injection` et `espace` (loghook.lua:44) ; get_queue_config unique (loghook.lua:71 vs #910).
- 1.b : /v1/evenements ne sort que event_id, seq, type, id_injection, observation : retirer code_smtp/fournisseur de M-E1 ou changer le contrat ; traiter 410 rejeu_hors_fenetre (72 h) et 500 sequence_incoherente = alerte + ToutArreter ; empreinte = HMAC a cle secrete (pas SHA-256 simple) ; verifier DETTE K7-D1.
- 1.c : route non authentifiee + RLS : l'espace vient du jeton signe ; domaine retire = marque « retire », jamais supprime (S8), CNAME garde, liens deja envoyes valides.
- 1 bis : compter dans la branche executer (pas avant reserverInjection), rendre la place a chaque rendreInjection (l.360, 370, 383, 387), garder sur « incertaine » ; erreurs dediees (plafond, from_interdit, lien_interdit) que le CRM classe SANS jamais ecarter le contact (S8) ; pause anti-abus = drapeau local passerelle leve par Will seul (la reprise CRM ne doit pas la lever) ; hotes_liens couvre List-Unsubscribe par domaine + images (src, CSS url()) ; declencheur ecart « > 2 % ET > 20 » ; /v1/sante expose limites_version exige avant ENVOI_REEL_ACTIF ; schema strict de limites.json.
- 4 bis : verify sans memoire du pas TOTP + codes de secours : verification a part, dernier pas stocke atomiquement ; refuser PersonalAccessToken par instanceof (cookie Sanctum = TransientToken) ; operateurs par id immuable ; confirmation liee a utilisateur + session + geste ; M-E3 a placer juste apres M-E1 (ajouter au §3).
- 5 bis : statut client journalise et pose sous confirmation forte ; « relance » exclut les reponses automatiques ; forçage lie a l'ensemble des HOTES, une variable de fusion ne produit jamais un hote ; l'ecran dit qu'un forçage CRM est sans effet tant que l'hote n'est pas dans limites.json.
SOLIDE : citations exactes, echec ferme limites.json, operateur hors permissions, empreinte, GRANT minimal, handler Lua unique, opposition globale.

## 8. Decision de conception du 17/12 (concepteur Opus) : tenant, chemin d'injection, rebasage
- Convention : tenant = "<ws>.<source>" (UUID, source ^[a-z0-9][a-z0-9-]{0,30}$), campaign = id_injection. Pas de ':' ni '@' ni '!'. La passerelle compose, le Lua verifie et decoupe.
- Liste unique des sources : /etc/axion-envoi/sources.json (8 max, lecture seule dans kumomta et passerelle, invalide = echec ferme).
- Pause : boucle suspend sur toutes les sources. Retrait : un seul bounce campaign:<id> sans tenant, seulement si la cible appartient a l'espace. 503 espace_en_pause si suspension active. Plusieurs sources sans champ source = 503 source_requise (jusqu'au lot 4).
- Ecouteur SMTP Python : declare RETIRE (code garde, README « RETIRE 17/12 »), les changements Python de #910 abandonnes. Chemin unique = passerelle PHP.
- #910 refaite : sources.lua, etiquettes.lua (un X-Tenant + un X-Campaign sinon 550 ; pose tenant, campaign, espace, id_injection ; retire les en-tetes), dkim.lua appelle etiquettes.poser dans les 2 handlers, un seul get_queue_config, Validateur 422 si x-tenant/x-campaign. Auditeur Opus obligatoire.
- A verifier : classement CRM des 503 (reessayer, jamais ecarter le contact, S8) ; fonctions Lua d'en-tetes et kumo.json_load contre la version KumoMTA epinglee (K7-D2, au banc).
- Rebasage : #902 et #903 en parallele (#902 d'abord), puis apres fusion de #902 : git rebase --onto origin/main 589580554 <branche> pour #906, #904, #910. #906 reste brouillon jusqu'au lot 3. #904 : 2 migrations en une (M-E2), dans la file des migrations.
- Questions a Will : (a) retirer l'ecouteur Python (reco oui) ; (b) 8 sources IP max par serveur.

### Garde-fous des campagnes K-quater (font foi)
## 5. Garde-fous des campagnes révisés pour K-quater (font foi ; matrice `00` §GF)

| # | Sort | Garde-fou |
|---|---|---|
| G1 | gardé | Contenu d'information, d'animation ou de proposition facultative ; jamais d'obligation |
| G2 | gardé | Garde lexicale (+ « objectif », « vous devez », « il faut », « minimum ») ; montant refusé s'il est présenté comme un objectif |
| G3 | **retiré** | « Même texte pour toutes les tranches » |
| G4 | **retiré** | Liste fermée de 4 critères (remplacée par G16) |
| G5 | gardé | Validation humaine journalisée (qui, quand, texte, critères) |
| G6 | **retiré** | 1 sollicitation par mois (pas une règle de contenu) |
| G7 | gardé | Désinscription en un clic, sans toucher les e-mails du contrat |
| G8 | gardé | Aucun suivi individuel d'ouverture ni de clic |
| G9 | gardé | Indicateurs lus par le seul constructeur de segments, jamais affichés sur une fiche |
| G10 | **question Q2** | Consentement préalable ou désinscription seule |
| G11 | assoupli | < 10 destinataires = avertissement journalisé |
| G12 | gardé | Aucune prime ni avantage d'argent créé par une campagne CRM |
| G13 | **retiré** | « Maximum atteint » (le CA suit la réalité) |
| G14 | gardé | Flux `reseau` distinct |
| G15 | **nouveau** | Aucun envoi déclenché automatiquement par un critère |
| G16 | **nouveau** | Critères permis : ventes réelles, cooptations, date, département, état du contrat ; usage de l'espace interdit |
| G17 | **nouveau** | Jamais d'IBAN, de taux, de palier ni de ligne de commission |

Risque résiduel : des indicateurs de vente existent dans un outil marketing. C'est le choix de Will (K-quater, confirmé côté dc dans `RETOURS-WILL-MAQUETTES-V1.md` §11), tracé par G5.

**Note à challenges-2027 et à dc** : leur règle « jamais cibler l'inactivité » (P0 J1, K-07) est tranchée par Will. Le ciblage par les ventes, y compris 0 €, est voulu ; le garde-fou porte sur le contenu.


## Gardes souvent oubliées (ajouté le 23/12/2026)

Ces gardes sont hors du dossier `NonRegression`. Joue-les avant de pousser, en plus de la suite complète.

- **Nouvelle commande artisan** : la déclarer dans `RegistreCollectes` (`SYSTEMES`, ou `HORS_COLLECTE` avec sa raison). Garde : `tests/Feature/Collecte/RegistreCollectesGardeTest`.
- **Lecture `DB::table` d'une table à `deleted_at`** : nommer `deleted_at` dans la requête. Ne pas relever le plafond sans raison écrite. Garde : `tests/Feature/Auth/EffacementDouxPorteeAgent35Test`.
- **Fichier de données (json, csv, yaml…)** : aucune clé `nom` ni `prenom`, même pour une campagne ou un titre fictif. Garde : `bash infra/scripts/garde-donnees-personnelles.sh`. Ne pas y ajouter d'exception.
