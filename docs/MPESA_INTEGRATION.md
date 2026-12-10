# M-Pesa integration and operations

## Supported payment flow

BlePOS initiates Daraja STK Push requests for platform invoice payments, tenant POS sales (retail/salon), industry module POS flows (parcel intake, gym day pass/plan sale, fleet dispatch, garage intake), gym subscription creation/renewals, and print job deposits/balances. A tenant request resolves credentials in this order: the selected branch, then the tenant. Tenant sales do not fall back to the platform shortcode unless `MPESA_ALLOW_PLATFORM_FALLBACK_FOR_TENANT_SALES` is enabled; production boot rejects that setting because tenant remittance accounting is not implemented. Platform invoice payments use platform credentials only.

Cashiers can split a POS bill (and Gym front-desk/subscription checkouts) between cash and M-Pesa. The cashier enters the cash portion and BlePOS requests STK for the remaining amount. The M-Pesa portion must be a positive whole number of Kenyan shillings because that is the amount sent to Daraja. For standard POS checkout, pending checkout data holds both payment portions and cash is not counted in shift totals until the M-Pesa callback confirms the remaining balance and settles the sale; for Gym split tenders (`gym_day_pass`, `gym_plan_sale`, `gym_subscription_create`, `gym_subscription_renew`), settlement requires the confirmed `MpesaTransaction` before recording separate `cash` and `mpesa` ledger/payment entries and updating shift totals together inside a single database transaction.

STK acceptance means only that Daraja accepted the request. A sale or payment is completed only after a callback provides matching merchant and checkout request IDs, the exact requested amount (or configured platform tolerance for non-POS invoices), and a globally unique M-Pesa receipt number (`receipt_hash`). Duplicate and concurrent callbacks are idempotent under `lockForUpdate()`, late failure callbacks cannot overwrite `confirmed`, `refund_required`, or `refunded` states, and duplicate receipt numbers across different transactions are rejected and retained as unmatched (`duplicate_provider_receipt`). Callback receipt data is matched to the credential that initiated the attempt and its platform or tenant/branch scope.

## Idempotency and concurrency safeguards

- **STK Push initiation**: Every STK Push call carries a scoped `idempotency_key_hash` (`scope` + `Idempotency-Key`) and `request_fingerprint` stored on `mpesa_transactions` with a database-level unique index (`mpesa_tx_idempotency_hash_unique`). Replaying the same key with the same parameters returns the existing transaction without submitting a duplicate Daraja prompt; reusing a key with different parameters returns HTTP `409`. Retrying after a definitive `failed` attempt requires a fresh `Idempotency-Key` (and reuses the existing pending POS sale when `sale_id` or `held_order_id` is supplied).
- **Target locking**: `PlatformInvoice` rows are locked (`lockForUpdate()`) before creating a `PlatformPayment` attempt or blocking duplicate `RETRY_BLOCKING_STATUSES` prompts. POS `Sale`, `PosHeldOrder`, `CashierShift`, and `MpesaCredential` (for module operations) rows are locked to serialize concurrent attempts across workers and shifts. `mpesa_transactions.platform_payment_id` has a unique database constraint (`mpesa_tx_platform_payment_unique`).
- **Receipt and callback locking**: `mpesa_transactions.receipt_hash` is globally unique (`mpesa_tx_receipt_hash_unique`). `MpesaCallbackController` evaluates transaction status (`failed` -> `refund_required` vs settleable -> `confirmed`) exclusively inside a `lockForUpdate()` database transaction so concurrent or out-of-order callbacks cannot overwrite finalized states or trigger duplicate settlements or duplicate refund alerts.
- **Reconciliation and module consumption**: `ReconcileMpesaTransactionJob` implements `ShouldBeUniqueUntilProcessing` and locks the transaction row before updating to `succeeded_pending_receipt`. Confirmed module/gym transactions are single-use via `operation_completed_at` inside a `lockForUpdate()` transaction that also verifies `operation_fingerprint` and amount.

## Credential ownership and safety

Credentials belong to `platform`, `tenant`, or `branch` scopes and have an environment and active/default flags. The resolver requires a single active default at the selected scope and fails closed if multiple defaults match. Branch credentials are checked against the selected tenant. Credential secrets are encrypted at rest; secret fields and the derived callback bearer token are hidden from normal model serialization. Credential edits that would change the shortcode, transaction type, environment, or supplied secrets are blocked while a transaction is unresolved. Deleting a credential through the management UI deactivates it so payment history and pending callback relationships remain available.

Callbacks use `POST /api/mpesa/callback/{token}`. The token is derived from the credential UUID and `MPESA_CALLBACK_SECRET`; the stored database value is a SHA-256 hash (`callback_token_hash` / `legacy_callback_token_hash`). Configure HTTPS and a public callback base URL. When `MPESA_CALLBACK_ALLOWED_IPS` is configured, callback source addresses must match the configured IPs or CIDRs; trusted proxy settings (`TRUSTED_PROXIES`) must preserve the real client IP. **The application does not claim or perform Safaricom cryptographic request-signature or origin-header verification** (Daraja STK callbacks do not sign HTTP headers); callback authenticity relies on HTTPS transport, secret path tokens, optional IP/CIDR allowlisting, and strict database matching against `mpesa_credential_id`, `CheckoutRequestID`, `MerchantRequestID`, scope, amount, and unused `MpesaReceiptNumber`.

Callbacks that cannot be matched or settled are retained with an encrypted copy of the raw request body. After an operator resolves the underlying cause, replay eligible records with `php artisan mpesa:reprocess-unmatched-callbacks` (optionally `--id=ID` or `--limit=N`). Replay remains idempotent and honors the same credential, request ID, amount, receipt, and scope checks. Review command output and application logs; do not copy raw callback bodies or credentials into tickets.

