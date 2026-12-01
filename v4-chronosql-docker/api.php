<?php
declare(strict_types=1);

/**
 * ============================================================================
 * ChronoSQL Backend API
 * Modular architecture with numbered modules for rapid maintenance & updates.
 * ============================================================================
 */

// ============================================================================
// MODULE 01: BOOTSTRAP, CONFIG LOADING & GLOBAL HELPERS
// ============================================================================

error_reporting(E_ALL);
ini_set('display_errors', '0');

// Resolve config.php outside the web root first (env var -> parent dirs -> local fallback)
$configCandidates = array_filter([
    getenv('CHRONOSQL_CONFIG_PATH') ?: null,
    dirname(__DIR__, 2) . '/chronosql-config.php',
    dirname(__DIR__) . '/chronosql-config.php',
    __DIR__ . '/config.php',
]);

$configPath = null;
foreach ($configCandidates as $candidate) {
    if (is_file($candidate)) {
        $configPath = $candidate;
        break;
    }
}

if ($configPath === null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Missing configuration file.']);
    exit;
}

$config = require $configPath;

if (!empty($config['timezone'])) {
    date_default_timezone_set((string)$config['timezone']);
}

/**
 * Send a JSON response and terminate execution.
 */
function sendJson(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Sanitize exception messages before returning them to the browser.
 */
function sanitizeErrorMessage(Throwable $e): string
{
    $msg = trim($e->getMessage());
    // Strip potential password or sensitive DSN fragments
    $msg = (string)preg_replace('/(PWD|Password)\s*=\s*[^;]+/i', '$1=***', $msg);
    if (strlen($msg) > 260) {
        $msg = substr($msg, 0, 260) . '...';
    }
    return $msg !== '' ? $msg : 'Unexpected server error.';
}

/**
 * Validate a configured SQL table or schema.table identifier.
 */
function validateSqlTableIdentifier(string $table): string
{
    $trimmed = trim($table);
    if ($trimmed === '' || !preg_match('/^[a-zA-Z0-9_.\[\]"`\-]+$/', $trimmed)) {
        throw new RuntimeException('Invalid configured table identifier.');
    }
    if (strpos($trimmed, '..') !== false || strpos($trimmed, '--') !== false) {
        throw new RuntimeException('Invalid configured table identifier.');
    }
    return $trimmed;
}

/**
 * Sanitize external run URLs so only http and https protocols are emitted.
 */
function sanitizeExternalUrl(string $rawUrl): string
{
    $url = trim($rawUrl);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    return '';
}

/**
 * Compute a deterministic hash of configured servers so multiple installs never share cache entries.
 */
function buildConfigHash(array $config): string
{
    $sig = [
        'tz' => date_default_timezone_get(),
        'servers' => [],
        'externals' => [],
    ];
	foreach (($config['environments'] ?? $config['servers'] ?? []) as $k => $srv) {
        $sig['servers'][] = [
            'k' => (string)($srv['key'] ?? $k),
            'drv' => (string)($srv['driver'] ?? $srv['dbDriver'] ?? 'mssql'),
            'h' => (string)($srv['serverName'] ?? $srv['host'] ?? $srv['server'] ?? ''),
            'p' => (string)($srv['port'] ?? ''),
            'd' => (string)($srv['databaseName'] ?? $srv['database'] ?? $srv['db'] ?? ''),
            'e' => !isset($srv['enabled']) || (bool)$srv['enabled'],
            'ex' => $srv['excludeJobs'] ?? '',
            'abap' => !empty($srv['enableAbapJobs']) ? (string)($srv['abapSchema'] ?? 'SAPHANADB') : '',
        ];
    }
    foreach (($config['externalSources'] ?? $config['external_sources'] ?? []) as $k => $ext) {
        $sig['externals'][] = [
            'k' => (string)($ext['key'] ?? $k),
            'drv' => (string)($ext['driver'] ?? $ext['dbDriver'] ?? ''),
            'h' => (string)($ext['serverName'] ?? $ext['host'] ?? $ext['server'] ?? ''),
            't' => (string)($ext['table'] ?? ''),
            'e' => !isset($ext['enabled']) || (bool)$ext['enabled'],
            'ex' => $ext['excludeJobs'] ?? '',
        ];
    }
    return substr(hash('sha256', (string)json_encode($sig)), 0, 16);
}

/**
 * Format duration in seconds into a human-readable compact string.
 */
function formatDurationSec(int $sec): string
{
    $sec = max(0, $sec);
    if ($sec < 60) {
        return $sec . 's';
    }
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    if ($h > 0) {
        return sprintf('%dh %dm', $h, $m);
    }
    return $s > 0 ? sprintf('%dm %ds', $m, $s) : sprintf('%dm', $m);
}

/**
 * Convert SQL Server Agent integer duration (HHMMSS) to total seconds.
 */
function agentDurationToSec($raw): int
{
    $val = (int)$raw;
    $s = $val % 100;
    $m = intdiv($val, 100) % 100;
    $h = intdiv($val, 10000);
    return ($h * 3600) + ($m * 60) + $s;
}

/**
 * Convert SQL Server Agent integer date (YYYYMMDD) and time (HHMMSS) to ISO parts.
 */
function agentDateTimeToParts($runDate, $runTime): array
{
    $d = str_pad((string)(int)$runDate, 8, '0', STR_PAD_LEFT);
    $t = str_pad((string)(int)$runTime, 6, '0', STR_PAD_LEFT);
    return [
        'date' => substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2),
        'time' => substr($t, 0, 2) . ':' . substr($t, 2, 2),
        'fullTime' => substr($t, 0, 2) . ':' . substr($t, 2, 2) . ':' . substr($t, 4, 2),
    ];
}

/**
 * Convert a server-local timestamp (with known UTC offset in minutes) to the display timezone.
 */
function convertServerLocalToDisplay(string $localDateTimeStr, int $serverOffsetMin, DateTimeZone $displayTz): DateTimeImmutable
{
    $sign = $serverOffsetMin >= 0 ? '+' : '-';
    $absMin = abs($serverOffsetMin);
    $offsetStr = sprintf('%s%02d:%02d', $sign, intdiv($absMin, 60), $absMin % 60);
    $srcTz = new DateTimeZone($offsetStr);
    $dt = new DateTimeImmutable($localDateTimeStr, $srcTz);
    return $dt->setTimezone($displayTz);
}

/**
 * Map SQL Server Agent run_status integer to normalized frontend status.
 */
function mapAgentRunStatus($status): string
{
    switch ((int)$status) {
        case 0: return 'failed';
        case 1: return 'succeeded';
        case 2: return 'running';
        case 3: return 'canceled';
        case 4: return 'running';
        default: return 'scheduled';
    }
}

/**
 * Normalize external scheduler status strings into ChronoSQL status tokens.
 */
function normalizeExternalStatus(string $raw): string
{
    $s = strtolower(trim($raw));
    if (in_array($s, ['f', 'finished', 'ok', 'success', 'succeeded', 'successful', 'completed', 'done'], true)) {
        return 'succeeded';
    }
    if (in_array($s, ['a', 'aborted', 'fail', 'failed', 'error', 'errored'], true)) {
        return 'failed';
    }
    if (in_array($s, ['r', 'running', 'active', 'in_progress', 'executing'], true)) {
        return 'running';
    }
    if (in_array($s, ['c', 'canceled', 'cancelled', 'cancel pending', 'killed', 'stopped'], true)) {
        return 'canceled';
    }
    if (in_array($s, ['m', 'missed', 'skipped', 'overdue'], true)) {
        return 'missed';
    }
    return 'scheduled';
}

/**
 * Map named Tailwind badgeColor tokens (e.g. 'emerald', 'amber') or hex codes to valid CSS hex colors.
 */
function resolveBadgeColor(array $cfg, string $fallback = '#059669'): string
{
    $raw = trim((string)($cfg['color'] ?? $cfg['badgeColor'] ?? ''));
    if ($raw === '') {
        return $fallback;
    }
    if ($raw[0] === '#' || stripos($raw, 'rgb') === 0 || stripos($raw, 'hsl') === 0) {
        return $raw;
    }
    $palette = [
        'emerald' => '#059669',
        'green'   => '#16a34a',
        'teal'    => '#0d9488',
        'cyan'    => '#0891b2',
        'sky'     => '#0284c7',
        'blue'    => '#2563eb',
        'indigo'  => '#4f46e5',
        'violet'  => '#7c3aed',
        'purple'  => '#9333ea',
        'amber'   => '#d97706',
        'orange'  => '#ea580c',
        'rose'    => '#e11d48',
        'red'     => '#dc2626',
        'pink'    => '#db2777',
        'slate'   => '#475569',
    ];
    return $palette[strtolower($raw)] ?? $fallback;
}

/**
 * Determine whether a SQL Agent job owner looks like a built-in or dedicated service account.
 */
function isServiceOrSystemOwner(string $ownerName): bool
{
    $ownerLower = strtolower(trim($ownerName));
    if ($ownerLower === '' || $ownerLower === 'sa') {
        return true;
    }
    if (strpos($ownerLower, 'nt service\\') === 0 || strpos($ownerLower, 'nt authority\\') === 0) {
        return true;
    }
    if (strpos($ownerLower, '##') === 0) {
        return true;
    }
    // Extract account part after optional DOMAIN\ prefix
    $account = $ownerLower;
    if (($pos = strrpos($ownerLower, '\\')) !== false) {
        $account = substr($ownerLower, $pos + 1);
    }
    // Recognize common dedicated service account naming conventions
    if (preg_match('/^(svc[_\-.]|srv[_\-.]|sa[_\-.]|sql[_\-.]|agent[_\-.]|etl[_\-.]|batch[_\-.]|app[_\-.])/', $account)) {
        return true;
    }
    if (substr($account, -1) === '$') {
        // gMSA / managed service account
        return true;
    }
    return false;
}

/**
 * Find a configured server or external source entry by associative array key or explicit 'key' field.
 */
function findConfiguredServer(array $config, string $serverKey): ?array
{
    $sqlServers = $config['environments'] ?? $config['servers'] ?? [];
    foreach ($sqlServers as $k => $srv) {
        $resolvedKey = (string)($srv['key'] ?? $k);
        if ($resolvedKey === $serverKey) {
            $srv['key'] = $resolvedKey;
            return $srv;
        }
    }

    $externals = $config['externalSources'] ?? $config['external_sources'] ?? [];
    foreach ($externals as $k => $ext) {
        $resolvedKey = (string)($ext['key'] ?? $k);
        if ($resolvedKey === $serverKey) {
            $ext['key'] = $resolvedKey;
            $ext['isExternalSource'] = true;
            return $ext;
        }
    }

    return null;
}




/**
 * Parse server-level excludeJobs config (semicolon-separated string or array) into clean wildcard patterns.
 */
function parseExcludeJobPatterns($raw): array
{
    if (is_array($raw)) {
        $items = $raw;
    } else {
        $str = trim((string)$raw);
        if ($str === '') {
            return [];
        }
        $items = explode(';', $str);
    }

    $patterns = [];
    foreach ($items as $item) {
        $clean = trim((string)$item);
        if ($clean !== '') {
            $patterns[] = $clean;
        }
    }
    return $patterns;
}

/**
 * Check whether a job name matches any wildcard pattern (* supported, case-insensitive).
 */
function isJobExcluded(string $jobName, array $patterns): bool
{
    if (empty($patterns)) {
        return false;
    }
    foreach ($patterns as $pattern) {
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i';
        if (preg_match($regex, $jobName) === 1) {
            return true;
        }
    }
    return false;
}

/**
 * Filter excluded jobs out of tasks, disabledJobs, and healthAudit sections for a server payload.
 */
function applyExcludeJobsFilter(array $serverData, array $srvConfig): array
{
    $patterns = parseExcludeJobPatterns($srvConfig['excludeJobs'] ?? '');
    if (empty($patterns)) {
        return $serverData;
    }

    if (!empty($serverData['tasks'])) {
        $serverData['tasks'] = array_values(array_filter(
            $serverData['tasks'],
            static fn(array $t): bool => !isJobExcluded((string)($t['jobName'] ?? ''), $patterns)
        ));
    }

    if (!empty($serverData['disabledJobs'])) {
        $serverData['disabledJobs'] = array_values(array_filter(
            $serverData['disabledJobs'],
            static fn(array $d): bool => !isJobExcluded((string)($d['jobName'] ?? ''), $patterns)
        ));
    }

    if (!empty($serverData['healthAudit']) && is_array($serverData['healthAudit'])) {
        foreach (['riskyOwners', 'noEmailAlert', 'zeroRetries', 'subDayRecurring'] as $auditKey) {
            if (!empty($serverData['healthAudit'][$auditKey])) {
                $serverData['healthAudit'][$auditKey] = array_values(array_filter(
                    $serverData['healthAudit'][$auditKey],
                    static fn(array $a): bool => !isJobExcluded((string)($a['jobName'] ?? ''), $patterns)
                ));
            }
        }
    }

    return $serverData;
}


// ============================================================================
// MODULE 02: DATE RANGE RESOLVER (CUSTOM RANGE & +/-1 DAY CONSISTENCY)
// ============================================================================

/**
 * Resolve explicit startDate/endDate or legacy date/days into an ordered array of ISO dates.
 * Caps total span to 31 days to protect database performance.
 */
function resolveDateRange(array $queryParams): array
{
    $today = date('Y-m-d');
    $maxSpanDays = 31;

    $rawStart = trim((string)($queryParams['startDate'] ?? ''));
    $rawEnd = trim((string)($queryParams['endDate'] ?? ''));

    $isValidIso = static function (string $d): bool {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    };

    if ($isValidIso($rawStart) && $isValidIso($rawEnd)) {
        $startTs = strtotime($rawStart);
        $endTs = strtotime($rawEnd);
        if ($endTs < $startTs) {
            [$startTs, $endTs] = [$endTs, $startTs];
        }
        $dates = [];
        $cursor = $startTs;
        while ($cursor <= $endTs && count($dates) < $maxSpanDays) {
            $dates[] = date('Y-m-d', $cursor);
            $cursor = strtotime('+1 day', $cursor);
        }
        return $dates;
    }

    // Legacy / quick-button mode: date + days
    $baseDate = $isValidIso((string)($queryParams['date'] ?? '')) ? (string)$queryParams['date'] : $today;
    $days = max(1, min($maxSpanDays, (int)($queryParams['days'] ?? 3)));

    // When days === 3 and anchorMode is centered (default), always build [date - 1, date, date + 1]
    $anchorMode = (string)($queryParams['anchor'] ?? 'center3');
    if ($days === 3 && $anchorMode === 'center3') {
        $baseTs = strtotime($baseDate);
        return [
            date('Y-m-d', strtotime('-1 day', $baseTs)),
            date('Y-m-d', $baseTs),
            date('Y-m-d', strtotime('+1 day', $baseTs)),
        ];
    }

    $dates = [];
    $startTs = strtotime($baseDate);
    for ($i = 0; $i < $days; $i++) {
        $dates[] = date('Y-m-d', strtotime("+{$i} day", $startTs));
    }
    return $dates;
}

// ============================================================================
// MODULE 03: APP-SCOPED FILE-BASED RESPONSE CACHE
// ============================================================================

function getCacheDirectory(): string
{
    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    // Protect cache folder against direct web access on Apache
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_dir($dir) && !is_file($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    }
    return $dir;
}

function getCacheFilePath(string $cacheKey): string
{
    $dir = getCacheDirectory();
    return $dir . DIRECTORY_SEPARATOR . hash('sha256', $cacheKey) . '.json';
}

function readCache(string $cacheKey, int $ttlSeconds): ?array
{
    if ($ttlSeconds <= 0) {
        return null;
    }
    $file = getCacheFilePath($cacheKey);
    if (!is_file($file)) {
        return null;
    }
    if ((time() - filemtime($file)) > $ttlSeconds) {
        return null;
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function writeCache(string $cacheKey, array $data): void
{
    $file = getCacheFilePath($cacheKey);
    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

// ============================================================================
// MODULE 04: DATABASE CONNECTION FACTORY (MSSQL, PGSQL, MYSQL, SAP HANA)
// ============================================================================

/**
 * Emulates prepared statements for SAP HANA over Linux PDO_ODBC
 * to avoid native SQLBindParameter segmentation faults in libodbcHDB.so.
 */
class HanaEmulatedStatement implements IteratorAggregate
{
    private PDO $pdo;
    private string $sql;
    private ?PDOStatement $stmt = null;
    private array $bound = [];
    private array $boundTypes = [];

    public function __construct(PDO $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[$param] = $value;
        $this->boundTypes[$param] = $type;
        return true;
    }

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[$param] = &$var;
        $this->boundTypes[$param] = $type;
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $values = $params ?? $this->bound;
        $sql = $this->interpolate($this->sql, $values);
        $this->stmt = $this->pdo->query($sql);
        return $this->stmt !== false;
    }

    private function quoteVal(mixed $val, ?int $type = null): string
    {
        if ($val === null || $type === PDO::PARAM_NULL) {
            return 'NULL';
        }
        if ($type === PDO::PARAM_INT) {
            return (string)(int)$val;
        }
        if (is_bool($val) || $type === PDO::PARAM_BOOL) {
            return $val ? '1' : '0';
        }
        if (is_int($val) || is_float($val)) {
            return (string)$val;
        }
        // Escape single quotes and strip NUL bytes for safe SQL literal interpolation
        $clean = str_replace("\0", '', (string)$val);
        return "'" . str_replace("'", "''", $clean) . "'";
    }

    private function interpolate(string $sql, array $params): string
    {
        if (empty($params)) {
            return $sql;
        }
        $isPositional = array_is_list($params);
        $posIdx = 0;

        // Skip single-quoted SQL literals while replacing ? and :named placeholders
        return (string)preg_replace_callback("/'(?:''|[^'])*'|\?|:[a-zA-Z0-9_]+/", function ($m) use ($params, $isPositional, &$posIdx) {
            $tok = $m[0];
            if ($tok[0] === "'") {
                return $tok;
            }
            if ($tok === '?') {
                $lookupKey = $isPositional ? $posIdx : ($posIdx + 1);
                $val = $params[$lookupKey] ?? null;
                $type = $this->boundTypes[$lookupKey] ?? null;
                $posIdx++;
                return $this->quoteVal($val, $type);
            }
            $key = array_key_exists($tok, $params) ? $tok : ltrim($tok, ':');
            if (!array_key_exists($key, $params)) {
                return $tok;
            }
            $type = $this->boundTypes[$tok] ?? $this->boundTypes[$key] ?? null;
            return $this->quoteVal($params[$key], $type);
        }, $sql);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->stmt ? $this->stmt->fetchAll() : []);
    }

    public function __call(string $name, array $args): mixed
    {
        return $this->stmt ? $this->stmt->$name(...$args) : false;
    }
}

/**
 * PDO subclass for SAP HANA that routes prepare() through HanaEmulatedStatement.
 */
class HanaSafePdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        return new HanaEmulatedStatement($this, $query);
    }
}




/**
 * Create a PDO connection according to the server's configured driver and auth mode.
 */
function createDbConnection(array $srv): PDO
{
    $driver = strtolower((string)($srv['driver'] ?? $srv['dbDriver'] ?? 'mssql'));
    $host = (string)($srv['serverName'] ?? $srv['host'] ?? $srv['server'] ?? 'localhost');
    $port = $srv['port'] ?? null;
    $defaultDb = ($driver === 'hana') ? '' : 'msdb';
    $db = (string)($srv['databaseName'] ?? $srv['database'] ?? $srv['db'] ?? $defaultDb);
    $useWinAuth = !empty($srv['useWindowsAuth']);
    $user = (string)($srv['sqlUsername'] ?? $srv['username'] ?? $srv['user'] ?? $srv['uid'] ?? '');
    $pass = (string)($srv['sqlPassword'] ?? $srv['password'] ?? $srv['pass'] ?? $srv['pwd'] ?? '');
    $timeout = (int)($srv['timeout'] ?? 8);

    // Base PDO options supported across all drivers (never include PDO::ATTR_TIMEOUT for sqlsrv/odbc)
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    if ($driver === 'mssql') {
        $serverPart = ($port !== null && $port !== '') ? "{$host},{$port}" : $host;
        // Default to encrypted transport; allow explicit per-server override in config
        $encrypt = isset($srv['encrypt']) ? ($srv['encrypt'] ? 'yes' : 'no') : 'yes';
        $trustCert = isset($srv['trustServerCertificate']) ? ($srv['trustServerCertificate'] ? 'yes' : 'no') : 'yes';
        $dsn = "sqlsrv:Server={$serverPart};Database={$db};Encrypt={$encrypt};TrustServerCertificate={$trustCert};LoginTimeout={$timeout}";
		
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $options[PDO::SQLSRV_ATTR_QUERY_TIMEOUT] = $timeout;
        }

        if ($useWinAuth) {
            return new PDO($dsn, null, null, $options);
        }
        return new PDO($dsn, $user, $pass, $options);
    }

    if ($driver === 'pgsql') {
        $p = ($port !== null && $port !== '') ? $port : 5432;
        $dsn = "pgsql:host={$host};port={$p};dbname={$db}";
        $options[PDO::ATTR_TIMEOUT] = $timeout;
        return new PDO($dsn, $user, $pass, $options);
    }

    if ($driver === 'mysql') {
        $p = ($port !== null && $port !== '') ? $port : 3306;
        $dsn = "mysql:host={$host};port={$p};dbname={$db};charset=utf8mb4";
        $options[PDO::ATTR_TIMEOUT] = $timeout;
        return new PDO($dsn, $user, $pass, $options);
    }

    if ($driver === 'hana') {
        $odbcDsn = trim((string)($srv['odbcDsn'] ?? ''));
        if ($odbcDsn !== '') {
            $dsn = "odbc:DSN={$odbcDsn}";
        } else {
            $p = ($port !== null && $port !== '') ? $port : 30015;
            $odbcDriver = trim((string)($srv['odbcDriver'] ?? 'HDBODBC'));
            $encrypt = isset($srv['encrypt']) ? ($srv['encrypt'] ? 'TRUE' : 'FALSE') : 'TRUE';
            $sslValidate = isset($srv['sslValidateCertificate']) ? ($srv['sslValidateCertificate'] ? 'TRUE' : 'FALSE') : 'FALSE';
            $connectTimeoutMs = max(2000, $timeout * 1000);
			$dsn = "odbc:Driver={{$odbcDriver}};ServerNode={$host}:{$p};ENCRYPT={$encrypt};sslValidateCertificate={$sslValidate};connectTimeout={$connectTimeoutMs}";
            if ($db !== '') {
                $dsn .= ";CURRENTSCHEMA={$db}";
            }
        }
		
        // Use HanaSafePdo to bypass PDO_ODBC prepared statement segfaults on Linux
        return new HanaSafePdo($dsn, $user, $pass, $options);
    }

    throw new RuntimeException("Unsupported database driver: {$driver}");
}

