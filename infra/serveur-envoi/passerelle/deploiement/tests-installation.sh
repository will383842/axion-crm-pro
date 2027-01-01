#!/usr/bin/env bash
# Joue le VRAI installateur (--oui, --retour, --renouveler, --verifier) en root, avec les vrais nginx, php-fpm et nftables.conf
# COMPLET, dans des espaces de noms isoles : /etc est une copie, /opt, /run et /var/lib sont vides, le reseau et les processus
# sont separes. La machine n'est jamais modifiee. Simules : systemctl (il lit les vraies unites), apt-get et composer.
# Lance par tests-deploiement.sh : tests-installation.sh <dossier des dependances composer>. Code 0 = vert.
# shellcheck disable=SC2317  # fonctions appelees par chk, donc indirectement
set -uo pipefail
D="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; SRC="$(cd "$D/../.." && pwd)"
if [[ "${2:-}" != --isole ]]; then
  t="$(mktemp -d)"; chmod 755 "$t"; trap 'rmdir "$t"' EXIT   # tout vit dans un tmpfs, disparu avec les espaces de noms
  AXION_T="$t" unshare --mount --net --pid --fork --kill-child --mount-proc bash "${BASH_SOURCE[0]}" "$1" --isole; exit
fi
[[ $$ == 1 && -n "${AXION_T:-}" ]] || { echo "REFUS : hors des espaces de noms isoles" >&2; exit 1; }
VENDOR="$1"; t="$AXION_T"
mount -t tmpfs tmpfs "$t" && chmod 755 "$t" && mkdir "$t"/{etc,bin,etat,crm,ancien,tmp} && cp -a /etc/. "$t/etc/" && mount --bind "$t/etc" /etc || exit 1
for d in /opt /run /var/lib; do mount -t tmpfs tmpfs "$d" || exit 1; done
mkdir -p /etc/passerelle /etc/axion-envoi; mount -t tmpfs tmpfs /etc/passerelle; mount -t tmpfs tmpfs /etc/axion-envoi
ko=0; n=0
chk() { local nom="$1"; shift; n=$((n+1)); if "$@" >/dev/null 2>&1; then echo "ok   $nom"; else ko=1; echo "ROUGE $nom"; fi; }
non() { ! "$@"; }

cat >"$t/bin/env-systemd" <<'E'
#!/usr/bin/env python3
# Lit un EnvironmentFile comme systemd 255 (src/basic/env-file.c ; compare au vrai sur 257 fichiers). Sortie separee par des octets nuls.
import sys
NL, BLANC = '\n\r', ' \t\n\r'
s = open(sys.argv[1], encoding='utf-8', newline='').read()
etat, cle, val, env = 'avant', '', '', {}
def pose():
    global etat, cle, val
    env[cle.rstrip(BLANC)] = val.rstrip(BLANC) if etat == 'valeur' else val
    etat, cle, val = 'avant', '', ''
for c in s:
    if etat == 'avant':
        if c in '#;': etat = 'commentaire'
        elif c not in BLANC: etat, cle = 'cle', c
    elif etat == 'cle':
        if c in NL: etat, cle = 'avant', ''
        elif c == '=': etat = 'avant_valeur'
        else: cle += c
    elif etat in ('avant_valeur', 'valeur'):
        if c in NL: pose()
        elif c == '\\': etat = 'echappe'
        elif etat == 'avant_valeur' and c in '\'"': etat = c
        elif etat == 'valeur' or c not in BLANC: etat, val = 'valeur', val + c
    elif etat == 'echappe': etat, val = 'valeur', val + ('' if c in NL else c)
    elif etat == "'": etat, val = ('avant_valeur', val) if c == "'" else (etat, val + c)
    elif etat == '"':
        if c == '"': etat = 'avant_valeur'
        elif c == '\\': etat = '"\\'
        else: val += c
    elif etat == '"\\': etat, val = '"', val + (c if c in '"\\`$' else '' if c == '\n' else '\\' + c)
    elif etat == 'commentaire':
        if c == '\\': etat = 'commentaire_echappe'
        elif c in NL: etat = 'avant'
    elif etat == 'commentaire_echappe': etat = 'avant' if c in NL else 'commentaire'
