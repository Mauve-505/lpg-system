<?php
declare(strict_types=1);

/** An expected API error. The central dispatcher turns this into JSON. */
class ApiException extends RuntimeException
{
    public int $status;
    public string $errorCode;
    public array $extra;

    public function __construct(string $message, int $status = 400, string $errorCode = 'bad_request', array $extra = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->extra = $extra;
    }
}

function json_response($data, int $status = 200, array $headers = []): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('Pragma: no-cache');
        foreach ($headers as $k => $v) {
            header($k . ': ' . $v);
        }
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function ok($data = ['ok' => 1], int $status = 200): void
{
    json_response($data, $status);
}

function fail(string $message, int $status = 400, string $code = 'bad_request', array $extra = []): void
{
    throw new ApiException($message, $status, $code, $extra);
}

function now_iso(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
}

function today(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d');
}

function client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $trusted = config('security.trusted_proxies', []);
    // Never trust X-Forwarded-For unless the direct peer is a trusted proxy.
    if (is_array($trusted) && $trusted !== [] && ip_matches_list($remote, $trusted)) {
        $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        // Walk right-to-left: the rightmost hop is the one closest to us.
        foreach (array_reverse(array_map('trim', explode(',', $xff))) as $candidate) {
            if ($candidate === '' || !filter_var($candidate, FILTER_VALIDATE_IP)) {
                continue;
            }
            if (ip_matches_list($candidate, $trusted)) {
                continue;
            }
            return substr($candidate, 0, 45);
        }
    }
    return substr($remote, 0, 45);
}

/** Internal helper: exact IP or IPv4/IPv6 CIDR membership (inet_pton bits). */
function ip_matches_list(string $ip, array $entries): bool
{
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    $bits = strlen($packed) * 8;
    foreach ($entries as $entry) {
        if (!is_string($entry)) {
            continue;
        }
        $entry = trim($entry);
        if ($entry === '') {
            continue;
        }
        $prefix = $bits;
        if (strpos($entry, '/') !== false) {
            [$entry, $prefixRaw] = explode('/', $entry, 2);
            if (!ctype_digit($prefixRaw)) {
                continue;
            }
            $prefix = (int) $prefixRaw;
        }
        $network = @inet_pton($entry);
        if ($network === false || strlen($network) !== strlen($packed) || $prefix < 0 || $prefix > $bits) {
            continue;
        }
        $fullBytes = intdiv($prefix, 8);
        if ($fullBytes > 0 && strcmp(substr($packed, 0, $fullBytes), substr($network, 0, $fullBytes)) !== 0) {
            continue;
        }
        $remainder = $prefix % 8;
        if ($remainder > 0) {
            $mask = (0xFF00 >> $remainder) & 0xFF;
            if ((ord($packed[$fullBytes]) & $mask) !== (ord($network[$fullBytes]) & $mask)) {
                continue;
            }
        }
        return true;
    }
    return false;
}

function read_json_body(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $max = (int) config('security.max_body_bytes', 1048576);
    $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > $max) {
        fail('Request body is too large.', 413, 'payload_too_large');
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        $cached = [];
        return $cached;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail('Request body must be valid JSON.', 400, 'invalid_json');
    }
    $cached = $data;
    return $cached;
}

function body_value(string $key, $default = null)
{
    $body = read_json_body();
    return array_key_exists($key, $body) ? $body[$key] : $default;
}

function input_str(string $key, string $label, int $min = 1, int $max = 200, bool $required = true, ?string $pattern = null): string
{
    $value = body_value($key);
    if ($value === null || $value === '') {
        if ($required) {
            fail($label . ' is required.', 422, 'validation_error', ['field' => $key]);
        }
        return '';
    }
    if (!is_string($value) && !is_numeric($value)) {
        fail($label . ' must be text.', 422, 'validation_error', ['field' => $key]);
    }
    $value = trim((string) $value);
    if (strpos($value, "\0") !== false) {
        fail($label . ' contains an invalid character.', 422, 'validation_error', ['field' => $key]);
    }
    $length = mb_strlen($value);
    if ($length < $min) {
        fail($label . ' is too short.', 422, 'validation_error', ['field' => $key]);
    }
    if ($length > $max) {
        fail($label . ' is too long (maximum ' . $max . ' characters).', 422, 'validation_error', ['field' => $key]);
    }
    if ($pattern !== null && !preg_match($pattern, $value)) {
        fail($label . ' has an invalid format.', 422, 'validation_error', ['field' => $key]);
    }
    return $value;
}

