#!/usr/bin/env bash
set -euo pipefail

HTPASSWD_FILE="/var/www/.htpasswd"
HTACCESS_FILE="/var/www/html/.htaccess"

# 1. Configure Apache Basic Authentication outside the web root
if [ -n "${CHRONOSQL_AUTH_USER:-}" ] && [ -n "${CHRONOSQL_AUTH_PASS:-}" ]; then
    htpasswd -cbB "$HTPASSWD_FILE" "$CHRONOSQL_AUTH_USER" "$CHRONOSQL_AUTH_PASS" >/dev/null 2>&1
    chown root:www-data "$HTPASSWD_FILE"
    chmod 640 "$HTPASSWD_FILE"

    cat <<EOF > "$HTACCESS_FILE"
# Protect ChronoSQL UI and API endpoints with Apache Basic Authentication
AuthType Basic
AuthName "ChronoSQL - Restricted DBA Area"
AuthUserFile "${HTPASSWD_FILE}"
Require valid-user

# Block direct HTTP access to configuration, environment, and hidden files
<FilesMatch "^(config(\.example)?\.php|chronosql-config(\.sample)?\.php|\.env|\.ht.*|composer\.(json|lock))$">
    Require all denied
</FilesMatch>

# Disable directory listing
Options -Indexes
EOF
else
    echo "[ChronoSQL] WARNING: CHRONOSQL_AUTH_USER or CHRONOSQL_AUTH_PASS not set. Starting without Basic Auth." >&2
    cat <<'EOF' > "$HTACCESS_FILE"
# Block direct HTTP access to configuration, environment, and hidden files
<FilesMatch "^(config(\.example)?\.php|chronosql-config(\.sample)?\.php|\.env|\.ht.*|composer\.(json|lock))$">
    Require all denied
</FilesMatch>

# Disable directory listing
Options -Indexes
EOF
fi

chown www-data:www-data "$HTACCESS_FILE"
chmod 644 "$HTACCESS_FILE"

# 2. Ensure cache directory exists and is writable by Apache
mkdir -p /var/www/html/cache
chown -R www-data:www-data /var/www/html/cache
chmod 770 /var/www/html/cache

# 3. Hand off to Apache foreground process
exec "$@"