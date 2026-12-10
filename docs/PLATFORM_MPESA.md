# BlePOS — Safaricom M-Pesa Daraja Integration

> [!NOTE]
> **STK PUSH & CALLBACK SETTLEMENT IMPLEMENTED (LIVE CREDENTIALS OPERATIONAL)**
>
> BlePOS implements Daraja STK Push initiation, tokenized callback settlement, STK Query reconciliation, idempotency enforcement, and refund-review workflows for platform invoices, POS checkouts (including cash + M-Pesa split tender), print jobs, gym subscriptions, and module POS operations. Live Safaricom sandbox/production collection requires configuring deployment-side credentials, `MPESA_CALLBACK_SECRET`, `MPESA_CALLBACK_ALLOWED_IPS`, trusted proxies, and public HTTPS callback reachability.

---

## 1. Implemented Workflow Architecture

BlePOS integrates with Safaricom's Daraja 2.0 M-Pesa Express (STK Push) APIs:

1. **Lipa na M-Pesa Online (STK Push)**:
   - Server-priced checkouts, invoices, print jobs, and gym/module operations create an `MpesaTransaction` with a scoped `idempotency_key_hash` and `request_fingerprint` before calling `/mpesa/stkpush/v1/processrequest`.
   - Uncertain submission outcomes (network timeout / HTTP 5xx) move the attempt to `unknown`, retain stock reservations, block duplicate prompts, and dispatch `ReconcileMpesaTransactionJob` (`/mpesa/stkpushquery/v1/query`).
   - Settlement happens only after a valid callback confirms `ResultCode = 0`, matching `CheckoutRequestID`, `MerchantRequestID`, expected amount, credential scope, and an unused `MpesaReceiptNumber`.
2. **Not Implemented (Out of Scope)**:
   - Unsolicited C2B Paybill/Till listeners and statement auto-matching, B2C payouts, and automated external Daraja refunds are **not** implemented. Late or conflicting paid callbacks are flagged `refund_required` for external operator review.
3. **Credential & Shop-Level Scoping**:
   - Credentials belong to `platform`, `tenant`, or `branch` scopes (`branch -> tenant -> platform` for platform billing only; tenant sales never fall back to platform credentials unless explicitly overridden in non-production).

---

## 2. Security & Idempotency Safeguards

- **Callback Authentication & Verification**: `POST /api/mpesa/callback/{token}` enforces an optional source IP/CIDR allowlist (`MPESA_CALLBACK_ALLOWED_IPS`, evaluated against the trusted-proxy-resolved client IP) and a per-credential bearer path token derived via HMAC-SHA256 from the credential UUID and `MPESA_CALLBACK_SECRET` (matched by SHA-256 hash against `callback_token_hash` / `legacy_callback_token_hash`). **BlePOS does not claim or perform Safaricom cryptographic request-signature or origin-header verification**, as Daraja STK Push callbacks do not sign HTTP headers.
- **Database & Transaction Idempotency**: Unique constraints on `(mpesa_credential_id, checkout_request_id)`, `idempotency_key_hash`, `receipt_hash`, and `platform_payment_id` plus `lockForUpdate()` row locks prevent duplicate STK prompts, duplicate receipt crediting, late callback overwrites of confirmed/refunded states, and duplicate invoice/subscription/sale/credit settlement.
- **Unmatched Callback Retention**: Unmatched, mismatched, or duplicate-receipt callbacks are persisted encrypted at rest (`unmatched_mpesa_callbacks`) for operator inspection and idempotent CLI replay (`php artisan mpesa:reprocess-unmatched-callbacks`).

---

## 3. Authoritative References

- Operations & deployment spec: [M-Pesa Integration and Operations](MPESA_INTEGRATION.md)
- Transactions & unmatched callbacks: `database/migrations/2026_11_25_210000_create_mpesa_transactions_and_unmatched_callbacks.php`, `database/migrations/2026_12_09_100000_enforce_mpesa_idempotency_and_receipt_uniqueness.php`
- Services & controllers: `App\Services\MpesaStkPushService`, `App\Http\Controllers\MpesaCallbackController`, `App\Jobs\ReconcileMpesaTransactionJob`
