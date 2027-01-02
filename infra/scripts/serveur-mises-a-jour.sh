#!/usr/bin/env bash
# Mises à jour de sécurité et redémarrage du serveur. Joué par `.github/workflows/serveur-mises-a-jour.yml`, qui l'envoie par l'entrée
# standard, précédé de `arret-propre-files.sh` (verrou de mise en ligne, suivi des tâches). Mode d'emploi : docs/recettes/SERVEUR-MISES-A-JOUR.md
#
#   etat | appliquer | redemarrer, et pour l'atelier seulement : verifier | relancer-proxy
#
# UN CONTENEUR ARRÊTÉ PAR DOCKER NE REVIENT PAS. `docker stop` et `docker kill` (même -s STOP) le marquent « arrêté à la main » :
# `unless-stopped` ne le relance plus au démarrage. Ici, aucun des deux : Horizon est mis en PAUSE par sa commande, le planificateur est
# gelé par un signal envoyé depuis l'hôte, puis c'est le SERVICE Docker qu'on arrête : il arrête ses conteneurs sans les marquer, et les
# relance au démarrage. Vérifié avec un vrai Docker. La marque, si elle existe déjà, est lue et fait refuser.
#
# LA REPRISE VIT SUR LE SERVEUR : avant la pause, une tâche du système est armée ; elle rend le travail aux files même si ce script est tué.
# Elle disparaît avec le redémarrage. Une connexion coupée, elle, est vue à la ligne suivante écrite et fait tout reprendre.
#
# Chaque garde illisible vaut « mauvaise ». SMJ_* : pour les essais seulement.
# shellcheck disable=SC2015,SC2329 # « A et B, sinon refus » ; fonctions appelées par leur nom
set -uo pipefail

R="${SMJ_RACINE:-}"
PAS="${SMJ_PAS:-10}"
ATTENTE_TACHES="${SMJ_ATTENTE_TACHES:-930}" # le plus long travail d'Horizon dure 900 s
ATTENTE_SAINS="${SMJ_ATTENTE_SAINS:-180}"
PILE=axion-crm
MEMOIRE=.git/axion-redemarrage
A_PART='(docker|containerd|runc|postgresql)' # jamais mis à jour ici : ils se décident à part

dk() { timeout -k 5 60 docker "$@" < /dev/null 2> /dev/null; }
mot() { if "$@"; then echo oui; else echo non; fi; }
refuser() { rm -f "$PREFS"; echo "refusé : $1"; exit 1; }
base() { dk exec "$PILE-postgres" psql -U axion -d axion_crm -XAtc "$1"; }
hors_sauvegardes() { local h; h=$(date -u +%H%M); [ "$((10#$h))" -lt 230 ] || [ "$((10#$h))" -ge 415 ]; }

