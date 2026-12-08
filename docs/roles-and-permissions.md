# User Roles and Permission Matrix (Defense)

Roles: **Owner**, **Branch Admin**, **Staff**, **Delivery**, **Customer**.

| Capability | Owner | Branch Admin | Staff | Delivery | Customer |
|---|---|---|---|---|---|
| Login / change own password | Yes | Yes | Yes | Yes | Yes |
| View dashboard & reports (all branches) | Yes (or branch filter) | Own branch | Own branch | Own branch | Own summary |
| Manage branches / branch activation | Yes | No | No | No | No |
| Set branch prices | Yes | No | No | No | No |
| Manage users (create/edit/deactivate/reset) | All users | Own branch staff/riders only | No | No | No |
| Set branch admin | Yes | Limited own handover path via API if applicable | No | No | No |
| Manage customers | Yes | Own branch scope where supported | Yes (branch-scoped) | No | No |
| Create walk-in sale | Yes (selected branch) | Yes | Yes | No | No |
| View/void sales | Yes | Own branch | Own branch | No | Own sales only via orders/receipts where exposed |
| Create plant delivery (stock in) | Yes | Yes/own branch depending handler | Yes | No | No |
| Stock adjustment | Yes | Yes/own branch where allowed | Yes | No | No |
| View order queue | All/selected branch | Own branch | Own branch | Own branch (assignment relevant) | Own orders |
| Approve order | Yes | Yes | Yes | No | No |
| Verify/reject GCash/Maya payment | Yes | Yes | Yes | No | No |
| Cancel order | Yes | Yes | Yes | No | Yes (own pending order) |
| Assign delivery rider | Yes | Yes | Yes | No | No |
| Mark order delivered (creates sale) | Yes | Yes | Yes | Yes | No |
| Request/approve/ship/receive/cancel transfer | Yes | Branch-scoped where allowed | Branch-scoped where allowed | No | No |
| Place/update/cancel own order | No | No | No | No | Yes |
| Public signup | N/A (creates customer role) | N/A | N/A | N/A | Yes |
| Audit log | Yes | Own branch where supported | No | No | No |

## Server-side enforcement
- `require_owner()` / `require_role()` / `require_branch_manager()` / `require_order_access()` / `require_customer()` in `api/src/auth.php` and handlers.
- `branch_scope()` / `require_branch_access()` force branch isolation; staff-supplied branch headers are ignored.
- Customers only access `my/account`, `my/orders`, and related endpoints; IDs come from the session, not from request parameters.
- Accounts with `must_change_password=1` are blocked from all endpoints except password change, logout, csrf, health, and me.
- Inactive users/branches/customers are rejected on every request via DB re-read.

## Demo verification flow
1. Log in as owner: can see all branches, manage branches/prices/users/reports.
2. Log in as branchadmin1: restricted to Main Branch; can manage own staff/riders and orders.
3. Log in as staff1: branch-scoped sales/delivery processing; cannot manage branch config/users.
4. Log in as delivery1: can view/process assigned order delivery; cannot create sales manually or manage users.
5. Log in as demo1 (customer): can place/edit/cancel own orders only; cannot access admin endpoints.
6. Direct API calls to protected endpoints without a session return `401 unauthorized`; wrong-role calls return `403 forbidden`.
