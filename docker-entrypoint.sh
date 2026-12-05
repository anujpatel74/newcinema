#!/bin/bash
set -e

# ========================================================
# CINEMA BOOKING - Railway Container Entrypoint
# Dynamically binds Apache to Railway's $PORT and ensures
# exactly one MPM is loaded to prevent AH00534.
# ========================================================

# 1. Enforce single MPM configuration (Permanent Fix for AH00534)
MPM_LOAD_COUNT=$(find /etc/apache2/mods-enabled/ -name "mpm_*.load" 2>/dev/null | wc -l)
if [ "$MPM_LOAD_COUNT" -ne 1 ]; then
    echo "[ENTRYPOINT] Detected $MPM_LOAD_COUNT MPM modules loaded. Enforcing exactly one (mpm_prefork)..."
    rm -f /etc/apache2/mods-enabled/mpm_*.load /etc/apache2/mods-enabled/mpm_*.conf
    a2dismod -f mpm_event mpm_worker 2>/dev/null || true
    a2enmod mpm_prefork
fi

# 2. Dynamic Port Binding (Railway injects $PORT, fallback to 80)
APP_PORT="${PORT:-80}"
if ! echo "$APP_PORT" | grep -Eq '^[0-9]+$' || [ "$APP_PORT" -lt 1 ] || [ "$APP_PORT" -gt 65535 ]; then
    echo "[ENTRYPOINT FATAL] Invalid PORT value '${APP_PORT}' (must be 1..65535)." >&2
    exit 1
fi
echo "[ENTRYPOINT] Binding Apache to 0.0.0.0:${APP_PORT}..."

# Update ports.conf to listen on 0.0.0.0:${APP_PORT}
if [ -f /etc/apache2/ports.conf ]; then
    sed -i "s/^[[:space:]]*Listen[[:space:]].*/Listen 0.0.0.0:${APP_PORT}/g" /etc/apache2/ports.conf
fi

# Update default VirtualHost to listen on *:${APP_PORT}
if [ -f /etc/apache2/sites-available/000-default.conf ]; then
    sed -i "s/<VirtualHost \*:[0-9]\+>/<VirtualHost \*:${APP_PORT}>/g" /etc/apache2/sites-available/000-default.conf
fi

# Ensure AllowOverride All on /var/www/html so .htaccess rules are executed
sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

# Verify Apache actually configured the target port
if [ -f /etc/apache2/ports.conf ] && ! grep -Eq "Listen[[:space:]]+0\.0\.0\.0:${APP_PORT}" /etc/apache2/ports.conf; then
    echo "[ENTRYPOINT FATAL] Apache ports.conf failed to bind port ${APP_PORT}." >&2
    exit 1
fi

# 3. Verify Apache Configuration syntax before startup
echo "[ENTRYPOINT] Running Apache syntax verification (apache2ctl configtest)..."
if ! apache2ctl configtest; then
    echo "[ENTRYPOINT FATAL] Apache configuration test failed! Exiting." >&2
    exit 1
fi
echo "[ENTRYPOINT] Apache syntax OK on port ${APP_PORT}."

# 4. Require database configuration, validate URL/fields (no secret logs), and run migrations (fail-closed)
if [ -z "$MYSQLHOST" ] && [ -z "$MYSQL_URL" ] && [ -z "$DB_HOST" ] && [ -z "$DATABASE_URL" ]; then
    echo "[ENTRYPOINT FATAL] Mandatory production database environment variables missing (set MYSQLHOST, DB_HOST, MYSQL_URL, or DATABASE_URL). Refusing to start." >&2
    exit 1
fi

if ! php /var/www/html/database/check-config.php; then
    echo "[ENTRYPOINT FATAL] Database configuration validation failed. Refusing to start." >&2
    exit 1
fi

echo "[ENTRYPOINT] Database environment variables detected. Waiting for MySQL readiness & running migrations..."
MAX_RETRIES=15
RETRY_COUNT=0
MIGRATE_OK=0

while [ $RETRY_COUNT -lt $MAX_RETRIES ]; do
    if php /var/www/html/database/migrate.php; then
        MIGRATE_OK=1
        break
    fi
    RETRY_COUNT=$((RETRY_COUNT + 1))
    echo "[ENTRYPOINT] Migration attempt ${RETRY_COUNT}/${MAX_RETRIES} failed. Retrying in 2s..."
    sleep 2
done

if [ "$MIGRATE_OK" -ne 1 ]; then
    echo "[ENTRYPOINT FATAL] Database migrations failed after ${MAX_RETRIES} attempts. Refusing to start web server." >&2
    exit 1
fi
echo "[ENTRYPOINT] Database migrations and schema verification succeeded."

# 5. Normalize arguments and start Apache web server in foreground
if [ "$1" = "/usr/local/bin/docker-entrypoint.sh" ] || [ "$1" = "docker-entrypoint.sh" ]; then
    shift
fi

if [ $# -eq 0 ]; then
    set -- apache2-foreground
fi

echo "[ENTRYPOINT] Launching Apache in foreground mode on port ${APP_PORT}..."
exec "$@"
