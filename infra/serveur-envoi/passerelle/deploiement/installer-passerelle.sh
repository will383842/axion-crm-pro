#!/usr/bin/env bash
# Installe la passerelle sur le serveur d'envoi (Ubuntu 24.04), APRES installer.sh --oui (le pare-feu doit etre charge). En root.
#   (sans option)                  a blanc : controle et rend tout dans un dossier temporaire, ne modifie rien
#   --oui                          installe ou met a jour ; relancable ; revient seul a la version d'avant si le controle echoue
#   --verifier                     controle l'installation en place, sans rien y changer ; code 1 s'il y a un defaut ou un certificat expire
#   --retour                       remet la version precedente si elle fonctionne, sinon garde l'actuelle (code et configuration ; ni la base, ni les secrets, ni les certificats)
#   --renouveler serveur|client    nouveau certificat, meme AC
# N'active AUCUN envoi : ENVOI_REEL_ACTIF=false a la creation, et le fichier de reglages n'est jamais reecrit ensuite.
set -euo pipefail
set +x
umask 022
ICI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; PASSERELLE="$(cd "$ICI/.." && pwd)"; SRC="$(cd "$PASSERELLE/.." && pwd)"
VALEURS="${AXION_VALEURS:-/etc/axion-envoi/valeurs.env}"
LIEN=/opt/axion-envoi/passerelle; VERSIONS=/opt/axion-envoi/passerelle-versions
ETC=/etc/passerelle; COMPTE=axion-passerelle; JOURS_ALERTE=30; UNITES=(axion-passerelle axion-passerelle-web)
# shellcheck source=../../lib/rendu.sh
source "$SRC/lib/rendu.sh"
# shellcheck source=pki.sh
source "$ICI/pki.sh"

refus() { echo "REFUS : $*" >&2; exit 1; }
usage() { echo "usage : installer-passerelle.sh [--oui | --verifier | --retour | --renouveler serveur|client]" >&2; exit 2; }
mode="${1:-a-blanc}"; role="${2:-}"
case "$mode:$role:$#" in
  a-blanc::0|--oui::1|--verifier::1|--retour::1|--renouveler:serveur:2|--renouveler:client:2) ;;
  *) usage ;;
esac
[[ $mode == a-blanc || $EUID -eq 0 ]] || refus "root requis"
os_ubuntu || refus "Ubuntu requis"
[[ -r $VALEURS ]] || refus "valeurs absentes : $VALEURS"
charger_valeurs "$VALEURS"; valider_valeurs || refus "valeurs non conformes"
tmpd="$(umask 077; mktemp -d)"; trap 'rm -r -- "${tmpd:?}"' EXIT

preparer() { # preparer <dossier> : code et configuration rendue, sans dependances ni secret
  mkdir -p "$1/deploiement"
  cp -r "$PASSERELLE"/{bin,public,src,composer.json,composer.lock} "$1/"
  cp "$ICI"/{fastcgi.conf,fpm.conf,axion-passerelle.service,axion-passerelle-web.service} "$1/deploiement/"
  rendre "$ICI/nginx.conf.modele" "$1/deploiement/nginx.conf"
}
empreinte() ( cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -c1-16 )

lier() { ln -sfn "$1" "$2.tmp" && mv -T "$2.tmp" "$2"; }   # lier <cible> <lien> : remplace un lien d'un coup

# basculer <version> <precedente ou vide> : les deux liens l'un apres l'autre AVANT tout redemarrage, pour qu'une coupure laisse
# toujours la bonne version retrouvable ; puis relance.
basculer() {
  local u
  lier "$1" "$LIEN" || return 1
  if [[ -n $2 ]]; then lier "$2" "$LIEN.precedente" || return 1; fi
  for u in "${UNITES[@]}"; do install -m 0644 "$LIEN/deploiement/$u.service" "/etc/systemd/system/$u.service" || return 1; done
  systemctl daemon-reload && systemctl enable "${UNITES[@]/%/.service}" || return 1
  systemctl restart "${UNITES[@]/%/.service}"
}

# Pose par installer.sh. Sortie lue en entier AVANT de comparer : « nft | grep -q » echoue au hasard (SIGPIPE et pipefail).
pare_feu() { local r; r="$(nft list chain inet filtre input 2>/dev/null)" && [[ $r == *'policy drop'* ]]; }

