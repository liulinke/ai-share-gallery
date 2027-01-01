#!/bin/bash
set -euo pipefail

# Restore a production backup ZIP into the local Docker Compose environment for DR drills.
# Automatically rewrites production URLs (AISS_PROD_MAIN_URL / AISS_PROD_PREVIEW_URL)
# to local URLs (http://myweb.localhost / http://sites.localhost) without touching production.
#
# Usage:
#   AISS_PROD_MAIN_URL=https://myweb.example.com AISS_PROD_PREVIEW_URL=https://sites.example.com \
#     ./scripts/restore-to-local.sh [backups/wp-backup-YYYY-MM-DD.zip]

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
cd "${ROOT_DIR}"

BACKUP_PREFIX="${AISS_BACKUP_PREFIX:-wp-backup}"
PROD_MAIN_URL="${AISS_PROD_MAIN_URL:-https://myweb.example.com}"
PROD_PREVIEW_URL="${AISS_PROD_PREVIEW_URL:-https://sites.example.com}"

ZIP_FILE="${1:-}"
if [ -z "${ZIP_FILE}" ]; then
  ZIP_FILE="$(ls -1t "${ROOT_DIR}"/backups/"${BACKUP_PREFIX}"-*.zip 2>/dev/null | head -n 1 || true)"
fi

if [ -z "${ZIP_FILE}" ] || [ ! -f "${ZIP_FILE}" ]; then
  echo "Usage: $0 <backups/${BACKUP_PREFIX}-YYYY-MM-DD.zip>" >&2
  echo "No backup zip found in ${ROOT_DIR}/backups/." >&2
  exit 1
fi

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/aiss-dr-drill.XXXXXX")"
cleanup() {
  rm -rf "${TMP_DIR}"
}
trap cleanup EXIT

echo "[restore-local] Extracting ${ZIP_FILE}..."
unzip -q "${ZIP_FILE}" -d "${TMP_DIR}"

if [ ! -f "${TMP_DIR}/db.sql" ] || [ ! -d "${TMP_DIR}/uploads" ]; then
  echo "[restore-local] Invalid backup archive: missing db.sql or uploads/." >&2
  exit 1
fi

echo "[restore-local] Starting local Docker Compose services..."
docker compose up -d db wordpress nginx

echo "[restore-local] Waiting for local WordPress & MariaDB..."
docker compose run --rm --no-deps -e AISS_SKIP_INITIAL_SEED=1 wpcli

echo "[restore-local] Importing db.sql into local MariaDB..."
docker compose exec -T db sh -c \
  'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' \
  < "${TMP_DIR}/db.sql"

echo "[restore-local] Restoring uploads/ into local wp_data volume..."
docker compose exec -T wordpress sh -c 'rm -rf /var/www/html/wp-content/uploads && mkdir -p /var/www/html/wp-content/uploads'
tar -C "${TMP_DIR}/uploads" -cf - . | docker compose exec -T wordpress sh -c \
  'tar -C /var/www/html/wp-content/uploads -xf - && chown -R 33:33 /var/www/html/wp-content/uploads'

echo "[restore-local] Rewriting URLs and plugin settings for local preview..."
docker compose run --rm --no-deps \
  -e PROD_MAIN_URL="${PROD_MAIN_URL}" \
  -e PROD_PREVIEW_URL="${PROD_PREVIEW_URL}" \
  --entrypoint "" wpcli sh -c '
  wp option update siteurl "http://myweb.localhost"
  wp option update home "http://myweb.localhost"
  wp search-replace "$PROD_MAIN_URL" "http://myweb.localhost" --skip-columns=guid --quiet || true
  wp search-replace "$PROD_PREVIEW_URL" "http://sites.localhost" --skip-columns=guid --quiet || true
  wp plugin activate ai-static-sites >/dev/null 2>&1 || true
  wp eval '\''
    $o = get_option("aiss_settings", array());
    if (!is_array($o)) { $o = array(); }
    $o["preview_host"] = "sites.localhost";
    $o["preview_scheme"] = "http";
    $o["use_x_accel"] = 1;
    $o["x_accel_prefix"] = "/_ai_sites_internal/";
    update_option("aiss_settings", $o);
  '\''
  wp rewrite flush --hard >/dev/null 2>&1 || true
'

echo "[restore-local] DR drill restore complete!"
echo "[restore-local] Local admin:   http://myweb.localhost/wp-admin/"
echo "[restore-local] Local preview: http://sites.localhost/"
echo "[restore-local] To return to local test fixtures later, run: ./docker/env.sh seeded"
