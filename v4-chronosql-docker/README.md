# ChronoSQL — Docker Deployment Guide

ChronoSQL provides a production-hardened **Apache 2.4 + PHP 8.3** container (`php:8.3-apache-bookworm`) designed for isolated, reproducible, multi-database monitoring.

### Included in the Container Image

- **Runtime:** PHP 8.3 (Apache module + CLI for parallel workers) with Zend OPcache enabled.
- **Pre-installed Database Drivers:**
  - **SQL Server:** Microsoft ODBC Driver 18 (`msodbcsql18`) + `pdo_sqlsrv`
  - **PostgreSQL:** `pdo_pgsql`
  - **MySQL / MariaDB:** `pdo_mysql`
  - **ODBC:** `unixODBC` + `pdo_odbc`
  - **SAP HANA (Optional):** Automatic silent installation of SAP HANA Client (`HDBODBC`) during image build when provided in `./drivers/`.
- **Security Hardening:**
  - `ServerTokens Prod`, `ServerSignature Off`, and `expose_php = Off` (hides Apache/PHP version headers).
  - External read-only configuration mount (`/var/www/chronosql-config.php`) placed **outside** the web root (`/var/www/html`).
  - Auto-generated bcrypt HTTP Basic Authentication (`/var/www/.htpasswd`) and `.htaccess` access rules on container startup.

---

## 1. Prerequisites

- **Docker Engine** 24+ (Linux) or **Docker Desktop** (Windows / macOS)
- **Docker Compose v2** (`docker compose` CLI plugin)
- Network reachability from the Docker host to your monitored database servers (SQL Server, SAP HANA, PostgreSQL, MySQL) and optional local Ollama instance.

---

## 2. File Overview — What to Edit vs. What to Leave Untouched

Before starting, review which files require your attention in a Docker deployment:

| File / Folder | Action Required | Purpose in Docker |
| :--- | :--- | :--- |
| **`.env.example`** | **Copy to `.env` and edit** | Controls host port, Basic Auth username/password, timezone, and host path to your config file. |
| **`chronosql-config.sample.php`** | **Copy to `chronosql-config.php` and edit** | Defines your monitored database servers, credentials, schedules, and Ollama AI URL. Mounted read-only into the container. |
| **`drivers/`** | **Optional** | Place the official Linux x86_64 SAP HANA Client (`.tgz` / `.tar.gz`) here *before building* if you monitor SAP HANA. |
| **`.htaccess.example`** | **Do NOT use for Docker** | Template for non-Docker (XAMPP / bare-metal Apache) installs only. In Docker, `docker-entrypoint.sh` automatically generates `/var/www/html/.htaccess` on every startup. |
| **`Dockerfile`** | Leave as-is | Builds the hardened Apache/PHP image and installs database drivers. |
| **`docker-compose.yml`** | Leave as-is *(unless customizing networks/proxies)* | Orchestrates ports, environment variables, read-only config mount, cache volume, and `host.docker.internal`. |
| **`docker-entrypoint.sh`** | Leave as-is | Generates `/var/www/.htpasswd` and `/var/www/html/.htaccess` from `.env` variables at startup. |
| **`.dockerignore`** | Leave as-is | Prevents local secrets (`.env`, `chronosql-config.php`), cache, and logs from being baked into the Docker image. |

> **Important:** Never commit your local `.env`, `chronosql-config.php`, or SAP HANA `.tar.gz` driver archives to version control.

---

## 3. Initial Installation (Step-by-Step)

### Step 1: Create and Configure `.env`

Copy `.env.example` to `.env`:

```bash
# Linux / macOS
cp .env.example .env
```

```powershell
# Windows (PowerShell)
Copy-Item .env.example .env
```

Open `.env` and customize every value:

```dotenv
# Host port mapped to container port 80 (access via http://localhost:<PORT>)
CHRONOSQL_PORT=8080

# Apache Basic Authentication credentials (auto-generated into /var/www/.htpasswd)
CHRONOSQL_AUTH_USER=admin
CHRONOSQL_AUTH_PASS=ReplaceWith_StrongP@ssw0rd!

# Container OS timezone (should match 'timezone' in chronosql-config.php)
TZ=Europe/Zurich

# Path on the host machine to your real chronosql-config.php (mounted read-only)
CHRONOSQL_HOST_CONFIG=./chronosql-config.php
```

**Variable Reference:**
- **`CHRONOSQL_PORT`**: The port exposed on your Docker host. Change if `8080` is already in use.
- **`CHRONOSQL_AUTH_USER` / `CHRONOSQL_AUTH_PASS`**: Used by `docker-entrypoint.sh` to create a bcrypt-hashed `/var/www/.htpasswd` file outside `/var/www/html`. **Never keep the default password.**
- **`TZ`**: Sets container OS time so logs, schedules, and PHP timestamps align with your environment.
- **`CHRONOSQL_HOST_CONFIG`**: Relative (`./chronosql-config.php`) or absolute path (e.g., `/etc/chronosql/chronosql-config.php` or `C:/secure/chronosql-config.php`) to your configuration file on the host.

