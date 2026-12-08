<?php
declare(strict_types=1);

function sale_payload(array $s, array $items): array
{
    foreach ($items as &$it) {
        $it['size_id'] = (int) $it['size_id'];
        $it['qty'] = (int) $it['qty'];
        $it['unit_price'] = (float) $it['unit_price'];
        $it['empties_received'] = (int) $it['empties_received'];
        $it['deposit_amount'] = (float) $it['deposit_amount'];
        $it['line_total'] = (float) $it['line_total'];
    }
    unset($it);
    $first = $items[0] ?? null;
    return [
        'id' => (int) $s['id'],
        'sale_no' => $s['sale_no'] ?? null,
        'branch_id' => (int) $s['branch_id'],
        'branch_name' => $s['branch_name'] ?? null,
        'sale_date' => $s['sale_date'],
        'customer_id' => $s['customer_id'] === null ? null : (int) $s['customer_id'],
        'customer' => $s['customer'] ?? 'Walk-in',
        'payment_method' => $s['payment_method'],
        'payment_reference' => $s['payment_reference'] ?? null,
        'subtotal' => (float) $s['subtotal'],
        'deposit_total' => (float) $s['deposit_total'],
        'is_rush' => (int) ($s['is_rush'] ?? 0),
        'rush_fee' => (float) ($s['rush_fee'] ?? 0),
        'is_outside_zone' => (int) ($s['is_outside_zone'] ?? 0),
        'outside_zone_fee' => (float) ($s['outside_zone_fee'] ?? 0),
        'total_amount' => (float) $s['total_amount'],
        'is_void' => (int) $s['is_void'],
        'void_reason' => $s['void_reason'],
        'created_at' => $s['created_at'],
        'items' => $items,
        // Legacy fields (single-line clients).
        'size' => $first ? $first['size'] : null,
        'qty' => array_sum(array_column($items, 'qty')),
        'unit_price' => $first ? $first['unit_price'] : 0,
        'empties_received' => array_sum(array_column($items, 'empties_received')),
    ];
}

function sales_items_batch(array $saleIds): array
{
    if (!$saleIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($saleIds), '?'));
    $rows = rows(
        "SELECT si.*, z.label AS size FROM sale_items si JOIN cylinder_sizes z ON z.id=si.size_id
         WHERE si.sale_id IN ($in) ORDER BY si.id",
        array_values($saleIds)
    );
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['sale_id']][] = $r;
    }
    return $out;
}

function load_sale_for_user(array $u, int $id): array
{
    $s = row(
        'SELECT s.*, b.name branch_name, c.name customer
         FROM sales s JOIN branches b ON b.id=s.branch_id LEFT JOIN customers c ON c.id=s.customer_id
         WHERE s.id=?',
        [$id]
    );
    if (!$s) {
        fail('Sale not found.', 404, 'not_found');
    }
    if (!can_access_branch($u, (int) $s['branch_id'])) {
        fail('You do not have access to that sale.', 403, 'branch_forbidden');
    }
    return $s;
}

function api_sales_list(): void
{
    $u = require_staff_or_owner();
    $scope = branch_scope($u);
    [$sc, $sp] = scope_sql($scope, 's.branch_id');
    $p = pagination();
    $where = '1=1' . $sc;
    $params = $sp;

    if (($v = query_str('payment_method', 13)) !== '') {
        if (!in_array($v, ['cash', 'gcash', 'maya'], true)) {
            fail('Invalid payment filter.', 422, 'validation_error');
        }
        $where .= ' AND s.payment_method=?';
        $params[] = $v;
    }
    if (($v = query_str('from', 10)) !== '') {
        $where .= ' AND s.sale_date>=?';
        $params[] = $v;
    }
    if (($v = query_str('to', 10)) !== '') {
        $where .= ' AND s.sale_date<=?';
        $params[] = $v;
    }
    if ($p['q'] !== '') {
        $where .= ' AND (s.sale_no LIKE ? OR c.name LIKE ?)';
        $like = '%' . $p['q'] . '%';
        $params[] = $like;
        $params[] = $like;
    }

    $total = (int) val(
        'SELECT COUNT(*) FROM sales s LEFT JOIN customers c ON c.id=s.customer_id WHERE ' . $where,
        $params,
        0
    );
    $st = db()->prepare(
        'SELECT s.*, b.name branch_name, c.name customer
         FROM sales s JOIN branches b ON b.id=s.branch_id LEFT JOIN customers c ON c.id=s.customer_id
         WHERE ' . $where . ' ORDER BY s.sale_date DESC, s.id DESC LIMIT ? OFFSET ?'
    );
    bind_page($st, $params, $p['per'], $p['offset']);
    $st->execute();
    $sales = $st->fetchAll();
    $items = sales_items_batch(array_map(static fn($s) => (int) $s['id'], $sales));
    paginate_headers($total, $p['page'], $p['per']);
    json_response(array_map(static fn($s) => sale_payload($s, $items[(int) $s['id']] ?? []), $sales));
}

