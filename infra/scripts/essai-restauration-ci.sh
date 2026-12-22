#!/usr/bin/env bash
# ============================================================================
# L8-14 — Essai de restauration à blanc, en CI (conteneur Postgres jetable).
# ============================================================================
# 1) sauvegarde LOCALE (SAUVEGARDE_ESSAI_LOCAL=1 : aucun envoi hors site) ;
# 2) déchiffrement ; 3) restauration par restore-postgres.sh dans une AUTRE base ;
# 4) comptages égaux table par table ; 5) le rôle applicatif lit `contacts` ;
# 6) `audit:verify-chain` vert sur la base restaurée ;
# 7) triggers d'ajout seul (business_events, audit_logs) présents après restauration.
# Aucune donnée réelle : la source est la base de CI, remplie de fiches fictives.
# ============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
RACINE="$(cd "$SCRIPT_DIR/../.." && pwd)"

PG_CONTENEUR="${PG_CONTENEUR:-axion-ci-postgres}"
DB_USER="${DB_USER:-axion}"
DB_APP_USER="${DB_APP_USER:-axion_app}"
BASE_SOURCE="${BASE_SOURCE:-axion_crm_test}"
BASE_RESTAUREE="${BASE_RESTAUREE:-axion_crm_essai_restore}"
DOSSIER="$(mktemp -d)"
trap 'rm -rf "$DOSSIER"' EXIT
# Phrase jetable, propre à ce run : ce n'est pas un secret du dépôt.
PHRASE="$(openssl rand -hex 16)"

log() { echo "[$(date -u +%FT%TZ)] $*"; }
sql() { docker exec "$PG_CONTENEUR" psql -U "$DB_USER" -d "$1" -tAX -v ON_ERROR_STOP=1 -c "$2"; }

log "1/7 Sauvegarde locale de $BASE_SOURCE (sans envoi hors site)"
SAUVEGARDE_ESSAI_LOCAL=1 BACKUP_DIR="$DOSSIER" BACKUP_ENCRYPTION_PASSPHRASE="$PHRASE" \
    DB_CONTAINER="$PG_CONTENEUR" DB_USER="$DB_USER" DB_NAME="$BASE_SOURCE" DB_APP_USER="$DB_APP_USER" \
    bash "$SCRIPT_DIR/backup-postgres.sh"

log "2/7 Déchiffrement"
CHIFFREE="$(ls "$DOSSIER"/axion_crm_*.sql.gz.enc | head -1)"
export PHRASE
openssl enc -d -aes-256-cbc -salt -pbkdf2 -iter 100000 -pass env:PHRASE -in "$CHIFFREE" -out "${CHIFFREE%.enc}"

log "3/7 Restauration dans $BASE_RESTAUREE"
DB_CONTAINER="$PG_CONTENEUR" DB_USER="$DB_USER" DB_APP_USER="$DB_APP_USER" \
    bash "$SCRIPT_DIR/restore-postgres.sh" "${CHIFFREE%.enc}" "$BASE_RESTAUREE"

log "4/7 Comptages table par table"
TABLES=$(sql "$BASE_SOURCE" "SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r','p') AND NOT c.relispartition ORDER BY 1")
[ -n "$TABLES" ] || { log "❌ aucune table à comparer : la mesure a échoué."; exit 2; }
NB=0
for t in $TABLES; do
    a=$(sql "$BASE_SOURCE" "SELECT count(*) FROM public.\"$t\"")
    b=$(sql "$BASE_RESTAUREE" "SELECT count(*) FROM public.\"$t\"")
    if [ "$a" != "$b" ]; then
        log "❌ écart sur $t : source=$a restaurée=$b"
        exit 4
    fi
    NB=$((NB + 1))
done
log "  ✓ comptages égaux sur $NB tables"
[ "$(sql "$BASE_RESTAUREE" "SELECT count(*) FROM contacts")" -gt 0 ] || { log "❌ contacts vide : la source n'a pas été remplie."; exit 2; }

# pg_partman : la maintenance des partitions d'audit_logs en dépend après restauration.
a=$(sql "$BASE_SOURCE" "SELECT count(*) FROM partman.part_config")
b=$(sql "$BASE_RESTAUREE" "SELECT count(*) FROM partman.part_config")
[ "$a" = "$b" ] || { log "❌ écart sur partman.part_config : source=$a restaurée=$b"; exit 4; }
log "  ✓ partman.part_config égale ($a)"

log "5/7 Le rôle applicatif lit contacts"
docker exec "$PG_CONTENEUR" psql -U "$DB_USER" -d "$BASE_RESTAUREE" -v ON_ERROR_STOP=1 -q \
    -c "SET ROLE $DB_APP_USER; SELECT count(*) FROM contacts;" >/dev/null \
    || { log "❌ $DB_APP_USER ne lit pas contacts après restauration."; exit 5; }
log "  ✓ lecture permise"

log "6/7 audit:verify-chain sur la base restaurée"
: "${AUDIT_HASH_CHAIN_SECRET:?AUDIT_HASH_CHAIN_SECRET doit être défini (secret jetable du run)}"
[ "$(sql "$BASE_RESTAUREE" "SELECT count(*) FROM audit_logs")" -gt 0 ] \
    || { log "❌ audit_logs vide après restauration : la vérification ne prouverait rien."; exit 6; }
(cd "$RACINE/backend" && DB_DATABASE="$BASE_RESTAUREE" php artisan audit:verify-chain) \
    || { log "❌ chaîne d'audit invalide après restauration."; exit 6; }

log "7/7 Triggers d'ajout seul présents"
for t in business_events audit_logs; do
    s=$(sql "$BASE_SOURCE" "SELECT count(*) FROM pg_trigger WHERE tgrelid = 'public.$t'::regclass AND NOT tgisinternal")
    r=$(sql "$BASE_RESTAUREE" "SELECT count(*) FROM pg_trigger WHERE tgrelid = 'public.$t'::regclass AND NOT tgisinternal")
    if [ "$r" -eq 0 ] || [ "$s" != "$r" ]; then
        log "❌ triggers de $t : source=$s restaurée=$r"
        exit 7
    fi
    log "  ✓ $t : $r trigger(s)"
done
log "✅ Essai de restauration réussi."
