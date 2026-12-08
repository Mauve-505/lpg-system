# Physical Database Model (Actual Schema)

Source of truth: `database/schema.sql` + `database/migrations/*.sql`.
DBMS target: MySQL 8 / MariaDB 10.4+ (InnoDB, `utf8mb4`). Schema sets `time_zone = '+08:00'`.

## Physical implementation notes
- **Engine/charset:** all tables `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.
- **Identity keys:** most tables use `INT AUTO_INCREMENT` PK; high-volume/log tables use `BIGINT AUTO_INCREMENT` (`stock_movements`, `login_attempts`, `phone_verifications`, `audit_log`).
- **Money:** `DECIMAL(10,2)` / `DECIMAL(12,2)` (never float).
- **Booleans:** `TINYINT(1)` with DEFAULT 0/1.
- **Dates/times:** `DATE`, `DATETIME`, `TIME`, `CURRENT_TIMESTAMP` / `ON UPDATE CURRENT_TIMESTAMP` where used.
- **JSON:** `audit_log.old_values/new_values` are `JSON`.
- **Generated column:** `sales.active_order_id` is `INT GENERATED ALWAYS AS (CASE WHEN is_void = 0 AND order_id IS NOT NULL THEN order_id ELSE NULL END) STORED`.
- **Important indexes/uniques:** see table details below.
- **Migration 010 (actual):** adds `sales.active_order_id` + `UNIQUE uq_sales_active_order(active_order_id)` and `UNIQUE uq_orders_sale_id` on `orders(sale_id)`. Preflight blocks conflicting rows.

## Table-by-table physical details

### branches
| Column | Type | Null | Default | Notes |
|---|---|---:|---|---|
| id | INT AI | NO |  | PK |
| name | VARCHAR(100) | NO |  |  |
| code | VARCHAR(20) | NO |  | UNIQUE |
| address | VARCHAR(200) | YES |  |  |
| street/barangay/city/province/region | VARCHAR(160/100/100/100/100) | YES |  |  |
| postal_code | VARCHAR(20) | YES |  |  |
| latitude/longitude | DECIMAL(10,7) | YES |  |  |
| contact_phone | VARCHAR(40) | YES |  |  |
| gcash_number/gcash_account_name | VARCHAR(80/100) | YES |  |  |
| maya_number/maya_account_name | VARCHAR(80/100) | YES |  |  |
| service_area_notes | VARCHAR(500) | YES |  |  |
| service_area_cities | TEXT | YES |  |  |
| operating_hours | VARCHAR(200) | YES |  |  |
| cutoff_time | TIME | YES |  |  |
| max_order_qty | INT | NO | 20 |  |
| rush_fee | DECIMAL(10,2) | NO | 50 |  |
| outside_zone_fee | DECIMAL(10,2) | NO | 0 |  |
| branch_admin_id | INT | YES |  | FK -> users.id SET NULL; INDEX idx_branches_admin |
| is_active | TINYINT(1) | NO | 1 | INDEX idx_branches_active |
| created_by | INT | YES |  | FK -> users.id SET NULL |
| created_at/updated_at | DATETIME | NO | CURRENT_TIMESTAMP / ON UPDATE |  |
FKs added after users table: `fk_branches_created_by`, `fk_branches_admin`.

### customers
PK id INT AI. FK `branch_id` -> branches.id SET NULL. Name/address/contact fields (VARCHAR/DECIMAL as above). `is_active` TINYINT(1) default 1. Indexes: `idx_customers_name`, `idx_customers_active`, `idx_customers_branch`.

### users
PK id INT AI. `username` VARCHAR(50) UNIQUE. `password_hash` VARCHAR(255). `role` ENUM('owner','branch_admin','staff','delivery','customer') default 'staff'. FKs: `customer_id` -> customers.id SET NULL; `branch_id` -> branches.id RESTRICT. Security columns: `must_change_password` TINYINT(1) default 0, `session_version` INT default 1, `is_active` TINYINT(1) default 1, `last_login_at` DATETIME NULL. Indexes: `idx_users_branch`, `idx_users_role_active`.

### login_attempts
PK id BIGINT AI. `action` ENUM('login','signup','password_reset'). `ip` VARCHAR(45), `username` VARCHAR(80) NULL, `success` TINYINT(1), `user_agent` VARCHAR(255), `created_at`. Indexes: (`ip`,`action`,`created_at`), (`username`,`action`,`created_at`). No FK.

### phone_verifications
PK id BIGINT AI. `user_id` FK users.id CASCADE NULL. `phone` VARCHAR(40), `code_hash` CHAR(64), `purpose` ENUM('signup','phone_change','password_reset'), `attempts` TINYINT default 0, `expires_at`, `consumed_at`. Index (`phone`,`purpose`,`expires_at`).

### cylinder_sizes
PK id INT AI. `label` VARCHAR(30) UNIQUE. `selling_price` DECIMAL(10,2) default 0. `deposit_amount` DECIMAL(10,2) default 0. `valve_type` ENUM('snap_on','pol','both','unspecified') default 'unspecified'. `is_active` TINYINT(1) default 1.

### branch_prices
Composite PK (`branch_id`,`size_id`). `price` DECIMAL(10,2) NOT NULL. `updated_by` FK users SET NULL. FKs to branches/sizes CASCADE.

### stock_movements
PK id BIGINT AI. FKs: branch_id RESTRICT, size_id RESTRICT, created_by SET NULL. `move_date` DATE. `ref_type` ENUM('delivery','sale','adjustment','transfer','opening','void'). `ref_id` INT NOT NULL (polymorphic, no FK). `full_change/empty_change/out_change` INT defaults 0. `note` VARCHAR(200). Indexes: (`branch_id`,`size_id`,`move_date`), (`ref_type`,`ref_id`).

### stock_locks
Composite PK (`branch_id`,`size_id`). `updated_at` DATETIME auto-update. FKs to branches/sizes CASCADE. Used with `SELECT ... FOR UPDATE`.

### plant_deliveries / plant_delivery_items
`plant_deliveries`: PK id; FK branch RESTRICT, received_by RESTRICT, voided_by SET NULL. `receipt_no` VARCHAR(50), UNIQUE (`branch_id`,`receipt_no`). Void fields. Index (`branch_id`,`delivery_date`).
`plant_delivery_items`: PK id; FK delivery_id CASCADE, size_id RESTRICT. `full_received`/`empties_returned` INT default 0.

### sales / sale_items
`sales`: PK id; `sale_no` VARCHAR(30) UNIQUE NULL. FKs branch RESTRICT, customer SET NULL, created_by RESTRICT, voided_by SET NULL. `order_id` INT NULL (no FK). `active_order_id` generated STORED as `CASE WHEN is_void=0 AND order_id IS NOT NULL THEN order_id ELSE NULL END`, UNIQUE `uq_sales_active_order`. Payment/totals/fee columns as DECIMAL/ENUM/TINYINT. `idempotency_key` VARCHAR(80) UNIQUE NULL. Indexes: (`branch_id`,`sale_date`), (`customer_id`), (`payment_method`,`payment_reference`).
`sale_items`: PK id; FK sale_id CASCADE, size_id RESTRICT. qty INT, unit_price/line_total/deposit_amount DECIMAL, empties_received INT.

### payments
PK id. FKs branch RESTRICT, customer RESTRICT, created_by RESTRICT, voided_by SET NULL. `payment_no` UNIQUE NULL. `amount` DECIMAL(12,2). `method` ENUM('cash','gcash','maya','bank','other'). Void fields. Indexes (`branch_id`,`payment_date`), (`customer_id`).

### stock_adjustments
PK id. FKs branch RESTRICT, size_id RESTRICT, created_by RESTRICT, voided_by SET NULL. `reason` VARCHAR(50), `full_change/empty_change` INT, void fields. Index (`branch_id`,`adj_date`).

### orders / order_items
`orders`: PK id; `order_no` UNIQUE NULL. FKs branch RESTRICT, customer RESTRICT, sale_id -> sales SET NULL (UNIQUE `uq_orders_sale_id`), rider/payment_verified_by/created_by SET NULL. Status/payment ENUMs. Delivery address snapshot columns + lat/lng DECIMAL(10,7). Fee/total DECIMAL columns. `idempotency_key` UNIQUE NULL. Legacy `size_id`/`qty` nullable kept for backward compatibility. Indexes: (`branch_id`,`status`), (`customer_id`,`created_at`), (`payment_method`,`payment_reference`).
`order_items`: PK id; FKs order_id CASCADE, size_id RESTRICT.

### payment_references
Composite PK (`method`,`reference_no`). `method` ENUM('gcash','maya'). `order_id` FK orders CASCADE NULL UNIQUE (`uq_payment_ref_order`), `sale_id` FK sales CASCADE NULL UNIQUE (`uq_payment_ref_sale`). Prevents reference reuse across orders/sales.

### stock_transfers / stock_transfer_items
`stock_transfers`: PK id. `transfer_no` UNIQUE. FKs from/to branches RESTRICT; requested_by RESTRICT; approved/shipped/received/cancelled_by SET NULL. Status ENUM requested/approved/in_transit/received/cancelled. timestamps/reason/shortage_note. `idempotency_key` UNIQUE NULL. Indexes (`from_branch_id`,`status`), (`to_branch_id`,`status`).
`stock_transfer_items`: PK id. FK transfer CASCADE, size RESTRICT. `qty_full/qty_empty` INT default 0; `received_full/received_empty` INT NULL.

### audit_log
PK id BIGINT AI. FKs user_id SET NULL, branch_id SET NULL. `action`/`entity` VARCHAR(50), `entity_id` VARCHAR(50) NULL. `old_values/new_values` JSON NULL. `ip` VARCHAR(45). Indexes (`entity`,`entity_id`), (`branch_id`,`created_at`).

### schema_migrations
`version` VARCHAR(50) PK, `applied_at` DATETIME default current timestamp.

## Physical ER diagram
See `er-diagrams.md` (Physical section).