// ============================================================================
// MODULE 05: SQL SERVER AGENT COLLECTOR (SCHEDULE PROJECTION, MISSED, LIVE DMV)
// ============================================================================

/**
 * Evaluate whether a SQL Server Agent schedule fires on a given server-local ISO date.
 * Supports one-time (1), daily (4), weekly (8), monthly (16), and monthly relative (32).
 */
function scheduleMatchesDate(array $sc, string $serverLocalIsoDate): bool
{
    $dateInt = (int)str_replace('-', '', $serverLocalIsoDate);
    $activeStart = (int)($sc['active_start_date'] ?? 0);
    $activeEnd = (int)($sc['active_end_date'] ?? 99991231);

    if ($activeStart > 0 && $dateInt < $activeStart) {
        return false;
    }
    if ($activeEnd > 0 && $dateInt > $activeEnd) {
        return false;
    }

    $freqType = (int)($sc['freq_type'] ?? 0);
    $freqInterval = (int)($sc['freq_interval'] ?? 0);
    $freqRel = (int)($sc['freq_relative_interval'] ?? 0);
    $freqRec = max(1, (int)($sc['freq_recurrence_factor'] ?? 1));

    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $serverLocalIsoDate);
    if (!$dt) {
        return false;
    }

    $anchorStart = $dt;
    if ($activeStart >= 19000101 && $activeStart <= 99991231) {
        $parsedAnchor = DateTimeImmutable::createFromFormat('!Ymd', (string)$activeStart);
        if ($parsedAnchor) {
            $anchorStart = $parsedAnchor;
        }
    }

    // One-time schedule
    if ($freqType === 1) {
        return $dateInt === $activeStart;
    }

    // Daily schedule (every N days)
    if ($freqType === 4) {
        $interval = max(1, $freqInterval);
        $daysDiff = (int)$anchorStart->diff($dt)->format('%r%a');
        return $daysDiff >= 0 && ($daysDiff % $interval) === 0;
    }

    // Weekly schedule (day-of-week bitmask + every N weeks)
    if ($freqType === 8) {
        $dow = (int)$dt->format('w'); // 0=Sun, 1=Mon, ..., 6=Sat
        $bit = 1 << $dow;
        if (($freqInterval & $bit) === 0) {
            return false;
        }
        $anchorSunday = $anchorStart->modify('-' . (int)$anchorStart->format('w') . ' days');
        $dtSunday = $dt->modify('-' . $dow . ' days');
        $daysDiff = (int)$anchorSunday->diff($dtSunday)->format('%r%a');
        if ($daysDiff < 0) {
            return false;
        }
        $weeksDiff = intdiv($daysDiff, 7);
        return ($weeksDiff % $freqRec) === 0;
    }

    // Monthly schedule (specific day of month, every N months)
    if ($freqType === 16) {
        if ((int)$dt->format('j') !== $freqInterval) {
            return false;
        }
        $monthsDiff = (((int)$dt->format('Y') - (int)$anchorStart->format('Y')) * 12)
            + ((int)$dt->format('n') - (int)$anchorStart->format('n'));
        return $monthsDiff >= 0 && ($monthsDiff % $freqRec) === 0;
    }

    // Monthly relative schedule (e.g. First Monday, Last Weekday, every N months)
    if ($freqType === 32) {
        $monthsDiff = (((int)$dt->format('Y') - (int)$anchorStart->format('Y')) * 12)
            + ((int)$dt->format('n') - (int)$anchorStart->format('n'));
        if ($monthsDiff < 0 || ($monthsDiff % $freqRec) !== 0) {
            return false;
        }

        $year = (int)$dt->format('Y');
        $month = (int)$dt->format('n');
        $daysInMonth = (int)$dt->format('t');
        $matchingDays = [];

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $cand = DateTimeImmutable::createFromFormat('!Y-n-j', "{$year}-{$month}-{$d}");
            if (!$cand) {
                continue;
            }
            $dow = (int)$cand->format('w'); // 0=Sun..6=Sat
            $matches = false;
            if ($freqInterval >= 1 && $freqInterval <= 7) {
                // SQL Agent: 1=Sun, 2=Mon, ..., 7=Sat
                $matches = ($dow === ($freqInterval - 1));
            } elseif ($freqInterval === 8) {
                // Any day
                $matches = true;
            } elseif ($freqInterval === 9) {
                // Weekday (Mon-Fri)
                $matches = ($dow >= 1 && $dow <= 5);
            } elseif ($freqInterval === 10) {
                // Weekend day (Sun or Sat)
                $matches = ($dow === 0 || $dow === 6);
            }
            if ($matches) {
                $matchingDays[] = $d;
            }
        }

        if (empty($matchingDays)) {
            return false;
        }

        $targetDay = null;
        if ($freqRel === 1) {
            $targetDay = $matchingDays[0] ?? null;
        } elseif ($freqRel === 2) {
            $targetDay = $matchingDays[1] ?? null;
        } elseif ($freqRel === 4) {
            $targetDay = $matchingDays[2] ?? null;
        } elseif ($freqRel === 8) {
            $targetDay = $matchingDays[3] ?? null;
        } elseif ($freqRel === 16) {
            $targetDay = $matchingDays[count($matchingDays) - 1] ?? null;
        }

        return $targetDay !== null && (int)$dt->format('j') === $targetDay;
    }

    return false;
}

/**
 * Expand a SQL Server Agent schedule into server-local HH:MM:SS slots for a single day.
 * Returns an array of ['time' => 'HH:MM:SS', 'stepMin' => int].
 */
function expandScheduleSlotsForDay(array $sc): array
{
    $startSec = agentDurationToSec($sc['active_start_time'] ?? 0);
    $endSec = agentDurationToSec($sc['active_end_time'] ?? 235959);
    if ($endSec <= 0 || $endSec > 86399) {
        $endSec = 86399;
    }

    $subType = (int)($sc['freq_subday_type'] ?? 1);
    $subInterval = max(1, (int)($sc['freq_subday_interval'] ?? 1));

    // Single execution at active_start_time
    if ($subType <= 1) {
        $h = intdiv($startSec, 3600) % 24;
        $m = intdiv($startSec % 3600, 60);
        $s = $startSec % 60;
        return [['time' => sprintf('%02d:%02d:%02d', $h, $m, $s), 'stepMin' => 1440]];
    }

    if ($subType === 2) {
        // Seconds (floor step to 60s for timeline legibility)
        $stepSec = max(60, $subInterval);
    } elseif ($subType === 4) {
        // Minutes
        $stepSec = $subInterval * 60;
    } elseif ($subType === 8) {
        // Hours
        $stepSec = $subInterval * 3600;
    } else {
        $h = intdiv($startSec, 3600) % 24;
        $m = intdiv($startSec % 3600, 60);
        $s = $startSec % 60;
        return [['time' => sprintf('%02d:%02d:%02d', $h, $m, $s), 'stepMin' => 1440]];
    }

    $stepMin = max(1, intdiv($stepSec, 60));
    $slots = [];
    $maxSlotsPerDay = 288; // Up to every 5 minutes across 24 hours
    for ($cur = $startSec; $cur <= $endSec && count($slots) < $maxSlotsPerDay; $cur += $stepSec) {
        $h = intdiv($cur, 3600) % 24;
        $m = intdiv($cur % 3600, 60);
        $s = $cur % 60;
        $slots[] = [
            'time' => sprintf('%02d:%02d:%02d', $h, $m, $s),
            'stepMin' => $stepMin,
        ];
    }

    return $slots;
}

/**
 * Evaluate duration anomaly using a baseline that excludes the run being judged
 * and applies both a relative (+50%) and absolute (+30s, baseline >= 30s) threshold.
 */
function evaluateDurationAnomaly(int $durSec, int $baselineSec): array
{
    if ($baselineSec < 30 || $durSec <= $baselineSec) {
        $ratio = $baselineSec > 0 ? round($durSec / $baselineSec, 2) : 1.0;
        return ['isAnomaly' => false, 'driftPercent' => 0, 'driftRatio' => $ratio];
    }
    $diffSec = $durSec - $baselineSec;
    $driftPct = (int)round(($diffSec / $baselineSec) * 100);
    $ratio = round($durSec / $baselineSec, 2);
    $isAnomaly = ($driftPct >= 50 && $diffSec >= 30);

    return [
        'isAnomaly' => $isAnomaly,
        'driftPercent' => $isAnomaly ? $driftPct : 0,
        'driftRatio' => $ratio,
    ];
}

/**
 * Collect jobs, execution history, live DMV status, disabled jobs, alerts, and health audit for an MSSQL server.
 */
