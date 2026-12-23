# Corrections à appliquer aux fiches PR-1 à PR-16 (chantier e-mails)

Note de documentation seule, à lire avant de coder. Aucun code applicatif n'est touché.

Limite : les fiches PR-1 à PR-16 ne sont pas dans le dépôt (recherche dans `docs/`, `spec/` et les branches distantes). Chaque correction ci-dessous dit donc ce que la fiche doit changer. Elle s'appuie sur ce que le code existant contient vraiment. À rapprocher des fiches avant de coder.

## 1. PR-3 : ne pas recréer le réglage de pression

Le réglage existe déjà : `pression_max_par_organisation_30j`.
- Règles : `backend/app/Envoi/Reglages/ReglesPrudence.php`. Défaut 3. Les bornes et le durcissement coexistent : `invalide()` impose un entier entre 1 et 10, `durcir()` n'accepte qu'une valeur égale ou plus basse.
- Écriture : `backend/app/Http/Controllers/Api/EnvoiReglagesController.php`.
- Écran : `frontend/src/features/envoi/reglages/ReglesPrudencePage.tsx`. Type : `frontend/src/features/envoi/api/conformite.d.ts`.

Correction : retirer de PR-3 toute création de ce réglage ou de ses bornes.

Sur `main`, ce réglage n'est lu nulle part hors des réglages (contrôleur, écrans, démo) : **il n'est appliqué à aucun envoi**. La fiche qui doit l'appliquer le dit, avec son test.

## 2. PR-5, PR-7, PR-8 : le registre anti-doublon existe, ne pas en créer un second

