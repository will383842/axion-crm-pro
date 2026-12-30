# Pipeline de déploiement — SSH direct vers Hetzner

> **Ce document est relu par une garde exécutable.**
> `backend/tests/Feature/Infra/DocsDeDeploiementDisentLeVraiTest.php` compare
> chaque commande imprimée ici au contenu réel de
> `.github/workflows/deploy-direct-ssh.yml`, **dans les deux sens** : une
> commande inventée le fait rougir, une commande **omise** aussi.
> Si vous modifiez le workflow, ce fichier rougit tant qu'il n'est pas réécrit.
> C'est voulu.
>
> État mesuré le **2026-08-20** sur la branche `fix/a35-authentification`
> (`.github/workflows/deploy-direct-ssh.yml`, 18 655 octets).

---

## Pourquoi ce document a été entièrement réécrit

La version précédente (constats **A09-001**, S1) décrivait un pipeline qui
n'existait plus. Trois de ses lignes (14, 84, 97) prescrivaient un
`up -d --force-recreate api app` : **sans `--no-deps`, sans `--build`, sans
`horizon`, sans `scheduler`, et sans jamais poser l'overlay de production.**

> La commande fautive n'est volontairement **pas recopiée en toutes lettres**
> ici : la garde qui relit ce fichier compare chaque commande imprimée au
> workflow réel, et un contre-exemple imprimé serait, pour elle, une
> prescription comme une autre. Un runbook n'a pas à contenir la forme qu'il
> interdit — c'est encore du texte qu'un opérateur peut copier.

L'écart n'est pas cosmétique :

| Écart | Conséquence si un opérateur suit le document |
|---|---|
| `--no-deps` absent | `api`, `app`, `horizon` portent `depends_on: [postgres, redis]`. Sans `--no-deps`, Compose **monte aussi la base et le cache**. Dans un shell qui ne porte pas `COMPOSE_FILE`, il les **recrée** depuis le seul `docker-compose.yml`, qui publie 55432 et 56379 sur `0.0.0.0`. C'est **la faille du 2026-08-19** : 4 295 349 fiches `companies` lues depuis internet, Redis sans mot de passe. |
| `--build` absent | Le frontend n'est jamais reconstruit : l'image `app` reste celle du déploiement précédent. |
| `horizon` / `scheduler` absents | Constaté en direct le 2026-08-16 : `api` avait 3 minutes, `horizon` en avait 28. Deux versions du même code dans le même système. |
| `COMPOSE_FILE` jamais mentionné | La pile repart en cible `dev`, avec le montage bind qui **masque le `vendor` de l'image**. Le `vendor` du serveur datait du 17 mai. |

Le même document prescrivait `config:clear` comme dernier geste. Cette commande
a été **retirée** du déploiement : c'est `infra/docker/entrypoint-prod.sh` qui
construit les caches de configuration et de routes au démarrage, avec
l'environnement réel. Les vider juste après annule son travail.

Il annonçait enfin un `deploy-prod.yml` — qui n'a **jamais existé dans ce
dépôt**. Le CRM ne se déploie pas par Coolify : c'est le **site Axion-IA**, un
autre produit dans un autre dépôt, qui le fait. Confusion durable, coûteuse, et
maintenant tenue par une garde.

---

## Vue d'ensemble — ce qui tourne réellement

