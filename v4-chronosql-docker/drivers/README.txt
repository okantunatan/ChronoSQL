================================================================================
ChronoSQL Docker — Optional SAP HANA Client (Linux x86_64) Setup Guide
================================================================================

Due to SAP licensing terms, the SAP HANA Client driver is not distributed with
this repository.

If you do NOT monitor SAP HANA, leave this folder as-is (only this README.txt).
The Docker build will automatically skip SAP HANA installation without errors.

--------------------------------------------------------------------------------
1. WHICH DRIVER PACKAGE TO DOWNLOAD
--------------------------------------------------------------------------------
- Download the official "SAP HANA Client" for Linux x86_64 from the SAP Support
  Portal (or SAP Development Tools).
- Supported formats : .tgz or .tar.gz archive containing the "hdbinst" installer
                      (e.g., IMDB_CLIENT20_xxx_linuxx86_64.tgz).
- Do NOT use        : Windows (.exe / .zip) or ARM64 packages.

--------------------------------------------------------------------------------
2. EXACT FILES TO ADD / MODIFY
--------------------------------------------------------------------------------
[A] Place the archive here (drivers/):
    - Copy ONLY ONE .tgz or .tar.gz file directly into this "drivers/" folder.
    - Do NOT extract the archive manually.
    - (.gitignore automatically ignores *.tgz, *.tar.gz, and *.zip so the
      proprietary SAP archive will never be committed to Git.)

[B] Files you do NOT need to edit:
    - Dockerfile          : Automatically detects the archive, runs
                            "hdbinst --batch --path=/opt/sap/hdbclient", and
                            registers [HDBODBC] in /etc/odbcinst.ini.
    - docker-compose.yml  : No changes required.

[C] Update your "chronosql-config.php" (on the host machine):
    - Under 'environments', enable your SAP HANA entry and verify these keys:
        'enabled'        => true,
        'driver'         => 'hana',
        'odbcDriver'     => 'HDBODBC',   // Must match the [HDBODBC] entry
        'odbcDsn'        => '',          // Leave empty unless using a custom DSN
        'serverName'     => '<hana-host-or-ip>',
        'port'           => 30015,       // 3<InstanceNo>15, 3<InstanceNo>13, or 3<InstanceNo>41
        'sqlUsername'    => 'CHRONOSQL_MON',
        'sqlPassword'    => '<password>',
        'enableBackupJobs' => true,
        'enableAbapJobs'   => false,     // Set true only if licensed (Full-Use HANA)

--------------------------------------------------------------------------------
3. BUILD & VERIFY
--------------------------------------------------------------------------------
1. Build and start the container:
     docker compose up -d --build

2. Verify that the [HDBODBC] driver was registered inside the container:
     docker exec chronosql odbcinst -q -d
     docker exec chronosql ls -la /opt/sap/hdbclient/libodbcHDB.so

   Expected output: "[HDBODBC]" listed and "libodbcHDB.so" present.
   (Linux PDO_ODBC segmentation-fault protection via HanaSafePdo is enabled
   automatically in api.php — no extra PHP configuration is needed.)