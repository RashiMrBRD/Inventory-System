#!/bin/bash
# Docker entrypoint script for Inventory Management System
# This script ensures proper permissions and starts Apache

set -e

echo "Starting Inventory Management System..."

# Generate deployment-specific Apache settings. Proxy entries are restricted to
# IP/CIDR characters so environment values cannot inject Apache directives.
echo "Configuring Apache deployment settings..."
app_domain="${APP_DOMAIN:-localhost}"
if printf '%s' "$app_domain" | grep -Eq '^[A-Za-z0-9][A-Za-z0-9.-]*[A-Za-z0-9]$|^[A-Za-z0-9]$'; then
    printf 'ServerName %s\n' "$app_domain" > /etc/apache2/conf-available/servername.conf
else
    echo "Invalid APP_DOMAIN '$app_domain'; falling back to localhost"
    printf 'ServerName localhost\n' > /etc/apache2/conf-available/servername.conf
fi
a2enconf servername >/dev/null 2>&1 || true

{
    printf 'RemoteIPHeader X-Forwarded-For\n'
    printf '%s' "${TRUSTED_PROXIES:-}" | tr ', ' '\n\n' | while IFS= read -r proxy; do
        [ -z "$proxy" ] && continue
        if printf '%s' "$proxy" | grep -Eq '^[0-9A-Fa-f:./]+$'; then
            printf 'RemoteIPTrustedProxy %s\n' "$proxy"
        else
            echo "Ignoring invalid TRUSTED_PROXIES entry: $proxy" >&2
        fi
    done
} > /etc/apache2/conf-available/remoteip.conf
a2enconf remoteip >/dev/null 2>&1 || true

# Fix permissions for mounted volumes
echo "Setting up directory permissions..."
chown -R www-data:www-data /var/www/html/var/logs /var/www/html/var/sessions /var/www/html/var/cache 2>/dev/null || true
chmod -R 775 /var/www/html/var/logs /var/www/html/var/sessions 2>/dev/null || true
chmod -R 755 /var/www/html/var/cache 2>/dev/null || true

# Ensure session directory is writable
if [ -d "/var/www/html/var/sessions" ]; then
    echo "Session directory ready: /var/www/html/var/sessions"
else
    echo "Warning: Session directory not found!"
    mkdir -p /var/www/html/var/sessions
    chown www-data:www-data /var/www/html/var/sessions
    chmod 775 /var/www/html/var/sessions
fi

# Ensure logs directory is writable
if [ -d "/var/www/html/var/logs" ]; then
    echo "Logs directory ready: /var/www/html/var/logs"
else
    echo "Warning: Logs directory not found!"
    mkdir -p /var/www/html/var/logs
    chown www-data:www-data /var/www/html/var/logs
    chmod 775 /var/www/html/var/logs
fi

# Check if vendor directory exists
if [ ! -d "/var/www/html/vendor" ]; then
    echo "Warning: vendor directory not found! Run composer install on the host."
fi

echo "All checks passed. Starting Apache..."

# Execute the main container command
exec "$@"