function collectMssqlServerData(array $srv, array $datesInRange): array
{
    $pdo = createDbConnection($srv);
    $serverKey = (string)$srv['key'];
    $dateIndexMap = array_flip($datesInRange);
    $displayTz = new DateTimeZone(date_default_timezone_get());
    $nowDisplay = new DateTimeImmutable('now', $displayTz);

    // Query server's UTC offset and current clock for accurate cross-timezone alignment
    $tzRow = $pdo->query("
        SELECT
            DATEPART(TZOFFSET, SYSDATETIMEOFFSET()) AS tz_offset_min,
            CONVERT(VARCHAR(19), GETDATE(), 120) AS server_now
    ")->fetch();
    $serverOffsetMin = (int)($tzRow['tz_offset_min'] ?? 0);

    // Pad query window by -1/+1 day to capture timezone shifts and runs crossing midnight
    $rangeStartDt = new DateTimeImmutable($datesInRange[0] . ' 00:00:00', $displayTz);
    $rangeEndDt = (new DateTimeImmutable($datesInRange[count($datesInRange) - 1] . ' 23:59:59', $displayTz));
    $queryStartInt = (int)$rangeStartDt->modify('-2 days')->format('Ymd');
    $queryEndInt = (int)$rangeEndDt->modify('+1 day')->format('Ymd');

    // Check earliest retained history timestamp per job in msdb to avoid false "missed" flags after Agent log trimming
    $earliestHistoryIso = null;
    $earliestEpochByGuid = [];
    try {
        $minHistSql = "
            SELECT
                CAST(h.job_id AS VARCHAR(36)) AS job_guid,
                h.run_date,
                h.run_time
            FROM (
                SELECT
                    job_id,
                    run_date,
                    run_time,
                    ROW_NUMBER() OVER (PARTITION BY job_id ORDER BY run_date ASC, run_time ASC, instance_id ASC) AS rn
                FROM msdb.dbo.sysjobhistory
                WHERE step_id = 0
            ) h
            WHERE h.rn = 1
        ";
        foreach ($pdo->query($minHistSql)->fetchAll() as $mh) {
            $p = agentDateTimeToParts($mh['run_date'], $mh['run_time']);
            $minDisplay = convertServerLocalToDisplay("{$p['date']} {$p['fullTime']}", $serverOffsetMin, $displayTz);
            $earliestEpochByGuid[$mh['job_guid']] = $minDisplay->getTimestamp();
            $minIso = $minDisplay->format('Y-m-d');
            if ($earliestHistoryIso === null || $minIso < $earliestHistoryIso) {
                $earliestHistoryIso = $minIso;
            }
        }
    } catch (Throwable $e) {
        // Non-fatal
    }

    // 1. Fetch job metadata and complete schedule definitions
    $jobsSql = "
        SELECT
            CAST(j.job_id AS VARCHAR(36)) AS job_guid,
            j.name AS job_name,
            j.enabled AS job_enabled,
            COALESCE(c.name, 'Uncategorized') AS category_name,
            COALESCE(SUSER_SNAME(j.owner_sid), 'Unknown') AS owner_name,
            COALESCE(j.notify_level_email, 0) AS notify_level_email,
            COALESCE(s.schedule_id, 0) AS schedule_id,
            COALESCE(s.name, 'Unscheduled') AS schedule_name,
            COALESCE(s.enabled, 0) AS schedule_enabled,
            COALESCE(s.freq_type, 0) AS freq_type,
            COALESCE(s.freq_interval, 0) AS freq_interval,
            COALESCE(s.freq_subday_type, 0) AS freq_subday_type,
            COALESCE(s.freq_subday_interval, 0) AS freq_subday_interval,
            COALESCE(s.freq_relative_interval, 0) AS freq_relative_interval,
            COALESCE(s.freq_recurrence_factor, 1) AS freq_recurrence_factor,
            COALESCE(s.active_start_date, 0) AS active_start_date,
            COALESCE(s.active_end_date, 99991231) AS active_end_date,
            COALESCE(s.active_start_time, 0) AS active_start_time,
            COALESCE(s.active_end_time, 235959) AS active_end_time,
            COALESCE(js.next_run_date, 0) AS next_run_date,
            COALESCE(js.next_run_time, 0) AS next_run_time,
            COALESCE((SELECT MAX(retry_attempts) FROM msdb.dbo.sysjobsteps st WHERE st.job_id = j.job_id), 0) AS max_retries
        FROM msdb.dbo.sysjobs j
        LEFT JOIN msdb.dbo.syscategories c ON j.category_id = c.category_id
        LEFT JOIN msdb.dbo.sysjobschedules js ON j.job_id = js.job_id
        LEFT JOIN msdb.dbo.sysschedules s ON js.schedule_id = s.schedule_id
    ";
    $jobRows = $pdo->query($jobsSql)->fetchAll();

    // Fetch last 11 successful run durations per job so each run can be compared against a baseline excluding itself
    $recentSuccessByGuid = [];
    try {
        $baseSql = "
            WITH ranked AS (
                SELECT
                    CAST(job_id AS VARCHAR(36)) AS job_guid,
                    instance_id,
                    ((run_duration / 10000) * 3600) + (((run_duration / 100) % 100) * 60) + (run_duration % 100) AS dur_sec,
                    ROW_NUMBER() OVER (PARTITION BY job_id ORDER BY instance_id DESC) AS rn
                FROM msdb.dbo.sysjobhistory
                WHERE step_id = 0 AND run_status = 1
            )
            SELECT job_guid, instance_id, dur_sec
            FROM ranked
            WHERE rn <= 11
        ";
        foreach ($pdo->query($baseSql)->fetchAll() as $br) {
            $recentSuccessByGuid[$br['job_guid']][] = [
                'instanceId' => (int)$br['instance_id'],
                'durSec' => (int)$br['dur_sec'],
            ];
        }
    } catch (Throwable $e) {
        // Non-fatal
    }

    // Helper to compute 10-run average duration excluding a specific instance_id
    $computeBaselineSec = static function (string $guid, int $excludeInstanceId = 0) use ($recentSuccessByGuid): int {
        $samples = $recentSuccessByGuid[$guid] ?? [];
        $sum = 0;
        $cnt = 0;
        foreach ($samples as $smp) {
            if ($excludeInstanceId > 0 && $smp['instanceId'] === $excludeInstanceId) {
                continue;
            }
            $sum += $smp['durSec'];
            $cnt++;
            if ($cnt >= 10) {
                break;
            }
        }
        return $cnt > 0 ? (int)round($sum / $cnt) : 0;
    };

    $jobsByGuid = [];
    $isRecurringByGuid = [];
    $disabledJobs = [];
    $healthAudit = [
        'riskyOwners' => [],
        'noEmailAlert' => [],
        'zeroRetries' => [],
        'subDayRecurring' => [],
    ];
    $seenJobAudit = [];
    $seenSubDayAudit = [];

    foreach ($jobRows as $jr) {
        $guid = $jr['job_guid'];
        $jobEnabled = ((int)$jr['job_enabled']) === 1;
        $schedEnabled = ((int)$jr['schedule_enabled']) === 1;
        $hasSchedule = ($jr['schedule_name'] !== 'Unscheduled' && (int)$jr['schedule_id'] > 0);

        if (!isset($jobsByGuid[$guid])) {
            $jobsByGuid[$guid] = $jr;
            $jobsByGuid[$guid]['schedules'] = [];
        }
        if ($hasSchedule) {
            $jobsByGuid[$guid]['schedules'][] = $jr;
        }

        if ($hasSchedule && (!$jobEnabled || !$schedEnabled)) {
            $disabledJobs[] = [
                'id' => "{$serverKey}-dis-{$guid}-" . md5((string)$jr['schedule_name'] . '|' . $jr['schedule_id']),
                'jobName' => $jr['job_name'],
                'schedule' => $jr['schedule_name'],
                'jobEnabled' => $jobEnabled,
                'scheduleEnabled' => $schedEnabled,
                'owner' => $jr['owner_name'],
            ];
        }

        // Check all enabled schedules of a job for sub-day recurrence (not just the first row)
        if ($jobEnabled && $schedEnabled && (int)$jr['freq_subday_type'] > 1) {
            $isRecurringByGuid[$guid] = true;
            $subAuditKey = $guid . '|' . $jr['schedule_id'];
            if (!isset($seenSubDayAudit[$subAuditKey])) {
                $seenSubDayAudit[$subAuditKey] = true;
                $healthAudit['subDayRecurring'][] = [
                    'jobName' => $jr['job_name'],
                    'detail' => "Recurring schedule ({$jr['schedule_name']}) runs multiple times per day.",
                ];
            }
        }

        if ($jobEnabled && !isset($seenJobAudit[$guid])) {
            $seenJobAudit[$guid] = true;
            if (!isServiceOrSystemOwner((string)$jr['owner_name'])) {
                $healthAudit['riskyOwners'][] = [
                    'jobName' => $jr['job_name'],
                    'detail' => "Owned by personal/domain account ({$jr['owner_name']}). Prefer a dedicated service account or 'sa'.",
                ];
            }
            if ((int)$jr['notify_level_email'] === 0) {
                $healthAudit['noEmailAlert'][] = [
                    'jobName' => $jr['job_name'],
                    'detail' => 'No failure email operator notification configured.',
                ];
            }
            if ((int)$jr['max_retries'] === 0) {
                $healthAudit['zeroRetries'][] = [
                    'jobName' => $jr['job_name'],
                    'detail' => 'All job steps have 0 retry attempts.',
                ];
            }
        }
    }

    // 2. Fetch job steps list for quick overview
    $stepsByGuid = [];
    $stepRows = $pdo->query("SELECT CAST(job_id AS VARCHAR(36)) AS job_guid, step_id, step_name FROM msdb.dbo.sysjobsteps ORDER BY job_id, step_id")->fetchAll();
    foreach ($stepRows as $sr) {
        $stepsByGuid[$sr['job_guid']][] = "Step {$sr['step_id']}: {$sr['step_name']}";
    }

    // 3. Fetch execution history with failing step SQL error text attached
    $histStmt = $pdo->prepare("
        SELECT
            h.instance_id,
            CAST(h.job_id AS VARCHAR(36)) AS job_guid,
            h.run_status,
            h.run_date,
            h.run_time,
            h.run_duration,
            h.message,
            fs.step_id AS failed_step_id,
            fs.step_name AS failed_step_name,
            fs.message AS failed_step_message
        FROM msdb.dbo.sysjobhistory h
        OUTER APPLY (
            SELECT TOP 1 s.step_id, s.step_name, s.message
            FROM msdb.dbo.sysjobhistory s
            WHERE h.run_status = 0
              AND s.job_id = h.job_id
              AND s.step_id > 0
              AND s.run_status = 0
              AND s.instance_id < h.instance_id
              AND s.instance_id > COALESCE((
                  SELECT MAX(p.instance_id)
                  FROM msdb.dbo.sysjobhistory p
                  WHERE p.job_id = h.job_id
                    AND p.step_id = 0
                    AND p.instance_id < h.instance_id
              ), 0)
            ORDER BY s.instance_id DESC
        ) fs
        WHERE h.step_id = 0
          AND h.run_date BETWEEN :startInt AND :endInt
        ORDER BY h.run_date ASC, h.run_time ASC
    ");
    $histStmt->execute([':startInt' => $queryStartInt, ':endInt' => $queryEndInt]);
    $historyRows = $histStmt->fetchAll();

    $tasks = [];
    $executedTsByGuid = [];

    foreach ($historyRows as $hr) {
        $guid = $hr['job_guid'];
        if (!isset($jobsByGuid[$guid])) {
            continue;
        }
        $meta = $jobsByGuid[$guid];
        $dtParts = agentDateTimeToParts($hr['run_date'], $hr['run_time']);
        $startDisplay = convertServerLocalToDisplay("{$dtParts['date']} {$dtParts['fullTime']}", $serverOffsetMin, $displayTz);
        $startEpoch = $startDisplay->getTimestamp();
        $durSec = agentDurationToSec($hr['run_duration']);
        $endEpoch = $startEpoch + max(1, $durSec);

        // Track every execution timestamp for schedule/missed reconciliation
        $executedTsByGuid[$guid][] = $startEpoch;

        $displayDate = $startDisplay->format('Y-m-d');
        $displayTime = $startDisplay->format('H:i');
        $effectiveDurSec = $durSec;
        $startedBeforeRange = false;

        if (!isset($dateIndexMap[$displayDate])) {
            // Check if this run started before the first visible day and crossed midnight into the range
            if ($startEpoch < $rangeStartDt->getTimestamp() && $endEpoch > $rangeStartDt->getTimestamp()) {
                $displayDate = $datesInRange[0];
                $displayTime = '00:00';
                $effectiveDurSec = max(1, $endEpoch - $rangeStartDt->getTimestamp());
                $startedBeforeRange = true;
            } else {
                continue;
            }
        }

        $instId = (int)$hr['instance_id'];
        $avgSec = $computeBaselineSec($guid, $instId);
        $anom = evaluateDurationAnomaly($durSec, $avgSec);

        $outcomeMsg = trim((string)($hr['message'] ?? ''));
        $stepErrText = trim((string)($hr['failed_step_message'] ?? ''));
        $fullMessage = $outcomeMsg;
        if ($stepErrText !== '') {
            $stepHeader = "Step {$hr['failed_step_id']} ({$hr['failed_step_name']}) Error:";
            $fullMessage = $outcomeMsg !== '' ? "{$outcomeMsg}\n\n{$stepHeader}\n{$stepErrText}" : "{$stepHeader}\n{$stepErrText}";
        }

        $tasks[] = [
            'id' => "{$serverKey}-hist-{$instId}",
            'instanceId' => $instId,
            'jobGuid' => $guid,
            'serverKey' => $serverKey,
            'jobName' => $meta['job_name'],
            'date' => $displayDate,
            'dayIndex' => $dateIndexMap[$displayDate],
            'time' => $displayTime,
            'duration' => formatDurationSec($durSec),
            'durationSec' => $effectiveDurSec,
            'actualDurationSec' => $durSec,
            'startedBeforeRange' => $startedBeforeRange,
            'avgDuration' => $avgSec > 0 ? formatDurationSec($avgSec) : '-',
            'avgDurationSec' => $avgSec,
            'isRecurring' => !empty($isRecurringByGuid[$guid]),
            'isAnomaly' => $anom['isAnomaly'],
            'driftPercent' => $anom['driftPercent'],
            'driftRatio' => $anom['driftRatio'],
            'status' => mapAgentRunStatus($hr['run_status']),
            'schedule' => $meta['schedule_name'],
            'category' => $meta['category_name'],
            'owner' => $meta['owner_name'],
            'message' => $fullMessage,
            'stepErrorText' => $stepErrText,
            'failedStepId' => $stepErrText !== '' ? (int)$hr['failed_step_id'] : null,
            'failedStepName' => $stepErrText !== '' ? (string)$hr['failed_step_name'] : '',
            'platform' => 'SQL Server Agent',
            'steps' => $stepsByGuid[$guid] ?? [],
            'liveInfo' => null,
            'isExternal' => false,
            'sourceSystem' => '',
            'externalRunUrl' => '',
        ];
    }

    // 4. Fetch currently running jobs with live DMV blocking details (TSQL + SSIS/CmdExec/PowerShell)
    $seenRunningGuids = [];
    try {
        $runningSql = "
            SELECT
                CAST(ja.job_id AS VARCHAR(36)) AS job_guid,
                CONVERT(VARCHAR(19), ja.start_execution_date, 120) AS start_dt_str,
                DATEDIFF(SECOND, ja.start_execution_date, GETDATE()) AS elapsed_sec,
                COALESCE(r.session_id, s.session_id, 0) AS spid,
                COALESCE(r.blocking_session_id, 0) AS blocking_spid,
                COALESCE(r.wait_type, 'RUNNING') AS wait_type,
                COALESCE(r.wait_time, 0) AS wait_time_ms,
                COALESCE(bs.login_name, '') AS blocker_login,
                COALESCE(bs.program_name, '') AS blocker_program,
                COALESCE(br.wait_type, '') AS blocker_wait_type,
                COALESCE(bs.open_transaction_count, 0) AS blocker_open_tran
            FROM msdb.dbo.sysjobactivity ja
            JOIN msdb.dbo.syssessions sess ON ja.session_id = sess.session_id
            LEFT JOIN sys.dm_exec_sessions s
                ON s.program_name LIKE 'SQLAgent - %JobStep (Job ' + CONVERT(VARCHAR(34), CONVERT(VARBINARY(16), ja.job_id), 1) + '%'
            LEFT JOIN sys.dm_exec_requests r ON s.session_id = r.session_id
            LEFT JOIN sys.dm_exec_sessions bs ON r.blocking_session_id > 0 AND bs.session_id = r.blocking_session_id
            LEFT JOIN sys.dm_exec_requests br ON r.blocking_session_id > 0 AND br.session_id = r.blocking_session_id
            WHERE ja.session_id = (SELECT MAX(session_id) FROM msdb.dbo.syssessions)
              AND ja.start_execution_date IS NOT NULL
              AND ja.stop_execution_date IS NULL
        ";
        foreach ($pdo->query($runningSql)->fetchAll() as $run) {
            $guid = $run['job_guid'];
            if (isset($seenRunningGuids[$guid]) || !isset($jobsByGuid[$guid])) {
                continue;
            }
            $seenRunningGuids[$guid] = true;

            $meta = $jobsByGuid[$guid];
            $startDisplay = convertServerLocalToDisplay((string)$run['start_dt_str'], $serverOffsetMin, $displayTz);
            $startEpoch = $startDisplay->getTimestamp();
            $executedTsByGuid[$guid][] = $startEpoch;

            $elapsed = max(1, (int)$run['elapsed_sec']);
            $displayDate = $startDisplay->format('Y-m-d');
            $displayTime = $startDisplay->format('H:i');
            $effectiveDurSec = $elapsed;
            $startedBeforeRange = false;

            if (!isset($dateIndexMap[$displayDate])) {
                if ($startEpoch < $rangeStartDt->getTimestamp() && $nowDisplay->getTimestamp() >= $rangeStartDt->getTimestamp()) {
                    $displayDate = $datesInRange[0];
                    $displayTime = '00:00';
                    $effectiveDurSec = max(1, $nowDisplay->getTimestamp() - $rangeStartDt->getTimestamp());
                    $startedBeforeRange = true;
                } else {
                    continue;
                }
            }

            $avgSec = $computeBaselineSec($guid, 0);
            $anom = evaluateDurationAnomaly($elapsed, $avgSec);

            $spid = (int)$run['spid'];
            $blockingSpid = (int)$run['blocking_spid'];
            $waitType = (string)$run['wait_type'];
            $waitSec = (int)round(((int)$run['wait_time_ms']) / 1000);
            $blockingSummary = '';
            if ($blockingSpid > 0) {
                $blockerProg = trim((string)$run['blocker_program']);
                $blockerLogin = trim((string)$run['blocker_login']);
                $blockerWait = trim((string)$run['blocker_wait_type']);
                $blockerTran = (int)$run['blocker_open_tran'];
                $blockerParts = [];
                if ($blockerLogin !== '') {
                    $blockerParts[] = "login {$blockerLogin}";
                }
                if ($blockerProg !== '') {
                    $blockerParts[] = "program {$blockerProg}";
                }
                if ($blockerWait !== '') {
                    $blockerParts[] = "waiting {$blockerWait}";
                }
                if ($blockerTran > 0) {
                    $blockerParts[] = "{$blockerTran} open transaction(s)";
                }
                $blockerDesc = !empty($blockerParts) ? ' (' . implode(', ', $blockerParts) . ')' : '';
                $blockingSummary = "Session {$blockingSpid}{$blockerDesc} blocks session {$spid} (job {$meta['job_name']}, waiting {$waitType} for {$waitSec}s).";
            }

            $tasks[] = [
                'id' => "{$serverKey}-live-{$guid}",
                'jobGuid' => $guid,
                'serverKey' => $serverKey,
                'jobName' => $meta['job_name'],
                'date' => $displayDate,
                'dayIndex' => $dateIndexMap[$displayDate],
                'time' => $displayTime,
                'duration' => formatDurationSec($elapsed),
                'durationSec' => $effectiveDurSec,
                'actualDurationSec' => $elapsed,
                'startedBeforeRange' => $startedBeforeRange,
                'avgDuration' => $avgSec > 0 ? formatDurationSec($avgSec) : '-',
                'avgDurationSec' => $avgSec,
                'isRecurring' => !empty($isRecurringByGuid[$guid]),
                'isAnomaly' => $anom['isAnomaly'],
                'driftPercent' => $anom['driftPercent'],
                'driftRatio' => $anom['driftRatio'],
                'status' => 'running',
                'schedule' => $meta['schedule_name'],
                'category' => $meta['category_name'],
                'owner' => $meta['owner_name'],
                'message' => $blockingSummary !== '' ? $blockingSummary : 'Job is currently executing on SQL Server Agent.',
                'stepErrorText' => '',
                'platform' => 'SQL Server Agent',
                'steps' => $stepsByGuid[$guid] ?? [],
                'liveInfo' => [
                    'spid' => $spid,
                    'blockingSpid' => $blockingSpid,
                    'waitType' => $waitType,
                    'waitSec' => $waitSec,
                    'elapsedSec' => $elapsed,
                    'blockingSummary' => $blockingSummary,
                ],
                'isExternal' => false,
                'sourceSystem' => '',
                'externalRunUrl' => '',
            ];
        }
    } catch (Throwable $e) {
        // Non-fatal if user lacks VIEW SERVER STATE permission for live DMV join
    }

    // 5. Project scheduled future runs AND detect missed past runs across all schedule types
    $serverLocalDatesToScan = [];
    $scanCursor = $rangeStartDt->modify('-1 day');
    $scanEnd = $rangeEndDt->modify('+1 day');
    while ($scanCursor <= $scanEnd) {
        $serverLocalDatesToScan[] = $scanCursor->format('Y-m-d');
        $scanCursor = $scanCursor->modify('+1 day');
    }

    $nowEpoch = $nowDisplay->getTimestamp();
    $earliestHistEpoch = $earliestHistoryIso ? strtotime($earliestHistoryIso . ' 00:00:00') : 0;
    $projectedKeySet = [];

    foreach ($jobsByGuid as $guid => $meta) {
        if ((int)$meta['job_enabled'] !== 1 || empty($meta['schedules'])) {
            continue;
        }
        $avgSec = max(1, $computeBaselineSec($guid, 0));
        $jobEarliestEpoch = $earliestEpochByGuid[$guid] ?? $earliestHistEpoch;
        $jobExecTimestamps = $executedTsByGuid[$guid] ?? [];

        foreach ($meta['schedules'] as $sc) {
            if ((int)$sc['schedule_enabled'] !== 1) {
                continue;
            }

            // Collect candidate server-local slots across the padded date window
            $candidateSlots = [];
            foreach ($serverLocalDatesToScan as $srvIsoDate) {
                if (!scheduleMatchesDate($sc, $srvIsoDate)) {
                    continue;
                }
                foreach (expandScheduleSlotsForDay($sc) as $slot) {
                    $candidateSlots[$srvIsoDate . ' ' . $slot['time']] = $slot['stepMin'];
                }
            }

            // Cross-check with SQL Agent's own next_run_date / next_run_time
            $nextRunDate = (int)($sc['next_run_date'] ?? 0);
            if ($nextRunDate >= 19000101) {
                $np = agentDateTimeToParts($nextRunDate, (int)($sc['next_run_time'] ?? 0));
                $nextKey = $np['date'] . ' ' . $np['fullTime'];
                if (!isset($candidateSlots[$nextKey])) {
                    $candidateSlots[$nextKey] = 1440;
                }
            }

            foreach ($candidateSlots as $srvDateTimeStr => $stepMin) {
                $slotDisplay = convertServerLocalToDisplay($srvDateTimeStr, $serverOffsetMin, $displayTz);
                $dIso = $slotDisplay->format('Y-m-d');
                if (!isset($dateIndexMap[$dIso])) {
                    continue;
                }
                $hhmm = $slotDisplay->format('H:i');
                $slotKey = "{$guid}|{$dIso}|{$hhmm}";
                if (isset($projectedKeySet[$slotKey])) {
                    continue;
                }

                $slotEpoch = $slotDisplay->getTimestamp();
                // Match tolerance scales down for high-frequency sub-day schedules
                $toleranceSec = min(600, max(120, intdiv($stepMin * 60, 2)));
                $alreadyExecuted = false;
                foreach ($jobExecTimestamps as $execTs) {
                    if (abs($execTs - $slotEpoch) <= $toleranceSec) {
                        $alreadyExecuted = true;
                        break;
                    }
                }
                if ($alreadyExecuted) {
                    continue;
                }

                $projectedKeySet[$slotKey] = true;
                $isPastSlot = ($slotEpoch < ($nowEpoch - 120));

                // Avoid false missed alerts for slots older than this job's own retained Agent history
                if ($isPastSlot && $jobEarliestEpoch > 0 && $slotEpoch < $jobEarliestEpoch) {
                    continue;
                }

                $status = $isPastSlot ? 'missed' : 'scheduled';
                $msg = $isPastSlot
                    ? "Scheduled run at {$dIso} {$hhmm} did not execute (no matching Agent history row)."
                    : 'Scheduled future execution (pending).';

                $tasks[] = [
                    'id' => "{$serverKey}-{$status}-{$guid}-{$dIso}-{$hhmm}",
                    'jobGuid' => $guid,
                    'serverKey' => $serverKey,
                    'jobName' => $meta['job_name'],
                    'date' => $dIso,
                    'dayIndex' => $dateIndexMap[$dIso],
                    'time' => $hhmm,
                    'duration' => '~' . formatDurationSec($avgSec),
                    'durationSec' => $avgSec,
                    'avgDuration' => formatDurationSec($avgSec),
                    'avgDurationSec' => $avgSec,
                    'isRecurring' => !empty($isRecurringByGuid[$guid]),
                    'isAnomaly' => false,
                    'driftPercent' => 0,
                    'driftRatio' => 1.0,
                    'status' => $status,
                    'schedule' => $sc['schedule_name'],
                    'category' => $meta['category_name'],
                    'owner' => $meta['owner_name'],
                    'message' => $msg,
                    'stepErrorText' => '',
                    'platform' => 'SQL Server Agent',
                    'steps' => $stepsByGuid[$guid] ?? [],
                    'liveInfo' => null,
                    'isExternal' => false,
                    'sourceSystem' => '',
                    'externalRunUrl' => '',
                ];
            }
        }
    }

    // 6. Optional co-located external scheduler table on the same SQL Server instance
    $coLocatedTable = trim((string)($srv['externalJobsTable'] ?? ''));
    if ($coLocatedTable !== '') {
        try {
            $extTasks = readGenericExternalTable($pdo, 'mssql', $coLocatedTable, $serverKey, 'External', $datesInRange);
            $tasks = array_merge($tasks, $extTasks);
        } catch (Throwable $e) {
            // Non-fatal if optional co-located external table is unavailable
        }
    }

    // 7. Fetch SQL Agent alerts fired within the date range
    $alerts = [];
    try {
        $alertStmt = $pdo->prepare("
            SELECT
                id,
                name,
                severity,
                message_id,
                occurrence_count,
                last_occurrence_date,
                last_occurrence_time
            FROM msdb.dbo.sysalerts
            WHERE enabled = 1
              AND last_occurrence_date BETWEEN :startInt AND :endInt
        ");
        $alertStmt->execute([':startInt' => $queryStartInt, ':endInt' => $queryEndInt]);
        foreach ($alertStmt->fetchAll() as $al) {
            $dtParts = agentDateTimeToParts($al['last_occurrence_date'], $al['last_occurrence_time']);
            $alDisplay = convertServerLocalToDisplay("{$dtParts['date']} {$dtParts['fullTime']}", $serverOffsetMin, $displayTz);
            $alDate = $alDisplay->format('Y-m-d');
            if (!isset($dateIndexMap[$alDate])) {
                continue;
            }
            $msgId = (int)$al['message_id'];
            $alerts[] = [
                'id' => "{$serverKey}-al-{$al['id']}",
                'name' => $al['name'],
                'severity' => (int)$al['severity'],
                'messageId' => $msgId,
                'date' => $alDate,
                'dayIndex' => $dateIndexMap[$alDate],
                'time' => $alDisplay->format('H:i'),
                'occurrenceCount' => (int)$al['occurrence_count'],
                'isDeadlock' => ($msgId === 1205 || stripos((string)$al['name'], 'deadlock') !== false),
            ];
        }
    } catch (Throwable $e) {
        // Ignore if alerts query is restricted
    }

    $historyTruncated = ($earliestHistoryIso !== null && $earliestHistoryIso > $datesInRange[0]);

    return [
        'key' => $serverKey,
        'label' => (string)($srv['label'] ?? $serverKey),
        'description' => (string)($srv['description'] ?? ''),
        'color' => resolveBadgeColor($srv, '#059669'),
        'isExternalSource' => false,
        'dbDriver' => 'mssql',
        'serverTzOffsetMin' => $serverOffsetMin,
        'earliestHistoryDate' => $earliestHistoryIso,
        'historyTruncated' => $historyTruncated,
        'tasks' => $tasks,
        'disabledJobs' => $disabledJobs,
        'healthAudit' => $healthAudit,
        'alerts' => $alerts,
    ];
}

// ============================================================================
// MODULE 05B: SAP HANA NATIVE COLLECTOR (LAYER 1: BACKUP CATALOG & BLOCKS)
// ============================================================================

/**
 * Collect Layer 1 Native SAP HANA database monitoring data:
 * - SYS.M_BACKUP_CATALOG (Data/Log backups, durations, anomalies, error messages)
 * - SYS.M_BLOCKED_TRANSACTIONS (Live blocking session count surfaced as alert)
 */
function collectHanaServerData(array $srv, array $datesInRange): array
{
    $pdo = createDbConnection($srv);
    $serverKey = (string)$srv['key'];
    $dateIndexMap = array_flip($datesInRange);
    $displayTz = new DateTimeZone(date_default_timezone_get());
    $nowDisplay = new DateTimeImmutable('now', $displayTz);
    $rangeStartDt = new DateTimeImmutable($datesInRange[0] . ' 00:00:00', $displayTz);
    $rangeEndDt = new DateTimeImmutable($datesInRange[count($datesInRange) - 1] . ' 23:59:59', $displayTz);

    $enableBackupJobs = !isset($srv['enableBackupJobs']) || (bool)$srv['enableBackupJobs'];
    $tasks = [];
    $alerts = [];

    // 1. Layer 1: Native HANA Backup Catalog (SYS.M_BACKUP_CATALOG)
    if ($enableBackupJobs) {
        $startStr = $rangeStartDt->modify('-1 day')->format('Y-m-d H:i:s');
        $endStr = $rangeEndDt->modify('+1 day')->format('Y-m-d H:i:s');

        // Build per-backup-type baseline from last 11 successful runs
        $recentSuccessByType = [];
        try {
            $baseSql = "
                SELECT ENTRY_TYPE_NAME, ENTRY_ID, SECONDS_BETWEEN(SYS_START_TIME, SYS_END_TIME) AS DUR_SEC
                FROM (
                    SELECT
                        ENTRY_TYPE_NAME,
                        ENTRY_ID,
                        SYS_START_TIME,
                        SYS_END_TIME,
                        ROW_NUMBER() OVER (PARTITION BY ENTRY_TYPE_NAME ORDER BY SYS_START_TIME DESC) AS RN
                    FROM \"SYS\".\"M_BACKUP_CATALOG\"
                    WHERE LOWER(STATE_NAME) = 'successful'
                      AND SYS_END_TIME IS NOT NULL
                )
                WHERE RN <= 11
            ";
            foreach ($pdo->query($baseSql)->fetchAll() as $br) {
                $typeKey = strtolower(trim((string)($br['ENTRY_TYPE_NAME'] ?? 'backup')));
                $recentSuccessByType[$typeKey][] = [
                    'entryId' => (string)($br['ENTRY_ID'] ?? ''),
                    'durSec' => max(1, (int)($br['DUR_SEC'] ?? 1)),
                ];
            }
        } catch (Throwable $e) {
            // Non-fatal
        }

        $computeHanaBaselineSec = static function (string $typeKey, string $excludeEntryId = '') use ($recentSuccessByType): int {
            $samples = $recentSuccessByType[$typeKey] ?? [];
            $sum = 0;
            $cnt = 0;
            foreach ($samples as $smp) {
                if ($excludeEntryId !== '' && $smp['entryId'] === $excludeEntryId) {
                    continue;
                }
                $sum += $smp['durSec'];
                $cnt++;
                if ($cnt >= 10) {
                    break;
                }
            }
            return $cnt > 0 ? (int)round($sum / $cnt) : 0;
        };

		$bkpStmt = $pdo->prepare("
            SELECT
                CAST(TO_VARCHAR(ENTRY_ID) AS VARCHAR(32)) AS ENTRY_ID,
                CAST(LEFT(COALESCE(ENTRY_TYPE_NAME, ''), 100) AS VARCHAR(100)) AS ENTRY_TYPE_NAME,
                CAST(TO_VARCHAR(SYS_START_TIME, 'YYYY-MM-DD HH24:MI:SS') AS VARCHAR(19)) AS SYS_START_TIME,
                CAST(TO_VARCHAR(SYS_END_TIME, 'YYYY-MM-DD HH24:MI:SS') AS VARCHAR(19)) AS SYS_END_TIME,
                CAST(LEFT(COALESCE(STATE_NAME, ''), 50) AS VARCHAR(50)) AS STATE_NAME,
                CAST(LEFT(COALESCE(MESSAGE, ''), 240) AS VARCHAR(240)) AS MESSAGE
            FROM \"SYS\".\"M_BACKUP_CATALOG\"
            WHERE SYS_START_TIME >= TO_TIMESTAMP(?, 'YYYY-MM-DD HH24:MI:SS')
              AND SYS_START_TIME <= TO_TIMESTAMP(?, 'YYYY-MM-DD HH24:MI:SS')
            ORDER BY SYS_START_TIME ASC
        ");
        $bkpStmt->execute([$startStr, $endStr]);

        foreach ($bkpStmt->fetchAll() as $idx => $r) {
            $rawStart = trim((string)($r['SYS_START_TIME'] ?? ''));
            if ($rawStart === '') {
                continue;
            }
            // Strip fractional seconds for reliable strtotime/DateTime parsing
            $cleanStart = (string)preg_replace('/\.\d+$/', '', $rawStart);
            $startTs = strtotime($cleanStart);
            if (!$startTs) {
                continue;
            }

            $entryId = (string)($r['ENTRY_ID'] ?? $idx);
            $entryType = trim((string)($r['ENTRY_TYPE_NAME'] ?? 'HANA Backup'));
            $typeKey = strtolower($entryType);
            $status = normalizeExternalStatus((string)($r['STATE_NAME'] ?? ''));

            $rawEnd = trim((string)($r['SYS_END_TIME'] ?? ''));
            $durSec = 1;
            if ($rawEnd !== '') {
                $cleanEnd = (string)preg_replace('/\.\d+$/', '', $rawEnd);
                $endTs = strtotime($cleanEnd);
                if ($endTs && $endTs >= $startTs) {
                    $durSec = max(1, $endTs - $startTs);
                }
            } elseif ($status === 'running') {
                $durSec = max(1, $nowDisplay->getTimestamp() - $startTs);
            }

            $endEpoch = $startTs + $durSec;
            $displayDate = date('Y-m-d', $startTs);
            $displayTime = date('H:i', $startTs);
            $effectiveDurSec = $durSec;
            $startedBeforeRange = false;

            if (!isset($dateIndexMap[$displayDate])) {
                if ($startTs < $rangeStartDt->getTimestamp() && $endEpoch > $rangeStartDt->getTimestamp()) {
                    $displayDate = $datesInRange[0];
                    $displayTime = '00:00';
                    $effectiveDurSec = max(1, $endEpoch - $rangeStartDt->getTimestamp());
                    $startedBeforeRange = true;
                } else {
                    continue;
                }
            }

            $avgSec = $computeHanaBaselineSec($typeKey, $entryId);
            $anom = evaluateDurationAnomaly($durSec, $avgSec);

            $msg = trim((string)($r['MESSAGE'] ?? ''));
            if ($msg === '<ok>') {
                $msg = "HANA {$entryType} completed successfully (Entry ID: {$entryId}).";
            } elseif ($msg === '') {
                $msg = "HANA {$entryType} — State: " . (string)($r['STATE_NAME'] ?? 'unknown') . " (Entry ID: {$entryId}).";
            }

            // Mark high-frequency log backups as recurring so the timeline remains clean
            $isLogBackup = (strpos($typeKey, 'log') !== false);
            $jobDisplayName = 'HANA: ' . ucwords($entryType);

            $tasks[] = [
                'id' => "{$serverKey}-hana-bkp-{$entryId}",
                'jobGuid' => $jobDisplayName,
                'serverKey' => $serverKey,
                'jobName' => $jobDisplayName,
                'date' => $displayDate,
                'dayIndex' => $dateIndexMap[$displayDate],
                'time' => $displayTime,
                'duration' => formatDurationSec($durSec),
                'durationSec' => $effectiveDurSec,
                'actualDurationSec' => $durSec,
                'startedBeforeRange' => $startedBeforeRange,
                'avgDuration' => $avgSec > 0 ? formatDurationSec($avgSec) : '-',
                'avgDurationSec' => $avgSec,
                'isRecurring' => $isLogBackup,
                'isAnomaly' => $anom['isAnomaly'],
                'driftPercent' => $anom['driftPercent'],
                'driftRatio' => $anom['driftRatio'],
                'status' => $status,
                'schedule' => $isLogBackup ? 'HANA Log Backup' : 'HANA Backup',
                'category' => 'SAP HANA Backup',
                'owner' => 'SYSTEM',
                'message' => $msg,
                'stepErrorText' => ($status === 'failed') ? $msg : '',
                'platform' => 'SAP HANA Native',
                'steps' => [],
                'liveInfo' => null,
                'isExternal' => false,
                'sourceSystem' => 'SAP HANA',
                'externalRunUrl' => '',
            ];
        }
    }

	// 1b. Layer 2: SAP ABAP Background Jobs (SM37 via TBTCO)
    if (!empty($srv['enableAbapJobs'])) {
        $abapSchema = trim((string)($srv['abapSchema'] ?? 'SAPHANADB'));
        $abapTable  = trim((string)($srv['abapTable'] ?? 'TBTCO'));
        $safeSchema = validateSqlTableIdentifier($abapSchema);
        $safeTable  = validateSqlTableIdentifier($abapTable);

        $startYmd = str_replace('-', '', $datesInRange[0]);
        $endYmd   = str_replace('-', '', $datesInRange[count($datesInRange) - 1]);

        try {
            $abapStmt = $pdo->prepare("
                SELECT
                    CAST(LEFT(COALESCE(JOBNAME, ''), 64) AS VARCHAR(64)) AS JOBNAME,
                    CAST(LEFT(COALESCE(JOBCOUNT, ''), 16) AS VARCHAR(16)) AS JOBCOUNT,
                    CAST(LEFT(COALESCE(STATUS, ''), 4) AS VARCHAR(4)) AS STATUS,
                    CAST(LEFT(COALESCE(STRTDATE, ''), 8) AS VARCHAR(8)) AS STRTDATE,
                    CAST(LEFT(COALESCE(STRTTIME, ''), 6) AS VARCHAR(6)) AS STRTTIME,
                    CAST(LEFT(COALESCE(SDLSTRTDT, ''), 8) AS VARCHAR(8)) AS SDLSTRTDT,
                    CAST(LEFT(COALESCE(SDLSTRTTM, ''), 6) AS VARCHAR(6)) AS SDLSTRTTM,
                    CAST(LEFT(COALESCE(ENDDATE, ''), 8) AS VARCHAR(8)) AS ENDDATE,
                    CAST(LEFT(COALESCE(ENDTIME, ''), 6) AS VARCHAR(6)) AS ENDTIME,
                    CAST(LEFT(COALESCE(SDLUNAME, ''), 32) AS VARCHAR(32)) AS SDLUNAME
                FROM \"{$safeSchema}\".\"{$safeTable}\"
                WHERE (STRTDATE >= ? AND STRTDATE <= ?)
                   OR (STATUS IN ('S', 'Y') AND SDLSTRTDT >= ? AND SDLSTRTDT <= ?)
                ORDER BY COALESCE(NULLIF(STRTDATE, ''), SDLSTRTDT) ASC,
                         COALESCE(NULLIF(STRTTIME, ''), SDLSTRTTM) ASC
            ");
            $abapStmt->execute([$startYmd, $endYmd, $startYmd, $endYmd]);

            foreach ($abapStmt->fetchAll() as $idx => $r) {
                $statusCode = strtoupper(trim((string)($r['STATUS'] ?? '')));
                $status = normalizeExternalStatus($statusCode);

                // Use actual start time for executed/running jobs; fall back to scheduled time for released jobs
                $dRaw = trim((string)($r['STRTDATE'] ?? ''));
                $tRaw = trim((string)($r['STRTTIME'] ?? ''));
                if (strlen($dRaw) !== 8 || $dRaw === '00000000') {
                    $dRaw = trim((string)($r['SDLSTRTDT'] ?? ''));
                    $tRaw = trim((string)($r['SDLSTRTTM'] ?? '000000'));
                }
                if (strlen($dRaw) !== 8 || $dRaw === '00000000') {
                    continue;
                }

                $tRaw = str_pad($tRaw, 6, '0', STR_PAD_LEFT);
                $isoDate = substr($dRaw, 0, 4) . '-' . substr($dRaw, 4, 2) . '-' . substr($dRaw, 6, 2);
                if (!isset($dateIndexMap[$isoDate])) {
                    continue;
                }

                $hhmm = substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2);
                $startTs = strtotime("{$isoDate} " . substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2) . ':' . substr($tRaw, 4, 2));

                $endDRaw = trim((string)($r['ENDDATE'] ?? ''));
                $endTRaw = str_pad(trim((string)($r['ENDTIME'] ?? '000000')), 6, '0', STR_PAD_LEFT);
                $durSec = 1;
                if (strlen($endDRaw) === 8 && $endDRaw !== '00000000') {
                    $endIso = substr($endDRaw, 0, 4) . '-' . substr($endDRaw, 4, 2) . '-' . substr($endDRaw, 6, 2);
                    $endTs = strtotime("{$endIso} " . substr($endTRaw, 0, 2) . ':' . substr($endTRaw, 2, 2) . ':' . substr($endTRaw, 4, 2));
                    if ($endTs && $startTs && $endTs >= $startTs) {
                        $durSec = max(1, $endTs - $startTs);
                    }
                } elseif ($status === 'running' && $startTs && $nowDisplay->getTimestamp() >= $startTs) {
                    $durSec = max(1, $nowDisplay->getTimestamp() - $startTs);
                }

                $jobName  = trim((string)($r['JOBNAME'] ?? 'SAP Job'));
                $jobCount = trim((string)($r['JOBCOUNT'] ?? (string)$idx));
                $owner    = trim((string)($r['SDLUNAME'] ?? 'SAP'));

                $tasks[] = [
                    'id' => "{$serverKey}-abap-{$jobCount}-{$idx}",
                    'jobGuid' => 'ABAP:' . $jobName,
                    'serverKey' => $serverKey,
                    'jobName' => $jobName,
                    'date' => $isoDate,
                    'dayIndex' => $dateIndexMap[$isoDate],
                    'time' => $hhmm,
                    'duration' => formatDurationSec($durSec),
                    'durationSec' => $durSec,
                    'actualDurationSec' => $durSec,
                    'startedBeforeRange' => false,
                    'avgDuration' => '-',
                    'avgDurationSec' => 0,
                    'isRecurring' => false,
                    'isAnomaly' => false,
                    'driftPercent' => 0,
                    'driftRatio' => 1.0,
                    'status' => $status,
                    'schedule' => 'SAP SM37',
                    'category' => 'SAP ABAP Job',
                    'owner' => $owner,
                    'message' => "SAP JobCount: {$jobCount} | Status: {$statusCode} | User: {$owner}",
                    'stepErrorText' => ($status === 'failed') ? "SAP ABAP job aborted (JobCount: {$jobCount}). Check SM37 job log." : '',
                    'platform' => 'SAP HANA (SM37)',
                    'steps' => [],
                    'liveInfo' => null,
                    'isExternal' => false,
                    'sourceSystem' => 'SAP ABAP',
                    'externalRunUrl' => '',
                ];
            }
        } catch (Throwable $e) {
            // Non-fatal if HANA user lacks SELECT privilege on TBTCO; Layer 1 backups remain visible
        }
    }



    // 2. Layer 1: Live Blocked Transactions Check (SYS.M_BLOCKED_TRANSACTIONS)
    $blockedCount = 0;
    try {
        $blockedCount = (int)($pdo->query('SELECT COUNT(*) AS BLOCKED_COUNT FROM "SYS"."M_BLOCKED_TRANSACTIONS"')->fetchColumn() ?: 0);
        if ($blockedCount > 0) {
            $todayIso = $nowDisplay->format('Y-m-d');
            if (isset($dateIndexMap[$todayIso])) {
                $alerts[] = [
                    'id' => "{$serverKey}-hana-blocked-live",
                    'name' => "SAP HANA Blocked Transactions ({$blockedCount} active)",
                    'severity' => 17,
                    'messageId' => 0,
                    'date' => $todayIso,
                    'dayIndex' => $dateIndexMap[$todayIso],
                    'time' => $nowDisplay->format('H:i'),
                    'occurrenceCount' => $blockedCount,
                    'isDeadlock' => true,
                ];
            }
        }
    } catch (Throwable $e) {
        // Non-fatal if user lacks MONITORING privilege on M_BLOCKED_TRANSACTIONS
    }

    return [
        'key' => $serverKey,
        'label' => (string)($srv['label'] ?? $serverKey),
        'description' => (string)($srv['description'] ?? 'SAP HANA Native Monitor'),
        'color' => resolveBadgeColor($srv, '#0284c7'),
        'isExternalSource' => false,
        'dbDriver' => 'hana',
        'blockedTransactions' => $blockedCount,
        'tasks' => $tasks,
        'disabledJobs' => [],
        'healthAudit' => [
            'riskyOwners' => [],
            'noEmailAlert' => [],
            'zeroRetries' => [],
            'subDayRecurring' => [],
        ],
        'alerts' => $alerts,
    ];
}

/**
 * Collect historical CPU, Memory Utilization, and Network throughput from SAP HANA SYS.M_LOAD_HISTORY_HOST.
 */
function collectHanaServerMetrics(array $srv, array $datesInRange): array
{
    $serverKey = (string)$srv['key'];
    $dateSet = array_flip($datesInRange);
    $startStr = $datesInRange[0] . ' 00:00:00';
    $endStr = $datesInRange[count($datesInRange) - 1] . ' 23:59:59';

    $pdo = createDbConnection($srv);
    $cpuPoints = [];
    $ioPoints = [];
    $netPoints = [];
    $sources = [];

    try {
		$stmt = $pdo->prepare("
            SELECT
                CAST(TO_VARCHAR(TIME, 'YYYY-MM-DD HH24:MI:SS') AS VARCHAR(19)) AS TIME,
                CPU,
                MEMORY_USED,
                MEMORY_ALLOCATION_LIMIT,
                NETWORK_IN,
                NETWORK_OUT
            FROM \"SYS\".\"M_LOAD_HISTORY_HOST\"
            WHERE TIME >= TO_TIMESTAMP(?, 'YYYY-MM-DD HH24:MI:SS')
              AND TIME <= TO_TIMESTAMP(?, 'YYYY-MM-DD HH24:MI:SS')
            ORDER BY TIME ASC
        ");
        $stmt->execute([$startStr, $endStr]);
        $rows = $stmt->fetchAll();

        $hourlyBuckets = [];
        foreach ($rows as $r) {
            $rawTime = trim((string)($r['TIME'] ?? ''));
            if ($rawTime === '') {
                continue;
            }
            $cleanTime = (string)preg_replace('/\.\d+$/', '', $rawTime);
            $ts = strtotime($cleanTime);
            if (!$ts) {
                continue;
            }
            $d = date('Y-m-d', $ts);
            if (!isset($dateSet[$d])) {
                continue;
            }
            $bucketKey = date('Y-m-d H', $ts);
            if (!isset($hourlyBuckets[$bucketKey])) {
                $hourlyBuckets[$bucketKey] = [
                    'date' => $d,
                    'time' => date('H', $ts) . ':00',
                    'cpuSum' => 0,
                    'memPctSum' => 0,
                    'netBytesSum' => 0,
                    'cnt' => 0,
                ];
            }

            $cpuVal = max(0, min(100, (int)($r['CPU'] ?? 0)));
            $memUsed = (float)($r['MEMORY_USED'] ?? 0);
            $memLimit = (float)($r['MEMORY_ALLOCATION_LIMIT'] ?? 0);
            $memPct = ($memLimit > 0) ? (int)min(100, round(($memUsed / $memLimit) * 100)) : 0;
            $netBytes = max(0, (int)($r['NETWORK_IN'] ?? 0) + (int)($r['NETWORK_OUT'] ?? 0));

            $hourlyBuckets[$bucketKey]['cpuSum'] += $cpuVal;
            $hourlyBuckets[$bucketKey]['memPctSum'] += $memPct;
            $hourlyBuckets[$bucketKey]['netBytesSum'] += $netBytes;
            $hourlyBuckets[$bucketKey]['cnt']++;
        }

        if (!empty($hourlyBuckets)) {
            ksort($hourlyBuckets);
			
			$maxNet = max(1, ...array_values(array_map(static fn($x) => (int)round($x['netBytesSum'] / max(1, $x['cnt'])), $hourlyBuckets)));
			
            foreach ($hourlyBuckets as $b) {
                $cnt = max(1, $b['cnt']);
                $avgCpu = (int)round($b['cpuSum'] / $cnt);
                $avgMemPct = (int)round($b['memPctSum'] / $cnt);
                $avgNet = (int)round($b['netBytesSum'] / $cnt);
                $netRatio = $avgNet / $maxNet;
                $netPct = $avgNet > 0 ? max(5, (int)min(100, round(pow($netRatio, 0.45) * 100))) : 0;

                $cpuPoints[] = [
                    'date' => $b['date'],
                    'time' => $b['time'],
                    'sqlCpu' => $avgCpu,
                    'totalCpu' => $avgCpu,
                    'source' => 'hana_load_history',
                ];
                $ioPoints[] = [
                    'date' => $b['date'],
                    'time' => $b['time'],
                    'reads' => $avgMemPct,
                    'pct' => $avgMemPct,
                ];
                $netPoints[] = [
                    'date' => $b['date'],
                    'time' => $b['time'],
                    'waitMs' => $avgNet,
                    'pct' => $netPct,
                ];
            }

            $sources[] = 'hana_m_load_history_host';
        }
    } catch (Throwable $e) {
        // Non-fatal if M_LOAD_HISTORY_HOST is restricted
    }

    return [
        'server' => $serverKey,
        'sources' => $sources,
        'labels' => [
            'cpu' => 'HANA CPU %',
            'io' => 'HANA Memory %',
            'net' => 'HANA Network I/O',
        ],
        'cpuPoints' => $cpuPoints,
        'ioPoints' => $ioPoints,
        'netPoints' => $netPoints,
        'fromCache' => false,
    ];
}

// ============================================================================
// MODULE 06: EXTERNAL DATABASE SCHEDULER COLLECTOR (PGSQL, MYSQL, HANA, MSSQL)
// ============================================================================

/**
 * Schema-adaptive reader for external scheduler tables across MSSQL, PostgreSQL, MySQL, and HANA.
 */
function readGenericExternalTable(
    PDO $pdo,
    string $driver,
    string $table,
    string $serverKey,
    string $defaultSourceSystem,
    array $datesInRange
): array {
    $safeTable = validateSqlTableIdentifier($table);
    $dateIndexMap = array_flip($datesInRange);
    $startDate = $datesInRange[0];
    $endDate = $datesInRange[count($datesInRange) - 1];
    $rangeStartTs = strtotime($startDate . ' 00:00:00');
    $nowTs = time();
    $tasks = [];

    $sampleSql = ($driver === 'mssql')
        ? "SELECT TOP 1 * FROM {$safeTable}"
        : "SELECT * FROM {$safeTable} LIMIT 1";

    $sampleRow = $pdo->query($sampleSql)->fetch(PDO::FETCH_ASSOC);
    if ($sampleRow === false) {
        return [];
    }

    $actualCols = array_keys($sampleRow);
    $lowerToActual = [];
    foreach ($actualCols as $c) {
        $lowerToActual[strtolower((string)$c)] = (string)$c;
    }

    $pickCol = static function (array $candidates) use ($lowerToActual): ?string {
        foreach ($candidates as $cand) {
            if (isset($lowerToActual[$cand])) {
                return $lowerToActual[$cand];
            }
        }
        return null;
    };

    $quoteId = static function (string $col) use ($driver): string {
        if ($driver === 'mssql') {
            return '[' . str_replace(']', ']]', $col) . ']';
        }
        if ($driver === 'mysql') {
            return '`' . str_replace('`', '``', $col) . '`';
        }
        return '"' . str_replace('"', '""', $col) . '"';
    };

    $colStart    = $pickCol(['started_at', 'startedat', 'start_time', 'starttime', 'start_date', 'startdate', 'run_time', 'runtime', 'run_date', 'rundate', 'executed_at', 'executedat', 'created_at', 'createdat']);
    $colEnd      = $pickCol(['ended_at', 'endedat', 'end_time', 'endtime', 'end_date', 'enddate', 'finished_at', 'finishedat']);
    $colDuration = $pickCol(['duration_sec', 'durationsec', 'duration_seconds', 'durationseconds', 'duration']);
    $colJobName  = $pickCol(['job_name', 'jobname', 'task_name', 'taskname', 'workflow_name', 'dag_id', 'name']);
    $colStatus   = $pickCol(['status', 'run_status', 'runstatus', 'state', 'outcome']);
    $colRunId    = $pickCol(['run_id', 'runid', 'instance_id', 'instanceid', 'execution_id', 'id']);
    $colSource   = $pickCol(['source_system', 'sourcesystem', 'source', 'scheduler', 'platform']);
    $colSchedule = $pickCol(['schedule_name', 'schedulename', 'schedule']);
    $colOwner    = $pickCol(['owner_name', 'ownername', 'owner', 'run_by', 'username']);
    $colMessage  = $pickCol(['error_message', 'errormessage', 'log_message', 'logmessage', 'message', 'details', 'output']);
    $colRunUrl   = $pickCol(['external_run_url', 'externalrunurl', 'run_url', 'runurl', 'log_url', 'logurl', 'url']);

    if ($colStart === null) {
        throw new RuntimeException(
            "Could not detect start-time column in {$safeTable}. Available columns: " . implode(', ', $actualCols)
        );
    }

    // Pad start by 1 day to catch runs crossing midnight into the first visible day
    $paddedStartDate = date('Y-m-d', strtotime('-1 day', $rangeStartTs));
    $sep = ($driver === 'mssql') ? 'T' : ' ';
    $startTsStr = "{$paddedStartDate}{$sep}00:00:00";
    $endTsStr = "{$endDate}{$sep}23:59:59";
    $qStart = $quoteId($colStart);

    $sql = "SELECT * FROM {$safeTable} WHERE {$qStart} >= ? AND {$qStart} <= ? ORDER BY {$qStart} ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$startTsStr, $endTsStr]);

    foreach ($stmt->fetchAll() as $idx => $r) {
        $ts = strtotime((string)($r[$colStart] ?? ''));
        if (!$ts) {
            continue;
        }

        $status = normalizeExternalStatus((string)(($colStatus !== null ? ($r[$colStatus] ?? '') : 'scheduled')));

        // Compute duration: explicit column > (end - start) > live elapsed for running jobs
        $durSec = 1;
        if ($colDuration !== null && isset($r[$colDuration]) && is_numeric($r[$colDuration]) && (int)$r[$colDuration] > 0) {
            $durSec = (int)$r[$colDuration];
        } elseif ($colEnd !== null && !empty($r[$colEnd])) {
            $endTs = strtotime((string)$r[$colEnd]);
            if ($endTs && $endTs >= $ts) {
                $durSec = max(1, $endTs - $ts);
            }
        } elseif ($status === 'running' && $nowTs >= $ts) {
            $durSec = max(1, $nowTs - $ts);
        }

        $endEpoch = $ts + $durSec;
        $isoDate = date('Y-m-d', $ts);
        $displayTime = date('H:i', $ts);
        $effectiveDurSec = $durSec;
        $startedBeforeRange = false;

        if (!isset($dateIndexMap[$isoDate])) {
            if ($ts < $rangeStartTs && $endEpoch > $rangeStartTs) {
                $isoDate = $datesInRange[0];
                $displayTime = '00:00';
                $effectiveDurSec = max(1, $endEpoch - $rangeStartTs);
                $startedBeforeRange = true;
            } else {
                continue;
            }
        }

        $runIdVal = ($colRunId !== null && isset($r[$colRunId])) ? (string)$r[$colRunId] : (string)$idx;
        $rowSource = ($colSource !== null && !empty($r[$colSource])) ? (string)$r[$colSource] : $defaultSourceSystem;
        $jobName = ($colJobName !== null && !empty($r[$colJobName])) ? (string)$r[$colJobName] : 'External Job';
        $rawUrl = ($colRunUrl !== null && isset($r[$colRunUrl])) ? (string)$r[$colRunUrl] : '';

        $tasks[] = [
            'id' => "{$serverKey}-ext-{$runIdVal}-{$idx}",
            'jobGuid' => $jobName,
            'externalRunId' => $runIdVal,
            'serverKey' => $serverKey,
            'jobName' => $jobName,
            'date' => $isoDate,
            'dayIndex' => $dateIndexMap[$isoDate],
            'time' => $displayTime,
            'duration' => formatDurationSec($durSec),
            'durationSec' => $effectiveDurSec,
            'actualDurationSec' => $durSec,
            'startedBeforeRange' => $startedBeforeRange,
            'avgDuration' => '-',
            'avgDurationSec' => 0,
            'isAnomaly' => false,
            'driftPercent' => 0,
            'driftRatio' => 1.0,
            'status' => $status,
            'schedule' => ($colSchedule !== null && !empty($r[$colSchedule])) ? (string)$r[$colSchedule] : 'External',
            'category' => 'External Scheduler',
            'owner' => ($colOwner !== null && !empty($r[$colOwner])) ? (string)$r[$colOwner] : '-',
            'message' => ($colMessage !== null && isset($r[$colMessage])) ? (string)$r[$colMessage] : '',
            'stepErrorText' => ($status === 'failed' && $colMessage !== null && isset($r[$colMessage])) ? (string)$r[$colMessage] : '',
            'platform' => $rowSource,
            'steps' => [],
            'liveInfo' => null,
            'isExternal' => true,
            'sourceSystem' => $rowSource,
            'externalRunUrl' => sanitizeExternalUrl($rawUrl),
        ];
    }

    return $tasks;
}

/**
 * Poll read-only scheduler log tables from external databases (PostgreSQL, MySQL, SAP HANA, MSSQL).
 * Supports both generic external scheduler tables and native SAP ABAP TBTCO table.
 */
function collectExternalSourceData(array $ext, array $datesInRange): array
{
    $pdo = createDbConnection($ext);
    $serverKey = (string)$ext['key'];
    $driver = strtolower((string)($ext['driver'] ?? $ext['dbDriver'] ?? 'pgsql'));
    $sourceSystem = (string)($ext['sourceSystem'] ?? strtoupper($driver));
    $table = validateSqlTableIdentifier((string)($ext['table'] ?? 'external_scheduler_runs'));
    $dateIndexMap = array_flip($datesInRange);
    $startDate = $datesInRange[0];
    $endDate = $datesInRange[count($datesInRange) - 1];
    $nowTs = time();
    $tasks = [];

    // Branch A: SAP ABAP application-layer background job table (SAPHANADB.TBTCO)
    if ($driver === 'hana' && stripos($table, 'TBTCO') !== false) {
        $startStr = str_replace('-', '', $startDate);
        $endStr = str_replace('-', '', $endDate);
        $sql = "
            SELECT
                JOBNAME,
                JOBCOUNT,
                STATUS,
                STRTDATE,
                STRTTIME,
                ENDDATE,
                ENDTIME,
                SDLUNAME
            FROM {$table}
            WHERE STRTDATE >= ? AND STRTDATE <= ?
            ORDER BY STRTDATE ASC, STRTTIME ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$startStr, $endStr]);
        foreach ($stmt->fetchAll() as $idx => $r) {
            $dRaw = trim((string)($r['STRTDATE'] ?? ''));
            $tRaw = str_pad(trim((string)($r['STRTTIME'] ?? '000000')), 6, '0', STR_PAD_LEFT);
            if (strlen($dRaw) !== 8) {
                continue;
            }
            $isoDate = substr($dRaw, 0, 4) . '-' . substr($dRaw, 4, 2) . '-' . substr($dRaw, 6, 2);
            if (!isset($dateIndexMap[$isoDate])) {
                continue;
            }
            $hhmm = substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2);
            $startTs = strtotime("{$isoDate} " . substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2) . ':' . substr($tRaw, 4, 2));
            $status = normalizeExternalStatus((string)($r['STATUS'] ?? ''));

            $endDRaw = trim((string)($r['ENDDATE'] ?? ''));
            $endTRaw = str_pad(trim((string)($r['ENDTIME'] ?? '000000')), 6, '0', STR_PAD_LEFT);
            $durSec = 1;
            if (strlen($endDRaw) === 8 && $endDRaw !== '00000000') {
                $endIso = substr($endDRaw, 0, 4) . '-' . substr($endDRaw, 4, 2) . '-' . substr($endDRaw, 6, 2);
                $endTs = strtotime("{$endIso} " . substr($endTRaw, 0, 2) . ':' . substr($endTRaw, 2, 2) . ':' . substr($endTRaw, 4, 2));
                if ($endTs && $startTs && $endTs >= $startTs) {
                    $durSec = max(1, $endTs - $startTs);
                }
            } elseif ($status === 'running' && $startTs && $nowTs >= $startTs) {
                $durSec = max(1, $nowTs - $startTs);
            }

            $jobName = (string)($r['JOBNAME'] ?? 'SAP Job');

            $tasks[] = [
                'id' => "{$serverKey}-sap-{$r['JOBCOUNT']}-{$idx}",
                'jobGuid' => $jobName,
                'externalRunId' => (string)($r['JOBCOUNT'] ?? $idx),
                'serverKey' => $serverKey,
                'jobName' => $jobName,
                'date' => $isoDate,
                'dayIndex' => $dateIndexMap[$isoDate],
                'time' => $hhmm,
                'duration' => formatDurationSec($durSec),
                'durationSec' => $durSec,
                'avgDuration' => '-',
                'avgDurationSec' => 0,
                'isAnomaly' => false,
                'driftPercent' => 0,
                'driftRatio' => 1.0,
                'status' => $status,
                'schedule' => 'SAP SM37',
                'category' => 'SAP Background Job',
                'owner' => (string)($r['SDLUNAME'] ?? 'SAP'),
                'message' => "SAP JobCount: {$r['JOBCOUNT']} | Status Code: {$r['STATUS']}",
                'stepErrorText' => '',
                'platform' => 'SAP HANA (SM37)',
                'steps' => [],
                'liveInfo' => null,
                'isExternal' => true,
                'sourceSystem' => $sourceSystem,
                'externalRunUrl' => '',
            ];
        }
    } else {
        // Branch B: Schema-adaptive external scheduler table reader
        $tasks = readGenericExternalTable($pdo, $driver, $table, $serverKey, $sourceSystem, $datesInRange);
    }

    return [
        'key' => $serverKey,
        'label' => (string)($ext['label'] ?? $serverKey),
        'description' => (string)($ext['description'] ?? ''),
        'color' => resolveBadgeColor($ext, '#d97706'),
        'isExternalSource' => true,
        'dbDriver' => $driver,
        'tasks' => $tasks,
        'disabledJobs' => [],
        'healthAudit' => ['riskyOwners' => [], 'noEmailAlert' => [], 'zeroRetries' => [], 'subDayRecurring' => []],
        'alerts' => [],
    ];
}

