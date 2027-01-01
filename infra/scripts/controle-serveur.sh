#!/usr/bin/env bash
# Contrôle d'hygiène du serveur — LECTURE SEULE. Joué par .github/workflows/controle-serveur.yml (arrivé par l'entrée standard).
#
# N'arrête rien, n'efface rien, ne modifie rien, n'installe rien. Seules écritures : son compte rendu (dossier 700,
# fichier 600), sa copie chiffrée dans le même dossier, et le retrait de ses propres fichiers au-delà de 20.
# La sortie standard ne porte que des lignes « rubrique : bon | expliqué | inexpliqué » (« mises-a-jour : bon | à faire » ;
# « connexions-sortantes » a un mot de plus, « partiel » : tout ce qui est vu est reconnu, les connexions passées non vues).
# « expliqué » : tout ce qui a été trouvé a une cause banale PROUVÉE sur le serveur ; dans le doute, « inexpliqué ».
# La partie « espace » (disques, base, journaux, /dev/shm) n'a pas de verdict : elle ne se lit que dans le compte rendu.
# Tout le détail (éléments, cause de chacun, erreurs des commandes) va dans le compte rendu.
#
# Reçoit : JOURS (1 à 90, 14 par défaut). Chaque rubrique est bornée à BORNE secondes : au-delà, « inexpliqué ».
# EMPREINTES : fichiers du dépôt (« empreinte git, chemin »), apportés de GitHub par l'atelier. La copie du dépôt présente sur
# le serveur ne sert jamais de référence : elle peut y être modifiée. Liste absente : aucun fichier du dépôt n'est reconnu.
# COFFRE (facultatif) : « chiffrer » = après le contrôle, copie chiffrée du compte rendu pour le certificat CERTIFICAT, qui doit
# être exactement celui dont l'empreinte est écrite ici ; « sortir » = rend cette copie seule (base64 entre deux repères), sans
# rien contrôler. JETON (chiffres) nomme la copie du passage en cours.
# CTRL_RACINE : préfixe des chemins lus, pour les essais seulement (vide sur le serveur).

# Fonctions appelées par leur nom (rubrique) ; /etc/passwd est seulement lu.
# Les programmes awk et les fonctions exportées gardent leurs `$` entre apostrophes.
# shellcheck disable=SC2329,SC2317,SC2094,SC2016

set -u
umask 077
exec 4>&1 >/dev/null 2>&1

R="${CTRL_RACINE:-}"
[ -n "$R" ] || PATH=/usr/sbin:/usr/bin:/sbin:/bin
unset LD_PRELOAD LD_LIBRARY_PATH BASH_ENV OPENSSL_CONF OPENSSL_MODULES OPENSSL_ENGINES
export LC_ALL=C PATH
BORNE=120
[[ "${CTRL_BORNE:-}" =~ ^[1-9]$ ]] && BORNE="$CTRL_BORNE"
CONTENEURS_ATTENDUS="
axion-crm-postgres axion-crm-redis axion-crm-api axion-crm-horizon axion-crm-reverb axion-crm-scheduler axion-crm-app axion-crm-caddy
axion-crm-staging-postgres axion-crm-staging-redis axion-crm-staging-api axion-crm-staging-horizon axion-crm-staging-scheduler
axion-crm-staging-app axion-crm-staging-reverb axion-crm-staging-caddy-inutilise
axion-crm-prometheus axion-crm-alertmanager axion-crm-grafana axion-crm-loki axion-crm-promtail axion-crm-tempo
axion-crm-glitchtip axion-crm-uptime-kuma
"
# Conteneurs qui lisent les sites et les services tiers (commandes lancées à la main, files, planificateur).
CONTENEURS_DE_COLLECTE=" axion-crm-api axion-crm-horizon axion-crm-scheduler axion-crm-staging-api axion-crm-staging-horizon axion-crm-staging-scheduler "
PORTS_ATTENDUS=" 22 80 443 "
EMPREINTE_CERTIFICAT="A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8"
# Les essais fabriquent leur propre clé ; sur le serveur, l'empreinte écrite ici est la seule.
[ -z "$R" ] || EMPREINTE_CERTIFICAT="${CTRL_EMPREINTE_CERT:-$EMPREINTE_CERTIFICAT}"
# Taille fixe de ce qui est chiffré : la taille du fichier publié ne dit rien du serveur.
TAILLE_CLAIRE=4194304
TAILLE_MAX=5242880

# Chiffres seulement : aucune autre forme n'atteint un calcul.
N="${JOURS:-14}"
EMPREINTES="${EMPREINTES:-}"
# Une variable trop longue empêcherait de lancer les commandes.
[ "${#EMPREINTES}" -le 100000 ] || EMPREINTES=""
[[ "$N" =~ ^([1-9]|[1-8][0-9]|90)$ ]] || N=14

EST_ROOT=non
[ "$(id -u)" = 0 ] && EST_ROOT=oui

# ── Compte rendu ─────────────────────────────────────────────────────────────
if [ "$EST_ROOT" = oui ]; then DOSSIER="$R/root/controle-serveur"; else DOSSIER="${HOME:-/nonexistent}/controle-serveur"; fi
RAPPORT=/dev/null
JETON="${JETON:-}"
[[ "$JETON" =~ ^[0-9]{1,20}-[0-9]{1,4}$ ]] || JETON=""
CHIFFRE="$DOSSIER/coffre-$JETON.cms"

# Seconde connexion : la copie chiffrée du passage, et rien d'autre.
if [ "${COFFRE:-}" = sortir ]; then
  [ -n "$JETON" ] && [ "$EST_ROOT" = oui ] && [ ! -L "$DOSSIER" ] && [ -f "$CHIFFRE" ] && [ ! -L "$CHIFFRE" ] || exit 0
  [ "$(stat -c '%a %u' "$DOSSIER")" = "700 0" ] && [ "$(stat -c '%a %u' "$CHIFFRE")" = "600 0" ] || exit 0
  [ "$(stat -c %s "$CHIFFRE")" -le "$TAILLE_MAX" ] || exit 0
  { echo '-----COFFRE-DEBUT-----'; base64 -w 76 "$CHIFFRE"; echo '-----COFFRE-FIN-----'; } >&4
  exit 0
fi

NOM="$DOSSIER/$(date -u +%Y%m%dT%H%M%SZ).txt"
if [ ! -L "$DOSSIER" ] && mkdir -p "$DOSSIER" && chmod 700 "$DOSSIER" && [ ! -e "$NOM" ]; then
  RAPPORT="$NOM"
  : >"$RAPPORT" || RAPPORT=/dev/null
  # Fichiers de travail du shell : dans le dossier protégé, jamais dans un dossier commun.
  export TMPDIR="$DOSSIER"
fi
exec >>"$RAPPORT" 2>&1
echo "contrôle d'hygiène — $(date -u) — période : $N jours — droits d'administration : $EST_ROOT"

