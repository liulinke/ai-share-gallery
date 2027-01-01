#!/bin/bash
set -euo pipefail

# Incremental pull + ZIP archival of a production WordPress deployment.
# Required environment variables:
#   AISS_SSH_HOST           SSH host alias or user@host (e.g. your-wp-server)
# Optional environment variables:
#   AISS_REMOTE_WP_DIR      Remote WordPress root (default: /var/www/example.com)
#   AISS_REMOTE_COMPOSE_DIR Remote Docker Compose dir (default: /opt/wp-ai-sites)
#   AISS_REMOTE_NGINX_CONF  Remote Nginx vhost config (default: /etc/nginx/conf.d/example.com.conf)
#   AISS_DB_CONTAINER       Remote MariaDB container name (default: wp-ai-db)
#   AISS_BACKUP_PREFIX      Archive filename prefix (default: wp-backup)
#   AISS_BACKUP_DIR         Local backup directory (default: ./backups)
#   AISS_RETENTION_DAYS     Days to keep archives (default: 30)
#
# Usage:
#   AISS_SSH_HOST=your-wp-server ./scripts/backup-server.sh

export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin:${PATH:-}"

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

SSH_HOST="${AISS_SSH_HOST:-}"
if [ -z "${SSH_HOST}" ]; then
  echo "[backup] ERROR: AISS_SSH_HOST must be set (e.g. AISS_SSH_HOST=your-wp-server $0)." >&2
  exit 1
fi

REMOTE_WP_DIR="${AISS_REMOTE_WP_DIR:-/var/www/example.com}"
REMOTE_COMPOSE_DIR="${AISS_REMOTE_COMPOSE_DIR:-/opt/wp-ai-sites}"
REMOTE_NGINX_CONF="${AISS_REMOTE_NGINX_CONF:-/etc/nginx/conf.d/example.com.conf}"
DB_CONTAINER="${AISS_DB_CONTAINER:-wp-ai-db}"
BACKUP_PREFIX="${AISS_BACKUP_PREFIX:-wp-backup}"
BACKUP_DIR="${AISS_BACKUP_DIR:-${ROOT_DIR}/backups}"
RETENTION_DAYS="${AISS_RETENTION_DAYS:-30}"
MIRROR_DIR="${BACKUP_DIR}/.mirror"
LOCK_DIR="${BACKUP_DIR}/.backup.lock"

DATE_STR="$(date +%Y-%m-%d)"
ISO_NOW="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
ZIP_PATH="${BACKUP_DIR}/${BACKUP_PREFIX}-${DATE_STR}.zip"
ZIP_TMP="${BACKUP_DIR}/.${BACKUP_PREFIX}-${DATE_STR}.zip.tmp"

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

if ! mkdir "${LOCK_DIR}" 2>/dev/null; then
  echo "[backup] Another backup run is already in progress (${LOCK_DIR}). Exiting." >&2
  exit 1
fi
cleanup() {
  rm -rf "${LOCK_DIR}" "${ZIP_TMP}"
}
trap cleanup EXIT

log() {
  printf '[backup %s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"
}

mkdir -p "${MIRROR_DIR}/uploads" "${MIRROR_DIR}/opt-wp-ai-sites" "${MIRROR_DIR}/nginx"
chmod 700 "${MIRROR_DIR}"

SSH_OPTS=(-o BatchMode=yes -o ConnectTimeout=15 -o ServerAliveInterval=15)

log "Starting backup from ${SSH_HOST} -> ${ZIP_PATH}"

# 1. Consistent MariaDB dump directly from DB container (no hardcoded passwords).
log "Dumping MariaDB database from ${DB_CONTAINER}..."
DB_TMP="${MIRROR_DIR}/.db.sql.tmp"
ssh "${SSH_OPTS[@]}" "${SSH_HOST}" \
  "docker exec '${DB_CONTAINER}' sh -c 'mariadb-dump --single-transaction --quick --routines --triggers -u\"\$MARIADB_USER\" -p\"\$MARIADB_PASSWORD\" \"\$MARIADB_DATABASE\"'" \
  > "${DB_TMP}"

if [ ! -s "${DB_TMP}" ] || ! grep -q "CREATE TABLE" "${DB_TMP}"; then
  echo "[backup] Database dump appears empty or invalid." >&2
  rm -f "${DB_TMP}"
  exit 1