```
push sur main
   │
   ├─ job « decision » : la CI complète a-t-elle déjà réussi sur ce MÊME arbre git ?
   │     (« non » dans le doute ; variable de dépôt CI_REUTILISATION_DESACTIVEE=true
   │      pour toujours rejouer la CI)
   │
   ├─ job « ci-complete » (sauté si « oui ») : .github/workflows/ci.yml en workflow_call
   │     6 jobs BLOQUANTS — config-prod · caddyfile-valide · scripts-executables
   │                      · backend (PHPStan 8 + Pint + Pest) · frontend · workers
   │
   ├─ job « ci », la porte : échoue sauf CI verte OU réutilisation prouvée
   │
   └─ job « deploy » — needs: [ci]  +  if: needs.ci.result == 'success'
         │  (aucun déploiement ne part sur une CI rouge : c'est le durcissement
         │   du 2026-08-13, qui a remplacé un déploiement inconditionnel)
         │
         ├─ webfactory/ssh-agent@v0.10.0  +  ssh-keyscan de l'hôte
         ├─ ssh root@HETZNER_HOST 'bash -s'  (heredoc QUOTÉ, 4 arguments)
         │     ├─ export COMPOSE_FILE  ← l'overlay de production, pour TOUT le script
         │     ├─ git fetch + git reset --hard sur le SHA validé par la CI
         │     ├─ upsert INSEE_API_KEY dans le .env du serveur
         │     ├─ clé des téléphones opposés : créée si absente ou vide et sans empreinte en base
         │     ├─ adresse de la console du site : posée depuis le secret, s'il existe
         │     ├─ pull + up (services applicatifs, puis postgres/redis)
         │     ├─ migrate --force  (BLOQUANT)
         │     ├─ crm:communes:charger  (référentiel public ; NON bloquant)
         │     ├─ crm:communes:etat  (lecture seule ; NON bloquant)
         │     ├─ crm:cache:vider-au-deploiement  (cache:clear, sauf base partagée avec les files)
         │     ├─ crm:entreprises:rechauffer-cache  (NON bloquant)
         │     ├─ vérif : santé des 6 conteneurs vitaux
         │     ├─ vérif : ports RÉELLEMENT publiés (verifier-ports-publies.sh)
         │     ├─ vérif : aucune migration Pending
         │     └─ sentinelle AXION_DEPLOY_SCRIPT_COMPLETE
         └─ smoke HTTP : curl sur HEALTH_URL puis APP_URL
```

---

## Le script distant, commande par commande

Ce bloc est **la transcription exacte** de ce que le heredoc `REMOTE` exécute
sur le serveur. Les commandes sont reproduites telles quelles : c'est ce que
la garde compare.