# ── Outils ───────────────────────────────────────────────────────────────────
# Fichiers et liens modifiés ou changés depuis N jours sous les chemins donnés (les absents sont ignorés).
recents() {
  local c presents=()
  for c in "$@"; do [ -e "$c" ] && presents+=("$c"); done
  [ "${#presents[@]}" -gt 0 ] || return 0
  find "${presents[@]}" -ignore_readdir_race \( -type f -o -type l \) \( -mtime -"$N" -o -ctime -"$N" \) "${FIN_DE_NOM:--print}"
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

# Reçoit des chemins ; rend ceux qu'aucun paquet du système ne connaît (/lib et /usr/lib sont le même dossier).
hors_paquets() {
  awk '{ c = $0; sub(/^\/usr\//, "/", c) } source == 1 { connu[c] = 1; next } !(c in connu)' \
    source=1 <(cat "$R"/var/lib/dpkg/info/*.list) source=2 -
}

# Reçoit des chemins de fichiers ; rend ceux qui ne sont pas, à l'octet près, ceux d'un paquet du système.
alteres() {
  local f
  while IFS= read -r f; do
    [ -n "$f" ] || continue
    if [ -L "$R$f" ]; then hors_paquets <<<"$f"; else printf '%s  %s\n' "$(md5sum <"$R$f" | cut -c1-32)" "${f#/}"; fi
  done | awk '/^\// { print; next } { c = $0; sub(/  usr\//, "  ", c) } source == 1 { connu[c] = 1; next } !(c in connu) { print "/" substr($0, 35) }' \
    source=1 <(cat "$R"/var/lib/dpkg/info/*.md5sums) source=2 -
}

# ── Causes banales ───────────────────────────────────────────────────────────
# Sortie d'une rubrique : 0 = rien ; 30 = tout ce qui a été trouvé a une cause reconnue ; autre = inexpliqué.
conclure() {
  [ "$1" = 0 ] || return 1
  [ "$2" = 0 ] || return 30
  return 0
}

# Listes de paquets qui livrent le chemin $1 (/usr/x et /x sont le même fichier).
listes_de() {
  local autre
  # `grep -F` lirait un retour à la ligne comme un second chemin.
  case "$1" in *$'\n'*) return 1 ;; esac
  case "$1" in /usr/*) autre="${1#/usr}" ;; *) autre="/usr$1" ;; esac
  grep -lxF -e "$1" -e "$autre" "$R"/var/lib/dpkg/info/*.list
}

# Chemin visé par le lien $1, sans suivre plus loin.
cible_de() {
  local t
  # Lu jusqu'à l'octet nul : `$(...)` effacerait un retour à la ligne final, donc viserait un autre fichier.
  IFS= read -r -d '' t < <(readlink -z "$R$1") || return 1
  case "$t" in '' | *$'\n'*) return 1 ;; esac
  t="${t#"$R"}"
  case "$t" in /*) ;; *) t="${1%/*}/$t" ;; esac
  realpath -ms -- "$t"
}

# Vrai si un paquet du système livre le chemin $1 et que son contenu est, à l'octet près, celui du paquet
# (empreinte du paquet, ou du fichier de configuration d'origine). Un lien livré doit viser un tel fichier.
du_paquet() {
  local c="$1" niveau="${2:-0}" cible h
  [ -n "$(listes_de "$c")" ] || return 1
  if [ -L "$R$c" ]; then
    [ "$niveau" -lt 3 ] && cible=$(cible_de "$c") && du_paquet "$cible" $((niveau + 1))
    return
  fi
  [ -f "$R$c" ] || return 1
  h=$(md5sum <"$R$c" | cut -c1-32)
  cat "$R"/var/lib/dpkg/info/*.md5sums |
    H="$h" C="$c" awk 'BEGIN { c = ENVIRON["C"]; sub(/^\/usr\//, "/", c) }
      substr($0, 1, 32) == ENVIRON["H"] { f = "/" substr($0, 35); sub(/^\/usr\//, "/", f); if (f == c) vu = 1 }
      END { exit !vu }' && return 0
  [ -r "$R/var/lib/dpkg/status" ] && H="$h" C="$c" awk '$1 == ENVIRON["C"] && $2 == ENVIRON["H"] { vu = 1 } END { exit !vu }' "$R/var/lib/dpkg/status"
}

# Vrai si le fichier $1 (non vide, pas un lien) est à l'octet près le fichier $2 du dépôt.
du_depot() {
  local h
  [ -f "$1" ] && [ ! -L "$1" ] && [ -s "$1" ] || return 1
  h=$({ printf 'blob %s\0' "$(stat -c %s "$1")"; cat "$1"; } | sha1sum | cut -c1-40)
  grep -qxF -- "$h $2" <<<"$EMPREINTES"
}

# Vrai si $1 est une unité posée dans /etc/systemd/system sous son nom du dépôt (infra/), identique à l'octet près, et si
# tout chemin qu'elle cite est lui-même un fichier d'un paquet ou un fichier intact du dépôt.
unite_du_depot() {
  local c="$1" nom="${1##*/}" source cite trouve=non
  [ "$c" = "/etc/systemd/system/$nom" ] || return 1
  [[ "$nom" =~ ^[A-Za-z0-9_@-]+\.(service|timer)$ ]] || return 1
  while IFS= read -r source; do du_depot "$R$c" "$source" && trouve=oui; done \
    < <(awk -v n="$nom" '$2 ~ /^infra\// { f = $2; sub(/.*\//, "", f); if (f == n) print $2 }' <<<"$EMPREINTES")
  [ "$trouve" = oui ] || return 1
  while IFS= read -r cite; do
    du_paquet "$cite" || du_depot "$R$cite" "${cite#/opt/axion-crm-pro/}" || return 1
  done < <(grep -E '^(Exec|Environment|WorkingDirectory|Root)' "$R$c" | grep -oE '/[^][:space:]"'"'"';:,]+')
}

# Moment de démarrage du programme $1 (secondes depuis 1970).
demarrage() {
  local base ticks parsec reste
  base=$(awk '$1 == "btime" { print $2 }' "$R/proc/stat")
  reste=$(cat "$1/stat") || return 1
  # Le nom du programme peut contenir des espaces et des parenthèses : on repart après la dernière.
  read -r -a ticks <<<"${reste##*) }"
  parsec=$(getconf CLK_TCK) || return 1
  [[ "$base" =~ ^[0-9]+$ && "${ticks[19]:-}" =~ ^[0-9]+$ && "$parsec" =~ ^[1-9][0-9]*$ ]] || return 1
  echo $((base + ticks[19] / parsec))
}

# Préalables communs aux deux causes d'un programme $1 au fichier effacé $2. Rend à l'appelant `debut` et `efface`.
efface_du_systeme() {
  local p="$1" c="$2" uid liens droits disque
  case "$c" in /usr/bin/* | /usr/sbin/* | /usr/lib/* | /usr/libexec/* | /bin/* | /sbin/* | /lib/*) ;; *) return 1 ;; esac
  # Le programme voit, à ce chemin, le fichier même du serveur : ce n'est donc pas celui d'un conteneur.
  [ "$p/root$c" -ef "$R$c" ] || return 1
  du_paquet "$c" || return 1
  debut=$(demarrage "$p") || return 1
  # Le fichier effacé lui-même, encore lisible par le noyau : à root, fermé en écriture aux autres, sur le même disque, et
  # vraiment effacé. Un compte ordinaire peut imiter le chemin (espace de noms à lui), pas le propriétaire.
  read -r uid liens droits disque efface < <(stat -L -c '%u %h %a %d %Z' "$p/exe") || return 1
  [[ "$uid $liens" == "0 0" && "$droits" =~ ^[0-7]+$ && "$efface" =~ ^[0-9]+$ ]] || return 1
  [ $((8#$droits & 8#22)) = 0 ] && [ "$disque" = "$(stat -c %d "$R$c")" ]
}

# Journal des paquets, archives comprises.
journal_des_paquets() { gzip -cdfq -- "$R"/var/log/dpkg.log*; }

# Programme $1, fichier effacé $2 : remplacé par une mise à jour de son paquet depuis son démarrage.
remplace_par_paquet() {
  local p="$1" c="$2" debut efface liste pose paquet
  efface_du_systeme "$p" "$c" || return 1
  while IFS= read -r liste; do
    pose=$(stat -c %Y "$liste") || continue
    [ "$pose" -gt "$debut" ] || continue
    # Effacé au moment de CETTE mise à jour, ou d'une autre du même paquet notée au journal (à 15 minutes près).
    [ "$efface" -ge $((pose - 900)) ] && [ "$efface" -le $((pose + 900)) ] && return 0
    paquet="${liste##*/}"
    paquet="${paquet%.list}"
    journal_des_paquets |
      awk -v p="${paquet%%:*}" -v de="$(date -d "@$((efface - 900))" '+%Y-%m-%d %H:%M:%S')" -v a="$(date -d "@$((efface + 900))" '+%Y-%m-%d %H:%M:%S')" '
        { q = $4; sub(/:.*/, "", q); t = $1 " " $2 }
        ($3 == "upgrade" || $3 == "install") && q == p && de <= t && t <= a { vu = 1 } END { exit !vu }' && return 0
  done < <(listes_de "$c")
  return 1
}

