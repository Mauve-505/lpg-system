# Defense Checklist - Live Database Demonstration

Goal: perform an operation in the LPG System, then open phpMyAdmin (or MySQL
Workbench) and show the professor that the database reflects it.

Legend: **UI** = what you click, **SQL** = what you run to prove it,
**Expect** = what the professor should see.

---

## 0. Preparation (before the panel)

1. Reset the demo database and seed the defense dataset:

   ```powershell
   C:\xampp\php\php.exe database\seed.php --demo
   ```

2. Start the site (or use the already running server): `http://127.0.0.1:8080/`
3. Open phpMyAdmin (`http://localhost/phpmyadmin`) or MySQL Workbench and select
   `lpg_db`.
4. Keep two windows side by side: the browser with the app, and the SQL client.
5. Optional automated evidence: `C:\xampp\php\php.exe tests\persistence.php`
   (109 direct database checks) and `C:\xampp\php\php.exe tests\run.php`
   (630 API checks).

Demo accounts (local/demo only): `admin / admin123` (owner),
`branchadmin1 / admin123`, `staff1 / staff123`, `delivery1 / delivery123`,
`demo1..demo3 / customer123`.

---

## 1. Login is recorded

**UI:** log in as `admin`.
**SQL:**

```sql
SELECT id, username, role, is_active, last_login_at
FROM users WHERE username = 'admin';
```

**Expect:** `last_login_at` is the current time and `is_active = 1`.
**Say:** "Authentication reads the user from the database on every request; the session only stores the user id and a session version."

---

## 2. Create a branch

**UI:** Branches -> Add branch (name "Defense Branch", code "DEF", city/barangay).
**SQL:**

```sql
SELECT id, code, name, city, barangay, is_active, created_at
FROM branches WHERE code = 'DEF';
```

**Expect:** one row, `is_active = 1`, the structured address you typed.

---

## 3. Create, deactivate and reactivate a staff user

**UI:** Users -> Add user (role staff, branch = Main Branch) with username `defstaff`.
Then edit it and set **Active** off, save. Then set it back on.

**SQL after deactivation:**

```sql
SELECT id, username, role, branch_id, is_active, session_version
FROM users WHERE username = 'defstaff';
```

**Expect:** `is_active = 0` and `session_version` increased by 1.
**Then try to log in as `defstaff`:** it must be refused.
**SQL after reactivation:** `is_active = 1`, and login works again.
**Say:** "Deactivation is a persisted flag, not a UI state. Bumping `session_version` kills any session that user still has open."

---

## 4. Product and price

**UI:** Sizes -> Add size (`Defense 5kg`, price 500). Then Branches -> Prices ->
set the Main Branch price to 525.

**SQL:**

```sql
SELECT id, label, selling_price, is_active FROM cylinder_sizes WHERE label = 'Defense 5kg';
SELECT branch_id, size_id, price FROM branch_prices WHERE size_id = (SELECT id FROM cylinder_sizes WHERE label = 'Defense 5kg');
```

**Expect:** the size row, and a `branch_prices` row with `price = 525.00`.
**Say:** "The branch override wins; otherwise the global price is used. Prices are resolved on the server, never trusted from the browser."

---

## 5. Stock: plant delivery

**UI:** Deliveries -> Record delivery (receipt `DEF-R1`, 5 full, 0 empties) on Main Branch.

**SQL:**

```sql
SELECT d.id, d.receipt_no, d.delivery_date, d.is_void,
       i.size_id, i.full_received, i.empties_returned
FROM plant_deliveries d JOIN plant_delivery_items i ON i.delivery_id = d.id
WHERE d.receipt_no = 'DEF-R1';

SELECT ref_type, ref_id, full_change, empty_change, note
FROM stock_movements WHERE ref_type = 'delivery' ORDER BY id DESC LIMIT 3;
```

**Expect:** the delivery header + item, and a `stock_movements` row with `full_change = 5`.
**Say:** "Stock is a ledger. There is no 'stock' counter to drift; on-hand is the SUM of movements."

---

## 6. Stock: adjustment

**UI:** Stock -> Adjustment, reason `Correction`, full `-1`.

**SQL:**

```sql
SELECT id, reason, full_change, empty_change, created_by, created_at
FROM stock_adjustments ORDER BY id DESC LIMIT 1;

SELECT SUM(full_change) AS full_on_hand FROM stock_movements
WHERE branch_id = (SELECT id FROM branches WHERE code = 'MAIN')
  AND size_id = (SELECT id FROM cylinder_sizes WHERE label = 'Defense 5kg');
```

**Expect:** the adjustment row and a reduced ledger balance.

---

## 7. Stock transfer between branches

**UI:** Transfers -> New transfer (Main -> Defense Branch, 2 full). Approve, Ship (as source), Receive (as destination).

**SQL:**

```sql
SELECT t.transfer_no, t.status, t.requested_at, t.approved_at, t.shipped_at, t.received_at
FROM stock_transfers t ORDER BY t.id DESC LIMIT 1;

SELECT b.code AS branch, SUM(m.full_change) AS full
FROM stock_movements m JOIN branches b ON b.id = m.branch_id
WHERE m.ref_type = 'transfer'
GROUP BY b.code ORDER BY b.code;
```

**Expect:** status `received` with all timestamps, and the source ledger negative / destination positive for the same transfer.
**Say:** "Shipping and receiving each post the ledger exactly once, inside a transaction; receiving records the actual counts."

---

## 8. Customer order to delivery (the full chain)

**UI:** log out, log in as `demo1 / customer123`, place a GCash order with reference `DEF-REF-1`.
Then as owner/staff: verify payment, approve, assign rider, mark delivered.

