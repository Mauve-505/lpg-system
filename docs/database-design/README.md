# Database Design and Modeling (LPG Distributor System)

This document is based on the actual implementation in `database/schema.sql`, migrations in `database/migrations/`, and the PHP handlers in `api/src/handlers/`.

## 1. What the three models mean

| Model | Focus | Question it answers | In this project |
|---|---|---|---|
| Conceptual | Business meaning | What real-world things exist and how do they relate? | Branches, customers, users, orders, sales, stock, transfers, etc. |
| Logical | Structure (DBMS-independent) | What entities/attributes/keys/relationships are needed? | Tables/entities, PK/FK, cardinalities, normalization, constraints. |
| Physical | Actual MySQL/MariaDB implementation | How is it stored and enforced in the real DB? | Exact columns/types/nullability/defaults/indexes/FKs/engine/generated column. |

## 2. Conceptual Database Model

### 2.1 Business entities
| Entity | Purpose |
|---|---|
| Branch | A physical LPG branch/store location. Owns stock, prices, staff, orders, sales, deliveries, transfers. |
| User | A system account. Roles: owner, branch_admin, staff, delivery, customer. |
| Customer | A customer profile (name/contact/address). May optionally have a login account. |
| Cylinder Size | A sellable LPG cylinder type/size (e.g., 11kg) with default price/deposit metadata. |
| Branch Price | The selling price of a cylinder size at a specific branch. |
| Stock Movement | A ledger entry that changes inventory (full/empty/out counts) for a branch+size. |
| Stock Lock | A concurrency-control row per branch+size used to lock inventory during transactions. |
| Plant Delivery | Stock received from supplier/plant into a branch (stock-in). |
| Plant Delivery Item | Line item: which cylinder size and quantities were received/returned. |
| Sale | A completed sales transaction (walk-in or order-delivery sale). |
| Sale Item | Line item in a sale (size, qty, unit price, empties, deposit). |
| Order | A customer order request and its fulfillment/payment state. |
| Order Item | Line item in an order. |
| Payment Reference | A GCash/Maya reference number reserved so it cannot be reused. |
| Payment | A recorded payment entry (table exists in schema; current workflows mainly track order/sale payment state). |
| Stock Adjustment | Manual inventory correction (damage/loss/audit/opening correction etc.). |
| Stock Transfer | Movement of cylinders between two branches (request-to-receive workflow). |
| Stock Transfer Item | Line item in a transfer (requested and received quantities). |
| Audit Log | Security/business audit trail of important actions. |
| Login Attempt | Rate-limiting/security record for login/signup attempts. |
| Phone Verification | OTP challenge record for phone verification (design stub; hashed code). |
| Schema Migration | Applied migration version record. |

### 2.2 Conceptual relationships and cardinalities (business rules)
- **Branch 1..* User (branch roles)**: a branch has many staff/admin/delivery users; a branch-role user belongs to exactly one branch. Owner is not branch-bound.
- **Branch 0..1 Branch Admin User**: a branch may have one assigned branch admin (`branch_admin_id`).
- **Branch 1..* Customer (optional home branch)**: a customer may belong to one branch or none (public signup can start with no home branch).
- **Customer 0..1 User (login)**: a customer may have one login account; customer users have one customer profile.
- **Branch *..* Cylinder Size through Branch Price**: each branch sets/uses a price per cylinder size.
- **Branch 1..* Stock Movement**; **Cylinder Size 1..* Stock Movement**: inventory changes are recorded per branch and size.
- **Branch + Cylinder Size 1..1 Stock Lock**: one lock row per branch/size.
- **Branch 1..* Plant Delivery 1..* Plant Delivery Item *..1 Cylinder Size**.
- **Branch 1..* Sale 1..* Sale Item *..1 Cylinder Size**.
- **Customer 0..* Sale**: a sale may be walk-in (no customer) or linked to a customer.
- **Customer 1..* Order 1..* Order Item *..1 Cylinder Size** (customer places orders).
- **Branch 1..* Order**.
- **Order 0..1 Sale** (delivery fulfillment): a delivered order may create/link to one sale; one active (non-void) sale may be linked to one order. A voided sale may remain historically linked by `order_id`, but not as active link.
- **Order/Sale 0..1 Payment Reference** (GCash/Maya): a reference belongs to one order or one sale and cannot be reused.
- **Branch 1..* Stock Adjustment *..1 Cylinder Size**.
- **Branch (from) 1..* Stock Transfer *..1 Branch (to)**; transfer has 1..* Stock Transfer Items *..1 Cylinder Size.
- **User 0..* Audit Log / actions**: users create/void/approve/deliver records; audit log stores actor.
- **User 0..* Phone Verification / Login Attempt** (security records).

### 2.3 Conceptual ER diagram
See `er-diagrams.md` (Conceptual section).

## 3. Logical Database Model