---

### Step 2: Create and Configure `chronosql-config.php`

Copy the sample configuration **before** starting Docker (if the file does not exist when Docker starts, Docker will create an empty directory instead of mounting a file):

```bash
# Linux / macOS
cp chronosql-config.sample.php chronosql-config.php
```

```powershell
# Windows (PowerShell)
Copy-Item chronosql-config.sample.php chronosql-config.php
```

Edit `chronosql-config.php` to add your database instances. Pay special attention to these **Docker-specific settings**:

| Setting | Required Docker Value | Explanation |
| :--- | :--- | :--- |
| **`timezone`** | Must match `TZ` in `.env` (e.g., `'Europe/Zurich'`) | Ensures timeline charts and container logs share the same timezone. |
| **`llm.base_url`** | `'http://host.docker.internal:11434'` | Inside a container, `127.0.0.1` points to the container itself, not your host. `docker-compose.yml` maps `host.docker.internal` to the host via `host-gateway`. |
| **`useWindowsAuth`** *(MSSQL)* | `false` | Linux containers do not support Windows Integrated Auth. Use a least-privilege SQL Server Login instead. |
| **`odbcDriver`** *(SAP HANA)* | `'HDBODBC'` | Matches the `[HDBODBC]` driver automatically registered in `/etc/odbcinst.ini` during the Docker build. |
| **`workerTimeoutSeconds`** | `25` *(default)* | Must be greater than the highest individual server `'timeout'` value. |

---

### Step 3: (Optional) Add SAP HANA Linux x86_64 Client

Due to SAP software licensing restrictions, the SAP HANA Client cannot be redistributed in this repository.