```bash
# L'overlay de production s'applique à TOUS les `docker compose` qui suivent.
# Un `-f` recopié se serait oublié quelque part ; une variable exportée, non.
export COMPOSE_FILE="docker-compose.yml:docker-compose.prod.yml"

# On déploie EXACTEMENT le commit qui vient de passer la CI — plus de
# `reset --hard origin/main`, qui était non déterministe. Le SHA servi est
# ensuite relu et comparé ; s'il diffère, le job échoue.
git fetch --all --prune
# Le verrou d'abord, tenu jusqu'à la fin : un déploiement annulé finit (22 min au plus) avant que le code bouge.
# Le script est lu dans le commit attendu, pas dans la copie du serveur.
APF_SCRIPT="$(git show "$EXPECTED_SHA:infra/scripts/arret-propre-files.sh")"
eval "$APF_SCRIPT"
verrouiller_mise_en_ligne
git reset --hard "$EXPECTED_SHA"

# Clé des téléphones opposés (`CRM_OPT_OUT_PHONE_HMAC_KEY`) : jamais écrasée,
# jamais affichée. Créée seulement si elle est absente ou vide ET si cette
# lecture (seule) rend 0 empreinte. Échec de lecture : rien n'est créé, et le
# déploiement continue. AVANT `up` : les conteneurs recréés la lisent.
EMPREINTES_TEL=$(timeout 60 docker compose exec -T -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' postgres \
  psql -X -U axion -d axion_crm -v ON_ERROR_STOP=1 -tAc "SELECT CASE WHEN (SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user) THEN (SELECT count(*) FROM opt_out WHERE phone_hash IS NOT NULL) + (SELECT count(*) FROM envoi_oppositions_registre WHERE portee = 'telephone') END" </dev/null 2>/dev/null || echo "echec")

# Adresse de la console du site (`CONSOLE_SITE_URL`) : si le secret GitHub du
# même nom existe, sa ligne est posée ou mise à jour dans le `.env` ; sinon rien
# n'est touché, et le journal le dit. Jamais affichée ni passée en argument :
# elle arrive par l'entrée standard. Refusée si elle n'est pas en https ou porte
# un blanc, un retour à la ligne, un identifiant ou un paramètre. Le `.env` est
# remplacé d'un coup, droits et propriétaire gardés ; un échec le laisse intact.
# Retirer le secret n'efface pas la ligne : la vider à la main sur le serveur.
# La copie temporaire est toujours retirée, même si la pose est interrompue, et
# le remplacement est refusé si le nouveau fichier a moins de lignes que l'ancien.

# Clés du site sur le canal Partners (`CRM_PARTNERS_SITE_SECRETS`) : même pose,
# mêmes gardes, et elle N'ALLUME RIEN. Détail : « Clés du site », plus bas.

# Les services applicatifs. `--build` reconstruit aussi le frontend.
# `--no-deps` empêche d'emporter postgres et redis par `depends_on`.
# `reverb` est VOLONTAIREMENT absent : l'ajouter le DÉMARRERAIT.
docker compose pull --ignore-pull-failures || true

# Construire d'abord, tout en marche : une construction en échec n'arrête personne.
docker compose build api app horizon scheduler

# Puis, API toujours en ligne : Horizon finit ses travaux (930 s au plus), le
# planificateur ses tâches (300 s au plus). Délai dépassé : coupés, un
# avertissement le dit, le déploiement continue. En cas d'échec avant la fin du
# `up`, les deux sont relancés, et `api` et `app` s'ils ne tournent plus.
# Docker muet : erreur claire, l'API n'est pas touchée. Détail : `infra/scripts/arret-propre-files.sh`.
arreter_files_avant_maj axion-crm-horizon axion-crm-scheduler
docker compose up -d --build --force-recreate --no-deps api app horizon scheduler
desarmer_relance_files

# La base et le cache, SANS `--force-recreate` (F40-005, 2026-08-20).
# `up -d` ne recrée un conteneur que si sa configuration fusionnée a changé :
# dans le cas courant c'est un no-op et la base n'est pas coupée. Sans ce pas,
# aucune modification de l'overlay portant sur `postgres` ou `redis` ne pouvait
# atteindre la production — l'écart mesuré le 19/08, où le fichier avait raison
# et le conteneur avait tort.
#
# Redis est mesuré avant et après : liste fermée de nombres et la politique, car
# le journal est PUBLIC. Une mesure illisible se dit et ne bloque rien.
mesurer_redis() {
  echo "::group::Redis $1 la mise à jour de son conteneur"
  timeout "${MESURE_REDIS_MAX:-10}" docker compose exec -T redis redis-cli INFO memory stats keyspace </dev/null 2>/dev/null \
    | tr -d '\r' \
    | grep -E '^(used_memory_human:[0-9.]+[A-Z]?|maxmemory_human:[0-9.]+[A-Z]?|maxmemory_policy:[a-z-]+|evicted_keys:[0-9]+|db[0-9]+:keys=[0-9]+,expires=[0-9]+[a-z0-9_,=]*)$' \
    || echo "Redis : mesure illisible, le déploiement continue."
  echo "::endgroup::"
}
mesurer_redis AVANT
# Échec NOTÉ, comme pour Caddy : Caddy redémarre quand même, et le job échoue à la FIN.
set +e
docker compose up -d --no-deps postgres redis
DONNEES_CODE=$?
set -e

# 🔴 CADDY DOIT REDÉMARRER APRÈS `api` — panne de production du 2026-08-21.
#
# Recréer `api` lui donne une NOUVELLE adresse sur le réseau interne. Caddy
# n'était ni recréé ni redémarré : il gardait l'ancienne, résolue au démarrage
# de son propre conteneur, et rendait 502 sur tout le domaine `api`.
#
# Mesuré après le déploiement 377febf : les cinq conteneurs `healthy`, les onze
# migrations passées, `app` en 200 — et l'API en 502 pendant treize minutes.
#
# `restart` et NON `up -d --no-deps caddy` : `up -d` ne recrée que si la
# CONFIGURATION a changé. Ici elle n'a pas bougé — c'est l'adresse de l'amont.
# `up -d` serait un no-op, et la panne resterait entière.
#
# 2026-10-01 — Caddy est une image CONSTRUITE (cible `caddy-bordure` de
# `Dockerfile.frontend` : binaire Caddy recompilé, Go et modules corrigés).
# `build` puis `up -d` la reconstruisent et recréent le conteneur si l'image a
# changé (no-op sinon). Coupure de quelques secondes à la recréation.
#
# 🔴 Le `restart` joue QUOI QU'IL ARRIVE (sinon : API en 502, panne du
# 2026-08-21). Construction séparée : si elle échoue, rien n'est recréé,
# l'ANCIEN conteneur reste en place ; l'échec est noté et le job échoue à la
# FIN du script, après migrations et vérifications, avec un message clair.
#
# `extra_hosts` est RETIRÉ de l'overlay prod (2026-10-01) : la recréation ne
# met PAS la préproduction `staging.*` en ligne (elle reste en 502, non
# protégée). L'ouvrir est une décision à part — cf. docker-compose.prod.yml.
CADDY_ECHEC=""
if ! docker compose build caddy; then
  CADDY_ECHEC="construction de l'image caddy-bordure"
elif ! docker compose up -d --no-deps caddy; then
  CADDY_ECHEC="recreation du conteneur caddy"
fi
docker compose restart caddy
mesurer_redis APRÈS

# Migration BLOQUANTE (plus de `|| true`). `--database=pgsql_owner` : les
# migrations doivent tourner avec le rôle PROPRIÉTAIRE des tables.
# `</dev/null` n'est pas décoratif : sans lui, `exec -T` consomme le reste du
# heredoc et tout ce qui suit est silencieusement AVALÉ (déploiement b84100f).
docker compose exec -u root -T api php artisan migrate --force --database=pgsql_owner </dev/null

# Référentiel public des communes (critère de rayon), dans le même bloc que les migrations :
# rejouable, environ une seconde. Un échec est dit, jamais bloquant.
timeout 120 docker compose exec -u root -T api php artisan crm:communes:charger </dev/null || echo "::warning::crm:communes:charger a échoué (non bloquant) : à rejouer à la main, le critère de rayon garde l'état précédent"
# Lecture seule : une ligne au journal (nombre et date), pour prouver le chargement.
# La préproduction (deploy-staging.yml) joue les deux mêmes commandes.
timeout 60 docker compose exec -u root -T api php artisan crm:communes:etat </dev/null || echo "::warning::crm:communes:etat a échoué (non bloquant) : le chargement des communes n'est pas prouvé"

# Cache APPLICATIF (Redis) seulement. `config:clear` et `route:clear` ont été
# retirés : entrypoint-prod.sh construit ces caches au démarrage.
# `cache:clear` joue `FLUSHDB` : il efface TOUTE la base Redis du cache. La commande
# compare d'abord les bases réelles ; partagées avec les files ou le suivi Horizon,
# elle ne vide rien et le dit. Séparées, elle joue `cache:clear`.
docker compose exec -u root -T api php artisan crm:cache:vider-au-deploiement </dev/null

# Réchauffage des indicateurs et du total de la liste Entreprises, que le
# commande ci-dessus vient de vider. Un échec ne bloque JAMAIS le déploiement.
docker compose exec -u root -T api php artisan crm:entreprises:rechauffer-cache </dev/null || echo "::warning::réchauffage du cache Entreprises échoué (non bloquant)"

# Vérification 1 — les 6 conteneurs vitaux (api app horizon postgres redis caddy)
# sont `running` et aucun n'est `unhealthy`.
docker compose ps --format '{{.Service}}|{{.State}}|{{.Status}}'
docker compose logs --tail=50 "$svc"

# Vérification 2 — les ports RÉELLEMENT publiés, lus dans `docker ps`.
# Aucune tolérance : ni `|| true`, ni `|| echo`. `exit 2` (« la mesure n'a rien
# vu ») fait échouer le déploiement, au même titre qu'`exit 1`.
bash "$PROJECT_PATH/infra/scripts/verifier-ports-publies.sh" axion-crm-pro

# Vérification 3 — aucune migration `Pending` après le déploiement.
docker compose exec -u root -T api php artisan migrate:status --no-ansi --database=pgsql_owner </dev/null
```

