<?php
declare(strict_types=1);

/**
 * Bootstrap / demo seed data.
 *
 *   php database/seed.php
 *   php database/seed.php --demo
 *
 * Default mode:
 *   - creates the first owner account when none exists
 *   - ensures Main Branch exists and has stock lock rows
 *
 * --demo mode (idempotent, for local/demo DB only):
 *   - ensures a demo branch profile, per-branch prices, staff/delivery/admin users
 *   - ensures demo customers + customer logins
 *   - seeds opening stock and sample business records when none exist yet
 *
 * The seeded owner is forced to change the bootstrap password on first login.
 * Never run this with example passwords on a public server.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require dirname(__DIR__) . '/api/src/db.php';

$demo = in_array('--demo', $argv, true);

try {
    $pdo = db();
} catch (Throwable $e) {
    fwrite(STDERR, "Cannot connect to the database: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Import database/schema.sql first (or run database/migrate.php).\n");
    exit(1);
}

$dbName = (string) (config('db.name', '') ?? '');
fwrite(STDOUT, "Target database: {$dbName}\n");
if ($demo && $dbName !== '' && strpos(strtolower($dbName), 'test') === false && strpos(strtolower($dbName), 'demo') === false && strpos(strtolower($dbName), 'local') === false) {
    fwrite(STDOUT, "WARNING: --demo is intended for a local/demo database. Review the target before using seeded demo credentials.\n");
}

function table_exists(PDO $pdo, string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $st->execute([$table]);
    return (int) $st->fetchColumn() > 0;
}

function seed_ensure_user(PDO $pdo, array $data): int
{
    $st = $pdo->prepare('SELECT id FROM users WHERE username=? LIMIT 1');
    $st->execute([$data['username']]);
    $id = $st->fetchColumn();
    if ($id !== false) {
        return (int) $id;
    }
    $st = $pdo->prepare(
        'INSERT INTO users (name, first_name, middle_name, last_name, name_suffix, username, password_hash, role, customer_id, branch_id, phone, must_change_password, is_active)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)'
    );
    $st->execute([
        $data['name'],
        $data['first_name'] ?? null,
        $data['middle_name'] ?? null,
        $data['last_name'] ?? null,
        $data['name_suffix'] ?? null,
        $data['username'],
        password_hash($data['password'], PASSWORD_DEFAULT),
        $data['role'],
        $data['customer_id'] ?? null,
        $data['branch_id'] ?? null,
        $data['phone'] ?? null,
        $data['must_change_password'] ?? 0,
    ]);
    return (int) $pdo->lastInsertId();
}

if (!table_exists($pdo, 'users') || !table_exists($pdo, 'branches')) {
    fwrite(STDERR, "The schema is not installed. Import database/schema.sql first.\n");
    exit(1);
}

$mainBranch = $pdo->query("SELECT id FROM branches WHERE code='MAIN' LIMIT 1")->fetchColumn();
if ($mainBranch === false) {
    $pdo->prepare("INSERT INTO branches (name, code, service_area_notes, is_active) VALUES ('Main Branch','MAIN','Set the real service area in Branches.',1)")
        ->execute();
    $mainBranch = (int) $pdo->lastInsertId();
    echo "Created branch: Main Branch (MAIN)\n";
} else {
    $mainBranch = (int) $mainBranch;
}

$pdo->prepare('INSERT IGNORE INTO stock_locks (branch_id, size_id) SELECT ?, id FROM cylinder_sizes')
    ->execute([$mainBranch]);

$bootstrap = config('bootstrap', []);
$username = (string) ($bootstrap['admin_username'] ?? 'admin');
$password = (string) ($bootstrap['admin_password'] ?? 'admin123');

$ownerCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role='owner'")->fetchColumn();
if ($ownerCount === 0) {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $st = $pdo->prepare("INSERT INTO users (name, username, password_hash, role, must_change_password, is_active)
                         VALUES ('Owner', ?, ?, 'owner', 1, 1)");
    $st->execute([$username, $hash]);
    echo "Created owner account: {$username}\n";
    echo "Temporary password: {$password}\n";
    echo "The account must change this password on first login.\n";
} else {
    echo "An owner account already exists; no user was created.\n";
}

if ($demo) {
    // Demo branch profile (safe local defaults; replace before real deployment).
    $pdo->prepare(
        "UPDATE branches
            SET name=?, address=?, contact_phone=?, service_area_notes=?, operating_hours=?,
                cutoff_time='17:00:00', max_order_qty=20, rush_fee=50.00, outside_zone_fee=30.00,
                gcash_number=?, gcash_account_name=?, maya_number=?, maya_account_name=?, is_active=1
          WHERE id=?"
    )->execute([
        'Main Branch',
        'Demo Address, Sample City',
        '09170000000',
        'Demo service area: Sample City and nearby barangays.',
        'Mon-Sat 8:00 AM - 5:00 PM',
        '09170000000',
        'LPG Demo',
        '09170000000',
        'LPG Demo',
        $mainBranch,
    ]);
    echo "Updated demo branch profile for Main Branch.\n";

    // Per-branch prices (match default size prices for a clear demo baseline).
    if (table_exists($pdo, 'branch_prices') && table_exists($pdo, 'cylinder_sizes')) {
        $sizes = $pdo->query('SELECT id, selling_price FROM cylinder_sizes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $insPrice = $pdo->prepare('INSERT INTO branch_prices (branch_id, size_id, price) VALUES (?,?,?) ON DUPLICATE KEY UPDATE price=VALUES(price)');
        foreach ($sizes as $s) {
            $insPrice->execute([$mainBranch, (int) $s['id'], (float) $s['selling_price']]);
        }
        echo "Ensured branch prices for " . count($sizes) . " cylinder sizes.\n";
    }

    // Demo staff users (idempotent). Passwords are local-demo only.
    $staffUsers = [
        ['name' => 'Branch Admin Demo', 'first_name' => 'Branch', 'last_name' => 'Admin', 'username' => 'branchadmin1', 'password' => 'admin123', 'role' => 'branch_admin', 'branch_id' => $mainBranch, 'phone' => '09170000010', 'must_change_password' => 0],
        ['name' => 'Staff Demo', 'first_name' => 'Staff', 'last_name' => 'Demo', 'username' => 'staff1', 'password' => 'staff123', 'role' => 'staff', 'branch_id' => $mainBranch, 'phone' => '09170000011', 'must_change_password' => 0],
        ['name' => 'Delivery Demo', 'first_name' => 'Delivery', 'last_name' => 'Demo', 'username' => 'delivery1', 'password' => 'delivery123', 'role' => 'delivery', 'branch_id' => $mainBranch, 'phone' => '09170000012', 'must_change_password' => 0],
    ];
    $createdStaff = [];
    foreach ($staffUsers as $su) {
        $exists = $pdo->prepare('SELECT id FROM users WHERE username=?');
        $exists->execute([$su['username']]);
        if ($exists->fetchColumn() === false) {
            $id = seed_ensure_user($pdo, $su);
            $createdStaff[] = $su['username'] . ' / ' . $su['password'];
            // Keep branch_admin_id in sync for branch admin.
            if ($su['role'] === 'branch_admin') {
                $pdo->prepare('UPDATE branches SET branch_admin_id=? WHERE id=? AND (branch_admin_id IS NULL OR branch_admin_id=0)')->execute([$id, $mainBranch]);
            }
        } else {
            $createdStaff[] = $su['username'] . ' (existing)';
        }
    }
    echo "Demo staff accounts: " . implode(', ', $createdStaff) . "\n";

    $adminId = (int) ($pdo->query("SELECT id FROM users WHERE role='owner' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
    $staffId = (int) ($pdo->query("SELECT id FROM users WHERE username='staff1' LIMIT 1")->fetchColumn() ?: $adminId);

    // Demo customers + logins.
    $samples = [
        ['Rosa Dela Cruz', 'Rosa', '', 'Dela Cruz', null, '09170000001', 'Purok 1, Main Branch area', 'demo1', 'customer123'],
        ['Jun Santos', 'Jun', '', 'Santos', null, '09170000002', 'Purok 2, Main Branch area', 'demo2', 'customer123'],
        ['Ben Reyes', 'Ben', '', 'Reyes', null, '09170000003', 'Purok 3, Main Branch area', 'demo3', 'customer123'],
    ];
    foreach ($samples as [$name, $first, $middle, $last, $suffix, $contact, $address, $user, $demoPassword]) {
        $st = $pdo->prepare('SELECT id FROM customers WHERE contact=? LIMIT 1');
        $st->execute([$contact]);
        $customerId = $st->fetchColumn();
        if ($customerId === false) {
            $pdo->prepare('INSERT INTO customers (branch_id, name, first_name, middle_name, last_name, name_suffix, contact, address, city, province) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$mainBranch, $name, $first, $middle, $last, $suffix, $contact, $address, 'Sample City', 'Sample Province']);
            $customerId = (int) $pdo->lastInsertId();
            echo "Added demo customer: {$name}\n";
        } else {
            $customerId = (int) $customerId;
        }

        $st = $pdo->prepare('SELECT id FROM users WHERE username=?');
        $st->execute([$user]);
        if ($st->fetchColumn() === false) {
            $pdo->prepare("INSERT INTO users (name, first_name, middle_name, last_name, name_suffix, username, password_hash, role, customer_id, phone, must_change_password, is_active)
                           VALUES (?,?,?,?,?,?,?, 'customer', ?, ?, 0, 1)")
                ->execute([$name, $first, $middle, $last, $suffix, $user, password_hash($demoPassword, PASSWORD_DEFAULT), $customerId, $contact]);
            echo "Added demo login: {$user} / {$demoPassword}\n";
        }
    }

    // Opening stock + one sample delivered sale + one sample pending order (only if DB has no movements/sales/orders).
    if (table_exists($pdo, 'stock_movements') && table_exists($pdo, 'cylinder_sizes')) {
        $movementCount = (int) $pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn();
        if ($movementCount === 0) {
            $sizes = $pdo->query('SELECT id, selling_price FROM cylinder_sizes WHERE is_active=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $today = (new DateTimeImmutable('now', new DateTimeZone((string) (config('timezone', 'Asia/Manila') ?? 'Asia/Manila'))))->format('Y-m-d');
            $insMv = $pdo->prepare('INSERT INTO stock_movements (branch_id, move_date, size_id, ref_type, ref_id, full_change, empty_change, out_change, note, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $ref = 1;
            foreach ($sizes as $s) {
                $full = ((int) $s['id'] === 1) ? 20 : 10;
                $empty = 2;
                $insMv->execute([$mainBranch, $today, (int) $s['id'], 'opening', $ref++, $full, $empty, 0, 'Demo opening stock', $adminId ?: null]);
            }
            echo "Seeded demo opening stock movements.\n";

            // Sample delivered COD sale for reports/dashboard.
            $customerId = (int) ($pdo->query("SELECT id FROM customers WHERE contact='09170000001' LIMIT 1")->fetchColumn() ?: 0);
            $size1 = $pdo->query('SELECT id, selling_price FROM cylinder_sizes WHERE is_active=1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($customerId > 0 && $size1 && table_exists($pdo, 'sales') && table_exists($pdo, 'sale_items')) {
                $qty = 1;
                $unit = (float) $size1['selling_price'];
                $total = $qty * $unit;
                $pdo->prepare("INSERT INTO sales (branch_id, sale_no, sale_date, customer_id, payment_method, payment_status, payment_verified_by, payment_verified_at, subtotal, deposit_total, is_rush, rush_fee, is_outside_zone, outside_zone_fee, total_amount, is_void, created_by) VALUES (?,?,?,?, 'cash','paid',?,?,?,0,0,0,0,0,?,0,?)")
                    ->execute([$mainBranch, 'SALE-DEMO-0001', $today, $customerId, $staffId ?: null, $today . ' 09:00:00', $total, $total, $staffId ?: $adminId ?: null]);
                $saleId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO sale_items (sale_id, size_id, qty, unit_price, empties_received, deposit_amount, line_total) VALUES (?,?,?,?,1,0,?)')
                    ->execute([$saleId, (int) $size1['id'], $qty, $unit, $total]);
                $pdo->prepare('INSERT INTO stock_movements (branch_id, move_date, size_id, ref_type, ref_id, full_change, empty_change, out_change, note, created_by) VALUES (?,?,?,?,?,-1,1,0,?,?)')
                    ->execute([$mainBranch, $today, (int) $size1['id'], 'sale', $saleId, 'Demo delivered sale', $staffId ?: $adminId ?: null]);
                echo "Seeded demo sale: SALE-DEMO-0001\n";
            }

            // Sample pending GCash order for workflow demo.
            if ($customerId > 0 && $size1 && table_exists($pdo, 'orders') && table_exists($pdo, 'order_items')) {
                $qty = 1;
                $unit = (float) $size1['selling_price'];
                $total = $qty * $unit;
                $pdo->prepare("INSERT INTO orders (branch_id, order_no, customer_id, status, payment_method, payment_status, payment_reference, requested_date, subtotal, deposit_total, is_rush, rush_fee, is_outside_zone, outside_zone_fee, total_amount) VALUES (?,?,?, 'pending','gcash','unpaid',?,?,?,?,0,0,0,0,?)")
                    ->execute([$mainBranch, 'ORD-DEMO-0001', $customerId, 'DEMO-GCASH-REF-001', $today, $total, 0.0, $total]);
                $orderId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO order_items (order_id, size_id, qty, unit_price, deposit_amount, line_total) VALUES (?,?,?,?,0,?)')
                    ->execute([$orderId, (int) $size1['id'], $qty, $unit, $total]);
                if (table_exists($pdo, 'payment_references')) {
                    $pdo->prepare('INSERT IGNORE INTO payment_references (method, reference_no, order_id, sale_id) VALUES (''gcash'',''DEMO-GCASH-REF-001'',?,NULL)')->execute([$orderId]);
                }
                echo "Seeded demo order: ORD-DEMO-0001 (pending GCash)\n";
            }
        } else {
            echo "Skipped demo stock/transactions (stock_movements already exist).\n";
        }
    }
}

echo "Seed complete. Branch id: {$mainBranch}\n";
echo "Demo credentials (local/demo only): owner/admin (set by config, must change on first login), branchadmin1/admin123, staff1/staff123, delivery1/delivery123, demo1-customer123..demo3-customer123\n";
