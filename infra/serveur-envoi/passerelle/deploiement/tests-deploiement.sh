#!/usr/bin/env bash
# Essais de la passerelle deployee : VRAIS nginx et php-fpm sur 127.0.0.1, AC et certificats jetables, aucun envoi, aucun systeme touche.
# Puis le vrai installateur, isole (tests-installation.sh). Outil absent : ROUGE en CI, « skip » visible ailleurs. Code 0 = vert.
# shellcheck disable=SC2317  # fonctions appelees par chk, donc indirectement
set -uo pipefail
D="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; P="$D/.."; I="$D/installer-passerelle.sh"
ko=0; n=0
chk() { local nom="$1"; shift; n=$((n+1)); if "$@" >/dev/null 2>&1; then echo "ok   $nom"; else ko=1; echo "ROUGE $nom"; fi; }
non() { ! "$@"; }
dit() { [[ "$1" == *"$2"* ]]; }   # dit <sortie> <texte attendu>
refuse2() { bash "$I" "$@"; [[ $? == 2 ]]; }
manque() { if [[ -n "${CI:-}" ]]; then n=$((n+1)); ko=1; echo "ROUGE $* : obligatoire en CI"; else echo "skip $*"; fi; }
fin() { echo "--- passerelle deployee : $n verifications, $([[ $ko = 0 ]] && echo VERT || echo ROUGE)"; exit "$ko"; }
t="$(mktemp -d)"; pids=(); trap 'kill "${pids[@]}" 2>/dev/null; wait 2>/dev/null; rm -rf "${t:?}"' EXIT

# --- Statique et a blanc (prefixes de documentation assembles : le scanner de lancer-tests.sh interdit les adresses ecrites).
A1=192.0.2; A2=198.51.100; A3=203.0.113
printf 'IP_ENVOI=%s.10\nNOMS_ENVOI=mx1.example.test\nIP_GESTION=%s.11\nIP_CRM_PROD=%s.20\nIP_RESOLVEUR=%s.53\nIP_TUNNEL=%s.1\nIP_TUNNEL_ADMIN=%s.2\nPORT_WG=51820\nCLE_PUBLIQUE_ADMIN=%s=\n' \
  "$A1" "$A1" "$A2" "$A1" "$A3" "$A3" "$(printf 'B%.0s' {1..43})" >"$t/valeurs.env"
echo 'ID=ubuntu' >"$t/os"
blanc() { AXION_VALEURS="$t/valeurs.env" OS_RELEASE="$t/os" bash "$I" 2>&1; }
for f in "$I" "$D/pki.sh" "$D/tests-installation.sh" "${BASH_SOURCE[0]}"; do chk "bash -n ${f##*/}" bash -n "$f"; done
if command -v shellcheck >/dev/null; then chk "shellcheck" shellcheck -x -P SCRIPTDIR "$I" "$D/pki.sh" "$D/tests-installation.sh" "${BASH_SOURCE[0]}"; else manque "shellcheck absent"; fi
o1="$(blanc)"; o2="$(blanc)"
chk "a blanc : rendu, IP de gestion et boucle locale seulement" dit "$o1" "$A1.11:443 et 127.0.0.1:8081 seulement"
chk "a blanc : deux passages identiques" test "$o1" = "$o2"
chk "options inconnues ou en trop refusees" eval "refuse2 --bizarre && refuse2 --oui x && refuse2 --renouveler autre"
chk "deux ecoutes : IP de gestion et boucle locale, aucune adresse generique" test "$(grep -E '^ *listen ' "$D/nginx.conf.modele" | tr -s ' ' | tr -d '\n')" = " listen <ip-gestion>:443 ssl; listen 127.0.0.1:8081;"
chk "unite nginx : exige le pare-feu" grep -qx 'Requires=nftables.service' "$D/axion-passerelle-web.service"
chk "unite php-fpm : compte sans droits" grep -qx 'User=axion-passerelle' "$D/axion-passerelle.service"
# shellcheck disable=SC2016  # le texte du script, tel quel
chk "temoin de bascule force sur le disque avant d'etre pose" grep -q 'sync "$TEMOIN.tmp" && mv -T "$TEMOIN.tmp" "$TEMOIN"' "$I"
chk "aucun envoi active, trace coupee" non grep -Eq 'ENVOI_REEL_ACTIF *= *true|set -x' "$I"
for c in 'TAILLE_MAX_INJECTION_BRUTE = 1_500_000;' 'TAILLE_MAX_CORPS = 65536;'; do chk "tailles nginx = tailles du code ($c)" grep -qF "$c" "$P/src/Passerelle.php"; done

