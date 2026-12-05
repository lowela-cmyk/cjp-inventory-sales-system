#!/usr/bin/env bash
set -euo pipefail

# Reusable Hostinger deployment script for CJP Southern Star OPC (flattened public_html layout).
# No secrets are stored in this file. Each site lives on its own Hostinger account; pick one with --site.

SITE=""
DEPLOY_PORT="${DEPLOY_PORT:-65002}"
SSH_KEY="${SSH_KEY:-$HOME/.ssh/cjp_hostinger}"
PHP_BIN="${PHP_BIN:-/opt/alt/php83/usr/bin/php}"
MYSQLDUMP_BIN="${MYSQLDUMP_BIN:-/usr/bin/mysqldump}"
ZIP_PATH="${ZIP_PATH:-$HOME/Desktop/cjp-hostinger.zip}"
BUILD_ZIP=0
HOST_ARG=""

usage() {
    cat <<EOF
Usage: $(basename "$0") --site <domain> [--host <server-ip>] [--zip <path>] [--build]

Options:
  --site <domain>  Target site (required):
                     cjpwholesalemonitoring.online  (user u944374253, 153.92.8.204)
                     cjpfuelvision.online           (user u605447851, 46.202.186.136; account expired)
  --host <ip>      Override the site's SSH host/IP (or set DEPLOY_HOST)
  --zip <path>     Local deploy zip (default: ~/Desktop/cjp-hostinger.zip)
  --build          Build a fresh zip from git HEAD (vite build + composer --no-dev) before deploying
  -h, --help       Show this help

Environment overrides:
  DEPLOY_USER, DEPLOY_HOST, DEPLOY_PORT, SSH_KEY, APP_DIR, PHP_BIN, SITE_URL, ZIP_PATH
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --site) SITE="${2:-}"; shift 2 ;;
        --host) HOST_ARG="${2:-}"; shift 2 ;;
        --zip) ZIP_PATH="${2:-}"; shift 2 ;;
        --build) BUILD_ZIP=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage; exit 1 ;;
    esac
done

case "$SITE" in
    cjpwholesalemonitoring.online)
        SITE_USER="u944374253"; SITE_HOST="153.92.8.204" ;;
    cjpfuelvision.online)
        SITE_USER="u605447851"; SITE_HOST="46.202.186.136" ;;
    "")
        echo "Error: --site <domain> is required." >&2; usage; exit 1 ;;
    *)
        echo "Error: unknown site '$SITE'." >&2; usage; exit 1 ;;
esac

DEPLOY_USER="${DEPLOY_USER:-$SITE_USER}"
DEPLOY_HOST="${HOST_ARG:-${DEPLOY_HOST:-$SITE_HOST}}"
APP_DIR="${APP_DIR:-domains/${SITE}/public_html}"
SITE_URL="${SITE_URL:-https://${SITE}}"

echo "==> Target: ${SITE_URL} (${DEPLOY_USER}@${DEPLOY_HOST}:${DEPLOY_PORT}, ~/${APP_DIR})"

if [[ ! -f "$SSH_KEY" ]]; then
    echo "Error: SSH key not found at $SSH_KEY" >&2
    exit 1
fi

if [[ "$BUILD_ZIP" -eq 1 ]]; then
    echo "==> Building Vite production assets and clean Hostinger zip at $ZIP_PATH..."
    npm run build
    BUILD_TMP="$(mktemp -d)"
    trap 'rm -rf "$BUILD_TMP"' EXIT
    git archive HEAD | tar -x -C "$BUILD_TMP"
    cp -R public/build "$BUILD_TMP/public/build"
    mkdir -p "$BUILD_TMP/storage/app/private" "$BUILD_TMP/storage/app/public" \
        "$BUILD_TMP/storage/framework/cache/data" "$BUILD_TMP/storage/framework/sessions" \
        "$BUILD_TMP/storage/framework/testing" "$BUILD_TMP/storage/framework/views" \
        "$BUILD_TMP/storage/logs"
    (cd "$BUILD_TMP" && composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader)
    rm -f "$ZIP_PATH"
    (cd "$BUILD_TMP" && zip -qr "$ZIP_PATH" .)
fi

if [[ ! -f "$ZIP_PATH" ]]; then
    echo "Error: deploy zip not found at $ZIP_PATH (pass --build or --zip <path>)." >&2
    exit 1
fi

if unzip -Z1 "$ZIP_PATH" | grep -qE '(^|/)\.env$'; then
    echo "Refusing to deploy: .env found inside $ZIP_PATH" >&2
    exit 1
fi