function input_int(string $key, string $label, ?int $min = null, ?int $max = null, bool $required = true): ?int
{
    $value = body_value($key);
    if ($value === null || $value === '') {
        if ($required) {
            fail($label . ' is required.', 422, 'validation_error', ['field' => $key]);
        }
        return null;
    }
    if (is_bool($value) || !is_numeric($value)) {
        fail($label . ' must be a whole number.', 422, 'validation_error', ['field' => $key]);
    }
    $n = (float) $value;
    if (floor($n) !== $n) {
        fail($label . ' must be a whole number.', 422, 'validation_error', ['field' => $key]);
    }
    $n = (int) $n;
    if ($min !== null && $n < $min) {
        fail($label . ' must be at least ' . $min . '.', 422, 'validation_error', ['field' => $key]);
    }
    if ($max !== null && $n > $max) {
        fail($label . ' must be at most ' . $max . '.', 422, 'validation_error', ['field' => $key]);
    }
    return $n;
}

function input_decimal(string $key, string $label, float $min = 0, ?float $max = null, bool $required = true): ?float
{
    $value = body_value($key);
    if ($value === null || $value === '') {
        if ($required) {
            fail($label . ' is required.', 422, 'validation_error', ['field' => $key]);
        }
        return null;
    }
    if (is_bool($value) || !is_numeric($value)) {
        fail($label . ' must be a number.', 422, 'validation_error', ['field' => $key]);
    }
    $n = round((float) $value, 2);
    if (!is_finite($n) || $n < $min) {
        fail($label . ' must be at least ' . number_format($min, 2) . '.', 422, 'validation_error', ['field' => $key]);
    }
    if ($max !== null && $n > $max) {
        fail($label . ' is too large.', 422, 'validation_error', ['field' => $key]);
    }
    return $n;
}

function input_date(string $key, string $label, bool $required = true): ?string
{
    $value = body_value($key);
    if ($value === null || $value === '') {
        if ($required) {
            fail($label . ' is required.', 422, 'validation_error', ['field' => $key]);
        }
        return null;
    }
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        fail($label . ' must use YYYY-MM-DD.', 422, 'validation_error', ['field' => $key]);
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$d || $d->format('Y-m-d') !== $value) {
        fail($label . ' is not a valid date.', 422, 'validation_error', ['field' => $key]);
    }
    return $value;
}

function input_enum(string $key, string $label, array $allowed, bool $required = true): ?string
{
    $value = body_value($key);
    if ($value === null || $value === '') {
        if ($required) {
            fail($label . ' is required.', 422, 'validation_error', ['field' => $key]);
        }
        return null;
    }
    if (!is_string($value) || !in_array($value, $allowed, true)) {
        fail($label . ' must be one of: ' . implode(', ', $allowed) . '.', 422, 'validation_error', ['field' => $key]);
    }
    return $value;
}

function input_bool(string $key, bool $default = false): bool
{
    $value = body_value($key);
    if ($value === null) {
        return $default;
    }
    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

function query_str(string $key, int $max = 100, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    if (!is_string($v)) {
        return $default;
    }
    $v = trim($v);
    return mb_substr($v, 0, $max);
}

function query_int(string $key, ?int $default = null, ?int $min = null, ?int $max = null): ?int
{
    if (!isset($_GET[$key]) || $_GET[$key] === '') {
        return $default;
    }
    if (!is_numeric($_GET[$key])) {
        fail('Invalid ' . $key . ' parameter.', 422, 'validation_error', ['field' => $key]);
    }
    $n = (int) $_GET[$key];
    if ($min !== null && $n < $min) {
        $n = $min;
    }
    if ($max !== null && $n > $max) {
        $n = $max;
    }
    return $n;
}

function pagination(): array
{
    $page = query_int('page', 1, 1) ?? 1;
    $per = query_int('per_page', 50, 1, 100) ?? 50;
    $q = query_str('q', 100);
    return ['page' => $page, 'per' => $per, 'offset' => ($page - 1) * $per, 'q' => $q];
}

function paginate_headers(int $total, int $page, int $per): void
{
    header('X-Total-Count: ' . $total);
    header('X-Page: ' . $page);
    header('X-Per-Page: ' . $per);
    header('X-Total-Pages: ' . max(1, (int) ceil($total / max(1, $per))));
}

/** Bind LIMIT/OFFSET safely as integers with native prepares. */
function bind_page(PDOStatement $st, array $params, int $limit, int $offset): void
{
    $i = 1;
    foreach ($params as $p) {
        $st->bindValue($i++, $p);
    }
    $st->bindValue($i++, $limit, PDO::PARAM_INT);
    $st->bindValue($i, $offset, PDO::PARAM_INT);
}

/** Neutralise spreadsheet formula injection in exported cells. */
function csv_safe_cell($value): string
{
    $s = $value === null ? '' : (string) $value;
    if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) {
        return "'" . $s;
    }
    return $s;
}

