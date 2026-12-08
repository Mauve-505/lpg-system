# Defense Testing Documentation

## Automated suite
- Command: `php tests/run.php`
- Environment: disposable `lpg_test`; config verified (`tests/config.test.php` DB name contains `test`). The runner resets `lpg_test` from `database/schema.sql`.
- Last verified result (after defense seed/doc changes): `626 passed, 0 failed` - All API tests passed.
- Local MySQL was started for testing; no production/real business DB was used.

## What the suite verifies (highlights)
- Authentication, CSRF, registration/login, password change/session version behavior.
- Branch scoping for owner/staff/branch admin/delivery; customer self-service restrictions.
- Customer/owner/staff CRUD flows and role-based access denials.
- Pricing (branch overrides), rush/outside-zone fees, order lifecycle and cancellation.
- Stock ledger: delivery/stock-in, walk-in sale, adjustment, transfer receive/ship, voids/reversals.
- Payment methods: COD paid on delivery; GCash/Maya verification and reference uniqueness.
- Reports: daily/sales/stock/empties/branch comparison including strict-mode GROUP BY fix.
- Concurrency/integrity: duplicate active sale per order blocked at DB level; duplicate `orders.sale_id` blocked; API returns 409 `duplicate_order_sale` without leaking SQL.
- Void/reconciliation: COD void returns order to approved and resets paid state; GCash/Maya void preserves verified; multiple void/re-delivery lifecycles.
- Migration preflight guards in disposable DBs (`lpg_mig_test`, `lpg_mig010_test`): 005 credit balance guard and 010 duplicate-link guards; both block with clear messages and pass after manual resolution (dry-run only).

## Manual demo verification checklist (local demo)
- [ ] Owner login, dashboard/reports/branches/prices/users.
- [ ] Customer registration/login, place COD order, My Orders history.
- [ ] Staff approve order, verify GCash/Maya reference, assign rider.
- [ ] Delivery mark delivered; sale created; stock/empties adjust.
- [ ] Owner void sale; order returns to approved; re-deliver creates new sale.
- [ ] Stock adjustment/plant delivery reflected in stock report.
- [ ] Customer denied admin endpoint; staff denied other branch.
- [ ] API request without CSRF token returns 419 (optional).

## Limitations of verification
- SMS/OTP provider is a documented design stub; no real SMS sent.
- Frontend build was not modified for defense; built SPA assets are present. Automated coverage is API-focused, not browser UI automation.
- No production deployment, real DB migration, or real customer-impacting action was performed.