# Programme $1 sous /usr, fichier effacé $2 : aucun journal ne remonte assez loin pour dater la mise à jour qui l'a effacé, mais
# il a été lancé avant la dernière mise à jour de son paquet, effacé entre les deux, et le système demande lui-même un
# redémarrage. Un effacement que le journal couvre sans y montrer ce paquet n'est pas une mise à jour : sans cause.
redemarrage_attendu() {
  local p="$1" c="$2" debut efface liste pose premier
  [[ "$c" == /usr/* ]] && [ -f "$R/var/run/reboot-required" ] && efface_du_systeme "$p" "$c" || return 1
  [ "$efface" -ge "$debut" ] || return 1
  premier=$(journal_des_paquets | awk '$1 ~ /^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]$/ { t = $1 " " $2; if (m == "" || t < m) m = t } END { print m }')
  [[ "$(date -d "@$efface" '+%Y-%m-%d %H:%M:%S')" < "$premier" ]] || return 1
  while IFS= read -r liste; do
    pose=$(stat -c %Y "$liste") || continue
    [ "$pose" -gt "$debut" ] && [ "$efface" -le $((pose + 900)) ] && return 0
  done < <(listes_de "$c")
  return 1
}

# Le fichier $1 a changé à la minute de l'installation d'un paquet dont les scripts gèrent des comptes.
pendant_installation() {
  local forme t minute paquet trouve
  for forme in %Y %Z; do
    t=$(stat -c "$forme" "$1") || return 1
    minute=$(date -d "@$t" '+%Y-%m-%d %H:%M') || return 1
    trouve=non
    while IFS= read -r paquet; do
      [[ "$paquet" =~ ^[a-z0-9][a-z0-9.+-]+(:[a-z0-9]+)?$ ]] || continue
      grep -qE '(add|del)(user|group)|(user|group)(add|del|mod)|sysusers|update-passwd' \
        "$R/var/lib/dpkg/info/$paquet".p{re,ost}inst "$R/var/lib/dpkg/info/${paquet%%:*}".p{re,ost}inst && trouve=oui
    done < <(cat "$R/var/log/dpkg.log" "$R/var/log/dpkg.log.1" |
      awk -v m="$minute:" 'index($1 " " $2, m) == 1 && $3 ~ /^(install|upgrade|configure)$/ { print $4 }' | sort -u)
    [ "$trouve" = oui ] || return 1
  done
}

# Vrai si la liste des comptes ne porte rien qu'un paquet ne ferait pas : compte sans mot de passe ou au mot de passe rangé hors
# de shadow, groupe de root, et, pour un compte du système (1 à 999), mot de passe utilisable ou groupe donnant de grands droits.
comptes_plausibles() {
  awk -F: '
    FNR == 1 { fichier++ }
    fichier == 1 { uid[$1] = $3; if ($2 != "x" || ($4 + 0 == 0 && $1 != "root")) mal = 1; next }
    fichier == 2 { if ($2 == "" || (0 < uid[$1] + 0 && uid[$1] + 0 < 1000 && $2 !~ /^[!*]/)) mal = 1; next }
    $1 ~ /^(root|sudo|admin|wheel|docker|lxd|shadow|disk)$/ { n = split($4, m, ","); for (i = 1; i <= n; i++) if (uid[m[i]] + 0 < 1000 && m[i] != "root") mal = 1 }
    END { exit (mal || fichier != 3) }' "$R/etc/passwd" "$R/etc/shadow" "$R/etc/group"
}

# Mise en service d'une unité : lien « *.wants / *.requires » qui porte le nom de l'unité (ou d'une instance du modèle)
# visée, elle-même reconnue.
mise_en_service() {
  local c="$1" cible nom
  case "$c" in /etc/systemd/*.wants/* | /etc/systemd/*.requires/*) ;; *) return 1 ;; esac
  [ -L "$R$c" ] && cible=$(cible_de "$c") || return 1
  nom="${c##*/}"
  # Livrée par un paquet, mais elle ouvre une console root sans mot de passe.
  [ "$nom" != debug-shell.service ] || return 1
  # Une instance « nom@x.type » vise le modèle « nom@.type ».
  [ "${cible##*/}" = "$nom" ] || { [[ "$nom" == ?*@?*.* ]] && [ "${cible##*/}" = "${nom%%@*}@.${nom##*.}" ]; } || return 1
  du_paquet "$cible" || unite_du_depot "$cible"
}

# ── (a) et (b) programmes en cours ───────────────────────────────────────────
programmes_temporaires() {
  local ko=0 vus=0 p exe cwd
  for p in "$R"/proc/[0-9]*; do
    exe=$(readlink "$p/exe") || exe=""
    exe="${exe#"$R"}"
    cwd=$(readlink "$p/cwd") || cwd=""
    if [ -n "$exe" ]; then
      vus=$((vus + 1))
    elif [ "$(head -c 64 "$p/cmdline" | wc -c)" -gt 0 ]; then
      # Les fils du noyau n'ont ni programme ni ligne de commande ; tout autre programme illisible est à voir.
      echo "${p##*/} programme illisible"
      ko=1
    fi
    case "$exe" in /var/www/html/storage/* | /memfd:* | /tmp/* | /var/tmp/* | /dev/shm/* | /run/user/*) echo "${p##*/} exe $exe"; ko=1 ;; esac
    case "$cwd" in /tmp | /tmp/* | /var/tmp | /var/tmp/* | /dev/shm | /dev/shm/* | /run/user/*) echo "${p##*/} cwd $cwd ($exe)"; ko=1 ;; esac
  done
  [ "$vus" -gt 0 ] || ko=1
  return "$ko"
}

programmes_effaces() {
  local ko=0 expl=0 vus=0 p exe chemin
  for p in "$R"/proc/[0-9]*; do
    exe=$(readlink "$p/exe") || continue
    vus=$((vus + 1))
    case "$exe" in *" (deleted)") ;; *) continue ;; esac
    chemin="${exe% (deleted)}"
    if remplace_par_paquet "$p" "${chemin#"$R"}"; then
      echo "${p##*/} $exe : cause : programme d'un paquet du système mis à jour depuis son démarrage"
      expl=1
    elif redemarrage_attendu "$p" "${chemin#"$R"}"; then
      echo "${p##*/} $exe : cause : redémarrage attendu (lancé avant la dernière mise à jour de son paquet)"
      expl=1
    else
      echo "${p##*/} $exe : cause : aucune"
      ko=1
    fi
  done
  [ "$vus" -gt 0 ] || ko=1
  conclure "$ko" "$expl"
}

# ── (c) connexions sortantes ─────────────────────────────────────────────────
# Compte qui a lancé le programme $1 (identifiant).
lance_par() { awk '$1 == "Uid:" { print $2 }' "$R/proc/$1/status"; }

# Vrai si, depuis son image, le conteneur $1 n'a changé ni ses programmes, ni ses réglages PHP, ni le code de l'application.
conteneur_intact() {
  local changes
  changes=$(timeout 10 docker diff "$1") || return 1
  ! grep -E '^[ACD] (/usr/local/(bin|sbin|lib|etc/php)|/usr/bin/caddy$|/etc/ld\.so|/var/www/html/.*\.(php|phar)$)' <<<"$changes" |
    grep -vE '^C /usr/local/(bin|sbin|lib)$|^[ACD] /var/www/html/(storage|bootstrap/cache)/' | grep -q .
}

# Nature du programme $1 vu dans $2 (« hote » ou un conteneur, dont le premier programme est $3 s'il est intact) :
# php, caddy, systeme, sauvegarde, ou autre.
nature() {
  local p="$R/proc/$1" exe parent="$1" uid script
  exe=$(readlink "$p/exe") || { echo autre; return; }
  exe="${exe#"$R"}"
  case "$exe" in
    /usr/local/bin/php | /usr/local/sbin/php-fpm | /usr/bin/caddy)
      # Le fichier même du conteneur, et non un homonyme lancé d'ailleurs.
      if [ -z "$3" ] || [ ! "$p/exe" -ef "$R/proc/$3/root$exe" ]; then echo autre
      elif [ "$exe" = /usr/bin/caddy ]; then echo caddy
      else echo php; fi
      return
      ;;
    /usr/bin/dockerd | /usr/bin/docker | /usr/bin/containerd | /usr/libexec/docker/cli-plugins/docker-compose | \
      /usr/libexec/docker/cli-plugins/docker-buildx | /usr/lib/apt/methods/http | /usr/lib/git-core/git-remote-http | \
      /usr/lib/snapd/snapd | /usr/bin/ssh | /usr/bin/curl) ;;
    *) echo autre; return ;;
  esac
  # Le vrai fichier de l'hôte (pas un homonyme dans un conteneur), et tel que livré par son paquet.
  # SC2015 voulu : « autre » dès que l'une des deux vérifications échoue.
  # shellcheck disable=SC2015
  [ "$p/exe" -ef "$R$exe" ] && [ -z "$(alteres <<<"$exe")" ] || { echo autre; return; }
  # Un compte ordinaire peut lancer ces vrais programmes : seul root est attendu (et `_apt` pour les paquets).
  uid=$(lance_par "$1")
  if [ "$exe" = /usr/lib/apt/methods/http ] && [ -n "$uid" ] && [ "$uid" = "$(awk -F: '$1 == "_apt" { print $3 }' "$R/etc/passwd")" ]; then uid=0; fi
  [ "$uid" = 0 ] || { echo autre; return; }
  case "$exe" in /usr/bin/ssh | /usr/bin/curl) ;; *) echo systeme; return ;; esac
  # ssh et curl ne sont attendus que lancés par les scripts de sauvegarde du dépôt.
  for _ in 1 2 3 4 5 6 7 8; do
    parent=$(awk '$1 == "PPid:" { print $2 }' "$R/proc/$parent/status")
    [[ "$parent" =~ ^[1-9][0-9]*$ ]] || break
    script=$(tr '\0' '\n' <"$R/proc/$parent/cmdline" | grep -xE -m 1 '/opt/axion-crm-pro/infra/scripts/backup-(postgres|b2)\.sh') || continue
    # La ligne de commande s'imite : le parent est à root, et le script est celui du dépôt.
    if [ "$(lance_par "$parent")" = 0 ] && du_depot "$R$script" "${script#/opt/axion-crm-pro/}"; then echo sauvegarde; else echo autre; fi
    return
  done
  echo "autre"
}

