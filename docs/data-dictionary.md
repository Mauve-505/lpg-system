# Data Dictionary / ERD (Defense)

## Entity Relationship Summary (text ERD)
- `branches` 1---* `users` (staff/branch_admin/delivery assigned via `users.branch_id`; owner has NULL)
- `branches` 1---* `customers` (optional home branch)
- `customers` 1---0..1 `users` (customer login linked by `users.customer_id`)
- `branches` 1---* `branch_prices` *---1 `cylinder_sizes`
- `branches` 1---* `stock_movements` *---1 `cylinder_sizes` (ledger; references sales/deliveries/adjustments/transfers/orders by ref fields)
- `branches` 1---* `sales` 1---* `sale_items` *---1 `cylinder_sizes`
- `customers` 1---* `sales` / `orders`
- `orders` 1---* `order_items` *---1 `cylinder_sizes`
- `orders` 0..1---0..1 `sales` (delivery creates sale; `orders.sale_id` unique; `sales.active_order_id` generated unique when sale not void)
- `branches` 1---* `plant_deliveries` 1---* `plant_delivery_items`
- `branches` 1---* `stock_adjustments` *---1 `cylinder_sizes`
- `branches` (from/to) 1---* `stock_transfers` 1---* `stock_transfer_items`
- `users` 1---* `audit_log` (actor)
- `payment_references` stores unique GCash/Maya references (linked to order/sale)

## Tables (key columns)

### branches
- `id` PK. `name`, unique `code`, address/contact fields, GCash/Maya account fields.
- Service/order rules: `service_area_notes/cities`, `operating_hours`, `cutoff_time`, `max_order_qty`, `rush_fee`, `outside_zone_fee`.
- `branch_admin_id` FK users (nullable), `is_active`, `created_by`, timestamps.

### users
- `id` PK, identity fields, unique `username`, `password_hash`.
- `role` ENUM: owner, branch_admin, staff, delivery, customer.
- `branch_id` FK branches (required for branch roles), `customer_id` FK customers (customer role).
- Security state: `must_change_password`, `session_version`, `is_active`, `last_login_at`.

### customers
- `id` PK, optional `branch_id`, name/contact/address fields, `is_active`, timestamps.

### cylinder_sizes
- `id` PK, `label`, default `selling_price`, `valve_type`, `is_active`.

### branch_prices
- Unique (`branch_id`,`size_id`), `price`. Per-branch selling price override/default.

### stock_movements (inventory ledger)
- `id` PK, `branch_id`, `move_date`, `size_id`.
- `ref_type` (`delivery`,`sale`,`adjustment`,`transfer`,`opening`,`void`), `ref_id`.
- Deltas: `full_change`, `empty_change`, `out_change`. `note`, `created_by`, `created_at`.
- Stock on hand = SUM of deltas by branch/size. Rows are append-only; reversals add compensating movements.

### stock_locks
- PK (`branch_id`,`size_id`) used for transaction locking to prevent concurrent stock races.

### plant_deliveries / plant_delivery_items
- Delivery header: branch/date/supplier/reference/note/void fields. Items: size, qty_full_received, qty_empty_returned.

### sales / sale_items
- Sale header: branch/date/customer/payment fields, totals/fees, `order_id` (nullable), `is_void`, audit fields.
- `active_order_id` STORED generated column (`order_id` when not void) with UNIQUE `uq_sales_active_order` (prevents duplicate active sale per order).
- Items: size, qty, unit_price, empties_received, deposit_amount, line_total.

### orders / order_items
- Order header: branch/customer/status/payment/verification/rider/schedule/totals/fees.
- `sale_id` UNIQUE (`uq_orders_sale_id`) links delivered order to sale.
- Items: size, qty, unit_price, deposit_amount, line_total.

### payment_references
- Unique (`method`,`reference_no`) across orders/sales for GCash/Maya reference reuse prevention.

### stock_adjustments
- Manual stock correction record (branch/date/size/deltas/reason/void fields).

### stock_transfers / stock_transfer_items
- Transfer workflow: requested/approved/in_transit/received/cancelled; source/destination branches; quantities and receipt/shortage fields.

### audit_log
- Actor/action/entity/before/after JSON, branch, IP, timestamp.

### login_attempts / phone_verifications
- Login/signup throttling records; OTP challenges (hashed code, expiry, attempts, consumed).

### schema_migrations
- Applied migration versions/timestamps.

## Integrity Controls (defense highlights)
- Foreign keys on core relations (InnoDB).
- Unique: usernames, branch codes, payment references, active sale per order, one sale link per order.
- Transaction + row locks for stock-sensitive operations.
- Void/reversal pattern preserves history and inventory audit trail.