function csv_download(string $filename, array $headers, array $rows): void
{
    if (!headers_sent()) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
        header('Cache-Control: no-store');
    }
    $out = fopen('php://output', 'w');
    // Excel BOM so UTF-8 names render correctly.
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('csv_safe_cell', $headers));
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_safe_cell', $r));
    }
    fclose($out);
    exit;
}

/**
 * Insert one audit event. Shared by audit() and the replay tool so a spooled
 * event is written exactly like a live one.
 */
function audit_insert(array $event): void
{
    q(
        'INSERT INTO audit_log (user_id, branch_id, action, entity, entity_id, old_values, new_values, ip)
         VALUES (?,?,?,?,?,?,?,?)',
        [
            $event['user_id'] ?? null,
            $event['branch_id'] ?? null,
            (string) $event['action'],
            (string) $event['entity'],
            $event['entity_id'] ?? null,
            ($event['old_values'] ?? null) === null ? null : json_encode($event['old_values'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ($event['new_values'] ?? null) === null ? null : json_encode($event['new_values'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            $event['ip'] ?? null,
        ]
    );
}

/** Durable spool for audit events that could not be written immediately. */
function audit_spool_path(): string
{
    $configured = (string) config('audit.spool_path', '');
    return $configured !== ''
        ? $configured
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'audit-spool.jsonl';
}

function audit_spool_append(array $record): bool
{
    $path = audit_spool_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return false;
    }
    $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return $line !== false && @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
}

function audit(?array $user, string $action, string $entity, $entityId, ?array $old, ?array $new, ?int $branchId = null): void
{
    $event = [
        'user_id' => $user['id'] ?? null,
        'branch_id' => $branchId,
        'action' => $action,
        'entity' => $entity,
        'entity_id' => $entityId === null ? null : (string) $entityId,
        'old_values' => $old,
        'new_values' => $new,
        'ip' => client_ip(),
    ];
    try {
        audit_insert($event);
    } catch (Throwable $e) {
        // Audit writes happen after the business transaction commits, so a
        // failure here must not turn a successful sale into an HTTP 500. The
        // event is appended to a durable spool instead of being lost; run
        // `php api/audit-replay.php` to insert spooled events later.
        $spooled = audit_spool_append(['event' => $event, 'failed_at' => now_iso(), 'error' => $e->getMessage()]);
        error_log('Audit log write failed (' . ($spooled ? 'spooled for replay' : 'SPOOL FAILED, event lost') . '): ' . $e->getMessage());
    }
}

/** Cylinders still with a customer. Empties are not credit and remain tracked. */
function customer_empties_owed(int $customerId, ?int $branchId = null): int
{
    $params = [$customerId];
    $where = '';
    if ($branchId !== null) {
        $where = ' AND s.branch_id=?';
        $params[] = $branchId;
    }
    return (int) val(
        "SELECT COALESCE(SUM(i.qty - i.empties_received),0)
         FROM sales s JOIN sale_items i ON i.sale_id=s.id
         WHERE s.customer_id=? AND s.is_void=0{$where}",
        $params,
        0
    );
}

/** Validate the prepaid payment method and its staff-verifiable reference. */
function payment_input(): array
{
    $method = input_enum('pay', 'Payment method', ['cash', 'gcash', 'maya']);
    $reference = null;
    if ($method !== 'cash') {
        $reference = input_str(
            'reference_no',
            'Reference number',
            4,
            80,
            true,
            '/^[A-Za-z0-9][A-Za-z0-9._:-]*$/'
        );
    }
    return [$method, $reference];
}

/** Clear error code used by approve/deliver when a transfer is not verified. */
function require_verified_payment(array $row): void
{
    if (!in_array($row['payment_method'] ?? 'cash', ['gcash', 'maya'], true)) {
        return;
    }
    if (($row['payment_status'] ?? 'unpaid') !== 'verified') {
        fail('This payment must be verified before the order can proceed.', 409, 'payment_not_verified', [
            'payment_status' => $row['payment_status'] ?? 'unpaid',
        ]);
    }
}

/**
 * Reserve a GCash/Maya reference exclusively. The unique key spans orders and
 * sales, so a reference cannot be recycled across either resource.
 */
function reserve_payment_reference(string $method, ?string $reference, ?int $orderId = null, ?int $saleId = null): void
{
    if (!in_array($method, ['gcash', 'maya'], true) || $reference === null || $reference === '') {
        return;
    }
    try {
        q(
            'INSERT INTO payment_references (method, reference_no, order_id, sale_id) VALUES (?,?,?,?)',
            [$method, $reference, $orderId, $saleId]
        );
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            fail('That reference number has already been used.', 409, 'duplicate_reference', ['field' => 'reference_no']);
        }
        throw $e;
    }
}

/** Replace the reference attached to an order after a staff rejection. */
function replace_order_payment_reference(int $orderId, string $method, ?string $reference): void
{
    q('DELETE FROM payment_references WHERE order_id=?', [$orderId]);
    reserve_payment_reference($method, $reference, $orderId, null);
}

function stock_balances(int $branchId, array $sizeIds): array
{
    if (!$sizeIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($sizeIds), '?'));
    $params = array_merge([$branchId], array_values($sizeIds));
    $rows = rows(
        "SELECT size_id, COALESCE(SUM(full_change),0) full_qty,
                COALESCE(SUM(empty_change),0) empty_qty,
                COALESCE(SUM(out_change),0) out_qty
         FROM stock_movements
         WHERE branch_id=? AND size_id IN ($in)
         GROUP BY size_id",
        $params
    );
    $out = [];
    foreach ($sizeIds as $id) {
        $out[(int) $id] = ['full_qty' => 0, 'empty_qty' => 0, 'out_qty' => 0];
    }
    foreach ($rows as $r) {
        $out[(int) $r['size_id']] = [
            'full_qty' => (int) $r['full_qty'],
            'empty_qty' => (int) $r['empty_qty'],
            'out_qty' => (int) $r['out_qty'],
        ];
    }
    return $out;
}

/**
 * Lock the branch+size stock rows for the rest of the transaction.
 * MUST be called inside tx(). This is the overselling guard.
 */
function lock_stock(int $branchId, array $sizeIds): void
{
    $sizeIds = array_values(array_unique(array_map('intval', $sizeIds)));
    if (!$sizeIds) {
        return;
    }
    $in = implode(',', array_fill(0, count($sizeIds), '?'));
    // Make sure the lock rows exist (branch creation also seeds them).
    $ins = db()->prepare("INSERT IGNORE INTO stock_locks (branch_id, size_id) SELECT ?, id FROM cylinder_sizes WHERE id IN ($in)");
    $ins->execute(array_merge([$branchId], $sizeIds));
    $st = db()->prepare("SELECT branch_id, size_id FROM stock_locks WHERE branch_id=? AND size_id IN ($in) FOR UPDATE");
    $st->execute(array_merge([$branchId], $sizeIds));
    $st->fetchAll();
}

/** Throw if applying these changes would make any stock bucket negative. */
function assert_stock_after(int $branchId, int $sizeId, int $dFull, int $dEmpty, int $dOut): array
{
    $cur = stock_balances($branchId, [$sizeId])[$sizeId];
    $next = [
        'full_qty' => $cur['full_qty'] + $dFull,
        'empty_qty' => $cur['empty_qty'] + $dEmpty,
        'out_qty' => $cur['out_qty'] + $dOut,
    ];
    foreach ($next as $k => $v) {
        if ($v < 0) {
            $label = $k === 'full_qty' ? 'full cylinders' : ($k === 'empty_qty' ? 'empty cylinders' : 'cylinders with customers');
            fail('This would make ' . $label . ' negative in this branch.', 409, 'negative_stock');
        }
    }
    return $next;
}

function movement(int $branchId, string $date, int $sizeId, string $refType, int $refId, int $dFull, int $dEmpty, int $dOut, ?int $userId, ?string $note = null): void
{
    q(
        'INSERT INTO stock_movements (branch_id, move_date, size_id, ref_type, ref_id, full_change, empty_change, out_change, created_by, note)
         VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$branchId, $date, $sizeId, $refType, $refId, $dFull, $dEmpty, $dOut, $userId, $note]
    );
}