### 3.1 Logical entities and keys
| Entity (table) | Primary key | Main foreign keys / references |
|---|---|---|
| branches | id | branch_admin_id -> users.id (nullable); created_by -> users.id (nullable) |
| customers | id | branch_id -> branches.id (nullable) |
| users | id | branch_id -> branches.id; customer_id -> customers.id |
| cylinder_sizes | id | none |
| branch_prices | (branch_id,size_id) composite PK | branch_id -> branches; size_id -> cylinder_sizes; updated_by -> users |
| stock_movements | id (BIGINT) | branch_id -> branches; size_id -> cylinder_sizes; created_by -> users; (ref_type,ref_id) logical polymorphic reference (no FK) |
| stock_locks | (branch_id,size_id) composite PK | branch_id -> branches; size_id -> cylinder_sizes |
| plant_deliveries | id | branch_id -> branches; received_by/voided_by -> users |
| plant_delivery_items | id | delivery_id -> plant_deliveries; size_id -> cylinder_sizes |
| sales | id | branch_id->branches; customer_id->customers; created_by/voided_by->users; order_id logical ref to orders (NO FK) |
| sale_items | id | sale_id -> sales; size_id -> cylinder_sizes |
| payments | id | branch_id->branches; customer_id->customers; created_by/voided_by->users |
| stock_adjustments | id | branch_id->branches; size_id->cylinder_sizes; created_by/voided_by->users |
| orders | id | branch_id->branches; customer_id->customers; sale_id->sales; rider_id/payment_verified_by/created_by->users |
| order_items | id | order_id -> orders; size_id -> cylinder_sizes |
| payment_references | (method,reference_no) composite PK | order_id -> orders; sale_id -> sales |
| stock_transfers | id | from_branch_id/to_branch_id -> branches; requested/approved/shipped/received/cancelled_by -> users |
| stock_transfer_items | id | transfer_id -> stock_transfers; size_id -> cylinder_sizes |
| audit_log | id (BIGINT) | user_id -> users; branch_id -> branches; entity/entity_id logical polymorphic reference (no FK) |
| login_attempts | id (BIGINT) | none (stores username/IP; no FK) |
| phone_verifications | id (BIGINT) | user_id -> users (nullable) |
| schema_migrations | version (PK) | none |

### 3.2 Important logical constraints
- **Role-branch rule**: owner has no branch; branch_admin/staff/delivery must belong to an active branch (enforced in app; DB has nullable branch_id + FK but not a role CHECK constraint).
- **Customer login rule**: customer user must have `customer_id`; enforced in app.
- **Order-sale cardinality**: at most one active sale per order (`uq_sales_active_order` generated unique) and at most one order per sale (`orders.sale_id` unique). `sales.order_id` is kept for history even when voided.
- **Payment reference uniqueness**: (`method`,`reference_no`) unique across references table; also unique per order/sale.
- **No negative stock**: enforced by transaction + lock + application checks (not a DB CHECK constraint).
- **Status workflows**: order/transfer/payment statuses are ENUM/state-machine constrained in app and DB ENUMs.
- **Void/reversal**: sales/deliveries/adjustments/payments/transfers use void/cancel fields and compensating stock movements; records are not hard-deleted.

### 3.3 Normalization
- **1NF**: Atomic columns; repeating groups moved to child tables (`sale_items`, `order_items`, `plant_delivery_items`, `stock_transfer_items`, `stock_movements`).
- **2NF**: Non-key attributes depend on whole key. Composite-key tables (`branch_prices`, `stock_locks`) store attributes dependent on the full composite key.
- **3NF (practical)**: Most non-key attributes depend on the key. Examples: customer address fields depend on customer; order delivery snapshot depends on order.
- **Intentional denormalization/snapshots (documented):** `sales.total_amount/subtotal/...` and item `line_total/unit_price` store transaction snapshots; `orders` stores delivery address snapshot and totals; `stock_movements` stores deltas; `orders.size_id/qty` legacy columns kept nullable for backward compatibility. These are justified for audit/history and performance/reporting.

### 3.4 Logical relationships not physically enforced by FK
| Relationship | Why not FK |
|---|---|
| `stock_movements.ref_type/ref_id` -> delivery/sale/adjustment/transfer/opening/void records | Polymorphic reference to different tables; MySQL FK cannot target multiple tables. |
| `sales.order_id` -> `orders.id` | No FK in schema (order/sale cross-link is represented physically by `orders.sale_id` FK and app logic; adding both FKs would create circular insert/update complexity). Integrity for active linkage is enforced by `uq_sales_active_order` and application transaction. |
| `audit_log.entity_id` -> various entities | Polymorphic audit target stored as VARCHAR; no FK. |
| `login_attempts.username` -> `users.username` | Security log may record unknown usernames; no FK. |
| `payments` -> `orders/sales` | No order/sale FK columns; payments table is a separate record structure in schema. |

### 3.5 Logical ER diagram
See `er-diagrams.md` (Logical section).
