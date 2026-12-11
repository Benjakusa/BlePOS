# Printing & Branding Work-Order Module

A multi-tenant print-shop work-order system built on integer minor units (`KES * 100`), server-side rate-card pricing, inventory-backed material consumption, M-Pesa STK Push deposits/finals, and KRA eTIMS fiscalization on completion.

---

## 1. Work-Order Lifecycle (ASCII)

```text
  [draft] ──quote()──▶ [quoted] ──approve()──▶ [approved]
                            │                      │
                            │                      │ startProduction() (requires deposit_paid >= deposit_required)
                            ▼                      ▼
                       [cancelled] ◀──────── [in_production] ◀──┐
                            ▲                      │             │
                            │                      ▼             │
                            │                 [finishing] ──rework()
                            │                      │             │
                            │         markReady()  ▼ (QC pass)   │
                            │             [ready_for_pickup] ────┘
                            │                      │
                            │      markCollected() ▼
                            │                 [collected]
                            │                      │
                            │         complete()   ▼ (balance_due == 0 && eTIMS issued)
                            │                 [completed]
                            │
   (any active pre-collected state) ──hold()──▶ [on_hold] ──resume()──▶ (previous active state)
```

---

## 2. Server-Side Pricing Algorithm (`PrintPricingService`)

All money is stored and computed in **integer minor units (`KES * 100`)**.  
Spec modifiers and rush multipliers are stored as **integer basis points (`10000 = 1.00x`)**.

1. **Rule lookup**: Active `print_pricing_rules` row for `(tenant_id, item_type)` where `effective_from <= today` and (`effective_to IS NULL` or `effective_to >= today`).
2. **Base calculation**:
   - `per_sqm`: `round((width_cm/100) * (height_cm/100) * base_rate * sides * quantity)` (`double` = 2 sides, `single` = 1).
   - `per_unit`: `base_rate * quantity`.
   - `tiered`: highest `tier_breaks` entry with `min_qty <= quantity`, `rate * quantity`.
3. **Spec modifiers**: Multiplies running total by `(bp / 10000)` for each matching spec value (including list specs like `finishing` or `placement`).
4. **Finishing rates**:
   - Flat key (`eyelets`): `rate * quantity`
   - Perimeter key (`*_per_m`): `round(rate_per_m * 2 * ((w + h) / 100) * quantity)`
   - Area key (`*_per_sqm`): `round(rate_per_sqm * area_sqm * quantity)`
5. **Minimum charge floor**: Raises running total to `min_charge` if lower.
6. **Rush surcharge**: If `rush = true` and `deadline_at` is within `rush_threshold_hours` (default `48h`), multiplies by `(rush_multiplier / 10000)` (default `1.25x`).

### Worked Examples
- **Banner (`per_sqm`)**: 200×100 cm (`2.0 sqm`), `mesh` (`14000 bps = 1.4x`), `eyelets` (`5000` minor), `hem_per_m` (`10000` minor × `6m` perimeter):  
  `2.0 * 100000 = 200000` → `× 1.4 = 280000` → `+ 5000 + 60000 = 345000` minor (`KES 3,450.00`).
- **Business Cards (`tiered`)**: `qty = 600`, tier `500+ => 900` minor/card, `2` sides (`15000 bps = 1.5x`):  
  `600 * 900 = 540000` → `× 1.5 = 810000` minor (`KES 8,100.00`).
- **T-Shirt (`per_unit`)**: `qty = 10`, `base_rate = 75000`, `sublimation` (`11500 bps = 1.15x`):  
  `10 * 75000 = 750000` → `× 1.15 = 862500` minor (`KES 8,625.00`).

---

## 3. Permission Map

| Permission | Scope |
| :--- | :--- |
| `print.view` | View work orders, job details, and reports |
| `print.create` | Create jobs and run server-side quote previews |
| `print.approve` | Approve quotes and set deposit requirements |
| `print.production` | Start production, finishing, QC ready, hold/resume, rework |
| `print.complete` | Mark collected and complete work orders |
| `print.cancel` | Cancel work orders, restore inventory, issue refunds |
| `print.override_price` | Override server-computed item totals (audited with reason) |
| `print.manage_pricing` | Create/update tenant rate card rules |
| `print.manage_clients` | Create/search/update printing clients |

---

## 4. M-Pesa Deposit & Final Payment Flow

1. `PrintJobPaymentService::initiateMpesaPayment()` calls `MpesaStkPushService::initiate()` with `operationType = 'print_job_deposit'` (or `'print_job_final'`) and `operationFingerprint = "pj:{jobId}:{kind}:{attemptUuid}"`.
2. Creates a `print_job_payments` row (`status = 'pending'`, linked to `mpesa_transaction_id`).
3. `MpesaCallbackController` verifies the Daraja callback and delegates `print_job_*` transactions to `PrintJobPaymentService::confirm()`.
4. `confirm()` locks the payment and job rows, marks `status = 'paid'`, stores `provider_receipt`, recomputes `deposit_paid`/`final_paid`/`balance_due`, and auto-transitions `approved → in_production` once `deposit_paid >= deposit_required`.

### Split Cash + M-Pesa

On a job's payment form, choose **Split: Cash + M-Pesa** and enter the cash portion. The server records that portion as a normal cash payment under the open cashier shift, updates the job balance, and returns to the job. Then choose **M-Pesa** and send an STK prompt for the updated remaining deposit or balance. The two legs are recorded separately so a failed or pending M-Pesa attempt never duplicates the already-recorded cash.

---

## 5. eTIMS Timing & Retry

- Deposits and partial payments produce **payment receipts only**.
- On `collected` with `balance_due == 0`, `PrintFiscalizationService::dispatchSubmission()` queues `SubmitPrintJobFiscalizationJob` (with exponential backoff retries).
- `complete()` blocks with `fiscalization_pending` until `fiscal_status = 'issued'` whenever eTIMS is enabled.
- Scheduled command `printing:retry-fiscalization` runs every 15 minutes for failed/pending submissions.

---

## 6. Adding a New `item_type` in 3 Steps

1. **Enum / Constant**: Add the new type slug to `PrintJobItem::ITEM_TYPES`.
2. **Specs Validator & UI**: Add any type-specific spec rules to `StorePrintJobRequest` / `QuotePreviewRequest` and the dynamic spec fields in `resources/views/tenant/printing/jobs-create.blade.php`.
3. **Default Pricing Rule**: Add the default rate-card entry in `PrintPricingService::seedDefaultRulesForTenant()`.
