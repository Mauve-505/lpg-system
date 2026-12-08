# Structured Live Demonstration Script (Defense)

Duration: 12-18 minutes. Use the local/demo database only. Reset from `database/schema.sql` + `php database/seed.php --demo` if possible before the defense. The seed creates two demo branches with map pins (Main Branch in Zamboanga City, Jolo Branch in Jolo), so nearest-branch selection can be shown.

## 0. Opening (1 min)
- Show the landing page and explain the stack: React SPA + PHP API + MySQL.
- Emphasize server-side pricing, branch scoping, stock ledger, and audit trail.

## 1. Owner overview (2-3 min)
1. Log in with the owner demo account; change temporary password if required.
2. Show dashboard KPIs: sales, orders, stock, branches.
3. Open Branches: show Main Branch and Jolo Branch; both have map pins (edit a branch to show View map), and the branch card metrics.
4. Open Reports: daily/sales/empties/stock/branch comparison; point out data from the seeded sale/stock movements.

## 2. Customer ordering (3 min)
1. Log out; register or log in as `demo1 / customer123`.
2. Browse branch/cylinder sizes and prices. Point out the distance shown next to each branch and explain the nearest-branch default (Main Branch for the demo customers).
3. Place a COD order: show the delivery address is pre-filled from the saved account address. Open **Use my location**, allow the browser prompt, show the map pin confirmation, then press **Use this location**. Show it appears in My Orders with pending status.
4. Cancel one test order to demonstrate customer cancellation/history (if time permits).

## 3. Staff processing and payment verification (3-4 min)
1. Log in as `staff1 / staff123`.
2. Show Orders queue with the customer order from step 2.
3. Approve the order.
4. For a GCash example: use seeded `ORD-DEMO-0001`, open it and verify payment (demonstrate reference uniqueness if challenged). For COD, explain cash is settled at delivery.
5. Assign a rider if available.

## 4. Delivery and sale reconciliation (3 min)
1. Log in as `delivery1 / delivery123` (or owner/staff) and mark the approved order delivered.
2. Show order status becomes delivered, `sale_id` appears, and stock decreases while empties increase.
3. Show the generated sale + receipt.
4. Void the delivered sale as owner/staff; show order returns to approved and payment state is correct (COD resets to COD settlement; GCash/Maya remain verified).
5. Re-deliver; show a new sale link and consistent stock. Explain DB uniqueness prevents duplicate active sale links.

## 5. Inventory and transfer (2-3 min)
1. Show Deliveries (stock-in) record and stock report; explain ledger-derived stock.
2. Create a small stock adjustment with reason; show movement appears in stock report.
3. If a second branch is configured, request/approve/ship/receive a transfer; otherwise explain transfer states from docs/schema and show list screen/empty state.

## 6. Security and permissions (2 min)
1. Try to access admin endpoint as customer (URL or API) and show 403/401.
2. Show branch scope: staff cannot select another branch; owner must select a branch for writes.
3. Show CSRF requirement: API state-changing request without token returns 419 (optional curl demo).

## 7. Evidence / QA (1 min)
- Show `php tests/run.php` result: 630 passed, 0 failed on disposable `lpg_test`.
- Mention migration 010 preflight/dry-run tests and void/re-delivery regression tests.
- Mention `php database/seed.php --demo` was smoke-tested end-to-end (branches, customers, sale, pending GCash order).

## Panel Q&A quick prompts
- Why stock is a ledger? (auditability, reversals, concurrency locks)
- How are duplicate sales prevented? (DB unique generated column + API 409 mapping)
- How are roles enforced? (server-side require_* + DB re-read each request; client UI is not authoritative)
- Why GCash/Maya stay verified after void? (payment verification is separate from sale delivery; COD is settled at doorstep)
- How is the nearest branch chosen? (haversine distance to branches with a map pin; customer can still change it)
- Why does location need an Apply step? (only a confirmed pin is saved; Cancel discards it)
