#!/usr/bin/env bash
# Arrêt propre d'Horizon et du planificateur AVANT une mise en ligne, pendant que `api` et `app` servent encore.
#
# Se CHARGE dans le script distant des deux workflows de déploiement, depuis le COMMIT attendu (`git show`), avant le `git reset` :
#   verrouiller_mise_en_ligne
#   git reset --hard … ; doublons ; docker compose build …
#   arreter_files_avant_maj <conteneur-horizon> <conteneur-planificateur>
#   docker compose up -d --build --force-recreate …
#   desarmer_relance_files
#
# Pourquoi pas un `stop_grace_period` : dans le même `up`, l'API recréée attendrait Horizon, jusqu'à 15 min 30 (#1168).
#
# - HORIZON reçoit SIGTERM, demandé EXPLICITEMENT : l'image PHP demande SIGQUIT, qu'Horizon n'écoute pas (il continuerait à
#   prendre du travail, puis serait tué). Il ne prend plus rien et finit ses travaux. Il s'arrête de lui-même à sa borne (900 s, le plus
#   long `timeout` de config/horizon.php) ; Docker le tue à 930 s. Délai dépassé = travail coupé, c'est DIT et le déploiement
#   CONTINUE : la file rend le travail 31 min après son début (`retry_after`), s'il lui reste un essai.
# - LE PLANIFICATEUR (`schedule:work`, PID 1) IGNORE SIGTERM : `docker stop` attendrait tout le délai, en lançant encore des
#   tâches, puis tuerait net. On le GÈLE (SIGSTOP : plus aucune tâche lancée, celles en cours continuent), on attend leur fin,
#   puis on l'arrête. MESURÉ (vrai Docker, vrai `schedule:work`) : sont attendus une commande artisan, la même en arrière-plan
#   (`runInBackground`, `schedule:finish` compris), ses sous-processus, une fonction (`Schedule::call`), et les tâches de la
#   même minute pas encore lancées. PAS attendu : ce qui dépasse 300 s.
#   Il passe en second : une tâche dont l'heure tombe pendant son arrêt n'est pas rattrapée.
# - QUOI QU'IL ARRIVE entre l'arrêt et la fin du `up` (échec, connexion perdue), les deux sont relancés à la sortie, ainsi que
#   `api` et `app` s'ils ne tournent plus. `docker stop` ET `docker kill` (même -s CONT) marquent un conteneur « arrêté à la
#   main » : `restart: unless-stopped` ne le relance plus. Seul un `start` ou un `restart` efface la marque.
# - UN SEUL déploiement à la fois : un job annulé laisse son script finir sur le serveur ; le suivant l'attend (verrou tenu
#   du `git reset` à la fin du script), au plus 22 min, puis renonce sans rien toucher.
#   Limite : un serveur qui redémarre, ou un script tué par SIGKILL, dans cette fenêtre.
# - DURÉE : la RELANCE n'est PAS comptée dans le délai du job (elle ne suit qu'un échec). Quelques secondes d'ordinaire ; près de 30 min
#   si chaque appel à Docker frôle sa borne, plus ce qui reste à Horizon pour finir. On ne la coupe pas : elle laisserait des services
#   éteints. Le job peut donc finir avant elle ; elle continue sur le serveur, sous le verrou. Sans « Relance finie », le journal est coupé.
#
# Le journal d'un dépôt public est public : on n'affiche que des nombres, jamais la ligne de commande d'une tâche.

: "${APF_HORIZON_MAX:=930}"
: "${APF_HORIZON_BORNE:=900}"
: "${APF_PLANIFICATEUR_MAX:=300}"
: "${APF_VERROU_MAX:=1320}"
: "${APF_VERROU:=.git/axion-mise-en-ligne.lock}"
: "${APF_PAS:=2}"
: "${APF_DOCKER_MAX:=30}" # une lecture
: "${APF_GESTE_MAX:=60}"  # un ordre (stop, kill, rm, restart, start)
: "${APF_RELANCE_PAUSE:=10}" # entre deux essais, pendant la relance
: "${APF_RELANCE_MAX:=150}"  # tous les essais, pauses comprises