// ============================================================================
// MODULE 07: JOB DETAILS, HISTORICAL RUN INSPECTOR & DEEP SP PROFILER
// ============================================================================

/**
 * Fetch 30-run history, step commands, and latest step durations for an MSSQL or SAP HANA job.
 */
function handleJobDetails(array $config): void
{
    $serverKey = trim((string)($_GET['server'] ?? ''));
    $jobId = trim((string)($_GET['jobId'] ?? ''));
    $srv = findConfiguredServer($config, $serverKey);
    if (!$srv) {
        sendJson(['error' => 'Server not found.'], 404);
    }

    $driver = strtolower((string)($srv['driver'] ?? $srv['dbDriver'] ?? 'mssql'));
    if ($driver === 'hana') {
		
		
		// Layer 2: SAP ABAP job 30-run trend from TBTCO
        if (stripos($jobId, 'ABAP:') === 0 && !empty($srv['enableAbapJobs'])) {
            $abapJobName = trim(substr($jobId, 5));
            $safeSchema  = validateSqlTableIdentifier((string)($srv['abapSchema'] ?? 'SAPHANADB'));
            $safeTable   = validateSqlTableIdentifier((string)($srv['abapTable'] ?? 'TBTCO'));
            $pdo = createDbConnection($srv);

            $histStmt = $pdo->prepare("
                SELECT TOP 30
                    CAST(LEFT(COALESCE(JOBCOUNT, ''), 16) AS VARCHAR(16)) AS JOBCOUNT,
                    CAST(LEFT(COALESCE(STRTDATE, ''), 8) AS VARCHAR(8)) AS STRTDATE,
                    CAST(LEFT(COALESCE(STRTTIME, ''), 6) AS VARCHAR(6)) AS STRTTIME,
                    CAST(LEFT(COALESCE(ENDDATE, ''), 8) AS VARCHAR(8)) AS ENDDATE,
                    CAST(LEFT(COALESCE(ENDTIME, ''), 6) AS VARCHAR(6)) AS ENDTIME,
                    CAST(LEFT(COALESCE(STATUS, ''), 4) AS VARCHAR(4)) AS STATUS
                FROM \"{$safeSchema}\".\"{$safeTable}\"
                WHERE JOBNAME = ?
                  AND STRTDATE IS NOT NULL
                  AND STRTDATE <> ''
                  AND STRTDATE <> '00000000'
                ORDER BY STRTDATE DESC, STRTTIME DESC
            ");
            $histStmt->execute([$abapJobName]);
            $rawHist = array_reverse($histStmt->fetchAll());

            $history = [];
            foreach ($rawHist as $h) {
                $dRaw = trim((string)($h['STRTDATE'] ?? ''));
                $tRaw = str_pad(trim((string)($h['STRTTIME'] ?? '000000')), 6, '0', STR_PAD_LEFT);
                if (strlen($dRaw) !== 8) {
                    continue;
                }
                $isoDate = substr($dRaw, 0, 4) . '-' . substr($dRaw, 4, 2) . '-' . substr($dRaw, 6, 2);
                $hhmm    = substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2);
                $startTs = strtotime("{$isoDate} " . substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2) . ':' . substr($tRaw, 4, 2));

                $endDRaw = trim((string)($h['ENDDATE'] ?? ''));
                $endTRaw = str_pad(trim((string)($h['ENDTIME'] ?? '000000')), 6, '0', STR_PAD_LEFT);
                $durSec = 1;
                if (strlen($endDRaw) === 8 && $endDRaw !== '00000000') {
                    $endIso = substr($endDRaw, 0, 4) . '-' . substr($endDRaw, 4, 2) . '-' . substr($endDRaw, 6, 2);
                    $endTs  = strtotime("{$endIso} " . substr($endTRaw, 0, 2) . ':' . substr($endTRaw, 2, 2) . ':' . substr($endTRaw, 4, 2));
                    if ($endTs && $startTs && $endTs >= $startTs) {
                        $durSec = max(1, $endTs - $startTs);
                    }
                }

                $history[] = [
                    'instanceId' => (int)preg_replace('/\D/', '', (string)($h['JOBCOUNT'] ?? '0')),
                    'date' => $isoDate,
                    'time' => $hhmm,
                    'duration' => formatDurationSec($durSec),
                    'durationSec' => $durSec,
                    'status' => normalizeExternalStatus((string)($h['STATUS'] ?? '')),
                ];
            }

            sendJson([
                'history' => $history,
                'stepCommands' => [],
                'stepDurations' => [],
            ]);
        }
		
		
		
        // Strip the "HANA: " display prefix and lowercase in PHP to avoid HDBODBC parameter binding quirks
        $entryTypeLower = strtolower(trim((string)preg_replace('/^HANA:\s*/i', '', $jobId)));
        $pdo = createDbConnection($srv);

        $histStmt = $pdo->prepare("
            SELECT TOP 30
                CAST(TO_VARCHAR(ENTRY_ID) AS VARCHAR(32)) AS ENTRY_ID,
                CAST(TO_VARCHAR(SYS_START_TIME, 'YYYY-MM-DD HH24:MI:SS') AS VARCHAR(19)) AS SYS_START_TIME,
                SECONDS_BETWEEN(SYS_START_TIME, COALESCE(SYS_END_TIME, CURRENT_TIMESTAMP)) AS DUR_SEC,
                CAST(LEFT(COALESCE(STATE_NAME, ''), 50) AS VARCHAR(50)) AS STATE_NAME
            FROM \"SYS\".\"M_BACKUP_CATALOG\"
            WHERE LOWER(CAST(ENTRY_TYPE_NAME AS VARCHAR(100))) = ?
            ORDER BY SYS_START_TIME DESC
        ");
        $histStmt->execute([$entryTypeLower]);
        $rawHist = array_reverse($histStmt->fetchAll());

        $history = [];
        foreach ($rawHist as $h) {
            $ts = strtotime((string)($h['SYS_START_TIME'] ?? ''));
            $dur = max(1, (int)($h['DUR_SEC'] ?? 1));
            $history[] = [
                'instanceId' => (int)($h['ENTRY_ID'] ?? 0),
                'date' => $ts ? date('Y-m-d', $ts) : '',
                'time' => $ts ? date('H:i', $ts) : '',
                'duration' => formatDurationSec($dur),
                'durationSec' => $dur,
                'status' => normalizeExternalStatus((string)($h['STATE_NAME'] ?? '')),
            ];
        }

        sendJson([
            'history' => $history,
            'stepCommands' => [],
            'stepDurations' => [],
        ]);
    }

    if ($driver !== 'mssql') {
        sendJson([
            'history' => [],
            'stepCommands' => [],
            'stepDurations' => [],
        ]);
    }

    $pdo = createDbConnection($srv);

    // Last 30 completed runs
    $histStmt = $pdo->prepare("
        SELECT TOP 30 instance_id, run_date, run_time, run_duration, run_status
        FROM msdb.dbo.sysjobhistory
        WHERE job_id = CAST(:jobId AS UNIQUEIDENTIFIER) AND step_id = 0
        ORDER BY instance_id DESC
    ");
    $histStmt->execute([':jobId' => $jobId]);
    $rawHist = array_reverse($histStmt->fetchAll());

    $history = [];
    $latestInstanceId = 0;
    foreach ($rawHist as $h) {
        $dt = agentDateTimeToParts($h['run_date'], $h['run_time']);
        $dur = agentDurationToSec($h['run_duration']);
        $latestInstanceId = (int)$h['instance_id'];
        $history[] = [
            'instanceId' => $latestInstanceId,
            'date' => $dt['date'],
            'time' => $dt['time'],
            'duration' => formatDurationSec($dur),
            'durationSec' => $dur,
            'status' => mapAgentRunStatus($h['run_status']),
        ];
    }

    // Step command definitions
    $cmdStmt = $pdo->prepare("
        SELECT step_id, step_name, subsystem, database_name, retry_attempts, command
        FROM msdb.dbo.sysjobsteps
        WHERE job_id = CAST(:jobId AS UNIQUEIDENTIFIER)
        ORDER BY step_id ASC
    ");
    $cmdStmt->execute([':jobId' => $jobId]);
    $stepCommands = array_map(static function ($r) {
        return [
            'stepId' => (int)$r['step_id'],
            'stepName' => (string)$r['step_name'],
            'subsystem' => (string)$r['subsystem'],
            'databaseName' => (string)($r['database_name'] ?? ''),
            'retryAttempts' => (int)$r['retry_attempts'],
            'command' => (string)($r['command'] ?? ''),
        ];
    }, $cmdStmt->fetchAll());

    $stepDurations = $latestInstanceId > 0 ? fetchStepDurationsForOutcome($pdo, $jobId, $latestInstanceId) : [];

    sendJson([
        'history' => $history,
        'stepCommands' => $stepCommands,
        'stepDurations' => $stepDurations,
    ]);
}

/**
 * Fetch per-step durations and step messages belonging to a specific job outcome instance_id.
 */
function fetchStepDurationsForOutcome(PDO $pdo, string $jobId, int $outcomeInstanceId): array
{
    $prevStmt = $pdo->prepare("
        SELECT COALESCE(MAX(instance_id), 0) AS prev_id
        FROM msdb.dbo.sysjobhistory
        WHERE job_id = CAST(:jobId AS UNIQUEIDENTIFIER)
          AND step_id = 0
          AND instance_id < :instId
    ");
    $prevStmt->execute([':jobId' => $jobId, ':instId' => $outcomeInstanceId]);
    $prevId = (int)($prevStmt->fetchColumn() ?: 0);

    $stepStmt = $pdo->prepare("
        SELECT step_id, step_name, run_duration, run_status, message
        FROM msdb.dbo.sysjobhistory
        WHERE job_id = CAST(:jobId AS UNIQUEIDENTIFIER)
          AND step_id > 0
          AND instance_id > :prevId
          AND instance_id < :instId
        ORDER BY instance_id ASC
    ");
    $stepStmt->execute([':jobId' => $jobId, ':prevId' => $prevId, ':instId' => $outcomeInstanceId]);
    $rows = $stepStmt->fetchAll();

    $totalSec = 0;
    foreach ($rows as $r) {
        $totalSec += agentDurationToSec($r['run_duration']);
    }
    $denom = max(1, $totalSec);

    return array_map(static function ($r) use ($denom) {
        $sec = agentDurationToSec($r['run_duration']);
        return [
            'stepId' => (int)$r['step_id'],
            'stepName' => (string)$r['step_name'],
            'duration' => formatDurationSec($sec),
            'durationSec' => $sec,
            'percent' => (int)round(($sec / $denom) * 100),
            'status' => mapAgentRunStatus($r['run_status']),
            'message' => (string)($r['message'] ?? ''),
        ];
    }, $rows);
}

/**
 * Fetch detailed log (including failing step SQL error text) and per-step breakdown for a clicked historical bar.
 */
function handleRunDetails(array $config): void
{
    $serverKey = trim((string)($_GET['server'] ?? ''));
    $jobId = trim((string)($_GET['jobId'] ?? ''));
    $instanceId = (int)($_GET['instanceId'] ?? 0);
    $forceBypass = !empty($_GET['force']);
    $srv = findConfiguredServer($config, $serverKey);
    if (!$srv || $instanceId <= 0) {
        sendJson(['error' => 'Invalid server or instanceId.'], 400);
    }

    $cacheKey = 'run_details_v3|' . buildConfigHash($config) . "|{$serverKey}|{$jobId}|{$instanceId}";
    if (!$forceBypass) {
        $cached = readCache($cacheKey, 86400);
        if ($cached !== null) {
            sendJson($cached);
        }
    }

    $pdo = createDbConnection($srv);
    $driver = strtolower((string)($srv['driver'] ?? $srv['dbDriver'] ?? 'mssql'));

    if ($driver === 'hana') {
		
		// Layer 2: Fetch a specific historical SAP ABAP run by JOBNAME and JOBCOUNT
        if (stripos($jobId, 'ABAP:') === 0 && !empty($srv['enableAbapJobs'])) {
            $abapJobName = trim(substr($jobId, 5));
            $safeSchema  = validateSqlTableIdentifier((string)($srv['abapSchema'] ?? 'SAPHANADB'));
            $safeTable   = validateSqlTableIdentifier((string)($srv['abapTable'] ?? 'TBTCO'));
            $jobCountPadded = str_pad((string)$instanceId, 8, '0', STR_PAD_LEFT);

            $stmt = $pdo->prepare("
                SELECT TOP 1
                    CAST(LEFT(COALESCE(JOBCOUNT, ''), 16) AS VARCHAR(16)) AS JOBCOUNT,
                    CAST(LEFT(COALESCE(STRTDATE, ''), 8) AS VARCHAR(8)) AS STRTDATE,
                    CAST(LEFT(COALESCE(STRTTIME, ''), 6) AS VARCHAR(6)) AS STRTTIME,
                    CAST(LEFT(COALESCE(ENDDATE, ''), 8) AS VARCHAR(8)) AS ENDDATE,
                    CAST(LEFT(COALESCE(ENDTIME, ''), 6) AS VARCHAR(6)) AS ENDTIME,
                    CAST(LEFT(COALESCE(STATUS, ''), 4) AS VARCHAR(4)) AS STATUS,
                    CAST(LEFT(COALESCE(SDLUNAME, ''), 32) AS VARCHAR(32)) AS SDLUNAME
                FROM \"{$safeSchema}\".\"{$safeTable}\"
                WHERE JOBNAME = ? AND (JOBCOUNT = ? OR JOBCOUNT = ?)
            ");
            $stmt->execute([$abapJobName, (string)$instanceId, $jobCountPadded]);
            $row = $stmt->fetch();
            if (!$row) {
                sendJson(['error' => 'Historical run not found.'], 404);
            }

            $dRaw = trim((string)($row['STRTDATE'] ?? ''));
            $tRaw = str_pad(trim((string)($row['STRTTIME'] ?? '000000')), 6, '0', STR_PAD_LEFT);
            $isoDate = strlen($dRaw) === 8 ? substr($dRaw, 0, 4) . '-' . substr($dRaw, 4, 2) . '-' . substr($dRaw, 6, 2) : '';
            $hhmm = substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2);
            $startTs = $isoDate !== '' ? strtotime("{$isoDate} " . substr($tRaw, 0, 2) . ':' . substr($tRaw, 2, 2) . ':' . substr($tRaw, 4, 2)) : false;

            $endDRaw = trim((string)($row['ENDDATE'] ?? ''));
            $endTRaw = str_pad(trim((string)($row['ENDTIME'] ?? '000000')), 6, '0', STR_PAD_LEFT);
            $durSec = 1;
            if (strlen($endDRaw) === 8 && $endDRaw !== '00000000') {
                $endIso = substr($endDRaw, 0, 4) . '-' . substr($endDRaw, 4, 2) . '-' . substr($endDRaw, 6, 2);
                $endTs  = strtotime("{$endIso} " . substr($endTRaw, 0, 2) . ':' . substr($endTRaw, 2, 2) . ':' . substr($endTRaw, 4, 2));
                if ($endTs && $startTs && $endTs >= $startTs) {
                    $durSec = max(1, $endTs - $startTs);
                }
            }

            $statusCode = strtoupper(trim((string)($row['STATUS'] ?? '')));
            $status = normalizeExternalStatus($statusCode);
            $owner  = trim((string)($row['SDLUNAME'] ?? 'SAP'));
            $jc     = trim((string)($row['JOBCOUNT'] ?? (string)$instanceId));
            $msg    = "SAP JobCount: {$jc} | Status: {$statusCode} | User: {$owner}";

            $payload = [
                'instanceId' => $instanceId,
                'date' => $isoDate,
                'time' => $hhmm,
                'status' => $status,
                'duration' => formatDurationSec($durSec),
                'durationSec' => $durSec,
                'message' => $msg,
                'stepErrorText' => ($status === 'failed') ? "SAP ABAP job aborted (JobCount: {$jc}). Check SM37 job log." : '',
                'failedStepId' => null,
                'failedStepName' => '',
                'stepDurations' => [],
            ];

            writeCache($cacheKey, $payload);
            sendJson($payload);
        }
		
		
		
		
		
        // Fetch a specific historical backup run by ENTRY_ID from M_BACKUP_CATALOG
        $stmt = $pdo->prepare("
            SELECT TOP 1
                CAST(TO_VARCHAR(ENTRY_ID) AS VARCHAR(32)) AS ENTRY_ID,
                CAST(TO_VARCHAR(SYS_START_TIME, 'YYYY-MM-DD HH24:MI:SS') AS VARCHAR(19)) AS SYS_START_TIME,
                SECONDS_BETWEEN(SYS_START_TIME, COALESCE(SYS_END_TIME, CURRENT_TIMESTAMP)) AS DUR_SEC,
                CAST(LEFT(COALESCE(STATE_NAME, ''), 50) AS VARCHAR(50)) AS STATE_NAME,
                CAST(LEFT(COALESCE(MESSAGE, ''), 240) AS VARCHAR(240)) AS MESSAGE
            FROM \"SYS\".\"M_BACKUP_CATALOG\"
            WHERE ENTRY_ID = ?
        ");
        $stmt->execute([$instanceId]);
        $row = $stmt->fetch();
        if (!$row) {
            sendJson(['error' => 'Historical run not found.'], 404);
        }

        $ts = strtotime((string)($row['SYS_START_TIME'] ?? ''));
        $durSec = max(1, (int)($row['DUR_SEC'] ?? 1));
        $status = normalizeExternalStatus((string)($row['STATE_NAME'] ?? ''));
        $msg = trim((string)($row['MESSAGE'] ?? ''));

        $payload = [
            'instanceId' => (int)$row['ENTRY_ID'],
            'date' => $ts ? date('Y-m-d', $ts) : '',
            'time' => $ts ? date('H:i', $ts) : '',
            'status' => $status,
            'duration' => formatDurationSec($durSec),
            'durationSec' => $durSec,
            'message' => $msg,
            'stepErrorText' => ($status === 'failed') ? $msg : '',
            'failedStepId' => null,
            'failedStepName' => '',
            'stepDurations' => [],
        ];

        writeCache($cacheKey, $payload);
        sendJson($payload);
    }

    $stmt = $pdo->prepare("
        SELECT instance_id, run_date, run_time, run_duration, run_status, message
        FROM msdb.dbo.sysjobhistory
        WHERE job_id = CAST(:jobId AS UNIQUEIDENTIFIER) AND instance_id = :instId
    ");
    $stmt->execute([':jobId' => $jobId, ':instId' => $instanceId]);
    $row = $stmt->fetch();
    if (!$row) {
        sendJson(['error' => 'Historical run not found.'], 404);
    }

    $dt = agentDateTimeToParts($row['run_date'], $row['run_time']);
    $durSec = agentDurationToSec($row['run_duration']);
    $stepDurations = fetchStepDurationsForOutcome($pdo, $jobId, $instanceId);

    // Extract actual SQL error text from failed step rows
    $stepErrorText = '';
    $failedStepId = null;
    $failedStepName = '';
    foreach (array_reverse($stepDurations) as $sd) {
        if ($sd['status'] === 'failed' && trim($sd['message']) !== '') {
            $stepErrorText = trim($sd['message']);
            $failedStepId = $sd['stepId'];
            $failedStepName = $sd['stepName'];
            break;
        }
    }

    $outcomeMsg = trim((string)$row['message']);
    $fullMessage = $outcomeMsg;
    if ($stepErrorText !== '') {
        $stepHeader = "Step {$failedStepId} ({$failedStepName}) Error:";
        $fullMessage = $outcomeMsg !== '' ? "{$outcomeMsg}\n\n{$stepHeader}\n{$stepErrorText}" : "{$stepHeader}\n{$stepErrorText}";
    }

    $payload = [
        'instanceId' => (int)$row['instance_id'],
        'date' => $dt['date'],
        'time' => $dt['time'],
        'status' => mapAgentRunStatus($row['run_status']),
        'duration' => formatDurationSec($durSec),
        'durationSec' => $durSec,
        'message' => $fullMessage,
        'stepErrorText' => $stepErrorText,
        'failedStepId' => $failedStepId,
        'failedStepName' => $failedStepName,
        'stepDurations' => $stepDurations,
    ];

    writeCache($cacheKey, $payload);
    sendJson($payload);
}

/**
 * Resolve EXEC stored procedures inside T-SQL steps directly from target DB catalogs
 * and read SQL Plan Cache runtime stats (cached for 30 minutes).
 */
function handleDeepProfile(array $config): void
{
    $serverKey = trim((string)($_GET['server'] ?? ''));
    $jobId = trim((string)($_GET['jobId'] ?? ''));
    $forceBypass = !empty($_GET['force']);
    $srv = findConfiguredServer($config, $serverKey);
    if (!$srv) {
        sendJson(['error' => 'Server not found.'], 404);
    }

    $driver = strtolower((string)($srv['driver'] ?? $srv['dbDriver'] ?? 'mssql'));
    if ($driver !== 'mssql') {
        // Deep SP profiling only applies to SQL Server Agent T-SQL steps
        sendJson([
            'resolvedSteps' => [],
            'proceduresFound' => [],
            'procedureAvailability' => [],
            'runtimeStats' => [],
            'fromCache' => false,
        ]);
    }

    $cacheKey = 'deep_profile_v3|' . buildConfigHash($config) . "|{$serverKey}|{$jobId}";
    if (!$forceBypass) {
        $cached = readCache($cacheKey, 1800);
        if ($cached !== null) {
            $cached['fromCache'] = true;
            sendJson($cached);
        }
    }

    $pdo = createDbConnection($srv);
    $cmdStmt = $pdo->prepare("
        SELECT step_id, step_name, subsystem, database_name, retry_attempts, command
        FROM msdb.dbo.sysjobsteps
        WHERE job_id = CAST(:jobId AS UNIQUEIDENTIFIER)
        ORDER BY step_id ASC
    ");
    $cmdStmt->execute([':jobId' => $jobId]);
    $steps = $cmdStmt->fetchAll();

    // Cache valid online database names on this instance to safely quote dynamic database identifiers
    $validDbs = [];
    $dbListStmt = $pdo->query("SELECT name FROM sys.databases WHERE state = 0");
    foreach ($dbListStmt->fetchAll(PDO::FETCH_COLUMN) as $dbItem) {
        $validDbs[strtolower((string)$dbItem)] = (string)$dbItem;
    }

    $resolvedSteps = [];
    $proceduresFound = [];
    $runtimeStats = [];
    $procedureAvailability = [];

    foreach ($steps as $sc) {
        $cmd = (string)($sc['command'] ?? '');
        $defaultDb = trim((string)($sc['database_name'] ?? ''));
        $augmented = $cmd;

        if (strtoupper((string)$sc['subsystem']) === 'TSQL') {
            if (preg_match_all('/\bEXEC(?:UTE)?\s+(?:@[a-zA-Z0-9_]+\s*=\s*)?([\[\]a-zA-Z0-9_.\-]+)/i', $cmd, $matches)) {
                $uniqueProcs = array_unique($matches[1]);
                foreach ($uniqueProcs as $procRaw) {
                    $procClean = str_replace(['[', ']'], '', trim($procRaw));
                    $parts = explode('.', $procClean);

                    if (count($parts) === 3) {
                        $targetDb = $parts[0];
                        $schemaName = $parts[1] !== '' ? $parts[1] : 'dbo';
                        $procName = $parts[2];
                    } elseif (count($parts) === 2) {
                        $targetDb = $defaultDb;
                        $schemaName = $parts[0] !== '' ? $parts[0] : 'dbo';
                        $procName = $parts[1];
                    } elseif (count($parts) === 1) {
                        $targetDb = $defaultDb;
                        $schemaName = 'dbo';
                        $procName = $parts[0];
                    } else {
                        continue;
                    }

                    if (
                        $procName === '' ||
                        stripos($procName, 'sp_') === 0 ||
                        stripos($procName, 'xp_') === 0 ||
                        $targetDb === ''
                    ) {
                        continue;
                    }

                    $dbLookupKey = strtolower($targetDb);
                    if (!isset($validDbs[$dbLookupKey])) {
                        continue;
                    }

                    $exactDbName = $validDbs[$dbLookupKey];
                    $quotedDb = '[' . str_replace(']', ']]', $exactDbName) . ']';
                    $fullProcLabel = "{$exactDbName}.{$schemaName}.{$procName}";

                    try {
                        $defStmt = $pdo->prepare("
                            SELECT TOP 1
                                o.object_id,
                                m.definition
                            FROM {$quotedDb}.sys.objects o
                            INNER JOIN {$quotedDb}.sys.schemas s ON o.schema_id = s.schema_id
                            INNER JOIN {$quotedDb}.sys.sql_modules m ON o.object_id = m.object_id
                            WHERE s.name = :schemaName
                              AND o.name = :procName
                              AND o.type IN ('P', 'PC', 'RF', 'X')
                        ");
                        $defStmt->execute([
                            ':schemaName' => $schemaName,
                            ':procName' => $procName,
                        ]);
                        $defRow = $defStmt->fetch();
                        $defText = $defRow ? (string)($defRow['definition'] ?? '') : '';

                        // Validate that the returned definition is genuinely a stored procedure body
                        $isValidProcDef = ($defText !== '' && (bool)preg_match('/\b(CREATE|ALTER)\s+(OR\s+ALTER\s+)?PROC(EDURE)?\b/i', $defText));
                        $procedureAvailability[$fullProcLabel] = $isValidProcDef;

                        if ($defRow && $isValidProcDef) {
                            $objId = (int)$defRow['object_id'];
                            $proceduresFound[] = $fullProcLabel;
                            $augmented .= "\n\n-- [Resolved SP: {$fullProcLabel}]\n" . $defText;

                            // Query Plan Cache runtime stats using exact database_id and object_id
                            $statStmt = $pdo->prepare("
                                SELECT TOP 1
                                    execution_count,
                                    (total_worker_time / NULLIF(execution_count, 0)) / 1000 AS avg_cpu_ms,
                                    (total_logical_reads / NULLIF(execution_count, 0)) AS avg_reads,
                                    (total_logical_writes / NULLIF(execution_count, 0)) AS avg_writes,
                                    (total_elapsed_time / NULLIF(execution_count, 0)) / 1000 AS avg_elapsed_ms
                                FROM sys.dm_exec_procedure_stats
                                WHERE database_id = DB_ID(:dbName)
                                  AND object_id = :objId
                            ");
                            $statStmt->execute([
                                ':dbName' => $exactDbName,
                                ':objId' => $objId,
                            ]);
                            if ($st = $statStmt->fetch()) {
                                $runtimeStats[] = [
                                    'procedure' => $fullProcLabel,
                                    'executionCount' => (int)$st['execution_count'],
                                    'avgCpuMs' => (int)$st['avg_cpu_ms'],
                                    'avgLogicalReads' => (int)$st['avg_reads'],
                                    'avgLogicalWrites' => (int)$st['avg_writes'],
                                    'avgElapsedMs' => (int)$st['avg_elapsed_ms'],
                                ];
                            }
                        }
                    } catch (Throwable $e) {
                        $procedureAvailability[$fullProcLabel] = false;
                    }
                }
            }
        }

        $resolvedSteps[] = [
            'stepId' => (int)$sc['step_id'],
            'stepName' => (string)$sc['step_name'],
            'subsystem' => (string)$sc['subsystem'],
            'databaseName' => $defaultDb,
            'retryAttempts' => (int)$sc['retry_attempts'],
            'command' => $augmented,
        ];
    }

    $result = [
        'resolvedSteps' => $resolvedSteps,
        'proceduresFound' => array_values(array_unique($proceduresFound)),
        'procedureAvailability' => $procedureAvailability,
        'runtimeStats' => $runtimeStats,
        'fromCache' => false,
    ];

    writeCache($cacheKey, $result);
    sendJson($result);
}

// ============================================================================
// MODULE 08: SERVER TELEMETRY COLLECTOR (RING BUFFER + QUERY STORE + HANA)
// ============================================================================

/**
 * Fetch historical CPU, I/O (Logical Reads / HANA Memory), and Network telemetry
 * for MSSQL (Ring Buffer + Query Store) and SAP HANA (M_LOAD_HISTORY_HOST).
 */
function handleServerMetrics(array $config): void
{
    $serverKey = trim((string)($_GET['server'] ?? ''));
    $srv = findConfiguredServer($config, $serverKey);
    if (!$srv) {
        sendJson(['error' => 'Server not found.'], 404);
    }

    $driver = strtolower((string)($srv['driver'] ?? $srv['dbDriver'] ?? 'mssql'));
    $datesInRange = resolveDateRange($_GET);
    $dateSet = array_flip($datesInRange);
    $forceBypass = !empty($_GET['force']);
    $todayIso = date('Y-m-d');
    $isPastRange = ($datesInRange[count($datesInRange) - 1] < $todayIso);
    $cacheTtl = $isPastRange ? 86400 : 60;
    $cacheKey = 'srv_metrics_v3|' . buildConfigHash($config) . '|' . $serverKey . '|' . implode(',', $datesInRange);

    if ($driver === 'hana') {
        if (!$forceBypass) {
            $cached = readCache($cacheKey, $cacheTtl);
            if ($cached !== null) {
                $cached['fromCache'] = true;
                sendJson($cached);
            }
        }
        $result = collectHanaServerMetrics($srv, $datesInRange);
        writeCache($cacheKey, $result);
        sendJson($result);
    }


	if ($driver !== 'mssql') {
        sendJson([
            'server'    => $serverKey,
            'sources'   => [],
            'labels'    => ['cpu' => 'CPU', 'io' => 'Logical Reads', 'net' => 'Client Net Wait'],
            'cpuPoints' => [],
            'ioPoints'  => [],
            'netPoints' => [],
            'fromCache' => false,
        ]);
    }
  

    if (!$forceBypass) {
        $cached = readCache($cacheKey, $cacheTtl);
        if ($cached !== null) {
            $cached['fromCache'] = true;
            sendJson($cached);
        }
    }

    $displayTz = new DateTimeZone(date_default_timezone_get());
    $utcTz = new DateTimeZone('UTC');
    $startDisplay = new DateTimeImmutable($datesInRange[0] . ' 00:00:00', $displayTz);
    $endDisplay = (new DateTimeImmutable($datesInRange[count($datesInRange) - 1] . ' 00:00:00', $displayTz))->modify('+1 day');

    // Sargable UTC ISO-8601 bounds for Query Store datetimeoffset comparisons
    $startUtcStr = $startDisplay->setTimezone($utcTz)->format('Y-m-d\TH:i:s\Z');
    $endUtcStr = $endDisplay->setTimezone($utcTz)->format('Y-m-d\TH:i:s\Z');

    $pdo = createDbConnection($srv);
    $serverOffsetMin = (int)($pdo->query("SELECT DATEPART(TZOFFSET, SYSDATETIMEOFFSET())")->fetchColumn() ?: 0);

    // Server-local bounds for Ring Buffer
    $sign = $serverOffsetMin >= 0 ? '+' : '-';
    $absMin = abs($serverOffsetMin);
    $srvTz = new DateTimeZone(sprintf('%s%02d:%02d', $sign, intdiv($absMin, 60), $absMin % 60));
    $startSrvStr = $startDisplay->setTimezone($srvTz)->format('Y-m-d H:i:s');
    $endSrvStr = $endDisplay->setTimezone($srvTz)->format('Y-m-d H:i:s');

    $cpuPoints = [];
    $ioPoints  = [];
    $netPoints = [];
    $sources   = [];
    $ringBufferHours = [];

    // 1. Instance-wide CPU % from SQL Server Ring Buffer (last ~4 hours, converted to display TZ)
    try {
        $cpuSql = "
            DECLARE @ts_now BIGINT = (SELECT cpu_ticks / (cpu_ticks / ms_ticks) FROM sys.dm_os_sys_info);
            SELECT
                CONVERT(varchar(19), DATEADD(ms, -1 * (@ts_now - [timestamp]), GETDATE()), 120) AS sample_time,
                SQLProcessUtilization AS sql_cpu,
                100 - SystemIdle AS total_cpu
            FROM (
                SELECT
                    record.value('(./Record/SchedulerMonitorEvent/SystemHealth/SystemIdle)[1]', 'int') AS SystemIdle,
                    record.value('(./Record/SchedulerMonitorEvent/SystemHealth/ProcessUtilization)[1]', 'int') AS SQLProcessUtilization,
                    [timestamp]
                FROM (
                    SELECT [timestamp], CONVERT(xml, record) AS record
                    FROM sys.dm_os_ring_buffers
                    WHERE ring_buffer_type = N'RING_BUFFER_SCHEDULER_MONITOR'
                      AND record LIKE '%<SystemHealth>%'
                ) AS x
            ) AS y
            WHERE DATEADD(ms, -1 * (@ts_now - [timestamp]), GETDATE()) >= CONVERT(datetime, ?, 120)
              AND DATEADD(ms, -1 * (@ts_now - [timestamp]), GETDATE()) <  CONVERT(datetime, ?, 120)
            ORDER BY sample_time ASC
        ";
        $cpuStmt = $pdo->prepare($cpuSql);
        $cpuStmt->execute([$startSrvStr, $endSrvStr]);
        foreach ($cpuStmt->fetchAll() as $row) {
            $dtStr = (string)($row['sample_time'] ?? '');
            if (strlen($dtStr) < 16) {
                continue;
            }
            $dispDt = convertServerLocalToDisplay($dtStr, $serverOffsetMin, $displayTz);
            $d = $dispDt->format('Y-m-d');
            if (!isset($dateSet[$d])) {
                continue;
            }
            $ringBufferHours[$dispDt->format('Y-m-d H')] = true;
            $cpuPoints[] = [
                'date'     => $d,
                'time'     => $dispDt->format('H:i'),
                'sqlCpu'   => max(0, min(100, (int)($row['sql_cpu'] ?? 0))),
                'totalCpu' => max(0, min(100, (int)($row['total_cpu'] ?? 0))),
                'source'   => 'ring_buffer',
            ];
        }
        if (!empty($cpuPoints)) {
            $sources[] = 'ring_buffer_cpu';
        }
    } catch (Throwable $e) {
        // Non-fatal if Ring Buffer access is restricted
    }

    // 2. Historical Logical Reads & CPU Time from Query Store (sargable UTC filter + accurate per-timestamp DST)
    try {
        $sqlQsIoCpu = "
            SET NOCOUNT ON;
            CREATE TABLE #qs_agg (utc_time datetimeoffset(0), total_reads bigint, total_cpu_ms bigint);
            DECLARE @db sysname, @sql nvarchar(max);
            DECLARE @s datetimeoffset(0) = CAST(? AS datetimeoffset(0));
            DECLARE @e datetimeoffset(0) = CAST(? AS datetimeoffset(0));
            DECLARE cur CURSOR LOCAL FAST_FORWARD FOR
                SELECT name FROM sys.databases WHERE is_query_store_on = 1 AND state = 0 AND database_id > 4;
            OPEN cur;
            FETCH NEXT FROM cur INTO @db;
            WHILE @@FETCH_STATUS = 0
            BEGIN
                SET @sql = N'INSERT INTO #qs_agg (utc_time, total_reads, total_cpu_ms)
                    SELECT rsi.start_time,
                           SUM(CAST(rs.avg_logical_io_reads * rs.count_executions AS BIGINT)),
                           SUM(CAST((rs.avg_cpu_time * rs.count_executions) / 1000.0 AS BIGINT))
                    FROM ' + QUOTENAME(@db) + N'.sys.query_store_runtime_stats rs
                    INNER JOIN ' + QUOTENAME(@db) + N'.sys.query_store_runtime_stats_interval rsi
                        ON rs.runtime_stats_interval_id = rsi.runtime_stats_interval_id
                    WHERE rsi.start_time >= @pStart
                      AND rsi.start_time <  @pEnd
                    GROUP BY rsi.start_time;';
                BEGIN TRY
                    EXEC sp_executesql @sql, N'@pStart datetimeoffset(0), @pEnd datetimeoffset(0)', @pStart = @s, @pEnd = @e;
                END TRY
                BEGIN CATCH
                END CATCH
                FETCH NEXT FROM cur INTO @db;
            END
            CLOSE cur;
            DEALLOCATE cur;
            SELECT CONVERT(varchar(33), utc_time, 127) AS utc_iso,
                   SUM(total_reads) AS total_reads,
                   SUM(total_cpu_ms) AS total_cpu_ms
            FROM #qs_agg
            GROUP BY utc_time
            ORDER BY utc_time ASC;
            DROP TABLE #qs_agg;
        ";
        $ioStmt = $pdo->prepare($sqlQsIoCpu);
        $ioStmt->execute([$startUtcStr, $endUtcStr]);
        $qsRows = $ioStmt->fetchAll();

        // Bucket by display-timezone hour so DST transitions are exact
        $hourlyBuckets = [];
        foreach ($qsRows as $qr) {
            $utcIso = trim((string)($qr['utc_iso'] ?? ''));
            if ($utcIso === '') {
                continue;
            }
            $dispDt = (new DateTimeImmutable($utcIso))->setTimezone($displayTz);
            $d = $dispDt->format('Y-m-d');
            if (!isset($dateSet[$d])) {
                continue;
            }
            $bucketKey = $dispDt->format('Y-m-d H');
            if (!isset($hourlyBuckets[$bucketKey])) {
                $hourlyBuckets[$bucketKey] = [
                    'date' => $d,
                    'time' => $dispDt->format('H') . ':00',
                    'reads' => 0,
                    'cpuMs' => 0,
                ];
            }
            $hourlyBuckets[$bucketKey]['reads'] += (int)($qr['total_reads'] ?? 0);
            $hourlyBuckets[$bucketKey]['cpuMs'] += (int)($qr['total_cpu_ms'] ?? 0);
        }

        if (!empty($hourlyBuckets)) {
            ksort($hourlyBuckets);
            
			$maxReads = max(1, ...array_values(array_map(static fn($x) => $x['reads'], $hourlyBuckets)));
			$maxCpuMs = max(1, ...array_values(array_map(static fn($x) => $x['cpuMs'], $hourlyBuckets)));
			
            $addedQsCpu = false;

            foreach ($hourlyBuckets as $bucketKey => $b) {
                $ratio = $b['reads'] / $maxReads;
                $pct = $b['reads'] > 0 ? max(5, (int)min(100, round(pow($ratio, 0.45) * 100))) : 0;
                $ioPoints[] = [
                    'date'  => $b['date'],
                    'time'  => $b['time'],
                    'reads' => $b['reads'],
                    'pct'   => $pct,
                ];

                // Supplement CPU curve for hours older than the 4-hour Ring Buffer window
                if (!isset($ringBufferHours[$bucketKey]) && $b['cpuMs'] > 0) {
                    $cpuRatio = $b['cpuMs'] / $maxCpuMs;
                    $cpuPct = max(5, (int)min(100, round(pow($cpuRatio, 0.45) * 100)));
                    $cpuPoints[] = [
                        'date'     => $b['date'],
                        'time'     => $b['time'],
                        'sqlCpu'   => $cpuPct,
                        'totalCpu' => $cpuPct,
                        'source'   => 'query_store_cpu',
                    ];
                    $addedQsCpu = true;
                }
            }

            if (!empty($ioPoints)) {
                $sources[] = 'query_store_logical_reads';
            }
            if ($addedQsCpu) {
                usort($cpuPoints, static fn($a, $b) => strcmp($a['date'] . ' ' . $a['time'], $b['date'] . ' ' . $b['time']));
                $sources[] = 'query_store_cpu';
            }
        }
    } catch (Throwable $e) {
        // Non-fatal if Query Store is not enabled on any user database
    }

    // 3. Historical ASYNC_NETWORK_IO client wait time (wait_category = 16) from Query Store (sargable UTC filter)
    try {
        $sqlQsNet = "
            SET NOCOUNT ON;
            CREATE TABLE #net_agg (utc_time datetimeoffset(0), total_net_wait_ms bigint);
            DECLARE @db sysname, @sql nvarchar(max);
            DECLARE @s datetimeoffset(0) = CAST(? AS datetimeoffset(0));
            DECLARE @e datetimeoffset(0) = CAST(? AS datetimeoffset(0));
            DECLARE cur CURSOR LOCAL FAST_FORWARD FOR
                SELECT name FROM sys.databases WHERE is_query_store_on = 1 AND state = 0 AND database_id > 4;
            OPEN cur;
            FETCH NEXT FROM cur INTO @db;
            WHILE @@FETCH_STATUS = 0
            BEGIN
                SET @sql = N'INSERT INTO #net_agg (utc_time, total_net_wait_ms)
                    SELECT rsi.start_time,
                           SUM(CAST(ws.total_query_wait_time_ms AS BIGINT))
                    FROM ' + QUOTENAME(@db) + N'.sys.query_store_wait_stats ws
                    INNER JOIN ' + QUOTENAME(@db) + N'.sys.query_store_runtime_stats_interval rsi
                        ON ws.runtime_stats_interval_id = rsi.runtime_stats_interval_id
                    WHERE ws.wait_category = 16
                      AND rsi.start_time >= @pStart
                      AND rsi.start_time <  @pEnd
                    GROUP BY rsi.start_time;';
                BEGIN TRY
                    EXEC sp_executesql @sql, N'@pStart datetimeoffset(0), @pEnd datetimeoffset(0)', @pStart = @s, @pEnd = @e;
                END TRY
                BEGIN CATCH
                END CATCH
                FETCH NEXT FROM cur INTO @db;
            END
            CLOSE cur;
            DEALLOCATE cur;
            SELECT CONVERT(varchar(33), utc_time, 127) AS utc_iso,
                   SUM(total_net_wait_ms) AS total_net_wait_ms
            FROM #net_agg
            GROUP BY utc_time
            ORDER BY utc_time ASC;
            DROP TABLE #net_agg;
        ";
        $netStmt = $pdo->prepare($sqlQsNet);
        $netStmt->execute([$startUtcStr, $endUtcStr]);
        $netRows = $netStmt->fetchAll();

        $netBuckets = [];
        foreach ($netRows as $nr) {
            $utcIso = trim((string)($nr['utc_iso'] ?? ''));
            if ($utcIso === '') {
                continue;
            }
            $dispDt = (new DateTimeImmutable($utcIso))->setTimezone($displayTz);
            $d = $dispDt->format('Y-m-d');
            if (!isset($dateSet[$d])) {
                continue;
            }
            $bucketKey = $dispDt->format('Y-m-d H');
            if (!isset($netBuckets[$bucketKey])) {
                $netBuckets[$bucketKey] = [
                    'date' => $d,
                    'time' => $dispDt->format('H') . ':00',
                    'waitMs' => 0,
                ];
            }
            $netBuckets[$bucketKey]['waitMs'] += (int)($nr['total_net_wait_ms'] ?? 0);
        }

        if (!empty($netBuckets)) {
            ksort($netBuckets);
            
			$maxNet = max(1, ...array_values(array_map(static fn($x) => $x['waitMs'], $netBuckets)));			
			
			
            foreach ($netBuckets as $b) {
                $ratio = $b['waitMs'] / $maxNet;
                $pct = $b['waitMs'] > 0 ? max(5, (int)min(100, round(pow($ratio, 0.45) * 100))) : 0;
                $netPoints[] = [
                    'date'   => $b['date'],
                    'time'   => $b['time'],
                    'waitMs' => $b['waitMs'],
                    'pct'    => $pct,
                ];
            }
            if (!empty($netPoints)) {
                $sources[] = 'query_store_async_network_io';
            }
        }
    } catch (Throwable $e) {
        // Non-fatal if Query Store wait stats are unavailable (requires SQL Server 2017+)
    }

    $result = [
        'server'    => $serverKey,
        'sources'   => $sources,
        'labels'    => [
            'cpu' => 'CPU',
            'io'  => 'Logical Reads',
            'net' => 'ASYNC_NETWORK_IO',
        ],
        'cpuPoints' => $cpuPoints,
        'ioPoints'  => $ioPoints,
        'netPoints' => $netPoints,
        'fromCache' => false,
    ];

    writeCache($cacheKey, $result);
    sendJson($result);
}

// ============================================================================
// MODULE 09: LOCAL LLM (OLLAMA) HEALTH CHECK, DATA CONTRACT & V3 PROMPTS
// ============================================================================

/**
 * Resolve Ollama base URL from 'base_url' or legacy 'endpoint'.
 */
function resolveOllamaBaseUrl(array $llmCfg): string
{
    if (!empty($llmCfg['base_url'])) {
        return rtrim((string)$llmCfg['base_url'], '/');
    }
    if (!empty($llmCfg['endpoint'])) {
        return rtrim((string)preg_replace('#/api/(generate|chat|tags)$#', '', (string)$llmCfg['endpoint']), '/');
    }
    return 'http://127.0.0.1:11434';
}

/**
 * Perform HTTP GET with dual transport: cURL first, fallback to stream_context_create + file_get_contents.
 */
function ollamaHttpGet(string $url, int $connectTimeout, int $timeout): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
            ]);
            $body = curl_exec($ch);
            $err  = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($body !== false && $code >= 200 && $code < 400) {
                return ['ok' => true, 'code' => $code, 'body' => (string)$body, 'error' => ''];
            }
            return [
                'ok' => false,
                'code' => $code,
                'body' => '',
                'error' => $err !== '' ? $err : ($code > 0 ? "HTTP {$code}" : 'Request failed'),
            ];
        }
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
        'socket' => [
            'connect_timeout' => $connectTimeout,
        ],
    ]);

    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach (($http_response_header ?? []) as $hdr) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr, $m)) {
            $code = (int)$m[1];
        }
    }

    if ($body !== false && $code >= 200 && $code < 400) {
        return ['ok' => true, 'code' => $code, 'body' => (string)$body, 'error' => ''];
    }

    $lastErr = error_get_last();
    $errMsg = $code > 0 ? "HTTP {$code}" : (string)($lastErr['message'] ?? 'Stream GET failed');
    return ['ok' => false, 'code' => $code, 'body' => '', 'error' => $errMsg];
}

