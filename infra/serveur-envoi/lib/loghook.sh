#!/usr/bin/env bash
# Bibliotheque du relais du log hook (K7-D5) : l'installateur ET les tests sourcent ce fichier.
# A sourcer ; ne rien executer a la source. AUCUNE fonction n'affiche le contenu d'un secret.

# Le secret tel que le lisent le relais et le hook Lua : seuls les blancs de FIN sont retires.
_secret_lu() { local s; s="$(tr -d '\0' <"$1")"; printf '%s' "${s%"${s##*[![:space:]]}"}"; }

secret_valide() ( # secret_valide <fichier> : dans un sous-shell, trace coupee (bash -x afficherait le secret)
  set +x; LC_ALL=C
  s="$(_secret_lu "$1")" || return 1
  [[ ${#s} -ge 32 && "$s" != [[:space:]]* && "$s" != *[!\ -~]* ]]
)

secrets_egaux() ( set +x; [[ "$(_secret_lu "$1")" == "$(_secret_lu "$2")" ]] )

# Code 0 si les secrets poses a la main sont utilisables ; sinon nomme les FICHIERS fautifs, jamais leur contenu.
verifier_secrets_loghook() { # verifier_secrets_loghook [racine]   (racine : tests seulement)
  local r="${1:-}" ko=0 f
  local lua="$r/etc/axion-envoi/loghook/relais.secret" relais="$r/etc/axion-loghook/relais.secret"
  local sortie="$r/etc/axion-loghook/passerelle.secret" passerelle="$r/etc/passerelle/loghook.secret"
  for f in "$lua" "$relais" "$sortie"; do
    if [[ ! -s $f ]]; then echo "secret absent : $f (voir loghook/INSTALLATION.md)" >&2; ko=1
    elif ! secret_valide "$f"; then echo "secret invalide : $f (32 caracteres ASCII au moins, sans blanc au debut)" >&2; ko=1; fi
  done
  [[ $ko == 0 ]] || return 1
  secrets_egaux "$lua" "$relais" || { echo "secrets DIFFERENTS : $lua et $relais doivent etre identiques" >&2; ko=1; }
  # Copie de la passerelle : comparee si elle est a sa place par defaut (elle peut etre ailleurs, PASSERELLE_LOGHOOK_SECRET_FICHIER).
  if [[ -e $passerelle ]] && ! secrets_egaux "$sortie" "$passerelle"; then
    echo "secrets DIFFERENTS : $sortie et $passerelle doivent etre identiques" >&2; ko=1
  fi
  return "$ko"
}

# Attend que le relais REPONDE (systemctl rend la main sans attendre). Code 1 s'il reste muet. Une sonde degradee (503)
# est signalee sans arreter : le relais ecoute, et une file en retard ne doit pas bloquer une mise a jour.
attendre_relais() { # attendre_relais [url] [secondes]
  python3 - "${1:-http://127.0.0.1:2580/sante}" "${2:-20}" <<'PY'
import json, sys, time, urllib.error, urllib.request
url, fin = sys.argv[1], time.monotonic() + float(sys.argv[2])
ouvrir = urllib.request.build_opener(urllib.request.ProxyHandler({})).open
while True:
    try:
        try:
            r = ouvrir(url, timeout=2)
        except urllib.error.HTTPError as e:
            r = e
        statut = json.loads(r.read(4096)).get("statut")  # un autre service sur ce port ne compte pas
        if statut in ("ok", "degrade"):
            print("relais du log hook : " + statut)
            if statut != "ok":
                print("AVERTISSEMENT : sonde du relais degradee (voir loghook/INSTALLATION.md)", file=sys.stderr)
            sys.exit(0)
    except (OSError, ValueError, AttributeError):
        pass
    if time.monotonic() >= fin:
        sys.exit(1)
    time.sleep(0.5)
PY
}
