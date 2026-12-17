# Audit — pourquoi la livraison est-elle lente ? (2026-12-17)

Audit en lecture seule des exécutions GitHub Actions, des journaux et des fichiers
`.github/workflows/*.yml`. Aucun secret, aucune adresse ni domaine réel dans ce document.
Les correctifs **sûrs et réversibles** sont dans une PR brouillon séparée
(branche `claude/ci-vitesse-correctifs-surs`). Les correctifs qui touchent la mise
en production sont **seulement décrits** ici (section 5).

## 0. En bref

| Constat | Mesure | Ce que ça coûte |
|---|---|---|
| Le « 65 % de CI rouge » est surtout **voulu** | 119 runs sur 300 sont des brouillons, rouges exprès en ~10 s (Lot G, #680) | Rien en temps machine, beaucoup en lisibilité : le rouge ne veut plus rien dire |
| Vrai taux d'échec d'une PR « prête » | 38 rouges sur 131 runs terminés (**29 %**) | ~12 min par relance |
| 1 panne de `main` a bloqué 12 PR | test daté `ArretRelationRR5Test` (E3), le 09/12, réparé par #843 | 12 runs rouges sur 10 branches |
| PHPStan / Pint découverts trop tard | 23 runs « prêts » (13 branches) rouges sur PHPStan (17) ou Pint (6) | 1 correctif + 1 run complet rejoué à chaque fois |
| **Le déploiement rejoue toute la CI** | porte CI : médiane **10,3 min**, p90 34,8 min ; SSH réel : médiane **2,1 min** | ~80 % du temps de déploiement |
| Les déploiements sont en série | 16/12 : 43 fusions → 42 déploiements, de 09:30 à 22:34 UTC | fusion → prod : médiane 17 min, max 72 min |
| Attente de runner | file d'attente des jobs CI : p90 ≈ 8 min, max 23 min | s'ajoute à chaque étape |
| Flakes d'infra | **rares** : 1 GHCR (EOF), 2 apt Microsoft (Playwright), 4 Docker Hub (401/429) sur ~600 runs | faible en volume, mais un run complet perdu à chaque fois |
| Piles de brouillons | 46 PR ouvertes, 43 brouillons, **22 basées sur une autre branche que `main`** | `ci.yml` ne se déclenche que sur base `main` : ces PR n'ont **aucune** CI avant d'être rebasées |

**Conclusion** : le temps ne part pas dans les flakes. Il part dans (1) la CI complète
rejouée à chaque déploiement, en série, (2) les allers-retours PHPStan/Pint/tests découverts
au dernier moment, (3) les piles de PR qui ne sont testées qu'une fois rebasées sur `main`.

## 1. Périmètre et méthode

| Source | Quantité | Fenêtre |
|---|---|---|
| Runs `CI` (`ci.yml`) | 300 derniers | 2026-11-26 → 2026-12-17 |
| Runs `Deploy direct SSH Hetzner` | 300 derniers | 2026-11-14 → 2026-12-17 |
| Runs `Security`, `Accessibility`, `Démo`, `E2E` | 300 derniers chacun | variable |
| Jobs détaillés (étapes, files) | 600 runs CI + déploiement | idem |
| Journaux de jobs en échec | 86 (CI) + 21 (Security/Démo/a11y) | idem |
| Journaux du job SSH de déploiement | 27 (échantillon réparti sur les durées) | 2026-11-17 → 2026-12-16 |
| PR fusionnées / ouvertes | 71 fusionnées, 46 ouvertes | au 2026-12-17 |

Durées en minutes. « File » = `started_at − created_at` du job (attente d'un runner).

## 2. Par workflow (300 derniers runs)

| Workflow | Runs | Succès | Échec | Annulé | Sauté | Médiane | p90 | Max |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| CI | 300 | 93 | 152 | 55 | 0 | 7,6 | 17,4 | 787,8 ¹ |
| Deploy direct SSH | 300 | 222 | 4 (+2 démarrage) | 71 | 0 | 10,4 | 33,1 | 93,3 |
| Security | 300 | 230 | 36 | 34 | 0 | 0,9 | 6,6 | 23,6 |
| Accessibility | 300 | 210 | 1 | 47 | 42 | 3,2 | 16,0 | 59,7 |
| Démo | 300 | 198 | 4 | 56 | 41 | 6,8 | 19,4 | 35,9 |
| E2E | 300 | 255 | 0 | 45 | 0 | 2,2 | 8,0 | 31,9 |

¹ run relancé à la main plusieurs heures plus tard (la durée mesure la relance, pas un job).

### 2.1 CI — brouillon ou prête ?

| Type de run | Conclusion | Runs | Médiane | Max |
|---|---|---:|---:|---:|
| Brouillon | rouge (voulu : « contrôles non joués ») | 114 | 0,2 | 13,0 |
| Brouillon | annulé | 5 | 0,5 | 4,7 |
| Prête | **succès** | 93 | **11,8** | 29,6 |
| Prête | rouge | 38 | 13,3 | — |
| Prête | annulé (nouveau push, `cancel-in-progress`) | 50 | 5,2 | 21,6 |

Runs CI par branche : médiane 3, max 15. 12 runs sur 300 sont des relances manuelles (`run_attempt = 2`).

### 2.2 CI — par job (300 runs)

| Job | Succès | Échec | Annulé | Durée médiane | p90 | File médiane | File p90 |
|---|---:|---:|---:|---:|---:|---:|---:|
| Pest part 1/2 (PHPStan + Pint + Pest) | 117 | 37 | 19 | **8,3** | 11,5 | 0,4 | 8,0 |
| Pest part 2/2 | 109 | 27 | 37 | **8,3** | 10,9 | 0,3 | 8,2 |
| Frontend React/Vite | 135 | 126 ² | 31 | 3,6 | 5,2 | 0,1 | 4,7 |
| Filet de non-régression | 152 | 7 | 14 | 1,9 | 2,3 | 0,4 | 8,4 |
| Gardes d'infra | 158 | 1 | 14 | 1,9 | 2,2 | 0,3 | 7,0 |
| Données nominatives | 279 | 0 | 13 | 0,1 | 0,2 | 0,1 | 4,8 |
| Verdict backend | 96 | 196 ² | 0 | 0,1 | 0,2 | 0,1 | 2,5 |
| Workers Node + Playwright | 173 | 119 ² | 0 | 0,1 | 0,1 | 0,2 | 4,0 |

² dont 115 à 119 brouillons (échec voulu en quelques secondes).

**Chemin critique d'une PR prête** : Pest part 1 ≈ 8,3 min (dont Pest 7,2 min, PHPStan 48 s,
Postgres 14 s, le reste < 10 s). Le cache composer marche déjà (install : 2 s).

### 2.3 CI — causes des 38 runs « prêts » rouges

| Cause (classement à la lecture des journaux) | Runs | Part |
|---|---:|---:|
| Vrai défaut (test Pest / Vitest / lint du diff) | 19 | 50 % |
| **`main` cassé** : test daté `ArretRelationRR5Test` (E3), 09/12 21:13 → 21:29, réparé par #843 | 12 | 32 % |
| PHPStan tardif (+ vrai défaut) | 4 | 11 % |
| Pint tardif | 1 | 3 % |
| Flake d'infra (pull GHCR « EOF », + vrai défaut) | 1 | 3 % |
| Verdict seul (part annulée) | 1 | 3 % |

En comptant aussi les runs **annulés** par le push du correctif : **23 runs** ont rougi
sur PHPStan (17) ou Pint (6), sur 13 branches. C'est le « Pint/PHPStan tardif ».

Conflit de pile : non mesurable dans les runs (les PR empilées ne déclenchent pas `ci.yml`,
qui filtre `branches: [main]`). Il se voit dans les PR : 22 sur 46 ont une base ≠ `main`.

### 2.4 Flakes d'infra observés (tous workflows)

| Flake | Où | Occurrences | Déjà traité ? |
|---|---|---:|---|
| `docker pull` GHCR « EOF » | CI, démarrage Postgres | 1 | oui : 3 tentatives + repli build local ; a échoué quand même (repli trop court) |
| `apt` : « packages.microsoft.com … no longer signed » | Démo, a11y, e2e (`playwright install --with-deps`) | 2 | **corrigé dans la PR brouillon** |
| Docker Hub 401 / 429 (`returntocorp/semgrep`) | Security / SAST | 3 | non (description §5) |
| Docker Hub 401 (images de base `composer`, `node`, `caddy`) | Security / Trivy build | 1 run, 4 jobs | non (description §5) |
| `apt-get upgrade` dans `Dockerfile.worker` | Security / Trivy build | 1 | non |
| Postgres CI introuvable | — | 0 sur la fenêtre | déjà corrigé (attente TCP + logs) |

Les autres rouges de `Security` sont **voulus** : nouvelles CVE corrigeables (Trivy 24+24+13 jobs,
composer audit 22, pnpm audit 20+20) et gitleaks (8, « leaks found: 4 »). Ce ne sont pas des flakes.

## 3. Le déploiement, étape par étape (222 déploiements réussis)

| Étape | Médiane | p90 | Max |
|---|---:|---:|---:|
| Attente du groupe `concurrency` (run créé → démarré) | 0,0 | 0,0 | 111 |
| **Porte CI rejouée** (`uses: ./.github/workflows/ci.yml`) | **10,3** | **34,8** | 89 |
| Job SSH complet | 2,1 | 6,8 | 7,3 |
| Run complet (démarré → fin) | 13,2 | 39,6 | 93 |
| Fusion → fin | 13,5 | 42,6 | 145 |

Détail du job SSH (27 journaux, groupes `::group::`) :

| Sous-étape | Médiane | Max |
|---|---:|---:|
| `docker compose up -d --build --force-recreate` (build des images **sur le serveur**) | 56 s | **350 s** |
| `crm:entreprises:rechauffer-cache` | 36 s | 44 s |
| Smoke test (dont `sleep 20`) | 22 s | 23 s |
| Caddy (rebuild + redémarrage) | 4 s | 5 s |
| `git fetch` + reset, `.env`, SSH | < 5 s | 5 s |
| `migrate --force` | < 1 s | 1 s |
| Vérifications post-déploiement | < 2 s | 2 s |

**Ce qui prend 20 min n'est ni le pull, ni la migration, ni le redémarrage** : c'est la CI
rejouée (10 min, jusqu'à 35 min quand les runners sont saturés), puis le build d'image sur le
serveur (1 à 6 min). Les migrations prennent moins d'une seconde.

Déploiements annulés : 71 sur 300. Ce sont des runs **en attente remplacés** par un plus récent
(`cancel-in-progress: false` garde le run en cours et ne garde qu'un seul run en attente) :
GitHub fait déjà un « train » implicite. Le 16/12 : 42 déploiements, 30 réussis, 12 remplacés.

Mesure E1 (déjà en place) « la CI de la PR était-elle réutilisable pour cet arbre ? » :
**oui 6 fois sur 27**. Le non vient de ce que l'arbre testé sur la PR (commit de fusion
avec une ancienne `main`) n'est plus celui de `main` après la fusion d'une autre PR.

Contenu des 71 dernières PR fusionnées :

| Type de diff | PR | Déploie aujourd'hui ? |
|---|---:|---|
| docs / `*.md` / workflows seulement | 18 | non (`paths-ignore`, déjà en place) |
| tests seulement (+ docs) | 5 | **oui, inutilement** |
| avec migration | 12 | oui |
| backend applicatif | 27 | oui |
| frontend seul | 6 | oui |
| autre (infra, Docker…) | 3 | oui |

## 4. Correctifs appliqués (PR brouillon séparée, `.github/workflows` uniquement)

| # | Correctif | Fichiers | Gain estimé | Risque | Retour arrière |
|---|---|---|---|---|---|
| A | Job **« Brouillon — PHPStan + Pint rapides (informatif) »** : brouillons seulement, ~1,5 min, sans Postgres ni Pest, **non exigé**, aucun `needs` | `ci.yml` | évite ~20 runs complets rejoués par 3 semaines (≈ 24 min-runner chacun) ≈ **8 h de runner** et ~12 min d'attente par PR touchée | faible : n'entre dans aucun verdict | supprimer le job |
| B | Playwright : **cache** `~/.cache/ms-playwright`, dépôt apt Microsoft retiré du runner, `install-deps` séparé de `install`, **3 tentatives** | `a11y.yml`, `demo.yml`, `e2e.yml` | 15–25 s par job en médiane, jusqu'à 6 min en queue (max mesuré 380 s) ; supprime le flake apt (2 runs perdus) | faible : un vrai défaut échoue 3 fois et reste rouge | revenir à `playwright install --with-deps chromium` |
| — | Garde `backend/tests/Unit/CiVitesseCorrectifsSursTest.php` (4 tests) | test | — | — | — |

Déjà en place, rien à faire : `concurrency` + `cancel-in-progress` sur les PR (ci, security,
a11y, demo, serveur-envoi-*), cache composer et pnpm, relances du pull GHCR, `paths-ignore`
du déploiement pour docs/md/workflows, saut des jobs Workers sans changement `workers/`.

## 5. Correctifs décrits seulement (touchent la prod ou demandent une décision)

| # | Correctif | Gain estimé | Risque | Effort |
|---|---|---|---|---|
| P1 | **Ne plus rejouer toute la CI dans le déploiement** quand la CI de la PR a validé le même arbre (E1 passe de l'observation à la décision). Pour que l'arbre soit identique : exiger « branche à jour avant fusion » ou une *merge queue*. Sinon, porte réduite (filet NR + build) au lieu de la suite complète. | **≈ 10 min par déploiement** (p90 35 min) ; 16/12 : ~5 h de série en moins | moyen (prod) | moyen |
| P2 | **Train de migrations** : fusionner les PR à migration ensemble (ou sur une branche `train`, comme `claude/train-1`), puis UN déploiement. Le `concurrency` remplace déjà les déploiements en attente ; il suffit de fusionner les PR à la suite, sans attendre chaque déploiement. | 12 PR × ~13 min ≈ **2,5 h → 15 min** | faible si les migrations sont additives (règle du dépôt) | faible (organisation) |
| P3 | Ajouter `backend/tests/**`, `frontend/tests/**`, `workers/tests/**` au `paths-ignore` du déploiement | 5 déploiements sur 71 (~7 %), ~13 min chacun | faible | très faible |
| P4 | Construire les images **en CI** (cache `type=gha`) et les tirer depuis GHCR sur le serveur, au lieu de `up --build` sur le serveur | 1 à 6 min par déploiement | moyen (prod) | moyen |
| P5 | Remplacer `sleep 20` du smoke test par une boucle de sonde (sortie dès le premier 200) | ~15 s | faible | très faible |
| P6 | Lancer `rechauffer-cache` en arrière-plan après la sonde | ~35 s | faible | faible |
| P7 | Déclencher la CI aussi sur les PR empilées (`pull_request.branches` sans filtre, ou workflow léger séparé pour les brouillons quelle que soit la base) | erreurs vues avant le rebasage | faible ; impose de regénérer l'instantané NR-18 si nouveau workflow | faible |
| P8 | Pest en **4 parts** au lieu de 2 (historique mesuré : 3,4–4,2 min par part contre 8,3) | **≈ 4 min** sur le chemin critique de chaque PR prête et de chaque déploiement | moyen : 2 runners de plus par run, donc plus de file d'attente ; le verdict attend « exactement 2 junit » (garde à adapter) | faible |
| P9 | Semgrep : `docker pull` avec 3 tentatives (ou `pip install semgrep`) au lieu de `container:` (qui ne se rejoue pas) | 3 runs Security sur 300 | faible | faible |
| P10 | Trivy : pré-tirer les images de base Docker Hub avec relances, ou passer par un miroir (`mirror.gcr.io`) | 1 run sur 300 | faible | faible |
| P11 | Repli GHCR → build local du Postgres CI : 3 tentatives au lieu de 2 et attente plus longue | 1 run sur 300 | très faible | très faible |
| P12 | Tests sensibles à la date (cas RR5 du 09/12) : horloge figée dans toute la suite | évite une panne de `main` qui a rougi 12 PR | faible | moyen |

## 6. Classement des gains

Temps économisé par semaine au rythme observé (~25 fusions et ~60 runs CI prêts par semaine).

| Rang | Action | Temps gagné / semaine | Risque | Effort | Où |
|---:|---|---|---|---|---|
| 1 | P1 — déploiement sans CI rejouée | **~4 h** de délai fusion → prod | moyen | moyen | prod, décision |
| 2 | P2 — train de migrations | ~2 h par lot de 12 | faible | faible | organisation |
| 3 | P8 — Pest en 4 parts | ~4 h de chemin critique cumulé | moyen | faible | `ci.yml` |
| 4 | A — PHPStan + Pint en brouillon | ~1–2 h de runner, ~12 min par PR touchée | faible | **fait** | `ci.yml` |
| 5 | P7 — CI sur PR empilées | moins de rouge au rebasage | faible | faible | `ci.yml` |
| 6 | P4 — images construites en CI | 25 min à 2,5 h | moyen | moyen | prod |
| 7 | P3 — pas de déploiement pour un diff de tests | ~25 min | faible | très faible | prod |
| 8 | B — cache + relances Playwright | ~10–20 min de runner, 0 rouge apt | faible | **fait** | a11y/demo/e2e |
| 9 | P5, P6 — sonde et cache en fond | ~20 min | faible | très faible | prod |
| 10 | P9, P10, P11 — relances Docker Hub / GHCR | ~1 run perdu par semaine | faible | faible | security, ci |

## 7. ESCALADE (décisions)

- **P1** change la porte de la mise en production : à décider (exiger « branche à jour » ou une merge queue).
- **P2** est une règle de fusion : à décider par le responsable du projet.
- **P8** consomme plus de runners en parallèle (dépôt public gratuit : file d'attente déjà à 8 min au p90).
