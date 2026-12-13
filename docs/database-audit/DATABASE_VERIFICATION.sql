-- ============================================================================
--  LPG Management System - database verification queries
--  Ready to run in phpMyAdmin (SQL tab) or MySQL Workbench.
--  Uses the real table/column names from database/schema.sql.
--
--  How to use:
--   1. Select the application database (lpg_db, or the disposable lpg_test).
--   2. Run one section at a time; the expected result is written above each
--      query.
--   3. Where an id is needed, the query looks the record up by its unique
--      business key (username, code, receipt number) - no hardcoded ids.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. User status and role
-- Expected: one row per account. is_active = 1 enabled, 0 disabled.
-- ----------------------------------------------------------------------------
SELECT id, username, role, branch_id, customer_id, is_active,
       must_change_password, session_version, last_login_at, created_at
FROM users
ORDER BY id;

-- Disabled users must not be able to log in (enforced by the API):
SELECT id, username, role, is_active
FROM users
WHERE is_active = 0;

-- ----------------------------------------------------------------------------
-- 2. Branch records and status
-- Expected: every branch, with its admin account and service settings.
-- ----------------------------------------------------------------------------
SELECT b.id, b.code, b.name, b.city, b.barangay, b.is_active,
       b.cutoff_time, b.rush_fee, b.outside_zone_fee,
       b.branch_admin_id, u.username AS branch_admin
FROM branches b
LEFT JOIN users u ON u.id = b.branch_admin_id
ORDER BY b.id;

-- ----------------------------------------------------------------------------
-- 3. LPG products and prices
-- Expected: each cylinder size with its global price and any branch override.
-- A NULL branch_price means the branch uses the global selling_price.
-- ----------------------------------------------------------------------------
SELECT z.id, z.label, z.selling_price AS global_price, z.deposit_amount,
       z.valve_type, z.is_active,
       bp.branch_id, b.code AS branch_code, bp.price AS branch_price
FROM cylinder_sizes z
LEFT JOIN branch_prices bp ON bp.size_id = z.id
LEFT JOIN branches b ON b.id = bp.branch_id
ORDER BY z.id, bp.branch_id;

-- ----------------------------------------------------------------------------
-- 4. Inventory per branch (derived from the ledger)
-- Expected: full/empty on hand and cylinders out with customers per branch.
-- ----------------------------------------------------------------------------
SELECT b.code AS branch, z.label,
       COALESCE(SUM(m.full_change), 0)  AS full_on_hand,
       COALESCE(SUM(m.empty_change), 0) AS empties_on_hand,
       COALESCE(SUM(m.out_change), 0)   AS out_with_customers
FROM stock_movements m
JOIN branches b ON b.id = m.branch_id
JOIN cylinder_sizes z ON z.id = m.size_id
GROUP BY b.id, b.code, z.id, z.label
ORDER BY b.code, z.label;

-- Ledger entries behind one stock figure (all movements for a branch/size):
SELECT m.id, m.move_date, m.ref_type, m.ref_id, m.full_change, m.empty_change,
       m.out_change, m.note, m.created_by, m.created_at
FROM stock_movements m
JOIN branches b ON b.id = m.branch_id
WHERE b.code = 'MAIN'
ORDER BY m.id DESC;

-- ----------------------------------------------------------------------------
-- 5. Sales transactions
-- Expected: every sale with its branch, totals and void state.
-- ----------------------------------------------------------------------------
SELECT s.id, s.sale_no, b.code AS branch, s.sale_date, c.name AS customer,
       s.payment_method, s.payment_reference, s.subtotal, s.deposit_total,
       s.rush_fee, s.outside_zone_fee, s.total_amount,
       s.is_void, s.void_reason, s.order_id, s.created_by, s.created_at
FROM sales s
JOIN branches b ON b.id = s.branch_id
LEFT JOIN customers c ON c.id = s.customer_id
ORDER BY s.id DESC;

-- Sale lines:
SELECT si.sale_id, z.label, si.qty, si.unit_price, si.empties_received,
       si.deposit_amount, si.line_total
