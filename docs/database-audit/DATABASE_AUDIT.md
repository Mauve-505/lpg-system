# Database Audit

Date: 2026-12-13
System: LPG Management System (PHP API + MySQL/MariaDB + React SPA)
Database: `lpg_db` (development), `lpg_test` (disposable, used for verification)
Engine: MariaDB 10.4.32 (XAMPP), InnoDB, `utf8mb4_unicode_ci`
PHP: 8.0.30

This audit verifies the complete **frontend -> backend -> SQL -> database**
workflow. It does not assume that a feature works because the UI shows it: each
operation was performed over the real HTTP API and then read back directly from
MySQL.

## 1. Method

1. Inspected `database/schema.sql`, every migration in `database/migrations/`,
   `database/migrate.php`, `database/seed.php`, `api/config.php` handling, all
   handlers in `api/src/handlers/`, shared code in `api/src/{auth,helpers}.php`,
   and the frontend API client (`FRONTEND/src/api.js`).
2. Loaded `schema.sql` into a disposable database and read the actual structure
   from `information_schema` (columns, types, nullability, keys, foreign keys,
   indexes) instead of trusting the text file.
3. Ran the existing API suite: `php tests/run.php`.
4. Wrote and ran a new persistence harness, `tests/persistence.php`, which
   performs each business operation through the API and then queries the
   database to prove the write landed (and is reversed where the operation is
   a void/cancel).
5. Ran integrity queries against the resulting database (orphans, duplicates,
   negative stock).

## 2. Structure summary

22 base tables, 54 foreign-key relationships, all InnoDB.

| Group | Tables |
|---|---|
| Organisation | `branches`, `users`, `customers` |
| Security | `login_attempts`, `phone_verifications` |
| Product | `cylinder_sizes`, `branch_prices` |
| Inventory | `stock_movements`, `stock_locks`, `plant_deliveries`, `plant_delivery_items`, `stock_adjustments`, `stock_transfers`, `stock_transfer_items` |
| Sales | `sales`, `sale_items`, `payments` (legacy) |
| Orders / payments | `orders`, `order_items`, `payment_references` |
| Governance | `audit_log`, `schema_migrations` |

Per-table details (purpose, primary key, foreign keys, attributes, constraints,
relationships) are in `BUSINESS_ENTITIES.md`.

## 3. Persistence verification

`php tests/persistence.php` performs 202 checks (later sections add transfer receiving, audit replay, the sales.order_id FK/migration, preview-server exposure and proof-photo tests). Every operation below was
verified by a direct SQL read after the API call.

| # | Area | Verified writes |
|---|------|-----------------|
| 1 | Users | create (row + branch admin link), role change (`role`, `session_version` bump, admin link cleared), deactivate (`is_active=0`), login refused while inactive, reactivate, login restored |
| 2 | Branches | create (structured address), rename, deactivate, activate |
| 3 | Products | size created (`cylinder_sizes` + `stock_locks` per branch), branch price override (`branch_prices`), size deactivated |
| 4 | Inventory | plant delivery (`plant_deliveries`, `plant_delivery_items`, `stock_movements`), adjustment (`stock_adjustments` + movement), transfer requested/approved/shipped/received with ledger `-2` source and `+2` destination |
| 5 | Sales | walk-in sale (`sales`, `sale_items`, `stock_movements -2`), void (`is_void`, `voided_by`, `void_reason`, compensating `void` movements `+2`) |
| 6 | Orders | registration (`customers` + `users`), GCash order (`orders`, `order_items`, `payment_references`), verify payment (`payment_status`, verifier, timestamp), reject after verify refused, approve, assign rider, deliver (status, `delivered_at`, `sale_id`, proof, matching `sales` row, `sale_items`, movements) |
| 7 | Audit | `audit_log` rows for user lifecycle, branch create, transfer lifecycle, payment verification, sale void |
| 8 | Other lifecycles | password reset (hash change, `must_change_password`, `session_version`, old password rejected, temp password accepted), delivery void refused when stock was consumed (`negative_stock`, nothing changed), delivery void succeeded for an unconsumed delivery with compensating movements, transfer cancel (`status`, reason, who/when, no ledger rows), payment reject (`payment_status='rejected'`), order cancel (`status='cancelled'`), customer deactivate (`customers.is_active=0` and linked `users.is_active=0`, login refused) |
| 9 | Integrity | 0 orphan rows across all 54 FKs, no duplicate active sale per order, no order linked to a voided sale, no sale item without a sale, no negative full-cylinder ledger balance |

Result: **202 passed, 0 failed** ("Every audited operation was found in the database").

The existing suite (`php tests/run.php`) also passes: **630 passed, 0 failed**.

## 4. Findings

### Confirmed persistence or integrity defects
None. Every audited operation was reflected correctly in the database, and
every status change (approve, verify, reject, ship, receive, cancel, deliver,
void, deactivate) was persisted. No orphaned or inconsistent rows were found.

### Guards that behaved correctly
- Voiding a plant delivery whose cylinders had already left the branch was
  refused with `409 negative_stock` and wrote nothing.
- A verified payment could not be rejected afterwards (`409`).
- A deactivated user and a deactivated customer could not authenticate.
- A cancelled transfer posted no stock ledger rows.

### Design notes and recommendations (not defects)
| # | Observation | Priority | Recommendation |
|---|-------------|----------|----------------|
| R1 | `sales.order_id` has no foreign key (the reverse link `orders.sale_id` does). | P3 | Orders are never hard-deleted, so no orphan can occur today. Add an FK in a future migration if desired. |
| R2 | `orders.size_id` / `orders.qty` are legacy columns kept for the old API shape. They are written on create/update but no query reads them. | P3 | Documented; remove in a future schema version after confirming no external client uses them. |
| R3 | `payments` is a legacy table from the pre-prepaid prototype. No PHP code reads or writes it. | P3 | Keep as read-only history; rename/drop only in a planned migration. |
| R4 | `stock_movements.ref_id` and `audit_log.entity_id` are polymorphic (no FK). | P3 | Intentional: they point at different tables depending on `ref_type` / `entity`. Documented. |
| R5 | Quantities and amounts have no SQL `CHECK` constraints; the API validates them. | P3 | Optional hardening if a future process writes to the DB outside the API. |
| R6 | `database/schema.sql` is for a fresh database; a second import fails on duplicate constraints. | P3 | Already documented in the file header; use `database/migrate.php` for existing installs. |
| R7 | `payments.customer_id`/`created_by` are `NOT NULL` with `RESTRICT`, but the table is unused. | P3 | No action. |

## 5. Fixes applied

No code or schema defects required fixing in this audit. The only additions are
the verification harness and documentation:

- `tests/persistence.php` (new): database persistence tests.

No schema change was made, because none was justified by a confirmed defect.

## 6. Limitations

- MariaDB 10.4.32 / PHP 8.0.30 were used; the project targets MySQL 8 / PHP 8.1+
  as well. Behaviour should be re-verified on the target host (tracked as item
  49 in `docs/unverified-decisions.md`).
- Browser UI flows are not automated; this audit verifies the API and database
  layers.
- Concurrency was not re-proven here beyond the existing suite's lock tests.
