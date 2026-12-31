#!/usr/bin/env bash
# Origine des adresses générales, côté serveur — À BLANC par défaut. Joué par .github/workflows/origine-adresse.yml (arrivé par
# l'entrée standard).
#
# Lance la seule commande `crm:entreprises:origine-adresse` (réelle seulement avec CONFIRMATION=OUI ; sinon la session de base est
# en lecture seule), garde ses lignes « | libellé | nombre | » et les rend CHIFFRÉES (base64 entre deux repères) pour le certificat
# reçu, qui doit être exactement celui dont l'empreinte est écrite ici.
# N'écrit AUCUN fichier : le clair ne vit qu'en mémoire. Au moindre doute, ne rend rien, sans un mot.
#
# Reçoit : GESTE (« poser », ou « defaire » : retirer ce que cette commande a posé), CONFIRMATION (« OUI », ou vide) et CERTIFICAT.

set -u -o pipefail
umask 077
exec 4>&1 >/dev/null 2>&1

unset LD_PRELOAD LD_LIBRARY_PATH BASH_ENV OPENSSL_CONF OPENSSL_MODULES OPENSSL_ENGINES
export LC_ALL=C
EMPREINTE_CERTIFICAT="A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8"
# Taille fixe de ce qui est chiffré : la taille du fichier publié ne dit rien du résultat.
TAILLE_CLAIRE=65536

# L'entrée standard porte ce script : aucune commande ne doit la lire.
principal() {
  local certificat empreinte brut lignes motif attendu='origine à poser' reste chiffre options=() session=(-e PGOPTIONS=-cdefault_transaction_read_only=on)
  [[ "${GESTE:-}" =~ ^(poser|defaire)$ && "${CONFIRMATION:-}" =~ ^(OUI)?$ ]] || return 0
  if [ "$GESTE" = defaire ]; then
    options=(--defaire)
    attendu='origine à retirer'
  fi
  if [ "${CONFIRMATION:-}" = OUI ]; then
    options+=(--ecrire --confirmation=OUI)
    session=()
  fi

  # Le premier certificat reçu, réécrit : c'est lui qui est vérifié, et lui seul qui sert. Jugé AVANT tout passage.
  certificat=$(printf '%s\n' "${CERTIFICAT:-}" | openssl x509) || return 0
  empreinte=$(printf '%s\n' "$certificat" | openssl x509 -noout -fingerprint -sha256) || return 0
  [ "${empreinte#*=}" = "$EMPREINTE_CERTIFICAT" ] || return 0

  cd /opt/axion-crm-pro || return 0
  # `www-data`, l'utilisateur de l'application (jamais root). La durée est bornée DANS le conteneur : une connexion coupée n'y
  # arrête pas la commande. Priorité basse.
  brut=$(timeout -k 10 2400 docker compose exec -u www-data -T "${session[@]}" api \
    timeout -k 10 2100 nice -n 19 php artisan crm:entreprises:origine-adresse "${options[@]}") || return 0
  lignes=$(printf '%s\n' "$brut" | grep -E '^\|[^|@/]*\| *[0-9]+ *\|$') || return 0
  # Sans tube : « grep -q » sort dès la ligne trouvée, et `pipefail` prendrait alors un bon résultat pour un échec.
  motif=$'\n\\| '"$attendu"$' \\| *[0-9]+ *\\|\n'
  [[ $'\n'"$lignes"$'\n' =~ $motif ]] || return 0

  reste=$((TAILLE_CLAIRE - ${#lignes}))
  [ "$reste" -gt 0 ] || return 0
  chiffre=$({ printf '%s' "$lignes"; head -c "$reste" /dev/zero | tr '\0' '\n'; } |
    timeout -k 5 60 openssl cms -encrypt -binary -aes-256-gcm -outform DER -recip <(printf '%s\n' "$certificat") | base64 -w 76) || return 0
  printf '%s\n' '-----ORIGINE-DEBUT-----' "$chiffre" '-----ORIGINE-FIN-----' >&4
}

principal </dev/null
exit 0