if etat not in ('avant', 'cle') and 'comm' not in etat: pose()
sys.stdout.write(''.join(f'{k}={v}\0' for k, v in env.items()))
E
cat >"$t/bin/systemctl" <<'E'
#!/usr/bin/env bash
# systemctl d'essai : lance les vrais binaires d'apres les unites posees (ExecStart, EnvironmentFile, User, capacites, Requires).
S="$AXION_T/etat"; a=(); for x in "$@"; do [[ $x == --* ]] || a+=("$x"); done
val() { sed -n "s/^$2=//p" "/etc/systemd/system/$1"; }
actif() { [[ -s $S/$1.pid ]] && kill -0 "$(cat "$S/$1.pid")" 2>/dev/null; }
arreter() { if actif "$1"; then kill -QUIT "$(cat "$S/$1.pid")"; for _ in {1..80}; do actif "$1" || break; sleep .05; done; fi; : >"$S/$1.pid"; }
lancer() {
  local u="$1" usr f; local -a envs=() pp cmd pre
  if [[ " $(val "$u" Requires) " == *' nftables.service '* ]]; then nft list table inet filtre >/dev/null 2>&1 || return 1; fi
  usr="$(val "$u" User)"; install -d -o "${usr:-root}" "/run/$(val "$u" RuntimeDirectory)"
  read -ra pre <<<"$(val "$u" ExecStartPre)"; [[ ${#pre[@]} == 0 ]] || "${pre[@]}" || return 1
  f="$(val "$u" EnvironmentFile)"
  if [[ -n $f ]]; then env-systemd "$f" >"$S/$u.env"; mapfile -d '' -t envs <"$S/$u.env"; fi
  if [[ -n $usr ]]; then pp=(setpriv --reuid "$usr" --regid "$usr" --groups "$(getent group www-data | cut -d: -f3)" --bounding-set=-all --no-new-privs)
  else pp=(setpriv --bounding-set=-all,+net_bind_service,+setuid,+setgid,+chown,+kill --no-new-privs); fi
  eval "cmd=($(val "$u" ExecStart))"; date -u '+%a %Y-%m-%d %H:%M:%S.%6N UTC' >"$S/$u.debut"
  env -i PATH="$PATH" "${envs[@]}" "${pp[@]}" "${cmd[@]}" >>"$S/$u.log" 2>&1 </dev/null 9>&- & echo $! >"$S/$u.pid"
  sleep .4; actif "$u"
}
r=0
case "${a[0]}" in
  show) cat "$S/${a[*]: -1}.debut"; exit ;;   # -p ExecMainStartTimestamp --value, au format du vrai (--timestamp=us+utc)
  is-active) actif "${a[1]}"; exit ;;
  restart) if [[ -n ${COUPE:-} && -e $S/couper-restart ]]; then   # contient le numero du redemarrage a couper
      if [[ $(cat "$S/couper-restart") == 2 ]]; then echo 1 >"$S/couper-restart"; else rm "$S/couper-restart"; kill -TERM 0; exit 1; fi; fi
    for u in "${a[@]:1}"; do arreter "$u"; done; for u in "${a[@]:1}"; do lancer "$u" || r=1; done ;;
  disable) for u in "${a[@]:1}"; do arreter "$u"; done ;;
  reload) if [[ -s $S/couper-reload ]]; then : >"$S/couper-reload"; exit 1; fi; kill -HUP "$(cat "$S/${a[1]}.pid")" ;;
