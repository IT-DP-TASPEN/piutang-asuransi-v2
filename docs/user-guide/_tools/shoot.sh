#!/usr/bin/env bash
# Regenerates docs/user-guide/img/*.png from a throwaway demo DB.
#
# Safety: everything runs in a bubblewrap sandbox with NO network, a read-only project tree,
# a fresh sqlite file in $WORK, and storage/bootstrap-cache redirected to $WORK.
# The real .env / MySQL / DWH / core banking are never reachable.
#
# Usage: docs/user-guide/_tools/shoot.sh [file-prefix]      e.g. shoot.sh 03-  (only shots starting with 03-)
# Needs: bwrap, php, node, a Playwright Chromium or chromium-headless-shell (CHROME=/path/to/chrome to override).
set -euo pipefail

T="$(cd "$(dirname "$0")/../../.." && pwd)"
TOOLS="$T/docs/user-guide/_tools"
WORK="${WORK:-${TMPDIR:-/tmp}/azuranzee-guide}"
CHROME="${CHROME:-$(ls -d "$HOME"/.cache/ms-playwright/chromium-*/chrome-linux64/chrome "$HOME"/.cache/ms-playwright/chromium_headless_shell-*/chrome-headless-shell-linux64/chrome-headless-shell 2>/dev/null | sort -V | tail -1 || true)}"
[ -x "$CHROME" ] || { echo "Chromium not found; set CHROME=/path/to/chrome"; exit 1; }

mkdir -p "$T/docs/user-guide/img" "$WORK"/storage/{app/private,app/public,framework/cache,framework/sessions,framework/views,logs} "$WORK/bootcache"
# Never copy the project's bootstrap/cache: a cached config.php would point Laravel at the real MySQL.
[ -f "$WORK/bootcache/config.php" ] && { echo "Unexpected config cache in $WORK/bootcache; delete it first"; exit 1; }
[ -d "$WORK/node_modules/playwright-core" ] || (cd "$WORK" && npm init -y >/dev/null && npm i playwright-core@1.62.1 >/dev/null)
cp "$TOOLS/shoot.mjs" "$WORK/shoot.mjs"

[ -f "$WORK/guide.env" ] || cat > "$WORK/guide.env" <<EOF
APP_NAME=Azuranzee
APP_ENV=local
APP_KEY=base64:$(head -c32 /dev/urandom | base64)
APP_DEBUG=false
APP_URL=http://127.0.0.1:8000
DB_CONNECTION=sqlite
DB_DATABASE=$WORK/guide.sqlite
DWH_DB_CONNECTION=sqlite
DWH_DB_DATABASE=$WORK/none.sqlite
MSO_DB_CONNECTION=sqlite
MSO_DB_DATABASE=$WORK/none.sqlite
SESSION_DRIVER=file
# array: no login rate-limit carry-over between runs (Filament allows 5 logins/min).
CACHE_STORE=array
QUEUE_CONNECTION=database
MAIL_MAILER=log
LOG_CHANNEL=single
WHATSAPP_API_ENABLED=false
CORE_BANKING_BASE_URL=http://127.0.0.1:9
CONTRACT_OUTSTANDING_BASE_URL=http://127.0.0.1:9
FINCLOUD_WEB_BASE_URL=http://127.0.0.1:9
EOF
: > "$WORK/guide.sqlite"
: > "$WORK/none.sqlite"

sandbox() {
  bwrap --ro-bind / / --dev /dev --proc /proc --tmpfs /tmp \
    --unshare-net --unshare-pid --die-with-parent \
    --bind "$WORK" "$WORK" \
    --bind "$WORK/storage" "$T/storage" \
    --bind "$WORK/bootcache" "$T/bootstrap/cache" \
    --ro-bind "$WORK/guide.env" "$T/.env" \
    --bind "$T/docs/user-guide/img" "$T/docs/user-guide/img" \
    --setenv CHROME "$CHROME" \
    --chdir "$T" "$@"
}

sandbox bash -euo pipefail -c "
  php artisan migrate:fresh --force --seed >/dev/null
  php docs/user-guide/_tools/seed-demo.php
  php docs/user-guide/_tools/ids.php > '$WORK/ids.json'
  PHP_CLI_SERVER_WORKERS=4 php artisan serve --host=127.0.0.1 --port=8000 >'$WORK/serve.log' 2>&1 &
  for i in \$(seq 50); do curl -sf -o /dev/null http://127.0.0.1:8000/admin/login && break; sleep 0.2; done
  node '$WORK/shoot.mjs' '$TOOLS/shots.mjs' '$T/docs/user-guide/img' '$WORK/ids.json' '${1:-}'
"
