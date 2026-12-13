# Business Entities

Source of truth: `database/schema.sql` (verified against a live MariaDB 10.4.32
instance). Notation: `PK` primary key, `FK` foreign key, `UQ` unique.

All tables are InnoDB, `utf8mb4`, timestamps are `DATETIME` in Asia/Manila.
Money is `DECIMAL` (never float). Flags are `TINYINT(1)`.

```
branches ─┬─< users (branch_id) ── customers (customer_id) >─ customers
          ├─< customers (home branch)
          ├─< branch_prices >─ cylinder_sizes
          ├─< stock_movements >─ cylinder_sizes
          ├─< plant_deliveries ─< plant_delivery_items
          ├─< sales ─< sale_items
          ├─< payments (legacy)
          ├─< stock_adjustments
          ├─< orders ─< order_items
          └─< stock_transfers ─< stock_transfer_items

orders ──1:1── sales          (orders.sale_id UQ, sales.active_order_id UQ)
orders/sales ──< payment_references
audit_log ─> users, branches
```

## 1. Organisation and identity

### `branches`
- **Purpose:** a physical LPG outlet/branch. Receives orders, holds stock, has its own prices, fees, cutoff time and GCash/Maya accounts.
- **PK:** `id` INT AUTO_INCREMENT.
- **FK:** `branch_admin_id -> users.id` (SET NULL), `created_by -> users.id` (SET NULL). Circular with `users`, so both are added by a later `ALTER TABLE`.
- **Key attributes:** `name` VARCHAR(100) NOT NULL, `code` VARCHAR(20) NOT NULL **UQ**, structured address (`address`, `street`, `barangay`, `city`, `province`, `region`, `postal_code`), `latitude`/`longitude` DECIMAL(10,7), `contact_phone`, `gcash_number`/`gcash_account_name`, `maya_number`/`maya_account_name`, `service_area_notes`, `service_area_cities` TEXT, `operating_hours`, `cutoff_time` TIME, `max_order_qty` INT NOT NULL DEFAULT 20, `rush_fee` DECIMAL(10,2) DEFAULT 50, `outside_zone_fee` DECIMAL(10,2) DEFAULT 0, `is_active` TINYINT(1) DEFAULT 1.
- **Constraints:** `code` unique; `is_active` indexed; `branch_admin_id` indexed.
- **Relationships:** parent of customers, prices, stock movements, deliveries, sales, adjustments, orders, transfers, audit rows.

### `users`
- **Purpose:** every login account: `owner`, `branch_admin`, `staff`, `delivery`, `customer`.
- **PK:** `id`.
- **FK:** `customer_id -> customers.id` (SET NULL), `branch_id -> branches.id` (RESTRICT).
- **Key attributes:** `username` VARCHAR(50) NOT NULL **UQ**, `password_hash` VARCHAR(255) NOT NULL (bcrypt), `role` ENUM NOT NULL DEFAULT 'staff', `must_change_password` TINYINT(1), `session_version` INT DEFAULT 1 (bumped to invalidate sessions), `is_active` TINYINT(1) DEFAULT 1, `last_login_at`, person-name columns.
- **Constraints:** `username` unique; `(role, is_active)` indexed; `branch_id` indexed.
- **Rules:** staff-type roles must have an active branch; customers must have an active linked customer; inactive users cannot log in and their sessions are destroyed on the next request.

### `customers`
- **Purpose:** customer master record (person or store) with delivery address.
- **PK:** `id`.
- **FK:** `branch_id -> branches.id` (SET NULL) - optional home branch.
- **Key attributes:** `name` NOT NULL, structured name and address columns, `contact`, `latitude`/`longitude`, `is_active`.
- **Constraints:** `name`, `is_active`, `branch_id` indexed.
- **Rules:** public signup creates a customer with no home branch; staff-created customers belong to their branch; address/contact fields are shared across branches.

### `login_attempts`
- **Purpose:** rate limiting and audit of authentication attempts.
- **PK:** `id` BIGINT.
- **FK:** none.
- **Key attributes:** `action` ENUM('login','signup','password_reset'), `ip`, `username`, `success`, `user_agent`, `created_at`.
- **Constraints:** indexes `(ip, action, created_at)` and `(username, action, created_at)`.

### `phone_verifications`
- **Purpose:** OTP codes for signup, phone change and password reset (SMS provider is a documented stub).
- **PK:** `id`.
- **FK:** `user_id -> users.id` (CASCADE).
- **Key attributes:** `phone`, `code_hash` CHAR(64), `purpose` ENUM, `attempts`, `expires_at`, `consumed_at`.

## 2. Product catalogue

