#!/usr/bin/env bash
set -euo pipefail

# One-command production deploy with PHPUnit test gate and live smoke verification.
# Required environment variables:
#   AISS_REMOTE_HOST        SSH host alias or user@host (e.g. your-wp-server)
#   AISS_REMOTE_PLUGIN_DIR  Remote plugin path (default: /var/www/example.com/wp-content/plugins/ai-static-sites)
#   AISS_MAIN_URL           Main WordPress URL (e.g. https://myweb.example.com)
#   AISS_PREVIEW_URL        Preview subdomain URL (e.g. https://sites.example.com)
#
# Usage:
#   AISS_REMOTE_HOST=your-wp-server AISS_MAIN_URL=https://myweb.example.com AISS_PREVIEW_URL=https://sites.example.com ./scripts/deploy.sh
#   ./scripts/deploy.sh --skip-tests

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR"

REMOTE_HOST="${AISS_REMOTE_HOST:-}"
REMOTE_PLUGIN_DIR="${AISS_REMOTE_PLUGIN_DIR:-/var/www/example.com/wp-content/plugins/ai-static-sites}"
MAIN_URL="${AISS_MAIN_URL:-}"
PREVIEW_URL="${AISS_PREVIEW_URL:-}"
SKIP_TESTS=0

for arg in "$@"; do
	case "$arg" in
		--skip-tests) SKIP_TESTS=1 ;;
		-h|--help)
			echo "Usage: AISS_REMOTE_HOST=<host> AISS_MAIN_URL=<url> AISS_PREVIEW_URL=<url> $0 [--skip-tests]"
			exit 0
			;;
		*)
			echo "Unknown argument: $arg" >&2
			exit 1
			;;
	esac
done

if [ -z "$REMOTE_HOST" ] || [ -z "$MAIN_URL" ] || [ -z "$PREVIEW_URL" ]; then
	echo "[deploy] ERROR: AISS_REMOTE_HOST, AISS_MAIN_URL, and AISS_PREVIEW_URL must be set." >&2
	exit 1
fi

if [ "$SKIP_TESTS" -eq 0 ]; then
	PHPUNIT_BIN="${PHPUNIT_BIN:-}"
	if [ -z "$PHPUNIT_BIN" ]; then
		if command -v phpunit >/dev/null 2>&1; then
			PHPUNIT_BIN="$(command -v phpunit)"
		elif [ -f "$ROOT_DIR/vendor/bin/phpunit" ]; then
			PHPUNIT_BIN="$ROOT_DIR/vendor/bin/phpunit"
		fi
	fi

	if [ -z "$PHPUNIT_BIN" ]; then
		echo "[deploy] ERROR: phpunit not found. Set PHPUNIT_BIN or pass --skip-tests." >&2
		exit 1
	fi

	echo "[deploy] Running PHPUnit test gate..."
	# shellcheck disable=SC2086
	$PHPUNIT_BIN -c "$ROOT_DIR/phpunit.xml.dist"
fi

echo "[deploy] Syncing ai-static-sites/ to ${REMOTE_HOST}:${REMOTE_PLUGIN_DIR}/ ..."
rsync -avz --delete --exclude='.DS_Store' \
	"$ROOT_DIR/ai-static-sites/" \
	"${REMOTE_HOST}:${REMOTE_PLUGIN_DIR}/"

echo "[deploy] Fixing ownership (www-data 33:33)..."
ssh "$REMOTE_HOST" "chown -R 33:33 '${REMOTE_PLUGIN_DIR}'"

echo "[deploy] Running live smoke checks..."
for url in \
	"${MAIN_URL%/}/" \
	"${MAIN_URL%/}/support" \
	"${MAIN_URL%/}/terms" \
	"${MAIN_URL%/}/register" \
	"${MAIN_URL%/}/wp-login.php" \
	"${PREVIEW_URL%/}/" \
	"${PREVIEW_URL%/}/_aiss/home.json" \
	"${PREVIEW_URL%/}/_aiss/favicon.svg"
do
	code="$(curl -fsS -o /dev/null -w '%{http_code}' "$url")"
	if [ "$code" != "200" ]; then
		echo "[deploy] FAILED smoke check: $url returned HTTP $code" >&2
		exit 1
	fi
	echo "  OK  $code  $url"
done

echo "[deploy] Production deploy & smoke checks succeeded."
