#!/usr/bin/env bash
#
# deploy.sh — Deploy folio-report-explorer on a bare-metal RHEL server.
#
# The repo itself lives at /var/www/html/folio-report-explorer/ and IS the
# web root for the app. Built frontend assets, the api/ symlink, and .htaccess
# all live at the repo root level.
#
# Usage:
#   cd /var/www/html/folio-report-explorer
#   bash deploy.sh
#
# Prerequisites:
#   - PHP 7.2+ with pdo_pgsql, pdo_mysql, curl, mbstring
#   - Node.js 18+
#   - MySQL/MariaDB with the app database created (see mysql/init.sql)
#   - Apache serving /var/www/html with AllowOverride All
#   - A .env file in this directory (copy from .env.example)
#
set -euo pipefail

readonly DEPLOY_SELF_RELOADED_GUARD="${DEPLOY_SCRIPT_RELOADED:-}"
unset DEPLOY_SCRIPT_RELOADED

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

# ── Load .env ──────────────────────────────────────────────────────
if [ ! -f .env ]; then
    echo "ERROR: .env file not found. Copy .env.example to .env and fill in values."
    exit 1
fi
set -a
source .env
set +a
unset DEPLOY_SCRIPT_RELOADED

# Defaults
APP_BASE_PATH="${APP_BASE_PATH:-}"
if [ -n "$APP_BASE_PATH" ] && [ "$APP_BASE_PATH" != "/" ]; then
    case "$APP_BASE_PATH" in
        /*) ;;
        *) APP_BASE_PATH="/$APP_BASE_PATH" ;;
    esac
    APP_BASE_PATH="${APP_BASE_PATH%/}"
else
    APP_BASE_PATH=""
fi

VITE_BASE_PATH="${VITE_BASE_PATH:-}"
if [ -z "$VITE_BASE_PATH" ]; then
    if [ -n "$APP_BASE_PATH" ]; then
        VITE_BASE_PATH="$APP_BASE_PATH/"
    else
        VITE_BASE_PATH="/"
    fi
else
    case "$VITE_BASE_PATH" in
        /*) ;;
        *) VITE_BASE_PATH="/$VITE_BASE_PATH" ;;
    esac
    case "$VITE_BASE_PATH" in
        */) ;;
        *) VITE_BASE_PATH="$VITE_BASE_PATH/" ;;
    esac
fi

echo "=== Folio Report Explorer Deploy ==="
echo "  Repo/Web root: $SCRIPT_DIR"
echo "  Base path:     ${APP_BASE_PATH:-/ (root)}"
echo "  Vite base:     $VITE_BASE_PATH"
echo ""

if [ -z "$APP_BASE_PATH" ] && [ "$VITE_BASE_PATH" = "/" ]; then
    SUGGESTED_BASE="/$(basename "$SCRIPT_DIR")"
    echo "WARNING: APP_BASE_PATH is unset, so the frontend is being built for root (/)."
    echo "         If this app is served from a subpath, set APP_BASE_PATH=$SUGGESTED_BASE in .env and rerun deploy."
    echo ""
fi

if [ -n "$APP_BASE_PATH" ] && [ "$VITE_BASE_PATH" != "$APP_BASE_PATH/" ]; then
    echo "WARNING: VITE_BASE_PATH ($VITE_BASE_PATH) does not match APP_BASE_PATH ($APP_BASE_PATH)."
    echo "         Frontend assets may 404 if these diverge on a subpath deploy."
fi

# ── 1. Pull latest code ────────────────────────────────────────────
if [ -n "$DEPLOY_SELF_RELOADED_GUARD" ]; then
    echo "→ Pulled already; continuing with the updated deploy.sh."
else
    echo "→ Pulling latest code..."
    DEPLOY_CHECKSUM_BEFORE="$(cksum "$SCRIPT_DIR/deploy.sh")"
    git pull origin main
    DEPLOY_CHECKSUM_AFTER="$(cksum "$SCRIPT_DIR/deploy.sh")"
    if [ "$DEPLOY_CHECKSUM_BEFORE" != "$DEPLOY_CHECKSUM_AFTER" ]; then
        echo "→ deploy.sh changed in this pull; restarting it..."
        DEPLOY_SCRIPT_RELOADED=1 exec bash "$SCRIPT_DIR/deploy.sh" ${1+"$@"}
    fi
fi

# ── 2. Install Composer (local phar) if needed ─────────────────────
if [ ! -f composer.phar ]; then
    echo "→ Installing Composer..."
    php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
    php composer-setup.php --quiet
    rm composer-setup.php
fi

# ── 3. Install PHP dependencies ───────────────────────────────────
echo "→ Installing backend dependencies..."
cd backend
php "$SCRIPT_DIR/composer.phar" install --no-dev --optimize-autoloader --no-interaction 2>&1 | tail -3
cd "$SCRIPT_DIR"

