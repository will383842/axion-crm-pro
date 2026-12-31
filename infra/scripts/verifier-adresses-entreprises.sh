#!/usr/bin/env bash
# Vérification des adresses des entreprises, côté serveur. Joué par .github/workflows/verifier-adresses-entreprises.yml (arrivé
# par l'entrée standard).
#
# Lance la seule commande `crm:emails:verifier` sur les entreprises, adresses jamais vérifiées (DNS seulement, aucun message),
# garde ses lignes « | libellé | nombre | » et les rend CHIFFRÉES (base64 entre deux repères) pour le certificat reçu, qui doit
# être exactement celui dont l'empreinte est écrite ici. N'écrit AUCUN fichier : le clair ne vit qu'en mémoire. Au moindre
# doute, ne rend rien, sans un mot (ce qu'un passage réel a déjà vérifié reste acquis : relancer reprend).
#
# Reçoit : CONFIRMATION (« OUI » = réel, sinon à blanc), DUREE (minutes) et CERTIFICAT.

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
  local certificat empreinte brut lignes motif reste chiffre secondes options=()
  [[ "${DUREE:-}" =~ ^[1-9][0-9]{0,2}$ ]] || return 0
  secondes=$((DUREE * 60))
  [ "${CONFIRMATION:-}" = OUI ] || options=(--dry-run)

  # Le premier certificat reçu, réécrit : c'est lui qui est vérifié, et lui seul qui sert. Jugé AVANT tout lancement.
  certificat=$(printf '%s\n' "${CERTIFICAT:-}" | openssl x509) || return 0
  empreinte=$(printf '%s\n' "$certificat" | openssl x509 -noout -fingerprint -sha256) || return 0
  [ "${empreinte#*=}" = "$EMPREINTE_CERTIFICAT" ] || return 0

  cd /opt/axion-crm-pro || return 0
  # `www-data`, l'utilisateur de l'application (jamais root). La commande s'arrête d'elle-même à la fin d'un lot passé la
  # durée ; une adresse dite invalide par le DNS est redemandée après 30 jours. Allure modérée (DNS, pause entre deux lots) :
  # la vérification des sites peut tourner en même temps. `timeout` n'est qu'un filet, DANS le conteneur. Le marqueur permet
  # à l'atelier annulé de l'arrêter.
  brut=$(timeout -k 10 $((secondes + 900)) docker compose exec -u www-data -T -e LANCEMENT_ATELIER=verifier-adresses api \
    timeout -k 30 $((secondes + 600)) nice -n 19 php artisan crm:emails:verifier --source=entreprises \
    --seulement-jamais-verifies --revoir-invalides --pause-ms=1000 --dns-debit=50 --dns-parallele=16 "--duree-max=$secondes" "${options[@]}") || return 0
  lignes=$(printf '%s\n' "$brut" | grep -E '^\|[^|@/]*\| *[0-9]+ *\|$') || return 0
  # Sans tube : sous `pipefail`, « grep -q » peut faire prendre un bon résultat pour un échec.
  motif=$'\n\\| termine +\\| *[01] *\\|\n'
  [[ $'\n'"$lignes"$'\n' =~ $motif ]] || return 0

  reste=$((TAILLE_CLAIRE - ${#lignes}))
  [ "$reste" -gt 0 ] || return 0
  chiffre=$({ printf '%s' "$lignes"; head -c "$reste" /dev/zero | tr '\0' '\n'; } |
    timeout -k 5 60 openssl cms -encrypt -binary -aes-256-gcm -outform DER -recip <(printf '%s\n' "$certificat") | base64 -w 76) || return 0
  printf '%s\n' '-----VERIFICATION-DEBUT-----' "$chiffre" '-----VERIFICATION-FIN-----' >&4
}

principal </dev/null
exit 0
