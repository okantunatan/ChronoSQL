# ==============================================================================
# ChronoSQL — Production Apache + PHP 8.3 Multi-DB Container Image
# Supports: SQL Server (pdo_sqlsrv), PostgreSQL, MySQL/MariaDB, SAP HANA (ODBC)
# ==============================================================================
FROM php:8.3-apache-bookworm

# Prevent interactive prompts during package installation
ENV DEBIAN_FRONTEND=noninteractive

# 1. Install base OS dependencies, unixODBC, and database client libraries
RUN apt-get update && apt-get install -y --no-install-recommends \
    gnupg2 \
    curl \
    ca-certificates \
    apt-transport-https \
    unixodbc \
    unixodbc-dev \
    libpq-dev \
    && rm -rf /var/lib/apt/lists/*

# 2. Install Microsoft ODBC Driver 18 for SQL Server
RUN curl -fsSL https://packages.microsoft.com/keys/microsoft.asc | gpg --dearmor -o /usr/share/keyrings/microsoft-prod.gpg \
    && curl -fsSL https://packages.microsoft.com/config/debian/12/prod.list > /etc/apt/sources.list.d/mssql-release.list \
    && apt-get update \
    && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 \
    && rm -rf /var/lib/apt/lists/*

# 3. Compile and enable PHP database extensions (MSSQL, PostgreSQL, MySQL, ODBC, OPcache)
RUN pecl install pdo_sqlsrv \
    && docker-php-ext-configure pdo_odbc --with-pdo-odbc=unixODBC,/usr \
    && docker-php-ext-install -j$(nproc) pdo_pgsql pdo_mysql pdo_odbc opcache \
    && docker-php-ext-enable pdo_sqlsrv

# 4. Optional SAP HANA Client (HDBODBC) auto-installation
# Place the Linux x86_64 SAP HANA Client (.tgz) inside ./drivers/ before building if needed
COPY drivers/ /tmp/drivers/
RUN set -eux; \
    HANA_PKG="$(find /tmp/drivers -maxdepth 1 -type f \( -name '*.tgz' -o -name '*.tar.gz' \) | head -n 1)"; \
    if [ -n "$HANA_PKG" ]; then \
        mkdir -p /tmp/hana_extract /opt/sap/hdbclient; \
        tar -xzf "$HANA_PKG" -C /tmp/hana_extract; \
        HDBINST="$(find /tmp/hana_extract -type f -name 'hdbinst' | head -n 1)"; \
        chmod +x "$HDBINST"; \
        "$HDBINST" --batch --path=/opt/sap/hdbclient; \
        printf "[HDBODBC]\nDescription = SAP HANA ODBC Driver\nDriver = /opt/sap/hdbclient/libodbcHDB.so\nSetup = /opt/sap/hdbclient/libodbcHDB.so\n" >> /etc/odbcinst.ini; \
    fi; \
    rm -rf /tmp/drivers /tmp/hana_extract

# 5. Harden Apache & PHP configuration
RUN a2enmod rewrite headers \
    && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && printf "ServerTokens Prod\nServerSignature Off\nServerName localhost\n" > /etc/apache2/conf-available/z-security-hardening.conf \
    && a2enconf z-security-hardening \
    && printf "expose_php = Off\ndisplay_errors = Off\nlog_errors = On\n" > /usr/local/etc/php/conf.d/chronosql-security.ini

# 6. Copy ChronoSQL application files and prepare cache directory
WORKDIR /var/www/html
COPY index.html api.php ./
COPY assets/ ./assets/

RUN mkdir -p /var/www/html/cache \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html \
    && chmod 770 /var/www/html/cache

# 7. Configure container entrypoint (strip Windows CRLF line endings automatically)
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 80
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]