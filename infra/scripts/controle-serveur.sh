#!/usr/bin/env bash
# Contrôle d'hygiène du serveur — LECTURE SEULE. Joué par .github/workflows/controle-serveur.yml (arrivé par l'entrée standard).
#
# N'arrête rien, n'efface rien, ne modifie rien, n'installe rien. Seules écritures : son compte rendu (dossier 700,
# fichier 600) et le retrait de ses propres comptes rendus au-delà de 20.
# La sortie standard ne porte que des lignes « rubrique : bon » ou « rubrique : à voir ». Tout le détail, sorties et
# erreurs des commandes comprises, va dans le compte rendu.
#
# Reçoit : ADRESSES_A_SURVEILLER (séparées par des espaces), JOURS (1 à 90, 14 par défaut).
# CTRL_RACINE : préfixe des chemins lus, pour les essais seulement (vide sur le serveur).

# Fonctions appelées par leur nom (rubrique) ; /etc/passwd est seulement lu.
# shellcheck disable=SC2329,SC2317,SC2094

set -u
umask 077
exec 4>&1 >/dev/null 2>&1

R="${CTRL_RACINE:-}"
ADRESSES="${ADRESSES_A_SURVEILLER:-}"
CONTENEURS_ATTENDUS="
axion-crm-postgres axion-crm-redis axion-crm-api axion-crm-horizon axion-crm-reverb axion-crm-scheduler axion-crm-app axion-crm-caddy
axion-crm-staging-postgres axion-crm-staging-redis axion-crm-staging-api axion-crm-staging-horizon axion-crm-staging-scheduler
axion-crm-staging-app axion-crm-staging-reverb axion-crm-staging-caddy-inutilise
axion-crm-prometheus axion-crm-alertmanager axion-crm-grafana axion-crm-loki axion-crm-promtail axion-crm-tempo
axion-crm-glitchtip axion-crm-uptime-kuma
"
PORTS_ATTENDUS=" 22 80 443 "

# Chiffres seulement : aucune autre forme n'atteint un calcul.
N="${JOURS:-14}"
[[ "$N" =~ ^([1-9]|[1-8][0-9]|90)$ ]] || N=14

EST_ROOT=non
[ "$(id -u)" = 0 ] && EST_ROOT=oui

# ── Compte rendu ─────────────────────────────────────────────────────────────
if [ "$EST_ROOT" = oui ]; then DOSSIER="$R/root/controle-serveur"; else DOSSIER="${HOME:-/nonexistent}/controle-serveur"; fi
RAPPORT=/dev/null
NOM="$DOSSIER/$(date -u +%Y%m%dT%H%M%SZ).txt"
if [ ! -L "$DOSSIER" ] && mkdir -p "$DOSSIER" && chmod 700 "$DOSSIER" && [ ! -e "$NOM" ]; then
  RAPPORT="$NOM"
  : >"$RAPPORT" || RAPPORT=/dev/null
fi
exec >>"$RAPPORT" 2>&1
echo "contrôle d'hygiène — $(date -u) — période : $N jours — droits d'administration : $EST_ROOT"

# ── Outils ───────────────────────────────────────────────────────────────────
# Fichiers et liens modifiés ou changés depuis N jours sous les chemins donnés (les absents sont ignorés).
recents() {
  local c presents=()
  for c in "$@"; do [ -e "$c" ] && presents+=("$c"); done
  [ "${#presents[@]}" -gt 0 ] || return 0
  find "${presents[@]}" -ignore_readdir_race \( -type f -o -type l \) \( -mtime -"$N" -o -ctime -"$N" \) -print
}

# Dossiers personnels de tous les comptes.
foyers() { awk -F: '$6 != "" && $6 != "/" { print $6 }' "$R/etc/passwd" | sort -u; }

# Numéro de processus de chaque conteneur en marche.
pids_conteneurs() {
  local noms nom
  noms=$(docker ps --format '{{.Names}}') || return 1
  for nom in $noms; do
    docker inspect --format '{{.State.Pid}}' "$nom" || return 1
  done
}

# ── (a) et (b) programmes en cours ───────────────────────────────────────────
programmes_temporaires() {
  local ko=0 vus=0 p exe cwd
  for p in "$R"/proc/[0-9]*; do
    exe=$(readlink "$p/exe") || exe=""
    cwd=$(readlink "$p/cwd") || cwd=""
    [ -n "$exe" ] && vus=$((vus + 1))
    case "$exe" in /tmp/* | /var/tmp/* | /dev/shm/* | /run/user/*) echo "${p##*/} exe $exe"; ko=1 ;; esac
    case "$cwd" in /tmp | /tmp/* | /var/tmp | /var/tmp/* | /dev/shm | /dev/shm/* | /run/user/*) echo "${p##*/} cwd $cwd ($exe)"; ko=1 ;; esac
  done
  [ "$vus" -gt 0 ] || ko=1
  return "$ko"
}

