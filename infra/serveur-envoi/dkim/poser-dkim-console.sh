#!/usr/bin/env bash
# EM-14 : pose pour KumoMTA les deux cles DKIM d'un domaine creees a la demande de la console (passerelle, 0600).
# A lancer en root, APRES publication des deux enregistrements DNS. N'ecrase jamais rien, n'affiche jamais une cle privee.
#   poser-dkim-console.sh --domaine D          a blanc : controle et affiche les deux TXT publics
#   poser-dkim-console.sh --domaine D --oui    pose les cles (0640, groupe axion-dkim, seul moyen pour KumoMTA de les lire)
# Rotation ensuite : generer-dkim.sh --rotation (le secours devient principal).
set -euo pipefail
set +x
umask 077

SRC=/var/lib/passerelle/dkim; REP=/etc/axion-envoi/dkim; GRP=axion-dkim; COMPTE=axion-passerelle; DOM=""; OUI=0
while [[ $# -gt 0 ]]; do
  case "$1" in
    --domaine) DOM="${2:-}"; shift 2 ;;
    --oui) OUI=1; shift ;;
    --source) SRC="${2:-}"; shift 2 ;;          # les quatre options suivantes : essais seulement
    --repertoire) REP="${2:-}"; shift 2 ;;
    --groupe) GRP="${2:-}"; shift 2 ;;
    --compte) COMPTE="${2:-}"; shift 2 ;;
    *) echo "argument inconnu : $1" >&2; exit 2 ;;
  esac
done
refus() { echo "REFUS : $*" >&2; exit 1; }
[[ ${#DOM} -le 253 && "$DOM" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$ ]] || { echo "domaine invalide" >&2; exit 2; }
getent group -- "$GRP" >/dev/null || refus "groupe $GRP absent (RUNBOOK, « DKIM (K5) »)"

# Le dossier source appartient au compte de la passerelle : tout y est lu AVEC ce compte, jamais en root. Un lien pose la
# par une passerelle compromise ne peut donc rien faire lire de plus. Un tube nomme y ferait attendre sans fin : lecture bornee,
# par un `timeout` lance en root (hors de portee du compte de la passerelle, qui ne peut pas l'arreter).
DELAI=5
lire() { if [[ "$(id -un)" == "$COMPTE" ]]; then timeout -k 1 "$DELAI" cat -- "$SRC/$DOM/$1"; else timeout -k 1 "$DELAI" runuser -u "$COMPTE" -- cat -- "$SRC/$DOM/$1"; fi 2>/dev/null; }

tmpd="$(mktemp -d)"; POSE=""
trap 'rm -rf -- "${tmpd:?}"; [[ -z "$POSE" ]] || rm -rf -- "${POSE:?}"' EXIT
for role in principal secours; do
  s="$(lire "$role")" || refus "cle « $role » absente ou illisible : la creer d'abord dans la console"
  [[ "$s" =~ ^[a-z0-9]([a-z0-9-]{0,30}[a-z0-9])?$ ]] || refus "selecteur « $role » invalide"
  lire "$s.pem" >"$tmpd/$s.pem" || refus "cle « $role » incomplete : refaire la demande dans la console"
  [[ "$(openssl rsa -in "$tmpd/$s.pem" -noout -text 2>/dev/null | head -1)" == *"2048 bit"* ]] || refus "cle « $role » illisible ou pas RSA 2048"
  pub="$(openssl rsa -in "$tmpd/$s.pem" -pubout -outform DER 2>/dev/null | base64 -w0)"
  v="v=DKIM1; k=rsa; p=$pub"; txt=""
  while [[ -n "$v" ]]; do txt+="\"${v:0:255}\" "; v="${v:255}"; done
  printf '%s._domainkey.%s. IN TXT %s\n' "$s" "$DOM" "${txt% }" | tee "$tmpd/$s._domainkey.txt"
  printf '%s\n' "$s" >"$tmpd/$role"
done
[[ "$(<"$tmpd/principal")" != "$(<"$tmpd/secours")" ]] || refus "le secours doit differer du principal"

[[ ! -L "$REP" && ! -L "$REP/$DOM" ]] || refus "lien symbolique a la place d'un dossier de cles"
if [[ -e "$REP/$DOM" ]]; then
  for f in "$tmpd"/*; do cmp -s "$f" "$REP/$DOM/${f##*/}" || refus "$REP/$DOM existe avec d'autres cles : rien n'est ecrase (rotation : generer-dkim.sh --rotation)"; done
  echo "deja pose : rien a faire"; exit 0
fi
[[ $OUI == 1 ]] || { echo "a blanc : rien n'est pose (verifier que les deux TXT sont publies, puis ajouter --oui)"; exit 0; }

[[ -d "$(dirname -- "$REP")" ]] || refus "dossier parent absent : $(dirname -- "$REP")"
if [[ ! -e "$REP" ]]; then mkdir -- "$REP"; chgrp -- "$GRP" "$REP"; chmod 0750 "$REP"; fi
if [[ ! -f "$REP/.axion-dkim" ]]; then
  [[ -z "$(ls -A -- "$REP")" ]] || refus "$REP n'est pas gere par generer-dkim.sh"
  printf 'dossier gere par generer-dkim.sh\n' >"$REP/.axion-dkim"; chmod 0644 "$REP/.axion-dkim"
fi
# Tout est prepare a cote puis pose d'un coup : KumoMTA ne voit jamais un domaine a moitie ecrit.
POSE="$(mktemp -d "$REP/.pose.XXXXXX")"
cp -- "$tmpd"/* "$POSE/"
chgrp -R -- "$GRP" "$POSE"; chmod 0644 "$POSE"/*; chmod 0640 "$POSE"/*.pem; chmod 0750 "$POSE"
mv -T -n -- "$POSE" "$REP/$DOM"
[[ ! -e "$POSE" ]] || refus "$REP/$DOM vient d'apparaitre : rien n'est ecrase"
POSE=""
echo "pose : $REP/$DOM (0640, groupe $GRP). Dans la console, dans cet ordre : page « Feu vert », marquer fait le point « Cles DKIM » ; nouvel essai a blanc ; nouveau feu vert."