esac
exit "$r"
E
printf '#!/bin/sh\nexit 0\n' >"$t/bin/apt-get"
# composer install -d <dossier> ... : pas de reseau ici, les dependances ont ete preparees par tests-deploiement.sh.
# shellcheck disable=SC2016  # "$3" est pour le script ecrit
printf '#!/bin/sh\ncp -r "%s" "$3/vendor"\n' "$VENDOR" >"$t/bin/composer"
# mv et curl d'essai : les vrais, plus une coupure au moment voulu (signal a TOUT le groupe, comme un terminal perdu).
cat >"$t/bin/mv" <<'E'
#!/usr/bin/env bash
S="$AXION_T/etat"; /usr/bin/mv "$@" || exit
if [[ -n ${COUPE:-} && -e $S/couper-mv && ${*: -1} == "$(cat "$S/couper-mv")" ]]; then rm "$S/couper-mv"; kill -TERM 0; fi
E
# chown d'essai : le vrai ; piege arme, `etat` devient d'abord un lien vers un fichier de root (le compte du service peut le faire a tout moment).
cat >"$t/bin/chown" <<'E'
#!/usr/bin/env bash
S="$AXION_T/etat"; if [[ -e $S/piege-lien && ${*: -1} == /var/lib/axion-arret/etat ]]; then rm "$S/piege-lien"; ln -sfT "$AXION_T/fichier-root" "${@: -1}"; fi
exec /usr/bin/chown "$@"
E
cat >"$t/bin/curl" <<'E'
#!/usr/bin/env bash
S="$AXION_T/etat"; cle="$(find "$AXION_T/tmp" -name jetable.key 2>/dev/null)"
[[ " $* " == *' --cert '* || -z $cle ]] || : >"$S/cle-restante"
if [[ -n ${COUPE:-} && -e $S/couper-curl && -n $cle ]]; then sig="$(cat "$S/couper-curl")"; rm "$S/couper-curl"; kill -s "$sig" 0; fi
exec "$AXION_CURL" "$@"
E
AXION_CURL="$(command -v curl)"; export AXION_CURL
chmod 755 "$t"/bin/*; export PATH="$t/bin:$PATH:/usr/sbin:/sbin"

# --- Valeurs de documentation, et le nftables.conf du depot, entier.
A1=192.0.2; A2=198.51.100; A3=203.0.113; G="$A1.11"
printf 'IP_ENVOI=%s.10\nNOMS_ENVOI=mx1.example.test\nIP_GESTION=%s\nIP_CRM_PROD=%s.20\nIP_RESOLVEUR=%s.53\nIP_TUNNEL=%s.1\nIP_TUNNEL_ADMIN=%s.2\nPORT_WG=51820\nCLE_PUBLIQUE_ADMIN=%s=\n' \
  "$A1" "$G" "$A2" "$A1" "$A3" "$A3" "$(printf 'B%.0s' {1..43})" >/etc/axion-envoi/valeurs.env
printf 'ID=ubuntu\n' >"$t/os"; export OS_RELEASE="$t/os"
ip link set lo up; ip addr add "$G/32" dev lo
# shellcheck source=../../lib/rendu.sh
( source "$SRC/lib/rendu.sh"; charger_valeurs /etc/axion-envoi/valeurs.env; rendre "$SRC/nftables.conf" "$t/nft.conf" )

# Copie de travail : les versions fautives ne touchent jamais le depot.
W="$t/depot"; mkdir -p "$W/passerelle"; cp -r "$SRC/lib" "$W/"; cp -r "$D/.."/{bin,public,src,composer.json,composer.lock,deploiement} "$W/passerelle/"
I="$W/passerelle/deploiement/installer-passerelle.sh"; L=/opt/axion-envoi/passerelle; E=/etc/passerelle; P="$W/passerelle"
lance() { TMPDIR="$t/tmp" bash "$I" "$@" >"$t/sortie" 2>&1; rc=$?; }      # code dans $rc, sortie dans $t/sortie
# Dans son propre groupe, pour les coupures. $rc negatif : tue par le signal ; positif : sorti de lui-meme apres le signal.
lance_groupe() { rc="$(COUPE=1 TMPDIR="$t/tmp" python3 -c '
import signal, subprocess, sys
signal.signal(signal.SIGINT, signal.SIG_DFL)  # ignore d office si ces essais sont lances en arriere-plan
print(subprocess.run(sys.argv[2:], stdout=open(sys.argv[1], "w"), stderr=subprocess.STDOUT, start_new_session=True).returncode)' "$t/sortie" bash "$I" "$@")"; }
propre() { [[ -z "$(ls -A "$t/tmp")" ]]; }
fpm() { cat "$t/etat/axion-passerelle.service.pid"; }
attendu() { # attendu <nom> <code> <texte de la sortie>
  n=$((n+1)); if [[ $rc == "$2" ]] && grep -qF -- "$3" "$t/sortie"; then echo "ok   $1"; else ko=1; echo "ROUGE $1 (rc=$rc)"; grep -vE '^ok' "$t/sortie" | tail -12; fi; }
liens() { chk "$1" test "$(readlink "$L" || true) $(readlink "$L.precedente" || true)" = "$2 $3"; }
api() { curl -s --noproxy '*' --max-time 10 --cacert "$E/tls/ac.pem" "$@" "https://$G/v1/sante"; }
sans='{"erreur":"certificat_client_requis"}'; php='{"erreur":"non_autorise"}'

lance --oui; attendu "sans pare-feu : pose refusee" 1 "pare-feu absent"
nft -f "$t/nft.conf" || { echo "ROUGE nftables.conf non charge"; exit 1; }
# Avec le jeu COMPLET, « nft | grep -q » echouait une fois sur six.
eval "$(grep '^pare_feu()' "$I")"; rates=0; for _ in {1..300}; do pare_feu || rates=$((rates+1)); done
chk "pare-feu complet : reconnu 300 fois sur 300 ($rates echecs)" test "$rates" = 0
nft 'flush ruleset; table inet filtre { chain input { type filter hook input priority 0; policy accept; }; }'
chk "temoin : une politique ouverte n'est pas acceptee" non pare_feu; nft -f "$t/nft.conf"

# --- Premiere pose.
echo '<?php syntaxe fautive(' >"$t/fautif.php"; cp "$P/public/index.php" "$t/index.bon"; cp "$P/src/Stockage.php" "$t/stockage.bon"
cp "$t/fautif.php" "$P/public/index.php"
lance --oui; attendu "premiere pose cassee : arretee" 1 "ECHEC : passerelle arretee"; liens "premiere pose cassee : aucun lien" "" ""
chk "premiere pose cassee : plus rien n'ecoute" test -z "$(ss -Hltn)"
cp "$t/index.bon" "$P/public/index.php"
lance --oui; attendu "premiere pose" 0 "aucun envoi active"; v1="$(readlink "$L")"
chk "passerelle.env : 0600 root, envoi reel ferme" test "$(stat -c '%U:%G %a' "$E/passerelle.env") $(grep -c '^ENVOI_REEL_ACTIF=false$' "$E/passerelle.env")" = "root:root 600 1"
chk "php-fpm sous son compte, jamais en root" test "$(ps -C php-fpm8.3 -o user:32= | sort -u)" = axion-passerelle
lance --retour; attendu "--retour apres une premiere pose : refuse, avec la marche a suivre" 1 "systemctl disable --now"
cp "$E/client/client.pem" "$t/crm/"; mv "$E/client/client.key" "$t/crm/"      # etat normal en service : la cle est chez le CRM
pids="$(cat "$t"/etat/*.pid)"
lance --oui; attendu "relance" 0 "aucun redemarrage"; chk "relance : memes processus" test "$pids" = "$(cat "$t"/etat/*.pid)"
ws=aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa; sed -i "s|^PASSERELLE_CLES=.*|PASSERELLE_CLES='{\"$ws\":\"cle-d-essai-installation-0123456789abcdef\"}'|" "$E/passerelle.env"
systemctl restart axion-passerelle.service
lance --verifier; attendu "--verifier : requete signee acceptee" 0 "ok     requete signee acceptee"

chk "dossier temporaire efface apres chaque passage" propre
chk "cle jetable effacee avant la suite des controles" test ! -e "$t/etat/cle-restante"
chk "PASSERELLE_CLES : temoin, aucune cle ignoree" non grep -q 'ignoree' "$t/sortie"

# --- Premiere cle trop courte, seconde bonne : la passerelle ecarte la premiere et accepte la seconde.
cp -p "$E/passerelle.env" "$t/env.bon"; bonne="cle-d-essai-installation-0123456789abcdef"
cles() { sed -i "s|^PASSERELLE_CLES=.*|PASSERELLE_CLES='$1'|" "$E/passerelle.env"; systemctl restart axion-passerelle.service; lance --verifier; }
cles "{\"$ws\":{\"1\":\"courte\",\"2\":\"$bonne\"}}"
attendu "cle trop courte puis bonne (rotation) : requete signee essayee" 0 "ok     requete signee acceptee"; chk "... et la courte est signalee" grep -q '1 cle(s) ignoree(s)' "$t/sortie"
cles "{\"bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb\":\"courte\",\"$ws\":\"$bonne\"}"
attendu "espace a cle trop courte puis bon espace : requete signee essayee" 0 "ok     requete signee acceptee"
cles "{\"$ws\":\"courte\"}"; attendu "aucune bonne cle : toute requete est refusee" 0 "toute requete est refusee"
cp -p "$t/env.bon" "$E/passerelle.env"; systemctl restart axion-passerelle.service

# --- « Envoi reel » : lu dans passerelle.env, et prouve par un redemarrage posterieur. Vrai php-fpm : son titre ecrase /proc/<pid>/environ.
reel() { { grep -v ENVOI_REEL_ACTIF "$t/env.bon"; printf '%b' "$1"; } >"$E/passerelle.env"; }
chk "temoin : /proc/<pid>/environ du vrai php-fpm ne dit rien" non grep -qa ENVOI_REEL_ACTIF "/proc/$(fpm)/environ"
lance --verifier; attendu "envoi reel ferme : dit eteint" 0 "envoi reel : ETEINT"
reel 'ENVOI_REEL_ACTIF=true\n'; lance --verifier; attendu "allume sans redemarrage : refuse" 1 "DEFAUT passerelle.env modifie, redemarrage a faire"
chk "... et n'annonce ni allume ni eteint" non grep -Eq 'ALLUME|ETEINT' "$t/sortie"
systemctl restart axion-passerelle.service; lance --verifier; attendu "allume puis redemarre : dit allume" 0 "envoi reel : ALLUME"
chk "allume sans PASSERELLE_KUMO_URL : signale" grep -q 'PASSERELLE_KUMO_URL est vide' "$t/sortie"
# Ce que systemd a VRAIMENT donne au service, compare a ce que dit --verifier : le meme etat, ou un refus qui n'annonce rien.
dit() { # dit <ALLUME|ETEINT|refus> <lignes>
  reel "$2"; systemctl restart axion-passerelle.service; lance --verifier
  local vrai=ETEINT; ! grep -qzx 'ENVOI_REEL_ACTIF=true' "$t/etat/axion-passerelle.service.env" || vrai=ALLUME
  if [[ $1 == refus ]]; then attendu "refuse : $2" 1 "a reecrire"; chk "... n'annonce rien (en vrai : $vrai)" non grep -Eq 'ALLUME|ETEINT' "$t/sortie"
  else attendu "$1 : $2" 0 "envoi reel : $1"; chk "... et c'est vrai" test "$vrai" = "$1"; fi
}
V=ENVOI_REEL_ACTIF
dit ALLUME "$V='true'\n"; dit ALLUME "$V=\"true\"\n"; dit ETEINT "$V='false'\n"; dit ETEINT "# $V=true\n$V=false\n"
dit refus "$V = true\n"; dit refus "$V= true\n"; dit refus "$V=true\n$V = false\n"; dit refus "AUTRE='{\"a\":1}\n$V=true\n"   # verdict du 25/12, 16:44
dit refus "$V=false\n$V=true\n"; dit refus "$V=true \n"; dit refus " $V=true\n"; dit refus "$V=TRUE\n"; dit refus "$V=1\n"; dit refus "$V=\n"; dit refus ""
dit refus "AUTRE=x\\\\\n$V=true\n"; dit refus "$V=true\n# note\\\\\n"; dit refus "$V=true\r\n"; dit refus "$V=true\n# note\r$V=false\n"; dit refus "AUTRE=\"x\n$V=true\n"; dit refus "AUTRE='x' 'y\n$V=true\n"
dit ALLUME "AUTRE=l'an \"2\"\nAUTRE2=\"{\\\\\"a\\\\\":1}\"\n$V=true\n"
reel "$V = true\n"; lance --verifier; chk "le numero de la ligne fautive est dit" grep -q "ligne(s) $(grep -n "^$V = " "$E/passerelle.env" | cut -d: -f1) a reecrire" "$t/sortie"
chk "... sans jamais afficher le contenu du fichier" non grep -q 'cle-d-essai' "$t/sortie"
avant="$(fpm)"; for m in --oui --retour; do lance "$m"; attendu "$m : passerelle.env a reecrire, refuse avant tout" 1 "rien n'est touche"; done; chk "... service non touche" test "$avant" = "$(fpm)"
cp -p "$t/env.bon" "$E/passerelle.env"; lance --verifier; attendu "fichier remplace par une copie datee d'avant : redemarrage exige" 1 "redemarrage a faire"
systemctl restart axion-passerelle.service

# --- Ce que --verifier doit voir : un autre serveur sur l'adresse, une ecoute en trop.
# shellcheck source=pki.sh
cp -a "$E/tls" "$t/tls.bon"; rm "$E/tls/serveur.key"; ( source "$D/pki.sh"; pki_cert "$E" serveur "$G" )
lance --verifier; attendu "--verifier : cle servie differente de celle du disque" 1 "DEFAUT avec certificat, sans signature"
cp -a "$t/tls.bon/." "$E/tls/"
printf 'pid %s/n.pid;\nevents {}\nhttp { access_log off; server { listen 127.0.0.1:9099; } }\n' "$t" >"$t/trop.conf"; mkdir -p /var/lib/nginx; nginx -e stderr -c "$t/trop.conf" 2>/dev/null
lance --verifier; attendu "--verifier : ecoute de nginx en trop" 1 "DEFAUT nginx n'ecoute que"
nginx -e stderr -c "$t/trop.conf" -s stop 2>/dev/null; sleep .3
lance --verifier; attendu "--verifier : de nouveau sain" 0 "ok     requete signee acceptee"

# --- Coupures. Signal a tout le groupe pendant que la cle jetable existe : sortie propre, rien ne reste.
for s in HUP:129 INT:130 TERM:143; do
  echo "${s%:*}" >"$t/etat/couper-curl"; lance_groupe --verifier
  chk "${s%:*} pendant le controle : sortie ${s#*:}, dossier temporaire efface" eval "[[ $rc == ${s#*:} && ! -e $t/etat/couper-curl ]] && propre"
done

# --- Mises a jour, sans la cle du CRM sur le serveur.
cp "$t/fautif.php" "$P/public/index.php"
lance --oui; attendu "index.php casse : annule" 1 "retour a la version d'avant"; liens "index.php casse : liens d'avant" "$v1" ""
cp "$t/index.bon" "$P/public/index.php"; cp "$t/fautif.php" "$P/src/Stockage.php"
lance --oui; attendu "classe cassee, vue par la requete signee : annule" 1 "retour a la version d'avant"; liens "classe cassee : liens d'avant" "$v1" ""
lance --verifier; attendu "la version d'avant sert toujours" 0 "ok     requete signee acceptee"; cp "$t/stockage.bon" "$P/src/Stockage.php"

# --- Echeances : elles avertissent, elles n'annulent rien.
expirer() { openssl req -new -key "$E/tls/serveur.key" -subj /CN=essai | openssl x509 -req -CA "$E/tls/ac.pem" -CAkey "$E/ac/ac.key" -days "$1" \
  -extfile <(printf 'subjectAltName=IP:%s\nextendedKeyUsage=serverAuth\n' "$G") -out "$E/tls/serveur.pem" 2>/dev/null; }
expirer 10; echo '// v2' >>"$P/src/Kumo.php"
lance --oui; attendu "mise a jour avec un certificat a 10 jours : passe et avertit" 0 "expire dans moins de 30 jours"; v2="$(readlink "$L")"; liens "mise a jour : precedente gardee" "$v2" "$v1"
expirer -1; systemctl disable axion-passerelle.service axion-passerelle-web.service
lance --verifier; chk "service arrete : ni allume, ni eteint" non grep -Eq 'ALLUME|ETEINT' "$t/sortie"
lance --oui; attendu "certificat expire et services arretes : relances, rien n'est annule" 0 "EXPIRE"; liens "reparation : liens intacts" "$v2" "$v1"
lance --verifier; attendu "--verifier : code 1 si un certificat est expire" 1 "EXPIRE"
cp "$E/tls/serveur.key" "$t/ks"
lance --renouveler serveur; attendu "--renouveler serveur" 0 "ok     requete signee acceptee"; chk "--renouveler serveur : meme cle" cmp -s "$t/ks" "$E/tls/serveur.key"

# --- Retour.
lance --retour; attendu "--retour" 0 "version precedente en place"; liens "--retour : liens echanges" "$v1" "$v2"
cp "$t/fautif.php" "$v2/public/index.php"
lance --retour; attendu "--retour vers une version cassee : garde l'actuelle" 1 "retour a l'actuelle"; liens "--retour casse : les deux versions restent retrouvables" "$v1" "$v2"
lance --verifier; attendu "--retour casse : l'actuelle sert" 0 "ok     requete signee acceptee"
cp "$t/index.bon" "$v2/public/index.php"
lance --retour; attendu "--retour de nouveau possible" 0 "version precedente en place"

# --- Bascule coupee : a chaque instant, l'etat d'avant se retrouve et rien n'est dit « en place » sans redemarrage.
sain() { lance --verifier; attendu "$1" 0 "ok     requete signee acceptee"; }
[[ $(readlink "$L") == "$v2" ]] || echo "ROUGE point de depart des coupures"; echo '// v3' >>"$P/src/Kumo.php"
for ou in "mv $L" "mv $L.precedente" restart; do
  rm -f "$t"/etat/couper-*
  if [[ $ou == restart ]]; then echo 1 >"$t/etat/couper-restart"; else echo "${ou#mv }" >"$t/etat/couper-mv"; fi
  avant="$(fpm)"; lance_groupe --oui; chk "coupure ($ou) : temoin, passage coupe avant le redemarrage" test "$rc" = 143 -a "$avant" = "$(fpm)"
  lance --verifier; attendu "coupure ($ou) : --verifier la signale" 1 "bascule interrompue"
  lance --retour; attendu "coupure ($ou) : --retour remet la version d'avant" 0 "bascule interrompue annulee"; liens "coupure ($ou) : liens d'avant, tous les deux" "$v2" "$v1"
  chk "coupure ($ou) : php-fpm redemarre" test "$avant" != "$(fpm)"; sain "coupure ($ou) : de nouveau sain"
done
echo 1 >"$t/etat/couper-restart"; lance_groupe --oui; lance --oui; attendu "coupure puis relance : mise a jour menee au bout" 0 "aucun envoi active"
v3="$(readlink "$L")"; liens "coupure puis relance : la version d'avant reste la precedente" "$v3" "$v2"; chk "coupure puis relance : version neuve" test "$v3" != "$v2"
echo 1 >"$t/etat/couper-restart"; lance_groupe --retour; avant="$(fpm)"
lance --oui; attendu "retour coupe, puis meme version relancee : redemarree" 0 "relance"; chk "... php-fpm redemarre" test "$avant" != "$(fpm)"; liens "... liens d'avant" "$v3" "$v2"
sain "apres les coupures : sain"
# Version cassee, puis coupure pendant le retour automatique : les liens d'avant sont ceux du debut, pas ceux de la version cassee.
cp "$t/fautif.php" "$P/public/index.php"; echo 2 >"$t/etat/couper-restart"; lance_groupe --oui; cp "$t/index.bon" "$P/public/index.php"
chk "coupure pendant le retour automatique : temoin" test "$rc" = 143 -a ! -e "$t/etat/couper-restart"
lance --retour; attendu "... --retour remet la version d'avant" 0 "bascule interrompue annulee"; liens "... liens d'avant" "$v3" "$v2"
# Temoin illisible (coupure de courant) : tout est refuse, rien n'est touche.
T=/opt/axion-envoi/passerelle-versions/.bascule; avant="$(fpm)"
for c in '' "$v3\n" "$v3\n$v2\n$v1\n" "/absente\n$v2\n" "${v3%/*}/absente\n$v2\n" "\n$v2\n"; do printf '%b' "$c" >"$T"
  for m in --retour --oui; do lance "$m"; attendu "temoin illisible (${c:-vide}), $m : refuse" 1 "temoin de bascule illisible"; liens "... liens intacts" "$v3" "$v2"; done
done
chk "... rien n'a redemarre, temoin garde" test "$avant" = "$(fpm)" -a -e "$T"
printf '%s\n' "$v3" "$v2" >"$T"
exec 8>/run/axion-passerelle-installation.lock; flock 8; lance --verifier; attendu "--verifier pendant un --oui : ne parle pas d'interruption" 1 "un autre passage est en cours"
chk "... ni defaut" non grep -q 'interrompue' "$t/sortie"; rm "$T"
lance --oui; attendu "deux passages a la fois : le second est refuse" 1 "un autre passage est en cours"; exec 8>&-
chk "dossier temporaire toujours efface" propre

# --- Client, puis AC changee par un passage coupe avant le rechargement de nginx.
crm=(--cert "$t/crm/client.pem" --key "$t/crm/client.key")
chk "certificat du CRM accepte" test "$(api "${crm[@]}")" = "$php"
lance --renouveler client; attendu "--renouveler client" 0 "la cle du CRM est encore ici"
chk "nouveau certificat client accepte" test "$(api --cert "$E/client/client.pem" --key "$E/client/client.key")" = "$php"
mv "$E/ac" "$E/tls" "$E/client" "$t/ancien/"; echo 1 >"$t/etat/couper-reload"
lance --oui; chk "temoin : passage coupe avant le rechargement" test "$rc" != 0 -a ! -s "$t/etat/couper-reload"
chk "temoin : nginx sert encore l'ancienne AC" test "$(curl -s --insecure --noproxy '*' "${crm[@]}" "https://$G/v1/sante")" = "$php"
lance --oui; attendu "nouvelle AC : la relance recharge nginx" 0 "aucun redemarrage"
chk "ancienne AC refusee apres la relance" test "$(api "${crm[@]}")" = "$sans"

# --- « Tout arreter » : etat lisible par KumoMTA, ou signale ; jamais cree ici.
Z=/var/lib/axion-arret/etat
lance --verifier; attendu "etat « tout arreter » absent : dit, sans bloquer la pose" 0 "tout reste arrete"; chk "... et jamais cree" test ! -e "$Z"
printf 'axion-arret 1\nfin 0\n' >"$Z"; chmod 600 "$Z"; lance --verifier; attendu "--verifier voit un etat illisible par KumoMTA" 1 "DEFAUT droits $Z"
lance --oui; attendu "--oui rend les droits de l'etat" 0 "ok     droits $Z"; chk "... contenu intact" test "$(cat "$Z")" = "$(printf 'axion-arret 1\nfin 0')"
echo x >"$t/fichier-root"; chmod 600 "$t/fichier-root"; : >"$t/etat/piege-lien"; lance --oui; attendu "etat remplace par un lien pendant la pose : refuse" 1 "droits de $Z"
chk "... le fichier vise garde son proprietaire et ses droits" test "$(stat -c '%U %a' "$t/fichier-root")" = "root 600"
unlink "$Z"; printf 'axion-arret 1\nfin 0\n' >"$Z"; lance --oui; attendu "... et la pose suivante repare" 0 "ok     droits $Z"

# --- Droits, pare-feu.
chmod 644 "$E/passerelle.env"; lance --verifier; attendu "--verifier voit passerelle.env lisible par tous" 1 "DEFAUT droits $E/passerelle.env"; chmod 600 "$E/passerelle.env"
nft flush ruleset; lance --verifier; attendu "--verifier voit le pare-feu absent" 1 "DEFAUT pare-feu charge"
chk "nginx ne demarre pas sans pare-feu" non systemctl restart axion-passerelle-web.service
echo "--- installation reelle isolee : $n verifications, $([[ $ko = 0 ]] && echo VERT || echo ROUGE)"
exit "$ko"