SSH_OPTS=(-i "$SSH_KEY" -p "$DEPLOY_PORT" -o BatchMode=yes -o ConnectTimeout=15)
REMOTE="${DEPLOY_USER}@${DEPLOY_HOST}"
TS="$(date +%Y%m%d_%H%M%S)"
REMOTE_ZIP="cjp-deploy-${TS}.zip"
BACKUP_DIR="backups/${TS}"

echo "==> Step 1/2: Read-only preflight check on ${REMOTE}..."
ssh "${SSH_OPTS[@]}" "$REMOTE" "
set -euo pipefail
APP=\"\$HOME/${APP_DIR}\"
test -d \"\$APP\"
test -f \"\$APP/.env\"
test -x \"$PHP_BIN\"
test -x \"$MYSQLDUMP_BIN\"
\"$PHP_BIN\" -v | head -n 1
cd \"\$APP\" && \"$PHP_BIN\" artisan migrate:status >/dev/null
echo \"PREFLIGHT_OK\"
"

echo "==> Step 3: Creating server backup in ~/${BACKUP_DIR}/..."
ssh "${SSH_OPTS[@]}" "$REMOTE" "
set -euo pipefail
APP=\"\$HOME/${APP_DIR}\"
BKP=\"\$HOME/${BACKUP_DIR}\"
mkdir -p \"\$BKP\"