# Règle : une destination est RECONNUE si elle est privée, locale ou un résolveur DNS du serveur ; ou, en TCP 80/443, si elle
# est jointe par PHP dans un conteneur de collecte, par Caddy dans le sien, ou par un programme du système sur l'hôte (lancé par
# root), et que ces programmes sont prouvés intacts ; ou si
# c'est la sauvegarde (443, 23) ou l'heure (UDP 123, hôte). « Expliquée » : courriel chiffré (TCP 993, 465, 587) tenu par PHP
# dans un conteneur de l'application. Tout le reste, port 25 compris (aucun code branché ne s'en sert), est « inexpliqué ».
connexions() {
  local ko=0 noms nom infos pid ips ip prises="" releve="" suivi code absent=0 pids="" reseaux f vues
  local -A premier=()
  noms=$(docker ps --format '{{.Names}}') || ko=1
  releve=$(ss -Htunap | sed 's/^/s hote /'; exit "${PIPESTATUS[0]}") || { echo "connexions de l'hôte illisibles"; ko=1; }
  for nom in $noms; do
    infos=$(docker inspect --format '{{.State.Pid}} {{range .NetworkSettings.Networks}}{{.IPAddress}} {{.GlobalIPv6Address}} {{end}}' "$nom") || { ko=1; continue; }
    read -r pid ips <<<"$infos"
    [[ "$pid" =~ ^[1-9][0-9]*$ ]] || { echo "conteneur illisible : $nom"; ko=1; continue; }
    if [[ "$CONTENEURS_DE_COLLECTE axion-crm-caddy " == *" $nom "* ]]; then
      if conteneur_intact "$nom"; then premier[$nom]="$pid"; else echo "programmes ou code changés depuis l'image, ou illisibles : $nom"; fi
    fi
    pids+=" $pid"
    for ip in $ips; do prises+="c $nom $ip"$'\n'; done
    # `ss` de l'hôte, dans le réseau du conteneur : rien n'est lancé dans le conteneur.
    releve+=$'\n'$(nsenter -t "$pid" -n ss -Htunap | sed "s/^/s $nom /"; exit "${PIPESTATUS[0]}") || { echo "connexions illisibles : $nom"; ko=1; }
  done
  suivi=(cat "$R/proc/net/nf_conntrack")
  if [ ! -r "$R/proc/net/nf_conntrack" ]; then
    suivi=(conntrack -L)
    # Outil absent : les connexions passées ne sont pas vues. Un outil présent qui échoue, lui, reste « inexpliqué ».
    command -v conntrack >/dev/null || { suivi=(true); absent=1; }
  fi
  if [ "$absent" = 1 ]; then
    # La table aurait montré aussi les connexions tenues dans un autre réseau que ceux de l'hôte et des conteneurs : relevées ici.
    reseaux=" $(readlink "$R/proc/1/ns/net") "
    for pid in $pids; do reseaux+="$(readlink "$R/proc/$pid/ns/net") "; done
    for f in "$R"/proc/[0-9]*/ns/net; do
      nom=$(readlink "$f") || continue
      [[ "$reseaux" != *" $nom "* ]] || continue
      pid="${f%/ns/net}"
      pid="${pid##*/}"
      if vues=$(nsenter -t "$pid" -n ss -Htunap); then
        reseaux+="$nom "
        releve+=$'\n'$(awk -v p="$pid" '{ print "s reseau-a-part-" p, $0 }' <<<"$vues")
      elif [ -L "${f%/ns/net}/exe" ]; then
        echo "réseau à part illisible : programme $pid"
        ko=1
      fi
    done
  fi
  while read -r nom pid; do prises+="n $nom $pid $(nature "$pid" "$nom" "${premier[$nom]:-}")"$'\n'; done < <(awk '
    $1 == "s" { r = $0; while (match(r, /pid=[0-9]+/)) { print $2, substr(r, RSTART + 4, RLENGTH - 4); r = substr(r, RSTART + RLENGTH) } }' <<<"$releve" | sort -u)
  prises+=$(ip -o addr show | awk '{ sub(/\/.*/, "", $4); print "a", $4 }')$'\n'
  grep -q '^a [0-9a-f]' <<<"$prises" || { echo "adresses du serveur illisibles"; ko=1; }
  prises+=$(cat "$R/etc/resolv.conf" "$R/run/systemd/resolve/resolv.conf" | awk '$1 == "nameserver" { print "r", $2 }')
  # Une table vide ne prouve rien : la connexion de ce contrôle devrait y être.
  { printf '%s\n' "$prises" "$releve"; "${suivi[@]}" | sed 's/^/t /'; } | awk -v collecte="$CONTENEURS_DE_COLLECTE" -v absent="$absent" '
    function norme(a,  m, g, d, i, n, r) {
      gsub(/[][]/, "", a); sub(/%.*/, "", a); a = tolower(a)
      if (a !~ /:/) return a
      if (a ~ /^::ffff:[0-9]+\./) return substr(a, 8)
      m = index(a, "::")
      if (m) {
        n = split(substr(a, 1, m - 1), g, ":"); i = split(substr(a, m + 2), d, ":")
        r = substr(a, 1, m - 1)
        for (n = 8 - n - i; 0 < n; n--) r = r ":0"
        a = r (i ? ":" substr(a, m + 2) : ""); sub(/^:/, "", a)
      }
      n = split(a, g, ":"); r = ""
      for (i = 1; i <= n; i++) r = r (1 < i ? ":" : "") substr("0000" g[i], length(g[i]) + 1)
      return r
    }
    function proche(a) {
      if (a ~ /:/) return a ~ /^(f[cd]|fe[89ab]|ff02:)/ || a ~ /^0000:0000:0000:0000:0000:0000:0000:000[01]$/
      return a ~ /^(10|127)\.|^192\.168\.|^169\.254\.|^172\.(1[6-9]|2[0-9]|3[01])\.|^224\.0\.0\.|^0\.0\.0\.0$|^255\.255\.255\.255$/
    }
    function web(proto, port) { return proto == "tcp" && (port == 80 || port == 443) }
    function reconnue(src, proto, dst, port, genre) {
      if (proche(dst) || (dst in siennes)) return 1
      if ((dst in dns) && (port == 53 || port == 853)) return 1
      if (index(collecte, " " src " ")) {
        if (web(proto, port)) return genre == "php" || genre == ""
        return (genre == "php" && proto == "tcp" && (port == 993 || port == 465 || port == 587)) ? 2 : 0
      }
      if (src == "axion-crm-caddy") return web(proto, port) && (genre == "caddy" || genre == "")
      if (src != "hote") return 0
      if (genre == "systeme") return web(proto, port)
      if (genre == "sauvegarde") return proto == "tcp" && (port == 443 || port == 23)
      return proto == "udp" && port == 123 && genre == ""
    }
    function juger(src, proto, dst, port, genre, pid,  v) {
      v = reconnue(src, proto, dst, port, genre)
      if (v == 1) { bonnes++; return }
      cle = src " " proto " vers " dst " port " port " programme " (pid == "" ? "inconnu" : pid " (" genre ")")
      if (!(cle in vues)) {
        if (v == 2) { expliquees++; print "reconnue : " cle " : cause : courriel chiffré (relève ou envoi), programme applicatif" }
        else if (++autres <= 2000) print "non reconnue : " cle " : cause : aucune"
      }
      vues[cle] = 1
    }
    function bout(a) { match(a, /:[^:]*$/); hote_ = norme(substr(a, 1, RSTART - 1)); port_ = substr(a, RSTART + 1) }
    $1 == "a" { siennes[norme($2)] = 1; next }
    $1 == "r" { dns[norme($2)] = 1; next }
    $1 == "c" { conteneur[norme($3)] = $2; next }
    $1 == "n" { genres[$2, $3] = $4; next }
    $1 == "s" && 7 < NF {
      bout($7)
      if ($4 == "LISTEN" || $4 == "UNCONN") { ecoute[$2, $3, port_] = 1; next }
      ligne[++nl] = $0; next
    }
    $1 == "t" {
      lignes_suivi++
      proto = ($2 ~ /^ipv[46]$/) ? $4 : $2
      src = dst = port = sport = ""
      for (i = 3; i <= NF; i++) {
        if (src == "" && $i ~ /^src=/) src = norme(substr($i, 5))
        else if (dst == "" && $i ~ /^dst=/) dst = norme(substr($i, 5))
        else if (sport == "" && $i ~ /^sport=/) sport = substr($i, 7)
        else if (port == "" && $i ~ /^dport=/) port = substr($i, 7)
      }
      if (src in siennes) qui = "hote"
      else if (src in conteneur) qui = conteneur[src]
      else if (proche(src)) qui = "source-inconnue"
      else next
      ns++; sq[ns] = qui; sp[ns] = proto; sd[ns] = dst; so[ns] = port; sl[ns] = sport
    }
    END {
      for (i = 1; i <= nl; i++) {
        $0 = ligne[i]
        bout($7); lp = port_
        if (($2, $3, lp) in ecoute) continue
        bout($8)
        # Le programme est connu par ss : la table de suivi ne redemande pas la même connexion.
        par_ss[$2, $3, lp, hote_, port_] = 1
        reste = $0; trouve = 0
        while (match(reste, /pid=[0-9]+/)) {
          pid = substr(reste, RSTART + 4, RLENGTH - 4); reste = substr(reste, RSTART + RLENGTH); trouve = 1
          juger($2, $3, hote_, port_, (($2, pid) in genres) ? genres[$2, pid] : "autre", pid)
        }
        if (!trouve) juger($2, $3, hote_, port_, "", "")
      }
      for (i = 1; i <= ns; i++)
        if (!((sq[i], sp[i], sl[i], sd[i], so[i]) in par_ss)) juger(sq[i], sp[i], sd[i], so[i], "", "")
      print "reconnues : " bonnes + 0 " ; non reconnues : " autres + 0 " ; lignes de suivi : " lignes_suivi + 0
      if (!lignes_suivi) print (absent ? "connexions passées non vues, ni envois UDP sans connexion : outil de lecture de la table de suivi absent" : "table de suivi des connexions vide ou illisible")
      if (autres) exit 1
      # Sans aucune connexion vue, rien n est prouvé.
      if (!lignes_suivi) exit ((absent && nl) ? 31 : 1)
      exit (expliquees ? 30 : 0)
    }'
  code=$?
  [ "$code" = 0 ] || [ "$code" = 30 ] || [ "$code" = 31 ] || ko=1
  [ "$ko" = 0 ] || return 1
  return "$code"
}

# ── (d) tâches programmées ───────────────────────────────────────────────────
# Vrai si $1 est à root et, hors lien, fermé en écriture aux autres.
a_root() {
  local droits uid
  read -r droits uid < <(stat -c '%a %u' "$R$1") || return 1
  [ "$uid" = 0 ] && { [ -L "$R$1" ] || [ $((8#$droits & 8#22)) = 0 ]; }
}

# Vrai si le paquet réseau du système est installé et intact : son générateur et ce que ses unités lancent.
netplan_intact() {
  local f libs=0
  for f in /usr/libexec/netplan/generate /usr/lib/systemd/system-generators/netplan /usr/sbin/netplan /usr/lib/systemd/systemd-networkd-wait-online; do
    du_paquet "$f" || return 1
  done
  for f in "$R"/usr/lib/*/libnetplan.so.1; do
    du_paquet "${f#"$R"}" || return 1
    libs=1
  done
  [ "$libs" = 1 ]
}

# Vrai si $1 est l'un des trois éléments que ce générateur écrit à chaque démarrage, avec le contenu qu'il produit.
unite_netplan() {
  local c="$1" base=/run/systemd/system
  case "$c" in
    "$base/netplan-ovs-cleanup.service")
      a_root "$c" && [ ! -L "$R$c" ] && netplan_intact && cmp -s - "$R$c" <<'FIN'
[Unit]
Description=OpenVSwitch configuration for cleanup
DefaultDependencies=no
Wants=ovsdb-server.service
After=ovsdb-server.service
ConditionFileIsExecutable=/usr/bin/ovs-vsctl
Before=network.target
Wants=network.target

[Service]
Type=oneshot
TimeoutStartSec=10s
StartLimitBurst=0
ExecStart=/usr/sbin/netplan apply --only-ovs-cleanup
FIN
      ;;
    "$base/systemd-networkd.service.wants/netplan-ovs-cleanup.service")
      [ -L "$R$c" ] && a_root "$c" && [ "$(cible_de "$c")" = "$base/netplan-ovs-cleanup.service" ] &&
        unite_netplan "$base/netplan-ovs-cleanup.service"
      ;;
    "$base/systemd-networkd-wait-online.service.d/10-netplan.conf")
      # Seuls les noms d'interfaces varient : chaque ligne est imposée.
      a_root "$c" && [ ! -L "$R$c" ] && netplan_intact && awk '
        BEGIN { i = "( -i [A-Za-z0-9_.-]+(:[a-z-]+)?)+$"; w = "^ExecStart=/lib/systemd/systemd-networkd-wait-online" }
        NR == 1 { ok = $0 == "[Unit]"; next }
        NR == 2 { ok = ok && $0 == "ConditionPathIsSymbolicLink=/run/systemd/generator/network-online.target.wants/systemd-networkd-wait-online.service"; next }
        NR == 3 { ok = ok && $0 == ""; next }
        NR == 4 { ok = ok && $0 == "[Service]"; next }
        NR == 5 { ok = ok && $0 == "ExecStart="; next }
        NR == 6 { ok = ok && $0 ~ (w i); next }
        NR == 7 { ok = ok && $0 ~ (w " --any -o routable" i); next }
        { ok = 0 }
        END { exit !(ok && 5 < NR) }' "$R$c"
      ;;
    *) return 1 ;;
  esac
}

# Une tâche trouvée ($1, chemin sans racine) : cause reconnue ou « aucune ».
juger_tache() {
  if du_paquet "$1" || mise_en_service "$1"; then echo "$1 : cause : fourni par un paquet du système"; return 0; fi
  if unite_du_depot "$1"; then echo "$1 : cause : identique à un fichier du dépôt déployé"; return 0; fi
  if unite_netplan "$1"; then echo "$1 : cause : unité de réseau recréée au démarrage"; return 0; fi
  echo "$1 : cause : aucune"
  return 1
}

taches() {
  local ko=0 expl=0 vus=0 liste foyer chemins f trouves=()
  [ -d "$R/etc" ] || return 1
  chemins=("$R/var/spool/cron" "$R/etc/crontab" "$R/etc/anacrontab" "$R"/etc/cron* "$R/etc/systemd"
    "$R/usr/local/lib/systemd" "$R/run/systemd/transient" "$R/run/systemd/system" "$R/var/spool/at" "$R/etc/rc.local"
    "$R/etc/init.d" "$R/etc/profile.d" "$R/etc/udev/rules.d" "$R/etc/apt/apt.conf.d")
  while IFS= read -r foyer; do chemins+=("$R$foyer/.config/systemd/user"); done < <(foyers)
  # Noms séparés par un octet nul : un retour à la ligne dans un nom ne peut pas en fabriquer un autre.
  mapfile -d '' -t trouves < <(FIN_DE_NOM=-print0 recents "${chemins[@]}")
  wait "$!" || ko=1
  for f in "${trouves[@]}"; do
    # Sessions et conteneurs créent des unités éphémères (.scope, .slice) : ce ne sont pas des tâches programmées.
    [[ "$f" =~ /run/systemd/transient/[^/]*\.(scope|slice)(\.d/[^/]*)?$ ]] && continue
    vus=$((vus + 1))
    # Au-delà de 200, on ne prouve plus rien dans le temps imparti.
    [ "$vus" -le 200 ] || { echo "plus de 200 éléments : cause : aucune"; ko=1; break; }
    if juger_tache "${f#"$R"}"; then expl=1; else ko=1; fi
  done
  # Unités récentes livrées hors des paquets du système, ou retouchées depuis.
  liste=$(recents "$R/usr/lib/systemd" | sed "s|^$R||" | alteres)
  while IFS= read -r f; do
    [ -n "$f" ] || continue
    echo "hors paquets ou retouché : $f : cause : aucune"
    ko=1
  done <<<"$liste"
  conclure "$ko" "$expl"
}

# ── (e) clés d'accès ─────────────────────────────────────────────────────────
cles() {
  local ko=0 liste foyer chemins=("$R/etc/ssh/sshd_config" "$R/etc/ssh/sshd_config.d" "$R/root/.ssh/authorized_keys" "$R/root/.ssh/authorized_keys2")
  [ -r "$R/etc/passwd" ] && [ -e "$R/etc/ssh/sshd_config" ] || return 1
  while IFS= read -r foyer; do chemins+=("$R$foyer/.ssh/authorized_keys" "$R$foyer/.ssh/authorized_keys2"); done < <(foyers)
  liste=$(recents "${chemins[@]}") || ko=1
  # Une clé rangée derrière un lien : la date qui compte est celle du fichier visé.
  liste+=$(for foyer in "${chemins[@]}"; do [ -L "$foyer" ] && echo "lien : $foyer"; done)
  # Des clés acceptées ailleurs que dans les fichiers regardés ici.
  liste+=$(grep -rhiE '^[[:space:]]*(AuthorizedKeysCommand|AuthorizedKeysFile|TrustedUserCAKeys)[[:space:]]' "$R/etc/ssh/sshd_config" "$R/etc/ssh/sshd_config.d" |
    grep -viE 'AuthorizedKeysCommand[[:space:]]+none|AuthorizedKeysFile[[:space:]]+\.ssh/authorized_keys([[:space:]]+\.ssh/authorized_keys2)?[[:space:]]*$')
  [ -n "$liste" ] && { echo "$liste"; ko=1; }
  return "$ko"
}

# ── (f) comptes ──────────────────────────────────────────────────────────────
# Masque ce qui ressemble à un mot de passe ou à son empreinte (copie d'un fichier de comptes, mot de passe dans une commande).
masquer() {
  sed -E -e 's/\$[0-9A-Za-z-]{1,12}\$[^[:space:]:,"]+/[masqué]/g' -e 's/^([^:[:space:]]+):[^:[:space:]]*:/\1:[masqué]:/' \
    -e 's/((password|passwd|passphrase|pass|secret|token|mdp)\\?=)[^[:space:],/][^[:space:],]*/\1[masqué]/Ig' \
    -e 's/(--?pass[a-z]*[[:space:]]+)[^[:space:],]+/\1[masqué]/Ig' -e 's/^/    | /'
}

# Lignes actives d'un fichier des droits : « #include » et « #1000 » ne sont pas des commentaires.
lignes_actives() {
  awk '/^[[:space:]]*$/ { next }
    /^[[:space:]]*#/ && !/^[[:space:]]*#(include|includedir)[[:space:]]/ && !/^[[:space:]]*#-?[0-9]/ { next }
    { print }' "$1"
}

# Vrai si le fichier de configuration $1 est livré par le paquet « sudo » et par lui seul, si ce paquet est installé et son fichier
# jamais détourné, et si le contenu est à l'octet près celui noté pour CE paquet (la somme d'un autre paquet ne compte pas).
du_paquet_sudo() {
  [ "$(listes_de "$1")" = "$R/var/lib/dpkg/info/sudo.list" ] || return 1
  if [ -e "$R/var/lib/dpkg/diversions" ]; then
    awk -v c="$1" '$0 == c { vu = 1 } END { exit vu }' "$R/var/lib/dpkg/diversions" || return 1
  fi
  H="$(md5sum <"$R$1" | cut -c1-32)" C="$1" awk '
    $1 == "Package:" { sudo = ($2 == "sudo"); n += sudo }
    sudo && /^Status: (install|hold) ok installed$/ { pose = 1 }
    sudo && /^ / && NF == 2 && $1 == ENVIRON["C"] && $2 == ENVIRON["H"] { vu = 1 }
    END { exit !(n == 1 && pose && vu) }' "$R/var/lib/dpkg/status"
}

# État des fichiers des droits (nom, numéro, taille, dates, droits, propriétaire) : tout changement, même défait, s'y voit.
etat_des_droits() {
  find "$R/etc/sudoers" "$R/etc/sudoers.d" "$R/etc/sudo.conf" -printf '%p %i %n %s %T@ %C@ %m %U %G\n' 2>/dev/null
}

# Vrai si rien ne fait lire les droits ailleurs que dans les fichiers jugés : réglages du paquet intacts et sans ligne active,
# aucun autre fichier prioritaire, aucun annuaire.
droits_lus_ici() {
  local reglages="$R/etc/sudo.conf"
  if [ -e "$reglages" ] || [ -L "$reglages" ]; then
    [ -f "$reglages" ] && [ ! -L "$reglages" ] && a_root /etc/sudo.conf && du_paquet_sudo /etc/sudo.conf &&
      [ -z "$(lignes_actives "$reglages")" ] || return 1
  fi
  [ ! -e "$R/etc/sudoers-rs" ] && [ ! -L "$R/etc/sudoers-rs" ] || return 1
  [ ! -e "$R/etc/nsswitch.conf" ] ||
    awk 'tolower($0) ~ /^[[:space:]]*sudoers[[:space:]]*:/ && !/^sudoers:[[:space:]]*files[[:space:]]*$/ { mal = 1 } END { exit mal }' "$R/etc/nsswitch.conf"
}

# Vrai si les droits d'administration, pris EN ENTIER et quelle que soit leur date, sont ceux d'un serveur neuf : le fichier
# principal tel que son paquet le livre (somme du gestionnaire de paquets) avec ses seules lignes d'origine ; à côté, des
# fichiers de paquet intacts sans aucune ligne active, et au plus UN fichier sans paquet, d'une seule ligne. Sinon, faux.
droits_d_origine() {
  local dossier="$R/etc/sudoers.d" f c lignes entrees seuls=0 debian ubuntu
  debian=$'Defaults env_reset\nDefaults mail_badpass\nDefaults secure_path="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"\nDefaults use_pty\nroot ALL=(ALL:ALL) ALL\n%sudo ALL=(ALL:ALL) ALL\n@includedir /etc/sudoers.d'
  ubuntu="${debian/\/bin\"/\/bin:\/snap\/bin\"}"
  ubuntu="${ubuntu/$'\n%sudo'/$'\n%admin ALL=(ALL) ALL\n%sudo'}"
  [ ! -L "$dossier" ] && [ -d "$dossier" ] && a_root /etc && a_root /etc/sudoers.d && droits_lus_ici || return 1
  # La liste est lue ligne à ligne : un nom avec un retour à la ligne désignerait d'autres fichiers que lui.
  [ -z "$(find "$dossier" -mindepth 1 -maxdepth 1 -name $'*\n*')" ] || return 1
  entrees=$(find "$dossier" -mindepth 1 -maxdepth 1) || return 1
  while IFS= read -r f; do
    [ -n "$f" ] || continue
    c="${f#"$R"}"
    # Un second nom (lien dur) permettrait de le changer d'ailleurs.
    [ -f "$f" ] && [ ! -L "$f" ] && a_root "$c" && [ "$(stat -c %h "$f")" = 1 ] || return 1
    # Un retour chariot ou un autre caractère caché ferait lire une ligne autrement qu'ici.
    [ "$(tr -d '\t\n -~' <"$f" | wc -c)" = 0 ] || return 1
    lignes=$(lignes_actives "$f" | tr -s '\t ' ' ' | sed -e 's/^ //' -e 's/ $//')
    if [ "$c" = /etc/sudoers ]; then
      du_paquet_sudo "$c" || return 1
      [ "$lignes" = "$ubuntu" ] || [ "$lignes" = "$debian" ] || return 1
    elif [ -n "$(listes_de "$c")" ]; then
      du_paquet "$c" && [ -z "$lignes" ] || return 1
    else
      [ "$lignes" = 'root ALL=(ALL) NOPASSWD:ALL' ] || return 1
      seuls=$((seuls + 1))
    fi
  done <<<"$R/etc/sudoers"$'\n'"$entrees"
  [ "$seuls" -le 1 ]
}

# Pour le lecteur du compte rendu seulement : ne change aucun verdict. Le champ du mot de passe n'est jamais écrit.
detail_comptes() {
  local f c etat nom uid foyer shell dossier ne coupe
  echo "--- droits d'administration (lignes actives)"
  while IFS= read -r -d '' f; do
    c="${f#"$R"}"
    c="${c//$'\n'/?}"
    # Un lien n'est pas suivi : il pourrait viser un fichier de mots de passe.
    if [ -L "$f" ]; then echo "$c : lien vers $(readlink "$f"), non suivi"; continue; fi
    if [ -z "$(listes_de "$c")" ]; then etat="aucun paquet ne le fournit"
    elif du_paquet "$c"; then etat="identique à celui du paquet"
    else etat="différent de celui du paquet"; fi
    echo "$c : modifié le $(date -u -d "@$(stat -c %Y "$f")" '+%F %T') UTC ; $etat"
    # Un fichier qu'aucun paquet ne fournit est montré en entier (la rubrique reste bornée en taille).
    coupe=(head -n 200)
    [ -n "$(listes_de "$c")" ] || coupe=(cat)
    lignes_actives "$f" | masquer | "${coupe[@]}"
  done < <(find "$R/etc/sudoers" "$R/etc/sudoers.d" -maxdepth 1 \( -type f -o -type l \) -print0 | head -z -n 50)
  echo "--- comptes avec interpréteur"
  while IFS=: read -r nom _ uid _ _ foyer shell; do
    case "$shell" in /usr/sbin/nologin | /sbin/nologin | /bin/false | /usr/bin/false | /bin/sync | /sbin/halt | /sbin/shutdown) continue ;; esac
    dossier="absent"
    if [ -n "$foyer" ] && [ -d "$R$foyer" ]; then
      ne=$(stat -c %W "$R$foyer")
      dossier="modifié le $(date -u -d "@$(stat -c %Y "$R$foyer")" '+%F %T') UTC"
      [[ "$ne" =~ ^[1-9][0-9]*$ ]] && dossier="créé le $(date -u -d "@$ne" '+%F %T') UTC, $dossier"
    fi
    echo "compte $nom, identifiant $uid, interpréteur ${shell:-/bin/sh}, dossier $foyer $dossier"
  done < <(head -n 500 "$R/etc/passwd")
  echo "--- causes"
}

comptes() {
  local ko=0 expl=0 nom uid foyer shell naissance liste limite f etat origine=non
  [ -r "$R/etc/passwd" ] && [ -e "$R/etc/sudoers" ] || return 1
  etat=$(etat_des_droits)
  detail_comptes
  limite=$(($(date +%s) - N * 86400))
  while IFS=: read -r nom _ uid _ _ foyer shell; do
    [[ "$uid" =~ ^0+$ ]] && [ "$nom" != root ] && { echo "autre compte d'identifiant 0 : $nom : cause : aucune"; ko=1; }
    [ "$nom" = root ] && continue
    case "$shell" in /usr/sbin/nologin | /sbin/nologin | /bin/false | /usr/bin/false | /bin/sync | /sbin/halt | /sbin/shutdown) continue ;; esac
    # La date de création d'un compte n'est pas notée : celle de son dossier personnel en tient lieu.
    naissance=0
    [ -n "$foyer" ] && [ -d "$R$foyer" ] && naissance=$(stat -c %W "$R$foyer")
    if [[ "$naissance" =~ ^[1-9][0-9]*$ ]]; then
      [ "$naissance" -gt "$limite" ] && { echo "compte récent : $nom ($foyer) : cause : aucune"; ko=1; }
    fi
  done <"$R/etc/passwd"
  # Un ancien compte à qui l'on rend un interpréteur ou un mot de passe se voit à la date de ces fichiers.
  liste=$(recents "$R/etc/passwd" "$R/etc/shadow" "$R/etc/group" "$R/etc/sudoers" "$R/etc/sudoers.d") || ko=1
  # Même état avant le détail et après le verdict : ce qui est montré est bien ce qui a été jugé.
  droits_d_origine && [ -n "$etat" ] && [ "$etat" = "$(etat_des_droits)" ] && origine=oui
  while IFS= read -r f; do
    [ -n "$f" ] || continue
    # Les droits (sudoers) ne sont jamais expliqués par une simple coïncidence de minute : seul leur contenu compte.
    case "$f" in
      "$R/etc/sudoers" | "$R/etc/sudoers.d/"*)
        if [ "$origine" = oui ]; then
          echo "${f#"$R"} : cause : droits d’administration d’origine (contenu d’une installation neuve)"
          expl=1
          continue
        fi
        ;;
      "$R/etc/passwd" | "$R/etc/shadow" | "$R/etc/group")
        if pendant_installation "$f" && comptes_plausibles; then
          echo "${f#"$R"} : cause : modifié à la minute d'une installation de paquet qui gère des comptes"
          expl=1
          continue
        fi
        ;;
    esac
    echo "${f#"$R"} : cause : aucune"
    ko=1
  done <<<"$liste"
  conclure "$ko" "$expl"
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
      # SC2015 voulu : signalé si ce n'est pas du TCP, ou si le port n'est pas attendu.
      # shellcheck disable=SC2015
      [ "$proto" = t ] && [[ "$PORTS_ATTENDUS" == *" $port "* ]] || { echo "écoute $proto : $local_"; ko=1; }
    done <<<"$sortie"
  done
  # Ports publiés par Docker (visibles même sans programme en écoute sur l'hôte).
  sortie=$(docker ps --format '{{.Ports}}') || return 1
  while IFS= read -r e; do
    case "$e" in */udp) echo "publié en UDP par un conteneur : $e"; ko=1; continue ;; esac
    e="${e%%->*}"
    publique "${e%:*}" || continue
    port="${e##*:}"
    [[ "$PORTS_ATTENDUS" == *" $port "* ]] || { echo "publié par un conteneur : $e"; ko=1; }
  done < <(tr ',' '\n' <<<"$sortie" | tr -d ' ' | grep -e '->')
  return "$ko"
}