# Ecrit dans <fichier> les en-tetes d'un GET /v1/sante signe avec la premiere cle de passerelle.env. Code 1 : aucune cle utilisable.
entetes_signes() { # entetes_signes <fichier 0600> ; la cle ne passe ni en argument ni a l'ecran
  local v; v="$(sed -n 's/^PASSERELLE_CLES=//p' "$ETC/passerelle.env" | tail -1)"; v="${v#\'}"; v="${v%\'}"
  # shellcheck disable=SC2016  # du PHP, pas du shell
  CLES="$v" php8.3 -r '
    $d = json_decode((string) getenv("CLES"), true); $ws = is_array($d) ? array_key_first($d) : null; if (! is_string($ws)) { exit(1); }
    $c = is_array($d[$ws]) ? $d[$ws] : ["1" => $d[$ws]]; $id = array_key_first($c); if (! is_string($c[$id] ?? null) || strlen($c[$id]) < 32) { exit(1); }
    $t = time(); $n = trim((string) file_get_contents("/proc/sys/kernel/random/uuid"));
    $s = hash_hmac("sha256", "GET\n/v1/sante\n$t\n$n\n$ws\n", $c[$id]);
    echo "X-Envoi-Workspace: $ws\nX-Envoi-Timestamp: $t\nX-Envoi-Nonce: $n\nX-Envoi-Signature: k=$id,sha256=$s\n";' >"$1" 2>/dev/null
}

echu=0   # 1 = un certificat est expire : --verifier le signale par son code, mais aucune version n'est annulee pour cela
verifier() { # n'affiche jamais le contenu d'un secret
  local ko=0 f attendu j url="https://$IP_GESTION/v1/sante" rep avec
  juge() { local n="$1"; shift; if "$@" >/dev/null 2>&1; then echo "ok     $n"; else echo "DEFAUT $n"; ko=1; fi; }
  while read -r f attendu; do juge "droits $f = $attendu" test "$(stat -c '%U:%G:%a' "$f" 2>/dev/null)" = "$attendu"; done <<EOF
$ETC root:$COMPTE:750
$ETC/passerelle.env root:root:600
$ETC/ac root:root:700
$ETC/ac/ac.key root:root:600
$ETC/tls/serveur.key root:root:600
$ETC/client root:root:700
/var/lib/passerelle $COMPTE:$COMPTE:700
EOF
  for f in tls/serveur client/client; do
    juge "$f.pem signe par l'AC" openssl verify -no_check_time -CAfile "$ETC/tls/ac.pem" "$ETC/$f.pem"
    if ! openssl x509 -noout -checkend 0 -in "$ETC/$f.pem" >/dev/null 2>&1; then echu=1; echo "AVERTISSEMENT : $f.pem est EXPIRE, le CRM est coupe : --renouveler"
    elif ! openssl x509 -noout -checkend $((JOURS_ALERTE * 86400)) -in "$ETC/$f.pem" >/dev/null 2>&1; then echo "AVERTISSEMENT : $f.pem expire dans moins de $JOURS_ALERTE jours : --renouveler"; fi
  done
  juge "certificat du serveur emis pour l'IP de gestion" openssl x509 -noout -checkip "$IP_GESTION" -in "$ETC/tls/serveur.pem"
  juge "nginx -t" nginx -t -q -e stderr -c "$LIEN/deploiement/nginx.conf"
  juge "php-fpm -t" php-fpm8.3 -t --fpm-config "$LIEN/deploiement/fpm.conf"
  for f in "${UNITES[@]}"; do juge "$f actif" systemctl is-active --quiet "$f.service"; done
  j="$(mktemp -d "$tmpd/jetable.XXXX")"; juge "certificat jetable de controle" pki_jetable "$ETC" "$j"
  # Serveur reconnu a sa CLE (et non a la date de son certificat, jugee plus haut) : --insecure ne leve pas --pinnedpubkey.
  local -a c=(curl -sS --noproxy '*' --max-time 10 --insecure --pinnedpubkey "sha256//$(openssl x509 -noout -pubkey -in "$ETC/tls/serveur.pem" | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | base64)")
  local -a cj=("${c[@]}" --cert "$j/jetable.pem" --key "$j/jetable.key")
  # Attend que nginx serve avec l'AC en place (un rechargement n'est pas instantane).
  for _ in {1..20}; do avec="$("${cj[@]}" "$url" 2>/dev/null || true)"; [[ $avec != '{"erreur":"non_autorise"}' ]] || break; sleep 0.25; done
  juge "avec certificat, sans signature : refuse par le PHP" test "$avec" = '{"erreur":"non_autorise"}'
  if entetes_signes "$j/entetes"; then
    rep="$("${cj[@]}" -H "@$j/entetes" "$url" 2>/dev/null || true)"
    juge "requete signee acceptee (sinon : version cassee, ou passerelle.env change sans redemarrer axion-passerelle)" test "${rep#*'"mesures":{'}" != "$rep"
  else echo "AVERTISSEMENT : PASSERELLE_CLES sans cle utilisable : toute requete est refusee (401)"; fi
  rm -r -- "${j:?}"
  juge "sans certificat client : refuse par nginx" test "$("${c[@]}" "$url" 2>/dev/null)" = '{"erreur":"certificat_client_requis"}'
  juge "nginx n'ecoute que l'IP de gestion (443) et la boucle locale (8081)" test "$(ss -Hltnp | awk '/"nginx"/ {print $4}' | sort -u | tr '\n' ' ')" = "$(printf '%s\n' "$IP_GESTION:443" 127.0.0.1:8081 | sort | tr '\n' ' ')"
  juge "php-fpm ne tourne jamais en root" test -z "$(pgrep -u root -x 'php-fpm8\.3')"
  juge "pare-feu charge" pare_feu
  juge "log hook : refuse sans secret" test "$(curl -sS --noproxy '*' --max-time 10 -X POST http://127.0.0.1:8081/loghook.php 2>/dev/null)" = '{"erreur":"interdit"}'
  [[ ! -e $ETC/client/client.key ]] || echo "AVERTISSEMENT : la cle du CRM est encore ici ($ETC/client/client.key) : l'effacer apres transfert"
  [[ -e /etc/axion-envoi/passerelle/limites.json ]] || echo "AVERTISSEMENT : limites.json absent : toute injection est refusee (503)"
  return "$ko"
}

