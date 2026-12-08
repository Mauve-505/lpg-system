# Defense Readiness Report / Progress

Date: 2026-12-08 (local workspace)
Branch: `defense-readiness` (based on Phase 1 commit `6d1fca9`)
Phase 1 commit: `6d1fca9` "Phase 1: business integrity fixes and review hardening" (branch `phase1/business-integrity`)

## Scope completed (autonomous, local only)
- Confirmed safe baseline: no real DB used for tests; test config points to disposable `lpg_test`.
- Phase 1 business-integrity fixes already committed/verified (empties report strict-mode fix, sale-void/order reconciliation, DB uniqueness constraints, API 409 conflict mapping, migration 010 preflight/docs, regression tests).
- Improved `database/seed.php --demo` for reproducible local defense data (demo branch profile, branch prices, staff/branch_admin/delivery users, demo customer logins, opening stock, sample delivered sale, sample pending GCash order). Script prints target DB and warns for non-test/demo/local DB names.
- Added defense documentation: architecture, data dictionary/ERD summary, roles/permissions, setup guide, testing evidence, demo script, known limitations/open decisions, panel Q&A.
- Updated README test count and demo seed description.

## Files changed in this defense-readiness pass
- `database/seed.php` (demo reproducibility)
- `README.md` (test count/demo seed note)
- `docs/architecture.md`
- `docs/data-dictionary.md`
- `docs/roles-and-permissions.md`
- `docs/setup.md`
- `docs/testing.md`
- `docs/demo-script.md`
- `docs/limitations.md`
- `docs/panel-qa.md`
- `docs/defense-readiness-report.md` (this report)

## Verification evidence
- `php -l database/seed.php` => No syntax errors.
- `php tests/run.php` => **626 passed, 0 failed** ("All API tests passed").
- Test DB: `lpg_test` from `tests/config.test.php` (name contains `test`; runner drops/recreates). No production/real business DB touched.
- Demo seed runtime smoke test: attempted against a disposable temp DB (`lpg_demo_test`, name contains `test`) but local MySQL service crashed during schema import on this machine; temp config was removed. Seed was syntax-checked and aligned to schema; runtime smoke should be rerun on the demo machine (safe: use a fresh local/demo DB only).

## Security / integrity controls (verified by code + tests)
- Session auth + DB re-read on every request; inactive users/branches invalidated.
- CSRF required for state-changing requests.
- Role-based server-side authorization and branch scoping.
- Transaction + row-lock stock operations; append-only stock ledger.
- Void/reversal (no hard delete) for sales/adjustments/deliveries; sale void reconciles linked order.
- GCash/Maya reference uniqueness; duplicate active sale/order-link DB constraints; API 409 conflict mapping without raw SQL leakage.
- Migration 010 preflight blocks conflicting records and requires manual resolution.

## Defense demo path (recommended)
1. Import `database/schema.sql` into a local demo DB (not production).
2. Configure `api/config.php` for that local demo DB.
3. Run `php database/seed.php --demo`.
4. Log in as owner/staff/delivery/customer demo accounts and follow `docs/demo-script.md`.

## Known limitations / approval-gated actions
- Real business/launch decisions remain open (brand/legal/contact/real branches/prices/hosting/SMS). See `docs/unverified-decisions.md` and `docs/limitations.md`.
- No production DB migration/deployment performed. **Approval required** before any real DB command, migration, deployment, credential/secret change, destructive operation, paid resource, or customer-impacting action.
- OTP/SMS is a stub until a real provider is configured.
- Automated coverage is API-focused (626 assertions). Browser E2E automation not added.

## Final status
**Defense-ready for local/demo presentation** with reproducible demo setup, passing automated suite, and documented workflows/limitations. Not production-launch-ready until open business/ops decisions are confirmed and approved deployment steps are performed.