function resolve_price(int $branchId, int $sizeId): float
{
    $p = row('SELECT price FROM branch_prices WHERE branch_id=? AND size_id=?', [$branchId, $sizeId]);
    if ($p !== null) {
        return (float) $p['price'];
    }
    return (float) val('SELECT selling_price FROM cylinder_sizes WHERE id=? AND is_active=1', [$sizeId], 0);
}

function size_label(int $sizeId): string
{
    return (string) val('SELECT label FROM cylinder_sizes WHERE id=?', [$sizeId], '');
}

function doc_no(string $prefix, string $date, int $id): string
{
    return $prefix . '-' . str_replace('-', '', $date) . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

function branch_exists(int $id): bool
{
    return (bool) val('SELECT id FROM branches WHERE id=?', [$id]);
}

function branch_row(int $id): ?array
{
    return row('SELECT * FROM branches WHERE id=?', [$id]);
}

function require_active_branch(int $id): array
{
    $b = branch_row($id);
    if (!$b) {
        fail('Branch not found.', 404, 'not_found');
    }
    if ((int) $b['is_active'] !== 1) {
        fail('Branch is inactive. Choose an active branch.', 409, 'branch_inactive');
    }
    return $b;
}

function branch_has_open_work(int $branchId): array
{
    $openOrders = (int) val("SELECT COUNT(*) FROM orders WHERE branch_id=? AND status IN ('pending','approved')", [$branchId], 0);
    $stmt = db()->prepare(
        "SELECT size_id, COALESCE(SUM(full_change),0) full_qty, COALESCE(SUM(empty_change),0) empty_qty,
                COALESCE(SUM(out_change),0) out_qty
         FROM stock_movements WHERE branch_id=? GROUP BY size_id
         HAVING full_qty<>0 OR empty_qty<>0 OR out_qty<>0"
    );
    $stmt->execute([$branchId]);
    $stock = $stmt->fetchAll();
    $openTransfers = (int) val(
        "SELECT COUNT(*) FROM stock_transfers
         WHERE (from_branch_id=? OR to_branch_id=?) AND status IN ('requested','approved','in_transit')",
        [$branchId, $branchId],
        0
    );
    return ['open_orders' => $openOrders, 'stock' => $stock, 'open_transfers' => $openTransfers];
}

function to_int($v): int
{
    return (int) round((float) $v);
}

function money($v): float
{
    return round((float) $v, 2);
}

/* ------------------------------------------------------------------------- */
/* Structured names and addresses                                            */
/* ------------------------------------------------------------------------- */

function address_catalog_raw(): array
{
    static $raw = null;
    if ($raw === null) {
        $raw = require __DIR__ . '/data/addresses.php';
    }
    return $raw;
}

/** @return array<string,array> city name => city row */
function address_catalog(): array
{
    static $byCity = null;
    if ($byCity !== null) {
        return $byCity;
    }
    $byCity = [];
    foreach (address_catalog_raw()['cities'] as $city) {
        $byCity[$city['name']] = $city;
    }
    return $byCity;
}

function address_regions(): array
{
    return address_catalog_raw()['regions'];
}

function address_provinces(): array
{
    return address_catalog_raw()['provinces'];
}

function address_find_city(?string $name): ?array
{
    if ($name === null || trim($name) === '') {
        return null;
    }
    $needle = mb_strtolower(trim($name));
    foreach (address_catalog() as $city) {
        if (mb_strtolower((string) $city['name']) === $needle) {
            return $city;
        }
    }
    return null;
}

/** True when the JSON body contains the key at all (including null). */
function body_has(string $key): bool
{
    return array_key_exists($key, read_json_body());
}

/** True when any structured/legacy address field for the prefix was sent. */
function address_provided(string $prefix = '', ?string $legacyKey = null): bool
{
    $legacyKey = $legacyKey ?? ($prefix === '' ? 'address' : $prefix . 'address');
    foreach ([
        $legacyKey,
        $prefix . 'street', $prefix . 'barangay', $prefix . 'city',
        $prefix . 'province', $prefix . 'region', $prefix . 'postal_code',
        $prefix . 'latitude', $prefix . 'longitude',
    ] as $key) {
        if (body_has($key)) {
            return true;
        }
    }
    return false;
}

/** Optional trimmed string from the JSON body with an explicit maximum length. */
function optional_input_str(string $key, int $max, int $min = 0): string
{
    $value = body_value($key);
    if ($value === null || $value === '') {
        return '';
    }
    if (!is_string($value) && !is_numeric($value)) {
        fail(ucfirst(str_replace('_', ' ', $key)) . ' must be text.', 422, 'validation_error', ['field' => $key]);
    }
    $value = trim((string) $value);
    if (strpos($value, "\0") !== false) {
        fail(ucfirst(str_replace('_', ' ', $key)) . ' contains an invalid character.', 422, 'validation_error', ['field' => $key]);
    }
    if (mb_strlen($value) > $max) {
        fail(ucfirst(str_replace('_', ' ', $key)) . ' is too long (maximum ' . $max . ' characters).', 422, 'validation_error', ['field' => $key]);
    }
    if ($min > 0 && mb_strlen($value) < $min) {
        fail(ucfirst(str_replace('_', ' ', $key)) . ' is too short.', 422, 'validation_error', ['field' => $key]);
    }
    return $value;
}

/**
 * Read a person name. Structured fields win; the legacy single `name` field is
 * still accepted so older clients and imports keep working.
 *
 * Display format: "Last, First Middle Suffix"
 */
function person_name_input(string $label = 'Full name'): array
{
    $first = optional_input_str('first_name', 60);
    $middle = optional_input_str('middle_name', 60);
    $last = optional_input_str('last_name', 60);
    $suffix = optional_input_str('name_suffix', 20);

    if ($first === '' && $middle === '' && $last === '' && $suffix === '') {
        return [
            'name' => input_str('name', $label, 2, 100),
            'first_name' => null,
            'middle_name' => null,
            'last_name' => null,
            'name_suffix' => null,
        ];
    }
    if ($first === '') {
        fail('First name is required.', 422, 'validation_error', ['field' => 'first_name']);
    }
    if ($last === '') {
        fail('Last name is required.', 422, 'validation_error', ['field' => 'last_name']);
    }

    $given = $first . ($middle !== '' ? ' ' . $middle : '');
    $name = $last . ', ' . $given . ($suffix !== '' ? ' ' . $suffix : '');

    return [
        'name' => $name,
        'first_name' => $first,
        'middle_name' => $middle === '' ? null : $middle,
        'last_name' => $last,
        'name_suffix' => $suffix === '' ? null : $suffix,
    ];
}

/** Payload fields for a person name stored on the row. */
function person_name_payload(array $row): array
{
    return [
        'first_name' => $row['first_name'] ?? null,
        'middle_name' => $row['middle_name'] ?? null,
        'last_name' => $row['last_name'] ?? null,
        'name_suffix' => $row['name_suffix'] ?? null,
    ];
}

function optional_body_decimal(string $key, float $min, float $max): ?float
{
    $value = body_value($key);
    if ($value === null || $value === '') {
        return null;
    }
    if (is_bool($value) || !is_numeric($value)) {
        fail(ucfirst(str_replace('_', ' ', $key)) . ' must be a number.', 422, 'validation_error', ['field' => $key]);
    }
    $n = (float) $value;
    if (!is_finite($n) || $n < $min || $n > $max) {
        fail(ucfirst(str_replace('_', ' ', $key)) . ' is out of range.', 422, 'validation_error', ['field' => $key]);
    }
    return round($n, 7);
}

/**
 * Read a structured address from the body. `$prefix` keeps keys unique when a
 * form contains more than one address (for example delivery_* on an order).
 *
 * If no structured street/barangay/city was supplied, the legacy free-text
 * address field is used unchanged so older clients keep working.
 */
function address_input(string $prefix = '', string $label = 'Address', bool $required = false, ?string $legacyKey = null): array
{
    $street = optional_input_str($prefix . 'street', 160);
    $barangay = optional_input_str($prefix . 'barangay', 100);
    $cityName = optional_input_str($prefix . 'city', 100);
    $latitude = optional_body_decimal($prefix . 'latitude', -90, 90);
    $longitude = optional_body_decimal($prefix . 'longitude', -180, 180);

    $structured = $street !== '' || $barangay !== '' || $cityName !== '';
    if (!$structured) {
        $legacyKey = $legacyKey ?? ($prefix === '' ? 'address' : $prefix . 'address');
        $legacy = input_str($legacyKey, $label, 0, 200, $required);
        return [
            'provided' => $structured,
            'address' => $legacy === '' ? null : $legacy,
            'street' => null,
            'barangay' => null,
            'city' => null,
            'province' => null,
            'region' => null,
            'postal_code' => null,
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    $city = address_find_city($cityName);
    if ($city === null) {
        fail('Choose a city or municipality from the service-area list.', 422, 'validation_error', ['field' => $prefix . 'city']);
    }
    if ($street === '') {
        fail('Street or purok is required.', 422, 'validation_error', ['field' => $prefix . 'street']);
    }
    if ($barangay === '') {
        fail('Barangay is required.', 422, 'validation_error', ['field' => $prefix . 'barangay']);
    }
    $canonical = null;
    foreach ($city['barangays'] as $candidate) {
        if (mb_strtolower((string) $candidate) === mb_strtolower($barangay)) {
            $canonical = (string) $candidate;
            break;
        }
    }
    if ($canonical === null) {
        fail('Choose a barangay that belongs to ' . $city['name'] . '.', 422, 'validation_error', ['field' => $prefix . 'barangay']);
    }

    $province = (string) $city['province'];
    $region = (string) $city['region'];
    $postal = (string) $city['postal_code'];
    $address = implode(', ', array_filter([
        $street,
        $canonical,
        (string) $city['name'],
        trim($province . ' ' . $postal),
    ], static fn($p) => $p !== ''));

    return [
        'provided' => true,
        'address' => $address,
        'street' => $street,
        'barangay' => $canonical,
        'city' => $city['name'],
        'province' => $province,
        'region' => $region,
        'postal_code' => $postal,
        'latitude' => $latitude,
        'longitude' => $longitude,
    ];
}

/** Payload fields for an address stored on the row. */
function address_payload(array $row, string $prefix = ''): array
{
    return [
        $prefix . 'street' => $row[$prefix . 'street'] ?? null,
        $prefix . 'barangay' => $row[$prefix . 'barangay'] ?? null,
        $prefix . 'city' => $row[$prefix . 'city'] ?? null,
        $prefix . 'province' => $row[$prefix . 'province'] ?? null,
        $prefix . 'region' => $row[$prefix . 'region'] ?? null,
        $prefix . 'postal_code' => $row[$prefix . 'postal_code'] ?? null,
        $prefix . 'latitude' => isset($row[$prefix . 'latitude']) && $row[$prefix . 'latitude'] !== null ? (float) $row[$prefix . 'latitude'] : null,
        $prefix . 'longitude' => isset($row[$prefix . 'longitude']) && $row[$prefix . 'longitude'] !== null ? (float) $row[$prefix . 'longitude'] : null,
    ];
}

/** Fees configured on a branch for rush and outside-zone orders. */
function order_fee_values(array $branch, bool $rush, bool $outsideZone): array
{
    return [
        'is_rush' => $rush ? 1 : 0,
        'rush_fee' => $rush ? money($branch['rush_fee'] ?? 0) : 0.0,
        'is_outside_zone' => $outsideZone ? 1 : 0,
        'outside_zone_fee' => $outsideZone ? money($branch['outside_zone_fee'] ?? 0) : 0.0,
    ];
}