/**
 * Stream JSON lines from Ollama with dual transport: cURL WRITEFUNCTION first, fallback to fopen/fgets.
 */
function ollamaStreamJsonLines(
    string $url,
    string $jsonPayload,
    int $connectTimeout,
    int $timeout,
    callable $onText,
    callable $onError
): void {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            $buffer = '';
            $streamErr = '';

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonPayload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_WRITEFUNCTION => static function ($curl, $chunk) use (&$buffer, &$streamErr, $onText) {
                    $buffer .= $chunk;
                    while (($pos = strpos($buffer, "\n")) !== false) {
                        $line = trim(substr($buffer, 0, $pos));
                        $buffer = substr($buffer, $pos + 1);
                        if ($line === '') {
                            continue;
                        }
                        $obj = json_decode($line, true);
                        if (!is_array($obj)) {
                            continue;
                        }
                        if (!empty($obj['error'])) {
                            $streamErr = (string)$obj['error'];
                            continue;
                        }
                        if (isset($obj['message']['content'])) {
                            $onText((string)$obj['message']['content']);
                        } elseif (isset($obj['response'])) {
                            $onText((string)$obj['response']);
                        }
                    }
                    return strlen($chunk);
                },
            ]);

            $ok = curl_exec($ch);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if (trim($buffer) !== '') {
                $obj = json_decode(trim($buffer), true);
                if (is_array($obj)) {
                    if (!empty($obj['error'])) {
                        $streamErr = (string)$obj['error'];
                    } elseif (isset($obj['message']['content'])) {
                        $onText((string)$obj['message']['content']);
                    } elseif (isset($obj['response'])) {
                        $onText((string)$obj['response']);
                    }
                }
            }

            if ($streamErr !== '') {
                $onError("Ollama Error: {$streamErr}");
            } elseif ($ok === false && $curlErr !== '') {
                $onError("Connection Error: {$curlErr}");
            }
            return;
        }
    }

    $headers = "Content-Type: application/json\r\n"
             . "Content-Length: " . strlen($jsonPayload) . "\r\n"
             . "Connection: close\r\n";

    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'protocol_version' => 1.1,
            'header' => $headers,
            'content' => $jsonPayload,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
        'socket' => [
            'connect_timeout' => $connectTimeout,
        ],
    ]);

    $fp = @fopen($url, 'rb', false, $ctx);
    if (!$fp) {
        $lastErr = error_get_last();
        $onError('Connection Error: ' . (string)($lastErr['message'] ?? 'Failed to open stream'));
        return;
    }

    while (!feof($fp)) {
        $line = fgets($fp);
        if ($line === false) {
            break;
        }
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $obj = json_decode($line, true);
        if (!is_array($obj)) {
            continue;
        }
        if (!empty($obj['error'])) {
            $onError('Ollama Error: ' . (string)$obj['error']);
            break;
        }
        if (isset($obj['message']['content'])) {
            $onText((string)$obj['message']['content']);
        } elseif (isset($obj['response'])) {
            $onText((string)$obj['response']);
        }
    }

    fclose($fp);
}