PATH="$PATH:/usr/sbin:/sbin"
outils() { absents=""; for o in nginx php-fpm8.3 php8.3 openssl curl nft unshare setpriv; do command -v "$o" >/dev/null || absents+=" $o"; done; [[ -z $absents ]]; }
# En CI, la machine est jetable : les paquets manquants y sont poses (ci.yml n'installe que nftables).
poser_outils() { sudo -n apt-get update; sudo -n apt-get install -y --no-install-recommends nginx php8.3-fpm php8.3-cli php8.3-sqlite3 php8.3-xml php8.3-curl; }
( sudo() { echo "$2 $3" >>"$t/apt"; }; poser_outils )
chk "pose des outils : listes de paquets rafraichies d'abord" test "$(tr '\n' ' ' <"$t/apt")" = "apt-get update apt-get install "
if ! outils && [[ -n "${CI:-}" ]]; then poser_outils >/dev/null 2>&1; hash -r; fi
outils || { manque "bout en bout : absent(s)$absents"; fin; }
if [[ ! -d $P/vendor ]]; then   # dependances posees dans une copie jetable, jamais dans le depot
  cp -r "$P" "$t/p"; COMPOSER_ALLOW_SUPERUSER=1 composer install -q -d "$t/p" --no-dev --no-scripts --no-plugins --no-interaction || { manque "bout en bout : composer absent ou sans reseau"; fin; }
  P="$t/p"
fi

# --- Certificats jetables, par les fonctions de l'installateur.
# shellcheck source=pki.sh
source "$D/pki.sh"
for r in etc autre; do mkdir -p "$t/$r"/{ac,tls,client}; pki_ac "$t/$r"; pki_cert "$t/$r" serveur "127.0.0.1"; pki_cert "$t/$r" client ""; done
E="$t/etc"
avant="$(sha256sum "$E/ac/ac.key" "$E/tls/ac.pem")"; pki_ac "$E"
chk "AC jamais ecrasee au second passage" test "$avant" = "$(sha256sum "$E/ac/ac.key" "$E/tls/ac.pem")"
chk "cles en 0600" test "$(stat -c %a "$E/ac/ac.key" "$E/tls/serveur.key" "$E/client/client.key" | sort -u)" = 600
cp "$E/client/client.key" "$t/k"; cp "$E/tls/serveur.key" "$t/ks"; pki_cert "$E" client ""; pki_cert "$E" serveur "127.0.0.1"
chk "renouveler client : cle neuve" non cmp -s "$t/k" "$E/client/client.key"
chk "renouveler client : ancienne cle gardee" cmp -s "$t/k" "$E/client/client.key.precedent"
chk "renouveler serveur : meme cle (epinglage du CRM)" cmp -s "$t/ks" "$E/tls/serveur.key"
openssl req -new -key "$E/client/client.key" -subj /CN=expire | openssl x509 -req -CA "$E/tls/ac.pem" -CAkey "$E/ac/ac.key" -days -1 \
  -extfile <(echo extendedKeyUsage=clientAuth) -out "$t/expire.pem" 2>/dev/null