case "$mode" in
  --verifier) verifier; exit "$echu" ;;
  --retour)
    [[ -L $LIEN && -L $LIEN.precedente ]] || refus "aucune version precedente (premiere pose : systemctl disable --now axion-passerelle-web axion-passerelle)"
    actuelle="$(readlink "$LIEN")"; cible="$(readlink "$LIEN.precedente")"
    if basculer "$cible" "$actuelle" && verifier; then echo "version precedente en place ; --retour la remplacera par ${actuelle##*/}"; exit 0; fi
    echo "ECHEC : la version precedente ne fonctionne pas, retour a l'actuelle" >&2
    basculer "$actuelle" "$cible" && verifier || echo "ECHEC : l'actuelle ne repond pas non plus" >&2
    exit 1 ;;
  --renouveler)
    [[ -s $ETC/ac/ac.key ]] || refus "AC absente : lancer --oui d'abord"
    pki_cert "$ETC" "$role" "$IP_GESTION"
    if [[ $role == serveur ]]; then systemctl reload axion-passerelle-web.service; fi
    verifier; exit ;;
esac

preparer "$tmpd/v"; id="$(empreinte "$tmpd/v")"
if [[ $mode == a-blanc ]]; then echo "a blanc : version $id rendue, ecoute $IP_GESTION:443 et 127.0.0.1:8081 seulement ; rien n'est modifie (ajouter --oui)"; exit 0; fi

adresses="$(ip -4 -o addr show)"; [[ $adresses == *" $IP_GESTION/"* ]] || refus "ce serveur ne porte pas IP_GESTION"
pare_feu || refus "pare-feu absent : lancer installer.sh --oui d'abord"
# Le nginx et le php-fpm d'Ubuntu demarreraient seuls (nginx sur toutes les adresses) : masques AVANT la pose des paquets.
for u in nginx php8.3-fpm; do
  if systemctl is-active --quiet "$u.service"; then refus "$u.service tourne deja : ce serveur doit etre dedie (l'arreter soi-meme si c'est voulu)"; fi
  systemctl mask "$u.service"
