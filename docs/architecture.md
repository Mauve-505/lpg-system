# System Architecture (Defense)

## Overview
The LPG Distributor System is a web-based inventory, sales, ordering, and delivery management system for an LPG distributor with one or more branches. It uses a PHP 8.1+ JSON API, MySQL/MariaDB (InnoDB), and a React (Vite) single-page frontend served from the same origin.

## Components
- **Frontend (React/Vite)**: `FRONTEND/` source. Built assets are published to the web root (`index.html`, `assets/`). The SPA calls `/api/*` on the same origin.
- **API (PHP front controller)**: `api/index.php` routes requests to handlers in `api/src/handlers/`. Shared concerns live in `api/src/auth.php` (session/CSRF/rate limit/branch scope), `api/src/helpers.php` (validation, transactions, stock/pricing helpers), and `api/src/db.php` (PDO/config/bootstrap).
- **Database (MySQL/MariaDB)**: canonical schema in `database/schema.sql`; incremental migrations in `database/migrations/` applied by `database/migrate.php`; demo/bootstrap seed in `database/seed.php`.
- **Tests**: `tests/run.php` (PHP CLI end-to-end API/invariant suite) using disposable `tests/config.test.php` (`lpg_test`).

## Runtime Request Flow
1. Browser loads SPA (`index.html` + built assets).
2. SPA calls `/api/*` (cookie session). Apache rewrites `/api/*` to `api/index.php`.
3. `api/index.php` sets security headers, starts session, enforces CSRF for state-changing requests, validates JSON content type, routes to handler.
4. Handler authenticates/authorizes (`require_*`), validates input, applies branch scope, runs business logic in DB transactions where needed, returns JSON.
5. Errors return structured JSON `{error, code, ...}` with safe messages (no raw SQL details exposed to clients).

## Key Design Decisions
- **Server-side authority**: prices, stock checks, role/branch scope, and order totals are enforced server-side.
- **Stock ledger**: stock is derived from `stock_movements` (append-only ledger). Sales/deliveries/adjustments/receipts/transfers record movements; voids reverse with compensating movements.
- **Concurrency safety**: critical operations use transactions and row locks (`SELECT ... FOR UPDATE` / stock lock rows) to prevent oversell/race conditions.
- **Branch scoping**: staff/branch admin/delivery are restricted to their assigned active branch; owner can view all or select a branch but must select one concrete branch for writes.
- **Idempotency/conflict protection**: DB unique constraints and API 409 conflict mapping protect duplicate payment references and duplicate active sale/order links.
- **Auditability**: sensitive actions write to `audit_log`; destructive business actions are void/reversal based (no hard delete of financial/stock history).

## Module Map (API handlers)
- `auth.php`: login/logout/register/OTP request/me/password change/public branches/sizes.
- `branches.php`: branch CRUD/activate/deactivate, per-branch prices, team/admin assignment.
- `users.php`: staff/admin/delivery/user management, password reset.
- `customers.php`: customer records (staff/owner managed).
- `orders.php`: order queue, approve/verify/reject/cancel/assign/deliver; customer self-service in `customer.php`.
- `sales.php`: walk-in sales, sale detail/receipt, void with reconciliation.
- `deliveries.php`: plant deliveries (stock-in) and void.
- `adjustments.php`: stock adjustments and void.
- `transfers.php`: inter-branch transfer request/approve/ship/receive/cancel.
- `reports.php`: daily/sales/empties/stock/branch comparison reports (JSON/CSV).
- `dashboard.php`: role/branch-scoped KPIs.
- `audit.php`: audit log listing.

## Deployment Shape (intended)
- Single Apache/PHP host serving SPA + `/api`.
- MySQL/MariaDB database.
- HTTPS in real deployment (secure cookies/HSTS). No production deployment performed by this agent.