### `cylinder_sizes`
- **Purpose:** LPG cylinder products (e.g. 11kg, 22kg, 50kg).
- **PK:** `id`.
- **FK:** none.
- **Key attributes:** `label` VARCHAR(30) NOT NULL **UQ**, `selling_price` DECIMAL(10,2), `deposit_amount` DECIMAL(10,2), `valve_type` ENUM('snap_on','pol','both','unspecified'), `is_active`.
- **Rules:** sizes are deactivated, never hard-deleted. The schema seeds 11kg/22kg/50kg with placeholder prices.

### `branch_prices`
- **Purpose:** per-branch price override; falls back to `cylinder_sizes.selling_price`.
- **PK:** (`branch_id`, `size_id`) composite.
- **FK:** `branch_id -> branches.id` (CASCADE), `size_id -> cylinder_sizes.id` (CASCADE), `updated_by -> users.id` (SET NULL).
- **Key attributes:** `price` DECIMAL(10,2) NOT NULL, `updated_at`.
- **Rules:** owner-only writes; server-side pricing uses the override when present.

## 3. Inventory (ledger-based)

### `stock_movements`
- **Purpose:** the authoritative, append-only stock ledger. On-hand stock is always `SUM(...)`, never a stored counter.
- **PK:** `id` BIGINT.
- **FK:** `branch_id -> branches.id` (RESTRICT), `size_id -> cylinder_sizes.id` (RESTRICT), `created_by -> users.id` (SET NULL).
- **Key attributes:** `move_date` DATE, `ref_type` ENUM('delivery','sale','adjustment','transfer','opening','void'), `ref_id` INT (polymorphic), `full_change`, `empty_change`, `out_change` INT, `note`.
- **Constraints:** index `(branch_id, size_id, move_date)`, `(ref_type, ref_id)`.
- **Rules:** rows are never updated or deleted; corrections are compensating rows. Stock can never go negative (enforced under lock).

### `stock_locks`
- **Purpose:** one row per branch+size, used with `SELECT ... FOR UPDATE` so concurrent sales cannot oversell.
- **PK:** (`branch_id`, `size_id`).
- **FK:** both CASCADE to branches / cylinder_sizes.

### `plant_deliveries`
- **Purpose:** supplier/plant delivery receipts (stock in).
- **PK:** `id`.
- **FK:** `branch_id` (RESTRICT), `received_by -> users.id` (RESTRICT), `voided_by -> users.id` (SET NULL).
- **Key attributes:** `delivery_date`, `receipt_no`, `supplier`, `is_void`, `voided_at`, `void_reason`.
- **Constraints:** **UQ** (`branch_id`, `receipt_no`) - no duplicate receipt per branch.

### `plant_delivery_items`
- **Purpose:** line items of a plant delivery.
- **PK:** `id`. **FK:** `delivery_id -> plant_deliveries.id` (CASCADE), `size_id -> cylinder_sizes.id` (RESTRICT).
- **Attributes:** `full_received`, `empties_returned`.

### `stock_adjustments`
- **Purpose:** manual corrections (opening count, damaged, lost, correction, other) with a void trail.
- **PK:** `id`. **FK:** branch, size, `created_by`, `voided_by`.
- **Attributes:** `reason` VARCHAR(50) NOT NULL, `note`, `full_change`, `empty_change`, `is_void`, void fields.

### `stock_transfers`
- **Purpose:** inter-branch transfer header with a state machine `requested -> approved -> in_transit -> received`, or `cancelled`.
- **PK:** `id`.
- **FK:** `from_branch_id`/`to_branch_id -> branches.id` (RESTRICT), `requested_by`, `approved_by`, `shipped_by`, `received_by`, `cancelled_by -> users.id`.
- **Key attributes:** `transfer_no` **UQ**, `status` ENUM, `idempotency_key` **UQ**, per-state timestamps, `cancel_reason`, `shortage_note`.
- **Rules:** shipping posts the source ledger once; receiving posts the destination ledger once; cancellation returns in-transit stock to the source.

### `stock_transfer_items`
- **Purpose:** transfer lines and actual received counts.
- **PK:** `id`. **FK:** `transfer_id` (CASCADE), `size_id` (RESTRICT).
- **Attributes:** `qty_full`, `qty_empty`, `received_full`/`received_empty` (NULL until received).

## 4. Sales

### `sales`
- **Purpose:** sale header (walk-in sale or the sale created when an order is delivered).
- **PK:** `id`.
- **FK:** `branch_id` (RESTRICT), `customer_id` (SET NULL), `created_by` (RESTRICT), `voided_by` (SET NULL).
- **Key attributes:** `sale_no` **UQ**, `sale_date`, `payment_method` ENUM('cash','gcash','maya'), `payment_reference`, `idempotency_key` **UQ**, money totals (`subtotal`, `deposit_total`, `rush_fee`, `outside_zone_fee`, `total_amount`), `order_id`, `active_order_id` GENERATED STORED, `is_void`, void fields.
- **Constraints:** **UQ** `active_order_id` (one non-void sale per order), **UQ** `sale_no`, **UQ** `idempotency_key`.
- **Rules:** sales are voided, never deleted; a void reverses stock and reconciles the order.