/**
 * Build a verified catalogue of read-only diagnostic queries so the LLM refers to them by name instead of inventing SQL.
 */
function buildVerifiedQueryCatalogue(array $meta = []): array
{
    $jobGuid = preg_replace('/[^a-fA-F0-9\-]/', '', (string)($meta['jobGuid'] ?? ''));
    $stepId = (int)($meta['stepId'] ?? 1);
    $blockerSpid = (int)($meta['blockingSpid'] ?? 0);
    $dbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($meta['databaseName'] ?? ''));

    $catalogue = [
        'step_history' => [
            'purpose' => 'Read the last 5 execution rows and actual SQL error messages for a job step.',
            'sql' => $jobGuid !== ''
                ? "SELECT TOP (5) run_date, run_time, run_status, message FROM msdb.dbo.sysjobhistory WHERE job_id = CAST('{$jobGuid}' AS UNIQUEIDENTIFIER) AND step_id = {$stepId} ORDER BY instance_id DESC;"
                : "SELECT TOP (5) run_date, run_time, run_status, message FROM msdb.dbo.sysjobhistory WHERE job_id = @job_id AND step_id = @step_id ORDER BY instance_id DESC;",
        ],
        'proc_definition' => [
            'purpose' => 'Inspect a stored procedure definition in the target database.',
            'sql' => $dbName !== ''
                ? "USE [{$dbName}]; SELECT OBJECT_DEFINITION(OBJECT_ID(N'schema.proc_name'));"
                : "SELECT OBJECT_DEFINITION(OBJECT_ID(N'schema.proc_name')); -- run in the step's target database",
        ],
        'blocker_detail' => [
            'purpose' => 'Inspect the blocking session login, program, open transactions, and last input buffer.',
            'sql' => $blockerSpid > 0
                ? "SELECT s.session_id, s.login_name, s.program_name, s.open_transaction_count, ib.event_info FROM sys.dm_exec_sessions s CROSS APPLY sys.dm_exec_input_buffer(s.session_id, NULL) ib WHERE s.session_id = {$blockerSpid};"
                : "SELECT s.session_id, s.login_name, s.program_name, s.open_transaction_count, ib.event_info FROM sys.dm_exec_sessions s CROSS APPLY sys.dm_exec_input_buffer(s.session_id, NULL) ib WHERE s.session_id = @blocker_spid;",
        ],
        'proc_stats' => [
            'purpose' => 'Read SQL Plan Cache CPU and elapsed duration averages for a stored procedure.',
            'sql' => $dbName !== ''
                ? "SELECT execution_count, total_worker_time / NULLIF(execution_count, 0) / 1000 AS avg_cpu_ms, total_elapsed_time / NULLIF(execution_count, 0) / 1000 AS avg_ms FROM sys.dm_exec_procedure_stats WHERE database_id = DB_ID(N'{$dbName}');"
                : "SELECT execution_count, total_worker_time / NULLIF(execution_count, 0) / 1000 AS avg_cpu_ms, total_elapsed_time / NULLIF(execution_count, 0) / 1000 AS avg_ms FROM sys.dm_exec_procedure_stats WHERE database_id = DB_ID(@db) AND object_id = OBJECT_ID(@proc);",
        ],
    ];

    return $catalogue;
}