# ── (h) conteneurs ───────────────────────────────────────────────────────────
conteneurs() {
  local ko=0 noms nom detail prive reseau processus droits montages m attendus=" ${CONTENEURS_ATTENDUS//$'\n'/ } "
  noms=$(docker ps --format '{{.Names}}') || return 1
  [ -n "$noms" ] || return 1
  for nom in $noms; do
    [[ "$attendus" == *" $nom "* ]] || { echo "conteneur non prévu : $nom"; ko=1; }
    detail=$(docker inspect --format '{{.Name}}|{{.HostConfig.Privileged}}|{{.HostConfig.NetworkMode}}|{{.HostConfig.PidMode}}|{{json .HostConfig.CapAdd}}|{{range .Mounts}}{{json .Source}} {{end}}' "$nom") || { ko=1; continue; }
    IFS='|' read -r _ prive reseau processus droits montages <<<"$detail"
    [ "$prive" = false ] || { echo "conteneur privilégié : $nom"; ko=1; }
    if [ "$reseau" = host ] || [ "$processus" = host ] || [[ ! "$droits" =~ ^(null|\[\])$ ]]; then
      echo "conteneur mal isolé : $nom (réseau $reseau, processus $processus, droits ajoutés $droits)"
      ko=1
    fi
    # Chemins entre guillemets (JSON) : un nom de dossier piégé ne peut pas en cacher un autre.
    for m in docker.sock containerd.sock '"/"' '"/run"' '"/var/run"' '"/etc' '"/root' '"/proc' '"/sys' '"/dev' '"/home"' '"/var/lib/docker"'; do
      [[ "$montages" == *"$m"* ]] && { echo "montage sensible : $nom $montages"; ko=1; }
    done
  done
  return "$ko"
}