### `sale_items`
- **Purpose:** sale lines with the price locked at sale time.
- **PK:** `id`. **FK:** `sale_id` (CASCADE), `size_id` (RESTRICT).
- **Attributes:** `qty`, `unit_price`, `empties_received`, `deposit_amount`, `line_total`.

### `payments` (legacy)
- **Purpose:** customer payment history from the pre-prepaid prototype. No current PHP code reads or writes it.
- **PK:** `id`. **FK:** branch, customer, `created_by`, `voided_by`.
- **Attributes:** `payment_no` **UQ**, `amount`, `method` ENUM('cash','gcash','maya','bank','other'), `reference_no`, void fields.
- **Note:** kept for historical records; do not delete rows.

## 5. Customer orders and payment verification

### `orders`
- **Purpose:** customer order header (multi-size), payment state, delivery address and fulfilment links.
- **PK:** `id`.
- **FK:** `branch_id` (RESTRICT), `customer_id` (RESTRICT), `sale_id -> sales.id` (SET NULL, **UQ**), `rider_id` (SET NULL), `created_by` (SET NULL), `payment_verified_by` (SET NULL).
- **Key attributes:** `order_no` **UQ**, `payment_method` ENUM, `payment_reference`, `payment_status` ENUM('unpaid','pending_verification','verified','rejected','paid') DEFAULT 'unpaid', `payment_verified_at`, `idempotency_key` **UQ**, `status` ENUM('pending','approved','delivered','cancelled') DEFAULT 'pending', `order_date` DATE NOT NULL, `requested_date`, `time_slot`, delivery address columns + `delivery_latitude`/`delivery_longitude`, `valve_type` ENUM, rush/outside-zone flags and fees, money totals, `rider_id`, `proof_of_delivery`, `delivered_at`, legacy `size_id`/`qty`.
- **Constraints:** **UQ** `sale_id`, **UQ** `order_no`, **UQ** `idempotency_key`; indexes `(branch_id, status)`, `(customer_id, created_at)`, `(payment_method, payment_reference)`.
- **Rules:** prices are computed server-side and locked at creation; approval/delivery require GCash/Maya payment to be verified; delivery creates exactly one sale.

### `order_items`
- **Purpose:** order lines.
- **PK:** `id`. **FK:** `order_id` (CASCADE), `size_id` (RESTRICT).
- **Attributes:** `qty`, `unit_price`, `deposit_amount`, `line_total`.

### `payment_references`
- **Purpose:** global registry that makes a GCash/Maya reference usable by at most one order or sale.
- **PK:** (`method`, `reference_no`).
- **FK:** `order_id -> orders.id` (CASCADE), `sale_id -> sales.id` (CASCADE).
- **Constraints:** **UQ** `order_id`, **UQ** `sale_id`.
- **Rules:** a reference cannot be recycled across orders or sales.

## 6. Governance

### `audit_log`
- **Purpose:** who did what, with before/after values.
- **PK:** `id` BIGINT.
- **FK:** `user_id -> users.id` (SET NULL), `branch_id -> branches.id` (SET NULL).
- **Attributes:** `action` VARCHAR(50), `entity` VARCHAR(50), `entity_id` VARCHAR(50), `old_values` JSON, `new_values` JSON, `ip`, `created_at`.
- **Rules:** append-only; written best-effort after the business transaction commits.

### `schema_migrations`
- **Purpose:** migration bookkeeping.
- **PK:** `version` VARCHAR(50). **Attributes:** `applied_at`.

## 7. Business rules reflected in the schema

1. **Stock is a ledger.** On-hand = `SUM(stock_movements)` per branch/size; `stock_locks` serialises concurrent writes.
2. **Financial and stock records are never deleted.** Void/cancel flags plus compensating movements preserve history.
3. **One sale per order, one order per sale.** Enforced twice: `orders.sale_id` UQ and `sales.active_order_id` UQ (generated column).
4. **Payment references are globally unique** across orders and sales.
5. **Prices are server-authoritative** (`branch_prices` override, otherwise `cylinder_sizes.selling_price`) and copied into `order_items`/`sale_items`.
6. **Branch scoping.** Staff-type users belong to exactly one branch; the branch is read from the database, never trusted from the client.
7. **Prepaid only.** COD becomes `paid` on delivery; GCash/Maya require a submitted reference and staff verification.
8. **Transfers are double-entry.** Source and destination ledgers are written once each, in a transaction.
9. **Logical deactivation.** Users, customers, branches and sizes have `is_active` and are disabled, not deleted.
