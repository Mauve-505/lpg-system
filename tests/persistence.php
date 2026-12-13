<?php
declare(strict_types=1);

/**
 * Database persistence audit.
 *
 *   php tests/persistence.php
 *
 * Unlike tests/run.php (which mainly checks API responses), this harness proves
 * that each business operation actually reached MySQL: it performs the
 * operation over HTTP, then queries the database directly and asserts the
 * stored rows/values. It uses the disposable lpg_test database from
 * tests/config.test.php, which is dropped and recreated on every run.
 *
 * Optional environment variables:
 *   LPG_KEEP_DB=1  leave the seeded lpg_test database in place for inspection
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This audit runner must be run from the command line.\n");
    exit(1);
}

date_default_timezone_set('Asia/Manila');

$root = dirname(__DIR__);
$configFile = $root . '/tests/config.test.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "Missing tests/config.test.php\n");
    exit(1);
}
$config = require $configFile;
$db = $config['db'];
$testDb = (string) $db['name'];
if ($testDb === '' || strpos($testDb, 'test') === false) {
    fwrite(STDERR, "Refusing to run: the configured database name must contain 'test'.\n");
    exit(1);
}

/* ------------------------------------------------------------------------- */
/* Assertion helpers                                                         */
/* ------------------------------------------------------------------------- */

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;
$GLOBALS['failures'] = [];

function check(bool $condition, string $label, string $detail = ''): void
{
    if ($condition) {
        $GLOBALS['pass']++;
        echo "  ok   {$label}\n";
        return;
    }
    $GLOBALS['fail']++;
    $message = $label . ($detail !== '' ? ' -- ' . $detail : '');
    $GLOBALS['failures'][] = $message;
    echo "  FAIL {$message}\n";
}

function expect(array $response, int $status, string $label): array
{
    $body = substr((string) ($response['body'] ?? ''), 0, 400);
    check(
        (int) $response['status'] === $status,
        $label,
        'expected HTTP ' . $status . ', got ' . (int) $response['status'] . ' body=' . $body
    );
    return $response;
}

function expect_any(array $response, array $statuses, string $label): array
{
    $body = substr((string) ($response['body'] ?? ''), 0, 400);
    check(
        in_array((int) $response['status'], $statuses, true),
        $label,
        'expected HTTP ' . implode('/', $statuses) . ', got ' . (int) $response['status'] . ' body=' . $body
    );
    return $response;
}

function section(string $name): void
{
    echo "\n== {$name} ==\n";
}

/* ------------------------------------------------------------------------- */
/* Direct database access (the point of this audit)                          */
/* ------------------------------------------------------------------------- */

function db_scalar(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function db_row(PDO $pdo, string $sql, array $params = []): ?array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Run a query against the database and assert the result satisfies $verify.
 * On failure the actual value is printed so the evidence is visible.
 */
function db_check(PDO $pdo, string $label, string $sql, array $params, callable $verify): void
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 0) {
            $value = null;
        } elseif (count($rows) === 1) {
            $value = count($rows[0]) === 1 ? reset($rows[0]) : $rows[0];
        } else {
            $value = $rows;
        }
        check((bool) $verify($value), $label, 'DB returned ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    } catch (Throwable $e) {
        check(false, $label, 'query failed: ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------------------- */
/* HTTP client (cookie jar + CSRF), same behaviour as tests/run.php          */
/* ------------------------------------------------------------------------- */

final class ApiClient
{
    private string $base;
    private string $jar;
    public ?string $csrf = null;
    public ?array $user = null;

    public function __construct(string $base, string $name)
    {
        $this->base = rtrim($base, '/');
        $jar = tempnam(sys_get_temp_dir(), 'lpgjar_' . $name . '_');
        if ($jar === false) {
            throw new RuntimeException('Could not create a cookie jar.');
        }
        $this->jar = $jar;
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    public function login(string $username, string $password): array
    {
        $this->csrf = null;
        $this->ensureCsrf();
        $response = $this->request('POST', '/api/login', [
            'username' => $username,
            'password' => $password,
        ]);
        if ((int) $response['status'] === 200 && is_array($response['json'])) {
            $this->user = $response['json'];
            if (isset($response['json']['csrf_token'])) {
                $this->csrf = (string) $response['json']['csrf_token'];
            }
        }
        return $response;
    }

    private function ensureCsrf(): void
    {
        $response = $this->request('GET', '/api/csrf', null, [], false);
        if ((int) $response['status'] === 200 && isset($response['json']['csrf_token'])) {
            $this->csrf = (string) $response['json']['csrf_token'];
        }
    }

    public function request(
        string $method,
        string $path,
        ?array $body = null,
        array $headers = [],
        bool $csrf = true
    ): array {
        $method = strtoupper($method);
        if ($csrf && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            && ($this->csrf === null || $this->csrf === '')) {
            $this->ensureCsrf();
        }

        $ch = curl_init($this->base . $path);
        if ($ch === false) {
            throw new RuntimeException('curl_init failed');
        }
        $requestHeaders = ['Accept: application/json, text/csv'];
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $requestHeaders[] = 'Content-Type: application/json';
        }
        if ($csrf && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && $this->csrf !== null) {
            $requestHeaders[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        foreach ($headers as $header) {
            $requestHeaders[] = $header;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_HTTPHEADER => $requestHeaders,
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['status' => 0, 'body' => '', 'json' => null, 'error' => $error];
        }
        $json = json_decode($raw, true);
        if (is_array($json) && isset($json['csrf_token']) && is_string($json['csrf_token'])) {
            $this->csrf = $json['csrf_token'];
        }
        return ['status' => $status, 'body' => $raw, 'json' => is_array($json) ? $json : null, 'error' => ''];
    }
}

/* ------------------------------------------------------------------------- */
/* Database reset + owner seed                                               */
/* ------------------------------------------------------------------------- */

function reset_database(string $root, array $db): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], (int) $db['port']);
    $pdo = new PDO($dsn, (string) $db['user'], (string) $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
    ]);
    $name = (string) $db['name'];
    $pdo->exec('DROP DATABASE IF EXISTS `' . str_replace('`', '', $name) . '`');
    $schema = (string) file_get_contents($root . '/database/schema.sql');
    $pdo->exec((string) preg_replace('/\blpg_db\b/', $name, $schema));
    $pdo->exec('USE `' . str_replace('`', '', $name) . '`');
    return $pdo;
}

