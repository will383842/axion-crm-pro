#!/usr/bin/env bash
# ==========================================================================
# Axion CRM Pro — Configure .env production avec credentials Will
# ==========================================================================
# À lancer EN TANT QUE ROOT sur le serveur Hetzner, APRÈS setup-hetzner-cpx22.sh :
#   curl -fsSL https://raw.githubusercontent.com/will383842/axion-crm-pro/main/infra/scripts/configure-prod-env.sh | bash
#
# Active les vraies APIs gouv + Mistral. Garde scrapers Google en mock (sources B3+B4).
# ==========================================================================

set -euo pipefail

ENV_FILE="/opt/axion-crm-pro/.env"

echo "[axion-config] Vérification existence $ENV_FILE…"
[ -f "$ENV_FILE" ] || { echo "❌ $ENV_FILE introuvable. Lance setup-hetzner-cpx22.sh d'abord."; exit 1; }

echo "[axion-config] Backup .env existant…"
cp "$ENV_FILE" "${ENV_FILE}.bak.$(date +%s)"

set_env() {
  local key=$1
  local value=$2
  if grep -q "^${key}=" "$ENV_FILE"; then
    sed -i "s|^${key}=.*|${key}=${value}|" "$ENV_FILE"
  else
    echo "${key}=${value}" >> "$ENV_FILE"
  fi
  echo "  ✓ ${key}"
}

echo "[axion-config] Application credentials production…"

# --- Désactivation MOCK pour sources réelles ---
set_env "MOCK_MODE"                  "false"
# >>> courriel
# MAIL_MAILER porte les ALERTES ; MAIL_MAILER_AUTH le lien magique et la
# reinitialisation de mot de passe. Une valeur deja posee dans le .env n'est
# JAMAIS remplacee : sans demande, on ne fait qu'ecrire `log` la ou la ligne
# manque (un defaut implicite n'est la decision de personne).
# Pour que les alertes partent (docs/envoi/JOUR-J.md, « alertes ») :
#   MAIL_MAILER=smtp bash configure-prod-env.sh
# Les reglages MAIL_HOST, MAIL_USERNAME, MAIL_PASSWORD... se posent a la main.
lire_env() { { grep "^$1=" "$ENV_FILE" || true; } | tail -n 1 | cut -d= -f2-; }
for cle in MAIL_MAILER MAIL_MAILER_AUTH; do
  case "${!cle:-}" in
    ""|log|smtp|failover) ;;
    *) echo "❌ ${cle} : valeur refusee (log, smtp ou failover). Rien n'est ecrit." >&2; exit 1 ;;
  esac
done
# La garde de demarrage refuse deux fois le meme transport : on le dit AVANT d'ecrire.
principal="${MAIL_MAILER:-$(lire_env MAIL_MAILER)}"
secours="${MAIL_MAILER_AUTH:-$(lire_env MAIL_MAILER_AUTH)}"
if [ "$(lire_env GARDES_DEMARRAGE_AUTH)" = "true" ] && [ "${principal:-log}" = "${secours:-log}" ] && [ -n "${MAIL_MAILER:-}${MAIL_MAILER_AUTH:-}" ]; then
  echo "❌ GARDES_DEMARRAGE_AUTH=true : MAIL_MAILER et MAIL_MAILER_AUTH doivent differer (mettez MAIL_MAILER=failover). Rien n'est ecrit." >&2
  exit 1
fi
for cle in MAIL_MAILER MAIL_MAILER_AUTH; do
  if [ -n "${!cle:-}" ]; then
    set_env "$cle" "${!cle}"
  elif grep -q "^${cle}=." "$ENV_FILE"; then
    echo "  = ${cle} (deja dans le .env, inchangee)"
  else
    set_env "$cle" "log"
  fi
done
# <<< courriel

set_env "MOCK_LLM"                   "false"
set_env "MOCK_INSEE"                 "false"
set_env "MOCK_ANNUAIRE_ENTREPRISES"  "false"
set_env "MOCK_BODACC"                "false"
set_env "MOCK_BAN"                   "false"
set_env "MOCK_FRANCE_TRAVAIL"        "false"

