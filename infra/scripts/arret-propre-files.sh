#!/usr/bin/env bash
# Arrêt propre d'Horizon et du planificateur AVANT une mise en ligne, pendant que `api` et `app` servent encore.
#
# Se CHARGE (`. arret-propre-files.sh`) dans le script distant des deux workflows de déploiement :
#   arreter_files_avant_maj <conteneur-horizon> <conteneur-planificateur>
#   docker compose up -d --build --force-recreate …
#   desarmer_relance_files
#
# Pourquoi pas un `stop_grace_period` : dans le même `up`, l'API recréée attendrait Horizon, jusqu'à 15 min 30 (#1168).
#
# - HORIZON reçoit SIGTERM : il ne prend plus rien et finit ses travaux. Il s'arrête de lui-même à sa borne (900 s, le plus
#   long `timeout` de config/horizon.php) ; Docker le tue à 930 s. Délai dépassé = travail coupé, c'est DIT et le déploiement
#   CONTINUE : la file rend le travail 31 min après son début (`retry_after`), s'il lui reste un essai.
# - LE PLANIFICATEUR (`schedule:work`, PID 1) IGNORE SIGTERM : `docker stop` attendrait tout le délai, en lançant encore des
#   tâches, puis tuerait net. On le GÈLE (SIGSTOP : plus aucune tâche lancée, celles en cours continuent), on attend leur fin,
#   puis on l'arrête. Il passe en second : une tâche dont l'heure tombe pendant son arrêt n'est pas rattrapée.
# - QUOI QU'IL ARRIVE entre l'arrêt et la fin du `up` (échec, connexion perdue), les deux sont relancés à la sortie.
#   Limite : un serveur qui redémarre, ou un script tué par SIGKILL, dans cette fenêtre.
#
# Le journal d'un dépôt public est public : on n'affiche que des nombres, jamais la ligne de commande d'une tâche.

: "${APF_HORIZON_MAX:=930}"
: "${APF_HORIZON_BORNE:=900}"
: "${APF_PLANIFICATEUR_MAX:=300}"
: "${APF_PAS:=2}"

apf_lire() { docker container inspect -f "{{.State.$2}}" "$1" 2>/dev/null </dev/null || true; }
apf_tourne() { case "$(apf_lire "$1" Status)" in running | restarting | paused) return 0 ;; *) return 1 ;; esac; }

apf_a_arreter() { # <libellé> <conteneur>
  local etat
  etat="$(apf_lire "$2" Status)"
  if [ -z "$etat" ]; then echo "$1 : absent, rien à arrêter"; return 1; fi
  if ! apf_tourne "$2"; then echo "$1 : déjà arrêté ($etat)"; return 1; fi
}

# `timeout` : borne dure, même si le démon Docker ne répond plus.
apf_stop() { timeout "$(($2 + 60))" docker stop -t "$2" "$1" >/dev/null 2>&1 </dev/null || true; }

# Incident du 2026-08-23 : un conteneur qui refuse de s'arrêter fait échouer `up` APRÈS le retrait de l'API. On le retire
# donc de force, en dernier recours ; s'il résiste encore, on s'arrête ICI, l'API n'ayant pas été touchée.
apf_exiger_arrete() { # <libellé> <conteneur>
  apf_tourne "$2" || return 0
  echo "::warning::$1 : ne répond pas à l'arrêt, retrait forcé"
  timeout 60 docker rm -f "$2" >/dev/null 2>&1 </dev/null || true
  apf_tourne "$2" || return 0
  echo "::error::$1 : impossible à retirer. Déploiement arrêté avant de toucher à l'API."
  return 1
}

apf_arreter_horizon() {
  local debut=$SECONDS duree
  apf_a_arreter Horizon "$1" || return 0
  echo "Horizon : arrêt demandé, il finit ses travaux en cours (${APF_HORIZON_MAX} s au plus)"
  apf_stop "$1" "$APF_HORIZON_MAX"
  duree=$((SECONDS - debut))
  apf_exiger_arrete Horizon "$1" || return 1
  if [ "$(apf_lire "$1" ExitCode)" = 137 ]; then
    echo "::warning::Horizon : arrêté de force après ${duree} s, un travail a pu être coupé (repris par la file s'il lui reste un essai)"
  elif [ "$duree" -ge "$APF_HORIZON_BORNE" ]; then
    echo "::warning::Horizon : arrêté à sa propre limite après ${duree} s, un travail plus long a pu être coupé"
  else
    echo "Horizon : arrêté proprement en ${duree} s"
  fi
}

# Processus du conteneur, hors PID 1 et hors processus déjà finis (Z : le PID 1 gelé ne les ramasse plus).
apf_taches() {
  local pid
  pid="$(apf_lire "$1" Pid)"
  docker top "$1" -eo pid,stat,args 2>/dev/null </dev/null | awk -v p="$pid" 'NR > 1 && $1 != p && $2 !~ /^Z/ { n++ } END { print (NR ? n + 0 : "illisible") }' || true
}

apf_arreter_planificateur() {
  local debut=$SECONDS reste
  apf_a_arreter Planificateur "$1" || return 0
  docker kill -s STOP "$1" >/dev/null 2>&1 </dev/null || echo "::warning::Planificateur : gel impossible, attente d'un moment sans tâche"
  while reste="$(apf_taches "$1")"; [ "$reste" != 0 ] && apf_tourne "$1"; do
    if [ $((SECONDS - debut)) -ge "$APF_PLANIFICATEUR_MAX" ]; then
      echo "::warning::Planificateur : délai de ${APF_PLANIFICATEUR_MAX} s dépassé, processus coupés : ${reste}"
      break
    fi
    sleep "$APF_PAS"
  done
  apf_stop "$1" 1
  apf_exiger_arrete Planificateur "$1" || return 1
  [ "$reste" != 0 ] || echo "Planificateur : arrêté proprement en $((SECONDS - debut)) s"
}

# `docker start` d'abord : c'est l'ancien conteneur, tel qu'il tournait. `compose up` seulement s'il a déjà été retiré.
apf_relancer() {
  local code=$? service nom
  trap - EXIT
  trap '' HUP INT TERM PIPE # connexion perdue : écrire ne doit pas interrompre la relance
  set +e
  echo "Relance après échec (code ${code}) : Horizon et planificateur"
  for service in horizon scheduler; do
    if [ "$service" = horizon ]; then nom="$APF_HORIZON"; else nom="$APF_PLANIFICATEUR"; fi
    if apf_tourne "$nom"; then
      docker kill -s CONT "$nom" >/dev/null 2>&1 </dev/null # dégèle ; sans effet sinon
    else
      timeout 120 docker start "$nom" >/dev/null 2>&1 </dev/null \
        || timeout 300 docker compose up -d --no-build --no-deps "$service" >/dev/null 2>&1 </dev/null
    fi
    if apf_tourne "$nom"; then echo "$service : en marche"; else echo "::error::$service : ÉTEINT, à relancer à la main"; fi
  done
  exit "$code"
}

desarmer_relance_files() { trap - EXIT HUP INT TERM PIPE; }

arreter_files_avant_maj() { # <conteneur-horizon> <conteneur-planificateur>
  APF_HORIZON="$1"
  APF_PLANIFICATEUR="$2"
  trap apf_relancer EXIT
  trap 'exit 141' HUP INT TERM PIPE
  apf_arreter_horizon "$1" || return 1
  apf_arreter_planificateur "$2" || return 1
}
