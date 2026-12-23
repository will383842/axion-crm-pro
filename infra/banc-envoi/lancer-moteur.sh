#!/usr/bin/env bash
# ENV-L1-BANC : démarre le banc + moteur, joue les scénarios K10 puis la sonde (K10-7). Aucun envoi réel.
set -euo pipefail
cd "$(dirname "$0")"
cles=.dkim-banc/client.example.test   # clé DKIM JETABLE, jamais dans le dépôt
if [ ! -s "$cles/banc.pem" ]; then
  mkdir -p "$cles"
  openssl genrsa -out "$cles/banc.pem" 2048 2>/dev/null
  echo banc >"$cles/principal"
  chmod -R a+rX .dkim-banc
fi
BANC_CLE="$(openssl rand -hex 32)"; export BANC_CLE
# Une commande par ligne : `set -e` ignore un échec au milieu d'une chaîne `&&`.
./demarrer-banc.sh
set -a
# shellcheck disable=SC1091
. ./.env.banc
set +a
dc() { docker compose -f docker-compose.yml -f docker-compose.moteur.yml "$@"; }
dc up -d --force-recreate kumomta passerelle
sleep 10
dc run --rm scenarios
dc run --rm sonde