# ── (i) exécutables récents ──────────────────────────────────────────────────
# Vrai si $1 est une vue compilée par l'application, dans l'un de ses conteneurs (`application`, par numéro), image non modifiée.
vue_compilee() {
  local pid fin page
  [[ "$1" =~ ^/proc/([0-9]+)/root/var/www/html/storage/framework/views/[0-9a-f]{32}\.php$ ]] || return 1
  pid="${BASH_REMATCH[1]}"
  [ -n "${application[$pid]:-}" ] || return 1
  [ -n "${intacte[$pid]:-}" ] || { if conteneur_intact "${application[$pid]}"; then intacte[$pid]=oui; else intacte[$pid]=non; fi; }
  [ "${intacte[$pid]}" = oui ] || return 1
  # L'application finit chaque vue par le nom de sa page d'origine : une page de l'image, et une seule vue par page. Le
  # contenu, lui, n'est pas vérifiable : cette cause ne vaut jamais « bon ».
  # (« \x3e » : le chevron fermant, écrit ainsi pour que l'essai ne le prenne pas pour une écriture de fichier.)
  fin=$(tail -c 600 "$R$1" | tr '\0\n' '??')
  [[ "$fin" =~ '<?php /**PATH '(/var/www/html/[A-Za-z0-9_./-]+\.blade\.php)' ENDPATH**/ ?'$'\x3e'$ ]] || return 1
  page="${BASH_REMATCH[1]}"
  case "$(realpath -ms -- "$page")" in /var/www/html/resources/views/* | /var/www/html/vendor/*) ;; *) return 1 ;; esac
  [ -f "$R/proc/$pid/root$(realpath -ms -- "$page")" ] && [ -z "${pages["$pid $page"]:-}" ] || return 1
  pages["$pid $page"]=vue
}

# Un exécutable trouvé ($1) : note sa cause dans les compteurs de la rubrique (ko, expl, vus).
juger_executable() {
  local f="${1#"$R"}" place=""
  # Place du fichier dans le dépôt : la sienne, ou, dans un dossier temporaire, un fichier d'infra/ sous le même nom.
  case "$f" in
    /opt/axion-crm-pro/*) place="${f#/opt/axion-crm-pro/}" ;;
    /proc/*/root/var/www/html/*) place="backend/${f#/proc/*/root/var/www/html/}" ;;
    /tmp/* | /var/tmp/* | /dev/shm/*) place=$(awk -v n="${f##*/}" '$2 ~ /^infra\// { p = $2; sub(/.*\//, "", p); if (p == n) { print $2; exit } }' <<<"$EMPREINTES") ;;
  esac
  # Le point d'entrée de l'application est recréé à chaque mise en ligne : intact, il n'a rien à expliquer.
  if [ "$place" = backend/public/index.php ] && du_depot "$1" "$place"; then return; fi
  vus=$((vus + 1))
  if [ "$vus" -gt 200 ]; then
    [ "$vus" -gt 201 ] || echo "plus de 200 éléments : cause : aucune"
    ko=1
  elif [ -u "$1" ] || [ -g "$1" ]; then
    echo "$f : s'exécute avec les droits de son propriétaire : cause : aucune"
    ko=1
  elif [ -n "$place" ] && du_depot "$1" "$place"; then
    echo "$f : cause : identique à un fichier du dépôt déployé"
    expl=1
  elif du_paquet "$f"; then
    echo "$f : cause : fourni par un paquet du système"
    expl=1
  elif vue_compilee "$f"; then
    echo "$f : cause : vue compilée de l'application"
    expl=1
  else
    echo "$f : cause : aucune"
    ko=1
  fi
}

