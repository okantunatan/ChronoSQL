<p align="center">
  <img src="./readme_assets/ChronoSQL_logo_1.jpg" alt="ChronoSQL Logo" width="220" />
</p>

# ChronoSQL — Multi-DB Job Scheduler & Performance Monitor

**ChronoSQL** is a zero-dependency, offline-capable DBA monitoring and scheduling dashboard that visualizes **Microsoft SQL Server Agent** jobs alongside **SAP HANA** (Native Backups, Host Telemetry & optional SAP ABAP / SM37 jobs), **PostgreSQL**, **MySQL / MariaDB**, and external ETL/batch schedulers (**Informatica, Apache Airflow, Control-M, Cron, Jenkins**) on a single interactive timeline. It overlays real server performance telemetry directly onto the schedule, streamlines high-frequency recurring jobs with multi-mode views, supports per-server wildcard job filtering (`excludeJobs`), isolates every monitored server through **fault-tolerant parallel CLI workers** with graceful **`OFFLINE`** recovery, and delivers grounded root-cause analysis powered by a **100% local LLM (Ollama)**.

Built by [**Okan Tunatan**](https://www.linkedin.com/in/tunatanokan/) — Building Software-Driven Data Solutions.

<div align="center">
  <video src="https://github.com/user-attachments/assets/8cbac43c-293d-4ed8-83a4-01526fa710c3" controls="controls" style="max-width: 800px;">
  </video>
</div>

---


## 1. Purpose

In standard database management tools such as SQL Server Management Studio (SSMS) or SAP HANA Cockpit / SM37, monitoring scheduled jobs across multiple servers and heterogeneous database engines is fragmented and time-consuming. Correlating job overlaps, sudden duration regressions, high-frequency 15-minute schedules, failing step SQL errors, SAP backups/SM37 jobs, external ETL runs, and server-level resource spikes often requires jumping between multiple consoles.

ChronoSQL solves those operational pain points by providing:

- **Unified Multi-DB & Multi-Server Visibility:** Monitor SQL Server Agent instances across different timezones alongside SAP HANA (Layer 1 Native Backups + Layer 2 ABAP SM37), PostgreSQL, MySQL / MariaDB, and external ETL schedulers on one interactive timeline using quick presets (1, 3, 7 days) or custom `Start → End` date ranges.
- **Fault-Tolerant Isolation (v4):** Each uncached server is collected in its own isolated parallel PHP CLI worker process. If one database server hangs, times out, loses network connectivity, or triggers a native ODBC driver crash (`SIGSEGV`), the remaining healthy servers continue loading uninterrupted while the affected server appears clearly as **`OFFLINE`** and auto-recovers as soon as connectivity returns.
- **Instant Performance Correlation:** View real SQL Server (`CPU`, `Reads`, `NetWait`) and SAP HANA (`CPU`, `Mem`, `Net`) telemetry curves directly behind job execution cards to immediately spot bottlenecks.
- **Zero License Cost & Zero Footprint:** Requires no external monitoring agents, no custom database tables for SQL Server Agent or SAP HANA, no external CDN access, and no Node.js/Composer build pipelines.
- **Privacy-First Local AI:** No server names, T-SQL code, or error logs ever leave your network. All AI diagnostics run locally via **Ollama** using structured pre-computed facts, verified read-only diagnostic queries, and graceful degradation when offline.

---

## 2. Key Features

### Interactive Timeline & Operational Monitoring

- **Complete Schedule Projection & Missed-Run Detection (MSSQL):** Projects upcoming executions for one-time, daily (including every-N-days), weekly, monthly, monthly-relative, and sub-day recurring SQL Agent schedules, honoring active start/end dates and cross-checking against `msdb.dbo.sysjobschedules.next_run_date`. Detects past unexecuted slots as `Missed / Not Run` while respecting each job's own earliest retained history to avoid false alarms caused by Agent log trimming.
- **SAP HANA Native & ABAP Monitoring (Layer 1 & Layer 2):**
  - **Layer 1 (Native HANA):** Reads `SYS.M_BACKUP_CATALOG` (Data/Log backups, durations, duration anomaly detection, clickable 30-run trends, and error logs) and checks `SYS.M_BLOCKED_TRANSACTIONS` to surface active blocking alerts directly on the timeline.
  - **Layer 2 (Optional SAP ABAP / SM37):** Reads completed, running, and scheduled (`S`, `Y`) background jobs from `<abapSchema>.TBTCO` (e.g., `SAPHANADB.TBTCO`) with clickable 30-run trend inspection. *(Requires Full-Use HANA license verification — see Step 6.)*
- **Per-Server Wildcard Job Filtering (`excludeJobs`):** Hide noisy system jobs or high-frequency log backups per server using semicolon-separated rules (`;`) or arrays with case-insensitive `*` wildcards (e.g., `syspolicy_*;*_temp;HANA: Log Backup;SAP_COLLECTOR_*`). Excluded jobs are filtered consistently across the timeline, *Disabled Scheduled Jobs*, and *DBA Health Audit*.
- **Cross-Timezone & Midnight-Crossing Support:** Queries each SQL Server's UTC offset (`SYSDATETIMEOFFSET()`) and normalizes all schedules, history, live sessions, alerts, and telemetry into the single display timezone configured in `chronosql-config.php`. Runs that started before midnight on the previous day and crossed into the visible range are accurately displayed.
- **High-Frequency Recurring Job Modes (`🔁 Recurring`):** Prevent 15-minute log backups and other sub-day recurring jobs from cluttering the timeline. Switch between 4 persistent modes:
  - **Compact (Dot Strip):** Normal recurring runs appear on a slim, clickable dot strip with hover details, while `failed`, `running`, `missed`, and `anomaly` runs pop out as full cards.
  - **Summary:** Collapses normal daily recurring runs into a single card with a **`×N runs`** badge.
  - **All:** Displays every execution as a standard card.
  - **Errors:** Shows only failed, running, missed, or anomalous recurring runs.
- **Live Status, DMV Blocking & Toast Notifications:** Color-coded indicators for `Succeeded`, `Failed`, `Missed`, `Canceled`, `Scheduled`, and `Running` jobs. Actively running MSSQL jobs capture live `SPID`, `Wait Type`, and `Blocking SPID` details across T-SQL, SSIS, CmdExec, and PowerShell steps. Background auto-refresh pauses automatically in hidden browser tabs and fires live toast notifications across job phase transitions.
- **Noise-Resistant Duration Anomaly Detection:** Compares each execution (including currently running jobs) against a 10-run successful baseline **excluding the run being judged**. Flags regressions only when duration increases by **at least +50% and +30 seconds** (with a minimum 30-second baseline), eliminating false-positive noise on short jobs.
- **Collision & Future Maintenance Planning (Quiet Windows):** Detects overlapping job intervals per server and calculates the top upcoming conflict-free **Quiet Windows** (future-only, chronological order, full start/end dates across midnight, independent of the search filter, and accounting for projected sub-day runs). Automatically guards against false Quiet Windows when all selected servers are offline.
- **SQL Agent Alerts & Deadlock Markers:** Displays triggered SQL Agent alerts (`msdb.dbo.sysalerts`) and Deadlock events (Error 1205) directly on the timeline (`🔔` / `☠`).
- **Retention & Health Audit:** Automatically warns when a server's SQL Agent history is shorter than the selected date range. Includes a **DBA Health Audit** checking for personal/risky owners (recognizing dedicated `svc_*`, `sa`, `NT SERVICE\*`, `NT AUTHORITY\*`, and gMSA accounts), missing email alerts, zero-retry steps, and sub-day recurring schedules.

![ChronoSQL Dashboard](./readme_assets/1.png)

### Fault-Tolerant Parallel Collection & Graceful Offline Handling (v4)

Monitoring tools must remain operational especially when one of the monitored database servers is degraded or unreachable. ChronoSQL v4 introduces process-level isolation across both backend and frontend:

- **Isolated Parallel CLI Worker Architecture (`proc_open`):** For every uncached server in a request, `api.php` spawns an isolated PHP CLI subprocess (`--collect-single`) and collects all servers in parallel rather than sequentially inside the web worker process. This cuts multi-server load latency and ensures that a network stall, slow query, or native C/ODBC driver crash (e.g., `SIGSEGV` / exit code `139`) in one server can **never** block or crash the web response for the remaining healthy servers.
- **Per-Server Process Timeout (`workerTimeoutSeconds`):** Every isolated worker enforces a hard execution ceiling (configurable via `workerTimeoutSeconds`, default **`25` seconds**). If a server hangs beyond the threshold, only its child process is terminated and reported as offline while healthy servers finish normally.
- **Automatic Cross-Platform Fallback:** `api.php` automatically resolves the PHP CLI binary (`resolvePhpCliBinary()`). On environments where `proc_open` is disabled or no PHP CLI binary is available (such as restricted Windows/XAMPP setups), it transparently falls back to in-process `try/catch` collection without any configuration changes.
- **Linux SAP HANA ODBC Stability (`HanaSafePdo`):** On Linux hosts, native `PDO_ODBC` prepared statement parameter binding (`SQLBindParameter`) against `libodbcHDB.so` can trigger uncatchable segmentation faults. ChronoSQL v4 wraps HANA connections in a dedicated **`HanaSafePdo` / `HanaEmulatedStatement`** layer that safely emulates parameter binding in PHP before execution, eliminating native driver crashes on Linux.
- **Graceful `OFFLINE` UI Indicators:** Instead of silently dropping unreachable servers from the dashboard, `api.php` returns a structured offline payload (`offline: true`, `connectionError`), which the frontend surfaces consistently across the UI:
  - **Server Selector Dropdown (`ServerMultiSelect`):** Displays a red **`OFFLINE`** badge next to unreachable servers.
  - **Matrix Scheduler Left Sidebar:** Shows a pulsing red **`OFFLINE`** status pill directly under the server title and automatically hides telemetry toggle buttons (`CPU`, `Reads`/`Mem`, `NetWait`/`Net`) while the server is unreachable.
  - **Scroll-Persistent Timeline Error Banner:** Overlays a subtle red band across the offline server's timeline row with a **`⚠ Connection Failed:`** card showing the exact driver/network error (full text on hover). The card tracks the horizontal scroll viewport (`viewportRange.startX`) so it stays readable at any hour on the timeline.
  - **Quiet Windows Safety Guard:** `hasLoadedServers` verifies that at least one active server is online (`!s.offline`), preventing an all-offline empty grid from being misreported as a safe maintenance window.
  - **AI Chat (`Ctrl+K`) Offline Awareness:** Every server's `offline` status and `connectionError` are passed into `chatContext`, enabling the local LLM to accurately explain why a server currently has no timeline data.
- **Self-Healing Cache:** Offline or timed-out server payloads are **intentionally excluded from `cache/`**. The moment an unreachable server recovers, the next automatic or manual refresh immediately restores it to online status without needing to purge cache files.

### Real Server Performance Telemetry (Overlay Curves)

Toggleable semi-transparent SVG curves available in each server's left panel with driver-aware labels:

- **Microsoft SQL Server (`CPU`, `Reads`, `NetWait`):**
  - **`CPU`:** Minute-by-minute SQL Server and host CPU utilization over the last ~4 hours via `sys.dm_os_ring_buffers`, automatically supplemented with hourly Query Store CPU time for older overnight/historical hours.
  - **`Reads`:** Hourly buffer-pool logical reads (`avg_logical_io_reads`) aggregated across all Query Store-enabled user databases (`sys.query_store_runtime_stats`).
  - **`NetWait`:** Hourly `ASYNC_NETWORK_IO` wait time (`wait_category = 16`, indicating slow client consumption) aggregated from `sys.query_store_wait_stats`.
  - **Sargable UTC Filtering & AG Safety:** Query Store queries filter directly on UTC `datetimeoffset` bounds for index efficiency, wrap per-database reads in `TRY/CATCH` for Always On AG secondary replicas, and convert each bucket accurately to the display timezone with non-linear scaling (`pow(ratio, 0.45)`).
- **SAP HANA (`CPU`, `Mem`, `Net`):**
  - **`CPU`:** Hourly host CPU utilization (%) from `SYS.M_LOAD_HISTORY_HOST`.
  - **`Mem`:** Hourly Memory Utilization (`MEMORY_USED / MEMORY_ALLOCATION_LIMIT`) (%) from `SYS.M_LOAD_HISTORY_HOST`.
  - **`Net`:** Hourly combined Network I/O (`NETWORK_IN + NETWORK_OUT`) throughput curve from `SYS.M_LOAD_HISTORY_HOST`.

### Job Deep-Dive Modal

- **Actual Failing Step SQL Error Text:** Displays both the job outcome summary and the exact failing step's SQL error message (e.g., `Divide by zero error encountered`) in the run log, step breakdown, execution report, and AI input.
- **Clickable 30-Run Duration Trend:** Click any bar in the 30-run history chart (supported for MSSQL Agent jobs, SAP HANA Backups, and SAP ABAP SM37 jobs) to inspect that exact historical execution's duration, log message, and (for MSSQL) per-step breakdown.
- **T-SQL Resource Profile & `Deep Analysis` (MSSQL):** Estimates Disk I/O, CPU, TempDB, and Network footprints from step commands. Clicking **`🔬 Deep Analysis`** resolves called Stored Procedures (`EXEC`) directly from the target database's `sys.sql_modules` (validating `CREATE/ALTER PROC`), displays collapsible source code, and reads Plan Cache runtime metrics (`sys.dm_exec_procedure_stats`).
- **Race-Condition & Leak Protection:** Switching jobs or closing modals immediately aborts in-flight detail fetches and AI streams so responses never leak across jobs.

![ChronoSQL Dashboard](./readme_assets/2.png)

### Local AI Capabilities (Ollama v3 Architecture)

ChronoSQL follows a **"compute in code, explain with the model"** architecture:

- **Dedicated Per-Mode Prompts & Pre-Computed Facts:** Separate grounded system prompts for **Analyze Job (`✨ AI Analyze`)**, **Analyze Error (`✨ Analyze Error`)**, **Executive Summary (Report)**, and **Ask Agent (`Ctrl+K`)**. Blocking chains, duration drift ratios, platform engine names, server offline states (`offline` / `connectionError`), and step error texts are computed deterministically by `api.php` before calling Ollama.
- **Verified Read-Only Query Catalogue:** Instead of allowing the LLM to hallucinate T-SQL or suggest destructive commands (`KILL`, `ALTER`, `GRANT`), the backend attaches verified read-only diagnostic queries (`step_history`, `proc_definition`, `blocker_detail`, `proc_stats`) and instructs the model to reference them by name.
- **Deterministic Short-Circuit & Safety Limits:** If a failed SQL Agent run has no step error text available, `Analyze Error` returns the verified `step_history` query directly without invoking the LLM. All Ollama requests enforce `temperature: 0.2`, `num_predict: 1024`, `repeat_penalty: 1.1`, and payload-sized `num_ctx` to prevent repetition loops. Chat history is preserved across turns, and all AI responses are clearly marked as unverified.
- **Model Recommendations:**
  - **Do not use 3B models** (e.g., `qwen2.5-coder:3b`) — testing showed high hallucination and misleading answer rates.
  - **`qwen2.5-coder:7b`** is the minimum recommended model for summarizing structured data.
  - **Current mid-size models** (e.g., `Qwen3.6-35B-A3B` or equivalent on capable hardware) are recommended for reliable root-cause diagnosis.

![ChronoSQL Dashboard](./readme_assets/5.png)

### Isolated Server-Side Caching (`cache/`)

- **Per-Server & Config-Isolated:** Cache files are stored inside the app's protected `cache/` directory and keyed with a SHA-256 hash of the active server configuration (including `timezone`, `excludeJobs`, and SAP ABAP settings). Multiple ChronoSQL installs on the same web server never collide, and one unreachable server never blocks caching for healthy servers.
- **Self-Healing Offline Exclusion:** Servers that fail to connect, time out, or crash during collection are **never cached**, guaranteeing immediate recovery on the next refresh once the server comes back online.
- **Cache TTLs:**
  - Jobs timeline: `cacheSeconds` (default **20s**) for current/future ranges, **24 hours** for past dates.
  - Historical run details (`run_details`): **24 hours**.
  - Deep Analysis (`deep_profile`): **30 minutes**.
  - Server telemetry (`server_metrics`): **60 seconds** for current ranges, **24 hours** for past dates.
  - Clicking **`Refresh`** bypasses the cache (`&force=1`) for live data.

---

## 3. System Requirements

| Component | Requirement |
| :--- | :--- |
| **Web Server** | Apache (XAMPP / WAMP / Linux Apache), IIS, or **Docker** (bound to an internal management interface, HTTPS recommended) |
| **PHP Version** | PHP 8.0+ (`curl` or `allow_url_fopen` enabled for Ollama streaming; PHP CLI binary + `proc_open` enabled for isolated parallel server collection, with automatic in-process fallback if unavailable) |
| **Target Databases** | Microsoft SQL Server 2014+ (2016+ for Query Store Logical Reads, 2017+ for `ASYNC_NETWORK_IO`); SAP HANA 2.0+; optional PostgreSQL and MySQL / MariaDB |
| **Local AI (Optional)** | [Ollama](https://ollama.com) with `qwen2.5-coder:7b` (minimum) or a mid-size model for diagnosis |
| **Browser** | Modern Chrome, Edge, Firefox, or Safari |

### PHP Database Driver Requirements

| Database Engine | `php.ini` Extension | External PHP `.dll` / `.so` Needed? | OS / System Driver Requirement |
| :--- | :--- | :--- | :--- |
| **Microsoft SQL Server** | `extension=pdo_sqlsrv` | **Yes** *(required in v2+)* | Microsoft ODBC Driver 17 or 18 for SQL Server |
| **SAP HANA (Optional)** | `extension=pdo_odbc` | **No** *(bundled in PHP `ext/`)* | SAP HANA Client (`HDBODBC` 64-bit ODBC driver on Windows, or `libodbcHDB.so` via unixODBC on Linux — protected by `HanaSafePdo` in v4) |
| **PostgreSQL (Optional)** | `extension=pdo_pgsql` | **No** *(bundled in PHP `ext/`)* | Ensure `libpq.dll` is in Windows `PATH` or Apache `bin/` (or `libpq` on Linux) |
| **MySQL / MariaDB (Optional)** | `extension=pdo_mysql` | **No** *(bundled with PHP `mysqlnd`)* | None |

---

## 4. Project Structure

```text
C:\xampp\                                   # Example XAMPP installation root
├── chronosql-config.php                    # Recommended: real credentials stored OUTSIDE htdocs
├── apache\conf\chronosql.htpasswd          # Recommended: bcrypt password file OUTSIDE htdocs
└── htdocs\
    └── chronosql\                          # Web-accessible application folder (protected by Auth)
        ├── .htaccess.example               # Apache Basic Auth & file-protection template (copy to .htaccess)
        ├── .gitignore                      # Keeps secrets, .htpasswd, and cache/ out of Git
        ├── index.html                      # Single-file React 18 + Tailwind CSS frontend (with OFFLINE UI)
        ├── api.php                         # Modular PHP backend (collectors, parallel CLI workers, HanaSafePdo, cache, telemetry, AI v3)
        ├── chronosql-config.sample.php     # Sanitized configuration template (safe to commit)
        ├── README.md                       # Documentation and step-by-step setup guide
        ├── assets\                         # Local offline JS/CSS bundles & database logos
        └── cache\                          # Auto-created isolated JSON cache (auto-protected by .htaccess)
```

---

## 5. Step-by-Step Installation & Hardening Guide

> **Prefer Docker?** A pre-configured, hardened Apache + PHP 8.3 container setup with pre-installed database drivers is available in the [**Docker Deployment Guide**](./v4-chronosql-docker/README.md).

Follow these steps in order to deploy a secure, production-ready ChronoSQL instance on XAMPP, Linux Apache, or IIS.

### Step 1: Deploy Application Files & Enable PHP Extensions

1. Copy `index.html`, `api.php`, `chronosql-config.sample.php`, `.htaccess.example`, `.gitignore`, and the `assets/` folder into a folder under your web server root (for example, `C:\xampp\htdocs\chronosql\`).
2. Ensure PHP has write permission in this folder so it can create and maintain the `cache/` directory.
3. Open `php.ini`, enable the required database extensions (`extension=pdo_sqlsrv`, `extension=pdo_odbc` for SAP HANA, and optionally `extension=pdo_pgsql` / `extension=pdo_mysql`), verify `extension=curl` (or `allow_url_fopen = On`), ensure `proc_open` is not in `disable_functions` if you want parallel CLI worker isolation, and restart Apache/IIS.

### Step 2: Create a Least-Privilege Read-Only SQL Server Monitoring Account

Never run ChronoSQL with `sa` or write-enabled accounts. Run the following script on **each SQL Server instance** you want to monitor (replace the placeholder password first):

```sql
/* ============================================================================
   Least-Privilege Read-Only Monitoring Account for ChronoSQL
   ============================================================================ */
USE [master];
GO

IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'sqlagent_monitor')
BEGIN
    CREATE LOGIN [sqlagent_monitor]
    WITH PASSWORD = N'REPLACE_WITH_PASSWORD',
         DEFAULT_DATABASE = [msdb],
         CHECK_EXPIRATION = OFF,
         CHECK_POLICY = ON;
END
GO

-- Server-level read-only permissions:
-- VIEW SERVER STATE    : Ring Buffer CPU, live DMV blocking, Plan Cache stats
-- VIEW ANY DEFINITION  : Read Stored Procedure T-SQL definitions for Deep Analysis
-- CONNECT ANY DATABASE : Query Query Store and sys.sql_modules across user databases
GRANT VIEW SERVER STATE TO [sqlagent_monitor];
GRANT VIEW ANY DEFINITION TO [sqlagent_monitor];
GRANT CONNECT ANY DATABASE TO [sqlagent_monitor];
GO

USE [msdb];
GO

IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'sqlagent_monitor')
BEGIN
    CREATE USER [sqlagent_monitor] FOR LOGIN [sqlagent_monitor];
END
GO

ALTER ROLE [SQLAgentReaderRole] ADD MEMBER [sqlagent_monitor];
GO

-- Explicit read-only SELECT access on msdb base tables
GRANT SELECT ON [dbo].[sysjobs] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[sysschedules] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[sysjobschedules] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[sysjobhistory] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[sysjobsteps] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[sysjobactivity] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[syscategories] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[sysproxies] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[syssessions] TO [sqlagent_monitor];
GRANT SELECT ON [dbo].[sysalerts] TO [sqlagent_monitor];
GO
```

*(Note: When running under IIS with Windows Integrated Authentication, you may prefer granting these permissions to a dedicated domain/managed service account and setting `'useWindowsAuth' => true` in the config.)*

### Step 3: Configure SQL Agent History Retention & Deadlock Logging (Recommended)

1. **Increase SQL Agent History Limits:** By default, SQL Server Agent retains only **1,000 rows total** and **100 rows per job**—meaning a 15-minute job keeps only ~12.5 hours of history, leaving 7-day views and 30-run trends incomplete. Increase the retention limits on each monitored instance:

```sql
USE [msdb];
GO
EXEC msdb.dbo.sp_set_sqlagent_properties
    @jobhistory_max_rows = 50000,
    @jobhistory_max_rows_per_job = 2000;
GO
```

2. **Enable Deadlock Markers (`☠` on Error 1205):** SQL Server does not write Error 1205 (deadlock victim) to the Windows Application Log by default. To display deadlock markers on the timeline, enable logging for Error 1205 and create an enabled SQL Agent alert for it:

```sql
USE [master];
GO
EXEC sp_altermessage @message_id = 1205, @parameter = 'WITH_LOG', @parameter_value = 'true';
GO

USE [msdb];
GO
IF NOT EXISTS (SELECT 1 FROM msdb.dbo.sysalerts WHERE message_id = 1205)
BEGIN
    EXEC msdb.dbo.sp_add_alert
        @name = N'ChronoSQL - Deadlock Alert (1205)',
        @message_id = 1205,
        @severity = 0,
        @enabled = 1,
        @delay_between_responses = 60;
END
GO
```

### Step 4: Place Configuration Outside the Web Root (`chronosql-config.php`)

`api.php` searches for configuration in this exact order:
1. Path defined in the `CHRONOSQL_CONFIG_PATH` environment variable
2. `../../chronosql-config.php` (e.g., `C:\xampp\chronosql-config.php` — **outside `htdocs`**)
3. `../chronosql-config.php`
4. Local `./config.php` (fallback only — not recommended for production)

Copy `chronosql-config.sample.php` to `C:\xampp\chronosql-config.php` (outside `htdocs`) and configure your settings:

```php
<?php
declare(strict_types=1);

return [
    // 1. GLOBAL SETTINGS
    'timezone'             => 'Europe/Zurich', // Single display timezone for all servers & charts
    'autoRefreshSeconds'   => 30,              // Frontend background polling interval (0 = off)
    'cacheSeconds'         => 20,              // Server-side JSON cache TTL for current-day views
    'workerTimeoutSeconds' => 25,              // Hard per-server CLI worker timeout in seconds (v4)

    // 2. LOCAL AI / OLLAMA CONFIGURATION
    'llm' => [
        'enabled'         => true,
        'base_url'        => 'http://127.0.0.1:11434', // Prefer 127.0.0.1 over localhost on Windows
        'model'           => 'qwen2.5-coder:7b',       // Minimum 7b; avoid 3b models
        'connect_timeout' => 2,                        // Health check timeout (seconds)
        'request_timeout' => 90,                       // Streaming response timeout (seconds)
    ],

    // 3. PRIMARY MONITORED ENVIRONMENTS (SQL SERVER & SAP HANA)
    'environments' => [
        'MSSQL_Prod' => [
            'enabled'                => true,
            'driver'                 => 'mssql',
            'label'                  => 'SQL Prod (Main)',
            'description'            => 'Production SQL Server Always On Cluster',
            'badgeColor'             => 'emerald',
            'serverName'             => 'sql-prod-01.corp.local',
            'port'                   => 1433,
            'databaseName'           => 'msdb',
            'useWindowsAuth'         => false,
            'sqlUsername'            => 'sqlagent_monitor',
            'sqlPassword'            => 'REPLACE_WITH_PASSWORD',
            'encrypt'                => true,
            'trustServerCertificate' => true,
            'timeout'                => 8,
            'externalJobsTable'      => '',
            'excludeJobs'            => 'syspolicy_purge_history;*_temp',
        ],

        'SAP_HANA_Prod' => [
            'enabled'                => true,
            'driver'                 => 'hana',
            'label'                  => 'SAP HANA Prod',
            'description'            => 'SAP S/4HANA Production (Backups, Telemetry & SM37)',
            'badgeColor'             => 'sky',
            'serverName'             => 'hana-prod-01.corp.local',
            'port'                   => 30015,
            'odbcDriver'             => 'HDBODBC',
            'odbcDsn'                => '',
            'databaseName'           => '',
            'sqlUsername'            => 'CHRONOSQL_MON',
            'sqlPassword'            => 'REPLACE_WITH_PASSWORD',
            'encrypt'                => true,
            'sslValidateCertificate' => false,
            'timeout'                => 10,
            'enableBackupJobs'       => true,
            'enableAbapJobs'         => true,
            'abapSchema'             => 'SAPHANADB',
            'abapTable'              => 'TBTCO',
            'excludeJobs'            => 'HANA: Log Backup;SAP_WORKFLOW_*;SAP_COLLECTOR_*',
        ],
    ],

    // 4. EXTERNAL DATABASE SCHEDULER SOURCES (OPTIONAL)
    'externalSources' => [
        'Airflow_PG' => [
            'enabled'      => false,
            'driver'       => 'pgsql',
            'label'        => 'Airflow ETL',
            'description'  => 'Apache Airflow DAG Run Logs',
            'sourceSystem' => 'Airflow',
            'badgeColor'   => 'amber',
            'serverName'   => 'pg-etl-01.corp.local',
            'port'         => 5432,
            'databaseName' => 'etl_ops',
            'sqlUsername'  => 'chronosql_ro',
            'sqlPassword'  => 'REPLACE_WITH_PASSWORD',
            'table'        => 'public.external_scheduler_runs',
            'timeout'      => 8,
            'excludeJobs'  => 'heartbeat_*;*_healthcheck',
        ],
    ],
];
```

#### Configuration Parameter Reference

| Section / Key | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `timezone` | `string` | PHP default | IANA timezone (e.g., `Europe/Zurich`, `UTC`) used to normalize all server timestamps and telemetry charts. |
| `autoRefreshSeconds` | `int` | `30` | Frontend silent background refresh interval in seconds (pauses automatically in hidden tabs). |
| `cacheSeconds` | `int` | `20` | Server-side JSON cache TTL in seconds for current/future date ranges (past ranges cache for 24h). |
| `workerTimeoutSeconds` | `int` | `25` | *(v4)* Maximum execution time (seconds) allowed for each isolated parallel CLI worker process before it is terminated and marked `OFFLINE`. Should be set higher than individual server `timeout` values. |
| `driver` | `string` | `'mssql'` | Database driver: `'mssql'`, `'hana'`, `'pgsql'`, or `'mysql'`. |
| `badgeColor` | `string` | `'emerald'` | Named palette (`emerald`, `green`, `teal`, `cyan`, `sky`, `blue`, `indigo`, `violet`, `purple`, `amber`, `orange`, `rose`, `red`, `pink`, `slate`) or any valid CSS hex code (e.g., `'#0284c7'`). |
| `encrypt` | `bool` | `true` | Enables TLS/SSL transport encryption (`Encrypt=yes` for MSSQL, `ENCRYPT=TRUE` for HANA). |
| `trustServerCertificate` / `sslValidateCertificate` | `bool` | `true` / `false` | Set `trustServerCertificate => false` (MSSQL) or `sslValidateCertificate => true` (HANA) when using trusted CA certificates. |
| `timeout` | `int` | `8` / `10` | Per-server database login/connection timeout in seconds. |
| `externalJobsTable` | `string` | `''` | *(MSSQL only)* Optional co-located external scheduler table on the same SQL Server instance (e.g., `'DBA_Tools.dbo.ExternalSchedulerRuns'`). |
| `odbcDriver` / `odbcDsn` | `string` | `'HDBODBC'` / `''` | *(HANA only)* ODBC driver name (`HDBODBC` on Windows or configured driver name in `/etc/odbcinst.ini` on Linux). If `odbcDsn` is set, it overrides `serverName`, `port`, and `odbcDriver`. |
| `enableBackupJobs` | `bool` | `true` | *(HANA Layer 1)* Enables reading `SYS.M_BACKUP_CATALOG` Data/Log backups. |
| `enableAbapJobs` | `bool` | `false` | *(HANA Layer 2)* Enables reading SAP ABAP SM37 background jobs from `<abapSchema>.<abapTable>`. |
| `abapSchema` / `abapTable` | `string` | `'SAPHANADB'` / `'TBTCO'` | *(HANA Layer 2)* Target ABAP schema (commonly `SAPHANADB`, `SAPABAP1`, or `SAPSR3`) and job table. |
| `excludeJobs` | `string\|array` | `''` | Case-insensitive job exclusion filter. Accepts `;`-separated string or array with `*` wildcards (prefix `syspolicy_*`, suffix `*_temp`, contains `*Test*`, or exact match). |

### Step 5: Enable Web Server Authentication & Network Hardening (Mandatory)

Because ChronoSQL exposes job T-SQL, Stored Procedure source code, error logs, and the local LLM endpoint, **never run it without authentication**.

#### Option A: Apache / XAMPP (Basic Authentication)

1. Create a bcrypt-hashed password file **outside `htdocs`** using `htpasswd.exe`:
   ```cmd
   C:\xampp\apache\bin\htpasswd.exe -c -B C:\xampp\apache\conf\chronosql.htpasswd admin
   ```
   *(To add additional DBA users later, omit `-c`.)*

2. Copy `.htaccess.example` to `.htaccess` inside `C:\xampp\htdocs\chronosql\` and update `AuthUserFile` to point to your password file:
   ```apache
   # Protect the entire ChronoSQL directory (UI + API + AI) with Apache Basic Authentication
   AuthType Basic
   AuthName "ChronoSQL - Restricted DBA Area"
   AuthUserFile "C:/xampp/apache/conf/chronosql.htpasswd"
   Require valid-user

   # Block direct HTTP access to configuration, environment, and hidden files
   <FilesMatch "^(config(\.example)?\.php|chronosql-config(\.sample)?\.php|\.env|\.ht.*|composer\.(json|lock))$">
       Require all denied
   </FilesMatch>

   # Disable directory listing
   Options -Indexes
   ```
3. Open `C:\xampp\apache\conf\httpd.conf` and verify that `<Directory "C:/xampp/htdocs">` contains `AllowOverride All` (restart Apache if you change it).
4. **Network & HTTPS:** Bind Apache to an internal management IP (e.g., `Listen <internal-ip>:443`) and access ChronoSQL over **HTTPS** (`https://<server>/chronosql/`) so Basic Auth credentials are encrypted in transit.
5. **Verify protection** from a terminal:
   ```cmd
   curl -i -X POST http://localhost/chronosql/api.php?action=ai_analyze
   ```
   Confirm the response is **`HTTP/1.1 401 Unauthorized`**.

#### Option B: Microsoft IIS (Windows Authentication)

1. Enable **Windows Authentication** and disable **Anonymous Authentication** on the ChronoSQL site/application in IIS Manager.
2. Restrict access to your DBA Active Directory group via **Authorization Rules**.
3. Use **Request Filtering** to deny access to `cache/`, `config.php`, and `.env`, and bind the site to an internal interface with HTTPS.

### Step 6: (Optional) SAP HANA Privileges & Licensing Notice

1. **Layer 1 (Native HANA Backups, Telemetry & Blocking):** Create a read-only HANA monitoring user and grant the built-in `MONITORING` role (or explicit `SELECT` on `SYS.M_BACKUP_CATALOG`, `SYS.M_LOAD_HISTORY_HOST`, and `SYS.M_BLOCKED_TRANSACTIONS`):
   ```sql
   CREATE USER CHRONOSQL_MON PASSWORD "REPLACE_WITH_PASSWORD" NO FORCE_FIRST_PASSWORD_CHANGE;
   GRANT MONITORING TO CHRONOSQL_MON;
   ```
2. **Layer 2 (SAP ABAP / SM37 via `TBTCO`):** If you enable `'enableAbapJobs' => true`, grant read-only `SELECT` on the ABAP job table:
   ```sql
   GRANT SELECT ON "SAPHANADB"."TBTCO" TO CHRONOSQL_MON;
   ```
   > **SAP Licensing Notice:** Standard **SAP HANA Runtime** licenses generally prohibit third-party tools from querying the ABAP schema (`SAPHANADB`) directly via SQL. Before enabling `'enableAbapJobs' => true` in production, confirm with your SAP Basis / licensing team that your environment holds an appropriate **SAP HANA Full-Use** license (or keep Layer 2 disabled and use Layer 1 native monitoring only).

### Step 7: (Optional) Enable SQL Server Query Store for Telemetry Curves

The SQL Server `CPU` curve works immediately via Ring Buffer (~4 hours). To enable historical `Reads` (Logical Reads), `NetWait` (`ASYNC_NETWORK_IO`), and overnight Query Store CPU fallback, enable Query Store on each target user database and grant `VIEW DATABASE STATE`:

```sql
ALTER DATABASE [YourDatabaseName]
SET QUERY_STORE = ON (
    OPERATION_MODE = READ_WRITE,
    WAIT_STATS_CAPTURE_MODE = ON
);
GO

USE [YourDatabaseName];
GO
IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'sqlagent_monitor')
BEGIN
    CREATE USER [sqlagent_monitor] FOR LOGIN [sqlagent_monitor];
END
GO
GRANT VIEW DATABASE STATE TO [sqlagent_monitor];
GO
```

### Step 8: (Optional) Set Up Local AI (Ollama)

1. Install Ollama from [ollama.com](https://ollama.com).
2. Pull a supported model (minimum 7B; do not use 3B models):
   ```bash
   ollama pull qwen2.5-coder:7b
   ```
3. Confirm `'enabled' => true` and `'base_url' => 'http://127.0.0.1:11434'` in `chronosql-config.php`.
4. Verify the authenticated health check endpoint returns `"ai_available": true`:
   ```cmd
   curl -u admin:YOUR_PASSWORD http://localhost/chronosql/api.php?action=ai_status
   ```

### Step 9: (Optional) External Scheduler Integration (MSSQL, PostgreSQL, MySQL)

To display non-SQL Agent pipelines (**Informatica, Airflow, Control-M, Cron, Jenkins**) on the same timeline and collision grid, create the read-only ingestion table in MSSQL, PostgreSQL, or MySQL and register it under `externalSources` (or `externalJobsTable` for co-located MSSQL tables).

- **Strictly Read-Only:** ChronoSQL only needs `SELECT` permission. External tools write their own run lifecycle (`StartTime`, `Status`, `EndTime`, `Message`, optional `http://`/`https://` `ExternalRunUrl`).
- **Running Jobs:** Active external runs without an `EndTime` automatically compute real elapsed duration.

**Microsoft SQL Server:**
```sql
CREATE TABLE dbo.ExternalSchedulerRuns (
    RunId          BIGINT IDENTITY(1,1) NOT NULL PRIMARY KEY,
    SourceSystem   NVARCHAR(64)   NOT NULL,
    JobName        NVARCHAR(255)  NOT NULL,
    Category       NVARCHAR(128)  NULL,
    OwnerName      NVARCHAR(128)  NULL,
    Status         VARCHAR(20)    NOT NULL, -- running | succeeded | failed | canceled | scheduled
    StartTime      DATETIME2(0)   NOT NULL,
    EndTime        DATETIME2(0)   NULL,
    Message        NVARCHAR(MAX)  NULL,
    ExternalRunUrl NVARCHAR(512)  NULL
);
CREATE INDEX IX_ExternalSchedulerRuns_StartTime ON dbo.ExternalSchedulerRuns (StartTime);
```

**PostgreSQL:**
```sql
CREATE TABLE public.external_scheduler_runs (
    runid          BIGSERIAL      PRIMARY KEY,
    sourcesystem   VARCHAR(64)    NOT NULL,
    jobname        VARCHAR(255)   NOT NULL,
    category       VARCHAR(128)   NULL,
    ownername      VARCHAR(128)   NULL,
    status         VARCHAR(20)    NOT NULL,
    starttime      TIMESTAMP(0)   NOT NULL,
    endtime        TIMESTAMP(0)   NULL,
    message        TEXT           NULL,
    externalrunurl VARCHAR(512)   NULL
);
CREATE INDEX idx_external_scheduler_runs_starttime ON public.external_scheduler_runs (starttime);
```

**MySQL / MariaDB:**
```sql
CREATE TABLE external_scheduler_runs (
    RunId          BIGINT AUTO_INCREMENT PRIMARY KEY,
    SourceSystem   VARCHAR(64)    NOT NULL,
    JobName        VARCHAR(255)   NOT NULL,
    Category       VARCHAR(128)   NULL,
    OwnerName      VARCHAR(128)   NULL,
    Status         VARCHAR(20)    NOT NULL,
    StartTime      DATETIME       NOT NULL,
    EndTime        DATETIME       NULL,
    Message        TEXT           NULL,
    ExternalRunUrl VARCHAR(512)   NULL,
    INDEX idx_external_scheduler_runs_starttime (StartTime)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### Step 10: Launch & Verify

Open your browser to `https://<your-internal-host>/chronosql/` (or `http://localhost/chronosql/` for local testing), sign in with the credentials created in Step 5, and verify:
- All configured SQL Server, SAP HANA, and external sources load without connection errors.
- Upcoming daily, weekly, monthly, and sub-day schedules appear on the timeline.
- Clicking a failed job shows the actual failing step SQL error text, and `excludeJobs` hides configured patterns.
- If a monitored server is unreachable, it renders cleanly with the **`OFFLINE`** badge and **`⚠ Connection Failed:`** banner without blocking other servers, and automatically returns online once reachable again.

---

## 6. API Endpoints Overview

All backend operations are served through `api.php` via the `action` query parameter (and protected by your web server authentication). In v4, `api.php` also acts as an internal CLI worker (`php api.php --collect-single ...`) invoked automatically by `proc_open` for isolated parallel server collection:

| Endpoint | Method | Cache TTL | Purpose |
| :--- | :--- | :--- | :--- |
| `api.php?action=jobs&startDate=S&endDate=E` | `GET` | 20s (today) / 24h (past) | Main timeline payload collected via isolated parallel workers (MSSQL Agent jobs/projections/missed/DMV/alerts/audit, SAP HANA Backups/SM37/blocks, external runs, `excludeJobs` filtering). Unreachable servers return `offline: true` + `connectionError` and are skipped from caching. |
| `api.php?action=job_details&server=X&jobId=Y` | `GET` | Live | 30-run duration history (MSSQL, HANA Backups, HANA ABAP SM37), MSSQL step commands, and latest per-step execution share + step messages |
| `api.php?action=run_details&server=X&jobId=Y&instanceId=Z` | `GET` | 24h | Exact historical run log (MSSQL failing step SQL error + step breakdown, HANA Backup `ENTRY_ID`, or HANA ABAP `JOBCOUNT`) |
| `api.php?action=deep_profile&server=X&jobId=Y` | `GET` | 30m | *(MSSQL)* Resolves `EXEC` Stored Procedure definitions from target DB `sys.sql_modules` and Plan Cache stats |
| `api.php?action=server_metrics&server=X&startDate=S&endDate=E` | `GET` | 60s (today) / 24h (past) | MSSQL (Ring Buffer + Query Store CPU, Logical Reads, `ASYNC_NETWORK_IO`) and SAP HANA (`M_LOAD_HISTORY_HOST` CPU, Memory %, Network I/O) curves |
| `api.php?action=ai_status` | `GET` | Live | Lightweight Ollama health check (`/api/tags`) |
| `api.php?action=ai_analyze` | `POST` | Live (Streamed) | Grounded v3 local LLM streaming for `job`, `error`, `report`, and `chat` modes (including server `offline` / `connectionError` awareness) |

*(Appending `&force=1` to cached `GET` endpoints bypasses the server-side file cache.)*

---

## 7. Troubleshooting

- **A server displays `OFFLINE` / `⚠ Connection Failed:` on the timeline:**
  Hover over the error banner on the timeline row to read the full connection or timeout message. Other servers continue loading normally thanks to isolated parallel workers. Because offline results are not cached, the server will automatically return online on the next refresh once connectivity is restored.
- **A slow server frequently hits the worker timeout:**
  Increase `'workerTimeoutSeconds'` (default `25`) in `chronosql-config.php` if a legitimate server takes longer than 25 seconds to return a wide date range (e.g., 7-day history with high job volume). Keep `'workerTimeoutSeconds'` higher than the individual server `'timeout'` values.
- **SAP HANA `PDO_ODBC` crashes (`Segmentation fault` / exit code `139`) on Linux:**
  ChronoSQL v4 automatically routes SAP HANA connections through `HanaSafePdo` to emulate prepared statements safely and avoid native `libodbcHDB.so` `SQLBindParameter` crashes. If an underlying native driver fault still occurs, the isolated CLI worker captures the crash and marks only that HANA server `OFFLINE` without affecting other servers.
- **Encrypted connection error on older SQL Server instances:**
  `api.php` defaults to `Encrypt=yes`. If a legacy SQL Server does not support TLS 1.2+, set `'encrypt' => false` for that specific server entry in `chronosql-config.php`.
- **SAP HANA `HDBODBC` connection or driver not found error:**
  Ensure the 64-bit SAP HANA Client (`HDBODBC` on Windows, or `libodbcHDB.so` registered in `/etc/odbcinst.ini` on Linux) is installed on the web server host and `extension=pdo_odbc` is enabled in `php.ini`. Verify the tenant port (`3<InstanceNo>15`, `3<InstanceNo>13`, or `3<InstanceNo>41`).
- **SAP HANA Layer 2 (ABAP / SM37) jobs do not appear:**
  Confirm `'enableAbapJobs' => true`, verify your ABAP schema name (`SAPHANADB`, `SAPABAP1`, or `SAPSR3`), and ensure the HANA user has `SELECT` privilege on `<abapSchema>.TBTCO`.
- **"Agent History Retention Notice" banner appears:**
  SQL Agent's default 100-row-per-job limit trimmed older executions. Run `sp_set_sqlagent_properties` (Step 3) to retain more history.
- **No `☠` Deadlock markers appear:**
  Ensure Error 1205 logging (`sp_altermessage 1205, 'WITH_LOG', 'true'`) and an enabled SQL Agent alert on Message ID 1205 exist (Step 3).
- **"No telemetry" on CPU, Reads/Mem, or NetWait/Net curves:**
  For MSSQL, verify `VIEW SERVER STATE` and Query Store + `VIEW DATABASE STATE` on user databases (Steps 2 & 7). For SAP HANA, verify `MONITORING` / `SELECT` on `SYS.M_LOAD_HISTORY_HOST`. Then click **`Refresh`**.
- **PostgreSQL `pdo_pgsql` fails to load under Apache on Windows:**
  Add your PHP directory to the Windows System `PATH` or copy `libpq.dll` into Apache's `bin/` folder, then restart Apache.
- **AI shows "Local AI Unavailable" even though Ollama is running:**
  On Windows, PHP may try IPv6 (`::1`) first for `localhost`. Always set `'base_url' => 'http://127.0.0.1:11434'` in `chronosql-config.php` and verify `http://127.0.0.1:11434/api/tags` returns JSON.
- **`401 Unauthorized` loop or `500 Internal Server Error` after adding `.htaccess`:**
  Double-check the `AuthUserFile` path inside `.htaccess` (use forward slashes `/` on Windows, e.g., `C:/xampp/apache/conf/chronosql.htpasswd`), verify `AllowOverride All` in `httpd.conf`, and confirm the `.htpasswd` file exists.

---

## 8. Author, Contributing & License

### Author
Initiated and developed by **Okan Tunatan** starting in **2022**.

### Open Source & Contributions
This project is released as **open-source software**. Everyone is welcome to submit bug reports, feature ideas, or pull requests, and to fork or customize it under the terms of the **GNU AGPLv3** license.

### License (GNU AGPLv3)
This software is licensed under the **GNU Affero General Public License v3.0 (AGPL-3.0)** — see the [LICENSE](./LICENSE) file for full details.

- **Free & Open Source:** You may use, study, modify, and self-host ChronoSQL for personal or internal organizational use.
- **Copyleft & Network Use:** Any modified version that you distribute or make available over a network (including as a hosted service / SaaS) must also be licensed under **AGPL-3.0** with its complete source code made available and original copyright notices preserved.
- **Commercial Licensing:** If you wish to integrate ChronoSQL into a closed-source commercial product or require a commercial license without AGPL-3.0 obligations, please contact the author (**Okan Tunatan**).

This software is provided *"as is"*, without warranty of any kind, express or implied.
