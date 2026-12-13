# Unverified items and open decisions

This file is the launch gate. An item marked **open** has not been confirmed by
the business owner and must not be treated as true in production.

Status values: **open**, **confirmed**, **not applicable**, **resolved**,
**removed**. `removed` means the feature and its data fields were deleted in
Phase 1; `resolved` means a decision was made and implemented.

## 1. Launch blockers

| # | Item | Current state | Decision needed | Where it changes |
|---|------|---------------|-----------------|------------------|
| 1 | Brand name and logo | Generic `LPG Distributor` / `Your Company Name` | Confirm the real brand and whether a third-party mark is authorised in writing. Do not use PETRONAS branding without permission. | `FRONTEND/.env.*`, `FRONTEND/src/site/content.js` |
| 2 | Registered business name | Placeholder | Provide the exact legal name and entity type. | `VITE_COMPANY_NAME`, Privacy/Terms |
| 3 | Public contact details | Empty; hidden in the UI | Provide phone, email, address, hours and monitored privacy email. | `VITE_CONTACT_*`, `VITE_PRIVACY_CONTACT` |
| 4 | Branch list | One placeholder `Main Branch (MAIN)` | Provide every real branch: name, code, address, phone, hours, cutoff, service area, max order qty, active date. | **Branches** page |
| 5 | Cylinder catalogue | Placeholder `11kg / 22kg / 50kg` and prices 950 / 1850 / 4100 | Confirm real sizes, labels, valve types, global prices, deposits and availability by branch. | **Sizes** and branch prices |
| 6 | Privacy Policy and Terms | Templates with a visible review warning | Philippine lawyer review, real DPO/contact, version and effective date. | `Privacy.jsx`, `Terms.jsx`, `VITE_LEGAL_*` |
| 7 | Hosting, domain, HTTPS | Not decided | Choose host/region, DNS, TLS certificate, and whether PHP runs as Apache module or PHP-FPM. | Deployment |
| 8 | Production database | Local `lpg_db` with `root`/no password | Create a named database and least-privilege user with a strong password. | `api/config.php` |
| 9 | Session secret | Local generated value | Generate a new production value; never reuse the local one. | `api/config.php` |
| 10 | Bootstrap/demo accounts | Seeded owner and optional demo customers | Change the bootstrap password, delete/disable demo data, create real accounts. | Admin UI / DB |
| 11 | PHP version | Verified on PHP 8.0.30 in this workspace | Run the suite and smoke test on PHP 8.1+ (preferably 8.2/8.3). | Host |
| 12 | Backups | Script documented, not scheduled | Decide backup tool, location, encryption, retention, RPO/RTO, restore owner. | Operations |
| 13 | Marketing claims | Safety copy is generic | Review `docs/claims-and-sources.md`, open every source, sign off or remove claims. | Site content |
| 14 | OTP/SMS | Disabled by default | Decide whether signup/phone verification needs OTP. If yes, select a provider, implement `send_otp()`, test delivery and abuse controls. | `api/config.php`, `api/src/auth.php` |

## 2. Business policy decisions