/**
 * Shared field glossary and rules for all AI analysis modes.
 */
function buildSharedAiPromptBlocks(bool $includeGlossary = true, bool $allowQueryNames = true): string
{
    $rules = "Rules:\n"
        . "- Use only the DATA provided. Quote the values you rely on.\n"
        . "- Facts computed by the app (blocking, drift, platform, errorText) are authoritative. Do not reinterpret or reverse them.\n"
        . "- If something needed is unknown, write \"Unknown:\" and the single next check that would reveal it.\n"
        . "- At most two hypotheses, each backed by a specific data point. Never list a hypothesis the data contradicts.\n"
        . "- Never recommend KILL, GRANT, ALTER, configuration, or recovery-model changes. You may say a human should evaluate them after the named check.\n"
        . ($allowQueryNames ? "- Do not write SQL; refer to one of the provided verifiedQueries by name.\n" : "- Do not write any SQL.\n")
        . "- Maximum 200 words.\n";

    if (!$includeGlossary) {
        return $rules;
    }

    $glossary = "\nField meanings:\n"
        . "- duration \"0s\" means finished in under one second; it does NOT mean the step did not run.\n"
        . "- retryAttempts: automatic retries configured for a step; 0-3 is normal.\n"
        . "- status: succeeded | failed | running | scheduled (future, not yet run) | missed (scheduled but did not start) | canceled.\n"
        . "- driftPercent: how much longer this run took than typicalDurationSec, in percent (114 means 114% longer, about 2.1x typical; not 114 times). isAnomaly=true means the app flagged a regression; never call such a run healthy.\n"
        . "- platform tells you which database engine produced an error. Give advice for that platform only.\n"
        . "- A field that is missing or marked unavailable is unknown. Say so; do not fill the gap with a guess.\n";

    return $rules . $glossary;
}

/**
 * Validate resolved stored procedure definitions inside stepCommands before handing them to the LLM.
 */
function sanitizeStepsForAi(array $stepCommands): array
{
    $out = [];
    foreach ($stepCommands as $sc) {
        $cmd = (string)($sc['command'] ?? '');
        $definitionAvailable = true;
        if (strpos($cmd, '-- [Resolved SP:') !== false) {
            if (!preg_match('/\b(CREATE|ALTER)\s+(OR\s+ALTER\s+)?PROC(EDURE)?\b/i', $cmd)) {
                $parts = explode("\n\n-- [Resolved SP:", $cmd, 2);
                $cmd = $parts[0];
                $definitionAvailable = false;
            }
        }
        $out[] = [
            'stepId' => (int)($sc['stepId'] ?? 0),
            'stepName' => (string)($sc['stepName'] ?? ''),
            'subsystem' => (string)($sc['subsystem'] ?? ''),
            'databaseName' => (string)($sc['databaseName'] ?? ''),
            'retryAttempts' => (int)($sc['retryAttempts'] ?? 0),
            'definitionAvailable' => $definitionAvailable,
            'command' => substr($cmd, 0, 6000),
        ];
    }
    return $out;
}

function handleAiStatus(array $config): void
{
    try {
        $llm = $config['llm'] ?? [];
        if (empty($llm['enabled'])) {
            sendJson([
                'ai_available' => false,
                'reason' => 'disabled',
                'message' => 'Local AI is disabled in config.php.',
            ]);
        }

        $baseUrl = resolveOllamaBaseUrl($llm);
        $model = trim((string)($llm['model'] ?? ''));
        $connectTimeout = max(1, (int)($llm['connect_timeout'] ?? 2));
        $res = ollamaHttpGet("{$baseUrl}/api/tags", $connectTimeout, $connectTimeout + 2);

        if (!$res['ok']) {
            sendJson([
                'ai_available' => false,
                'reason' => 'unreachable',
                'message' => "Ollama service is not responding at {$baseUrl} ({$res['error']}).",
            ]);
        }

        if ($model !== '') {
            $tags = json_decode($res['body'], true);
            $installed = [];
            foreach (($tags['models'] ?? []) as $m) {
                if (!empty($m['name'])) {
                    $installed[] = (string)$m['name'];
                }
            }
            $matched = false;
            foreach ($installed as $inst) {
                if ($inst === $model || strpos($inst, $model . ':') === 0) {
                    $matched = true;
                    break;
                }
            }
            if (!empty($installed) && !$matched) {
                sendJson([
                    'ai_available' => false,
                    'reason' => 'model_missing',
                    'message' => "Configured model '{$model}' not found in Ollama. Installed: " . implode(', ', $installed),
                ]);
            }
        }

        sendJson([
            'ai_available' => true,
            'reason' => 'ok',
            'message' => 'Local LLM is ready.',
        ]);
    } catch (Throwable $e) {
        sendJson([
            'ai_available' => false,
            'reason' => 'error',
            'message' => 'AI status check error: ' . sanitizeErrorMessage($e),
        ]);
    }
}