# --- Garder mock pour scrapers Google (Webshare/IPRoyal/2captcha pas encore souscrits) ---
set_env "MOCK_PROXIES"               "true"
set_env "MOCK_SCRAPERS"              "true"
set_env "MOCK_CAPTCHA"               "true"
set_env "MOCK_SMTP"                  "true"

# --- Désinscription (Envoi) : clé HMAC des liens ---
# JAMAIS de valeur dans le dépôt, et JAMAIS écrasée si déjà posée : on ajoute la ligne VIDE si elle manque.
# À renseigner à la main (32 caractères au moins, ex. `openssl rand -hex 32`) : vide = aucun lien émis.
grep -q "^ENVOI_CLE_DESINSCRIPTION=" "$ENV_FILE" || { echo "ENVOI_CLE_DESINSCRIPTION=" >> "$ENV_FILE"; echo "  ✓ ENVOI_CLE_DESINSCRIPTION (vide : à renseigner)"; }
# Hôte et adresses des liens : lignes VIDES ajoutées si absentes, jamais écrasées. À renseigner à la main
# (adresses sans chemin, en https). Vide = aucun lien émis (JetonDesinscription::url() refuse).
for v in ENVOI_DESINSCRIPTION_HOTE ENVOI_DESINSCRIPTION_URL_APP ENVOI_DESINSCRIPTION_URL_API; do
  grep -q "^${v}=" "$ENV_FILE" || { echo "${v}=" >> "$ENV_FILE"; echo "  ✓ ${v} (vide : à renseigner à la main)"; }
done

# --- URLs production ---
set_env "APP_URL"                    "https://api.axion-crm-pro.com"
set_env "APP_ENV"                    "production"
set_env "APP_DEBUG"                  "false"
set_env "SANCTUM_STATEFUL_DOMAINS"   "app.axion-crm-pro.com"
set_env "FRONTEND_URL"               "https://app.axion-crm-pro.com"
set_env "SESSION_DOMAIN"             ".axion-crm-pro.com"
set_env "SESSION_SECURE_COOKIE"      "true"
set_env "SESSION_SAME_SITE"          "lax"

# --- Credentials APIs gouv (gratuites) ---
# 🔴 Ces quatre cles etaient ECRITES EN CLAIR ici depuis le premier commit du
# fichier (dans un depot PUBLIC). Elles se fournissent desormais au lancement,
# comme le bloc « Owner initial » ci-dessous, et ne sont JAMAIS versionnees :
#   INSEE_API_KEY=... FRANCE_TRAVAIL_CLIENT_ID=... FRANCE_TRAVAIL_CLIENT_SECRET=...
#   MISTRAL_API_KEY=... bash configure-prod-env.sh   (meme ligne de commande)
# Avec `curl ... | bash`, les variables se placent devant `bash`, pas devant curl :
#   curl -fsSL <url du script> | INSEE_API_KEY=... (etc.) bash
# Une cle non fournie n'est PAS touchee : la valeur deja presente dans le .env
# reste en place (jamais ecrasee par du vide). Les anciennes valeurs restent dans
# l'historique git : seule leur regeneration chez INSEE, France Travail et
# Mistral les rend inoffensives.
for cle in INSEE_API_KEY FRANCE_TRAVAIL_CLIENT_ID FRANCE_TRAVAIL_CLIENT_SECRET MISTRAL_API_KEY; do
  if [ -n "${!cle:-}" ]; then
    set_env "$cle" "${!cle}"
  elif grep -q "^${cle}=." "$ENV_FILE"; then
    echo "  = ${cle} (deja dans le .env, inchangee)"
  else
    echo "  ⚠️  ${cle} absente : fournis-la au lancement (voir ci-dessus)." >&2
  fi
done