# Rend vide si Docker DIT que le conteneur est absent ; ÉCHOUE s'il est muet (`timeout` : 124 ou 137), s'il refuse la connexion ou
# pour toute autre erreur (1 : refus ; 2 : muet). Pendant la RELANCE, un ÉTAT refusé est rendu vide : on tente quand même de démarrer,
# sinon ÉTEINT est dit. Une IDENTITÉ refusée échoue toujours : c'est elle qui dit si le conteneur a été gelé par nous.
apf_inspecter() { # <format> <conteneur>
  local code=0 erreur
  { erreur="$(timeout -k 5 "$APF_DOCKER_MAX" docker container inspect -f "$1" "$2" 2>&1 >&3 3>&- </dev/null)" || code=$?; } 3>&1
  [ "$code" != 0 ] || return 0
  [ "$code" -lt 124 ] || return 2
  [ -n "${APF_RELANCE:-}" ] || [[ "${erreur,,}" == *'no such container'* ]]
}
apf_lire() { apf_inspecter "{{.State.$2}}" "$1"; }
apf_id() { APF_RELANCE='' apf_inspecter '{{.Id}} {{.State.StartedAt}}' "$1"; }
# Docker muet, ou qui refuse = « tourne encore » : on ne croit jamais arrêté ce qu'on n'a pas pu lire.
apf_tourne() {
  local etat
  APF_ILLISIBLE=''
  etat="$(apf_lire "$1" Status)" || { APF_ILLISIBLE=oui; return 0; }
  case "$etat" in running | restarting | paused) return 0 ;; *) return 1 ;; esac
}

apf_docker_repond() { timeout -k 5 "${1:-$APF_DOCKER_MAX}" docker version >/dev/null 2>&1 </dev/null; }
apf_exiger_docker() {
  apf_docker_repond && return 0
  echo "::error::Docker ne répond pas (${APF_DOCKER_MAX} s au plus). Rien n'a été arrêté."
  return 1
}

apf_muet() { echo "::error::$1 : Docker ne répond plus, déploiement arrêté avant de toucher à l'API."; }

apf_a_arreter() { # <libellé> <conteneur> ; rend 1 : rien à arrêter ; 2 : Docker muet, ou qui refuse
  local etat
  if ! etat="$(apf_lire "$2" Status)"; then apf_muet "$1"; return 2; fi
  if [ -z "$etat" ]; then echo "$1 : absent, rien à arrêter"; return 1; fi
  if ! apf_tourne "$2"; then echo "$1 : déjà arrêté ($etat)"; return 1; fi
}

# Joue une commande docker ; si elle échoue, le DIT avec le message de Docker. `timeout` : borne dure, même si le démon ne répond plus.
apf_docker() { # <borne en s> <arguments de docker…>
  local borne=$1 message
  shift
  message="$(timeout -k 5 "$borne" docker "$@" 2>&1 >/dev/null </dev/null)" && return 0
  message="${message%%$'\n'*}"
  echo "::warning::docker $1 : ${message:-sans réponse après ${borne} s}"
  return 1
}

# SIGTERM, puis attente jusqu'à l'échéance, puis SIGKILL. `docker stop -s` n'existe pas avant Docker 23 : repli, dit au journal.
apf_stop_horizon() { # <conteneur> <échéance, en SECONDS>
  local reste=$(($2 - SECONDS))
  [ "$reste" -gt 0 ] || reste=0
  apf_docker "$((reste + APF_GESTE_MAX))" stop -s SIGTERM -t "$reste" "$1" && return 0
  apf_tourne "$1" || return 0
  echo "Horizon : repli sur « docker kill -s TERM », puis attente"
  apf_docker "$APF_GESTE_MAX" kill -s TERM "$1" || true
  while apf_tourne "$1" && [ "$SECONDS" -lt "$2" ]; do sleep "$APF_PAS"; done
  ! apf_tourne "$1" || apf_docker "$APF_GESTE_MAX" stop -t 1 "$1" || true
}

# Incident du 2026-08-23 : un conteneur qui refuse de s'arrêter fait échouer `up` APRÈS le retrait de l'API. On le retire
# donc de force, en dernier recours ; s'il résiste encore, on s'arrête ICI, l'API n'ayant pas été touchée.
# Rend 0 : arrêté ; 2 : retiré de force, ce n'est PAS un arrêt propre ; 3 : retiré faute d'avoir pu lire son état ; 1 : impossible.
apf_exiger_arrete() { # <libellé> <conteneur>
  local rendu=2
  apf_tourne "$2" || return 0
  if [ -n "$APF_ILLISIBLE" ]; then
    rendu=3
    echo "::warning::$1 : arrêt demandé, mais Docker n'a pas laissé lire son état : retiré par sécurité, un travail a pu être coupé s'il n'était pas fini"
  else
    echo "::warning::$1 : ne répond pas à l'arrêt, retrait forcé"
  fi
  apf_docker "$APF_GESTE_MAX" rm -f "$2" || true
  apf_tourne "$2" || return "$rendu"
  echo "::error::$1 : impossible à retirer. Déploiement arrêté avant de toucher à l'API."
  return 1
}