eval \"\$(\"$PHP_BIN\" -r '
\$lines = file(\"'\"\$APP\"'/.env\", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
foreach (\$lines as \$line) {
    if (\$line === \"\" || \$line[0] === \"#\" || !str_contains(\$line, \"=\")) continue;
    [\$k, \$v] = explode(\"=\", \$line, 2);
    \$k = trim(\$k); \$v = trim(\$v, \" \\\"\x27\");
    if (in_array(\$k, [\"DB_HOST\",\"DB_PORT\",\"DB_DATABASE\",\"DB_USERNAME\",\"DB_PASSWORD\"], true)) {
        echo \$k . \"=\" . escapeshellarg(\$v) . \"\n\";
    }
}
')\"

umask 077
CNF=\"\$(mktemp)\"
trap 'rm -f \"\$CNF\"' EXIT
cat > \"\$CNF\" <<EOF
[client]
host=\$DB_HOST
port=\$DB_PORT
user=\$DB_USERNAME
password=\$DB_PASSWORD
EOF

\"$MYSQLDUMP_BIN\" --defaults-extra-file=\"\$CNF\" --single-transaction --routines --triggers \"\$DB_DATABASE\" > \"\$BKP/db.sql\"
tail -n 3 \"\$BKP/db.sql\" | grep -q \"Dump completed\"
cp -a \"\$APP/.env\" \"\$BKP/.env\"
cp -a \"\$APP/storage\" \"\$BKP/storage\"
tar -czf \"\$BKP/app-code.tar.gz\" -C \"\$APP\" app bootstrap config database resources routes vendor build public 2>/dev/null || true
echo \"BACKUP_OK:\$BKP\"
"

echo "==> Step 4: Uploading zip and deploying into ~/${APP_DIR}..."
scp -P "$DEPLOY_PORT" -i "$SSH_KEY" -o BatchMode=yes -o ConnectTimeout=15 "$ZIP_PATH" "${REMOTE}:~/${REMOTE_ZIP}"

PREV_LINES="$(ssh "${SSH_OPTS[@]}" "$REMOTE" "
set -euo pipefail
APP=\"\$HOME/${APP_DIR}\"
LOG_FILE=\"\$APP/storage/logs/laravel.log\"
PREV=0
if [ -f \"\$LOG_FILE\" ]; then PREV=\$(wc -l < \"\$LOG_FILE\"); fi
echo \"\$PREV\"
")"

deploy_remote() {
    ssh "${SSH_OPTS[@]}" "$REMOTE" "
set -euo pipefail
APP=\"\$HOME/${APP_DIR}\"
BKP=\"\$HOME/${BACKUP_DIR}\"
ZIP=\"\$HOME/${REMOTE_ZIP}\"

cd \"\$APP\"
\"$PHP_BIN\" artisan down || true

# Preserve flattened public_html index.php and .htaccess
unzip -oq \"\$ZIP\" -x index.php .htaccess -d \"\$APP\"

# Flattened layout: public/ files must also exist in the document root (logo, favicon, robots)
mkdir -p \"\$APP/images\"
cp -Rf \"\$APP/public/images/.\" \"\$APP/images/\"
cp -f \"\$APP/public/favicon.ico\" \"\$APP/public/robots.txt\" \"\$APP/\"

# Sync public/build/ -> build/ safely, then prune stale assets not in manifest.json
mkdir -p \"\$APP/build/assets\"
cp -Rf \"\$APP/public/build/.\" \"\$APP/build/\"
KEEP=\"\$(\"${PHP_BIN}\" -r '\$m = json_decode(file_get_contents(\$argv[1]), true); foreach (\$m as \$e) { echo \$e[\"file\"] . \"\n\"; foreach (\$e[\"css\"] ?? [] as \$c) echo \$c . \"\n\"; }' \"\$APP/build/manifest.json\")\"
for dir in \"\$APP/build\" \"\$APP/public/build\"; do
    find \"\$dir\" -mindepth 1 -type f | while read -r f; do
        rel=\"\${f#\$dir/}\"
        [ \"\$rel\" = \"manifest.json\" ] && continue
        if ! printf \"%s\n\" \"\$KEEP\" | grep -Fxq \"\$rel\"; then
            rm -f \"\$f\"
        fi
    done
done

# Restore .env and storage from backup
cp -a \"\$BKP/.env\" \"\$APP/.env\"
cp -a \"\$BKP/storage/.\" \"\$APP/storage/\"
chmod -R 775 \"\$APP/storage\" \"\$APP/bootstrap/cache\"

\"$PHP_BIN\" artisan migrate --force
\"$PHP_BIN\" artisan optimize:clear
\"$PHP_BIN\" artisan optimize
\"$PHP_BIN\" artisan up
rm -f \"\$ZIP\"
"
}

rollback_remote() {
    echo "!! Deployment or verification failed — rolling back from ~/${BACKUP_DIR} and bringing app up..." >&2
    ssh "${SSH_OPTS[@]}" "$REMOTE" "
set -euo pipefail
APP=\"\$HOME/${APP_DIR}\"
BKP=\"\$HOME/${BACKUP_DIR}\"
rm -f \"\$HOME/${REMOTE_ZIP}\"
if [ -f \"\$BKP/app-code.tar.gz\" ]; then
    tar -xzf \"\$BKP/app-code.tar.gz\" -C \"\$APP\"
fi
cp -a \"\$BKP/.env\" \"\$APP/.env\"
cp -a \"\$BKP/storage/.\" \"\$APP/storage/\"
cd \"\$APP\"
\"$PHP_BIN\" artisan optimize:clear || true
\"$PHP_BIN\" artisan up || true
" >&2
}

if ! deploy_remote; then
    rollback_remote
    exit 1
fi

echo "==> Step 5: Verifying live URLs and logs..."
LOGIN_CODE="$(curl -s -o /dev/null -w "%{http_code}" "${SITE_URL}/login")"
echo "  /login => HTTP ${LOGIN_CODE}"
if [[ "$LOGIN_CODE" != "200" ]]; then
    rollback_remote
    exit 1
fi

LOGO_CODE="$(curl -s -o /dev/null -w "%{http_code}" "${SITE_URL}/images/cjp-logo.png")"
echo "  /images/cjp-logo.png => HTTP ${LOGO_CODE}"
if [[ "$LOGO_CODE" != "200" ]]; then
    echo "Error: logo not served from the document root" >&2
    rollback_remote
    exit 1
fi

for blocked_path in \
    "/.env" \
    "/storage/logs/laravel.log" \
    "/composer.json" \
    "/artisan" \
    "/vendor/autoload.php" \
    "/app/Models/User.php" \
    "/database/" \
    "/config/app.php" \
    "/routes/web.php" \
    "/.hostinger/" \
    "/CLAUDE.md" \
    "/public/index.php" \
    "/templates/"; do
    code="$(curl -s -o /dev/null -w "%{http_code}" "${SITE_URL}${blocked_path}")"
    echo "  ${blocked_path} => HTTP ${code}"
    if [[ "$code" != "403" && "$code" != "404" ]]; then
        echo "Error: ${blocked_path} returned HTTP ${code} (expected 403/404)" >&2
        rollback_remote
        exit 1
    fi
done

echo "==> Checking new log lines after line ${PREV_LINES}..."
ssh "${SSH_OPTS[@]}" "$REMOTE" "
APP=\"\$HOME/${APP_DIR}\"
if [ -f \"\$APP/storage/logs/laravel.log\" ]; then
    tail -n +$((PREV_LINES + 1)) \"\$APP/storage/logs/laravel.log\" | tail -n 20 || true
fi
"

echo "DEPLOY_SUCCESS (backup kept at ~/${BACKUP_DIR})"