chk "certificat expire d'essai : bon, date mise a part" openssl verify -purpose sslclient -no_check_time -CAfile "$E/tls/ac.pem" "$t/expire.pem"
chk "certificat expire d'essai : bien expire" non openssl x509 -noout -checkend 0 -in "$t/expire.pem"
mkdir -m 700 "$t/jetable"; avant="$(find "$E" -type f | sort | xargs sha256sum)"; pki_jetable "$E" "$t/jetable"
chk "certificat jetable : accepte comme client" openssl verify -purpose sslclient -CAfile "$E/tls/ac.pem" "$t/jetable/jetable.pem"
chk "certificat jetable : mort dans moins de 6 minutes" non openssl x509 -noout -checkend 360 -in "$t/jetable/jetable.pem"
chk "certificat jetable : rien d'ecrit a cote des vrais" test "$avant" = "$(find "$E" -type f | sort | xargs sha256sum)"
mkdir -p "$t/seule"/{ac,tls}; : >"$t/seule/tls/ac.pem"
chk "AC incomplete : refus" non pki_ac "$t/seule"
chk "AC incomplete : aucune cle creee" test ! -e "$t/seule/ac/ac.key"

# --- Vraie configuration ; seuls les chemins, le port et le compte changent.
port="${PASSERELLE_PORT:-18443}"; mkdir -p "$t/run" "$t/web" "$t/base"; chmod 755 "$t" "$t/run" "$t/web"
adapter() { sed -e "s|<ip-gestion>:443|127.0.0.1:$port|" -e "s/127.0.0.1:8081/127.0.0.1:$((port + 1))/; s/ 8081 loghook/ $((port + 1)) loghook/" -e "s|/etc/passerelle/|$E/|" -e "s|/run/axion-passerelle-web/|$t/web/|" -e "s|/run/axion-passerelle/|$t/run/|" \
  -e "s|/opt/axion-envoi/passerelle/public|$(cd "$P" && pwd)/public|" -e "s|= syslog$|= $t/fpm.log|" -e "s|unix:/dev/log|unix:$t/journal.sock|" -e "s|^user www-data;|user $(id -un);|" -e "s|^group = .*|group = $(id -gn)|" \
  -e "s|^user = .*|user = $(id -un)|" -e "s|^listen.group = .*|listen.group = $(id -gn)|" "$1" >"$t/$2"; }
adapter "$D/nginx.conf.modele" nginx.conf; adapter "$D/fastcgi.conf" fastcgi.conf; adapter "$D/fpm.conf" fpm.conf
echo "access.log = $t/php.acces" >>"$t/fpm.conf"   # essai seulement : compte les requetes qui atteignent PHP
root=(); [[ $EUID -ne 0 ]] || root=(-R)   # le compte jetable peut etre root ; en service, jamais (unite systemd)
python3 -c '
import socket, sys
s = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM); s.bind(sys.argv[1])
while True:
    open(sys.argv[2], "ab").write(s.recv(65536) + b"\n")' "$t/journal.sock" "$t/journal" & pids+=($!)
for _ in {1..50}; do [[ -S $t/journal.sock ]] && break; sleep 0.1; done
chk "nginx -t" nginx -t -q -e stderr -c "$t/nginx.conf"
chk "php-fpm -t" php-fpm8.3 "${root[@]}" -t --fpm-config "$t/fpm.conf"
ws=aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa; hmac="cle-de-test-deploiement-0123456789abcdef"
printf '%s' "$hmac" >"$t/hook.secret"
env PASSERELLE_LOGHOOK_SECRET_FICHIER="$t/hook.secret" PASSERELLE_BASE="$t/base/p.sqlite" PASSERELLE_CLES="{\"$ws\":\"$hmac\"}" PASSERELLE_CERTIFICAT="$E/tls/serveur.pem" \
  php-fpm8.3 "${root[@]}" --nodaemonize --fpm-config "$t/fpm.conf" 2>/dev/null & pids+=($!)