# ── Paquets : seul le dépôt de sécurité d'Ubuntu est admis, tout le reste est fermé par une priorité négative. ──
preparer_apt() {
  local id nom
  id=$(sed -n 's/^ID=//p' "$R/etc/os-release"); nom=$(sed -n 's/^VERSION_CODENAME=//p' "$R/etc/os-release")
  [ "$id" = ubuntu ] && [[ "$nom" =~ ^[a-z]+$ ]] || return 1
  PREFS=$(mktemp) || return 1
  printf 'Package: *\nPin: release o=Ubuntu,a=%s-security\nPin-Priority: 900\n\nPackage: *\nPin: release a=*\nPin-Priority: -1\n\nPackage: docker* containerd* runc* postgresql*\nPin: release a=*\nPin-Priority: -1\n' "$nom" > "$PREFS"
}
# NEEDRESTART_* (SUSPEND, ou liste seule pour un outil qui ne connaît pas le premier) : aucun service (Docker compris) relancé par surprise, le redémarrage vient ensuite.
apt_securite() {
  LC_ALL=C DEBIAN_FRONTEND=noninteractive NEEDRESTART_SUSPEND=1 NEEDRESTART_MODE=l apt-get -o Dir::Etc::Preferences="$PREFS" -o Dir::Etc::PreferencesParts=/dev/null \
    -o DPkg::Lock::Timeout=300 -o Dpkg::Options::=--force-confold --no-remove -o APT::Get::Upgrade-Allow-New=true "$@" < /dev/null
}
# Remplit EN_ATTENTE (retenus compris) et A_INSTALLER ; échoue si le plan retire un paquet ou en prend un hors du dépôt de sécurité.
compter() {
  local plan nombres
  EN_ATTENTE=inconnu; A_INSTALLER=0
  plan=$(apt_securite -s -o Dir::Cache::pkgcache= -o Dir::Cache::srcpkgcache= upgrade 2> /dev/null) || return 1
  ! grep -q '^Remv ' <<< "$plan" && ! grep '^Inst ' <<< "$plan" | grep -v -- '-security' > /dev/null && ! grep -qE "^Inst $A_PART" <<< "$plan" || return 1
  nombres=$(sed -nE 's/^([0-9]+) upgraded, ([0-9]+) newly installed, 0 to remove and ([0-9]+) not upgraded\.$/\1 \3/p' <<< "$plan")
  [ -n "$nombres" ] || return 1
  A_INSTALLER=${nombres% *}; EN_ATTENTE=$((A_INSTALLER + ${nombres#* }))
}
a_part_en_attente() { LC_ALL=C apt -o Dir::Cache::pkgcache= -o Dir::Cache::srcpkgcache= list --upgradable 2> /dev/null < /dev/null | grep -E "^$A_PART" > /dev/null; }
listes_recentes() { [ -n "$(find "$R/var/lib/apt/lists" "$R/var/lib/apt/periodic/update-success-stamp" -maxdepth 0 -mtime -2 2> /dev/null)" ]; }
paquets_en_ordre() { # sans verrou ni cache écrit : `etat` s'en sert
  local a
  a=$(dpkg --audit 2>&1) && [ -z "$a" ] || return 1
  LC_ALL=C apt-get -o Debug::NoLocking=true -o Dir::Cache::pkgcache= -o Dir::Cache::srcpkgcache= check > /dev/null 2>&1 < /dev/null
}
installation_en_cours() { # vrai aussi quand on ne peut pas lire ; `unattended-upgrade-shutdown`, lui, attend sans rien installer
  local code=0
  pgrep -f '^([^ ]+ )?([^ ]*/)?(apt|apt-get|dpkg|unattended-upgrade)( |$)|apt\.systemd\.daily' > /dev/null || code=$?
  [ "$code" != 1 ]
}

# ── Ce qui rend le serveur joignable après un redémarrage ──
amorce_ok() { # le noyau qui démarrera est complet et au menu ; celui qui tourne est gardé, pour revenir en arrière
  local v
  v=$(find "$R/boot" -maxdepth 1 -name 'vmlinuz-*' -printf '%f\n' | sed 's/^vmlinuz-//' | sort -V | tail -n 1)
  [ -n "$v" ] && [ -s "$R/boot/vmlinuz-$v" ] && [ -s "$R/boot/initrd.img-$v" ] && [ -s "$R/lib/modules/$v/modules.dep" ] \
    && grep -qF "vmlinuz-$v" "$R/boot/grub/grub.cfg" && [ -s "$R/boot/vmlinuz-$(uname -r)" ]
}
acces_distant_ok() { sshd -t && { systemctl is-enabled --quiet ssh.service || systemctl is-enabled --quiet ssh.socket; }; }
reseau_ok() { # base et file publiées nulle part, sauf sur la machine elle-même
  local nom lu
  for nom in postgres redis; do
    lu=$(dk inspect -f '{{range .HostConfig.PortBindings}}{{range .}}[{{.HostIp}}] {{end}}{{end}}' "$PILE-$nom") || return 1
    [[ "$lu" =~ ^(\[(127\.0\.0\.1|::1)\]\ )*$ ]] || return 1
  done
}
pare_feu() { [[ "$(LC_ALL=C ufw status)" == 'Status: active'* ]]; }

# ── Gardes ──
sauvegarde_ok() { # hors site ; une archive minuscule n'est pas une sauvegarde
  local lu age taille
  lu=$(timeout -k 5 120 bash infra/scripts/verifier-sauvegarde.sh < /dev/null 2> /dev/null)
  age=$(sed -nE 's/^ +âge +: ([0-9]+) h$/\1/p' <<< "$lu"); taille=$(sed -nE 's/^ +taille +: ([0-9]+) Mo.*/\1/p' <<< "$lu")
  [ -n "$age" ] && [ -n "$taille" ] && [ "$age" -lt 26 ] && [ "$taille" -ge 100 ]
}
reserves() { # travaux pris par Horizon et pas finis
  local n
  # shellcheck disable=SC2016 # variables PHP
  n=$(dk exec "$PILE-horizon" php -r 'require "vendor/autoload.php"; $a = require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $n = 0; foreach (collect(config("horizon.defaults"))->pluck("queue")->flatten()->unique() as $f) { $n += Illuminate\Support\Facades\Queue::connection("redis")->reservedSize($f); } echo $n;')
  if [[ "$n" =~ ^[0-9]+$ ]]; then echo "$n"; else echo illisible; fi
}
calcul_long() { # vrai aussi quand on ne peut pas lire
  local c lu code=0 min essai
  pgrep -f 'backup-(postgres|b2)\.sh|pg_(dump|restore|basebackup)|restore-postgres|dr-drill' > /dev/null || code=$?
  [ "$code" = 1 ] || return 0
  # Dans `api`, toute commande artisan est un lancement à part ; ailleurs, seules celles de plus de 2 minutes comptent. La vérification
  # continue des sites ne finit jamais seule, s'arrête proprement et reprend d'elle-même : elle ne bloque pas.
  for c in api horizon scheduler; do
    min=120; [ "$c" != api ] || min=0
    lu=$(dk top "$PILE-$c" -eo pid,etimes,args) && [ -n "$lu" ] || return 0
    awk -v min="$min" 'NR > 1 && /artisan/ && !/artisan (horizon|schedule:work)/ && !/verification-continue-reprendre/ && $2 >= min { n = 1 } END { exit !n }' <<< "$lu" && return 0
  done
  lu=$(base "select (select count(*) from pg_stat_activity where pid <> pg_backend_pid() and (application_name ~ '^pg_(dump|restore|basebackup)' or (backend_type = 'client backend' and state <> 'idle' and query_start < now() - interval '5 minutes'))) + (select count(*) from pg_stat_progress_vacuum) + (select count(*) from pg_stat_progress_create_index)")
  [ "$lu" = 0 ] || return 0
  for essai in 1 2 3; do # des travaux courts se suivent : un seul instant de calme suffit
    [ "$(reserves)" != 0 ] || return 1
    [ "$essai" = 3 ] || sleep "$PAS"
  done
  return 0
}
disque_ok() {
  local paire libre
  for paire in "/ 3145728" "/var 3145728" "/boot 307200"; do
    libre=$(df -Pk "${paire% *}" 2> /dev/null | awk 'NR == 2 { print $4 }')
    [[ "$libre" =~ ^[0-9]+$ ]] && [ "$libre" -ge "${paire#* }" ] || return 1
  done
}
attendus() { # la pile du CRM, et tout autre conteneur en marche
  local autres
  autres=$(dk ps --format '{{.Names}}') || return 1
  printf '%s\n' "$PILE"-{postgres,redis,api,horizon,scheduler,app,caddy} "$autres" | sort -u | grep .
}
reviennent_seuls() {
  local noms nom lu dossier
  noms=$(attendus) && dossier=$(dk info -f '{{.DockerRootDir}}') && [ -n "$dossier" ] || return 1
  # Conteneurs gardés vivants sans Docker : son arrêt ne fermerait pas la base.
  [ "$(dk info -f '{{.LiveRestoreEnabled}}')" = false ] || return 1
  for nom in $noms; do
    lu=$(dk inspect -f '{{.HostConfig.RestartPolicy.Name}} {{.Id}}' "$nom") || return 1
    case "$lu" in "always "* | "unless-stopped "*) ;; *) return 1 ;; esac
    grep -q '"HasBeenManuallyStopped":false' "$dossier/containers/${lu#* }/config.v2.json" 2> /dev/null || return 1
  done
}
sains() { # [noms] : en marche, et sains s'ils ont un contrôle de santé
  local noms nom lu
  noms=${1:-$(attendus)} && [ -n "$noms" ] || return 1
  for nom in $noms; do
    lu=$(dk inspect -f '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' "$nom") || return 1
    case "$lu" in "running " | running | "running healthy") ;; *) return 1 ;; esac
  done
}
attendre_sains() { local fin=$((SECONDS + ATTENTE_SAINS)); until sains; do [ "$SECONDS" -lt "$fin" ] || return 1; sleep "$PAS"; done; }