programmes_effaces() {
  local ko=0 vus=0 p exe
  for p in "$R"/proc/[0-9]*; do
    exe=$(readlink "$p/exe") || continue
    vus=$((vus + 1))
    case "$exe" in *" (deleted)") echo "${p##*/} $exe"; ko=1 ;; esac
  done
  [ "$vus" -gt 0 ] || ko=1
  return "$ko"
}

# ── (c) adresses à surveiller ────────────────────────────────────────────────
connexions() {
  local ko=0 a liste=() motifs f sortie
  read -r -a liste <<<"${ADRESSES//$'\n'/ }"
  [ "${#liste[@]}" -gt 0 ] || { echo "liste d'adresses vide"; return 1; }
  for a in "${liste[@]}"; do
    [[ "$a" =~ ^[0-9A-Fa-f]*[.:][0-9A-Fa-f.:]*$ ]] || { echo "adresse illisible dans la liste : $a"; return 1; }
  done
  motifs=$(printf '%s\n' "${liste[@]}")
  echo "adresses cherchées : ${liste[*]}"
  chercher() { grep -a -i -w -F -f <(printf '%s\n' "$motifs"); }

  if sortie=$(ss -Htan); then chercher <<<"$sortie" && ko=1; else ko=1; fi
  if [ -r "$R/proc/net/nf_conntrack" ]; then
    chercher <"$R/proc/net/nf_conntrack" && ko=1
  elif command -v conntrack; then
    conntrack -L | chercher && ko=1
  else
    echo "table de suivi des connexions : non lisible"
  fi
  while IFS= read -r f; do
    zcat -f -- "$f" | chercher && { echo "trouvé dans $f"; ko=1; }
  done < <(find "$R/var/log" -maxdepth 3 -type f \( -name 'ufw.log*' -o -name 'kern.log*' -o -name 'syslog*' -o -name 'auth.log*' \
    -o -path '*/caddy/*' -o -path '*/nginx/*' -o -path '*/haproxy*' \) -mtime -"$N")
  journalctl --no-pager -q -k --since "-$N days" | chercher && ko=1
  journalctl --no-pager -q -t sshd --since "-$N days" | chercher && ko=1
  if sortie=$(docker ps --format '{{.Names}}'); then
    if grep -qx axion-crm-caddy <<<"$sortie"; then
      timeout 120 docker logs --since "$((N * 24))h" axion-crm-caddy 2>&1 | chercher && ko=1
    fi
  else
    ko=1
  fi
  return "$ko"
}

# ── (d) tâches programmées ───────────────────────────────────────────────────
taches() {
  local ko=0 liste unites u reel foyer chemins
  [ -d "$R/etc" ] || return 1
  chemins=("$R/var/spool/cron" "$R/etc/crontab" "$R/etc/anacrontab" "$R"/etc/cron* "$R/etc/systemd/system" "$R/etc/systemd/user"
    "$R/usr/local/lib/systemd" "$R/run/systemd/transient" "$R/var/spool/at")
  while IFS= read -r foyer; do chemins+=("$R$foyer/.config/systemd/user"); done < <(foyers)
  liste=$(recents "${chemins[@]}") || ko=1
  # Sessions et conteneurs créent des unités éphémères (.scope, .slice) : ce ne sont pas des tâches programmées.
  liste=$(grep -v -E '/run/systemd/transient/[^/]*\.(scope|slice)' <<<"$liste")
  [ -n "$liste" ] && { echo "$liste"; ko=1; }
  # Services et minuteries livrés hors des paquets du système.
  unites=$(recents "$R/usr/lib/systemd/system" "$R/lib/systemd/system") || ko=1
  while IFS= read -r u; do
    case "$u" in *.service | *.timer) ;; *) continue ;; esac
    reel="${u#"$R"}"
    dpkg -S "$reel" || dpkg -S "${reel#/usr}" || { echo "hors paquets : $reel"; ko=1; }
  done <<<"$unites"
  return "$ko"
}

# ── (e) clés d'accès ─────────────────────────────────────────────────────────
cles() {
  local ko=0 liste foyer chemins=("$R/etc/ssh/sshd_config" "$R/etc/ssh/sshd_config.d" "$R/root/.ssh/authorized_keys" "$R/root/.ssh/authorized_keys2")
  [ -r "$R/etc/passwd" ] && [ -e "$R/etc/ssh/sshd_config" ] || return 1
  while IFS= read -r foyer; do chemins+=("$R$foyer/.ssh/authorized_keys" "$R$foyer/.ssh/authorized_keys2"); done < <(foyers)
  liste=$(recents "${chemins[@]}") || ko=1
  [ -n "$liste" ] && { echo "$liste"; ko=1; }
  return "$ko"
}