/** Validate items for a direct sale. Accepts the legacy single item too. */
function parse_sale_items(): array
{
    $items = body_value('items');
    if (($items === null || $items === []) && body_value('size_id') !== null) {
        $items = [[
            'size_id' => body_value('size_id'),
            'qty' => body_value('qty'),
            'back' => body_value('back', 0),
        ]];
    }
    if (!is_array($items) || count($items) === 0) {
        fail('Add at least one cylinder size.', 422, 'validation_error', ['field' => 'items']);
    }
    if (count($items) > 10) {
        fail('A sale can have at most 10 line items.', 422, 'validation_error', ['field' => 'items']);
    }
    $clean = [];
    $seen = [];
    foreach ($items as $it) {
        if (!is_array($it)) {
            fail('Invalid sale item.', 422, 'validation_error', ['field' => 'items']);
        }
        $sid = isset($it['size_id']) && is_numeric($it['size_id']) ? (int) $it['size_id'] : 0;
        $qty = isset($it['qty']) && is_numeric($it['qty']) ? (float) $it['qty'] : 0;
        $back = isset($it['back']) && $it['back'] !== '' && is_numeric($it['back']) ? (float) $it['back'] : 0.0;
        if ($sid < 1 || (int) val('SELECT id FROM cylinder_sizes WHERE id=? AND is_active=1', [$sid], 0) !== $sid) {
            fail('One of the selected cylinder sizes is not available.', 422, 'validation_error', ['field' => 'items']);
        }
        if (floor($qty) !== $qty || $qty < 1 || $qty > 200) {
            fail('Quantity must be a whole number between 1 and 200.', 422, 'validation_error', ['field' => 'items']);
        }
        if (floor($back) !== $back || $back < 0 || $back > 1000) {
            fail('Empties received must be a whole number between 0 and 1000.', 422, 'validation_error', ['field' => 'items']);
        }
        if (isset($seen[$sid])) {
            fail('Each cylinder size may only appear once per sale.', 422, 'validation_error', ['field' => 'items']);
        }
        $seen[$sid] = true;
        // Unit prices are always resolved server-side inside the create transaction.
        $clean[] = ['size_id' => $sid, 'qty' => (int) $qty, 'back' => (int) $back];
    }
    return $clean;
}