If you monitor **SAP HANA** instances:
1. Download the official **SAP HANA Client 2.0 for Linux x86_64** (`.tgz` or `.tar.gz` archive containing `hdbinst`):
   - **Developer / Non-Production:** [SAP Development Tools (`tools.hana.ondemand.com/#hanatools`)](https://tools.hana.ondemand.com/#hanatools)
   - **Enterprise / Production:** SAP Software Download Center (requires SAP S-User)
2. Copy the downloaded archive directly into `./drivers/` (**do not extract it**).
3. Continue to Step 4. During `docker compose up -d --build`, the `Dockerfile` automatically detects the archive, runs `hdbinst --batch --path=/opt/sap/hdbclient`, registers `[HDBODBC]` in `/etc/odbcinst.ini`, and removes the temporary installer files from the final image layer.

*(If you do not monitor SAP HANA, leave `./drivers/` as-is; the build cleanly skips SAP HANA installation.)*

---

### Step 4: Build and Launch

```bash
docker compose up -d --build
```

Open your browser and navigate to:
```text
http://<your-docker-host>:8080
```
Sign in with the `CHRONOSQL_AUTH_USER` and `CHRONOSQL_AUTH_PASS` credentials configured in `.env`.

---

### Step 5: Verify the Deployment

Run these checks to confirm the container, drivers, and security headers are working properly:

```bash
# 1. Check startup and Apache logs (should show no errors)
docker compose logs --tail=20 chronosql

# 2. Verify PHP database extensions
docker exec chronosql php -m | grep -iE "sqlsrv|odbc|pgsql|mysql|opcache"

# 3. Verify registered ODBC drivers (MSSQL 18 and optional HDBODBC)
docker exec chronosql odbcinst -q -d

# 4. Verify Basic Auth & hardened Server header
# Expected: HTTP/1.1 401 Unauthorized, "Server: Apache", and Basic realm header
curl -I http://localhost:8080/api.php?action=ai_status
```

*(On Windows PowerShell, use `Select-String -Pattern "sqlsrv|odbc|pgsql|mysql|opcache"` instead of `grep`, and `curl.exe -I` instead of `curl -I`.)*

---

## 4. Post-Installation Changes & Day-2 Operations

Different configuration changes require different Docker commands. Use this table as a quick reference:

| What You Changed | Command to Apply | Rebuild Needed? |
| :--- | :--- | :---: |
| **`chronosql-config.php`** (servers, credentials, AI URL, exclusions) | `docker compose restart chronosql` | No |
| **`.env`** (Basic Auth user/pass, port, timezone, config path) | `docker compose up -d` | No *(recreates container)* |
| **`drivers/`** (added/updated SAP HANA `.tar.gz` client) | `docker compose up -d --build` | Yes |
| **Application files** (`api.php`, `index.html`, `assets/`, `Dockerfile`) | `docker compose up -d --build` | Yes |

### A. Updating Monitored Servers (`chronosql-config.php`)
Because `chronosql-config.php` is bind-mounted read-only from the host, edits take effect without rebuilding the image. Restart the container to flush PHP OPcache:

```bash
docker compose restart chronosql
```

### B. Changing Basic Auth Credentials, Port, or Timezone (`.env`)
A simple `docker compose restart` does **not** reload `.env` changes. Always run:

```bash
docker compose up -d
```

Docker Compose detects the changed environment variables, recreates the container, and `docker-entrypoint.sh` automatically regenerates `/var/www/.htpasswd` with your new bcrypt-hashed credentials while preserving the `chronosql_cache` volume.

### C. How `.htaccess` Works (and Disabling Basic Auth Behind SSO)
- Do **not** manually place a `.htaccess` file in the container; `docker-entrypoint.sh` overwrites `/var/www/html/.htaccess` on every boot to enforce consistent security rules (`<FilesMatch>` protection + `Options -Indexes`).
- If you deploy ChronoSQL behind an enterprise reverse proxy that already enforces SSO / OIDC / Kerberos authentication and want to disable Apache Basic Auth, leave `CHRONOSQL_AUTH_USER=` and `CHRONOSQL_AUTH_PASS=` empty in `.env`, then run `docker compose up -d`. The entrypoint will disable Basic Auth while keeping file-access protections active.

### D. Connecting the Container to Local Ollama AI on the Host
If Ollama runs directly on your Docker host (not inside the same container):
1. Set `'base_url' => 'http://host.docker.internal:11434'` in `chronosql-config.php`.
2. Configure Ollama on the host to listen on all interfaces (`OLLAMA_HOST=0.0.0.0`) and restart the Ollama service.
3. Allow inbound TCP port `11434` on your host firewall from the Docker bridge network.
4. Test connectivity from inside the container:
   ```bash
   docker exec chronosql curl -s http://host.docker.internal:11434/api/tags
   ```

### E. Clearing the Runtime Cache
ChronoSQL stores cached JSON responses in the persistent `chronosql_cache` Docker volume. To clear cached data without stopping the container:

```bash
docker exec chronosql sh -c 'rm -rf /var/www/html/cache/*'
```

### F. Upgrading ChronoSQL
1. Replace `api.php`, `index.html`, and `assets/` with the new release files (keep your local `.env` and `chronosql-config.php`).
2. Rebuild and recreate the container:
   ```bash
   docker compose up -d --build
   ```

---

## 5. Production HTTPS (Reverse Proxy)

The container serves plain HTTP on internal port `80`. For production environments, bind the container to localhost (`127.0.0.1:8080:80` in `docker-compose.yml`) and terminate TLS with a reverse proxy such as **Nginx**, **Traefik**, or **Caddy**.

Minimal Nginx reverse proxy example:

```nginx
server {
    listen 443 ssl http2;
    server_name chronosql.corp.local;

    ssl_certificate     /etc/ssl/certs/chronosql.crt;
    ssl_certificate_key /etc/ssl/private/chronosql.key;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_buffering off; # Required for AI streaming responses
    }
}
```

---

## 6. Troubleshooting

- **Bind mount error (`Is a directory` on `/var/www/chronosql-config.php`):**
  Happens when `docker compose up` is executed before `chronosql-config.php` exists on the host.
  **Fix:** Run `docker compose down`, delete the empty `chronosql-config.php` folder created by Docker, copy `chronosql-config.sample.php` to `chronosql-config.php`, and run `docker compose up -d`.

- **Wrong server list appears in the UI:**
  Check `CHRONOSQL_HOST_CONFIG` inside `.env` (and verify no global OS environment variable with the same name is overriding it). Run `docker compose up -d` after updating `.env`.

- **`HTTP 500 Internal Server Error` on startup:**
  Inspect the Apache error log and generated `.htaccess` file:
  ```bash
  docker compose logs --tail=30 chronosql
  docker exec chronosql cat /var/www/html/.htaccess
  ```

- **SAP HANA driver (`[HDBODBC]`) missing in `odbcinst -q -d`:**
  Confirm the archive in `./drivers/` is a **Linux x86_64** `.tgz` or `.tar.gz` package (not Windows `.zip`/`.exe`), then rebuild without cache:
  ```bash
  docker compose build --no-cache && docker compose up -d
  ```

- **`Local AI Unavailable` in the UI:**
  Verify `llm.base_url` uses `http://host.docker.internal:11434` (not `127.0.0.1`), confirm `OLLAMA_HOST=0.0.0.0` is set on the host, and check host firewall rules for TCP port `11434`.

- **Port `8080` already in use:**
  Change `CHRONOSQL_PORT` in `.env` (for example `CHRONOSQL_PORT=8085`) and run `docker compose up -d`.
