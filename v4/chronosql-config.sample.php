<?php
declare(strict_types=1);

return [
    // =========================================================================
    // 1. GLOBAL SETTINGS
    // =========================================================================
    'timezone'             => 'Europe/Zurich', // Single display timezone (PHP TZ); all server clocks, schedules, and charts are normalized to this timezone
    'autoRefreshSeconds'   => 30,              // Frontend background polling interval in seconds (minimum effective value: 10; paused in hidden tabs)
    'cacheSeconds'         => 20,              // Server-side JSON cache TTL (seconds) for current/future views (past dates automatically cache for 24h)
    'workerTimeoutSeconds' => 25,              // Hard per-server CLI worker timeout in seconds (must exceed individual server 'timeout' values)

    // =========================================================================
    // 2. LOCAL AI / OLLAMA CONFIGURATION
    // =========================================================================
    'llm' => [
        'enabled'         => true,                     // true = enable local AI features (Ask Agent, Analyze Job/Error, Report Summary); false = hide AI UI
        'base_url'        => 'http://127.0.0.1:11434', // Ollama HTTP API base URL (prefer 127.0.0.1 over localhost on Windows to avoid IPv6 ::1 delays)
        'model'           => 'qwen2.5-coder:7b',       // Installed Ollama model tag (minimum 7b recommended; avoid 3b models due to hallucinations)
        'connect_timeout' => 2,                        // Connection timeout (seconds) for /api/tags health check and initial handshake
        'request_timeout' => 90,                       // Maximum streaming timeout (seconds) while waiting for LLM token generation
    ],

    // =========================================================================
    // 3. PRIMARY MONITORED ENVIRONMENTS (SQL SERVER & SAP HANA)
    // =========================================================================
    'environments' => [
        'MSSQL_Prod' => [
            'enabled'                => true,                                       // true = monitor this instance; false = skip without deleting the entry
            'driver'                 => 'mssql',                                    // Engine driver: 'mssql' (SQL Server Agent) or 'hana' (SAP HANA Native)
            'label'                  => 'SQL Prod (Main)',                          // Display name shown on the timeline left panel, badges, and reports
            'description'            => 'Production SQL Server Always On Cluster',  // Short subtitle displayed underneath the server label
            'badgeColor'             => 'emerald',                                  // Named color (emerald, sky, blue, indigo, violet, amber, rose, slate) or CSS hex (#059669)
            'serverName'             => 'sql-prod-01.corp.local',                   // Hostname, IP address, or HOST\INSTANCE name
            'port'                   => 1433,                                       // TCP port (default 1433; set null or '' for dynamic named instance ports)
            'databaseName'           => 'msdb',                                     // Initial database (must be 'msdb' for SQL Server Agent system tables)
            'useWindowsAuth'         => false,                                      // true = Integrated Windows Auth (IIS/service account); false = SQL login below
            'sqlUsername'            => 'sqlagent_monitor',                     // Least-privilege read-only SQL login (ignored when useWindowsAuth is true)
            'sqlPassword'            => 'REPLACE_WITH_PASSWORD',                    // SQL login password (or use getenv('ENV_VAR') to avoid plaintext secrets)
            'encrypt'                => true,                                       // Enable TLS/SSL encryption (default true; set false only for legacy servers without TLS)
            'trustServerCertificate' => true,                                       // true = trust self-signed certs; false = require a valid internal CA certificate
            'timeout'                => 8,                                          // Login and query timeout in seconds (prevents one offline server from stalling others)
            'externalJobsTable'      => '',                                         // Optional co-located external scheduler table on this instance (e.g. 'dbo.ExternalSchedulerRuns')
            'excludeJobs'            => 'syspolicy_purge_history;*_temp',           // Semicolon-separated job names/wildcards (* supported, case-insensitive) to hide everywhere
        ],

        'SAP_HANA_Prod' => [
            'enabled'                => true,                                                 // true = monitor this SAP HANA instance; false = skip
            'driver'                 => 'hana',                                               // Uses HDBODBC driver for Layer 1 backups/telemetry and optional Layer 2 SM37 jobs
            'label'                  => 'SAP HANA Prod',                                      // Display name shown on the timeline and reports
            'description'            => 'SAP S/4HANA Production (Backups, Telemetry & SM37)', // Short subtitle displayed underneath the server label
            'badgeColor'             => 'sky',                                                // Badge color token or hex code
            'serverName'             => 'hana-prod-01.corp.local',                            // SAP HANA host name or IP address
            'port'                   => 30015,                                                // HANA SQL port (e.g. 3<inst>15 single/tenant, 3<inst>13 SystemDB, 3<inst>41+ tenant)
            'odbcDriver'             => 'HDBODBC',                                            // Installed SAP HANA ODBC driver name ('HDBODBC' for 64-bit)
            'odbcDsn'                => '',                                                   // Optional System ODBC DSN name (if set, overrides serverName, port, and odbcDriver)
            'databaseName'           => '',                                                   // Optional CURRENTSCHEMA; leave empty when querying fully qualified SYS/ABAP schemas
            'sqlUsername'            => 'CHRONOSQL_MON',                                      // Read-only HANA user (needs MONITORING role; plus SELECT on TBTCO for Layer 2)
            'sqlPassword'            => 'REPLACE_WITH_PASSWORD',                              // Password for the HANA monitoring user
            'encrypt'                => true,                                                 // Enable TLS/SSL transport (ENCRYPT=TRUE in ODBC connection string)
            'sslValidateCertificate' => false,                                                // false = allow self-signed TLS certs; true = enforce CA certificate validation
            'timeout'                => 10,                                                   // ODBC connection timeout in seconds (converted to ms for connectTimeout)
            'enableBackupJobs'       => true,                                                 // Layer 1: true = read SYS.M_BACKUP_CATALOG (Data/Log backups & 30-run trends)
            'enableAbapJobs'         => true,                                                 // Layer 2: true = read SAP ABAP SM37 jobs from TBTCO (verify Full-Use HANA license first)
            'abapSchema'             => 'SAPHANADB',                                          // Schema containing the ABAP TBTCO table (typically 'SAPHANADB' or 'SAPSR3')
            'abapTable'              => 'TBTCO',                                              // ABAP background job header table name (default 'TBTCO')
            'excludeJobs'            => 'HANA: Log Backup;SAP_WORKFLOW_*;SAP_COLLECTOR_*',    // Semicolon-separated HANA backup or ABAP job names/wildcards (*) to hide
        ],
    ],

    // =========================================================================
    // 4. EXTERNAL DATABASE SCHEDULER SOURCES (OPTIONAL)
    // =========================================================================
    'externalSources' => [
        'Airflow_PG' => [
            'enabled'      => false,                            // true = poll this external scheduler table; false = ignore
            'driver'       => 'pgsql',                          // External DB driver: 'pgsql', 'mysql', 'mssql', or 'hana'
            'label'        => 'Airflow ETL',                    // Row label displayed on the timeline
            'description'  => 'Apache Airflow DAG Run Logs',    // Short subtitle displayed under the row label
            'sourceSystem' => 'Airflow',                        // Badge text on job cards and 'platform' identifier sent to AI analysis
            'badgeColor'   => 'amber',                          // Badge color token or hex code
            'serverName'   => 'pg-etl-01.corp.local',           // Hostname or IP of the external database server
            'port'         => 5432,                             // Database TCP port (5432 = PostgreSQL, 3306 = MySQL/MariaDB, 1433 = MSSQL)
            'databaseName' => 'etl_ops',                        // Database containing the external scheduler log table
            'sqlUsername'  => 'chronosql_ro',                   // Read-only database user (SELECT privilege on target table is sufficient)
            'sqlPassword'  => 'REPLACE_WITH_PASSWORD',          // Password for the read-only user
            'table'        => 'public.external_scheduler_runs', // Target table (schema-adaptive reader auto-detects start/end/status/job columns)
            'timeout'      => 8,                                // Connection timeout in seconds
            'excludeJobs'  => 'heartbeat_*;*_healthcheck',      // Semicolon-separated external job names/wildcards (*) to exclude
        ],
    ],
];
