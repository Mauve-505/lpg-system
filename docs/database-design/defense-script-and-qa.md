# Database Design Defense Script and Q&A

## 1) Concise presentation script (3-5 minutes)

### Opening
"Our LPG Distributor System uses MySQL/MariaDB (InnoDB) with a PHP API and React frontend. I will explain our database in three levels: conceptual, logical, and physical."

### Conceptual (what the business needs)
"At the conceptual level, we modeled real business entities. A **Branch** sells LPG and holds inventory. **Cylinder Sizes** are product types like 11kg. **Customers** place **Orders**; orders have **Order Items**. When an order is delivered, it becomes/links to a **Sale** with **Sale Items**. Inventory is tracked by **Stock Movements** (a ledger) and protected by **Stock Locks** during concurrent transactions. **Plant Deliveries** add stock from supplier; **Stock Adjustments** correct stock; **Stock Transfers** move stock between branches. **Users** are system accounts with roles (owner, branch admin, staff, delivery, customer). **Payment References** prevent reused GCash/Maya references. **Audit Log** records important actions. We also have security/support tables: login attempts and phone verifications."

### Logical (how data is organized)
"At the logical level, we defined primary keys, foreign keys, and cardinalities. Examples: one branch has many users/orders/sales; one order has many order items; one customer can place many orders. `branch_prices` resolves the many-to-many between branches and cylinder sizes. `stock_locks` uses a composite key (`branch_id`,`size_id`). We normalized repeating groups into item tables (order_items, sale_items, delivery items, transfer items). We kept snapshot fields like sale totals and unit prices for historical accuracy. Some references are polymorphic/logical only, such as `stock_movements.ref_type/ref_id` and `audit_log.entity/entity_id`, so they are not physical foreign keys."

### Physical (actual MySQL implementation)
"At the physical level, all tables use InnoDB and utf8mb4. We use INT auto-increment primary keys, BIGINT for high-volume logs. Money uses DECIMAL, not float. Statuses use ENUM. Timestamps use DATETIME. `audit_log` uses JSON for old/new values. A key physical control is `sales.active_order_id`, a generated stored column that is NULL for voided or non-order sales and equal to `order_id` for active sales; a unique index prevents two active sales for the same order. `orders.sale_id` is also unique. Migration 010 adds these constraints and includes a preflight check that refuses to run when conflicting data exists."

### Closing example (workflow)
"For example, a customer places an order: rows go into `orders` and `order_items`. Staff verifies payment and delivers it in a transaction: we lock stock, insert a `sales` row and `sale_items`, insert negative/positive `stock_movements`, and update the order to delivered with `sale_id`. If the sale is voided, we insert compensating movements and reconcile the order back to approved. This keeps inventory accurate and auditable."

## 2) Important design decisions to explain
- **Ledger over mutable stock balance:** stock is derived from `stock_movements` for auditability and easy reversal.
- **Transactions + row locks:** prevents overselling during concurrent sales/deliveries.
- **Snapshot pricing/totals:** historical sales/orders keep the price used at that time.
- **Void instead of delete:** preserves financial and inventory history.
- **Generated unique active link:** prevents duplicate active sale per order without deleting historical voided rows.
- **Polymorphic movement reference:** flexible ledger source (`delivery/sale/adjustment/transfer/opening/void`) with application-managed integrity.

## 3) Normalization examples
- **1NF:** order can contain multiple items, so items are in `order_items`, not repeated columns in `orders`.
- **2NF:** `branch_prices` key is (`branch_id`,`size_id`); `price` depends on both.
- **3NF:** customer contact/address stored in `customers`, not repeated in every order except delivery snapshot fields needed for historical delivery record.
- **Controlled denormalization:** `orders.total_amount`, `sales.total_amount`, `*_items.line_total` are stored snapshots for history/reporting.

## 4) Professor Q&A (suggested answers)

**Q: What is the difference between conceptual, logical, and physical models?**
A: Conceptual shows business entities and relationships. Logical defines tables/entities, attributes, PK/FK, cardinalities, and normalization rules. Physical shows the actual MySQL implementation: data types, lengths, nullability, defaults, indexes, constraints, engine, and MySQL-specific features like generated columns.

**Q: Why is `stock_movements` important?**
A: It is the inventory ledger. Every stock-in/out/adjustment/void writes a movement row. Current stock is computed as SUM of movement deltas, which makes the audit trail clear and supports reversals.

**Q: Why does `stock_movements.ref_id` have no foreign key?**
A: It is polymorphic: `ref_type` tells which table/business object it refers to (sale, delivery, adjustment, transfer, etc.). MySQL cannot enforce one FK to multiple parent tables. Integrity is enforced by application transactions.

**Q: Why is there both `orders.sale_id` and `sales.order_id`?**
A: `orders.sale_id` is the physical FK to the sale created for delivery. `sales.order_id` keeps historical linkage to the originating order. Because active sale/order linkage must be one-to-one only for non-void sales, we use `sales.active_order_id` (generated stored) with a unique index and keep `sales.order_id` without a direct FK.

**Q: How do you prevent two active sales for one order?**
A: The DB has `active_order_id` generated as order_id only when `is_void=0` and order_id is not null, with `UNIQUE uq_sales_active_order`. The API also handles conflicts as HTTP 409.

**Q: Is the schema fully normalized?**
A: It is normalized to practical 3NF for core entities. We intentionally denormalize/snapshot totals, prices, and delivery addresses to preserve historical business records and simplify reporting.

**Q: Why use DECIMAL for money?**
A: DECIMAL avoids floating-point rounding errors, which is important for prices, totals, fees, and deposits.

**Q: Why use InnoDB?**
A: InnoDB supports transactions, row-level locks, and foreign keys, which are required for stock/order integrity.

**Q: What happens if MySQL is unavailable?**
A: The API returns a DB/server error; transactional operations do not partially commit. The test/seed scripts also fail with connection errors.

**Q: What is the difference between stock adjustment and stock movement?**
A: Stock adjustment is a business record explaining why stock changed manually. Stock movement is the ledger row that actually affects inventory totals; adjustments create movement rows.