| # | Item | Current implementation | Open question |
|---|------|------------------------|---------------|
| 15 | Cross-branch ordering | Customers may order from any active branch | Confirm this is the intended policy, including delivery coverage and whether prices differ. |
| 16 | Staff branch assignment | Exactly one branch per staff account | Confirm no staff member needs to work across branches; owner can see all. |
| 17 | Owner write branch | Owner must choose one active branch for writes; reads can be `all` | Confirm the workflow is acceptable. |
| 18 | Prices | Per-branch override with global fallback | Confirm who may change prices, how often, and whether changes need approval. Currently owner-only. |
| 19 | Credit limit | **removed** (Phase 1) | No credit, limits or per-branch totals remain. `customers.credit_limit` is gone; no decision needed. |
| 20 | Credit terms / open balances | **removed** (Phase 1) | No due dates, statements, collections or open balances. Migration 005 refuses to run until legacy non-void credit balances are settled. |
| 21 | Payment methods and verification | **resolved** (Phase 1, clarified Phase 4): only `cash` (cash on delivery), `gcash`, `maya`; COD starts `unpaid` and becomes `paid` when delivery is recorded. GCash/Maya require a 4–80 character reference and staff verification before approval/delivery. No payment gateway is integrated. | Confirm who is allowed to verify (staff, owner, or both), the final reference-number format, and who keeps branch GCash/Maya account details current — see items 70–72. |
| 22 | Delivery fees | No delivery-fee field | Decide free vs charged delivery, and how a fee would be represented. |
| 23 | Time slots | Free-text slot per order | Define standard slots per branch and whether they are enforced. |
| 24 | Cutoff time | Optional per-branch same-day cutoff | Set real cutoff times and the customer-facing wording. |
| 25 | Max order quantity | Per-branch cylinder count | Set real limits and whether they differ by size or customer type. |
| 26 | Empties and deposits | `deposit_amount` per line and empties-owed calculation | Confirm deposit amounts, refund rules, lost/damaged cylinder charges and ownership. |
| 27 | Resellers | **removed** (Phase 1) | `is_reseller` / `reseller_status` and all reseller form fields were deleted. Only contact/address profile data remains. |
| 28 | Customer cancellation | Pending orders only | Confirm whether approved orders can be cancelled by staff/owner and under what rules. |
| 29 | Void policy | Owner can void sales, deliveries and adjustments with a reason | Confirm who may void, whether staff can void, and the review/approval process. Currently owner-only for many actions. |
| 30 | Rider assignment | Optional `rider_id` pointing at an active staff/owner | Confirm rider list, assignment rules and whether riders need their own role. |
| 31 | Proof of delivery | Text reference (`proof_of_delivery`) plus an optional photo (`proof_image`, served through `GET /api/orders/{id}/proof`) | Confirm whether signatures are also required and how long proof photos are retained. |
| 32 | Notifications | Not implemented | Decide in-app, email, SMS or none for order status, payment verification/rejection, approvals and deliveries. |
| 33 | Customer password reset | Owner-assisted reset only | Decide whether customers need self-service reset and what identity proof is required. |
| 34 | Account deletion | Customers can be deactivated by staff; no self-service deletion | Define the data-subject deletion/anonymisation process and its effect on sales, order references and audit records. |
| 70 | Payment verifier role | Branch-scoped staff or owner can verify/reject via `POST /api/orders/{id}/verify-payment` and `.../reject-payment` | Confirm exactly who may verify in each branch and whether a second person must approve a verification. |
| 71 | Reference-number format | 4–80 characters, starting with a letter/digit, then letters, digits, `.`, `_`, `:` or `-`; unique across orders and sales | Confirm this matches the receipts issued by the real GCash/Maya accounts and whether extra whitespace/lowercase variants should be accepted. |
| 72 | Branch account details | `gcash_number`, `gcash_account_name`, `maya_number`, `maya_account_name` and `service_area_cities` are owner-maintained per branch | Supply real values, decide where customers are told to pay, and assign responsibility for keeping them current. |

## 3. Legal and compliance

| # | Item | Status | Notes |
|---|------|--------|-------|
| 35 | Privacy Policy review | open | Must be reviewed by Philippine counsel; see `docs/privacy-terms.md`. |
| 36 | Terms review | open | Same. |
| 37 | DPO appointment and NPC registration | open | Determine whether registration is required for the organisation. |
| 38 | Lawful basis and processing inventory | open | Document per purpose: contract, legitimate interest, consent, legal obligation. |
| 39 | Retention schedule | open | Define periods for accounts, orders, order/sale payment references, verification audit, login attempts and backups. The app keeps data indefinitely unless deactivated/deleted. |
| 40 | Data-subject request procedure | open | Define intake, identity verification, fulfilment and response deadlines. |
| 41 | Breach response plan | open | Define decision-maker, NPC notification, customer notification, evidence preservation. |
| 42 | Processor agreements | open | Hosting, SMS, support and backup providers. There is no payment gateway/processor in this phase; GCash/Maya are consumer payment apps used outside the system. |
| 43 | Cross-border transfer assessment | open | Depends on hosting region and providers. |
| 44 | Cookies/analytics | none currently | If analytics or ads are added, update the policy and add consent where required. |
| 45 | Consumer protection terms | open | Pricing, refunds, cancellations and complaints must comply with Philippine consumer law. |
| 46 | Fire/safety permits and local rules | open | Branch storage and delivery must comply with the local fire code and LGU rules. |
| 47 | Business permits, BIR receipts, official invoices | open | The system prints a simple receipt; confirm whether it meets BIR requirements. |
| 48 | Insurance and liability wording | open | Legal review of disclaimers and liability limits. |

## 4. Technical and operational decisions