# ── (f) comptes ──────────────────────────────────────────────────────────────
comptes() {
  local ko=0 nom uid foyer shell naissance liste limite
  [ -r "$R/etc/passwd" ] && [ -e "$R/etc/sudoers" ] || return 1
  limite=$(($(date +%s) - N * 86400))
  while IFS=: read -r nom _ uid _ _ foyer shell; do
    [ "$uid" = 0 ] && [ "$nom" != root ] && { echo "autre compte d'identifiant 0 : $nom"; ko=1; }
    [ "$nom" = root ] && continue
    case "$shell" in */nologin | */false | */sync | */halt | */shutdown) continue ;; esac
    # La date de création d'un compte n'est pas notée : celle de son dossier personnel en tient lieu.
    naissance=0
    [ -n "$foyer" ] && [ -d "$R$foyer" ] && naissance=$(stat -c %W "$R$foyer")
    if [[ "$naissance" =~ ^[1-9][0-9]*$ ]]; then
      [ "$naissance" -gt "$limite" ] && { echo "compte récent : $nom ($foyer)"; ko=1; }
    elif [ -n "$(recents "$R/etc/passwd")" ]; then
      echo "compte sans date connue, liste des comptes modifiée récemment : $nom"
      ko=1
    fi
  done <"$R/etc/passwd"
  liste=$(recents "$R/etc/sudoers" "$R/etc/sudoers.d") || ko=1
  [ -n "$liste" ] && { echo "$liste"; ko=1; }
  return "$ko"
}

# ── (g) ports ouverts ────────────────────────────────────────────────────────
# Une adresse de boucle ou de réseau privé n'est pas « tout Internet ».
publique() {
  local a="${1%\%*}"
  a="${a#\[}"
  a="${a%\]}"
  a="${a%\%*}"
  case "${a#::ffff:}" in
    127.* | ::1 | 10.* | 192.168.* | 172.1[6-9].* | 172.2[0-9].* | 172.3[01].* | fe80:* | f[cd]??:*) return 1 ;;
  esac
  return 0
}

ports() {
  local ko=0 sortie local_ port proto e
  for proto in t u; do
    sortie=$(ss -Hl"$proto"n) || { ko=1; continue; }
    [ "$proto" = t ] && [ -z "$sortie" ] && ko=1
    while read -r _ _ _ local_ _; do
      [ -n "$local_" ] || continue
      port="${local_##*:}"
      publique "${local_%:*}" || continue
      # Demande d'adresse au réseau (DHCP) : l'écoute est normale.
      [ "$proto" = u ] && { [ "$port" = 68 ] || [ "$port" = 546 ]; } && continue
      [[ "$PORTS_ATTENDUS" == *" $port "* ]] || { echo "écoute $proto : $local_"; ko=1; }
    done <<<"$sortie"
  done
  # Ports publiés par Docker (visibles même sans programme en écoute sur l'hôte).
  sortie=$(docker ps --format '{{.Ports}}') || return 1
  while IFS= read -r e; do
    e="${e%%->*}"
    publique "${e%:*}" || continue
    port="${e##*:}"
    [[ "$PORTS_ATTENDUS" == *" $port "* ]] || { echo "publié par un conteneur : $e"; ko=1; }
  done < <(tr ',' '\n' <<<"$sortie" | tr -d ' ' | grep -e '->')
  return "$ko"
}

# ── (h) conteneurs ───────────────────────────────────────────────────────────
conteneurs() {
  local ko=0 noms nom detail prive montages attendus=" ${CONTENEURS_ATTENDUS//$'\n'/ } "
  noms=$(docker ps --format '{{.Names}}') || return 1
  [ -n "$noms" ] || return 1
  for nom in $noms; do
    [[ "$attendus" == *" $nom "* ]] || { echo "conteneur non prévu : $nom"; ko=1; }
    detail=$(docker inspect --format '{{.Name}}|{{.HostConfig.Privileged}}|{{range .Mounts}}{{.Source}},{{end}}' "$nom") || { ko=1; continue; }
    IFS='|' read -r _ prive montages <<<"$detail"
    [ "$prive" = false ] || { echo "conteneur privilégié : $nom"; ko=1; }
    case ",$montages" in
      *docker.sock* | *,/, | *,/,* | *,/run, | *,/run,* | *,/var/run, | *,/var/run,*) echo "montage sensible : $nom $montages"; ko=1 ;;
    esac
  done
  return "$ko"
}