executables() {
  local ko=0 expl=0 vus=0 pids pid nom f c temporaires=("$R/tmp" "$R/var/tmp" "$R/dev/shm" "$R/run/user") publics presents trouves=()
  publics=("$R/opt/axion-crm-pro/backend/public" "$R/opt/axion-crm-pro/backend/storage/app/public")
  local -A application=() intacte=() pages=()
  # Les conteneurs de l'application, ceux qui fabriquent les vues (les mêmes que pour la collecte).
  for nom in $(docker ps --format '{{.Names}}'); do
    [[ "$CONTENEURS_DE_COLLECTE" == *" $nom "* ]] || continue
    pid=$(docker inspect --format '{{.State.Pid}}' "$nom") && [[ "$pid" =~ ^[1-9][0-9]*$ ]] && application[$pid]="$nom"
  done
  if pids=$(pids_conteneurs); then
    for pid in $pids; do
      temporaires+=("$R/proc/$pid/root/tmp" "$R/proc/$pid/root/var/tmp" "$R/proc/$pid/root/dev/shm" "$R/proc/$pid/root/var/www/html/storage")
      publics+=("$R/proc/$pid/root/var/www/html/public" "$R/proc/$pid/root/var/www/html/storage/app/public" "$R/proc/$pid/root/srv/app/dist")
    done
  else
    ko=1
  fi
  presents=()
  for c in "${temporaires[@]}"; do [ -d "$c" ] && presents+=("$c"); done
  if [ "${#presents[@]}" -gt 0 ]; then
    mapfile -d '' -t trouves < <(find "${presents[@]}" -ignore_readdir_race -type f \
      \( -perm /111 -o -name '*.sh' -o -name '*.py' -o -name '*.pl' -o -name '*.so' \) \( -mtime -"$N" -o -ctime -"$N" \) -print0)
    wait "$!" || ko=1
    for f in "${trouves[@]}"; do juger_executable "$f"; done
  fi
  presents=()
  for c in "${publics[@]}"; do [ -d "$c" ] && presents+=("$c"); done
  if [ "${#presents[@]}" -gt 0 ]; then
    mapfile -d '' -t trouves < <(find "${presents[@]}" -ignore_readdir_race -type f \
      \( -perm /111 -o -iname '*.php*' -o -iname '*.phtml' -o -iname '*.phar' -o -iname '*.sh' -o -iname '*.cgi' \) \
      \( -mtime -"$N" -o -ctime -"$N" \) -print0)
    wait "$!" || ko=1
    for f in "${trouves[@]}"; do juger_executable "$f"; done
  fi
  conclure "$ko" "$expl"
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

# ── (l) bibliothèque chargée de force dans chaque programme ──────────────────
chargement_force() {
  local ko=0 pids pid racines=("$R")
  if pids=$(pids_conteneurs); then for pid in $pids; do racines+=("$R/proc/$pid/root"); done; else ko=1; fi
  for pid in "${racines[@]}"; do
    [ -d "$pid/etc" ] || { echo "illisible : $pid/etc"; ko=1; }
    [ -s "$pid/etc/ld.so.preload" ] && { echo "$pid/etc/ld.so.preload :"; head -n 20 "$pid/etc/ld.so.preload"; ko=1; }
  done
  return "$ko"
}

# ── (m) modules du noyau ─────────────────────────────────────────────────────
modules_du_noyau() {
  local ko=0 version tous liste marque
  version=$(cat "$R/proc/sys/kernel/osrelease") && [ -r "$R/proc/modules" ] || return 1
  tous=$(find "$R/lib/modules/$version/" -type f -name '*.ko*' -print | sed "s|^$R||")
  [ -n "$tous" ] || return 1
  liste=$(hors_paquets <<<"$tous")
  [ -n "$liste" ] && { printf 'module hors paquets : %s\n' "$liste"; ko=1; }
  liste=$(recents "$R/lib/modules/$version/" | grep -E '\.ko[^/]*$' | sed "s|^$R||" | alteres)
  [ -n "$liste" ] && { printf 'module retouché : %s\n' "$liste"; ko=1; }
  liste=$(awk '{ n = $1 } source == 1 { sub(/.*\//, "", n); sub(/\.ko.*/, "", n); gsub(/-/, "_", n); connu[n] = 1; next } !(n in connu) { print n }' \
    source=1 <(printf '%s\n' "$tous") source=2 "$R/proc/modules") || ko=1
  [ -n "$liste" ] && { printf 'module chargé sans fichier connu : %s\n' "$liste"; ko=1; }
  # Marques du noyau : module forcé (2), étranger au noyau (4096), non signé (8192).
  marque=$(cat "$R/proc/sys/kernel/tainted")
  # SC2015 voulu : signalé si la marque est illisible, ou si elle porte un des bits.
  # shellcheck disable=SC2015
  [[ "$marque" =~ ^[0-9]+$ ]] && [ $((marque & 12290)) = 0 ] || { echo "marque du noyau : $marque"; ko=1; }
  return "$ko"
}

# ── Espace disque (pour le lecteur du compte rendu ; aucun verdict, aucune ligne publique) ───
# Rien n'est lancé dans un conteneur : la base est mesurée par la taille de ses fichiers, sa mémoire partagée par /proc.
espace() {
  local base=axion-crm-postgres pid partagee donnees nom journal f
  echo "--- disques du serveur"
  df -hPT -x tmpfs -x devtmpfs -x overlay -x squashfs
  echo "--- nombre de fichiers possibles"
  df -iP -x tmpfs -x devtmpfs -x overlay -x squashfs
  echo "--- mémoire partagée de la base (/dev/shm)"
  partagee=$(docker inspect --format '{{.HostConfig.ShmSize}}' "$base")
  echo "shm_size vu : ${partagee:-illisible} octets"
  pid=$(docker inspect --format '{{.State.Pid}}' "$base")
  if [[ "$pid" =~ ^[1-9][0-9]*$ ]]; then df -hP "$R/proc/$pid/root/dev/shm"; else echo "illisible"; fi
  echo "--- base de données (taille des fichiers, en Mo : chaque base, puis journal des écritures et fichiers de passage)"
  donnees=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Source}}{{end}}{{end}}' "$base")
  if [ -n "$donnees" ] && [ -d "$R$donnees" ]; then
    timeout 60 du -xm --max-depth=2 "$R$donnees" | sed "s|$R$donnees|données|" | sort -rn | head -n 20
  else
    echo "illisible"
  fi
  echo "--- journaux des conteneurs (en Mo)"
  for nom in $(docker ps -a --format '{{.Names}}'); do
    journal=$(docker inspect --format '{{.LogPath}}' "$nom")
    [ -n "$journal" ] || { echo "? $nom"; continue; }
    # Les journaux tournés (.1, .2…) comptent aussi.
    for f in "$R$journal"*; do [ -f "$f" ] && stat -c %s "$f"; done | awk -v n="$nom" '{ t += $1 } END { printf "%.1f %s\n", t / 1048576, n }'
  done | sort -rn | head -n 60
  echo "--- Docker (images, conteneurs, volumes, cache de construction)"
  timeout 60 docker system df
}