apf_arreter_horizon() {
  local debut=$SECONDS duree code issue=0
  apf_a_arreter Horizon "$1" || { [ $? = 1 ]; return; }
  echo "Horizon : arrêt demandé, il finit ses travaux en cours (${APF_HORIZON_MAX} s au plus)"
  APF_HORIZON_ARRETE="$(apf_id "$1")" || { apf_muet Horizon; return 1; }
  APF_HORIZON_ECHEANCE=$((debut + APF_HORIZON_MAX))
  apf_stop_horizon "$1" "$APF_HORIZON_ECHEANCE"
  duree=$((SECONDS - debut))
  apf_exiger_arrete Horizon "$1" || issue=$?
  [ "$issue" != 1 ] || return 1
  code="$(apf_lire "$1" ExitCode)" || code=''
  if [ "$issue" = 2 ]; then
    echo "::warning::Horizon : retiré de force après ${duree} s, un travail a pu être coupé (repris par la file s'il lui reste un essai)"
  elif [ -z "$code" ]; then
    echo "::warning::Horizon : arrêté en ${duree} s, code de sortie illisible"
  elif [ "$code" = 137 ]; then
    echo "::warning::Horizon : arrêté de force après ${duree} s, un travail a pu être coupé (repris par la file s'il lui reste un essai)"
  elif [ "$duree" -ge "$APF_HORIZON_BORNE" ]; then
    echo "::warning::Horizon : arrêté à sa propre limite après ${duree} s, un travail plus long a pu être coupé"
  else
    echo "Horizon : arrêté proprement en ${duree} s"
  fi
}

# La vérification continue des sites, lancée par le planificateur, ne finit jamais seule : SIGTERM à ses seuls processus PHP
# (pas au shell qui l'a lancée, qui doit encore jouer `schedule:finish`). Elle finit son lot ; sa demande reste active en base et
# elle reprend après la mise en ligne. Par `/proc` : sans dépendre des outils de l'image. Sort en succès même sans passage.
APF_ARRET_PASSAGE='for d in /proc/[0-9]*; do a=$(tr "\0" "\n" < "$d/cmdline" 2>/dev/null | head -n 1); case "${a##*/}" in php*) tr "\0" " " < "$d/cmdline" 2>/dev/null | grep -q verification-continue-reprendre && kill -TERM "${d#/proc/}" 2>/dev/null ;; esac; done; true'

# Processus du conteneur, hors PID 1 et hors processus déjà finis (Z : le PID 1 gelé ne les ramasse plus).
apf_taches() {
  local pid
  pid="$(apf_lire "$1" Pid)" || true
  timeout -k 5 "$APF_DOCKER_MAX" docker top "$1" -eo pid,stat,args 2>/dev/null </dev/null | awk -v p="$pid" 'NR > 1 && $1 != p && $2 !~ /^Z/ { n++ } END { print (NR ? n + 0 : "illisible") }' || true
}

# Le PID 1 est-il gelé (SIGSTOP) ? Docker dit « running » dans les deux cas. Rend 0 : gelé ; 1 : LU, pas gelé ; 2 : illisible.
apf_gele() {
  local pid etat
  pid="$(apf_lire "$1" Pid)" || return 2
  etat="$(timeout -k 5 "$APF_DOCKER_MAX" docker top "$1" -eo pid,stat,args 2>/dev/null </dev/null | awk -v p="$pid" 'NR > 1 && $1 == p { print $2 }')" || return 2
  case "$etat" in '') return 2 ;; T*) return 0 ;; *) return 1 ;; esac
}

