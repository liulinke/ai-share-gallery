#!/bin/sh
set -eu

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
cd "${ROOT_DIR}"

CMD="${1:-seeded}"
case "${CMD}" in
  reset)
    MODE="${2:-seeded}"
    ;;
  seeded|empty)
    MODE="${CMD}"
    ;;
  status|down|help|-h|--help)
    MODE=""
    ;;
  *)
    echo "Usage: $0 [seeded|empty|reset [seeded|empty]|status|down]" >&2
    exit 1
    ;;
esac

if [ "${CMD}" = "help" ] || [ "${CMD}" = "-h" ] || [ "${CMD}" = "--help" ]; then
  cat <<'EOF'
Local Docker WordPress test environment manager

Usage:
  ./docker/env.sh                  Start stack and reset to 'seeded' (default)
  ./docker/env.sh seeded           Start stack and reset to 'seeded' preset:
                                     - admin / admin
                                     - tester_0..tester_9 (pass=user), 1..10 blog posts + 1..10 static sites each
                                     - new_tester_0..new_tester_2 (pass=user), 0 posts & 0 static sites
  ./docker/env.sh empty            Start stack and reset to 'empty' preset:
                                     - admin / admin only, 0 other users, 0 posts, 0 static sites
  ./docker/env.sh reset [mode]     Alias for resetting to seeded (default) or empty
  ./docker/env.sh status           Show current user/post/static-site counts
  ./docker/env.sh down             Stop the Docker Compose stack
EOF
  exit 0
fi

if [ "${CMD}" = "down" ]; then
  exec docker compose down
fi

if [ "${CMD}" = "status" ]; then
  exec docker compose run --rm --no-deps --entrypoint "" wpcli sh -c '
    echo "Users:        $(wp user list --format=count)"
    echo "Blog posts:   $(wp post list --post_type=post --post_status=any --format=count)"
    echo "Static sites: $(wp post list --post_type=ai_static_site --post_status=any --format=count)"
    wp user list --fields=ID,user_login,roles --format=table
  '
fi

if [ "${MODE}" != "seeded" ] && [ "${MODE}" != "empty" ]; then
  echo "[env] Invalid mode '${MODE}'. Expected 'seeded' or 'empty'." >&2
  exit 1
fi

echo "[env] Starting Docker Compose services (db, wordpress, nginx)..."
docker compose up -d db wordpress nginx

echo "[env] Ensuring WordPress is initialized..."
AISS_ENV_MODE="${MODE}" docker compose run --rm --no-deps -e AISS_SKIP_INITIAL_SEED=1 wpcli

echo "[env] Resetting environment to '${MODE}' preset..."
docker compose run --rm --no-deps --entrypoint "" -e "AISS_ENV_MODE=${MODE}" wpcli \
  wp eval-file /usr/local/bin/seed-env.php

echo "[env] Ready!"
echo "[env] Main admin:  http://myweb.localhost/wp-admin/  (admin / admin)"
echo "[env] Preview URL: http://sites.localhost/"