# ── 4. Build frontend ─────────────────────────────────────────────
echo "→ Installing frontend dependencies..."
cd frontend
npm ci --ignore-scripts 2>&1 | tail -3

echo "→ Building frontend (base path: $VITE_BASE_PATH)..."
VITE_BASE_PATH="$VITE_BASE_PATH" npx vite build 2>&1 | tail -5
cd "$SCRIPT_DIR"

# ── 5. Copy built frontend into repo root ─────────────────────────
echo "→ Copying frontend build to repo root..."

# Copy index.html to repo root
cp frontend/dist/index.html "$SCRIPT_DIR/index.html"

# Copy assets directory
rm -rf "$SCRIPT_DIR/assets"
cp -r frontend/dist/assets "$SCRIPT_DIR/assets"

# Copy any other static files from dist (favicon, etc.)
for f in frontend/dist/*; do
    fname=$(basename "$f")
    if [ "$fname" != "index.html" ] && [ "$fname" != "assets" ]; then
        cp -r "$f" "$SCRIPT_DIR/$fname"
    fi
done

# Create api/ symlink pointing to backend/web/ (if not already there)
if [ ! -L "$SCRIPT_DIR/api" ]; then
    ln -s "$SCRIPT_DIR/backend/web" "$SCRIPT_DIR/api"
fi

# ── 6. Ensure writable directories ────────────────────────────────
echo "→ Setting permissions..."
if ! mkdir -p backend/runtime/cache backend/runtime/logs backend/data; then
    echo "WARNING: Could not create one or more runtime/data directories; continuing."
fi

DEPLOY_UID="$(id -u)"
chmod_owned_entries() {
    local path="$1"
    local mode="$2"
    local recursive="$3"
    local find_scope=("$path")
    local owned_count
    local other_count

    if [ ! -e "$path" ]; then
        return 0
    fi

    if [ "$recursive" != "true" ]; then
        find_scope+=(-maxdepth 0)
    fi

    owned_count=$(find "${find_scope[@]}" -user "$DEPLOY_UID" -print 2>/dev/null | wc -l | tr -d '[:space:]' || true)
    other_count=$(find "${find_scope[@]}" ! -user "$DEPLOY_UID" -print 2>/dev/null | wc -l | tr -d '[:space:]' || true)

    if [ "$owned_count" -gt 0 ]; then
        if [ "$recursive" = "true" ]; then
            if ! find "$path" -user "$DEPLOY_UID" -exec chmod "$mode" {} +; then
                echo "WARNING: Could not set permissions on $owned_count owned item(s) under $path; continuing."
            fi
        elif ! chmod "$mode" "$path"; then
            echo "WARNING: Could not set permissions on $owned_count owned item(s) at $path; continuing."
        fi
    fi

    if [ "$other_count" -gt 0 ]; then
        echo "WARNING: Skipped permissions for $other_count item(s) under $path not owned by deploy user; continuing."
    fi
}

chmod_owned_entries backend/runtime 775 true
chmod_owned_entries backend/data 775 false

# Create settings.json if it doesn't exist (will be populated via the web UI)
if [ ! -f backend/data/settings.json ]; then
    if ! printf '{}\n' > backend/data/settings.json; then
        echo "WARNING: Could not create backend/data/settings.json; continuing."
    fi
fi
chmod_owned_entries backend/data/settings.json 664 false

# ── 7. Load .env vars for PHP (create a runtime env loader) ───────
ENV_PHP="$SCRIPT_DIR/backend/config/env.php"
cat > "$ENV_PHP" << 'ENVPHP'
<?php
/**
 * Auto-generated by deploy.sh — loads .env values into PHP environment.
 * This file is read by the Yii2 entry point on bare-metal deploys.
 */
$envFile = dirname(dirname(__DIR__)) . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (strpos($line, '=') === false) continue;
        list($key, $value) = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (getenv($key) === false) {
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }
}
// Always force production mode on bare-metal — JWT auth must never be bypassed.
putenv('YII_ENV=prod');
$_ENV['YII_ENV'] = 'prod';
$_SERVER['YII_ENV'] = 'prod';
ENVPHP
echo "→ Generated env.php loader"

# ── 8. Generate JWT secret if not set ──────────────────────────────
if ! grep -q '^JWT_SECRET=' .env 2>/dev/null; then
    JWT_SECRET=$(php -r 'echo bin2hex(random_bytes(32));')
    echo "JWT_SECRET=$JWT_SECRET" >> .env
    echo "→ Generated JWT_SECRET and added to .env"
fi

# ── 9. Run database migrations ─────────────────────────────────────
echo "→ Auditing migrations..."
php backend/yii migration/audit

echo "→ Running migrations..."
php backend/yii migration/run

# ── 9a. Backfill Ask AI history group keys for existing runs ─────────
echo "→ Backfilling Ask AI history group keys..."
if php backend/yii history-group/backfill-questions; then
    echo "  Ask AI history backfill finished."
else
    echo "  WARNING: Ask AI history backfill did not finish; it is safe to rerun (php backend/yii history-group/backfill-questions)."