function api_sales_create(): void
{
    $u = require_staff_or_owner();
    $scope = branch_scope($u, true);
    $branchId = (int) $scope['id'];
    $branch = require_active_branch($branchId);

    $date = today();
    [$pay, $payReference] = payment_input();
    $idempotency = input_str('idempotency_key', 'Idempotency key', 0, 80, false);

    if ($idempotency !== '') {
        $existing = row('SELECT * FROM sales WHERE idempotency_key=?', [$idempotency]);
        if ($existing) {
            if ((int) $existing['branch_id'] !== $branchId
                || $existing['payment_method'] !== $pay
                || ($existing['payment_reference'] ?? null) !== $payReference) {
                fail('That idempotency key was already used for a different sale.', 409, 'idempotency_conflict');
            }
            $s = load_sale_for_user($u, (int) $existing['id']);
            $items = sales_items_batch([(int) $existing['id']]);
            json_response(sale_payload($s, $items[(int) $existing['id']] ?? []), 200);
        }
    }

    $customerId = input_int('customer_id', 'Customer', 1, null, false);
    if ($customerId !== null) {
        $c = row('SELECT id, is_active FROM customers WHERE id=?', [$customerId]);
        if (!$c || (int) $c['is_active'] !== 1) {
            fail('Customer not found or inactive.', 422, 'validation_error', ['field' => 'customer_id']);
        }
    }
    $isRush = input_bool('is_rush', false);
    $isOutside = input_bool('is_outside_zone', false);
    $fees = order_fee_values($branch, $isRush, $isOutside);
    $feeTotal = round($fees['rush_fee'] + $fees['outside_zone_fee'], 2);

    $items = parse_sale_items();
    try {
        $result = tx(function () use ($u, $branchId, $date, $pay, $payReference, $idempotency, $customerId, $items, $fees, $feeTotal) {
            $sizeIds = array_map(static fn($x) => (int) $x['size_id'], $items);
            lock_stock($branchId, $sizeIds);
            $stock = stock_balances($branchId, $sizeIds);
            foreach ($items as &$it) {
                $sid = (int) $it['size_id'];
                if ($stock[$sid]['full_qty'] < $it['qty']) {
                    fail('Only ' . $stock[$sid]['full_qty'] . ' full ' . size_label($sid) . ' cylinder(s) in stock at this branch.', 409, 'insufficient_stock');
                }
                // Guard every bucket, not just full cylinders: returning more
                // empties than were sold must not drive "with customers" negative.
                assert_stock_after($branchId, $sid, -$it['qty'], $it['back'], $it['qty'] - $it['back']);
                $it['unit_price'] = resolve_price($branchId, $sid);
                $it['line_total'] = round($it['qty'] * $it['unit_price'], 2);
            }
            unset($it);

            $subtotal = array_sum(array_column($items, 'line_total'));
            $total = round($subtotal + $feeTotal, 2);

            q(
                'INSERT INTO sales (branch_id, sale_date, customer_id, payment_method, payment_reference, idempotency_key,
                    subtotal, deposit_total, is_rush, rush_fee, is_outside_zone, outside_zone_fee,
                    total_amount, created_by)
                 VALUES (?,?,?,?,?,?,?,0,?,?,?,?,?,?)',
                [
                    $branchId, $date, $customerId, $pay, $payReference, $idempotency === '' ? null : $idempotency,
                    $subtotal,
                    $fees['is_rush'], $fees['rush_fee'], $fees['is_outside_zone'], $fees['outside_zone_fee'],
                    $total, (int) $u['id'],
                ]
            );
            $saleId = (int) db()->lastInsertId();
            q('UPDATE sales SET sale_no=? WHERE id=?', [doc_no('SALE', $date, $saleId), $saleId]);
            reserve_payment_reference((string) $pay, $payReference, null, $saleId);

            foreach ($items as $it) {
                $sid = (int) $it['size_id'];
                q(
                    'INSERT INTO sale_items (sale_id, size_id, qty, unit_price, empties_received, deposit_amount, line_total)
                     VALUES (?,?,?,?,?,0,?)',
                    [$saleId, $sid, $it['qty'], $it['unit_price'], $it['back'], $it['line_total']]
                );
                movement($branchId, $date, $sid, 'sale', $saleId, -$it['qty'], $it['back'], $it['qty'] - $it['back'], (int) $u['id'], 'Direct sale');
            }
            return ['id' => $saleId, 'subtotal' => $subtotal, 'total' => $total];
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' && $idempotency !== '') {
            $existing = row('SELECT * FROM sales WHERE idempotency_key=?', [$idempotency]);
            if ($existing) {
                $s = load_sale_for_user($u, (int) $existing['id']);
                $items = sales_items_batch([(int) $existing['id']]);
                json_response(sale_payload($s, $items[(int) $existing['id']] ?? []), 200);
            }
        }
        throw $e;
    }

    audit($u, 'create', 'sale', $result['id'], null, ['total_amount' => $result['total'], 'payment_method' => $pay, 'branch_id' => $branchId], $branchId);
    $s = load_sale_for_user($u, $result['id']);
    $items = sales_items_batch([$result['id']]);
    json_response(sale_payload($s, $items[$result['id']] ?? []), 201);
}

function api_sales_show(array $params): void
{
    $u = require_staff_or_owner();
    $s = load_sale_for_user($u, (int) $params[0]);
    $items = sales_items_batch([(int) $s['id']]);
    json_response(sale_payload($s, $items[(int) $s['id']] ?? []));
}