| # | Item | Current state | Recommendation |
|---|------|---------------|----------------|
| 49 | PHP 8.1+ verification | Tested on 8.0.30 | Run `php tests/run.php` and the go-live checklist on the target version. |
| 50 | Session storage scaling | Native files in system temp | Use Redis/DB sessions or sticky sessions if more than one app server. |
| 51 | Log retention | `api/logs/error.log` grows until rotated | Configure logrotate or a scheduled cleanup; monitor disk. |
| 52 | Monitoring | Not configured | External uptime check on `/api/health`, 5xx/DB/backup alerts. |
| 53 | Backups | Documented only | Schedule, encrypt, test restore; decide RPO/RTO. |
| 54 | Email/SMS delivery | Not implemented | Add a queued outbox if notifications are required; do not block requests on a provider. |
| 55 | File uploads | Proof-of-delivery photos only: validated (JPEG/PNG/WebP, 512 KB, real content type), random names in `api/storage/proofs`, served through an authorised handler | Extend the same pattern if other uploads are added. |
| 56 | Audit durability | Best-effort after commit | If strict auditability is required, write audit in the same transaction or use an outbox. |
| 57 | Error detail | `debug=false` in local config | Keep false in production; use `api/logs/error.log`. |
| 58 | Dependency updates | No CI | Add `npm audit`, secret scanning and a patch cadence. |
| 59 | Nginx | Not supported out of the box | Reproduce rewrite/deny/header rules and retest every route. |
| 60 | Subdirectory install | Not supported by default | Deploy at the root, or change Vite `base` and the API base, then rebuild. |
| 61 | Browser support | Modern evergreen browsers | Confirm any requirement for older Android/iOS browsers. |
| 62 | Accessibility | Basic skip links, labels and focus styles | Commission a WCAG 2.1 AA audit before launch. |
| 63 | Filipino language | Lightweight UI/chrome translation (`FRONTEND/src/i18n.js`) | Decide whether full marketing/legal translation is needed. |
| 64 | Tausug or other local language | Not implemented | Confirm whether required for the target service area. |
| 65 | Timezone | `Asia/Manila`, MySQL `+08:00` | Confirm no branch operates in another timezone. |
| 66 | Legacy folders | `BACKEND/` removed; `FRONTEND/` is the live source; `legacy/node-backend/` retained as a historical reference and blocked by `.htaccess` | Do not deploy the legacy copy; never serve it over HTTP. Use `FRONTEND/` in all paths and commands. |
| 67 | Test data | `lpg_test` is disposable | Never point tests at production; the runner drops the configured test database. |
| 68 | Database name | `lpg_db` | Some hosts require a prefixed name; update schema/config together. |
| 69 | Shared customer records | Home branch plus sale/order-based staff access; contact and address fields are global | Confirm whether a customer may be shared across branches, and who may edit or deactivate a shared record. |

## 5. Decisions already made in this port

These are implementation decisions, recorded so they are not accidentally
reversed:

- PHP + PDO native prepares; no Node at runtime.
- Same-origin SPA at the site root, API under `/api`.
- Branch-specific prices with a global fallback.
- Customers may order from any active branch.
- Customers have an optional home branch. Staff may manage a customer only when
  it is their home-branch customer or has a sale or order in their branch.
  Public signups start with no home branch. Customer contact and address fields
  are global, so an allowed update is visible to every branch.
- Staff belong to exactly one branch; branch comes from the DB, never from the
  client.
- Owner reads may span all branches; owner writes require one concrete active
  branch.
- Stock is authoritative through `stock_movements`; `stock_locks` rows are
  locked with `SELECT ... FOR UPDATE`.
- Financial and stock records are voided/reversed, not hard-deleted.
- Order prices are locked at order creation.
- Transfers use a state machine and an idempotency key.
- Prepaid only: cash (cash on delivery), GCash and Maya. Credit, balances,
  credit limits, the record-payment flow and the unpaid report were removed in
  Phase 1. The legacy payments table is read-only history.
- COD is recorded as `paid` when the rider marks the order delivered; GCash/Maya
  require a customer-submitted reference and staff verification before an order
  can be approved or delivered. Duplicate references are rejected across both
  orders and sales; a rejected reference can be resubmitted on the pending order.
- Prices, cylinder deposits and delivery fees are computed server-only from
  branch/size data; they are never accepted as authoritative client input.
- Sessions are file-based, strict, re-checked against the DB on every request.
- CSRF applies to login/signup too.
- Login is rate-limited per username+IP, per account and per IP.
- Bootstrap and owner-created accounts must change their password on first
  login.
- Audit writes are best-effort after commit (a logging failure must not turn a
  successful sale into a 500).
- Fresh schema marks `001_fresh_install`, `001_add_branches` and
  `002_customer_home_branch` as applied.
- Migration `001_add_branches` assigns all legacy rows to
  `Main Branch (MAIN)`.
- Migration `002_customer_home_branch` backfills a home branch from each
  customer's earliest sale or order; customers with no activity stay
  unassigned until the owner sets one.
- Migration `005_prepaid_payments` removes credit/reseller fields, adds the
  payment-method and verification fields, and refuses to run while any non-void
  legacy credit sale still has an outstanding amount (item 20).
- The marketing brand defaults to a generic placeholder, with no assumed
  third-party authorisation.
- Legal pages are templates with a visible review warning.

## 6. Sign-off

| Area | Name | Date | Result |
|------|------|------|--------|
| Brand and logo authorisation | | | |
| Branch and price data | | | |
| Prepaid payment and deposit / verification policy | | | |
| Hosting, domain, HTTPS | | | |
| Backups and monitoring | | | |
| Privacy Policy and Terms | | | |
| DPO/NPC and retention | | | |
| Marketing claims | | | |
| PHP 8.1+ verification | | | |
| Final go-live checklist | | | |

Until every launch blocker is `confirmed`, the system is a working prototype,
not a production service.