fi

# ── 9b. Refresh JSON-first reference bundle used by NL2SQL resolution ───
echo "→ Refreshing NL2SQL JSON reference bundle..."
if php backend/yii reference-cache/write-json; then
    echo "  Refreshed: backend/data/reference_cache.json"
else
    echo "  WARNING: Could not refresh JSON reference bundle; using existing committed cache file."
fi

echo "→ Refreshing local FOLIO reference cache..."
if php backend/yii reference-cache/refresh; then
    echo "  Refreshed: local reference cache"
else
    echo "  WARNING: Could not refresh local reference cache; Ask will continue without local reference-store matches."
fi

# ── 10. Seed database (idempotent — uses REPLACE INTO) ─────────────
if [ "${SEED_DB:-false}" = "true" ]; then
    echo "→ Seeding database..."

    MYSQL_HOST="${MYSQL_HOST:-localhost}"
    MYSQL_CMD="mysql -h $MYSQL_HOST -u ${MYSQL_USER:-folio_app} -p${MYSQL_PASSWORD:-folio_app_pass} ${MYSQL_DATABASE:-folio_report_explorer}"
    $MYSQL_CMD < mysql/init.sql
    $MYSQL_CMD < mysql/seed_reports.sql
    $MYSQL_CMD < mysql/seed_training_hints.sql
    $MYSQL_CMD < mysql/seed_saved_queries.sql
    echo "  Loaded: reports, training hints, saved queries"
fi

# ── 11. Restart workers when no jobs are active ─────────────────────
WORKER_UNITS=(
    folio-report-explorer-query-worker.service
    folio-report-explorer-export-worker.service
)
print_worker_manual_command() {
    echo "    sudo systemctl restart $1"
}
print_worker_manual_commands() {
    for worker_unit in "${WORKER_UNITS[@]}"; do
        print_worker_manual_command "$worker_unit"
    done
}
restart_worker() {
    local worker_unit="$1"
    if sudo -n systemctl restart "$worker_unit" </dev/null; then
        echo "  Restarted $worker_unit."
    else
        echo "  WARNING: could not restart $worker_unit; run: sudo systemctl restart $worker_unit"
    fi
}
report_worker_check_failure() {
    local job_check_status="$1"
    local worker_unit="$2"
    if [ "$job_check_status" -eq 3 ]; then
        echo "  Skipped worker restart for $worker_unit: jobs are running (see above). Restart it when they finish:"
    else
        echo "  WARNING: could not check for running jobs; worker restart for $worker_unit skipped. Restart it by hand:"
    fi
    print_worker_manual_command "$worker_unit"
}

echo "→ Checking active jobs before restarting workers..."
if php backend/yii deploy/active-jobs; then
    restart_worker "${WORKER_UNITS[0]}"
    if php backend/yii deploy/active-jobs; then
        restart_worker "${WORKER_UNITS[1]}"
    else
        JOB_CHECK_STATUS=$?
        report_worker_check_failure "$JOB_CHECK_STATUS" "${WORKER_UNITS[1]}"
    fi
else
    JOB_CHECK_STATUS=$?
    if [ "$JOB_CHECK_STATUS" -eq 3 ]; then
        echo "  Skipped worker restart: jobs are running (see above). Restart both workers when they finish:"
    else
        echo "  WARNING: could not check for running jobs; worker restart skipped. Restart both workers by hand:"
    fi
    print_worker_manual_commands
fi

# ── Done ───────────────────────────────────────────────────────────
echo ""
echo "=== Deploy complete! ==="
echo "  URL: https://$(hostname)/${APP_BASE_PATH#/}"
echo ""
echo "  First deploy? Run with SEED_DB=true to load all data:"
echo "    SEED_DB=true bash deploy.sh"
echo ""
echo "  Auth setup: admin/.htaccess handles Shibboleth protection."
echo "  Ensure mod_shib is loaded and Apache allows .htaccess overrides."
echo ""
echo "  Ensure these are set in .env:"
echo "    JWT_SECRET=...          (auto-generated on first deploy)"
echo "    VITE_AUTH_ENABLED=true  (enables frontend auth)"
echo ""
echo "  Data cleanup (add to cron):"
echo "    0 3 * * 0 cd $SCRIPT_DIR && php backend/yii cleanup/run"
echo ""
echo "  Worker processes (systemd), to restart by hand (if step 11 skipped or failed, or after .env changes):"
print_worker_manual_commands
echo "    Workers load .env only at start; restart them after deploys or .env changes."
echo ""
echo "  No systemd units? Fallback:"
echo "    QUERY_WORKER_COUNT=${QUERY_WORKER_COUNT:-2} QUERY_WORKER_MAX_FOLIO_JOBS=${QUERY_WORKER_MAX_FOLIO_JOBS:-${QUERY_WORKER_COUNT:-2}} bash worker.sh restart"
echo "    bash worker.sh export-start"
echo ""