**SQL after the order is placed:**

```sql
SELECT id, order_no, branch_id, customer_id, status, payment_method, payment_status,
       payment_reference, order_date, requested_date, total_amount
FROM orders ORDER BY id DESC LIMIT 1;

SELECT order_id, size_id, qty, unit_price, line_total FROM order_items ORDER BY id DESC LIMIT 2;

SELECT method, reference_no, order_id, sale_id FROM payment_references ORDER BY created_at DESC LIMIT 3;
```

**Expect:** `status = 'pending'`, `payment_status = 'pending_verification'`, the order items, and the reserved reference.

**SQL after verification:**

```sql
SELECT id, payment_status, payment_verified_by, payment_verified_at
FROM orders ORDER BY id DESC LIMIT 1;
```

**Expect:** `verified`, the verifier's user id, a timestamp.

**SQL after delivery:**

```sql
SELECT id, order_no, status, sale_id, rider_id, delivered_at, proof_of_delivery
FROM orders ORDER BY id DESC LIMIT 1;

SELECT id, sale_no, branch_id, customer_id, order_id, active_order_id, total_amount, is_void
FROM sales WHERE id = (SELECT sale_id FROM orders ORDER BY id DESC LIMIT 1);

SELECT ref_type, ref_id, full_change, out_change FROM stock_movements ORDER BY id DESC LIMIT 3;
```

**Expect:** order `delivered` with `sale_id` filled; a `sales` row whose `order_id` points back to the order; sale items; a stock movement with negative full and positive out.
**Say:** "Delivery creates the sale in the same transaction. Two unique keys - `orders.sale_id` and `sales.active_order_id` - make a second sale for the same order impossible at the database level."

---

## 9. Void a sale (never delete)

**UI:** Sales -> Void the sale, with a reason.

**SQL:**

```sql
SELECT id, sale_no, is_void, voided_at, voided_by, void_reason FROM sales WHERE is_void = 1 ORDER BY id DESC LIMIT 1;

SELECT ref_type, ref_id, full_change FROM stock_movements
WHERE ref_type = 'void' ORDER BY id DESC LIMIT 3;
```

**Expect:** the sale still exists with `is_void = 1`, and compensating `void` movements restore the stock.
**Say:** "Financial and stock records are never deleted. A void is an auditable reversal."

---

## 10. Audit trail

**SQL:**

```sql
SELECT id, created_at, user_id, action, entity, entity_id
FROM audit_log ORDER BY id DESC LIMIT 25;

SELECT action, entity, COUNT(*) AS n FROM audit_log GROUP BY action, entity ORDER BY n DESC;
```

**Expect:** the create/update/deactivate/verify/approve/deliver/void actions you just performed.
**Say:** "The audit log is written after the business transaction commits, so a logging failure cannot roll back a real sale."

---

## 11. Integrity checks (the "is it really consistent?" moment)

Run these from `docs/database-audit/DATABASE_VERIFICATION.sql`; every one must
return 0 rows.

```sql
-- no duplicate active sale per order
SELECT active_order_id, COUNT(*) FROM sales WHERE active_order_id IS NOT NULL GROUP BY active_order_id HAVING COUNT(*) > 1;

-- no order linked to a voided sale
SELECT o.id FROM orders o JOIN sales s ON s.id = o.sale_id WHERE s.is_void = 1;

-- no negative stock
SELECT branch_id, size_id, SUM(full_change) FROM stock_movements GROUP BY branch_id, size_id HAVING SUM(full_change) < 0;

-- totals agree with lines and fees
SELECT s.id FROM sales s JOIN sale_items si ON si.sale_id = s.id
GROUP BY s.id, s.subtotal, s.total_amount, s.deposit_total, s.rush_fee, s.outside_zone_fee
HAVING ABS(s.subtotal - SUM(si.line_total)) > 0.01;
```

---

## Likely panel questions

| Question | Answer |
|---|---|
| Why a stock ledger instead of a quantity column? | Auditability, reversals without loss, and concurrency: `stock_locks` + `SELECT ... FOR UPDATE` prevent overselling. |
| How do you prevent two sales for one order? | Two unique keys: `orders.sale_id` and the generated `sales.active_order_id`. The API also maps duplicates to HTTP 409. |
| Why not delete a wrong sale or delivery? | History must survive. Void flags plus compensating movements keep reports and audits correct. |
| Why is `payment_status` on `orders` and not `sales`? | Payment verification is an order-lifecycle concern; a sale is only created when delivery completes, and COD is paid at the doorstep. |
| How do you stop a fired employee from continuing? | `users.is_active = 0` plus a `session_version` bump; every request re-reads the user from the DB. |
| Is the data normalised? | Core entities are (branches, users, customers, sizes, orders/sales + items). Service-area cities are stored as text on the branch for simplicity. |
| Are there missing foreign keys? | `sales.order_id` is the one soft link; orders are never deleted so it cannot orphan. It is documented as a future hardening item. |
| What about the `payments` table? | Legacy history from the earlier prototype; no current code reads or writes it. |
| How is the audit trusted? | It is append-only and records old/new JSON. It is best-effort after commit by design (documented trade-off). |
| Which DB did you test on? | MariaDB 10.4.32 with PHP 8.0.30; the schema targets MySQL 8 / MariaDB 10.4+, and PHP 8.1+ is the deployment target. |

---

## Contingency notes

- If a stock operation is refused with `409 negative_stock`, that is the guard working: the branch does not have enough full cylinders. Show the ledger query.
- If a write is refused with `403 branch_required`, the owner is viewing "All branches"; pick one branch in the switcher for writes.
- If the site shows old behaviour, press `Ctrl+F5` (the built bundle is cached).