Le registre est sur `main` (PR-5 #964, PR-6 #978, PR-8 #1003, garde #996) :
- Migrations `2026_12_22_000500_envoi_registre.php` et `2026_12_22_000600_envoi_registre_masquage.php`.
- Tables : `envoi_departs` (un départ par message, porte la clé `cle_depart` et l'index anti-doublon), `envoi_contenus_envoyes` (objet et texte chiffrés), `envoi_registre_envois` (les messages partis), `envoi_lectures_contenu` (journal des déchiffrements).
- Code : `backend/app/Envoi/Registre/` (`GardeDepart`, `EmpreinteRegistre`, `LectureRegistre`, `MasquageRegistre`). `GardeDepart` est appelée dans `Sequenceur`.
- Commande `envoi:registre-rattraper`. Routes `POST /envoi/registre/export` et `POST /envoi/registre/contenus/{id}/lecture` (`backend/routes/envoi/registre.php`).

Tables d'injection, toujours utilisées à côté du registre :
- `envoi_messages` (`2026_11_10_000032_envoi_messages.php`) : un message par (inscription, étape), `UNIQUE (inscription_id, etape)`.
- `envoi_messages_envoyes` (`2026_11_10_000064_envoi_messages_envoyes.php`, index `2026_11_12_000130_envoi_messages_envoyes_index_injection.php`).
- `envoi_injections_smtp` (`2026_11_10_000041_envoi_injections_smtp.php`) et `envoi_injections_locales` (`2026_12_03_000080_envoi_injections_locales.php`, clé primaire `(workspace_id, cle_idempotence)`, ajout seul).

Clés : `seq-<inscription>-<rang>` vient de `Sequenceur::cleDepart()` ; elle est reprise par `enregistrerEnvoye()`, `RegistreInjectionsSequence` et, par expression régulière `^seq-<id>-[1-3]$`, par `backend/app/Envoi/Desinscription/EnvoiRetraitsDemandes.php`.

Correction : chaque fiche s'appuie sur ces tables et dit quelle clé elle y écrit. **Ni second registre, ni table parallèle.** Un nouveau préfixe de clé ne doit pas être lu par l'expression régulière ci-dessus. Migrations en ajouts seuls.

## 3. PR-2 : réutiliser le feu vert existant

Le feu vert existe déjà.
- Routes : `backend/routes/envoi/feu-vert.php` (`GET /envoi/feu-vert`, `POST /envoi/feu-vert/{code}/fait`, `POST /envoi/feu-vert/decision`).
- Contrôleur : `backend/app/Http/Controllers/Api/EnvoiFeuVertController.php`.
- Liste des points : `backend/app/Envoi/FeuVert/ListeFeuVert.php`, `backend/app/Envoi/FeuVert/CatalogueManuels.php`. Le point `auto.reel_actif_faux` contrôle `ENVOI_REEL_ACTIF`.
- Écran : `frontend/src/features/envoi/pilotage/FeuVertPage.tsx`. Route front : `/envoi/sante/feu-vert` dans `frontend/src/app/routeTree.tsx`.

Correction : PR-2 ajoute ses points au catalogue existant au lieu de créer un nouvel écran ou une nouvelle route de feu vert. Conserver `ENVOI_REEL_ACTIF=false`.

## 4. PR-10 : ne pas casser « Vérifier les DNS » ni la tâche planifiée

- Bouton : `frontend/src/features/envoi/infrastructure/DomainePage.tsx` (ligne 67), hook `useVerifierDns` dans `frontend/src/features/envoi/infrastructure/composants/api.ts`.
- Route : `POST /envoi/domaines/{id}/dns/verifier` (`backend/routes/envoi/infrastructure.php`, limitée par `throttle:envoi-dns-verifier`). Contrôleur `backend/app/Http/Controllers/Api/EnvoiInfrastructureEcrituresController.php` (`verifierDns`), service `backend/app/Envoi/Infrastructure/EcrituresInfrastructure.php`.
- Tâche planifiée : `backend/routes/console.php` (autour de la ligne 567), commande `envoi:controle-dns` (`backend/app/Envoi/Dns/ControleDnsCommande.php`), tous les jours à 05:45.
- Table : `envoi_controles_dns` (`2026_11_11_000110_envoi_controles_dns.php`). Le rôle applicatif n'a que SELECT et INSERT, et `down()` est inerte.

Correction : PR-10 garde la route, le bouton, la limite de débit et la signature `envoi:controle-dns`. Pas de renommage, pas de UPDATE ni DELETE sur `envoi_controles_dns`. Test non régressif sur le bouton et sur l'entrée planifiée avant toute modification.

## 5. Envoi individuel : à prévoir en PR dédiée

Aucune des 16 PR ne le crée. Dans le code :
- Le registre l'admet déjà : le CHECK `envoi_registre_envois.origine` accepte `campagne`, `sequence`, `individuel`, `presse`, `boite_externe`. **Aucune migration d'origine n'est à faire.**
- Aucun service ni aucune route d'envoi individuel n'existe.
- Les campagnes écartent les contacts presse (motif `presse`, `backend/app/Envoi/Campagnes/SelectionDestinataires.php`).

Correction : PR dédiées (hors PR-1 à PR-16), décrites dans `docs/conception/CONCEPTION-ENVOI-INDIVIDUEL-ET-REGISTRE.md` (PR #943). Mêmes garde-fous (opposition, RGPD, `ENVOI_REEL_ACTIF=false`). La décision de produit et juridique revient au responsable du projet.

## 6. PR-15 et PR-16 : découper les 3 lots G1 à G3

PR-15 et PR-16 couvrent chacune les trois lots G1, G2 et G3. Cela dépasse la limite de 250 à 400 lignes par PR (`CLAUDE.md`).

Correction : une PR par lot, soit PR-15a/b/c (G1, G2, G3) et PR-16a/b/c. Chaque sous-PR liste ses fichiers autorisés et part de `main`, sans empilement.

À trancher dans les consignes des routines (`docs/plans/CONSIGNES-ROUTINES.md`, branche `claude/consignes-routines`, absente de `main`) : elles permettent de partir de la branche d'une PR ouverte dont on dépend, `CLAUDE.md` interdit l'empilement. Cette note suit `CLAUDE.md`.
