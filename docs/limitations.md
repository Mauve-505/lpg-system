# Known Limitations and Open Business Decisions

## Launch business decisions (see `docs/unverified-decisions.md`)
- Brand name/logo, registered business name, public contact details, real branch list/service areas, operating hours, cutoff time, rush/outside-zone fees, legal/privacy/terms, SMS/OTP provider, hosting/domain, and real cylinder prices are placeholders until the owner confirms them.
- Do not show unverified third-party trademarks or certifications. The demo uses generic LPG Distributor branding.

## Technical limitations
- OTP/SMS provider is not integrated; verification works as a design stub only. With no configured provider, demonstration should not rely on SMS delivery.
- Session files and rate-limit cleanup rely on PHP/Apache configuration; production operators must set session save path/GC appropriately.
- Automated tests cover the API and DB invariants extensively; browser UI is verified manually, not with a browser automation suite.
- MySQL 8 / MariaDB 10.4+ required for generated stored column / unique index behavior used by migration 010.
- Reports provide operational JSON/CSV data; they are not a full accounting system.
- Real payment gateway reconciliation is out of scope; GCash/Maya references are manually verified by staff.

## Deliberate scope choices (defense)
- No rewrite of working modules; changes focused on correctness, demo reproducibility, defense documentation, and high-impact integrity/security controls.
- Financial/stock records are voided/reversed, not hard-deleted, to preserve audit history.
- Existing DB uniqueness conflicts require manual operator resolution; the system never silently deletes or merges business records.

## Future enhancements (not implemented)
- Browser-level E2E tests (Playwright/Cypress) for key role workflows.
- Real SMS gateway and optional payment gateway integration.
- Scheduled session-file cleanup and structured operational monitoring/alerts.
- Additional UI empty/loading/error states where backend data is slow/unavailable.