function handleAiAnalyze(array $config): void
{
    $llm = $config['llm'] ?? [];
    if (empty($llm['enabled'])) {
        http_response_code(400);
        echo 'Local AI is disabled in config.php.';
        exit;
    }

    $input = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $mode = (string)($input['mode'] ?? 'chat');
    $model = (string)($llm['model'] ?? 'qwen2.5-coder:7b');
    $baseUrl = resolveOllamaBaseUrl($llm);
    $connectTimeout = max(1, (int)($llm['connect_timeout'] ?? 2));
    $requestTimeout = max(10, (int)($llm['request_timeout'] ?? 60));

    @set_time_limit($requestTimeout + 30);
    @ini_set('default_socket_timeout', (string)$requestTimeout);
    @ini_set('zlib.output_compression', '0');

    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    $messages = [];
    $payloadTextForCtx = '';

    if ($mode === 'error') {
        $ed = is_array($input['errorData'] ?? null) ? $input['errorData'] : [];
        $platform = (string)($ed['platform'] ?? (!empty($ed['sourceSystem']) ? $ed['sourceSystem'] : 'SQL Server Agent'));
        $stepErrorText = trim((string)($ed['stepErrorText'] ?? ''));

        // Fallback: look for failing step message inside stepDurations
        if ($stepErrorText === '' && is_array($ed['stepDurations'] ?? null)) {
            foreach (array_reverse($ed['stepDurations']) as $sd) {
                if (($sd['status'] ?? '') === 'failed' && trim((string)($sd['message'] ?? '')) !== '') {
                    $stepErrorText = trim((string)$sd['message']);
                    break;
                }
            }
        }

        // For external platforms, message itself is the error text
        if ($stepErrorText === '' && $platform !== 'SQL Server Agent') {
            $stepErrorText = trim((string)($ed['message'] ?? ''));
        }

        $queries = buildVerifiedQueryCatalogue([
            'jobGuid' => (string)($ed['jobGuid'] ?? ''),
            'stepId' => (int)($ed['failedStepId'] ?? 1),
            'databaseName' => (string)(($ed['stepCommands'][0]['databaseName'] ?? '')),
        ]);

        // Deterministic short-circuit: do not invoke LLM when SQL Agent step error text is missing
        if ($stepErrorText === '' && ($ed['status'] ?? '') === 'failed' && $platform === 'SQL Server Agent') {
            echo "**Step error text is not available** for this run (only the generic job outcome message was returned).\n\n";
            echo "Run the verified `step_history` query below to retrieve the exact SQL error:\n\n";
            echo "```sql\n{$queries['step_history']['sql']}\n```\n";
            exit;
        }

        $systemPrompt = "You explain ONE failed or missed job run to an on-call DBA.\n\n"
            . buildSharedAiPromptBlocks(true, true)
            . "\nAnswer format:\n"
            . "Error: <quote errorText, or \"Unknown: step error text not provided\">\n"
            . "Cause: <one sentence from the error text; if unknown, say so>\n"
            . "Fix: <the change, for the platform named in DATA>\n"
            . "Retry would help: yes | no (deterministic errors such as divide by zero, missing objects, syntax: no)\n"
            . "Check next: <name of one provided query>";

        $dataContract = [
            'server' => $ed['server'] ?? '',
            'jobName' => $ed['jobName'] ?? '',
            'platform' => $platform,
            'date' => $ed['date'] ?? '',
            'time' => $ed['time'] ?? '',
            'status' => $ed['status'] ?? '',
            'duration' => $ed['duration'] ?? '',
            'errorText' => $stepErrorText !== '' ? $stepErrorText : null,
            'outcomeMessage' => $ed['message'] ?? '',
            'stepDurations' => $ed['stepDurations'] ?? [],
            'stepCommands' => sanitizeStepsForAi(is_array($ed['stepCommands'] ?? null) ? $ed['stepCommands'] : []),
            'verifiedQueries' => $queries,
        ];

        $userPrompt = "DATA:\n" . json_encode($dataContract, JSON_UNESCAPED_UNICODE);
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];
        $payloadTextForCtx = $systemPrompt . $userPrompt;
    } elseif ($mode === 'job') {
        $jd = is_array($input['jobData'] ?? null) ? $input['jobData'] : [];
        $platform = (string)($jd['platform'] ?? (!empty($jd['sourceSystem']) ? $jd['sourceSystem'] : 'SQL Server Agent'));
        $liveInfo = is_array($jd['liveInfo'] ?? null) ? $jd['liveInfo'] : null;

        $blockingSentence = null;
        if ($liveInfo && !empty($liveInfo['blockingSpid'])) {
            $blockingSentence = !empty($liveInfo['blockingSummary'])
                ? (string)$liveInfo['blockingSummary']
                : "Session {$liveInfo['blockingSpid']} blocks session {$liveInfo['spid']} (job {$jd['jobName']}, waiting {$liveInfo['waitType']}).";
        }

        $typicalSec = (int)($jd['avgDurationSec'] ?? 0);
        $thisRunSec = (int)($jd['durationSec'] ?? 0);
        $ratio = ($typicalSec > 0 && $thisRunSec > 0) ? round($thisRunSec / $typicalSec, 2) : null;

        $queries = buildVerifiedQueryCatalogue([
            'jobGuid' => (string)($jd['jobGuid'] ?? ''),
            'stepId' => (int)($jd['failedStepId'] ?? 1),
            'blockingSpid' => (int)($liveInfo['blockingSpid'] ?? 0),
            'databaseName' => (string)(($jd['stepCommands'][0]['databaseName'] ?? '')),
        ]);

        $systemPrompt = "You review ONE database job for an on-call DBA.\n\n"
            . buildSharedAiPromptBlocks(true, true)
            . "\nDecide the verdict with these rules, in order:\n"
            . "1. blocking present -> \"blocked\"\n"
            . "2. last status failed -> \"failing\"\n"
            . "3. isAnomaly true -> \"regressed\" (state thisRunSec vs typicalDurationSec)\n"
            . "4. otherwise -> \"healthy\" (then say only what is notable, if anything)\n\n"
            . "Answer format:\n"
            . "Verdict: <one word> - <one sentence with the deciding values>\n"
            . "Evidence: <2-4 bullets with values from DATA>\n"
            . "Definition risks: <only concrete ones: no retries on a step that can fail transiently, owner is a personal login (never flag 'sa' or svc_*), unqualified object names>\n"
            . "Check next: <name of one provided query>";

        $dataContract = [
            'server' => $jd['server'] ?? '',
            'jobName' => $jd['jobName'] ?? '',
            'platform' => $platform,
            'status' => $jd['status'] ?? '',
            'date' => $jd['date'] ?? '',
            'time' => $jd['time'] ?? '',
            'schedule' => $jd['schedule'] ?? '',
            'owner' => $jd['owner'] ?? '',
            'duration' => $jd['duration'] ?? '',
            'thisRunSec' => $thisRunSec,
            'typicalDurationSec' => $typicalSec,
            'ratio' => $ratio,
            'baselineExcludesThisRun' => true,
            'isAnomaly' => (bool)($jd['isAnomaly'] ?? false),
            'driftPercent' => (int)($jd['driftPercent'] ?? 0),
            'blocking' => $blockingSentence,
            'errorText' => !empty($jd['stepErrorText']) ? $jd['stepErrorText'] : null,
            'message' => $jd['message'] ?? '',
            'stepCommands' => sanitizeStepsForAi(is_array($jd['stepCommands'] ?? null) ? $jd['stepCommands'] : []),
            'runtimeStats' => $jd['runtimeStats'] ?? [],
            'stepDurations' => $jd['stepDurations'] ?? [],
            'recentHistory' => $jd['recentHistory'] ?? [],
            'verifiedQueries' => $queries,
        ];

        $userPrompt = "DATA:\n" . json_encode($dataContract, JSON_UNESCAPED_UNICODE);
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];
        $payloadTextForCtx = $systemPrompt . $userPrompt;
    } elseif ($mode === 'report') {
        $rd = is_array($input['reportData'] ?? null) ? $input['reportData'] : [];
        $systemPrompt = "You write a job-health summary for IT management (non-technical).\n\n"
            . buildSharedAiPromptBlocks(false, false)
            . "\nAdditional rules:\n"
            . "- Use the figures exactly as given. Group repeated failures of the same job into one line with the count.\n"
            . "- Format: 3-5 bullets, then \"Action:\" with one sentence naming who should look at what.\n"
            . "- Words to use: \"failed\", \"ran slower than usual (x times the normal duration)\", \"did not run\". Avoid \"drift\" and \"anomaly\".";

        $userPrompt = "DATA:\n" . json_encode($rd, JSON_UNESCAPED_UNICODE);
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];
        $payloadTextForCtx = $systemPrompt . $userPrompt;
    } else {
        // Ask Agent (chat) mode with preserved conversation history and authoritative blocking facts
        $ctx = is_array($input['context'] ?? null) ? $input['context'] : [];
        $question = trim((string)($input['question'] ?? ''));
        $history = is_array($input['history'] ?? null) ? $input['history'] : [];

        // Build deterministic blocking summaries for any blocked running jobs in context
        $blockingFacts = [];
        foreach (($ctx['runningNow'] ?? []) as $rn) {
            if (!empty($rn['liveInfo']['blockingSpid'])) {
                $blockingFacts[] = !empty($rn['liveInfo']['blockingSummary'])
                    ? (string)$rn['liveInfo']['blockingSummary']
                    : "Session {$rn['liveInfo']['blockingSpid']} blocks session {$rn['liveInfo']['spid']} (job {$rn['jobName']} on {$rn['server']}, waiting {$rn['liveInfo']['waitType']}).";
            }
        }
        $ctx['blocking'] = !empty($blockingFacts) ? $blockingFacts : null;
        $ctx['verifiedQueries'] = buildVerifiedQueryCatalogue();

        $systemPrompt = "You answer questions about the ChronoSQL job monitor's current view.\n\n"
            . buildSharedAiPromptBlocks(true, true)
            . "\nChat rules:\n"
            . "- failedOrMissed is the complete list of failures in the period; nothing else failed.\n"
            . "- runningNow is what runs now; running is not failing.\n"
            . "- blocking (if present) is computed by the app and authoritative.\n"
            . "- If the CONTEXT cannot answer the question, say which information is missing.\n"
            . "- Answer the question first, in one or two sentences; details after.";

        $messages[] = ['role' => 'system', 'content' => $systemPrompt];

        // Replay prior conversation turns so follow-up questions preserve context
        $cleanHistory = array_slice($history, -8);
        foreach ($cleanHistory as $turn) {
            $role = ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $content = trim((string)($turn['content'] ?? ''));
            if ($content !== '') {
                $messages[] = ['role' => $role, 'content' => substr($content, 0, 2000)];
                $payloadTextForCtx .= $content;
            }
        }

        $userPrompt = "CONTEXT:\n" . json_encode($ctx, JSON_UNESCAPED_UNICODE) . "\n\nQUESTION:\n" . $question;
        $messages[] = ['role' => 'user', 'content' => $userPrompt];
        $payloadTextForCtx .= $systemPrompt . $userPrompt;
    }

    // Size context window to payload and cap generation to prevent repetition loops
    $estimatedTokens = (int)ceil(strlen($payloadTextForCtx) / 3) + 1536;
    $numCtx = max(4096, min(16384, $estimatedTokens));

    $payload = json_encode([
        'model' => $model,
        'stream' => true,
        'messages' => $messages,
        'options' => [
            'temperature' => 0.2,
            'num_predict' => 1024,
            'repeat_penalty' => 1.1,
            'num_ctx' => $numCtx,
        ],
    ], JSON_UNESCAPED_UNICODE);

    $onText = static function (string $text): void {
        echo $text;
        @flush();
    };

    $onError = static function (string $err): void {
        echo "\n[{$err}]";
        @flush();
    };

    ollamaStreamJsonLines(
        "{$baseUrl}/api/chat",
        (string)$payload,
        $connectTimeout,
        $requestTimeout,
        $onText,
        $onError
    );
    exit;
}



/**
 * Build a placeholder server payload so unreachable or crashed servers
 * remain visible in the Matrix Scheduler with an offline/error status.
 */
function buildOfflineServerPayload(array $srv, bool $isExternal, string $errorMessage): array
{
    $driver = strtolower((string)($srv['driver'] ?? $srv['dbDriver'] ?? ($isExternal ? 'external' : 'mssql')));
    $defaultColor = $driver === 'hana' ? '#0284c7' : '#dc2626';
    $key = (string)($srv['key'] ?? 'unknown');

    return [
        'key' => $key,
        'label' => (string)($srv['label'] ?? $key),
        'description' => (string)($srv['description'] ?? ''),
        'color' => resolveBadgeColor($srv, $defaultColor),
        'isExternalSource' => $isExternal,
        'dbDriver' => $driver,
        'offline' => true,
        'connectionError' => $errorMessage,
        'tasks' => [],
        'disabledJobs' => [],
        'healthAudit' => [
            'riskyOwners' => [],
            'noEmailAlert' => [],
            'zeroRetries' => [],
            'subDayRecurring' => [],
        ],
        'alerts' => [],
    ];
}

/**
 * Locate the PHP CLI executable (PHP_BINARY may point to Apache under mod_php).
 */
function resolvePhpCliBinary(): ?string
{
    foreach (['/usr/local/bin/php', '/usr/bin/php', PHP_BINARY] as $candidate) {
        if (is_string($candidate) && $candidate !== '' && is_executable($candidate) && stripos(basename($candidate), 'php') === 0) {
            return $candidate;
        }
    }
    return null;
}

/**
 * Run uncached server collectors concurrently in isolated PHP CLI subprocesses.
 * Isolates native driver crashes (e.g. segfaults) and slow/unreachable servers.
 */
function runIsolatedServerWorkers(array $jobs, array $datesInRange, int $workerTimeoutSec = 25): array
{
    $results = [];
    if (empty($jobs)) {
        return $results;
    }

    $phpBin = function_exists('proc_open') ? resolvePhpCliBinary() : null;
    $dateRangeKey = implode(',', $datesInRange);
    $marker = '__CHRONOSQL_WORKER_JSON__';

    // Fallback to in-process execution if proc_open or PHP CLI is unavailable
    if ($phpBin === null) {
        foreach ($jobs as $idx => $job) {
            $srv = $job['srv'];
            $isExt = ($job['kind'] === 'ext');
            try {
                if ($isExt) {
                    $collected = collectExternalSourceData($srv, $datesInRange);
                } else {
                    $drv = strtolower((string)($srv['driver'] ?? $srv['dbDriver'] ?? 'mssql'));
                    $collected = ($drv === 'hana')
                        ? collectHanaServerData($srv, $datesInRange)
                        : collectMssqlServerData($srv, $datesInRange);
                }
                $collected = applyExcludeJobsFilter($collected, $srv);
                $results[$idx] = ['ok' => true, 'data' => $collected];
            } catch (Throwable $e) {
                $results[$idx] = ['ok' => false, 'error' => sanitizeErrorMessage($e)];
            }
        }
        return $results;
    }

    $active = [];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    foreach ($jobs as $idx => $job) {
        $cmd = [$phpBin, '-d', 'display_errors=0', __FILE__, '--collect-single', $job['kind'], $job['key'], $dateRangeKey];
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            $results[$idx] = ['ok' => false, 'error' => 'Failed to start isolated collector process.'];
            continue;
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $active[$idx] = [
            'proc' => $proc,
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
            'outBuf' => '',
            'errBuf' => '',
            'startedAt' => microtime(true),
            'timedOut' => false,
        ];
    }

    // Poll all running worker processes concurrently until completion or per-worker timeout
    while (!empty($active)) {
        foreach ($active as $idx => &$w) {
            $chunkOut = stream_get_contents($w['stdout']);
            if ($chunkOut !== false && $chunkOut !== '') {
                $w['outBuf'] .= $chunkOut;
            }
            $chunkErr = stream_get_contents($w['stderr']);
            if ($chunkErr !== false && $chunkErr !== '') {
                $w['errBuf'] .= $chunkErr;
            }

            $status = proc_get_status($w['proc']);
            $elapsed = microtime(true) - $w['startedAt'];

            if ($status['running'] && $elapsed >= $workerTimeoutSec) {
                $w['timedOut'] = true;
                @proc_terminate($w['proc'], 9);
            }

            if (!$status['running'] || $w['timedOut']) {
                $w['outBuf'] .= (string)stream_get_contents($w['stdout']);
                $w['errBuf'] .= (string)stream_get_contents($w['stderr']);
                fclose($w['stdout']);
                fclose($w['stderr']);
                $closeCode = proc_close($w['proc']);
                $exitCode = ($status['exitcode'] !== -1) ? $status['exitcode'] : $closeCode;

                if ($w['timedOut']) {
                    $results[$idx] = ['ok' => false, 'error' => "Connection timed out after {$workerTimeoutSec}s."];
                } else {
                    $pos = strpos($w['outBuf'], $marker);
                    if ($pos !== false) {
                        $jsonStr = substr($w['outBuf'], $pos + strlen($marker));
                        $decoded = json_decode($jsonStr, true);
                        if (is_array($decoded) && isset($decoded['ok'])) {
                            $results[$idx] = $decoded;
                        } else {
                            $results[$idx] = ['ok' => false, 'error' => 'Invalid JSON returned by isolated collector.'];
                        }
                    } elseif ($exitCode === 139 || (!empty($status['signaled']) && (int)$status['termsig'] === 11)) {
                        $results[$idx] = ['ok' => false, 'error' => 'Database driver crashed (Segmentation fault). Server isolated.'];
                    } else {
                        $errSnippet = trim((string)preg_replace('/\s+/', ' ', $w['errBuf']));
                        $msg = $errSnippet !== '' ? substr($errSnippet, 0, 220) : "Collector exited unexpectedly (code {$exitCode}).";
                        $results[$idx] = ['ok' => false, 'error' => $msg];
                    }
                }
                unset($active[$idx]);
            }
        }
        unset($w);
        if (!empty($active)) {
            usleep(25000);
        }
    }

    return $results;
}


// ============================================================================
// MODULE 10: MAIN ACTION ROUTER & JSON RESPONSE DISPATCHER
// ============================================================================

// Internal CLI worker entry point invoked by runIsolatedServerWorkers()
if (PHP_SAPI === 'cli' && !empty($argv) && in_array('--collect-single', $argv, true)) {
    $flagIdx = array_search('--collect-single', $argv, true);
    $kind = (string)($argv[$flagIdx + 1] ?? '');
    $targetKey = (string)($argv[$flagIdx + 2] ?? '');
    $datesRaw = (string)($argv[$flagIdx + 3] ?? '');
    $datesInRange = array_values(array_filter(explode(',', $datesRaw)));
    $marker = '__CHRONOSQL_WORKER_JSON__';

    try {
        $pool = ($kind === 'ext')
            ? ($config['externalSources'] ?? $config['external_sources'] ?? [])
            : ($config['environments'] ?? $config['servers'] ?? []);

        $targetSrv = null;
        foreach ($pool as $k => $item) {
            $itemKey = (string)($item['key'] ?? $k);
            if ($itemKey === $targetKey) {
                $item['key'] = $itemKey;
                $targetSrv = $item;
                break;
            }
        }

        if ($targetSrv === null) {
            throw new RuntimeException("Server configuration not found: {$targetKey}");
        }

        if ($kind === 'ext') {
            $collected = collectExternalSourceData($targetSrv, $datesInRange);
        } else {
            $drv = strtolower((string)($targetSrv['driver'] ?? $targetSrv['dbDriver'] ?? 'mssql'));
            $collected = ($drv === 'hana')
                ? collectHanaServerData($targetSrv, $datesInRange)
                : collectMssqlServerData($targetSrv, $datesInRange);
        }

        $collected = applyExcludeJobsFilter($collected, $targetSrv);
        echo $marker . json_encode(['ok' => true, 'data' => $collected], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        echo $marker . json_encode(['ok' => false, 'error' => sanitizeErrorMessage($e)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit(0);
}



$action = trim((string)($_GET['action'] ?? 'jobs'));

try {
    switch ($action) {
        case 'ai_status':
            handleAiStatus($config);
            break;

        case 'ai_analyze':
            handleAiAnalyze($config);
            break;

        case 'job_details':
            handleJobDetails($config);
            break;

        case 'run_details':
            handleRunDetails($config);
            break;

        case 'deep_profile':
            handleDeepProfile($config);
            break;

        case 'server_metrics':
            handleServerMetrics($config);
            break;

        case 'jobs':
        default:
            $datesInRange = resolveDateRange($_GET);
            $forceBypass = !empty($_GET['force']);
            $todayIso = date('Y-m-d');
            $isPastRange = ($datesInRange[count($datesInRange) - 1] < $todayIso);
            $cacheTtl = $isPastRange ? 86400 : (int)($config['cacheSeconds'] ?? 20);
            $cfgHash = buildConfigHash($config);
            $dateRangeKey = implode(',', $datesInRange);

            $serversOut = [];
            $connectionErrors = [];
            $allFromCache = true;
            $anyLoaded = false;

            $orderedSlots = [];
            $pendingWorkers = [];
            $slotIndex = 0;

            // Prepare SQL Server Agent and SAP HANA instances (serve from cache or queue for isolated collection)
            $sqlServers = $config['environments'] ?? $config['servers'] ?? [];
            foreach ($sqlServers as $k => $srv) {
                if (isset($srv['enabled']) && !$srv['enabled']) {
                    continue;
                }
                $srv['key'] = (string)($srv['key'] ?? $k);
                $srvCacheKey = "srv_jobs_v3|{$cfgHash}|{$srv['key']}|{$dateRangeKey}";

                if (!$forceBypass) {
                    $cachedSrv = readCache($srvCacheKey, $cacheTtl);
                    if ($cachedSrv !== null) {
                        $orderedSlots[$slotIndex++] = $cachedSrv;
                        $anyLoaded = true;
                        continue;
                    }
                }

                $pendingWorkers[$slotIndex] = [
                    'kind' => 'sql',
                    'key' => $srv['key'],
                    'srv' => $srv,
                    'cacheKey' => $srvCacheKey,
                ];
                $orderedSlots[$slotIndex++] = null;
            }

            // Prepare external database scheduler sources
            $externalSources = $config['externalSources'] ?? $config['external_sources'] ?? [];
            foreach ($externalSources as $k => $ext) {
                if (isset($ext['enabled']) && !$ext['enabled']) {
                    continue;
                }
                $ext['key'] = (string)($ext['key'] ?? $k);
                $extCacheKey = "ext_jobs_v3|{$cfgHash}|{$ext['key']}|{$dateRangeKey}";

                if (!$forceBypass) {
                    $cachedExt = readCache($extCacheKey, $cacheTtl);
                    if ($cachedExt !== null) {
                        $orderedSlots[$slotIndex++] = $cachedExt;
                        $anyLoaded = true;
                        continue;
                    }
                }

                $pendingWorkers[$slotIndex] = [
                    'kind' => 'ext',
                    'key' => $ext['key'],
                    'srv' => $ext,
                    'cacheKey' => $extCacheKey,
                ];
                $orderedSlots[$slotIndex++] = null;
            }

            // Collect all uncached servers concurrently in isolated subprocesses
            if (!empty($pendingWorkers)) {
                $allFromCache = false;
                $workerTimeout = (int)($config['workerTimeoutSeconds'] ?? 25);
                $workerResults = runIsolatedServerWorkers($pendingWorkers, $datesInRange, $workerTimeout);

                foreach ($pendingWorkers as $idx => $meta) {
                    $res = $workerResults[$idx] ?? ['ok' => false, 'error' => 'No response from collector worker.'];
                    if (!empty($res['ok']) && is_array($res['data'] ?? null)) {
                        writeCache($meta['cacheKey'], $res['data']);
                        $orderedSlots[$idx] = $res['data'];
                        $anyLoaded = true;
                    } else {
                        $errMsg = (string)($res['error'] ?? 'Unable to connect to server.');
                        $orderedSlots[$idx] = buildOfflineServerPayload($meta['srv'], $meta['kind'] === 'ext', $errMsg);
                        $connectionErrors[] = [
                            'server' => (string)($meta['srv']['label'] ?? $meta['key']),
                            'message' => $errMsg,
                        ];
                    }
                }
            }

            ksort($orderedSlots);
            $serversOut = array_values(array_filter($orderedSlots, static fn($s) => is_array($s)));

            $response = [
                'dates' => $datesInRange,
                'servers' => $serversOut,
                'connectionErrors' => $connectionErrors,
                'generatedAt' => date('Y-m-d H:i:s'),
                'autoRefreshSeconds' => (int)($config['autoRefreshSeconds'] ?? 30),
                'llmEnabled' => !empty($config['llm']['enabled']),
                'llmModel' => (string)($config['llm']['model'] ?? ''),
                'fromCache' => ($anyLoaded && $allFromCache),
            ];

            sendJson($response);
            break;
    }
} catch (Throwable $e) {
    sendJson(['error' => sanitizeErrorMessage($e)], 500);
}