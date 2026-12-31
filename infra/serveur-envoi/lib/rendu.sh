#!/usr/bin/env bash
# Bibliotheque PARTAGEE : l'installateur ET les tests sourcent ce fichier (une seule
# logique de rendu, jamais dupliquee). A sourcer ; ne rien executer a la source.
# IP_ENVOI : une IPv4, ou 2 a 8 IPv4 separees par des virgules (ip-1, ip-2... dans l'ordre).
# NOMS_ENVOI : nom que chaque IP annonce, meme nombre et meme ordre que IP_ENVOI ; c'est le nom du DNS inverse de cette IP.
# Variables attendues : IP_ENVOI NOMS_ENVOI IP_GESTION IP_CRM_PROD IP_RESOLVEUR IP_TUNNEL
#                       IP_TUNNEL_ADMIN PORT_WG CLE_PUBLIQUE_ADMIN
# CLE_PRIVEE_FICHIER (defaut /etc/wireguard/cle-privee) : cle du serveur, lue PAR FICHIER.

# --- Forme des valeurs : une IPv4 UNIQUE par valeur (jamais /masque, plage, liste, adresse generique).
_octet='(25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])'
ip4_valide() { # ip4_valide <valeur>
  [[ "$1" =~ ^${_octet}\.${_octet}\.${_octet}\.${_octet}$ ]] || return 1
  case "$1" in 0.*|127.*|255.*) return 1 ;; esac   # generique, loopback, reservee/diffusion
  return 0
}
IPS_ENVOI_MAX=8   # comme sources.json (passerelle/src/Sources.php, kumomta/sources.lua)
# IP d'envoi, une par ligne ; code 1 si la liste n'est pas EXACTEMENT « ip » ou « ip,ip,... » (ni espace, ni vide, ni doublon).
ips_envoi() {
  local -a l; local ip vues=,
  [[ "${IP_ENVOI:-}" =~ ^[0-9.]+(,[0-9.]+)*$ ]] || return 1
  IFS=, read -r -a l <<<"$IP_ENVOI"
  (( ${#l[@]} <= IPS_ENVOI_MAX )) || return 1
  for ip in "${l[@]}"; do
    ip4_valide "$ip" && [[ "$vues" != *",$ip,"* ]] || return 1
    vues+="$ip,"
  done
  printf '%s\n' "${l[@]}"
}
# Forme nftables : « ip » seule, ou l'ensemble « { ip, ip } ».
ips_envoi_nft() { if [[ "$IP_ENVOI" == *,* ]]; then printf '{ %s }' "${IP_ENVOI//,/, }"; else printf '%s' "$IP_ENVOI"; fi; }
# Nom complet, minuscules, sans point final, derniere partie commencant par une lettre (cas communs : tests/cas-noms.txt).
nom_annonce_valide() { # nom_annonce_valide <nom>
  local LC_ALL=C p='[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?'   # LC_ALL=C : [a-z] sans majuscule ni accent
  (( ${#1} <= 253 )) && [[ "$1" =~ ^($p\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$ ]]
}
# Noms annonces, un par ligne ; code 1 s'il n'y en a pas EXACTEMENT un par IP d'envoi, tous differents.
noms_envoi() {
  local -a l i; local nom vus=,
  [[ "${NOMS_ENVOI:-}" =~ ^[^,]+(,[^,]+)*$ ]] || return 1
  IFS=, read -r -a l <<<"$NOMS_ENVOI"; IFS=, read -r -a i <<<"${IP_ENVOI:-}"
  (( ${#l[@]} == ${#i[@]} )) || return 1
  for nom in "${l[@]}"; do
    nom_annonce_valide "$nom" && [[ "$vus" != *",$nom,"* ]] || return 1
    vus+="$nom,"
  done
  printf '%s\n' "${l[@]}"
}
# Contenu de sources.json : une source par IP, avec le nom que cette IP annonce.
sources_json() { paste -d ' ' <(ips_envoi) <(noms_envoi) | awk '{ printf "%s\"ip-%d\":{\"ip\":\"%s\",\"ehlo\":\"%s\"}", (NR > 1 ? "," : "{"), NR, $1, $2 } END { print "}" }'; }
# Ecarts entre les IP d'envoi et un sources.json existant (jamais modifie) : une ligne par IP en trop ou en moins.
sources_ecarts() { # sources_ecarts <fichier>
  local ip nom dedans
  dedans="$(grep -Eo '"([0-9]{1,3}\.){3}[0-9]{1,3}"' "$1" | tr -d '"' || true)" # aucune IPv4 : tout est signale absent, rien ne s'arrete
  while read -r ip; do
    grep -qxF -- "$ip" <<<"$dedans" || echo "AVERTISSEMENT : $ip (IP_ENVOI) absente de $1 (non modifie) : corriger puis redemarrer kumomta-envoi" >&2
  done < <(ips_envoi)
  while read -r ip; do
    [[ -z "$ip" ]] || grep -qxF -- "$ip" < <(ips_envoi) || echo "AVERTISSEMENT : $ip (dans $1) hors de IP_ENVOI : le pare-feu bloque ses envois" >&2
  done <<<"$dedans"
  while read -r ip nom; do   # espaces retires : la mise en forme du fichier ne compte pas ; l'ordre des deux champs non plus
    tr -d '[:space:]' <"$1" | grep -qF -e "{\"ip\":\"$ip\",\"ehlo\":\"$nom\"}" -e "{\"ehlo\":\"$nom\",\"ip\":\"$ip\"}" \
      || echo "AVERTISSEMENT : $1 (non modifie) ne donne pas a $ip le nom $nom (NOMS_ENVOI) : corriger puis redemarrer kumomta-envoi" >&2
  done < <(paste -d ' ' <(ips_envoi) <(noms_envoi))
}
# La liste vue par KumoMTA en marche est-elle celle du disque ? Fichier monte seul : remplace, le conteneur garde l'ancien.
sources_moteur() { # sources_moteur <fichier> <commande qui affiche la liste vue par le moteur...>
  local f="$1" vue; shift
  if ! vue="$("$@" 2>/dev/null)"; then echo "AVERTISSEMENT : impossible de comparer $f avec la liste de KumoMTA : si le fichier a change, systemctl restart kumomta-envoi" >&2
  elif [[ "$vue" != "$(cat "$f")" ]]; then echo "AVERTISSEMENT : sources.json a change depuis le demarrage de KumoMTA : systemctl restart kumomta-envoi (d'ici la, les envois concernes attendent)" >&2; fi
}
# Etat « tout arreter » lu par KumoMTA (kumomta/arret.lua) : sans lui, TOUT est arrete. « Rien d'arrete » n'est ecrit qu'a une vraie premiere
# installation : ni politique, ni dossier d'etat, ni file deja la, et serveur non reconstruit. Un etat existant n'est jamais touche.
etat_initial() { # etat_initial <dossier> <politique installee> <reconstruction : 0|1>
  local d="$1" neuf=0 volumes
  if [[ -e $d/etat || -L $d/etat ]]; then return 0; fi
  if [[ $3 == 0 && ! -e $d && ! -e $2 ]] && volumes="$(docker volume ls -q)" && [[ $volumes != *kumo-spool* ]]; then neuf=1; fi
  [[ -d $d ]] || install -d -m 0755 "$d"   # existant : il est deja a la passerelle
  if [[ $neuf == 0 ]]; then echo "etat « tout arreter » absent, et ce n'est pas une premiere installation : TOUT RESTE ARRETE jusqu'a une reprise depuis le CRM (RUNBOOK)"; return 0; fi
  printf 'axion-arret 1\nfin 0\n' >"$d/.etat.initial"
  chmod 0644 "$d/.etat.initial"
  sync "$d/.etat.initial"
  mv -T "$d/.etat.initial" "$d/etat"
  sync "$d"
}

port_valide() { [[ "$1" =~ ^[0-9]{1,5}$ ]] && (( 10#$1 >= 1 && 10#$1 <= 65535 )); }
cle_wg_valide() { [[ "$1" =~ ^[A-Za-z0-9+/]{43}=$ ]]; } # cle WireGuard : base64 de 32 octets = 44 car.

# Lecture SANS execution du fichier de valeurs (jamais `source` : un `$(...)`, `;`, `|` ou `&`
# dans une valeur ne doit rien lancer). Format : CLE=valeur, guillemets simples/doubles facultatifs.
charger_valeurs() { # charger_valeurs <fichier>
  local k v l
  while IFS= read -r l || [[ -n "$l" ]]; do
    l="${l%%#*}"; [[ "$l" =~ ^[[:space:]]*$ ]] && continue
    k="${l%%=*}"; v="${l#*=}"; k="${k//[[:space:]]/}"
    [[ "$l" == *=* ]] || { echo "ligne invalide dans $1" >&2; return 1; }
    v="${v#"${v%%[![:space:]]*}"}"; v="${v%"${v##*[![:space:]]}"}"
    if [[ "$v" =~ ^\"(.*)\"$ || "$v" =~ ^\'(.*)\'$ ]]; then v="${BASH_REMATCH[1]}"; fi
    case "$k" in
      IP_ENVOI|NOMS_ENVOI|IP_GESTION|IP_CRM_PROD|IP_RESOLVEUR|IP_TUNNEL|IP_TUNNEL_ADMIN|PORT_WG|CLE_PUBLIQUE_ADMIN) printf -v "$k" '%s' "$v" ;;
      *) echo "cle inconnue dans $1 : $k" >&2; return 1 ;;
    esac
  done <"$1"
}

# valider_valeurs : code 0 si tout est conforme ; sinon nomme chaque variable fautive.
valider_valeurs() {
  local v ko=0
  ips_envoi >/dev/null || { echo "valeur invalide : IP_ENVOI (une IPv4, ou 2 a $IPS_ENVOI_MAX IPv4 differentes separees par des virgules, sans espace)" >&2; ko=1; }
  noms_envoi >/dev/null || { echo "valeur invalide : NOMS_ENVOI (un nom complet par IP de IP_ENVOI, meme ordre, tous differents, en minuscules, separes par des virgules, sans espace)" >&2; ko=1; }
  for v in IP_GESTION IP_CRM_PROD IP_RESOLVEUR IP_TUNNEL IP_TUNNEL_ADMIN; do
    ip4_valide "${!v:-}" || { echo "valeur invalide : $v (une IPv4 unique attendue, ni /masque, ni plage, ni adresse generique)" >&2; ko=1; }
  done
  port_valide "${PORT_WG:-}" || { echo "valeur invalide : PORT_WG (entier 1-65535)" >&2; ko=1; }
  cle_wg_valide "${CLE_PUBLIQUE_ADMIN:-}" || { echo "valeur invalide : CLE_PUBLIQUE_ADMIN (cle WireGuard base64, 44 caracteres)" >&2; ko=1; }
  [[ ",${IP_ENVOI:-}," != *",${IP_GESTION:-x},"* ]] || { echo "valeur invalide : IP_ENVOI et IP_GESTION doivent differer" >&2; ko=1; }
  [[ "${IP_TUNNEL:-}" != "${IP_TUNNEL_ADMIN:-x}" ]] || { echo "valeur invalide : IP_TUNNEL et IP_TUNNEL_ADMIN doivent differer" >&2; ko=1; }
  return "$ko"
}

# Rend un modele. Rien de secret en argument de commande : la cle privee du serveur
# est lue PAR FICHIER (awk getline), jamais via $(...) ni sur une ligne de commande.
# Marqueur = motif ferme <[a-z][a-z0-9-]*> : « <-> » ou « <=> » en commentaire n'en est pas un.
rendre() { # rendre <modele> <sortie>
  local cle="${CLE_PRIVEE_FICHIER:-/etc/wireguard/cle-privee}"
  sed -e "s|<ip-envoi>|$(ips_envoi_nft)|g" -e "s|<ip-gestion>|$IP_GESTION|g" \
      -e "s|<ip-crm-prod>|$IP_CRM_PROD|g" -e "s|<ip-resolveur>|$IP_RESOLVEUR|g" \
      -e "s|<ip-tunnel-admin>|$IP_TUNNEL_ADMIN|g" -e "s|<ip-tunnel>|$IP_TUNNEL|g" \
      -e "s|<port-wg>|$PORT_WG|g" -e "s|<cle-publique-admin>|$CLE_PUBLIQUE_ADMIN|g" "$1" \
    | CLE_FICHIER="$cle" awk 'BEGIN { if ((getline k < ENVIRON["CLE_FICHIER"]) <= 0) k = "<cle-privee-serveur>" }
           { gsub(/<cle-privee-serveur>/, k) } 1' >"$2"
  if grep -Eq '<[a-z][a-z0-9-]*>' "$2"; then echo "marqueur non remplace dans $2" >&2; return 1; fi
}

# Le serveur d'envoi est Ubuntu (docker-compose-v2 n'existe pas sous Debian).
os_ubuntu() { ( # shellcheck disable=SC1090
  . "${OS_RELEASE:-/etc/os-release}" 2>/dev/null && [[ "${ID:-}" == ubuntu ]] ); }

# Le port 80 sortant est ferme : les sources APT passent en https (idempotent).
# Lignes « deb ... http:// » et champ deb822 « URIs: ... » (plusieurs URI possibles).
apt_en_https() { # apt_en_https [repertoire apt, defaut /etc/apt]
  local d="${1:-/etc/apt}" f
  for f in "$d/sources.list" "$d"/sources.list.d/*.list "$d"/sources.list.d/*.sources; do
    [[ -f "$f" ]] || continue
    sed -i -E -e '/^(deb|deb-src)[[:space:]]/ s#http://#https://#g' -e '/^URIs:/ s#http://#https://#g' "$f"
  done
}