# --- Owner initial ---
# Valeurs fournies par le responsable au lancement (non versionnées) :
#   OWNER_INITIAL_EMAIL=... OWNER_INITIAL_NAME="..." bash configure-prod-env.sh
if [ -n "${OWNER_INITIAL_EMAIL:-}" ]; then set_env "OWNER_INITIAL_EMAIL" "$OWNER_INITIAL_EMAIL"; fi
if [ -n "${OWNER_INITIAL_NAME:-}" ]; then set_env "OWNER_INITIAL_NAME" "$OWNER_INITIAL_NAME"; fi
# OWNER_INITIAL_PASSWORD laissé vide → magic-link only au 1er login (plus sécurisé)

# --- Contraintes CPX22 (4 GB RAM) ---
set_env "WORKER_CONCURRENCY"         "1"

# 🔴 `up -d`, JAMAIS `restart`.
#
# Ce script vient d'ecrire des variables dans le `.env` — et
# `docker compose restart` NE RELIT PAS `env_file` : il relance le processus
# DANS le conteneur existant, dont l'environnement a ete fige a la creation.
# Autrement dit, ce script annoncait « Restart services… » puis rendait la main
# sans qu'AUCUNE des variables qu'il venait d'ecrire ne soit appliquee. Un
# operateur repartait convaincu du contraire : pas une panne, une fausse
# assurance. Mesure le 2026-08-19 (audit 360, meme famille que A07-003).
echo "[axion-config] Recreation des services (up -d, pas restart)…"
cd /opt/axion-crm-pro

# 🔴 CONSTAT F38-007 (S0), et c'est le piege DANS le piege.
#
# Cette commande ne nommait que trois services, et on pouvait croire que
# Postgres et Redis n'etaient pas concernes. Ils le sont : `api`, `horizon` et
# `scheduler` portent tous `depends_on: [postgres, redis]`, et Compose monte les
# dependances sauf si on lui dit `--no-deps`. Sans l'overlay de production, il
# les recreait donc depuis `docker-compose.yml` -- qui PUBLIE 55432 et 56379.
#
# C'est la faille du 2026-08-19, rouverte par le script meme qui sert a
# configurer la production.
export COMPOSE_FILE="docker-compose.yml:docker-compose.prod.yml"
echo "[axion-config] COMPOSE_FILE = $COMPOSE_FILE"
docker compose up -d api horizon scheduler

echo "[axion-config] Attente healthcheck (30s)…"
sleep 30

# On NE SUPPOSE PAS que les variables sont appliquees : on les LIT dans le
# conteneur qui tourne. Sans ce controle, l'erreur ci-dessus etait indetectable.
echo "[axion-config] Verification des variables REELLEMENT appliquees :"
for cle in APP_ENV MAIL_MAILER MAIL_MAILER_AUTH MOCK_MODE; do
  valeur="$(docker inspect axion-crm-api --format '{{range .Config.Env}}{{println .}}{{end}}' 2>/dev/null | grep "^${cle}=" || true)"
  if [ -z "$valeur" ]; then
    echo "  ⚠️  ${cle} : ABSENTE du conteneur — la variable n'a PAS ete appliquee." >&2
  else
    echo "  ✓ ${valeur}"
  fi
done

echo "[axion-config] Vérification finale :"
if curl -fsS http://localhost/up >/dev/null 2>&1; then
  echo "  ✅ /up retourne 200 OK"
else
  echo "  ⚠️  /up ne répond pas — voir docker compose logs api"
fi

echo ""
echo "==============================================="
echo "✅ Configuration prod terminée."
echo "==============================================="
echo ""
echo "Tests à faire depuis ton PC :"
echo "  curl https://api.axion-crm-pro.com/up"
echo "  → doit retourner JSON {'name':'Axion CRM Pro',...}"
echo ""
echo "⚠️  RAPPEL SÉCURITÉ : reset le root password Hetzner MAINTENANT :"
echo "  https://console.hetzner.cloud → axion-crm-edge → Reset Root Password"
echo "  (le password partagé dans le chat est compromis)"
echo ""
echo "⚠️  Régénère aussi : Mistral API Key, France Travail Secret, INSEE Key, Cloudflare Token."
echo "  Voir _AUDIT/AUDIT_3_2026-05-17_real.md pour la procédure."