La dernière ligne du script distant est la sentinelle
`AXION_DEPLOY_SCRIPT_COMPLETE`. Le job la cherche dans `/tmp/deploy-remote.log`
et échoue si elle manque : c'est la seule preuve que les trois vérifications
ci-dessus ont réellement tourné.

Puis, hors SSH :

```bash
curl -fsS --max-time 10 "$HEALTH_URL"
curl -fsS --max-time 10 -o /dev/null "$APP_URL"
```

---

## Déclencheurs

- **Automatique** : `push` sur `main`.
  `paths-ignore` : `_AUDIT/**`, `_REPORTS/**`, `spec/**`, `docs/**`, `**/*.md`,
  et `.github/workflows/**` — un changement purement CI ne redéploie pas l'app.
- **Manuel** : `Actions` → *Deploy direct SSH Hetzner* → *Run workflow*.
  Entrée `skip_migrate` (`true` / `false`, défaut `false`).
- **Sérialisation** : `concurrency: deploy-direct-ssh`, `cancel-in-progress: false`.
- **Environnement GitHub** : `production-direct-ssh`, URL `https://app.axion-crm-pro.com`.

---

## Secrets et variables

Secrets (`Settings` → `Secrets and variables` → `Actions` → *New repository secret*) :

| Nom | Valeur | Obligatoire |
|---|---|---|
| `HETZNER_SSH_PRIVATE_KEY` | Clé privée OpenSSH autorisée sur le serveur | ✅ le job échoue si absent |
| `HETZNER_HOST` | IP ou nom d'hôte Hetzner | ✅ le job échoue si absent |
| `HETZNER_USER` | Utilisateur SSH | ❌ défaut `root` |
| `HETZNER_PROJECT_PATH` | Chemin du dépôt sur le serveur | ❌ défaut `/opt/axion-crm-pro` |
| `CONSOLE_SITE_URL` | Adresse de base de la console du site (jamais écrite dans ce dépôt) | ❌ absent = `.env` du serveur non touché |
| `CRM_PARTNERS_SITE_SECRETS` | Clés du site sur le canal Partners, `kid:secret[,kid:secret]` | ❌ absent = `.env` du serveur non touché |
| `INSEE_API_KEY` | Clé INSEE, réinjectée dans le `.env` du serveur à chaque déploiement | ❌ le pas est sauté si vide |