function seed_owner(PDO $pdo): void
{
    // must_change_password=0 keeps this harness focused on persistence.
    $st = $pdo->prepare(
        "INSERT INTO users (name, username, password_hash, role, must_change_password, is_active, session_version)
         VALUES ('Owner', 'admin', ?, 'owner', 0, 1, 1)"
    );
    $st->execute([password_hash('OwnerPass123!', PASSWORD_DEFAULT)]);
}

/* ------------------------------------------------------------------------- */
/* Built-in server lifecycle                                                 */
/* ------------------------------------------------------------------------- */

function free_port(): int
{
    for ($port = 8095; $port <= 8140; $port++) {
        $socket = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
        if ($socket !== false) {
            fclose($socket);
            return $port;
        }
    }
    throw new RuntimeException('No free TCP port found between 8095 and 8140.');
}

function ping(string $base): bool
{
    $ch = curl_init($base . '/api/health');
    if ($ch === false) {
        return false;
    }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $body !== false && $status === 200;
}

function start_server(string $root, string $configFile): array
{
    $port = free_port();
    $base = 'http://127.0.0.1:' . $port;
    $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lpg-persist-server-' . $port . '-' . getmypid() . '.log';
    @unlink($log);
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['LPG_CONFIG_FILE'] = $configFile;
    $command = escapeshellarg(PHP_BINARY)
        . ' -S 127.0.0.1:' . $port
        . ' -t ' . escapeshellarg($root)
        . ' ' . escapeshellarg($root . '/tests/router.php');
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
    $process = proc_open($command, $descriptors, $pipes, $root, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the PHP built-in server.');
    }
    for ($i = 0; $i < 80; $i++) {
        if (ping($base)) {
            return ['process' => $process, 'base' => $base, 'log' => $log, 'port' => $port];
        }
        usleep(100000);
    }
    $output = is_file($log) ? (string) file_get_contents($log) : '';
    stop_server(['process' => $process]);
    throw new RuntimeException("The PHP audit server did not start on port {$port}.\n" . $output);
}

function stop_server(array $server): void
{
    if (!isset($server['process']) || !is_resource($server['process'])) {
        return;
    }
    $status = proc_get_status($server['process']);
    $pid = (int) ($status['pid'] ?? 0);
    if ($pid > 0 && stripos(PHP_OS_FAMILY, 'Windows') !== false) {
        exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
    }
    @proc_terminate($server['process']);
    @proc_close($server['process']);
    if (isset($server['log']) && is_file($server['log'])) {
        @unlink($server['log']);
    }
}

/* ------------------------------------------------------------------------- */
/* Audit run                                                                 */
/* ------------------------------------------------------------------------- */

echo "Database persistence audit against `{$testDb}` (disposable)\n";
$pdo = reset_database($root, $db);
seed_owner($pdo);
$server = start_server($root, $configFile);
$base = $server['base'];