# ── (k) compte rendu protégé ─────────────────────────────────────────────────
protege() {
  [ "$RAPPORT" != /dev/null ] && [ -s "$RAPPORT" ] || return 1
  [ "$(stat -c '%a %u' "$DOSSIER")" = "700 0" ] && [ "$(stat -c '%a %u' "$RAPPORT")" = "600 0" ]
}

# ── Déroulé ──────────────────────────────────────────────────────────────────
# Chaque rubrique joue à part, bornée en durée : une erreur dans l'une n'arrête pas les autres. Sans droits
# d'administration, rien n'est tenu pour contrôlé. Le canal public (4) est fermé aux commandes.
rubrique() {
  local verdict='inexpliqué' code
  [ "$1" != mises-a-jour ] || verdict='à faire'
  echo
  echo "=== $1"
  # Caractères de commande du terminal retirés : le compte rendu se lit sans risque. 2 Mo au plus par rubrique.
  timeout -k 5 "$BORNE" bash -uc "$2" 2>&1 4>&- | sed -e 's/\xc2[\x80-\x9f]/?/g' -e 's/[\x01-\x08\x0b-\x1f\x7f]/?/g' | head -c 2000000
  code="${PIPESTATUS[0]}"
  if [ "$EST_ROOT" = oui ]; then
    [ "$code" != 0 ] || verdict=bon
    [ "$code" != 30 ] || [ "$1" = mises-a-jour ] || verdict='expliqué'
    [ "$code" != 31 ] || [ "$1" != connexions-sortantes ] || verdict=partiel
  fi
  # 30 = tout expliqué ; 31 = connexions vues toutes reconnues, passées non vues ; 1 = rien d'autre à dire que ce qui précède (ou contrôle impossible) ; 124 = durée dépassée ; 141 = détail tronqué.
  echo "verdict : $verdict (code $code)"
  printf '%s : %s\n' "$1" "$verdict" >&4
}

# Partie d'information : mêmes bornes qu'une rubrique, mais ni verdict ni ligne publique (le journal public n'en dit rien).
information() {
  echo
  echo "=== $1"
  timeout -k 5 "$BORNE" bash -uc "$2" 2>&1 4>&- | sed -e 's/\xc2[\x80-\x9f]/?/g' -e 's/[\x01-\x08\x0b-\x1f\x7f]/?/g' | head -c 100000
}

# Seul retrait du script : un de ses propres fichiers.
retirer() { rm -f -- "$1"; }

# Copie chiffrée du compte rendu (AES-256-GCM) pour le certificat attendu, et pour aucun autre. Au moindre doute : aucun fichier.
coffre() {
  local certificat empreinte anciens f trop
  [ "${COFFRE:-}" = chiffrer ] && [ -n "$JETON" ] || return 0
  echo
  echo "=== coffre"
  if [ "$EST_ROOT" != oui ] || ! protege; then echo "coffre : compte rendu non protégé"; return 0; fi
  retirer "$CHIFFRE"
  # Le premier certificat reçu, réécrit : c'est lui qui est vérifié, et lui seul qui sert.
  certificat=$(openssl x509 <<<"${CERTIFICAT:-}") || { echo "coffre : certificat illisible ou outil absent"; return 0; }
  empreinte=$(openssl x509 -noout -fingerprint -sha256 <<<"$certificat")
  [ "${empreinte#*=}" = "$EMPREINTE_CERTIFICAT" ] || { echo "coffre : certificat refusé"; return 0; }
  # Complété par des lignes vides, ou coupé, à la taille fixe.
  { cat "$RAPPORT"; head -c "$TAILLE_CLAIRE" /dev/zero | tr '\0' '\n'; } 2>/dev/null | head -c "$TAILLE_CLAIRE" |
    timeout -k 5 60 openssl cms -encrypt -binary -aes-256-gcm -outform DER -recip <(printf '%s\n' "$certificat") -out "$CHIFFRE" ||
    { retirer "$CHIFFRE"; echo "coffre : chiffrement en échec"; return 0; }
  anciens=("$DOSSIER"/coffre-[0-9]*.cms)
  trop=$((${#anciens[@]} - 20))
  [ "$trop" -gt 0 ] || return 0
  for f in "${anciens[@]:0:trop}"; do
    [ "$f" = "$CHIFFRE" ] || retirer "$f"
  done
}

# Ne garde que les 20 derniers comptes rendus (les siens, reconnus à leur nom).
garder_vingt() {
  [ "$RAPPORT" != /dev/null ] || return 0
  local f tous=("$DOSSIER"/[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]Z.txt)
  local trop=$((${#tous[@]} - 20))
  [ "$trop" -gt 0 ] || return 0
  for f in "${tous[@]:0:trop}"; do
    retirer "$f"
  done
}

export R N EMPREINTES EST_ROOT DOSSIER RAPPORT CONTENEURS_ATTENDUS CONTENEURS_DE_COLLECTE PORTS_ATTENDUS
export -f conclure listes_de cible_de du_paquet du_depot unite_du_depot comptes_plausibles lance_par conteneur_intact demarrage remplace_par_paquet pendant_installation \
  journal_des_paquets masquer lignes_actives du_paquet_sudo etat_des_droits droits_lus_ici droits_d_origine efface_du_systeme redemarrage_attendu a_root netplan_intact unite_netplan detail_comptes vue_compilee \
  mise_en_service juger_tache juger_executable recents foyers pids_conteneurs hors_paquets alteres programmes_temporaires programmes_effaces nature connexions \
  taches cles comptes publique ports conteneurs executables mises_a_jour chargement_force modules_du_noyau protege espace

principal() {
  # En tête : le compte rendu joint est coupé à une taille fixe.
  information espace espace
  rubrique programmes-temporaires programmes_temporaires
  rubrique programmes-effaces programmes_effaces
  rubrique connexions-sortantes connexions
  rubrique taches-programmees taches
  rubrique cles-d-acces cles
  rubrique comptes comptes
  rubrique ports-ouverts ports
  rubrique conteneurs conteneurs
  rubrique executables-recents executables
  rubrique mises-a-jour mises_a_jour
  rubrique chargement-force chargement_force
  rubrique modules-du-noyau modules_du_noyau
  rubrique compte-rendu-protege protege
  garder_vingt
  # La sortie publique est fermée au chiffrement.
  coffre 4>&-
}

# L'entrée standard porte ce script : aucune commande ne doit la lire.
principal </dev/null
exit 0
