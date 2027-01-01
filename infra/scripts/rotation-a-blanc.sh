#!/usr/bin/env bash
# Liste de ce que la rotation hors site des sauvegardes effacerait, côté serveur — LECTURE SEULE. Joué par
# .github/workflows/rotation-sauvegardes-a-blanc.yml (arrivé par l'entrée standard).
#
# Lance `backup-postgres.sh` du serveur dans son seul mode à blanc (ROTATION_A_BLANC_SEULE=1 : ni sauvegarde, ni envoi, ni
# effacement), garde ses lignes de forme connue et les rend CHIFFRÉES (base64 entre deux repères) pour le certificat reçu, qui
# doit être exactement celui dont l'empreinte est écrite ici. N'écrit AUCUN fichier. Au moindre doute, ne rend rien, sans un mot.

set -u -o pipefail
umask 077
exec 4>&1 >/dev/null 2>&1

unset LD_PRELOAD LD_LIBRARY_PATH BASH_ENV OPENSSL_CONF OPENSSL_MODULES OPENSSL_ENGINES
export LC_ALL=C
EMPREINTE_CERTIFICAT="A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8"
# Taille fixe de ce qui est chiffré : la taille du fichier publié ne dit rien du nombre d'archives.
TAILLE_CLAIRE=262144

# L'entrée standard porte ce script : aucune commande ne doit la lire.
principal() {
  local certificat empreinte brut lignes vues reste chiffre script=/opt/axion-crm-pro/infra/scripts/backup-postgres.sh
  # Le premier certificat reçu, réécrit : c'est lui qui est vérifié, et lui seul qui sert. Jugé AVANT la lecture.
  certificat=$(printf '%s\n' "${CERTIFICAT:-}" | openssl x509) || return 0
  empreinte=$(printf '%s\n' "$certificat" | openssl x509 -noout -fingerprint -sha256) || return 0
  [ "${empreinte#*=}" = "$EMPREINTE_CERTIFICAT" ] || return 0

  # Une version d'avant ce mode l'ignorerait et lancerait une VRAIE sauvegarde : elle n'est pas lancée.
  # shellcheck disable=SC2016
  grep -qxF 'if [ "${ROTATION_A_BLANC_SEULE:-}" = "1" ]; then' "$script" || return 0
  brut=$(ROTATION_A_BLANC_SEULE=1 timeout -k 10 600 nice -n 19 bash "$script") || return 0
  lignes=$(printf '%s\n' "$brut" | sed -E 's/^\[[0-9TZ:-]+\] +//' | grep -E \
    -e '^Cutoff: garder uniquement les fichiers > [0-9]{8}T[0-9]{6}Z$' \
    -e '^[0-9]+ archive\(s\) hors-site listée\(s\)$' \
    -e '^⚠️ Sauvegarde du jour non confirmée hors site : rien n.est effacé\.$' \
    -e '^Archive mensuelle gardée : axion_crm_[0-9]+T[0-9]+Z\.sql\.gz(\.enc)? \(mois [0-9]{4}-[0-9]{2}, [0-9]+ octets\)$' \
    -e '^À BLANC — serait effacée : axion_crm_[0-9]+T[0-9]+Z\.sql\.gz(\.enc)? \(date [0-9: -]+ UTC, [0-9]+ octets\)$' \
    -e '^Rotation distante À BLANC : [0-9]+ archive\(s\) à effacer, aucune effacée, [0-9]+ gardée\(s\)\.$') || return 0
  # Sans la ligne de bilan, le passage n'est pas allé au bout ; sans aucune archive vue, la lecture a échoué.
  vues=$'\n[1-9][0-9]* archive'
  [[ $'\n'"$lignes" == *$'\nRotation distante À BLANC : '* ]] && [[ $'\n'"$lignes" =~ $vues ]] || return 0

  reste=$((TAILLE_CLAIRE - ${#lignes}))
  [ "$reste" -gt 0 ] || return 0
  chiffre=$({ printf '%s' "$lignes"; head -c "$reste" /dev/zero | tr '\0' '\n'; } |
    timeout -k 5 60 openssl cms -encrypt -binary -aes-256-gcm -outform DER -recip <(printf '%s\n' "$certificat") | base64 -w 76) || return 0
  printf '%s\n' '-----LISTE-DEBUT-----' "$chiffre" '-----LISTE-FIN-----' >&4
}

principal </dev/null
exit 0
