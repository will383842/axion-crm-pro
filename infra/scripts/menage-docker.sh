#!/usr/bin/env bash
# ============================================================================
# Ménage Docker du serveur — rejouable.
# ============================================================================
# Ne touche QU'AU cache de construction (en gardant une réserve récente) et aux
# images sans étiquette ET sans conteneur. Rien d'autre : ni données, ni
# conteneurs, ni images étiquetées. Garde : backend/tests/Feature/Infra/MenageDockerTest.php
#
# MENAGE_A_BLANC=1 : mesure la place libre et ne nettoie rien.
# Journal en liste FERMÉE de lignes (il finit dans un journal public) : les
# sorties de Docker sont jetées. Code 1 si un nettoyage a échoué.
#
# Joué après une mise en ligne réussie (deploy-direct-ssh.yml) et chaque semaine
# (menage-docker.yml). Prend le verrou de mise en ligne : jamais pendant elle.
# ============================================================================

set -u -o pipefail

# Cache récent gardé pour que la construction suivante reste rapide.
RESERVE=2GB

dire() { printf 'ménage : %s\n' "$1"; }

# Place libre du disque, en Mo.
place_libre() { df -Pm / | awk 'NR == 2 { print $4 }'; }

principal() {
  local aide option='' echec=0
  cd "$(dirname "${BASH_SOURCE[0]}")/../.." || return 1

  # Le même verrou que la mise en ligne (arret-propre-files.sh).
  exec 9>.git/axion-mise-en-ligne.lock || return 1
  if ! flock -n 9; then
    dire "reporté (mise en ligne en cours)"
    return 0
  fi

  dire "place libre avant : $(place_libre) Mo"
  if [ "${MENAGE_A_BLANC:-}" = "1" ]; then
    dire "à blanc, rien effacé"
    return 0
  fi

  # Le nom de l'option de réserve dépend de la version de Docker : on la cherche
  # dans l'aide. Sans option reconnue, le cache n'est PAS touché (un nettoyage
  # sans réserve effacerait tout).
  aide=$(timeout 30 docker builder prune --help 2>/dev/null)
  case "$aide" in
    *'--reserved-space '*) option=--reserved-space ;;
    *'--keep-storage '*) option=--keep-storage ;;
  esac
  if [ -n "$option" ]; then
    timeout -k 10 200 docker builder prune --force "$option" "$RESERVE" >/dev/null 2>&1 || echec=1
  else
    dire "cache non nettoyé (option de réserve inconnue)"
  fi

  # Sans autre option, seules les images sans étiquette et sans conteneur partent.
  timeout -k 10 60 docker image prune --force >/dev/null 2>&1 || echec=1

  [ "$echec" = 0 ] || dire "nettoyage incomplet"
  dire "place libre après : $(place_libre) Mo"
  return "$echec"
}

principal </dev/null
exit