apf_arreter_planificateur() {
  local debut=$SECONDS reste issue=0
  apf_a_arreter Planificateur "$1" || { [ $? = 1 ]; return; }
  APF_PLANIFICATEUR_GELE="$(apf_id "$1")" || { apf_muet Planificateur; return 1; }
  apf_docker "$APF_GESTE_MAX" kill -s STOP "$1" || echo "::warning::Planificateur : gel impossible, attente d'un moment sans tâche"
  apf_docker "$APF_GESTE_MAX" exec "$1" sh -c "$APF_ARRET_PASSAGE" || true
  while reste="$(apf_taches "$1")"; [ "$reste" != 0 ] && apf_tourne "$1"; do
    if [ $((SECONDS - debut)) -ge "$APF_PLANIFICATEUR_MAX" ]; then
      echo "::warning::Planificateur : délai de ${APF_PLANIFICATEUR_MAX} s dépassé, processus coupés : ${reste}"
      break
    fi
    sleep "$APF_PAS"
  done
  apf_docker "$APF_GESTE_MAX" stop -t 1 "$1" || true
  apf_exiger_arrete Planificateur "$1" || issue=$?
  [ "$issue" != 1 ] || return 1
  [ "$issue" != 2 ] || echo "::warning::Planificateur : retiré de force après $((SECONDS - debut)) s, tâches encore en cours : ${reste}"
  [ "$issue$reste" != 00 ] || echo "Planificateur : arrêté proprement en $((SECONDS - debut)) s"
}

# Docker muet, ou qui REFUSE la connexion parce qu'il redémarre : ce refus est immédiat, sans pause tous les essais passeraient
# en moins d'une seconde. Le dernier essai est raccourci pour tenir dans le total annoncé.
apf_attendre_docker() {
  local debut=$SECONDS reste borne
  apf_docker_repond && return 0
  echo "Docker ne répond pas : nouvel essai toutes les ${APF_RELANCE_PAUSE} s, pendant ${APF_RELANCE_MAX} s au plus"
  while reste=$((debut + APF_RELANCE_MAX - SECONDS - ${APF_RELANCE_PAUSE%.*})); [ "$reste" -gt 0 ]; do
    sleep "$APF_RELANCE_PAUSE"
    borne=$APF_DOCKER_MAX
    [ "${borne%.*}" -lt "$reste" ] || borne=$reste
    if apf_docker_repond "$borne"; then echo "Docker répond de nouveau après $((SECONDS - debut)) s"; return 0; fi
  done
  echo "::warning::Docker ne répond toujours pas après $((SECONDS - debut)) s"
  return 1
}

# Identité pendant la relance : un refus ou un silence passager est réessayé, tant qu'un essai entier tient dans APF_RELANCE_MAX.
apf_id_relance() {
  local id code
  while id="$(apf_id "$1")"; code=$?; [ "$code" != 0 ] && [ $((APF_RELANCE_FIN - SECONDS - ${APF_RELANCE_PAUSE%.*} - ${APF_DOCKER_MAX%.*})) -gt 0 ]; do
    sleep "$APF_RELANCE_PAUSE"
  done
  echo "$id"
  return "$code"
}

