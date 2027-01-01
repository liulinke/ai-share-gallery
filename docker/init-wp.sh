#!/bin/sh
set -eu

AISS_ENV_MODE="${AISS_ENV_MODE:-seeded}"
FRESH_INSTALL=0

echo "[init-wp] Waiting for WordPress files and database..."
i=0
while [ ! -f /var/www/html/wp-config.php ]; do
  i=$((i + 1))
  if [ "$i" -gt 60 ]; then
    echo "[init-wp] Timed out waiting for wp-config.php" >&2
    exit 1
  fi
  sleep 1
done

i=0
while ! wp db check --allow-root >/dev/null 2>&1; do
  i=$((i + 1))
  if [ "$i" -gt 60 ]; then
    echo "[init-wp] Timed out waiting for database" >&2
    exit 1
  fi
  sleep 1
done

if ! wp core is-installed >/dev/null 2>&1; then
  FRESH_INSTALL=1
  echo "[init-wp] Installing WordPress at http://myweb.localhost..."
  wp core install \
    --url="http://myweb.localhost" \
    --title="AI Static Sites Local" \
    --admin_user="admin" \
    --admin_password="admin" \
    --admin_email="admin@example.com" \
    --skip-email
fi

echo "[init-wp] Installing and activating zh_CN language pack..."
wp language core install zh_CN --activate >/dev/null 2>&1 || true

echo "[init-wp] Configuring permalinks and activating ai-static-sites..."
wp rewrite structure '/%postname%/' --hard >/dev/null 2>&1 || true
wp plugin activate ai-static-sites

wp option update aiss_settings '{
  "preview_host": "sites.localhost",
  "preview_scheme": "http",
  "extra_roles": [],
  "max_zip_mb": 20,
  "max_unzip_mb": 100,
  "max_files": 500,
  "extra_extensions": "",
  "use_x_accel": 1,
  "x_accel_prefix": "/_ai_sites_internal/"
}' --format=json

if [ "${FRESH_INSTALL}" = "1" ] && [ "${AISS_SKIP_INITIAL_SEED:-0}" != "1" ] && [ -f /usr/local/bin/seed-env.php ]; then
  echo "[init-wp] Seeding initial environment preset: ${AISS_ENV_MODE}"
  AISS_ENV_MODE="${AISS_ENV_MODE}" wp eval-file /usr/local/bin/seed-env.php
fi

echo "[init-wp] Ready! Main: http://myweb.localhost/wp-admin/ (admin / admin) | Preview: http://sites.localhost/ | Preset: ${AISS_ENV_MODE}"