# Arrêtés aujourd'hui, mais que Docker relancerait au démarrage : signalés seulement, rien n'est arrêté ni modifié ici.
arretes_qui_reviennent() { # oui, non ou inconnu
  local noms nom lu dossier marque vu=non
  noms=$(dk ps -a --filter status=exited --format '{{.Names}}') && dossier=$(dk info -f '{{.DockerRootDir}}') || { echo inconnu; return; }
  for nom in $noms; do
    lu=$(dk inspect -f '{{.HostConfig.RestartPolicy.Name}} {{.Id}}' "$nom") || { vu=inconnu; continue; }
    case "$lu" in
      "always "*) echo oui; return ;;
      "unless-stopped "* | "on-failure "*)
        marque="$dossier/containers/${lu#* }/config.v2.json"
        if grep -q '"HasBeenManuallyStopped":false' "$marque" 2> /dev/null; then echo oui; return; fi
        grep -q '"HasBeenManuallyStopped":true' "$marque" 2> /dev/null || vu=inconnu ;;
    esac
  done
  echo "$vu"
}
# La liste attendue vit dans un seul fichier, celui de la mise en ligne. Sa sortie (numéros de port) reste sur le serveur.
ports_attendus() { timeout -k 5 60 bash infra/scripts/verifier-ports-publies.sh axion-crm-pro < /dev/null > /dev/null 2>&1; }