# `docker start` d'abord : c'est l'ancien conteneur, tel qu'il tournait. `compose up` seulement s'il a déjà été retiré.
apf_relancer() {
  local code=$? debut=$SECONDS service nom id lu etat touche APF_RELANCE=oui APF_RELANCE_FIN=$((SECONDS + APF_RELANCE_MAX))
  trap - EXIT
  trap '' HUP INT TERM PIPE # connexion perdue : écrire ne doit pas interrompre la relance
  set +e
  echo "Relance après échec (code ${code}) ; elle continue sur le serveur même si ce journal s'arrête avant « Relance finie »"
  apf_attendre_docker # un silence passager ne doit pas laisser Horizon éteint
  for service in api app horizon scheduler; do
    nom="${APF_PILE}-${service}"
    case "$service" in horizon) touche=$APF_HORIZON_ARRETE ;; scheduler) touche=$APF_PLANIFICATEUR_GELE ;; *) touche='' ;; esac
    id="$(apf_id_relance "$nom")"; lu=$?
    if [ "$lu" = 2 ]; then echo "::error::$service : Docker ne répond pas, état inconnu, à vérifier à la main"; continue; fi
    # Un déploiement PRÉCÉDENT, coupé net, a pu laisser le planificateur gelé : le verrou est à nous, personne d'autre ne le dégèlera.
    [ "$service" != scheduler ] || [ -n "$touche" ] || ! apf_gele "$nom" || touche=$id
    if [ -n "$touche" ] && [ "$id" = "$touche" ] && APF_RELANCE='' apf_tourne "$nom"; then
      # Encore en marche ET déjà touché, par nous ou par un précédent : `restart` efface la marque « arrêté à la main ». Un conteneur neuf, lui,
      # ne reçoit RIEN. Horizon a reçu SIGTERM : il finit d'abord, dans ce qui reste de son délai.
      if [ "$service" = horizon ]; then
        apf_stop_horizon "$nom" "$APF_HORIZON_ECHEANCE"
      else
        apf_docker "$APF_GESTE_MAX" kill -s CONT "$nom"
      fi
      apf_docker "$APF_GESTE_MAX" restart -t 1 "$nom"
    elif ! apf_tourne "$nom"; then
      timeout -k 5 "$APF_GESTE_MAX" docker start "$nom" >/dev/null 2>&1 </dev/null \
        || timeout -k 5 120 docker compose up -d --no-build --no-deps "$service" >/dev/null 2>&1 </dev/null
    fi
    # « En marche » se PROUVE : l'état est LU et vaut « running » ; l'identité (date de départ comprise) d'un conteneur touché a changé ;
    # le planificateur n'est pas gelé, car Docker le dirait « running » quand même. Ce qui n'a pas pu être lu est dit inconnu.
    id="$(apf_id_relance "$nom")"; lu=$?
    if [ "$lu" = 2 ]; then echo "::error::$service : Docker ne répond pas, état inconnu, à vérifier à la main"
    elif [ "$lu" = 1 ]; then echo "::error::$service : ÉTEINT ou gelé, Docker refuse de le dire, à redémarrer à la main (docker restart)"
    elif ! etat="$(APF_RELANCE='' apf_lire "$nom" Status)"; then echo "::error::$service : état inconnu, Docker n'a pas laissé le lire, à vérifier à la main"
    elif [[ "$etat" = restarting || "$etat" = paused ]]; then echo "::error::$service : pas en marche ($etat), à vérifier à la main"
    elif [ "$etat" != running ]; then echo "::error::$service : ÉTEINT, à relancer à la main"
    elif [ -n "$touche" ] && [ "$id" = "$touche" ]; then echo "::error::$service : pas redémarré, gelé ou en cours d'arrêt, à redémarrer à la main (docker restart)"
    elif [ "$service" != scheduler ]; then echo "$service : en marche"
    else
      apf_gele "$nom"
      case $? in
        0) echo "::error::$service : gelé, à redémarrer à la main (docker restart)" ;;
        1) echo "$service : en marche" ;;
        *) echo "::error::$service : état inconnu, impossible de vérifier qu'il n'est pas gelé, à vérifier à la main" ;;
      esac
    fi
  done
  # API recréée ou relancée = nouvelle adresse : sans redémarrage, Caddy garde l'ancienne et rend 502 (panne du 2026-08-21).
  id="$(apf_id_relance "${APF_PILE}-api")"; lu=$? # refus : dans le doute, on redémarre Caddy
  if [ "$lu" != 2 ] && [ "$id" != "$APF_API" ] && apf_tourne "${APF_PILE}-caddy"; then
    apf_docker "$APF_GESTE_MAX" restart -t 10 "${APF_PILE}-caddy" && echo "caddy : redémarré (l'API a changé d'adresse)"
  fi
  echo "Relance finie en $((SECONDS - debut)) s"
  exit "$code"
}

verrouiller_mise_en_ligne() { # avant le `git reset` ; tenu jusqu'à la fin du script
  if ! exec {APF_FD}>"$APF_VERROU"; then echo "::error::Verrou de mise en ligne impossible à ouvrir. Rien n'a été arrêté."; return 1; fi
  if flock -n "$APF_FD"; then apf_exiger_docker; return; fi
  echo "Un autre déploiement finit encore sur le serveur : attente (${APF_VERROU_MAX} s au plus)"
  # L'`echo` d'abord : un job annulé pendant l'attente s'éteint ICI (plus personne ne lit), sans toucher au code.
  if flock -w "$APF_VERROU_MAX" "$APF_FD"; then echo "Verrou obtenu, la place est libre"; apf_exiger_docker; return; fi
  echo "::error::Un autre déploiement tourne toujours sur le serveur après ${APF_VERROU_MAX} s. Rien n'a été arrêté : relancer plus tard."
  return 1
}

desarmer_relance_files() { trap - EXIT HUP INT TERM PIPE; }

arreter_files_avant_maj() { # <conteneur-horizon> <conteneur-planificateur>
  [ -n "${APF_FD:-}" ] || verrouiller_mise_en_ligne || return 1
  APF_PILE="${1%-horizon}"
  APF_HORIZON_ARRETE=''
  APF_PLANIFICATEUR_GELE=''
  apf_exiger_docker || return 1 # il a pu se taire pendant la construction
  APF_API="$(apf_id "${APF_PILE}-api")" || { apf_muet API; return 1; }
  trap apf_relancer EXIT
  trap 'exit 141' HUP INT TERM PIPE
  apf_arreter_horizon "$1" || return 1
  apf_arreter_planificateur "$2" || return 1
}