FROM sale_items si
JOIN cylinder_sizes z ON z.id = si.size_id
ORDER BY si.sale_id, si.id;

-- ----------------------------------------------------------------------------
-- 6. Customer orders
-- Expected: each order with status, payment state, delivery fields and links.
-- ----------------------------------------------------------------------------
SELECT o.id, o.order_no, b.code AS branch, c.name AS customer,
       o.status, o.payment_method, o.payment_status, o.payment_reference,
       o.order_date, o.requested_date, o.total_amount,
       o.sale_id, o.rider_id, o.delivered_at
FROM orders o
JOIN branches b ON b.id = o.branch_id
JOIN customers c ON c.id = o.customer_id
ORDER BY o.id DESC;

-- Order lines:
SELECT oi.order_id, z.label, oi.qty, oi.unit_price, oi.deposit_amount, oi.line_total
FROM order_items oi
JOIN cylinder_sizes z ON z.id = oi.size_id
ORDER BY oi.order_id, oi.id;

-- ----------------------------------------------------------------------------
-- 7. Payment records and verification status
-- Expected: GCash/Maya orders show who verified them and when.
-- ----------------------------------------------------------------------------
SELECT o.id AS order_id, o.order_no, o.payment_method, o.payment_status,
       o.payment_reference, o.payment_verified_by, u.username AS verified_by,
       o.payment_verified_at
FROM orders o
LEFT JOIN users u ON u.id = o.payment_verified_by
WHERE o.payment_method IN ('gcash', 'maya') OR o.payment_status <> 'unpaid'
ORDER BY o.id DESC;

-- A GCash/Maya reference may belong to only one order or sale:
SELECT method, reference_no, order_id, sale_id, created_at
FROM payment_references
ORDER BY created_at DESC;

-- Legacy payment history from the earlier prototype (unused by current code):
SELECT * FROM payments ORDER BY id DESC;

-- ----------------------------------------------------------------------------
-- 8. Stock transfers
-- Expected: the full state history of each transfer.
-- ----------------------------------------------------------------------------
SELECT t.id, t.transfer_no, f.code AS from_branch, d.code AS to_branch, t.status,
       t.requested_by, t.requested_at, t.approved_by, t.approved_at,
       t.shipped_by, t.shipped_at, t.received_by, t.received_at,
       t.cancelled_at, t.cancel_reason, t.shortage_note
FROM stock_transfers t
JOIN branches f ON f.id = t.from_branch_id
JOIN branches d ON d.id = t.to_branch_id
ORDER BY t.id DESC;

SELECT ti.transfer_id, z.label, ti.qty_full, ti.qty_empty,
       ti.received_full, ti.received_empty
FROM stock_transfer_items ti
JOIN cylinder_sizes z ON z.id = ti.size_id
ORDER BY ti.transfer_id, ti.id;

-- Ledger entries caused by each transfer (source negative, destination positive):
SELECT m.ref_id AS transfer_id, b.code AS branch, z.label,
       SUM(m.full_change) AS full, SUM(m.empty_change) AS empty
FROM stock_movements m
JOIN branches b ON b.id = m.branch_id
JOIN cylinder_sizes z ON z.id = m.size_id
WHERE m.ref_type = 'transfer'
GROUP BY m.ref_id, b.code, z.label
ORDER BY m.ref_id DESC, b.code;

-- ----------------------------------------------------------------------------
-- 9. Audit logs
-- Expected: the actions you just performed appear with user, entity and time.
-- ----------------------------------------------------------------------------
SELECT id, created_at, user_id, branch_id, action, entity, entity_id
FROM audit_log
ORDER BY id DESC
LIMIT 100;

SELECT action, entity, COUNT(*) AS n
FROM audit_log
GROUP BY action, entity
ORDER BY n DESC;

-- Before/after values for the audited entity type (latest first):
SELECT id, created_at, user_id, action, old_values, new_values
FROM audit_log
WHERE entity = 'order'
ORDER BY id DESC
LIMIT 10;

-- ----------------------------------------------------------------------------
-- 10. Foreign key relationships and database integrity
-- ----------------------------------------------------------------------------

