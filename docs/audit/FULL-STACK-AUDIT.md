# Full-Stack Audit and Remediation

Date: 2026-12-14
Branch: `audit-remediation` (created from `defense-readiness` @ `9a8aa80`)

## Context

The handoff referenced an isolated checkout at
`/home/devchan/Work/lpg-system-audit` on `main` @ `bb0d19a` and an existing
`docs/audit/FULL-STACK-AUDIT.md`. That file was not present in this checkout,
and the local history differs (this repository has two independent histories;
`main` is not an ancestor of the working branch). The findings were therefore
re-verified against the current source here, and remediation was done on the
`audit-remediation` branch. The original GitHub repository was not modified;
nothing was force-pushed.

Baseline checks (CP0):

| Check | Result |
|---|---|
| `php -l` across `api/`, `database/`, `tests/` | 0 errors |
| `php tests/run.php` (before changes) | 630 passed, 0 failed |
| `php tests/persistence.php` (before changes) | 109 passed, 0 failed |
| `npm test` (Node 24.21.0) | passed via quoted glob |
| `node --test tests` / `node --test tests/` (Node 24) | failed - directory is treated as a module |
| `npm run build` | passed |

## Findings and remediation status

| # | Finding | Verified? | Status |
|---|---------|-----------|--------|
| P1 | Transfer receiving does not collect actual quantities | Yes - the receive modal used `ConfirmPost` with no body | **Fixed** |
| P2 | `npm test` script is not portable | Yes - depends on shell glob expansion / Node 21+ glob support | **Fixed** |
| P2 | Audit logging reliability | Yes - `audit()` swallowed failures | **Addressed** (durable spool + replay) |
| P2 | Missing FK for `sales.order_id` | Yes - no FK in `schema.sql` | **Fixed** (migration 011) |
| A1 | Preview server exposes repository internals | Yes - `tests/router.php` served `tests/`, `database/`, `legacy/`, dotfiles | **Fixed** |
| A2 | Received shortages are stored but not visible in the UI | Yes - transfers table showed only the status | **Fixed** |
| A3 | Idempotent transfer receipt wrote a duplicate audit event | Yes - the audit ran even on the no-op retry | **Fixed** |
| A4 | Idempotent receipt returned a null shortage note | Yes | **Fixed** |
| A5 | Delivery proof could only be text; no photo upload existed | Yes - no `$_FILES`/upload handling anywhere | **Implemented** (proof photo with authorized serving) |

## P1 - Transfer receiving

**Root cause:** `FRONTEND/src/pages.jsx` rendered the receive action with
`ConfirmPost`, which posts an empty body. `api_transfer_receive()` treated a
missing `items` payload as "everything arrived", so a physical shortage was
recorded as a full receipt.

**Backend** (`api/src/handlers/transfers.php`):

- Actual counts are now mandatory. A missing/empty `items` list is rejected
  with `422 validation_error`.
- Each line must carry explicit `size_id`, `received_full` and `received_empty`
  (the old `full`/`empties` aliases and the silent defaults were removed).
- Rejected: malformed bodies, non-list `items`, unknown sizes, duplicate sizes,
  missing lines for a shipped size, negative values, fractional values,
  values over the shipped quantity.
- Validation runs inside the row-locked transaction, after the state checks, so
  an already-received transfer still returns idempotently.
- The transaction, `FOR UPDATE` locking, stock assertions, per-size
  `received_full`/`received_empty` persistence, shortage note and ledger
  postings are unchanged.
- Audit is skipped for idempotent retries and the stored shortage note is
  returned on retry.

**Frontend** (`FRONTEND/src/forms.jsx`, `FRONTEND/src/pages.jsx`):

- New `ReceiveTransferForm`: one row per shipped size with full/empty shipped
  quantities, editable actual full/empty received inputs, a live per-line
  shortage badge, a shortage summary + optional note, and a mandatory
  confirmation checkbox.
- The transfer table now shows received totals and the stored shortage note.

**Tests:** `tests/persistence.php` section 9 covers exact receipt, partial
receipt, full shortage, empty shortage, multiple sizes, missing line, duplicate
size, over-receipt, negative, fractional, missing field, unknown size,
malformed body, missing body, duplicate submission, already-received transfer,
failed transaction leaving stock unchanged, shortage persistence and audit
persistence - each verified with a direct SQL read. The API suite was updated
for the stricter contract.

## P2 - npm test portability

**Root cause:** `node --test "tests/*.test.mjs"` relies on the shell expanding
the glob (not done by Windows `cmd`) and on Node's own glob support (not in
Node 20).

**Fix:** `FRONTEND/scripts/run-tests.mjs` discovers `tests/*.test.mjs` itself and
passes explicit file paths to `node --test`. `npm test` now runs it.
Verified with `npm test` on Node 24.21.0: 3 files discovered, 14 passed.

## P2 - Audit logging reliability

**Decision:** keep the business operation committed even if the audit insert
fails (availability first), but make the failure durable instead of lossy.

**Implementation** (`api/src/helpers.php`):