Les deux premiers sont vérifiés par une étape dédiée **avant** toute connexion.
Les deux suivants ont un défaut ; `INSEE_API_KEY` n'en a pas, et son absence est
silencieuse — le `.env` du serveur garde alors sa valeur précédente.

Variables (onglet *Variables*) :

| Nom | Défaut si absente |
|---|---|
| `HEALTH_URL` | `https://api.axion-crm-pro.com/up` |
| `APP_URL` | `https://app.axion-crm-pro.com` |

### Clés du site (`CRM_PARTNERS_SITE_SECRETS`)

Une valeur mal formée ferait refuser le démarrage du CRM dès que le canal n'est
plus `off`. Le déploiement la contrôle donc avant d'écrire ; au moindre doute, le
`.env` n'est pas touché, un avertissement le dit et le déploiement continue :

- une ou deux paires `kid:secret`, séparées par une virgule ; `kid` : 1 à 32
  lettres minuscules, chiffres ou tirets ; ni `kid` ni secret en double ;
- secret : 32 octets au moins, 12 caractères distincts, sans préfixe de
  développement (`dev`, `test`, `changeme`…). Conseillé : `openssl rand -hex 32` ;
- ni blanc, ni retour à la ligne, ni caractère non ASCII, ni barre oblique
  inverse, ni apostrophe mêlée à `$`, `"` ou un accent grave ;
- ni secret (même en base64) ni `kid` déjà utilisé par un autre réglage du `.env`.

Le journal ne montre jamais la valeur, son `kid` ni sa longueur. Il ne dit pas
non plus quelle règle a échoué. Les conteneurs, recréés juste après, lisent la
nouvelle valeur, puis refont leur cache de configuration.

L'étape n'allume rien : `CRM_PARTNERS_MODE`, `CRM_PARTNERS_SITE_ROUTES` et les
autres interrupteurs restent tels quels.

**Retour arrière**, dans cet ordre :

1. supprimer le secret GitHub, sinon le prochain déploiement repose la ligne ;
2. sur le serveur, retirer la ligne `CRM_PARTNERS_SITE_SECRETS=` du `.env` ;
3. relancer le déploiement (*Run workflow*) : les conteneurs sont recréés sans la
   clé, et le site reçoit alors un 401 sur ce canal.

### Préparer la clé SSH dédiée

```bash
ssh-keygen -t ed25519 -f ~/.ssh/axion_crm_deploy_ed25519 -C "github-actions@axion-crm-pro" -N ""
ssh-copy-id -i ~/.ssh/axion_crm_deploy_ed25519.pub root@<hôte>
cat ~/.ssh/axion_crm_deploy_ed25519
```

Le contenu complet (`-----BEGIN OPENSSH PRIVATE KEY-----` … `-----END OPENSSH
PRIVATE KEY-----`, sauts de ligne compris) va dans `HETZNER_SSH_PRIVATE_KEY`.

---

## Ce qu'il faut savoir avant de toucher au workflow

