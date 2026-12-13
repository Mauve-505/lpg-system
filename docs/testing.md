# Defense Testing Documentation

## Automated suite
- Command: `php tests/run.php`
- Environment: disposable `lpg_test`; config verified (`tests/config.test.php` DB name contains `test`). The runner resets `lpg_test` from `database/schema.sql`.
- Last verified result (after defense seed/doc changes): `632 passed, 0 failed` - All API tests passed.
- Local MySQL was started for testing; no production/real business DB was used.

## Frontend unit tests
- Command: `npm test` (from `FRONTEND/`; runs `node scripts/run-tests.mjs`, which discovers `tests/*.test.mjs` and passes the files to `node --test`). The runner avoids shell-glob and Node-glob differences, so it works on Node 20+ on Windows, macOS and Linux.
- Coverage: address pin rules (a city change replaces an automatic pin but never a confirmed user pin; a city without coordinates clears an automatic pin), saved-address adoption (the async account address is applied while untouched and never overwrites user edits), and Asia/Manila date handling for `today()` / `monthStart()`.
- These are logic tests for the pure helpers in `FRONTEND/src/addressLogic.js` and `FRONTEND/src/dates.js`; browser UI flows remain manually verified.
- Last verified result: `14 passed, 0 failed`.

## Database persistence audit
- Command: `php tests/persistence.php` (from the project root).
- Drives the real HTTP API, then queries MySQL directly to prove each write landed: user create/edit/deactivate/reactivate, branch create/rename/deactivate/activate, size create + branch price + deactivate, plant delivery, adjustment, transfer request/approve/ship/receive, sale + void, customer order verify/approve/assign/deliver, password reset, customer disable, delivery void, transfer cancel, payment reject, order cancel, audit rows, and integrity invariants (0 orphans across all FKs).
- Also covers transfer receiving (mandatory actual quantities, shortages, all validation rejections, idempotency, failed transactions), audit spool/replay when the audit insert fails, the `sales.order_id` foreign key with migration 011 apply/rollback, and preview-server path protection.
- Uses the disposable `lpg_test` database from `tests/config.test.php` (dropped and recreated on every run).
- Last verified result: `181 passed, 0 failed`.
- Full audit write-up: `docs/database-audit/`; full-stack remediation: `docs/audit/FULL-STACK-AUDIT.md`.

## What the suite verifies (highlights)
- Authentication, CSRF, registration/login, password change/session version behavior.
- Branch scoping for owner/staff/branch admin/delivery; customer self-service restrictions.
- Customer/owner/staff CRUD flows and role-based access denials.
- Pricing (branch overrides), rush/outside-zone fees, order lifecycle and cancellation.
- Structured addresses and map pins: branch create/update persists latitude/longitude, and the public branch list exposes city and pin coordinates (regression guard for nearest-branch detection).
- Stock ledger: delivery/stock-in, walk-in sale, adjustment, transfer receive/ship, voids/reversals.
- Payment methods: COD paid on delivery; GCash/Maya verification and reference uniqueness.
- Reports: daily/sales/stock/empties/branch comparison including strict-mode GROUP BY fix.
- Concurrency/integrity: duplicate active sale per order blocked at DB level; duplicate `orders.sale_id` blocked; API returns 409 `duplicate_order_sale` without leaking SQL.
- Void/reconciliation: COD void returns order to approved and resets paid state; GCash/Maya void preserves verified; multiple void/re-delivery lifecycles.
- Migration preflight guards in disposable DBs (`lpg_mig_test`, `lpg_mig010_test`): 005 credit balance guard and 010 duplicate-link guards; both block with clear messages and pass after manual resolution (dry-run only).

## Manual demo verification checklist (local demo)
- [ ] Owner login, dashboard/reports/branches/prices/users.
- [ ] Customer registration/login, place COD order, My Orders history.
- [ ] Order form shows the saved account address pre-filled; editing it changes the stored order address.
- [ ] "Use my location" shows the pin with Cancel / "Use this location"; Cancel discards, Apply saves and fills the city when empty.
- [ ] Branch list shows distances; new order defaults to the nearest branch; "Detect nearest branch" selects it.
- [ ] Staff approve order, verify GCash/Maya reference, assign rider.
- [ ] Delivery mark delivered; sale created; stock/empties adjust.
- [ ] Owner void sale; order returns to approved; re-deliver creates new sale.
- [ ] Stock adjustment/plant delivery reflected in stock report.
- [ ] Customer denied admin endpoint; staff denied other branch.
- [ ] API request without CSRF token returns 419 (optional).

## Demo seed smoke test (2026-12-08)
- Reset disposable `lpg_test` from `database/schema.sql` (same rewrite as `tests/run.php`), then run
  `php database/seed.php --demo` with `LPG_CONFIG_FILE=tests/config.test.php`.
- Result: completes; creates Main Branch (Zamboanga City) and Jolo Branch (Jolo) with pins, demo staff/delivery/customer accounts, `SALE-DEMO-0001`, and `ORD-DEMO-0001` in `pending_verification`.
- A second run is idempotent (existing accounts reused, sample transactions skipped).
- This smoke test exposed and verified fixes for a PHP syntax error and schema/column mismatches in the committed seed.

## Limitations of verification
- SMS/OTP provider is a documented design stub; no real SMS sent.
- Automated coverage is API-focused, not browser UI automation; the location/nearest-branch flows are verified by build + manual checklist.
- No production deployment, real DB migration, or real customer-impacting action was performed.
