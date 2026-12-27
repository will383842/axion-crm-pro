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
TEMOIN="$VERSIONS/.bascule"   # existe tant qu'une bascule n'est pas finie ET controlee ; contient les deux liens d'avant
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
trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM   # sortie normale : le dossier temporaire est toujours efface
verrouiller() { exec 9>/run/axion-passerelle-installation.lock; flock -n 9 || refus "un autre passage est en cours : attendre sa fin, puis relancer"; }
avant_bascule=()   # les deux liens d'avant une bascule coupee, lus dans le temoin
lire_temoin() { # refuse un temoin vide ou faux (coupure de courant) AVANT de toucher a quoi que ce soit
  local l; [[ -e $TEMOIN ]] || return 0
  mapfile -t avant_bascule <"$TEMOIN"
  if [[ ${#avant_bascule[@]} == 2 && ( -n ${avant_bascule[0]} || -z ${avant_bascule[1]} ) ]]; then
    for l in "${avant_bascule[@]}"; do [[ -z $l || ( $l == "$VERSIONS"/* && -d $l ) ]] || avant_bascule=(); done
    [[ ${#avant_bascule[@]} == 0 ]] || return 0
  fi
  refus "temoin de bascule illisible ($TEMOIN), rien n'est touche. Verifier les deux liens (ls -l $LIEN $LIEN.precedente), effacer ce fichier, puis systemctl restart ${UNITES[*]} et --verifier"
}
case "$mode" in --oui|--retour|--renouveler) verrouiller; lire_temoin ;; esac

preparer() { # preparer <dossier> : code et configuration rendue, sans dependances ni secret
  mkdir -p "$1/deploiement"
  cp -r "$PASSERELLE"/{bin,public,src,composer.json,composer.lock} "$1/"
  cp "$ICI"/{fastcgi.conf,fpm.conf,axion-passerelle.service,axion-passerelle-web.service} "$1/deploiement/"
  rendre "$ICI/nginx.conf.modele" "$1/deploiement/nginx.conf"
}
empreinte() ( cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -c1-16 )

lier() { ln -sfn "$1" "$2.tmp" && mv -T "$2.tmp" "$2"; }   # lier <cible> <lien> : remplace un lien d'un coup

lien() { readlink "$1" 2>/dev/null || true; }

# basculer <version> <precedente ou vide> : note d'abord les liens d'avant, change les deux liens, puis redemarre. Une coupure laisse
# le temoin : reprendre_bascule remet alors les liens d'avant. bascule_finie l'efface, une fois la version controlee.
basculer() {
  local u
  if [[ ! -e $TEMOIN ]]; then
    printf '%s\n' "$(lien "$LIEN")" "$(lien "$LIEN.precedente")" >"$TEMOIN.tmp" && sync "$TEMOIN.tmp" && mv -T "$TEMOIN.tmp" "$TEMOIN" || return 1
  fi
  lier "$1" "$LIEN" || return 1
  if [[ -n $2 ]]; then lier "$2" "$LIEN.precedente" || return 1; fi
  for u in "${UNITES[@]}"; do install -m 0644 "$LIEN/deploiement/$u.service" "/etc/systemd/system/$u.service" || return 1; done
  systemctl daemon-reload && systemctl enable "${UNITES[@]/%/.service}" || return 1
  systemctl restart "${UNITES[@]/%/.service}"
}
bascule_finie() { rm -f -- "$TEMOIN"; }
interrompue=0   # 1 = un passage precedent a ete coupe : ce qui tourne ne correspond peut-etre pas aux liens, il faut redemarrer
reprendre_bascule() {
  local -a l=("${avant_bascule[@]}"); [[ ${#l[@]} == 2 ]] || return 0
  interrompue=1; echo "bascule interrompue auparavant : liens d'avant remis"
  if [[ -n ${l[0]} ]]; then lier "${l[0]}" "$LIEN"; else rm -f -- "$LIEN"; fi
  if [[ -n ${l[1]} ]]; then lier "${l[1]}" "$LIEN.precedente"; else rm -f -- "$LIEN.precedente"; fi
}

# Pose par installer.sh. Sortie lue en entier AVANT de comparer : « nft | grep -q » echoue au hasard (SIGPIPE et pipefail).
pare_feu() { local r; r="$(nft list chain inet filtre input 2>/dev/null)" && [[ $r == *'policy drop'* ]]; }

# Ecrit dans <fichier> les en-tetes d'un GET /v1/sante signe avec la premiere cle UTILISABLE de passerelle.env, selon les regles de
# src/Configuration.php. Affiche le nombre de cles ignorees. Code 1 : aucune cle utilisable.
entetes_signes() { # entetes_signes <fichier 0600> ; la cle ne passe ni en argument ni a l'ecran
  local v; v="$(reglage PASSERELLE_CLES)"
  # shellcheck disable=SC2016  # du PHP, pas du shell
  CLES="$v" php8.3 -r '
    $d = json_decode((string) getenv("CLES"), true); $bon = null; $ko = 0;
    foreach (is_array($d) ? $d : [] as $e => $c) {
      $c = is_string($c) ? ["1" => $c] : $c; if (! is_string($e) || ! is_array($c) || count($c) > 2) { $ko++; continue; }
      foreach ($c as $i => $k) { if (preg_match("/^[A-Za-z0-9_-]{1,32}$/", (string) $i) === 1 && is_string($k) && strlen($k) >= 32) { $bon ??= [$e, $i, $k]; } else { $ko++; } }
    }
    fwrite(STDERR, (string) $ko); if ($bon === null) { exit(1); } [$ws, $id, $cle] = $bon;
    $t = time(); $n = trim((string) file_get_contents("/proc/sys/kernel/random/uuid"));
    $s = hash_hmac("sha256", "GET\n/v1/sante\n$t\n$n\n$ws\n", $cle);
    echo "X-Envoi-Workspace: $ws\nX-Envoi-Timestamp: $t\nX-Envoi-Nonce: $n\nX-Envoi-Signature: k=$id,sha256=$s\n";' 3>&1 >"$1" 2>&3
}

# passerelle.env s'ecrit sous une forme stricte, que systemd et ce script lisent forcement de la meme facon : ENVOI_REEL_ACTIF une seule fois,
# exactement « =true » ou « =false » (guillemets admis) ; ni ligne finie par une barre oblique inversee, ni retour chariot, ni guillemet
# ouvert (systemd avalerait les lignes suivantes). Sinon code 1, avec les numeros de ligne, jamais leur contenu.
env_strict() {
  local mal
  mal="$(LC_ALL=C awk -v a="'" '
    /\r/ || /\\$/ { mal[NR] }
    /^[ \t]*([#;]|$)/ { next }
    /ENVOI_REEL_ACTIF/ { if (vu++ || ($0 !~ /^ENVOI_REEL_ACTIF=(true|false|"true"|"false")$/ && $0 !~ ("^ENVOI_REEL_ACTIF=" a "(true|false)" a "$"))) mal[NR] }
    { v = $0; sub(/^[^=]*=?[ \t]*/, "", v)
      if (v ~ ("^" a) && v !~ ("^" a "[^" a "]*" a "[ \t]*$")) mal[NR]
      if (v ~ /^"/ && v !~ /^"([^"\\]|\\.)*"[ \t]*$/) mal[NR] }
    END { for (i = 1; i <= NR; i++) if (i in mal) l = l " " i; if (!vu) l = l " (ENVOI_REEL_ACTIF absent)"; print substr(l, 2) }' "$ETC/passerelle.env")" || mal="illisible"
  [[ -n $mal ]] || return 0
  echo "DEFAUT passerelle.env, ligne(s) $mal a reecrire : ENVOI_REEL_ACTIF une seule fois, sans espace, =true ou =false ; guillemets fermes ; pas de barre oblique inversee en fin de ligne"
  return 1
}
# Dit si l'envoi reel est allume : seule valeur admise par public/index.php, « true ». Code 1 si le fichier a change depuis le demarrage du service : il ne dit alors rien de ce qui tourne.
# (/proc/<pid>/environ ne peut pas servir : php-fpm ecrit son titre par-dessus.) %z suit aussi un remplacement par une copie ancienne.
reglage() { sed -nE "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$ETC/passerelle.env" | tail -1 | sed -E "s/[[:space:]]+\$//; s/^'(.*)'\$/\1/; s/^\"(.*)\"\$/\1/"; }
envoi_reel() {
  local debut change
  systemctl is-active --quiet axion-passerelle.service || { echo "DEFAUT envoi reel : service arrete, rien a en dire"; return 1; }
  env_strict || return 1
  debut="$(date -d "$(systemctl show -p ExecMainStartTimestamp --value --timestamp=us+utc axion-passerelle.service)" +%s%6N 2>/dev/null)" || debut=0
  change="$(date -d "$(stat -c %z "$ETC/passerelle.env")" +%s%6N)" || return 1
  if ((change >= debut)); then echo "DEFAUT passerelle.env modifie, redemarrage a faire : systemctl restart axion-passerelle"; return 1; fi
  if [[ $(reglage ENVOI_REEL_ACTIF) != true ]]; then echo "envoi reel : ETEINT (passerelle)"; return 0; fi
  echo "envoi reel : ALLUME (passerelle)"
  [[ -n $(reglage PASSERELLE_KUMO_URL) ]] || echo "AVERTISSEMENT : PASSERELLE_KUMO_URL est vide : toute injection reste refusee (503)"
}

echu=0   # 1 = un certificat est expire : --verifier le signale par son code, mais aucune version n'est annulee pour cela
verifier() { # n'affiche jamais le contenu d'un secret
  local ko=0 f attendu j ignorees url="https://$IP_GESTION/v1/sante" rep avec
  juge() { local n="$1"; shift; if "$@" >/dev/null 2>&1; then echo "ok     $n"; else echo "DEFAUT $n"; ko=1; fi; }
  while read -r f attendu; do juge "droits $f = $attendu" test "$(stat -c '%U:%G:%a' "$f" 2>/dev/null)" = "$attendu"; done <<EOF
$ETC root:$COMPTE:750
$ETC/passerelle.env root:root:600
$ETC/ac root:root:700
$ETC/ac/ac.key root:root:600
$ETC/tls/serveur.key root:root:600
$ETC/client root:root:700
/var/lib/passerelle $COMPTE:$COMPTE:700
/var/lib/axion-arret $COMPTE:$COMPTE:755
EOF
  f=/var/lib/axion-arret/etat   # KumoMTA le lit sous un autre compte
  if [[ -e $f || -L $f ]]; then juge "droits $f = $COMPTE:$COMPTE:644" test "$(LC_ALL=C stat -c '%F:%U:%G:%a' "$f")" = "regular file:$COMPTE:$COMPTE:644"
  else echo "AVERTISSEMENT : $f absent : tout reste arrete jusqu'a une reprise depuis le CRM"; fi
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
  if ignorees="$(entetes_signes "$j/entetes")"; then
    [[ $ignorees == 0 ]] || echo "AVERTISSEMENT : PASSERELLE_CLES : $ignorees cle(s) ignoree(s) par la passerelle (moins de 32 octets, ou forme fausse)"
    rep="$("${cj[@]}" -H "@$j/entetes" "$url" 2>/dev/null || true)"
    juge "requete signee acceptee (sinon : version cassee, ou passerelle.env change sans redemarrer axion-passerelle)" test "${rep#*'"mesures":{'}" != "$rep"
  else echo "AVERTISSEMENT : PASSERELLE_CLES sans cle utilisable : toute requete est refusee (401)"; fi
  rm -r -- "${j:?}"
  juge "sans certificat client : refuse par nginx" test "$("${c[@]}" "$url" 2>/dev/null)" = '{"erreur":"certificat_client_requis"}'
  juge "nginx n'ecoute que l'IP de gestion (443) et la boucle locale (8081)" test "$(ss -Hltnp | awk '/"nginx"/ {print $4}' | sort -u | tr '\n' ' ')" = "$(printf '%s\n' "$IP_GESTION:443" 127.0.0.1:8081 | sort | tr '\n' ' ')"
  juge "php-fpm ne tourne jamais en root" test -z "$(pgrep -u root -x 'php-fpm8\.3')"
  juge "pare-feu charge" pare_feu
  juge "log hook : refuse sans secret" test "$(curl -sS --noproxy '*' --max-time 10 -X POST http://127.0.0.1:8081/loghook.php 2>/dev/null)" = '{"erreur":"interdit"}'
  envoi_reel || ko=1
  [[ ! -e $ETC/client/client.key ]] || echo "AVERTISSEMENT : la cle du CRM est encore ici ($ETC/client/client.key) : l'effacer apres transfert"
  [[ -e /etc/axion-envoi/passerelle/limites.json ]] || echo "AVERTISSEMENT : limites.json absent : toute injection est refusee (503)"
  return "$ko"
}

if [[ $mode == --oui || $mode == --retour ]] && [[ -e $ETC/passerelle.env ]]; then env_strict >&2 || refus "reglages a corriger d'abord, rien n'est touche"; fi

case "$mode" in
  --verifier)
    if [[ -e $TEMOIN ]]; then verrouiller; fi   # temoin et verrou pris : c'est un passage en cours, pas une coupure
    if [[ -e $TEMOIN ]]; then verifier || true; echo "DEFAUT bascule interrompue : relancer --oui, ou --retour pour la version d'avant"; exit 1; fi
    verifier; exit "$echu" ;;
  --retour)
    reprendre_bascule
    if [[ $interrompue == 1 && -L $LIEN ]]; then
      # Une bascule coupee n'a jamais ete controlee : on remet d'abord la version qui servait avant elle.
      actuelle="$(lien "$LIEN")"
      if basculer "$actuelle" "$(lien "$LIEN.precedente")" && verifier; then
        bascule_finie; echo "bascule interrompue annulee : ${actuelle##*/} sert de nouveau (relancer --retour pour la version encore avant)"; exit 0
      fi
      echo "ECHEC : la version d'avant ne repond pas (relancer --oui)" >&2; exit 1
    fi
    [[ -L $LIEN && -L $LIEN.precedente ]] || refus "aucune version precedente (premiere pose : systemctl disable --now axion-passerelle-web axion-passerelle)"
    actuelle="$(readlink "$LIEN")"; cible="$(readlink "$LIEN.precedente")"
    if basculer "$cible" "$actuelle" && verifier; then bascule_finie; echo "version precedente en place ; --retour la remplacera par ${actuelle##*/}"; exit 0; fi
    echo "ECHEC : la version precedente ne fonctionne pas, retour a l'actuelle" >&2
    basculer "$actuelle" "$cible" && verifier || echo "ECHEC : l'actuelle ne repond pas non plus" >&2
    bascule_finie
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
install -d -m 0755 -o "$COMPTE" -g "$COMPTE" /var/lib/axion-arret   # lu par KumoMTA
if [[ -f /var/lib/axion-arret/etat && ! -L /var/lib/axion-arret/etat ]]; then   # droits seulement, jamais le contenu
  # Le dossier est au compte du service : entre deux commandes, `etat` peut devenir un lien. Root ne le suit jamais ; chmod n'a que les droits du compte.
  chown -h "$COMPTE:$COMPTE" /var/lib/axion-arret/etat
  setpriv --reuid "$COMPTE" --regid "$COMPTE" --clear-groups chmod 0644 /var/lib/axion-arret/etat || refus "droits de /var/lib/axion-arret/etat non poses"
fi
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

reprendre_bascule; avant="$(lien "$LIEN")"; plus_ancienne="$(lien "$LIEN.precedente")"
if [[ $avant == "$VERSIONS/$id" ]]; then
  if [[ $interrompue == 0 ]] && systemctl is-active --quiet "${UNITES[0]}.service" && systemctl is-active --quiet "${UNITES[1]}.service"; then
    # Toujours recharger nginx (sans coupure) : une AC changee par un passage interrompu serait sinon ignoree.
    systemctl reload axion-passerelle-web.service; echo "version $id deja en place : aucun redemarrage"
  else
    echo "version $id deja en place mais arretee, ou bascule interrompue : relance"
    if basculer "$avant" ""; then bascule_finie; fi
  fi
  # Meme version : un defaut est signale, jamais « repare » en arretant tout.
  verifier || { echo "ECHEC : defaut ci-dessus, rien n'est arrete (--retour remet la version precedente)" >&2; exit 1; }
  exit 0
fi
if basculer "$VERSIONS/$id" "$avant" && verifier; then bascule_finie; echo "passerelle $id en place ; aucun envoi active"; exit 0; fi
if [[ -n $avant ]]; then
  echo "ECHEC : retour a la version d'avant" >&2
  basculer "$avant" "$plus_ancienne" && verifier || echo "ECHEC : la version d'avant ne repond pas non plus" >&2
  # Pas de version plus ancienne : le lien ne doit pas designer celle qui sert deja.
  [[ -n $plus_ancienne ]] || rm -f -- "$LIEN.precedente"
  bascule_finie
else
  echo "ECHEC : passerelle arretee" >&2; systemctl disable --now "${UNITES[@]/%/.service}" || true
  rm -f -- "$LIEN"   # seulement le lien : une version en echec n'est jamais « la version d'avant »
  bascule_finie
fi
exit 1
