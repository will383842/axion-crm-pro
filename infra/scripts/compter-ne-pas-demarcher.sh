#!/usr/bin/env bash
# Comptage de la liste « à ne pas démarcher », côté serveur — LECTURE SEULE. Joué par l'action « compter » de
# .github/workflows/liaison-pose.yml (arrivé par l'entrée standard).
#
# Lance la seule commande `crm:ne-pas-demarcher:compter`, garde ses lignes de forme connue et les rend CHIFFRÉES (base64 entre deux
# repères) pour le certificat reçu, qui doit être exactement celui dont l'empreinte est écrite ici.
# N'écrit AUCUN fichier : le clair ne vit qu'en mémoire. Au moindre doute, ne rend rien, sans un mot.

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
  local certificat empreinte brut lignes forme reste chiffre
  # Le premier certificat reçu, réécrit : c'est lui qui est vérifié, et lui seul qui sert. Jugé AVANT le comptage.
  certificat=$(printf '%s\n' "${CERTIFICAT:-}" | openssl x509) || return 0
  empreinte=$(printf '%s\n' "$certificat" | openssl x509 -noout -fingerprint -sha256) || return 0
  [ "${empreinte#*=}" = "$EMPREINTE_CERTIFICAT" ] || return 0

  cd /opt/axion-crm-pro || return 0
  # `www-data`, l'utilisateur de l'application (jamais root) ; durée bornée DANS le conteneur aussi.
  brut=$(timeout -k 10 660 docker compose exec -u www-data -T -e PGOPTIONS=-cdefault_transaction_read_only=on api \
    timeout -k 10 600 php artisan crm:ne-pas-demarcher:compter) || return 0
  forme="((lignes reçues|entreprises distinctes|lignes issues d'un STOP) : [0-9]+|dernière réception : ([0-9]{4}-[0-9]{2}-[0-9]{2}|aucune))"
  lignes=$(printf '%s\n' "$brut" | grep -E "^(espace commercial|autre espace [0-9]+) : $forme\$") || return 0

  reste=$((TAILLE_CLAIRE - ${#lignes}))
  [ "$reste" -gt 0 ] || return 0
  chiffre=$({ printf '%s' "$lignes"; head -c "$reste" /dev/zero | tr '\0' '\n'; } |
    timeout -k 5 60 openssl cms -encrypt -binary -aes-256-gcm -outform DER -recip <(printf '%s\n' "$certificat") | base64 -w 76) || return 0
  printf '%s\n' '-----COMPTAGE-DEBUT-----' "$chiffre" '-----COMPTAGE-FIN-----' >&4
}

principal </dev/null
exit 0
