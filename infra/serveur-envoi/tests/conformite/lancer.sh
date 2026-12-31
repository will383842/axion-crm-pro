#!/usr/bin/env bash
# Lance le kit de conformité contre la passerelle LOCALE de test (php -S, faux KumoMTA, base jetable).
# Contre une autre passerelle : PASSERELLE_URL=... PASSERELLE_WORKSPACE=... PASSERELLE_CLE=... phpunit -c tests/conformite/phpunit.xml
set -euo pipefail
D="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PH="$D/../../passerelle"
tmp="$(mktemp -d)"; trap 'for p in "${pid:-}" "${pid2:-}"; do [[ -z "$p" ]] || kill "$p" 2>/dev/null || true; done; rm -rf "${tmp:?}"' EXIT
ws="aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"; cle="cle-de-test-conformite-0123456789abcdef"; port="${PASSERELLE_PORT:-18099}"
export PASSERELLE_BASE="$tmp/p.sqlite" PASSERELLE_CLES="{\"$ws\":\"$cle\"}" ENVOI_REEL_ACTIF=false
curseur_purge="$(php "$D/preparer-base.php" "$PASSERELLE_BASE" "$ws" | tail -1)"
(( curseur_purge >= 1 )) || { echo "préparation de la base : borne de purge attendue >= 1" >&2; exit 1; }
php -S "127.0.0.1:$port" "$D/serveur-local.php" >"$tmp/serveur.log" 2>&1 & pid=$!
# Seconde passerelle, a DEUX sources : la source y est exigee.
port2=$((port + 1)); php "$D/preparer-base.php" "$tmp/p2.sqlite" "$ws" >/dev/null
printf '{"ip-1":{"ip":"192.0.2.1","ehlo":"mx1.example.test"},"ip-2":{"ip":"192.0.2.2","ehlo":"mx2.example.test"}}' >"$tmp/p2.sqlite.sources"
PASSERELLE_BASE="$tmp/p2.sqlite" php -S "127.0.0.1:$port2" "$D/serveur-local.php" >"$tmp/serveur2.log" 2>&1 & pid2=$!
for p in "$port" "$port2"; do for _ in $(seq 1 50); do (exec 3<>"/dev/tcp/127.0.0.1/$p") 2>/dev/null && break; sleep 0.1; done; done
export PASSERELLE_URL_DEUX="http://127.0.0.1:$port2" PASSERELLE_SOURCE=ip-1 PASSERELLE_SOURCE_IP=192.0.2.1 PASSERELLE_SOURCE_IP_ABSENTE=192.0.2.9
export PASSERELLE_URL="http://127.0.0.1:$port" PASSERELLE_WORKSPACE="$ws" PASSERELLE_CLE="$cle" PASSERELLE_CURSEUR_PURGE=$((curseur_purge - 1))
"${PHPUNIT:-$PH/vendor/bin/phpunit}" -c "$D/phpunit.xml" --no-progress --fail-on-skipped