-- All declared foreign keys (54 on a fresh install):
SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME,
       k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE k
WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;

-- Orphans. InnoDB enforces the FKs, so every count must be 0.
SELECT COUNT(*) AS orphan_orders
FROM orders o LEFT JOIN branches b ON b.id = o.branch_id
WHERE b.id IS NULL;

SELECT COUNT(*) AS orphan_order_items
FROM order_items oi LEFT JOIN orders o ON o.id = oi.order_id
WHERE o.id IS NULL;

SELECT COUNT(*) AS orphan_sale_items
FROM sale_items si LEFT JOIN sales s ON s.id = si.sale_id
WHERE s.id IS NULL;

SELECT COUNT(*) AS orphan_stock_movements
FROM stock_movements m
LEFT JOIN branches b ON b.id = m.branch_id
LEFT JOIN cylinder_sizes z ON z.id = m.size_id
WHERE b.id IS NULL OR z.id IS NULL;

SELECT COUNT(*) AS orphan_payment_references
FROM payment_references pr
LEFT JOIN orders o ON o.id = pr.order_id
LEFT JOIN sales s ON s.id = pr.sale_id
WHERE (pr.order_id IS NOT NULL AND o.id IS NULL)
   OR (pr.sale_id  IS NOT NULL AND s.id IS NULL);

-- Business invariants. Every query below must return 0 rows.

-- No duplicate active sale for one order:
SELECT active_order_id, COUNT(*) AS sales
FROM sales
WHERE active_order_id IS NOT NULL
GROUP BY active_order_id
HAVING COUNT(*) > 1;

-- No order linked to a voided sale:
SELECT o.id, o.order_no, s.id AS sale_id
FROM orders o
JOIN sales s ON s.id = o.sale_id
WHERE s.is_void = 1;

-- Every delivered order has a sale:
SELECT id, order_no
FROM orders
WHERE status = 'delivered' AND sale_id IS NULL;

-- Order and sale links agree both ways:
SELECT o.id AS order_id, o.sale_id, s.order_id
FROM orders o
JOIN sales s ON s.id = o.sale_id
WHERE s.order_id IS NULL OR s.order_id <> o.id;

-- No negative stock:
SELECT branch_id, size_id, SUM(full_change) AS full, SUM(empty_change) AS empty
FROM stock_movements
GROUP BY branch_id, size_id
HAVING SUM(full_change) < 0 OR SUM(empty_change) < 0;

-- Sale totals match their lines and fees:
SELECT s.id,
       s.subtotal, SUM(si.line_total) AS line_sum,
       s.total_amount, s.subtotal + s.deposit_total + s.rush_fee + s.outside_zone_fee AS expected_total
FROM sales s
JOIN sale_items si ON si.sale_id = s.id
GROUP BY s.id, s.subtotal, s.total_amount, s.deposit_total, s.rush_fee, s.outside_zone_fee
HAVING ABS(s.subtotal - SUM(si.line_total)) > 0.01
    OR ABS(s.total_amount - (s.subtotal + s.deposit_total + s.rush_fee + s.outside_zone_fee)) > 0.01;

-- Order totals match their lines and fees:
SELECT o.id,
       o.subtotal, SUM(oi.line_total) AS line_sum,
       o.total_amount, o.subtotal + o.deposit_total + o.rush_fee + o.outside_zone_fee AS expected_total
FROM orders o
JOIN order_items oi ON oi.order_id = o.id
GROUP BY o.id, o.subtotal, o.total_amount, o.deposit_total, o.rush_fee, o.outside_zone_fee
HAVING ABS(o.subtotal + o.deposit_total - SUM(oi.line_total)) > 0.01
    OR ABS(o.total_amount - (o.subtotal + o.deposit_total + o.rush_fee + o.outside_zone_fee)) > 0.01;

-- A voided delivery or sale must not still be counted as active:
SELECT id, receipt_no, is_void FROM plant_deliveries WHERE is_void = 1;
SELECT id, sale_no, is_void, void_reason FROM sales WHERE is_void = 1;