nginx -e stderr -c "$t/nginx.conf" -g 'daemon off;' 2>"$t/nginx.log" & pids+=($!)
for _ in {1..50}; do [[ -S $t/run/fpm.sock ]] && (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null && break; sleep 0.1; done

u="https://127.0.0.1:$port"; base=(curl -s --noproxy '*' --max-time 15 --cacert "$E/tls/ac.pem" -w ' %{http_code}')
crm=("${base[@]}" --cert "$E/client/client.pem" --key "$E/client/client.key")
signe() { # signe <methode> <chemin> <corps, ou parametres pour un GET> : requete signee comme le CRM (URL, SANS_CERT : cas particuliers)
  local v="${URL:-$u}"; local -a cli=("${crm[@]}"); [[ -z "${SANS_CERT:-}" ]] || cli=("${base[@]}")
  local ts nonce sig; local -a quoi=("$v$2"); [[ -z $3 ]] || quoi=(--data-binary "$3" "$v$2"); [[ $1 != GET || -z $3 ]] || quoi=("$v$2?$3"); ts="$(date +%s)"; nonce="$(cat /proc/sys/kernel/random/uuid)"
  sig="$(printf '%s\n%s\n%s\n%s\n%s\n%s' "$1" "$2" "$ts" "$nonce" "$ws" "$3" | CLE="$hmac" php -r 'echo hash_hmac("sha256", stream_get_contents(STDIN), getenv("CLE"));')"
  "${cli[@]}" -X "$1" -H "X-Envoi-Workspace: $ws" -H "X-Envoi-Timestamp: $ts" -H "X-Envoi-Nonce: $nonce" -H "X-Envoi-Signature: k=1,sha256=$sig" "${quoi[@]}"; }
sans='{"erreur":"certificat_client_requis"} 401'
chk "sans certificat : refuse par nginx " test "$("${base[@]}" "$u/v1/sante")" = "$sans"
chk "certificat d'une autre AC : refuse" test "$("${base[@]}" --cert "$t/autre/client/client.pem" --key "$t/autre/client/client.key" "$u/v1/sante")" = "$sans"
chk "certificat du serveur presente comme client : refuse" test "$("${base[@]}" --cert "$E/tls/serveur.pem" --key "$E/tls/serveur.key" "$u/v1/sante")" = "$sans"
chk "certificat du CRM expire : refuse" test "$("${base[@]}" --cert "$t/expire.pem" --key "$E/client/client.key" "$u/v1/sante")" = "$sans"
"${base[@]}" -o /dev/null --data-binary '{}' "$u/v1/injections" >/dev/null
chk "aucun de ces appels n'a atteint PHP" test ! -s "$t/php.acces"
# Seconde barriere (GardeTls.php) : si nginx laissait passer un appel sans certificat, PHP devrait le refuser, meme bien signe.
sed -e 's/ssl_verify_client on;/ssl_verify_client optional;/' -e "s/127.0.0.1:$port/127.0.0.1:$((port + 2))/; s/listen 127.0.0.1:$((port + 1))/listen 127.0.0.1:$((port + 3))/" -e "s|$t/web/|$t/web2/|" "$t/nginx.conf" >"$t/nginx2.conf"
mkdir -p "$t/web2"; chmod 755 "$t/web2"; nginx -e stderr -c "$t/nginx2.conf" -g 'daemon off;' 2>/dev/null & pids+=($!)
for _ in {1..50}; do (exec 3<>"/dev/tcp/127.0.0.1/$((port + 2))") 2>/dev/null && break; sleep 0.1; done
chk "nginx relache : PHP refuse un appel signe mais sans certificat" test "$(URL="https://127.0.0.1:$((port + 2))" SANS_CERT=1 signe GET /v1/sante '')" = '{"erreur":"non_autorise"} 401'
chk "nginx relache, temoin : le meme appel avec certificat passe" dit "$(URL="https://127.0.0.1:$((port + 2))" signe GET /v1/sante '')" ' 200'
chk "serveur d'une autre AC refuse par le client" non curl -s --noproxy '*' --cacert "$t/autre/tls/ac.pem" "$u/"
chk "TLS 1.2 refuse" non "${crm[@]}" --tls-max 1.2 "$u/v1/sante"
chk "certificat sans signature : refuse par le PHP" test "$("${crm[@]}" "$u/v1/sante")" = '{"erreur":"non_autorise"} 401'
r="$(signe GET /v1/sante '')"
chk "temoin : cet appel-la a atteint PHP" test -s "$t/php.acces"
chk "certificat et signature : 200" dit "$r" "\"workspace_id\":\"$ws\""
chk "echeance du certificat mesuree" dit "$r" "\"certificat_jours\":36"
corps="$(printf '{"id_injection":"bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb","mail_from":"rb-%042d@bounce.client.example.test","rcpt_to":"temoin-secret@client.example.test","message":"%s"}' 0 "$(sed "s/$/\r/" "$P/tests/contrat/message-composeur.eml" | base64 -w0)")"
chk "injection sans limites.json : 503, rien ne part" dit "$(signe POST /v1/injections "$corps")" " 503"
chk "route inconnue : 404 sans PHP" test "$("${crm[@]}" "$u/loghook.php/temoin-secret@client.example.test")" = '{"erreur":"introuvable"} 404'
hook() { curl -s --noproxy '*' --max-time 15 -w ' %{http_code}' -H "X-Axion-Loghook-Secret: $1" --data-binary "$(printf '{"workspace_id":"%s","source":"kumo-envoi","src_seq":1,"id_kumo":"k1","type":"rebond_dur","id_injection":"i1","jeton":null,"destinataire_empreinte":"%064d"}' "$ws" 0)" "http://127.0.0.1:$((port + 1))$2"; }
chk "log hook : mauvais secret refuse" test "$(hook faux /loghook.php)" = '{"erreur":"interdit"} 403'
chk "log hook : rebond accepte" dit "$(hook "$hmac" /loghook.php)" " 200"
chk "log hook : le CRM tire ce rebond" dit "$(signe GET /v1/evenements 'curseur=&limite=10')" '"type":"rebond_dur"'
chk "log hook : les routes du CRM n'y sont pas servies" test "$(hook "$hmac" /v1/sante)" = '{"erreur":"introuvable"} 404'
head -c 140000 /dev/zero >"$t/g1"; head -c 1500001 /dev/zero >"$t/g2"
chk "commande de plus de 131072 octets : 413" dit "$("${crm[@]}" --data-binary "@$t/g1" "$u/v1/commandes/pause")" " 413"
chk "injection de 140000 octets : atteint le PHP" test "$("${crm[@]}" --data-binary "@$t/g1" "$u/v1/injections")" = '{"erreur":"non_autorise"} 401'
chk "injection de plus de 1500000 octets : 413" dit "$("${crm[@]}" --data-binary "@$t/g2" "$u/v1/injections")" " 413"
chk "alerte de derive visible" dit "$(signe POST /v1/commandes/eteindre_temoins '{}')" " 403"
rafale="$(seq 80 | xargs -P 80 -I@@ "${crm[@]}" -o /dev/null "$u/v1/sante" | tr ' ' '\n' | sort | uniq -c)"
chk "rafale de 80 : une partie attend et passe" dit "$rafale" " 401"
chk "rafale de 80 : le reste recoit 429" dit "$rafale" " 429"
sleep 0.5
for m in "sante 200" "autre 404" "injections 503" "loghook 200"; do chk "journal : $m" grep -q "$m" "$t/journal"; done
chk "journaux : ni adresse, ni chemin libre, ni contenu, ni cle" non grep -Eq "127\.0\.0\.1|temoin-secret|example|$hmac|loghook\.php" "$t/journal" "$t/nginx.log" "$t/fpm.log"
chk "alerte sortie par php-fpm, sans adresse" grep -q 'ALERTE derive commande_interdite' "$t/fpm.log"
chk "base en 0600" test "$(stat -c %a "$t/base/p.sqlite")" = 600

# --- Le vrai installateur, isole de la machine ; root exige (sudo sans mot de passe en CI).
installation() { "${moi[@]}" env "PATH=$PATH" bash "$D/tests-installation.sh" "$t/vendor" >"$t/installation" 2>&1; }
moi=(); [[ $EUID -eq 0 ]] || moi=(sudo -n)
if "${moi[@]}" true 2>/dev/null; then
  cp -r "$P/vendor" "$t/vendor"
  chk "installation reelle isolee" installation
  tail -1 "$t/installation"; grep -A12 '^ROUGE\|REFUS' "$t/installation" || true
else manque "installation reelle : ni root, ni sudo"; fi
[[ $ko == 0 ]] || { echo "$rafale"; head -20 "$t/nginx.log" "$t/fpm.log" "$t/journal"; }
fin