# ── (i) exécutables récents ──────────────────────────────────────────────────
executables() {
  local ko=0 pids pid liste c temporaires=("$R/tmp" "$R/var/tmp" "$R/dev/shm" "$R/run/user") publics presents
  publics=("$R/opt/axion-crm-pro/backend/public" "$R/opt/axion-crm-pro/backend/storage/app/public")
  if pids=$(pids_conteneurs); then
    for pid in $pids; do
      temporaires+=("$R/proc/$pid/root/tmp" "$R/proc/$pid/root/var/tmp" "$R/proc/$pid/root/dev/shm")
      publics+=("$R/proc/$pid/root/var/www/html/public" "$R/proc/$pid/root/var/www/html/storage/app/public" "$R/proc/$pid/root/srv/app/dist")
    done
  else
    ko=1
  fi
  presents=()
  for c in "${temporaires[@]}"; do [ -d "$c" ] && presents+=("$c"); done
  if [ "${#presents[@]}" -gt 0 ]; then
    liste=$(find "${presents[@]}" -ignore_readdir_race -type f -perm /111 \( -mtime -"$N" -o -ctime -"$N" \) -print) || ko=1
    [ -n "$liste" ] && { echo "$liste"; ko=1; }
  fi
  presents=()
  for c in "${publics[@]}"; do [ -d "$c" ] && presents+=("$c"); done
  if [ "${#presents[@]}" -gt 0 ]; then
    # Le point d'entrée de l'application est recréé à chaque mise en ligne : lui seul est attendu.
    liste=$(find "${presents[@]}" -ignore_readdir_race -type f \
      \( -perm /111 -o -iname '*.php*' -o -iname '*.phtml' -o -iname '*.phar' -o -iname '*.sh' -o -iname '*.cgi' \) \
      ! -path '*/var/www/html/public/index.php' ! -path '*/backend/public/index.php' \
      \( -mtime -"$N" -o -ctime -"$N" \) -print) || ko=1
    [ -n "$liste" ] && { echo "$liste"; ko=1; }
  fi
  return "$ko"
}

# ── (j) mises à jour de sécurité ─────────────────────────────────────────────
mises_a_jour() {
  local ko=0 sortie frais
  # Aucun cache écrit : la liste est seulement lue.
  sortie=$(apt -o Dir::Cache::pkgcache= -o Dir::Cache::srcpkgcache= list --upgradable) || return 1
  grep -e '-security' <<<"$sortie" && ko=1
  [ -e "$R/var/run/reboot-required" ] && { echo "redémarrage attendu"; ko=1; }
  # Des listes de paquets vieilles de plus de 7 jours ne prouvent rien.
  frais=$(find "$R/var/lib/apt/periodic/update-success-stamp" "$R/var/lib/apt/lists" -maxdepth 1 -type f -mtime -7 -name '*[se]*')
  [ -n "$frais" ] || { echo "listes de paquets anciennes ou illisibles"; ko=1; }
  return "$ko"
}

# ── (k) compte rendu protégé ─────────────────────────────────────────────────
protege() {
  [ "$RAPPORT" != /dev/null ] || return 1
  [ "$(stat -c '%a %u' "$DOSSIER")" = "700 0" ] && [ "$(stat -c '%a %u' "$RAPPORT")" = "600 0" ]
}

# ── Déroulé ──────────────────────────────────────────────────────────────────
# Chaque rubrique joue à part : une erreur dans l'une n'arrête pas les autres. Sans droits d'administration,
# rien n'est tenu pour contrôlé.
rubrique() {
  local verdict='à voir'
  echo
  echo "=== $1"
  if ("$2") && [ "$EST_ROOT" = oui ]; then verdict=bon; fi
  echo "verdict : $verdict"
  printf '%s : %s\n' "$1" "$verdict" >&4
}

# Ne garde que les 20 derniers comptes rendus (les siens, reconnus à leur nom).
garder_vingt() {
  [ "$RAPPORT" != /dev/null ] || return 0
  local f tous=("$DOSSIER"/[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]Z.txt)
  local trop=$((${#tous[@]} - 20))
  [ "$trop" -gt 0 ] || return 0
  for f in "${tous[@]:0:trop}"; do
    rm -f -- "$f"
  done
}

principal() {
  rubrique programmes-temporaires programmes_temporaires
  rubrique programmes-effaces programmes_effaces
  rubrique connexions-a-surveiller connexions
  rubrique taches-programmees taches
  rubrique cles-d-acces cles
  rubrique comptes comptes
  rubrique ports-ouverts ports
  rubrique conteneurs conteneurs
  rubrique executables-recents executables
  rubrique mises-a-jour mises_a_jour
  rubrique compte-rendu-protege protege
  garder_vingt
}

# L'entrée standard porte ce script : aucune commande ne doit la lire.
principal </dev/null
exit 0