controler() { # dit tout, et échoue si une garde est mauvaise
  local mauvaise=0 ligne
  compter || mauvaise=1
  echo "mises à jour de sécurité en attente : $EN_ATTENTE"
  echo "listes de paquets récentes : $(mot listes_recentes)"
  echo "Docker ou PostgreSQL de l'hôte en attente (à décider à part) : $(mot a_part_en_attente)"
  echo "redémarrage demandé : $(mot test -e "$R/var/run/reboot-required")"
  for ligne in "sauvegarde récente et non vide|sauvegarde_ok" "place disque suffisante|disque_ok" "paquets en ordre|paquets_en_ordre" \
    "amorce du démarrage en ordre|amorce_ok" "accès distant en ordre|acces_distant_ok" "réglages réseau attendus|reseau_ok" \
    "conteneurs en marche et sains|sains" "conteneurs relancés au démarrage|reviennent_seuls" "docker lancé au démarrage|systemctl is-enabled --quiet docker"; do
    # shellcheck disable=SC2086 # une commande et ses arguments
    if ${ligne#*|} > /dev/null 2>&1; then echo "${ligne%|*} : oui"; else echo "${ligne%|*} : non"; mauvaise=1; fi
  done
  echo "conteneurs arrêtés qui repartiraient seuls : $(arretes_qui_reviennent)"
  if calcul_long; then echo "calcul long en cours : oui"; mauvaise=1; else echo "calcul long en cours : non"; fi
  return "$mauvaise"
}
avant_geste() {
  verrouiller_mise_en_ligne > /dev/null || refuser "mise en ligne en cours"
  hors_sauvegardes || refuser "heure des sauvegardes (02:30 à 04:15 UTC)"
  controler || refuser "une garde est mauvaise"
}

appliquer() {
  local journal="$R/var/log/axion-mises-a-jour.log" code=0 ligne
  avant_geste
  apt_securite -qq -o Acquire::http::Timeout=30 -o Acquire::https::Timeout=30 update > /dev/null 2>&1 || refuser "listes de paquets indisponibles"
  compter || refuser "plan d'installation inattendu"
  if [ "$A_INSTALLER" = 0 ]; then echo "installées : 0"; return 0; fi
  (umask 077; : >> "$journal")
  apt_securite -y -d upgrade >> "$journal" 2>&1 || refuser "téléchargement impossible"
  # Sans borne de temps : couper dpkg laisserait des paquets à moitié posés. Tout va dans un fichier : une connexion perdue ne l'arrête pas.
  apt_securite -y upgrade >> "$journal" 2>&1 || code=1
  echo "installées : $([ "$code" = 0 ] && echo "$A_INSTALLER" || echo inconnu)"
  compter || code=1
  echo "mises à jour de sécurité restantes : $EN_ATTENTE"
  for ligne in "paquets en ordre|paquets_en_ordre" "amorce du démarrage en ordre|amorce_ok" "accès distant en ordre|acces_distant_ok"; do
    if "${ligne#*|}" > /dev/null 2>&1; then echo "${ligne%|*} : oui"; else echo "${ligne%|*} : non"; code=1; fi
  done
  echo "redémarrage demandé : $(mot test -e "$R/var/run/reboot-required")"
  if attendre_sains; then echo "conteneurs en marche et sains : oui"; else echo "conteneurs en marche et sains : non"; code=1; fi
  return "$code"
}

commande_reprise() { # <essais> <pause en s> ; sans aucun « $ », que le système développerait. Réussie seulement si Horizon le CONFIRME.
  local h="timeout -k 5 60 docker exec $PILE-horizon php artisan"
  printf 'kill -CONT %s; for n in %s; do %s horizon:continue; sleep %s; if %s horizon:status | grep -q running; then exit 0; fi; done; exit 1' \
    "$PLANIFICATEUR" "$(seq -s ' ' "$1")" "$h" "$2" "$h"
}
reprendre() { # tout abandon rend le travail aux files
  local code=$?
  trap - EXIT; trap '' HUP INT TERM PIPE
  rm -f "$PREFS"
  if bash -c "$(commande_reprise 3 "$PAS")" > /dev/null 2>&1 < /dev/null; then
    systemctl stop axion-reprise.timer > /dev/null 2>&1
    echo "files et planificateur repris"
  else
    echo "files et planificateur à vérifier, nouvel essai automatique sur le serveur"
  fi
  exit "$code"
}
redemarrer() {
  local fin noms
  avant_geste
  ! installation_en_cours || refuser "installation de paquets en cours"
  PLANIFICATEUR=$(dk inspect -f '{{.State.Pid}}' "$PILE-scheduler")
  [[ "$PLANIFICATEUR" =~ ^[1-9][0-9]+$ ]] && noms=$(attendus) || refuser "conteneurs illisibles"
  # Armée AVANT la pause, pour après la plus longue attente possible.
  systemctl stop axion-reprise.timer axion-reprise.service > /dev/null 2>&1
  systemd-run --quiet --collect --unit=axion-reprise --on-active=$((ATTENTE_TACHES + 900)) bash -c "$(commande_reprise 30 10)" > /dev/null 2>&1 \
    || refuser "redémarrage impossible à programmer"
  trap reprendre EXIT; trap 'exit 1' HUP INT TERM PIPE
  # Plus rien de nouveau ne part ; ce qui tourne finit.
  dk exec "$PILE-horizon" php artisan horizon:pause > /dev/null || refuser "files impossibles à mettre en pause"
  kill -STOP "$PLANIFICATEUR" || refuser "planificateur impossible à geler"
  dk exec "$PILE-scheduler" sh -c "$APF_ARRET_PASSAGE"
  fin=$((SECONDS + ATTENTE_TACHES))
  until [[ "$(dk exec "$PILE-horizon" php artisan horizon:status)" == *paused* ]] && [ "$(reserves)" = 0 ] && [ "$(apf_taches "$PILE-scheduler")" = 0 ]; do
    [ "$SECONDS" -lt "$fin" ] || refuser "des travaux ne finissent pas, rien n'a été redémarré"
    echo attente || exit 1 # jamais affiché : si plus personne n'écoute (atelier annulé, connexion coupée), cette ligne échoue et tout reprend
    sleep "$PAS"
  done
  # L'attente a pu durer 15 minutes : ce qui a changé depuis les gardes est relu.
  ! calcul_long || refuser "des travaux ne finissent pas, rien n'a été redémarré"
  ! installation_en_cours || refuser "installation de paquets en cours"
  paquets_en_ordre && amorce_ok && acces_distant_ok > /dev/null 2>&1 || refuser "une garde est mauvaise"
  hors_sauvegardes || refuser "heure des sauvegardes (02:30 à 04:15 UTC)"
  base CHECKPOINT > /dev/null || refuser "la base ne répond pas" # son arrêt tient alors dans le délai de Docker (10 s)
  { cat "$R/proc/sys/kernel/random/boot_id" && mot pare_feu 2> /dev/null && printf '%s\n' "$noms"; } > "$MEMOIRE" || refuser "mémoire impossible à écrire"
  # Le planificateur gelé ferait attendre Docker 300 s : il est tué une fois Docker en cours d'arrêt (il ne le relance plus alors).
  # Si la machine ne s'éteint pas, la dernière commande rallume Docker ; sinon l'extinction l'emporte avant.
  echo attente || exit 1
  systemd-run --quiet --collect --on-active=5 --timer-property=AccuracySec=1s \
    bash -c "systemctl stop --no-block docker.socket docker.service; sleep 15; kill -KILL $PLANIFICATEUR; systemctl reboot; sleep 120; systemctl start docker.service" > /dev/null 2>&1 \
    || refuser "redémarrage impossible à programmer"
  trap - EXIT HUP INT TERM PIPE
  echo "redémarrage programmé"
}

verifier() { # après le redémarrage ; 3 : pas encore redémarré, 2 : pas encore prêt
  local avant feu noms ports=0
  { read -r avant && read -r feu && noms=$(cat); } < "$MEMOIRE" || return 2
  [ "$avant" != "$(cat "$R/proc/sys/kernel/random/boot_id")" ] || { echo "serveur redémarré : non"; return 3; }
  echo "serveur redémarré : oui"
  sains "$noms" && echo "conteneurs en marche et sains : oui" || return 2
  [ "$(base 'select 1')" = 1 ] && echo "base : répond" || return 2
  echo "base arrêtée proprement : $(mot arret_propre)"
  if ports_attendus; then echo "ports publiés attendus : oui"; else echo "ports publiés attendus : non"; ports=2; fi
  if reseau_ok && { [ "$feu" = non ] || pare_feu; } 2> /dev/null; then echo "réglages réseau attendus : oui"; else echo "réglages réseau attendus : non"; return 2; fi
  return "$ports"
}
arret_propre() { # écrit par PostgreSQL à son démarrage
  local lu
  lu=$(timeout -k 5 60 docker logs --since 20m "$PILE-postgres" 2>&1 < /dev/null)
  [[ "$lu" == *'database system was shut down at'* && "$lu" != *'not properly shut down'* ]]
}

principal() {
  PREFS=''
  cd "$2" && [ "$(id -u)" = 0 ] || refuser "serveur inattendu"
  case "$1" in
    verifier) verifier; return ;;
    relancer-proxy) dk restart -t 10 "$PILE-caddy" > /dev/null; return ;; # l'API a pu changer d'adresse interne
  esac
  hors_sauvegardes || refuser "heure des sauvegardes (02:30 à 04:15 UTC)"
  preparer_apt || refuser "distribution inattendue"
  case "$1" in
    etat) controler || true ;;
    appliquer) appliquer ;;
    redemarrer) redemarrer ;;
    *) refuser "action hors liste" ;;
  esac
}
principal "$@"; code=$?
[ -z "$PREFS" ] || rm -f "$PREFS"
exit "$code"