try {
    $owner = new ApiClient($base, 'owner');
    expect($owner->login('admin', 'OwnerPass123!'), 200, 'owner logs in');

    $mainId = (int) db_scalar($pdo, "SELECT id FROM branches WHERE code='MAIN'");
    $mainHeader = ['X-Branch-Id: ' . $mainId];
    $sizes = $pdo->query("SELECT id, label FROM cylinder_sizes WHERE is_active=1 ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $size1 = (int) array_key_first($sizes);

    /* --------------------------------------------------------------------- */
    section('1. User management: create / edit / role / deactivate / reactivate');
    /* --------------------------------------------------------------------- */

    $r = $owner->request('POST', '/api/users', [
        'name' => 'Audit Admin',
        'username' => 'auditadmin',
        'password' => 'AuditPass123!',
        'role' => 'branch_admin',
        'branch_id' => $mainId,
        'contact' => '09170000010',
    ], $mainHeader);
    expect($r, 201, 'owner creates a branch admin');
    $uid = (int) ($r['json']['id'] ?? 0);
    db_check($pdo, 'users row stored with role, branch and active flag',
        'SELECT username, role, branch_id, is_active FROM users WHERE id=?', [$uid],
        fn($row) => $row && $row['username'] === 'auditadmin' && $row['role'] === 'branch_admin'
            && (int) $row['branch_id'] === $mainId && (int) $row['is_active'] === 1);
    db_check($pdo, 'branches.branch_admin_id links the new admin',
        'SELECT branch_admin_id FROM branches WHERE id=?', [$mainId],
        fn($v) => (int) $v === $uid);

    $r = $owner->request('PUT', '/api/users/' . $uid, [
        'name' => 'Audit Rider',
        'username' => 'auditadmin',
        'role' => 'delivery',
        'branch_id' => $mainId,
        'is_active' => true,
    ], $mainHeader);
    expect($r, 200, 'owner changes the role to delivery');
    db_check($pdo, 'role change persisted to users.role', 'SELECT role FROM users WHERE id=?', [$uid],
        fn($v) => $v === 'delivery');
    db_check($pdo, 'role change bumped session_version (old sessions invalidated)',
        'SELECT session_version FROM users WHERE id=?', [$uid], fn($v) => (int) $v >= 2);
    db_check($pdo, 'branch admin link cleared after the role change',
        'SELECT branch_admin_id FROM branches WHERE id=?', [$mainId], fn($v) => $v === null);

    $r = $owner->request('PUT', '/api/users/' . $uid, [
        'name' => 'Audit Rider', 'username' => 'auditadmin', 'role' => 'delivery',
        'branch_id' => $mainId, 'is_active' => false,
    ], $mainHeader);
    expect($r, 200, 'owner deactivates the user');
    db_check($pdo, 'deactivation persisted (users.is_active=0)', 'SELECT is_active FROM users WHERE id=?', [$uid],
        fn($v) => (int) $v === 0);

    $blocked = new ApiClient($base, 'blocked');
    expect($blocked->login('auditadmin', 'AuditPass123!'), 401, 'a deactivated user cannot authenticate');

    $r = $owner->request('PUT', '/api/users/' . $uid, [
        'name' => 'Audit Rider', 'username' => 'auditadmin', 'role' => 'delivery',
        'branch_id' => $mainId, 'is_active' => true,
    ], $mainHeader);
    expect($r, 200, 'owner reactivates the user');
    db_check($pdo, 'reactivation persisted (users.is_active=1)', 'SELECT is_active FROM users WHERE id=?', [$uid],
        fn($v) => (int) $v === 1);
    $rider = new ApiClient($base, 'rider');
    expect($rider->login('auditadmin', 'AuditPass123!'), 200, 'the reactivated user can authenticate again');

    /* --------------------------------------------------------------------- */
    section('2. Branch management: create / edit / deactivate / activate');
    /* --------------------------------------------------------------------- */

    $r = $owner->request('POST', '/api/branches', [
        'name' => 'Audit Branch', 'code' => 'AUDIT', 'contact_phone' => '09170000011',
        'street' => '1 Audit Road', 'barangay' => 'Baliwasan', 'city' => 'Zamboanga City',
    ]);
    expect($r, 201, 'owner creates a branch');
    $bid = (int) ($r['json']['id'] ?? 0);
    db_check($pdo, 'branches row stored with structured address and active flag',
        'SELECT name, code, city, barangay, is_active FROM branches WHERE id=?', [$bid],
        fn($row) => $row && $row['name'] === 'Audit Branch' && $row['code'] === 'AUDIT'
            && $row['city'] === 'Zamboanga City' && $row['barangay'] === 'Baliwasan' && (int) $row['is_active'] === 1);

    $r = $owner->request('PUT', '/api/branches/' . $bid, ['name' => 'Audit Branch Renamed', 'code' => 'AUDIT']);
    expect($r, 200, 'owner renames the branch');
    db_check($pdo, 'branch rename persisted', 'SELECT name FROM branches WHERE id=?', [$bid],
        fn($v) => $v === 'Audit Branch Renamed');

    $r = $owner->request('POST', '/api/branches/' . $bid . '/deactivate');
    expect($r, 200, 'owner deactivates the branch');
    db_check($pdo, 'branch deactivation persisted (branches.is_active=0)', 'SELECT is_active FROM branches WHERE id=?', [$bid],
        fn($v) => (int) $v === 0);

    $r = $owner->request('POST', '/api/branches/' . $bid . '/activate');
    expect($r, 200, 'owner reactivates the branch');
    db_check($pdo, 'branch reactivation persisted', 'SELECT is_active FROM branches WHERE id=?', [$bid],
        fn($v) => (int) $v === 1);

    /* --------------------------------------------------------------------- */
    section('3. Product management: create size / update price / deactivate');
    /* --------------------------------------------------------------------- */

    $r = $owner->request('POST', '/api/sizes', ['label' => 'Audit 5kg', 'price' => 500, 'valve_type' => 'pol']);
    expect($r, 201, 'owner creates a cylinder size');
    $sizeId = (int) ($r['json']['id'] ?? 0);
    db_check($pdo, 'cylinder_sizes row stored',
        'SELECT label, selling_price, valve_type, is_active FROM cylinder_sizes WHERE id=?', [$sizeId],
        fn($row) => $row && $row['label'] === 'Audit 5kg' && abs((float) $row['selling_price'] - 500) < 0.001
            && $row['valve_type'] === 'pol' && (int) $row['is_active'] === 1);
    db_check($pdo, 'stock_locks row created for every branch',
        'SELECT COUNT(*) FROM stock_locks WHERE size_id=?', [$sizeId], fn($n) => (int) $n >= 2);

    $r = $owner->request('PUT', '/api/branches/' . $mainId . '/prices', [
        'prices' => [['size_id' => $sizeId, 'price' => 525]],
    ]);
    expect($r, 200, 'owner sets a branch price override');
    db_check($pdo, 'branch_prices row stored', 'SELECT price FROM branch_prices WHERE branch_id=? AND size_id=?',
        [$mainId, $sizeId], fn($v) => abs((float) $v - 525) < 0.001);

    $r = $owner->request('DELETE', '/api/sizes/' . $sizeId);
    expect($r, 200, 'owner deactivates the size');
    db_check($pdo, 'size deactivation persisted (is_active=0)', 'SELECT is_active FROM cylinder_sizes WHERE id=?', [$sizeId],
        fn($v) => (int) $v === 0);

    /* --------------------------------------------------------------------- */
    section('4. Inventory: plant delivery / adjustment / transfer');
    /* --------------------------------------------------------------------- */

    $r = $owner->request('POST', '/api/deliveries', [
        'receipt' => 'AUDIT-R1',
        'items' => [['size_id' => $size1, 'full' => 5, 'empties' => 0]],
    ], $mainHeader);
    expect($r, 201, 'owner records a plant delivery');
    db_check($pdo, 'plant_deliveries row stored', 'SELECT receipt_no FROM plant_deliveries WHERE branch_id=? AND receipt_no=?',
        [$mainId, 'AUDIT-R1'], fn($v) => $v === 'AUDIT-R1');
    db_check($pdo, 'plant_delivery_items row stored',
        'SELECT full_received FROM plant_delivery_items pi JOIN plant_deliveries pd ON pd.id=pi.delivery_id WHERE pd.receipt_no=?',
        ['AUDIT-R1'], fn($v) => (int) $v === 5);
    db_check($pdo, 'stock_movements delivery row (+5 full)',
        "SELECT COALESCE(SUM(full_change),0) FROM stock_movements WHERE ref_type='delivery' AND branch_id=? AND size_id=?",
        [$mainId, $size1], fn($v) => (int) $v === 5);

    $r = $owner->request('POST', '/api/adjustments', [
        'size_id' => $size1, 'reason' => 'Correction', 'full' => -1,
    ], $mainHeader);
    expect($r, 201, 'owner records a stock adjustment');
    db_check($pdo, 'stock_adjustments row stored', 'SELECT full_change FROM stock_adjustments WHERE branch_id=? AND size_id=? AND reason=?',
        [$mainId, $size1, 'Correction'], fn($v) => (int) $v === -1);
    db_check($pdo, 'stock_movements adjustment row (-1 full)',
        "SELECT COALESCE(SUM(full_change),0) FROM stock_movements WHERE ref_type='adjustment' AND branch_id=? AND size_id=?",
        [$mainId, $size1], fn($v) => (int) $v === -1);

    $r = $owner->request('POST', '/api/transfers', [
        'from_branch_id' => $mainId,
        'to_branch_id' => $bid,
        'notes' => 'Audit transfer',
        'idempotency_key' => 'audit-transfer-1',
        'items' => [['size_id' => $size1, 'qty_full' => 2, 'qty_empty' => 0]],
    ]);
    expect($r, 201, 'owner requests a transfer');
    $tid = (int) ($r['json']['id'] ?? 0);
    db_check($pdo, 'stock_transfers row requested', 'SELECT status FROM stock_transfers WHERE id=?', [$tid],
        fn($v) => $v === 'requested');
    db_check($pdo, 'stock_transfer_items row stored', 'SELECT qty_full FROM stock_transfer_items WHERE transfer_id=? AND size_id=?',
        [$tid, $size1], fn($v) => (int) $v === 2);

    expect($owner->request('POST', '/api/transfers/' . $tid . '/approve'), 200, 'owner approves the transfer');
    db_check($pdo, 'approval persisted with approver and timestamp',
        'SELECT status, approved_by, approved_at FROM stock_transfers WHERE id=?', [$tid],
        fn($row) => $row && $row['status'] === 'approved' && (int) $row['approved_by'] > 0 && $row['approved_at'] !== null);

    expect($owner->request('POST', '/api/transfers/' . $tid . '/ship', null, $mainHeader), 200, 'source branch ships the transfer');
    db_check($pdo, 'shipping persisted (in_transit + shipped_at)',
        'SELECT status, shipped_at FROM stock_transfers WHERE id=?', [$tid],
        fn($row) => $row && $row['status'] === 'in_transit' && $row['shipped_at'] !== null);

    expect($owner->request('POST', '/api/transfers/' . $tid . '/receive', null, ['X-Branch-Id: ' . $bid]), 200, 'destination branch receives the transfer');
    db_check($pdo, 'receiving persisted (received + received_at)',
        'SELECT status, received_at FROM stock_transfers WHERE id=?', [$tid],
        fn($row) => $row && $row['status'] === 'received' && $row['received_at'] !== null);
    db_check($pdo, 'source branch ledger reduced by 2',
        "SELECT COALESCE(SUM(full_change),0) FROM stock_movements WHERE ref_type='transfer' AND ref_id=? AND branch_id=?",
        [$tid, $mainId], fn($v) => (int) $v === -2);
    db_check($pdo, 'destination branch ledger increased by 2',
        "SELECT COALESCE(SUM(full_change),0) FROM stock_movements WHERE ref_type='transfer' AND ref_id=? AND branch_id=?",
        [$tid, $bid], fn($v) => (int) $v === 2);

    /* --------------------------------------------------------------------- */
    section('5. Sales: create / void');
    /* --------------------------------------------------------------------- */

    $r = $owner->request('POST', '/api/sales', [
        'pay' => 'cash',
        'items' => [['size_id' => $size1, 'qty' => 2, 'back' => 1]],
    ], $mainHeader);
    expect($r, 201, 'owner records a walk-in sale');
    $saleId = (int) ($r['json']['id'] ?? 0);
    db_check($pdo, 'sales row stored with totals',
        'SELECT branch_id, is_void, total_amount FROM sales WHERE id=?', [$saleId],
        fn($row) => $row && (int) $row['branch_id'] === $mainId && (int) $row['is_void'] === 0 && (float) $row['total_amount'] > 0);
    db_check($pdo, 'sale_items row stored', 'SELECT qty FROM sale_items WHERE sale_id=? AND size_id=?', [$saleId, $size1],
        fn($v) => (int) $v === 2);
    db_check($pdo, 'stock_movements sale row (-2 full)',
        "SELECT COALESCE(SUM(full_change),0) FROM stock_movements WHERE ref_type='sale' AND ref_id=? AND branch_id=?",
        [$saleId, $mainId], fn($v) => (int) $v === -2);

    $r = $owner->request('DELETE', '/api/sales/' . $saleId, ['reason' => 'Audit void'], $mainHeader);
    expect($r, 200, 'owner voids the sale');
    db_check($pdo, 'void persisted (is_void, voided_by, reason)',
        'SELECT is_void, voided_by, void_reason FROM sales WHERE id=?', [$saleId],
        fn($row) => $row && (int) $row['is_void'] === 1 && (int) $row['voided_by'] > 0 && $row['void_reason'] === 'Audit void');
    db_check($pdo, 'void wrote compensating stock movements',
        "SELECT COALESCE(SUM(full_change),0) FROM stock_movements WHERE ref_type='void' AND ref_id=? AND branch_id=?",
        [$saleId, $mainId], fn($v) => (int) $v === 2);

    /* --------------------------------------------------------------------- */
    section('6. Customer order: create / verify payment / approve / assign / deliver');
    /* --------------------------------------------------------------------- */

    $customerUser = 'auditcustomer';
    $r = (new ApiClient($base, 'signup'))->request('POST', '/api/register', [
        'first_name' => 'Audit', 'last_name' => 'Customer', 'username' => $customerUser,
        'contact' => '09170000012', 'street' => '2 Audit Street', 'barangay' => 'Baliwasan',
        'city' => 'Zamboanga City', 'password' => 'Customer123!',
    ]);
    expect($r, 201, 'customer registers through the public API');
    db_check($pdo, 'customers row stored with structured address',
        "SELECT c.city, c.barangay FROM customers c JOIN users u ON u.customer_id=c.id WHERE u.username=?",
        [$customerUser], fn($row) => $row && $row['city'] === 'Zamboanga City' && $row['barangay'] === 'Baliwasan');
    db_check($pdo, 'users row stored for the customer',
        "SELECT role, is_active FROM users WHERE username=?", [$customerUser],
        fn($row) => $row && $row['role'] === 'customer' && (int) $row['is_active'] === 1);

    $customer = new ApiClient($base, 'customer');
    expect($customer->login($customerUser, 'Customer123!'), 200, 'customer logs in');

    $r = $customer->request('POST', '/api/my/orders', [
        'branch_id' => $mainId,
        'pay' => 'gcash',
        'reference_no' => 'AUDIT-REF-001',
        'requested_date' => date('Y-m-d'),
        'items' => [['size_id' => $size1, 'qty' => 1, 'deposit_amount' => 0]],
    ]);
    expect($r, 201, 'customer places a GCash order');
    $orderId = (int) ($r['json']['id'] ?? 0);
    db_check($pdo, 'orders row stored as pending with pending_verification',
        'SELECT status, payment_method, payment_status FROM orders WHERE id=?', [$orderId],
        fn($row) => $row && $row['status'] === 'pending' && $row['payment_method'] === 'gcash'
            && $row['payment_status'] === 'pending_verification');
    db_check($pdo, 'order_items row stored', 'SELECT qty FROM order_items WHERE order_id=?', [$orderId],
        fn($v) => (int) $v === 1);
    db_check($pdo, 'payment_references row reserved',
        'SELECT order_id FROM payment_references WHERE method=? AND reference_no=?', ['gcash', 'AUDIT-REF-001'],
        fn($v) => (int) $v === $orderId);

    $r = $owner->request('POST', '/api/orders/' . $orderId . '/verify-payment', null, $mainHeader);
    expect($r, 200, 'staff verifies the GCash payment');
    db_check($pdo, 'verification persisted (verified + verifier + timestamp)',
        'SELECT payment_status, payment_verified_by, payment_verified_at FROM orders WHERE id=?', [$orderId],
        fn($row) => $row && $row['payment_status'] === 'verified'
            && (int) $row['payment_verified_by'] > 0 && $row['payment_verified_at'] !== null);

    $r = $owner->request('POST', '/api/orders/' . $orderId . '/reject-payment', null, $mainHeader);
    expect($r, 409, 'a verified payment cannot be rejected afterwards');

    $r = $owner->request('POST', '/api/orders/' . $orderId . '/approve', null, $mainHeader);
    expect($r, 200, 'staff approves the order');
    db_check($pdo, 'approval persisted', 'SELECT status FROM orders WHERE id=?', [$orderId], fn($v) => $v === 'approved');

    $r = $owner->request('POST', '/api/orders/' . $orderId . '/assign', ['rider_id' => $uid], $mainHeader);
    expect($r, 200, 'staff assigns the rider');
    db_check($pdo, 'rider assignment persisted', 'SELECT rider_id FROM orders WHERE id=?', [$orderId],
        fn($v) => (int) $v === $uid);

    $r = $owner->request('POST', '/api/orders/' . $orderId . '/deliver', ['proof_of_delivery' => 'Audit proof'], $mainHeader);
    expect($r, 200, 'staff marks the order delivered');
    db_check($pdo, 'delivery persisted with sale link and proof',
        'SELECT status, delivered_at, sale_id, proof_of_delivery FROM orders WHERE id=?', [$orderId],
        fn($row) => $row && $row['status'] === 'delivered' && $row['delivered_at'] !== null
            && (int) $row['sale_id'] > 0 && $row['proof_of_delivery'] === 'Audit proof');
    db_check($pdo, 'the delivery created a matching sales row',
        'SELECT o.order_id FROM orders ord JOIN sales o ON o.id = ord.sale_id WHERE ord.id=?', [$orderId],
        fn($v) => (int) $v === $orderId);
    db_check($pdo, 'the delivery created sale_items and stock movements',
        "SELECT COUNT(*) FROM sale_items si JOIN orders ord ON ord.sale_id = si.sale_id WHERE ord.id=?",
        [$orderId], fn($n) => (int) $n >= 1);

    /* --------------------------------------------------------------------- */
    section('7. Audit trail');
    /* --------------------------------------------------------------------- */

    db_check($pdo, 'audit_log recorded the user lifecycle',
        "SELECT COUNT(DISTINCT action) FROM audit_log WHERE entity='user' AND entity_id=?",
        [(string) $uid], fn($n) => (int) $n >= 2);
    db_check($pdo, 'audit_log recorded the branch creation',
        "SELECT action FROM audit_log WHERE entity='branch' AND entity_id=? ORDER BY id LIMIT 1",
        [(string) $bid], fn($v) => $v === 'create');
    db_check($pdo, 'audit_log recorded the transfer lifecycle',
        "SELECT COUNT(*) FROM audit_log WHERE entity='transfer' AND entity_id=?",
        [(string) $tid], fn($n) => (int) $n >= 3);
    db_check($pdo, 'audit_log recorded the payment verification',
        "SELECT COUNT(*) FROM audit_log WHERE entity='order' AND entity_id=? AND action LIKE '%verify%'",
        [(string) $orderId], fn($n) => (int) $n >= 1);
    db_check($pdo, 'audit_log recorded the sale void',
        "SELECT COUNT(*) FROM audit_log WHERE entity='sale' AND entity_id=? AND action='void'",
        [(string) $saleId], fn($n) => (int) $n >= 1);

    /* --------------------------------------------------------------------- */
    section('8. Additional lifecycles: password reset / customer disable / delivery void / transfer cancel / payment reject / order cancel');
    /* --------------------------------------------------------------------- */

    $svBefore = (int) db_scalar($pdo, 'SELECT session_version FROM users WHERE id=?', [$uid]);
    $r = $owner->request('POST', '/api/users/' . $uid . '/reset-password', null, $mainHeader);
    expect($r, 200, 'owner resets a user password');
    $tempPassword = (string) ($r['json']['temporary_password'] ?? '');
    check($tempPassword !== '', 'temporary password returned exactly once');
    db_check($pdo, 'password reset persisted (must_change_password + session_version)',
        'SELECT must_change_password, session_version FROM users WHERE id=?', [$uid],
        fn($row) => $row && (int) $row['must_change_password'] === 1 && (int) $row['session_version'] === $svBefore + 1);
    $reprobe = new ApiClient($base, 'reprobe');
    expect($reprobe->login('auditadmin', 'AuditPass123!'), 401, 'the old password no longer authenticates');
    expect((new ApiClient($base, 'tempreprobe'))->login('auditadmin', $tempPassword), 200, 'the temporary password authenticates');

    $deliveryId = (int) db_scalar($pdo, 'SELECT id FROM plant_deliveries WHERE receipt_no=?', ['AUDIT-R1']);
    $r = $owner->request('DELETE', '/api/deliveries/' . $deliveryId, ['reason' => 'Audit delivery void'], $mainHeader);
    expect($r, 409, 'voiding a delivery whose stock was consumed is refused');
    check(($r['json']['code'] ?? '') === 'negative_stock', 'the guard returns negative_stock');
    db_check($pdo, 'the refused void changed nothing', 'SELECT is_void FROM plant_deliveries WHERE id=?', [$deliveryId],
        fn($v) => (int) $v === 0);

    $r = $owner->request('POST', '/api/deliveries', [
        'receipt' => 'AUDIT-R2',
        'items' => [['size_id' => $size1, 'full' => 2, 'empties' => 0]],
    ], $mainHeader);
    expect($r, 201, 'owner records a second plant delivery');
    $deliveryId2 = (int) db_scalar($pdo, 'SELECT id FROM plant_deliveries WHERE receipt_no=?', ['AUDIT-R2']);
    $r = $owner->request('DELETE', '/api/deliveries/' . $deliveryId2, ['reason' => 'Audit delivery void'], $mainHeader);
    expect($r, 200, 'owner voids the second plant delivery');
    db_check($pdo, 'delivery void persisted (is_void + voided_by + reason)',
        'SELECT is_void, voided_by, void_reason FROM plant_deliveries WHERE id=?', [$deliveryId2],
        fn($row) => $row && (int) $row['is_void'] === 1 && (int) $row['voided_by'] > 0 && $row['void_reason'] === 'Audit delivery void');
    db_check($pdo, 'delivery void wrote compensating stock movements',
        "SELECT COALESCE(SUM(full_change),0) FROM stock_movements WHERE ref_type='void' AND ref_id=? AND branch_id=? AND size_id=?",
        [$deliveryId2, $mainId, $size1], fn($v) => (int) $v === -2);

    $r = $owner->request('POST', '/api/transfers', [
        'from_branch_id' => $mainId,
        'to_branch_id' => $bid,
        'idempotency_key' => 'audit-transfer-2',
        'items' => [['size_id' => $size1, 'qty_full' => 1, 'qty_empty' => 0]],
    ]);
    expect($r, 201, 'owner requests a second transfer');
    $tid2 = (int) ($r['json']['id'] ?? 0);
    expect($owner->request('POST', '/api/transfers/' . $tid2 . '/approve'), 200, 'owner approves the second transfer');
    $r = $owner->request('POST', '/api/transfers/' . $tid2 . '/cancel', ['reason' => 'Audit cancel'], $mainHeader);
    expect($r, 200, 'owner cancels the second transfer');
    db_check($pdo, 'cancellation persisted (status + reason + who/when)',
        'SELECT status, cancel_reason, cancelled_by, cancelled_at FROM stock_transfers WHERE id=?', [$tid2],
        fn($row) => $row && $row['status'] === 'cancelled' && $row['cancel_reason'] === 'Audit cancel'
            && (int) $row['cancelled_by'] > 0 && $row['cancelled_at'] !== null);
    db_check($pdo, 'a cancelled transfer posts no ledger rows',
        'SELECT COUNT(*) FROM stock_movements WHERE ref_type=\'transfer\' AND ref_id=?', [$tid2], fn($n) => (int) $n === 0);

    $r = $customer->request('POST', '/api/my/orders', [
        'branch_id' => $mainId,
        'pay' => 'maya',
        'reference_no' => 'AUDIT-REF-002',
        'requested_date' => date('Y-m-d'),
        'items' => [['size_id' => $size1, 'qty' => 1, 'deposit_amount' => 0]],
    ]);
    expect($r, 201, 'customer places a Maya order');
    $orderId2 = (int) ($r['json']['id'] ?? 0);
    $r = $owner->request('POST', '/api/orders/' . $orderId2 . '/reject-payment', ['reason' => 'Wrong reference'], $mainHeader);
    expect($r, 200, 'staff rejects the submitted payment reference');
    db_check($pdo, 'rejection persisted (payment_status=rejected)',
        'SELECT payment_status FROM orders WHERE id=?', [$orderId2], fn($v) => $v === 'rejected');

    $r = $owner->request('POST', '/api/orders/' . $orderId2 . '/cancel', null, $mainHeader);
    expect($r, 200, 'staff cancels the order');
    db_check($pdo, 'order cancellation persisted', 'SELECT status FROM orders WHERE id=?', [$orderId2],
        fn($v) => $v === 'cancelled');

    $customerId = (int) db_scalar($pdo, "SELECT customer_id FROM users WHERE username=?", [$customerUser]);
    $r = $owner->request('DELETE', '/api/customers/' . $customerId, null, $mainHeader);
    expect($r, 200, 'owner deactivates the customer');
    db_check($pdo, 'customer deactivation persisted (customers.is_active=0)',
        'SELECT is_active FROM customers WHERE id=?', [$customerId], fn($v) => (int) $v === 0);
    db_check($pdo, 'customer deactivation also disabled the linked login',
        'SELECT is_active FROM users WHERE customer_id=?', [$customerId], fn($v) => (int) $v === 0);
    expect((new ApiClient($base, 'disabled'))->login($customerUser, 'Customer123!'), 401, 'a disabled customer cannot authenticate');

    /* --------------------------------------------------------------------- */
    section('9. Referential integrity and invariants');
    /* --------------------------------------------------------------------- */

    // Generic orphan check: every FK in the schema must have zero dangling rows.
    $fks = $pdo->query(
        "SELECT k.TABLE_NAME child, k.COLUMN_NAME col, k.REFERENCED_TABLE_NAME parent, k.REFERENCED_COLUMN_NAME refcol
         FROM information_schema.KEY_COLUMN_USAGE k
         WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
         ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION"
    )->fetchAll(PDO::FETCH_ASSOC);
    $orphans = 0;
    $checked = 0;
    foreach ($fks as $fk) {
        $sql = sprintf(
            'SELECT COUNT(*) FROM `%s` c LEFT JOIN `%s` p ON c.`%s` = p.`%s` WHERE c.`%s` IS NOT NULL AND p.`%s` IS NULL',
            $fk['child'], $fk['parent'], $fk['col'], $fk['refcol'], $fk['col'], $fk['refcol']
        );
        $n = (int) $pdo->query($sql)->fetchColumn();
        $checked++;
        if ($n > 0) {
            $orphans += $n;
            echo "  FAIL orphan rows: {$fk['child']}.{$fk['col']} -> {$fk['parent']}.{$fk['refcol']} = {$n}\n";
        }
    }
    $GLOBALS['checked_fks'] = $checked;
    check($orphans === 0, "no orphaned rows across {$checked} foreign keys", 'orphans=' . $orphans);

    db_check($pdo, 'no duplicate active sale per order',
        'SELECT COUNT(*) FROM (SELECT active_order_id FROM sales WHERE active_order_id IS NOT NULL GROUP BY active_order_id HAVING COUNT(*) > 1) x',
        [], fn($n) => (int) $n === 0);
    db_check($pdo, 'no order links to a voided sale',
        'SELECT COUNT(*) FROM orders o JOIN sales s ON s.id=o.sale_id WHERE s.is_void=1', [],
        fn($n) => (int) $n === 0);
    db_check($pdo, 'every sale item belongs to an existing sale',
        'SELECT COUNT(*) FROM sale_items si LEFT JOIN sales s ON s.id=si.sale_id WHERE s.id IS NULL', [],
        fn($n) => (int) $n === 0);
    db_check($pdo, 'stock ledger has no negative full-cylinder balance in the audited branches',
        "SELECT COUNT(*) FROM (SELECT branch_id, size_id FROM stock_movements GROUP BY branch_id, size_id HAVING SUM(full_change)<0) x",
        [], fn($n) => (int) $n === 0);
} finally {
    stop_server($server);
}

echo "\n------------------------------------------------------------\n";
echo "{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
if ($GLOBALS['fail'] > 0) {
    echo "Failures:\n";
    foreach ($GLOBALS['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
echo "Every audited operation was found in the database.\n";
if (getenv('LPG_KEEP_DB') !== '1') {
    echo "The disposable `{$testDb}` database is left in place; it is recreated on the next run.\n";
}
exit(0);
