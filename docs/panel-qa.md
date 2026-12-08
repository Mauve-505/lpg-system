# Panel Q&A (Defense)

## Architecture
**Q: Why PHP + MySQL + React?**
A: Matches the deployment target (XAMPP/Apache), keeps runtime simple (no Node server in production), and uses a familiar relational DB for transactional inventory/sales data.

**Q: How does the frontend talk to backend?**
A: Same-origin `/api/*` JSON requests. PHP front controller routes to handlers; session cookie authenticates; CSRF token required for state-changing requests.

## Database / integrity
**Q: How do you prevent overselling?**
A: Stock-sensitive operations run in DB transactions and lock stock rows (`SELECT ... FOR UPDATE` / `stock_locks`). Stock is computed from the append-only `stock_movements` ledger.

**Q: Why a stock ledger instead of updating one quantity field?**
A: Every in/out movement is auditable and reversible. Reports and balances are derived from movements, reducing hidden state.

**Q: How do you prevent duplicate sales for one order?**
A: `sales.active_order_id` is a generated stored column (non-null only for non-void sales) with a unique index; `orders.sale_id` is unique. The API maps DB uniqueness conflicts to HTTP 409 `duplicate_order_sale` and rolls back.

**Q: What happens when a delivered sale is voided?**
A: The sale is marked void, compensating stock movements are recorded, and the linked order is reconciled in the same transaction (delivered -> approved, sale link cleared). COD paid settlement is reset; GCash/Maya verified status is preserved.

## Security
**Q: How is authorization enforced?**
A: Server-side role checks (`require_owner`, `require_staff_or_owner`, etc.) and branch scoping on every request. The DB is re-read so deactivated users/branches lose access immediately.

**Q: How are passwords/sessions handled?**
A: Passwords hashed with `password_hash`/`password_verify`. Sessions use HttpOnly cookies, strict mode, regeneration on login, session version invalidation on password reset/role changes, idle/absolute timeout.

**Q: How is CSRF handled?**
A: State-changing requests require `X-CSRF-Token` matching the session token; missing/invalid token returns 419.

**Q: SQL injection protection?**
A: PDO prepared statements/bound parameters throughout handlers/helpers.

## Ordering and location UX
**Q: How is the nearest branch determined?**
A: The client computes great-circle (haversine) distance from the customer's saved address pin, or from the browser fix, to every branch that has coordinates, and selects the smallest. It is a suggestion: the customer can still pick another branch, and branches without a pin are ignored.

**Q: Why is there an extra "Use this location" step on the map?**
A: Geolocation only proposes a pin. Coordinates are saved only after **Use this location**; **Cancel** discards the proposal, so an inaccurate or mistimed fix is never written silently. Applying the pin also picks the closest service-area city when none is chosen yet.

**Q: Where does the order's delivery address come from?**
A: New orders pre-fill it from the customer's saved account address. The customer can edit it per order, and the submitted `delivery_*` fields are stored on that order; editing an existing order keeps that order's own address.

**Q: Is customer location data private?**
A: Location is optional, stored with the address only for delivery and branch selection, and covered by the privacy notice. No analytics or ad scripts are included; the OpenStreetMap preview is loaded only when the map is opened.

## Operations / demo
**Q: How do you set up a demo?**
A: Import `database/schema.sql` into a local demo DB, configure `api/config.php`, run `php database/seed.php --demo`. The seed creates Main Branch (Zamboanga City) and Jolo Branch with map pins, plus demo staff, delivery and customer accounts. Use the demo credentials from the setup docs.

**Q: How do you know it works?**
A: Automated API suite: `php tests/run.php` on disposable `lpg_test` (630 passed, 0 failed). Manual role workflow demo script included.

**Q: What is not production-ready yet?**
A: Real business identity/contact/branch/pricing/legal/hosting/SMS decisions, production deployment hardening, and real-DB migration approval. No production actions were taken.
