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
# Comme sur le serveur : dossiers au compte de la passerelle (ici, celui qui lance le banc), 0755 pour l'arrêt, que le moteur lit
# sous un AUTRE compte ; 0700 pour la base. État initial « rien d'arrêté », comme après une première installation.
BANC_COMPTE="$(id -u):$(id -g)"; export BANC_COMPTE
etat=.etat-banc/arret/etat
install -d -m 0755 .etat-banc .etat-banc/arret
install -d -m 0700 .etat-banc/passerelle
rm -f .etat-banc/passerelle/passerelle.sqlite*
install -m 0644 moteur/arret/etat "$etat"
dc() { docker compose -f docker-compose.yml -f docker-compose.moteur.yml "$@"; }
jouer() { dc run --rm scenarios python /banc/scenarios.py "$@"; }
tuer_moteur() { dc kill kumomta; }
relancer_moteur() {   # le MÊME conteneur : sa file est restée sur le disque, ses suspensions sont perdues
  dc start kumomta
  dc restart passerelle   # elle partage le réseau du moteur
}
dc up -d --force-recreate --renew-anon-volumes kumomta passerelle
jouer base

# K10-11 : deux IP d'envoi, chacune annonce son nom. File et moteur neufs, puis retour à une seule IP.
export BANC_SOURCES=./moteur/sources-deux.json
dc up -d --force-recreate --renew-anon-volumes kumomta passerelle
dc run --rm adresse
jouer noms-deux
unset BANC_SOURCES
dc up -d --force-recreate --renew-anon-volumes kumomta passerelle

# K10-8 : arrêt, moteur tué, redémarré. Destinataire coupé pendant le dépôt : les messages attendent en file.
dc kill imap-banc
jouer arret-depot
tuer_moteur
dc start imap-banc
relancer_moteur
jouer arret-tient
jouer arret-reprise

# K10-9 : la même chose, mais le fichier d'état a disparu. Personne n'a demandé d'arrêt : tout reste arrêté quand même.
dc kill imap-banc
jouer absent-depot
tuer_moteur
rm "$etat"
dc start imap-banc
relancer_moteur
jouer absent-tient
jouer absent-reprise
dc run --rm sonde
