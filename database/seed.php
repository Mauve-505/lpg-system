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
    // Demo branch profiles use real service-area cities/barangays and map pins
    // so the address dropdowns, distance labels and nearest-branch detection
    // can be demonstrated. Replace these with the real branch list before
    // deployment.
    $demoBranches = [
        'MAIN' => [
            'name' => 'Main Branch',
            'street' => '12 Demo Street',
            'barangay' => 'Baliwasan',
            'city' => 'Zamboanga City',
            'province' => 'Zamboanga del Sur',
            'region' => 'Zamboanga Peninsula',
            'postal_code' => '7000',
            'latitude' => 6.9157,
            'longitude' => 122.0710,
            'notes' => 'Demo service area: Zamboanga City and nearby barangays.',
        ],
        'JOLO' => [
            'name' => 'Jolo Branch',
            'street' => '5 Demo Street',
            'barangay' => 'Walled City (Poblacion)',
            'city' => 'Jolo',
            'province' => 'Sulu',
            'region' => 'Bangsamoro Autonomous Region in Muslim Mindanao',
            'postal_code' => '7400',
            'latitude' => 6.0522,
            'longitude' => 121.0022,
            'notes' => 'Demo service area: Jolo and nearby barangays.',
        ],
    ];
    foreach ($demoBranches as $code => $b) {
        $st = $pdo->prepare('SELECT id FROM branches WHERE code=? LIMIT 1');
        $st->execute([$code]);
        $branchId = $st->fetchColumn();
        if ($branchId === false) {
            $pdo->prepare("INSERT INTO branches (name, code, service_area_notes, is_active) VALUES (?,?,'Set the real service area in Branches.',1)")
                ->execute([$b['name'], $code]);
            $branchId = (int) $pdo->lastInsertId();
            echo "Created demo branch: {$b['name']} ({$code})\n";
        }
        $address = implode(', ', [$b['street'], $b['barangay'], $b['city'], trim($b['province'] . ' ' . $b['postal_code'])]);
        $pdo->prepare(
            "UPDATE branches
                SET name=?, street=?, barangay=?, city=?, province=?, region=?, postal_code=?,
                    latitude=?, longitude=?, address=?, contact_phone=?, service_area_notes=?,
                    service_area_cities=?, operating_hours=?, cutoff_time='17:00:00',
                    max_order_qty=20, rush_fee=50.00, outside_zone_fee=30.00,
                    gcash_number=?, gcash_account_name=?, maya_number=?, maya_account_name=?, is_active=1
              WHERE id=?"
        )->execute([
            $b['name'], $b['street'], $b['barangay'], $b['city'], $b['province'], $b['region'], $b['postal_code'],
            $b['latitude'], $b['longitude'], $address,
            '09170000000', $b['notes'], $b['city'], 'Mon-Sat 8:00 AM - 5:00 PM',
            '09170000000', 'LPG Demo', '09170000000', 'LPG Demo',
            (int) $branchId,
        ]);
        $pdo->prepare('INSERT IGNORE INTO stock_locks (branch_id, size_id) SELECT ?, id FROM cylinder_sizes')
            ->execute([(int) $branchId]);
    }
    echo "Updated demo branch profiles: " . implode(', ', array_column($demoBranches, 'name')) . ".\n";

    // Older/manually created branches may not have a pin yet. Give them a
    // placeholder pin near the demo city so distance labels still render; the
    // owner can replace it with Use my location in Branches.
    $pinIndex = 0;
    foreach ($pdo->query('SELECT id, latitude, longitude FROM branches ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['latitude'] === null || $row['longitude'] === null) {
            $pdo->prepare('UPDATE branches SET latitude=?, longitude=? WHERE id=?')->execute([
                round(6.9157 + ($pinIndex * 0.02), 7),
                round(122.0710 + ($pinIndex * 0.02), 7),
                (int) $row['id'],
            ]);
        }
        $pinIndex++;
    }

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

    // Demo customers + logins. Addresses use real catalogue cities/barangays
    // and map pins so the order form's delivery pre-fill and nearest-branch
    // default can be demonstrated.
    $samples = [
        [
            'name' => 'Rosa Dela Cruz', 'first' => 'Rosa', 'middle' => '', 'last' => 'Dela Cruz', 'suffix' => null,
            'contact' => '09170000001', 'street' => 'Purok 1, Demo Street', 'barangay' => 'Baliwasan',
            'city' => 'Zamboanga City', 'province' => 'Zamboanga del Sur', 'region' => 'Zamboanga Peninsula',
            'postal' => '7000', 'lat' => 6.9151, 'lng' => 122.0702, 'user' => 'demo1', 'password' => 'customer123',
        ],
        [
            'name' => 'Jun Santos', 'first' => 'Jun', 'middle' => '', 'last' => 'Santos', 'suffix' => null,
            'contact' => '09170000002', 'street' => 'Purok 2, Demo Street', 'barangay' => 'Baliwasan',
            'city' => 'Zamboanga City', 'province' => 'Zamboanga del Sur', 'region' => 'Zamboanga Peninsula',
            'postal' => '7000', 'lat' => 6.9143, 'lng' => 122.0716, 'user' => 'demo2', 'password' => 'customer123',
        ],
        [
            'name' => 'Ben Reyes', 'first' => 'Ben', 'middle' => '', 'last' => 'Reyes', 'suffix' => null,
            'contact' => '09170000003', 'street' => 'Purok 3, Demo Street', 'barangay' => 'Baliwasan',
            'city' => 'Zamboanga City', 'province' => 'Zamboanga del Sur', 'region' => 'Zamboanga Peninsula',
            'postal' => '7000', 'lat' => 6.9136, 'lng' => 122.0695, 'user' => 'demo3', 'password' => 'customer123',
        ],
    ];
    foreach ($samples as $s) {
        $address = implode(', ', [$s['street'], $s['barangay'], $s['city'], trim($s['province'] . ' ' . $s['postal'])]);
        $st = $pdo->prepare('SELECT id FROM customers WHERE contact=? LIMIT 1');
        $st->execute([$s['contact']]);
        $customerId = $st->fetchColumn();
        if ($customerId === false) {
            $pdo->prepare(
                'INSERT INTO customers (branch_id, name, first_name, middle_name, last_name, name_suffix, contact,
                    address, street, barangay, city, province, region, postal_code, latitude, longitude)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $mainBranch, $s['name'], $s['first'], $s['middle'], $s['last'], $s['suffix'], $s['contact'],
                $address, $s['street'], $s['barangay'], $s['city'], $s['province'], $s['region'], $s['postal'],
                $s['lat'], $s['lng'],
            ]);
            $customerId = (int) $pdo->lastInsertId();
            echo "Added demo customer: {$s['name']}\n";
        } else {
            $customerId = (int) $customerId;
            // Keep the demo address and pin aligned on re-runs so the order-form
            // pre-fill demo keeps working after an older seed created "Sample City".
            $pdo->prepare(
                'UPDATE customers SET address=?, street=?, barangay=?, city=?, province=?, region=?, postal_code=?,
                    latitude=?, longitude=? WHERE id=?'
            )->execute([
                $address, $s['street'], $s['barangay'], $s['city'], $s['province'], $s['region'], $s['postal'],
                $s['lat'], $s['lng'], $customerId,
            ]);
        }

        $st = $pdo->prepare('SELECT id FROM users WHERE username=?');
        $st->execute([$s['user']]);
        if ($st->fetchColumn() === false) {
            $pdo->prepare("INSERT INTO users (name, first_name, middle_name, last_name, name_suffix, username, password_hash, role, customer_id, phone, must_change_password, is_active)
                           VALUES (?,?,?,?,?,?,?, 'customer', ?, ?, 0, 1)")
                ->execute([$s['name'], $s['first'], $s['middle'], $s['last'], $s['suffix'], $s['user'], password_hash($s['password'], PASSWORD_DEFAULT), $customerId, $s['contact']]);
            echo "Added demo login: {$s['user']} / {$s['password']}\n";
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
                // `sales` has no payment_status columns; COD settlement is tracked
                // on the order. This standalone demo sale is already paid cash.
                $pdo->prepare("INSERT INTO sales (branch_id, sale_no, sale_date, customer_id, payment_method, subtotal, deposit_total, is_rush, rush_fee, is_outside_zone, outside_zone_fee, total_amount, is_void, created_by) VALUES (?,?,?,?, 'cash',?,0,0,0,0,0,?,0,?)")
                    ->execute([$mainBranch, 'SALE-DEMO-0001', $today, $customerId, $total, $total, $staffId ?: $adminId ?: null]);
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
                // GCash orders start in pending_verification so the demo can show
                // staff verifying the reference before approval.
                $pdo->prepare("INSERT INTO orders (branch_id, order_no, customer_id, status, payment_method, payment_status, payment_reference, order_date, requested_date, subtotal, deposit_total, is_rush, rush_fee, is_outside_zone, outside_zone_fee, total_amount, created_by) VALUES (?,?,?, 'pending','gcash','pending_verification',?,?,?,?,?,0,0,0,0,?,?)")
                    ->execute([$mainBranch, 'ORD-DEMO-0001', $customerId, 'DEMO-GCASH-REF-001', $today, $today, $total, 0.0, $total, $adminId ?: null]);
                $orderId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO order_items (order_id, size_id, qty, unit_price, deposit_amount, line_total) VALUES (?,?,?,?,0,?)')
                    ->execute([$orderId, (int) $size1['id'], $qty, $unit, $total]);
                if (table_exists($pdo, 'payment_references')) {
                    $pdo->prepare("INSERT IGNORE INTO payment_references (method, reference_no, order_id, sale_id) VALUES ('gcash','DEMO-GCASH-REF-001',?,NULL)")->execute([$orderId]);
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