- **Chaque `exec -T` de Compose doit lire sur `/dev/null`.** Sinon il
  consomme le reste du heredoc, qui arrive par l'entrée standard, et tout ce qui
  suit est avalé **en silence**. C'est ce qui s'est produit au déploiement
  `b84100f` : aucune vérification post-déploiement n'a tourné, et le job est
  resté vert.
- **`reverb` est délibérément hors de toutes les listes de services.** Il est
  arrêté, Echo est désactivé côté frontend et le Caddyfile n'a aucune route
  WebSocket vers lui. L'ajouter le démarrerait. Rallumer le temps réel est une
  décision produit, pas une ligne de plus dans un `up`.
- **`--database=pgsql_owner` sur les migrations.** Aujourd'hui la connexion
  `pgsql_owner` porte les mêmes identifiants que `pgsql` tant que
  `CRM_DB_APP_ROLE_ENABLED` est à `false`. Elle devient indispensable dès que
  l'application bascule sur le rôle applicatif non-propriétaire, qui n'a aucun
  droit DDL. ⚠️ L'état de ce drapeau **en production** est contredit à
  l'intérieur même du dépôt : voir la note en fin de document.
- **Aucune étape ne fait `composer install`.** Le `vendor` servi est celui de
  l'image, et l'overlay de production est ce qui empêche le montage bind de le
  masquer. Retirer `COMPOSE_FILE` rejouerait le défaut du 2026-08-16.

---

## Revenir en arrière

**Il n'existe aucun rollback automatisé, et ce document ne va pas en inventer un.**

Le seul geste prévu par le pipeline est de **redéployer un SHA connu bon** :

1. `Actions` → *Deploy direct SSH Hetzner* → *Run workflow*, sur la référence
   voulue. La CI rejoue, puis le script remet le serveur exactement sur ce SHA.
2. Si la CI de ce SHA est rouge, le job `deploy` ne part pas. C'est le
   comportement voulu ; le contourner demande de comprendre pourquoi elle rouge.

**Le retour arrière du schéma de base est une décision d'exploitant, pas une
étape de runbook.** `php artisan migrate:rollback` défait la dernière fournée de
migrations : sur cette base, cela peut supprimer des colonnes et leurs données.
Aucune ligne exécutable n'est imprimée ici volontairement — la reprise de
données passe par `infra/runbooks/04-restore-dr.md`, qui part des sauvegardes.

---

## Différences avec `deploy-staging.yml`

| Aspect | `deploy-direct-ssh.yml` (production) | `deploy-staging.yml` (préproduction) |
|---|---|---|
| Cible | Hetzner, `/opt/axion-crm-pro` | Hetzner, `/opt/axion-crm-pro-staging` |
| Gate CI | ✅ `needs: [ci]` + `if: needs.ci.result == 'success'` | ❌ `needs: build-and-push` seulement |
| Images | construites sur place (`--build`) | construites et poussées sur GHCR (`:staging`, `:sha`) |
| Migrations | inline, bloquantes | inline |
| Environnement | `production-direct-ssh` | `staging-direct-ssh` |
| Sérialisation | `deploy-direct-ssh` | `deploy-staging` |

Les deux rejouent **le même patron SSH**. C'est délibéré : une préproduction
bâtie sur un autre mécanisme que la production ne prouve rien sur le chemin
réel. Les jobs Coolify de `deploy-staging.yml` ont été retirés le 2026-08-19 —
ils n'avaient jamais tourné.

---

## Note ouverte — l'état du rôle applicatif en production

Ce dépôt se contredit sur `CRM_DB_APP_ROLE_ENABLED`, et le déploiement en
dépend :

- `backend/app/Console/Commands/CoverageRefreshMatrix.php` et
  `backend/database/migrations/2026_08_20_140000_rafraichir_matrice_couverture_par_fonction_definer.php`
  datent le constat A08-001 du 2026-08-20 et l'expliquent par
  « **depuis l'armement du rôle applicatif** » — donc drapeau à `true`.
- `backend/app/Console/Commands/PartmanMaintenir.php` écrit, à la même date,
  « **aujourd'hui `CRM_DB_APP_ROLE_ENABLED` vaut false** ».

L'un des deux est faux. La production n'est pas observable depuis ce dépôt et ce
document **ne tranche pas** : il signale. Tant que ce n'est pas tranché, toute
phrase sur « ce que fait la RLS en production » est à lire comme non établie.