## Setup and account selection

Platform administrators manage platform credentials in the platform M-Pesa settings. Tenant administrators manage their own configurations in tenant M-Pesa settings and may create credentials at tenant scope or assign them to a branch they administer. A branch can have multiple stored configurations, including separate sandbox and production credentials, but each payment scope and environment must have a single active default. Keep secondary configurations inactive or non-default until intentionally selected as the collection account. The payment request uses the server-selected default; clients cannot choose a credential ID.

The credential test action verifies that the stored OAuth credentials can obtain an access token; it does not submit a payment. Use Safaricom sandbox credentials and a sandbox shortcode/passkey in sandbox mode. Confirm the selected environment, transaction type (PayBill or Buy Goods/Till), shortcode, and branch assignment before making a sandbox test request. Do not use production credentials in automated tests.

## Transaction states and recovery

| State | Meaning |
| --- | --- |
| `pending` | STK request was accepted with provider request IDs; waiting for callback or reconciliation. |
| `unknown` | Submission or status could not be confirmed; retry is blocked while reconciliation runs. |
| `succeeded_pending_receipt` | STK Query returned success, but no callback receipt is available, so the sale remains unsettled. |
| `manual_review` | An uncertain attempt exceeded its automatic reconciliation window; its reservation remains held for an operator. |
| `confirmed` | A matching success callback and receipt settled the payment. |
| `failed` | Daraja definitively rejected or failed the payment; POS stock reservation is released and a safe retry may be offered. |
| `timed_out` | The local wait window expired; this remains uncertain and is reconciliation-blocking. |
| `refund_required` | A payment arrived too late, conflicted with another attempt, or could not settle; an operator must review any external refund. |

Pending query results remain pending. STK Query result code `4999` and descriptions stating that the transaction is still being processed are treated as temporary; the reconciliation job retries with backoff rather than releasing stock. A network interruption or HTTP 5xx from the STK submission endpoint also leaves the attempt `unknown`, keeps its reservation, and blocks a duplicate prompt. If an unknown attempt has no provider request IDs, reconciliation escalates it to manual review rather than guessing its outcome. Query success alone never fabricates a receipt or marks a sale paid. Check queue and scheduler health when attempts remain unknown. For a callback stored as unmatched, investigate the recorded reason, repair the transaction/configuration association where appropriate, then replay the encrypted record. For an unresolved success or refund review, compare the Daraja portal/statement and record the operator's decision using the existing refund-review workflow.

## Automated checks

The deterministic mocked Daraja regression tests are `tests/Feature/MpesaCredentialVaultTest.php`, `tests/Feature/MpesaCallbackReconciliationTest.php`, `tests/Feature/PosMpesaSettlementTest.php`, `tests/Feature/TenantSubscriptionPaymentTest.php`, `tests/Feature/GymModuleTest.php`, and `tests/Feature/PrintWorkOrderTest.php`. They exercise credential encryption and selection, isolated invoice/POS/print/gym callback settlement, duplicate and mismatched callbacks, partial cash/M-Pesa split tender, delayed callbacks, single-use module transaction consumption, and reconciliation outcomes. `tests/Feature/ConcurrentMpesaInitiationTest.php` and `tests/Feature/PendingSaleReservationConcurrencyTest.php` use independent processes against MySQL/PostgreSQL to check concurrent branch payments and prevent duplicate STK attempts for one pending sale; SQLite skips these row-lock tests. These mocked tests are not proof of sandbox or production connectivity.

## Configuration and operations

Relevant environment variables are:

- Credentials and encryption: `MPESA_ENCRYPTION_KEY`, `MPESA_ENCRYPTION_KEYS`, `MPESA_ENCRYPTION_ACTIVE_KEY_VERSION`.
- Provider environment and endpoints: `MPESA_SANDBOX_MODE`, `MPESA_SANDBOX_BASE_URL`, `MPESA_PRODUCTION_BASE_URL`.
- Network timeouts: `MPESA_CONNECT_TIMEOUT`, `MPESA_OAUTH_TIMEOUT`, `MPESA_STK_TIMEOUT`, `MPESA_CREDENTIAL_TIMEOUT`.
- Callback: `MPESA_CALLBACK_BASE_URL`, `MPESA_CALLBACK_SECRET`, `MPESA_CALLBACK_ALLOWED_IPS`.
- Reconciliation: `MPESA_MANUAL_REVIEW_AFTER_MINUTES`, `MPESA_ALLOW_PLATFORM_FALLBACK_FOR_TENANT_SALES`.

Production requires a 32-byte decoded `MPESA_ENCRYPTION_KEY`, a callback secret of at least 32 characters, provider-supplied callback source IP/CIDRs, correctly configured trusted proxies, HTTPS, a working queue, and the Laravel scheduler. See [deployment requirements](DEPLOYMENT.md) for production boot checks, key rotation, and timeout details. The scheduler expires pending attempts and queues reconciliation every minute. Uncertain attempts keep their stock reservation and block another prompt. A successful STK Query without a receipt remains `succeeded_pending_receipt`; it does not complete the sale. Attempts without a receipt are escalated to manual review after the configured period. A definitive provider failure releases the reservation. Late or conflicting successful payments can require an externally handled refund.

## Current limits and verification status

The repository implements STK Push and callback settlement. C2B Paybill/Till listeners and automatic payment matching, B2C payouts, and automatic external refunds are not implemented. Optional initiator/security credential fields do not imply B2C support. Live Safaricom credentials, production callback reachability, provider IP configuration, and live settlement have not been verified by local automated tests. Automated tests use mocked HTTP responses and do not move money. Configure and verify the Daraja sandbox and production accounts separately before enabling collection.