function api_sales_receipt(array $params): void
{
    $u = require_staff_or_owner();
    $s = load_sale_for_user($u, (int) $params[0]);
    $items = sales_items_batch([(int) $s['id']]);
    $payload = sale_payload($s, $items[(int) $s['id']] ?? []);
    $branch = branch_row((int) $s['branch_id']);
    $payload['branch'] = [
        'name' => $branch['name'],
        'address' => $branch['address'],
        'contact_phone' => $branch['contact_phone'],
    ];
    $payload['customer_address'] = $s['customer_id'] ? val('SELECT address FROM customers WHERE id=?', [(int) $s['customer_id']], null) : null;
    json_response($payload);
}

function api_sales_void(array $params): void
{
    $u = require_owner();
    $saleId = (int) $params[0];
    $reason = input_str('reason', 'Void reason', 3, 200, true);
    $result = tx(function () use ($u, $saleId, $reason) {
        $s = row('SELECT * FROM sales WHERE id=? FOR UPDATE', [$saleId]);
        if (!$s) {
            fail('Sale not found.', 404, 'not_found');
        }
        if ((int) $s['is_void'] === 1) {
            fail('This sale is already void.', 409, 'already_void');
        }
        $items = rows('SELECT * FROM sale_items WHERE sale_id=?', [$saleId]);
        $sizeIds = array_map(static fn($x) => (int) $x['size_id'], $items);
        lock_stock((int) $s['branch_id'], $sizeIds);
        foreach ($items as $it) {
            $qty = (int) $it['qty'];
            $back = (int) $it['empties_received'];
            // Reverse the original ledger exactly.
            assert_stock_after((int) $s['branch_id'], (int) $it['size_id'], $qty, -$back, -($qty - $back));
        }
        foreach ($items as $it) {
            $qty = (int) $it['qty'];
            $back = (int) $it['empties_received'];
            movement((int) $s['branch_id'], today(), (int) $it['size_id'], 'void', $saleId, $qty, -$back, -($qty - $back), (int) $u['id'], 'Void: ' . $reason);
        }
        q('UPDATE sales SET is_void=1, voided_at=?, voided_by=?, void_reason=? WHERE id=?', [now_iso(), (int) $u['id'], $reason, $saleId]);

        $reconciledOrder = null;
        if ($s['order_id'] !== null) {
            $orderId = (int) $s['order_id'];
            $o = row('SELECT * FROM orders WHERE id=? FOR UPDATE', [$orderId]);
            if ($o && (int) ($o['sale_id'] ?? 0) === $saleId) {
                $oldStatus = (string) $o['status'];
                $oldPaymentStatus = (string) ($o['payment_status'] ?? 'unpaid');
                $nextStatus = $oldStatus === 'delivered' ? 'approved' : $oldStatus;
                $cashSettled = ($o['payment_method'] ?? 'cash') === 'cash' && $oldPaymentStatus === 'paid';
                $paymentSql = $cashSettled
                    ? ", payment_status='unpaid', payment_verified_by=NULL, payment_verified_at=NULL"
                    : '';
                $params = $cashSettled
                    ? [$nextStatus, $orderId]
                    : [$nextStatus, $orderId];
                q(
                    "UPDATE orders SET status=?, sale_id=NULL, delivered_at=NULL, proof_of_delivery=NULL" . $paymentSql . " WHERE id=?",
                    $params
                );
                $reconciledOrder = [
                    'id' => $orderId,
                    'old_status' => $oldStatus,
                    'new_status' => $nextStatus,
                    'old_payment_status' => $oldPaymentStatus,
                    'new_payment_status' => $cashSettled ? 'unpaid' : $oldPaymentStatus,
                ];
            }
        }

        return ['branch_id' => (int) $s['branch_id'], 'reconciled_order' => $reconciledOrder];
    });
    audit($u, 'void', 'sale', $saleId, ['is_void' => 0], ['is_void' => 1, 'reason' => $reason], $result['branch_id']);
    if ($result['reconciled_order'] !== null) {
        $ro = $result['reconciled_order'];
        audit($u, 'reconcile_voided_sale', 'order', $ro['id'], [
            'status' => $ro['old_status'],
            'sale_id' => $saleId,
            'payment_status' => $ro['old_payment_status'],
        ], [
            'status' => $ro['new_status'],
            'sale_id' => null,
            'payment_status' => $ro['new_payment_status'],
            'voided_sale_id' => $saleId,
        ], $result['branch_id']);
    }
    ok(['ok' => 1, 'voided' => true]);
}