- `audit_insert()` is shared by live writes and replay.
- On insert failure, the event is appended to a durable JSONL spool
  (`api/logs/audit-spool.jsonl` by default, configurable via `audit.spool_path`)
  and the failure is logged with whether the event was spooled.
- `api/audit-replay.php` inserts spooled events later (`--dry-run` supported)
  and keeps only lines that still fail.

**Trade-offs:** the audit trail is eventually consistent, not part of the
business transaction. Delivery is at-least-once: a crash between insert and
spool cleanup can duplicate an event, which is preferable to losing it for an
audit trail. A fully transactional outbox would require writing audit rows
inside every business transaction (40 call sites) and could turn an audit
failure into a failed sale; that was rejected as disproportionate.

**Tests:** `tests/persistence.php` section 10 renames `audit_log` away, proves
the business operation still succeeds and commits, proves the event was
spooled, restores the table, runs the replay, proves the event is now in the
database, that the spool is empty, and that a second replay does not duplicate
it.

## P2 - sales.order_id foreign key

- Checked existing data first: 0 orphaned `sales.order_id` values in the
  development and test databases.
- `database/migrations/011_sales_order_fk.sql` adds `idx_sales_order` and
  `fk_sales_order (order_id) REFERENCES orders(id) ON DELETE SET NULL`, with a
  preflight that refuses to run if any sale references a missing order.
- `011_sales_order_fk_down.sql` rolls it back.
- `database/schema.sql` has the index in `sales`, the ALTER after `orders`, and
  marks `011_sales_order_fk` applied.
- `ON DELETE SET NULL` mirrors `orders.sale_id` so deleting one side never
  deletes a financial record.

**Tests:** `tests/persistence.php` section 12 verifies the FK exists, rejects an
invalid reference, allows NULL, re-links a valid order, applies `ON DELETE SET
NULL`, runs migration 011 on a pre-011 database, and runs the down migration.

## A1 - Preview server exposure

**Root cause:** `.htaccess` denies dotfiles, `FRONTEND`, `node_modules`,
`database`, `legacy`, `tests`, `docs` and dump/log extensions, but
`tests/router.php` (the documented local preview server) served any real file
under the root.

**Fix:** `tests/router.php` now enforces the same deny rules. The API prefix is
routed before the check, so `/api/*` behaviour is unchanged.
**Tests:** section 13 checks `403` for `/tests/`, `/.git/`, `/database/`,
`/docs/` while `/index.html` and `/api/health` still work.

## A5 - Proof-of-delivery photo

**Root cause:** the delivery proof was a text column only; there was no upload
handling, so a rider could not attach a picture.

**Implementation:**

- `orders.proof_image` (migration 012, rollback included) stores a generated
  filename.
- `POST /api/orders/{id}/proof` accepts a data URL or raw base64, rejects
  non-images, unsupported types (only JPEG/PNG/WebP), > 512 KB, absurd
  dimensions, and cancelled orders. The real content type is confirmed with
  `fileinfo`, the filename is random, and any replaced file is removed.
- `GET /api/orders/{id}/proof` streams the image with `nosniff` and
  `Cache-Control: private, no-store`. Access is limited to branch members or the
  customer who owns the order.
- Files live in `api/storage/proofs` (deny rules in `api/storage/.htaccess`,
  ignored by git) and are never served as static files.
- The deliver dialog has a file picker with preview; the order list links to
  the photo.

**Tests:** `tests/persistence.php` section 14 covers upload, DB linkage, file
storage, audit event, authorized viewing by owner and owning customer, refusal
for anonymous and other customers, invalid base64, non-image, unsupported type,
oversize, missing image, and a tampered path.

## Build configuration (Vite)

Investigated, no change made. `build.outDir: '..'` with `emptyOutDir: false` is
deliberate: the SPA is served from the site root next to `/api`. Vite only
writes the files it generates (`index.html`, `assets/*`); it never deletes
sibling folders. `scripts/prune-assets.mjs` only removes unreferenced files
inside `assets/`. The deployment policy in `.htaccess` protects the rest of the
tree.

## Test results

| Command | Result |
|---|---|
| `php -l` (api, database, tests) | 0 errors |
| `php tests/run.php` | **632 passed, 0 failed** |
| `php tests/persistence.php` | **202 passed, 0 failed** |
| `npm test` (FRONTEND) | **14 passed, 0 failed** (3 files discovered) |
| `npm run build` | succeeded |
| Migration 011 apply + rollback | passed (in `tests/persistence.php`) |

Environment: MariaDB 10.4.32, PHP 8.0.30, Node 24.21.0, Windows. Databases used
were `lpg_test` and `lpg_mig011_test` (disposable). No production or real
business database was touched.

## Remaining limitations and risks

- Tested on MariaDB 10.4 / PHP 8.0; re-verify on MySQL 8 / PHP 8.1+.
- Browser UI flows are not automated (no Playwright/Cypress); the receiving UI
  is verified by build and code review, not by a browser test.
- Audit replay is at-least-once, not exactly-once.
- The legacy `payments` table and `orders.size_id`/`orders.qty` remain (documented).
- `stock_movements.ref_id` and `audit_log.entity_id` stay polymorphic by design.