fi
mv -f "${DB_TMP}" "${MIRROR_DIR}/db.sql"
chmod 600 "${MIRROR_DIR}/db.sql"

# 2. Incremental rsync of wp-content/uploads/ (includes ai-sites/ and media library covers).
log "Syncing wp-content/uploads/ incrementally..."
rsync -az --delete \
  -e "ssh ${SSH_OPTS[*]}" \
  "${SSH_HOST}:${REMOTE_WP_DIR}/wp-content/uploads/" \
  "${MIRROR_DIR}/uploads/"

# 3. Sync wp-config.php, compose configs, and Nginx vhost config.
log "Syncing wp-config.php, ${REMOTE_COMPOSE_DIR}/, and Nginx config..."
rsync -az -e "ssh ${SSH_OPTS[*]}" \
  "${SSH_HOST}:${REMOTE_WP_DIR}/wp-config.php" \
  "${MIRROR_DIR}/wp-config.php"
chmod 600 "${MIRROR_DIR}/wp-config.php"

rsync -az -e "ssh ${SSH_OPTS[*]}" \
  "${SSH_HOST}:${REMOTE_COMPOSE_DIR}/docker-compose.yml" \
  "${SSH_HOST}:${REMOTE_COMPOSE_DIR}/.env" \
  "${SSH_HOST}:${REMOTE_COMPOSE_DIR}/uploads.ini" \
  "${SSH_HOST}:${REMOTE_COMPOSE_DIR}/zz-pool.conf" \
  "${MIRROR_DIR}/opt-wp-ai-sites/"
chmod 600 "${MIRROR_DIR}/opt-wp-ai-sites/.env"

rsync -az -e "ssh ${SSH_OPTS[*]}" \
  "${SSH_HOST}:${REMOTE_NGINX_CONF}" \
  "${MIRROR_DIR}/nginx/$(basename "${REMOTE_NGINX_CONF}")"

# 4. Write manifest.json with basic integrity metadata.
DB_BYTES="$(wc -c < "${MIRROR_DIR}/db.sql" | tr -d ' ')"
DB_SHA256="$(shasum -a 256 "${MIRROR_DIR}/db.sql" | awk '{print $1}')"
UPLOAD_FILES="$(find "${MIRROR_DIR}/uploads" -type f | wc -l | tr -d ' ')"
UPLOAD_KB="$(du -sk "${MIRROR_DIR}/uploads" | awk '{print $1}')"

cat > "${MIRROR_DIR}/manifest.json" <<EOF
{
  "created_at_utc": "${ISO_NOW}",
  "date": "${DATE_STR}",
  "ssh_host": "${SSH_HOST}",
  "db_bytes": ${DB_BYTES},
  "db_sha256": "${DB_SHA256}",
  "upload_files": ${UPLOAD_FILES},
  "upload_kb": ${UPLOAD_KB}
}
EOF

# 5. Build atomic daily ZIP archive and verify its integrity.
log "Creating ZIP archive ${ZIP_PATH}..."
rm -f "${ZIP_TMP}"
(
  cd "${MIRROR_DIR}"
  zip -q -r "${ZIP_TMP}" manifest.json db.sql wp-config.php uploads opt-wp-ai-sites nginx
)

unzip -q -t "${ZIP_TMP}"
chmod 600 "${ZIP_TMP}"
mv -f "${ZIP_TMP}" "${ZIP_PATH}"

ZIP_SIZE="$(du -h "${ZIP_PATH}" | awk '{print $1}')"
log "Verified ZIP archive: ${ZIP_PATH} (${ZIP_SIZE}, db=${DB_BYTES}B, uploads=${UPLOAD_FILES} files)"

# 6. Prune archives older than RETENTION_DAYS.
if [ "${RETENTION_DAYS}" -gt 0 ] 2>/dev/null; then
  PRUNED="$(find "${BACKUP_DIR}" -maxdepth 1 -type f -name "${BACKUP_PREFIX}-*.zip" -mtime +"${RETENTION_DAYS}" -print -delete | wc -l | tr -d ' ')"
  if [ "${PRUNED}" -gt 0 ]; then
    log "Pruned ${PRUNED} backup archive(s) older than ${RETENTION_DAYS} days."
  fi
fi

log "Backup complete."