done
apt-get update
apt-get install -y --no-install-recommends nginx php8.3-fpm php8.3-cli php8.3-sqlite3 php8.3-xml php8.3-curl composer unzip openssl curl

id -u "$COMPTE" >/dev/null 2>&1 || useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$COMPTE"
install -d -m 0750 -o root -g "$COMPTE" "$ETC"
install -d -m 0700 "$ETC/ac" "$ETC/client"; install -d -m 0755 "$ETC/tls"
install -d -m 0700 -o "$COMPTE" -g "$COMPTE" /var/lib/passerelle
install -d -m 0755 "$VERSIONS" /run/axion-passerelle-web
if [[ ! -e $ETC/passerelle.env ]]; then
  ( umask 077; set -o noclobber; cat >"$ETC/passerelle.env" <<EOF
# Reglages et secrets de la passerelle, lus par systemd. Apres modification : systemctl restart axion-passerelle
ENVOI_REEL_ACTIF=false
PASSERELLE_BASE=/var/lib/passerelle/passerelle.sqlite
PASSERELLE_CERTIFICAT=$ETC/tls/serveur.pem
PASSERELLE_KUMO_URL=
# Entre apostrophes : '{"<uuid-espace>":"<cle de 32 octets au moins>"}'
PASSERELLE_CLES=
EOF
  )
fi
pki_ac "$ETC"
[[ -s $ETC/tls/serveur.pem ]] || pki_cert "$ETC" serveur "$IP_GESTION"
[[ -s $ETC/client/client.pem ]] || pki_cert "$ETC" client ""

if [[ ! -d $VERSIONS/$id ]]; then
  # Versions exactes et empreintes de composer.lock ; ni script ni greffon de paquet. Posee d'un coup, une fois complete.
  COMPOSER_ALLOW_SUPERUSER=1 composer install -d "$tmpd/v" --no-dev --no-scripts --no-plugins --no-interaction --no-progress --optimize-autoloader
  cp -r "$tmpd/v" "$VERSIONS/$id.tmp.$$"; chmod -R u=rwX,go=rX "$VERSIONS/$id.tmp.$$"; mv -T "$VERSIONS/$id.tmp.$$" "$VERSIONS/$id"
fi
nginx -t -q -e stderr -c "$VERSIONS/$id/deploiement/nginx.conf"
php-fpm8.3 -t --fpm-config "$VERSIONS/$id/deploiement/fpm.conf"

avant="$(readlink "$LIEN" 2>/dev/null || true)"; plus_ancienne="$(readlink "$LIEN.precedente" 2>/dev/null || true)"
if [[ $avant == "$VERSIONS/$id" ]]; then
  if systemctl is-active --quiet "${UNITES[0]}.service" && systemctl is-active --quiet "${UNITES[1]}.service"; then
    # Toujours recharger nginx (sans coupure) : une AC changee par un passage interrompu serait sinon ignoree.
    systemctl reload axion-passerelle-web.service; echo "version $id deja en place : aucun redemarrage"
  else echo "version $id deja en place mais arretee : relance"; basculer "$avant" "" || true; fi
  # Meme version : un defaut est signale, jamais « repare » en arretant tout.
  verifier || { echo "ECHEC : defaut ci-dessus, rien n'est arrete (--retour remet la version precedente)" >&2; exit 1; }
  exit 0
fi
if basculer "$VERSIONS/$id" "$avant" && verifier; then echo "passerelle $id en place ; aucun envoi active"; exit 0; fi
if [[ -n $avant ]]; then
  echo "ECHEC : retour a la version d'avant" >&2
  basculer "$avant" "$plus_ancienne" && verifier || echo "ECHEC : la version d'avant ne repond pas non plus" >&2
  # Pas de version plus ancienne : le lien ne doit pas designer celle qui sert deja.
  [[ -n $plus_ancienne ]] || rm -f -- "$LIEN.precedente"
else
  echo "ECHEC : passerelle arretee" >&2; systemctl disable --now "${UNITES[@]/%/.service}" || true
  rm -f -- "$LIEN"   # seulement le lien : une version en echec n'est jamais « la version d'avant »
fi
exit 1
