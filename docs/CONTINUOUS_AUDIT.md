# Continuous audit: current implementation

## Inventory integrity workflow

BlePOS records successful and rejected tenant write requests in `tenant_audit_events`. Each entry includes the tenant, active branch, signed-in user, route, outcome, status code, timestamp, and a correlation ID. Sensitive request bodies are not copied into the audit event. These event rows and the issue history rows are append-only at the database level.

`audit:reconcile-inventory` runs hourly for active, trial, and provisioned tenants. It calls the existing deterministic `inventory:verify-ledger` checks and records findings in `tenant_audit_issues`. The checks cover stock totals versus movement totals, missing stock rows, movement arithmetic and continuity, reservation totals, duplicate void reversals, and completed sales missing a stock deduction. A stable tenant-scoped key groups repeated findings. A finding that returns after resolution is reopened and administrators are notified again.

Closing a cashier shift with a non-zero cash variance also records a `cash.shift_variance` finding in the same issue centre. Shortages are high severity and overages are medium severity. This check runs transactionally with shift closure and links to the exact shift and its Z report; it does not post a journal entry or change cash records.

Stock movements also perform a targeted stock-versus-ledger check for the changed product and branch. This catches a mismatch during a normal stock workflow without scanning the tenant's full inventory on every movement.

Tenant owners and users with `users.manage` can open Audit & Issues. The same authorization protects direct links, issue details, investigation actions, notification polling, and notification reads. Audit notifications are sent only to these tenant administrators. Each finding gets an action from the central audit action registry; inventory findings open the issue's investigation page with the affected branch's movement history and recommended next step.

A stock quantity mismatch can be corrected only after an administrator records an investigation note, an administrator proposes a verified physical count, and a different administrator with `inventory.adjust` approves it. The correction locks and rechecks the affected stock and ledger values. It appends a linked adjustment movement and verifies that the stored stock and ledger agree before resolving the issue. If the first movement proves that a known opening balance is missing, the confirmed correction records that opening movement from the verified count and preserves the original movements. No audit detection or scheduled job changes stock quantities. Stale proposals, rejected approvals, ambiguous history, and failed verification do not resolve the issue.

## Supported rule keys

| Rule | Detection | Available guided correction |
| --- | --- | --- |
| `inventory.quantity_mismatch` | Stock balance differs from movement total | Verified physical count with two-person approval |
| `inventory.missing_stock_row` | Movements exist without a balance row | Verified physical count with two-person approval |
| `inventory.movement_math_mismatch` | A movement's before, quantity, and after values do not add up | Investigate; no automatic rewrite |
| `inventory.chain_gap` | A movement's starting balance differs from the prior ending balance | Investigate; no automatic rewrite |
| `inventory.reservation_mismatch` | Reserved quantity differs from open reservations | Investigate; no automatic rewrite |
| `inventory.duplicate_void_movement` | A void reversal exceeds the sale's original deductions | Investigate; original sale history is preserved |
| `inventory.missing_sale_movement` | A completed stock-tracked sale has no matching deduction | Investigate; no guessed deduction |
| `cash.shift_variance` | Counted cash differs from the shift's expected cash at close | Review the shift, cash movements, and notes; no automatic cash or journal adjustment |

## Current boundaries

This is the first complete vertical slice. Other modules already have workflow-specific ledgers and audit hooks, but payment-to-sale, supplier/customer balance, and tenant-configurable audit rules are not yet connected to this issue centre. There is no AI integration in the current application, so findings are deterministic and use only verified application data. The existing notification centre checks for new in-app alerts every 30 seconds while its page is visible and checks again when the user returns to the tab. It updates the bell and shows a popup without reloading the page. There is no WebSocket, browser push, SMS, or email transport configured, so alerts do not arrive when the app is closed. The hourly job is a backup check for inventory; cash variance findings are recorded at shift close. Failed/rejected write attempts are captured in the central event table when tenant identity and user context are available, while existing business activity reports continue to show successful actions.

Run the reconciliation manually with `php artisan audit:reconcile-inventory`, optionally with `--tenant=<id>`. The JSON summary is available with `--json`. The scheduler requires the application's Laravel scheduler to be running in production.
