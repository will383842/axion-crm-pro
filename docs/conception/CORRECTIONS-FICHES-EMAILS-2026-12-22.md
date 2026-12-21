# Corrections à appliquer aux fiches PR-1 à PR-16 (chantier e-mails)

Note de documentation seule, à lire avant de coder. Aucun code applicatif n'est touché.

Limite : les fiches PR-1 à PR-16 ne sont pas dans le dépôt (recherche dans `docs/`, `spec/` et les branches distantes). Chaque correction ci-dessous dit donc ce que la fiche doit changer. Elle s'appuie sur ce que le code existant contient vraiment. À rapprocher des fiches avant de coder.

## 1. PR-3 : ne crée pas le réglage de pression

Le réglage existe déjà : `pression_max_par_organisation_30j`.
- Règles et bornes : `backend/app/Envoi/Reglages/ReglesPrudence.php`. Défaut 3, sens « max » (on ne peut que durcir), contrôle d'entier minimum 1.
- Écriture : `backend/app/Http/Controllers/Api/EnvoiReglagesController.php`.
- Écran : `frontend/src/features/envoi/reglages/ReglesPrudencePage.tsx`. Type : `frontend/src/features/envoi/api/conformite.d.ts`.

Correction : retirer de PR-3 toute création d'un nouveau réglage de pression. Des bornes 1-10 seraient contraires à la règle « durcir seulement » : elles permettraient de réviser le plafond à la hausse. L'application de ce plafond à l'envoi relève de PR-7.

## 2. PR-5, PR-7, PR-8 : registre anti-doublon à articuler avec l'existant

Tables déjà en place (migrations dans `backend/database/migrations/`) :
- `envoi_messages` (`2026_11_10_000032_envoi_messages.php`) : un message par (inscription, étape), `UNIQUE (inscription_id, etape)`.
- `envoi_messages_envoyes` (`2026_11_10_000064_envoi_messages_envoyes.php`, index `2026_11_12_000130_envoi_messages_envoyes_index_injection.php`).
- `envoi_injections_smtp` (`2026_11_10_000041_envoi_injections_smtp.php`) et `envoi_injections_locales` (`2026_12_03_000080_envoi_injections_locales.php`, clé primaire `(workspace_id, cle_idempotence)`, ajout seul).

Clés : `seq-<inscription>-<rang>` est construite dans `backend/app/Envoi/Sequence/Sequenceur.php` (lignes 377, 526, 581). Le registre est `backend/app/Envoi/Sequence/RegistreInjectionsSequence.php`. `backend/app/Envoi/Desinscription/EnvoiRetraitsDemandes.php` relit ces clés par expression régulière `^seq-<id>-[1-3]$`.

Correction : chaque fiche dit quelle table porte l'unicité et quelle clé elle réutilise. Elle ne crée pas un second registre parallèle. Si un nouveau préfixe de clé est nécessaire, il doit rester compatible avec l'expression régulière ci-dessus ou la fiche prévoit de l'adapter. Migrations en ajouts seuls.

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

## 5. Envoi individuel et origines « individuel » et « presse » : à prévoir en PR dédiée

Aucune des 16 PR ne les crée. Dans le code :
- Aucun mode d'envoi individuel : `backend/app/Envoi/` n'en contient pas.
- « presse » n'existe que comme motif de refus de sélection (`backend/app/Envoi/Campagnes/SelectionDestinataires.php`, lignes 42 à 45 et 278). Le filtre d'origine (`backend/app/Envoi/Campagnes/FiltreOrigine.php`) ne porte que des réseaux (ex. `linkedin`).
- « individuel » n'apparaît que comme `entreprise_individuelle` (forme juridique) dans `backend/app/Envoi/Sequence/LecteurFicheDb.php`.

Correction : ajouter une PR dédiée (hors PR-1 à PR-16) pour l'envoi individuel et les deux origines. Elle passe par les mêmes garde-fous (opposition, RGPD, `ENVOI_REEL_ACTIF=false`). Sa fiche reste à écrire ; la décision de produit (juridique) revient au responsable du projet.

## 6. PR-15 et PR-16 : découper les 3 lots G1 à G3

PR-15 et PR-16 couvrent chacune les trois lots G1, G2 et G3. Cela dépasse la limite de 250 à 400 lignes par PR (`CLAUDE.md`).

Correction : une PR par lot, soit PR-15a/b/c (G1, G2, G3) et PR-16a/b/c. Chaque sous-PR liste ses fichiers autorisés et part de `main`, sans empilement.
