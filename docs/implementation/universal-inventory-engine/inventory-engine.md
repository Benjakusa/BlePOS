# Inventory Engine Architecture & Mechanics

## 1. Single Source of Truth

`App\Services\InventoryService` remains the **only** service permitted to mutate `inventory_stocks.quantity`, `inventory_stocks.reserved_quantity`, and `inventory_stocks.avg_cost`, and to append rows to `stock_movements`.

## 2. Concurrency & Race Safety

- **Missing balance row creation**: `InventoryService::lockOrCreateStockRow()` acquires `lockForUpdate()` first; if missing, it runs `DB::table('inventory_stocks')->insertOrIgnore(...)` (safe on SQLite, MySQL, and PostgreSQL without aborting active Postgres transactions) and immediately re-queries with `lockForUpdate()->firstOrFail()`.
- **Deterministic lock ordering**: `InventoryService::adjustStockBatch()` sorts all operations by `product_id` ascending before locking `inventory_stocks` rows, eliminating circular wait deadlocks across concurrent multi-item checkouts.
- **Deadlock retry**: `InventoryService::runWithDeadlockRetry()` retries outermost transactions (up to 3 attempts) on transient SQLSTATE `40001` / `40P01`, MySQL `1213` / `1205`, or lock errors; nested calls inside an existing transaction (`DB::transactionLevel() > 0`) wrap in `DB::transaction()` so savepoints roll back cleanly on validation errors.
- **Insufficient vs Reserved Stock**:
  - When `balance_before < requested` (and `allow_negative_stock` is false): throws `ValidationException` with `"Insufficient stock for {name}: {onHand} on hand, requested {requested}."`
  - When `reserved_quantity > 0` and `balance_after < reserved_quantity`: throws `ValidationException` with `"Insufficient unreserved stock for {name}: {available} available ({reserved} reserved for another pending M-Pesa checkout)."`

## 3. Decimal-Safe Arithmetic & Unit Conversion

- All inventory quantity calculations use BCMath (`scale = 4` for quantities, `scale = 8` for intermediate cost/conversion ratios, `roundDecimal()` half-up rounding). PHP floats are not used for stock balance arithmetic.
- `App\Services\UnitConverter` handles conversions between compatible units (`kg <-> g`, `l <-> ml`, `m <-> cm`, plus tenant- or product-scoped package conversions) and converts purchase unit costs into base unit costs (`convertUnitCost()`). Incompatible cross-dimensional conversions (`mass <-> volume`, `mass <-> length`, `count <-> mass`) are rejected.

## 4. Weighted Average Costing

- On inbound receipts (`RECEIPT`, `BATCH_INTAKE`, `VOID`, `RETURN`):
  $$\text{avg\_cost}_{\text{new}} = \frac{(\max(0, Q_{\text{old}}) \times C_{\text{old}}) + (Q_{\text{in}} \times C_{\text{in}})}{\max(0, Q_{\text{old}}) + Q_{\text{in}}}$$
- On outbound issues (`SALE`, `WASTE`, `DAMAGE`, `INTERNAL_USE`, negative `ADJUSTMENT`):
  - Uses `inventory_stocks.avg_cost` (falling back to `products.cost_price` if `avg_cost <= 0`).
  - Snapshots `unit_cost` and `cost_total` on `stock_movements` so historical movements are never recalculated when supplier prices change.
- `products.cost_price` continues to be updated on receipts with an explicit `unitCost` as the last purchase cost for backward compatibility.

## 5. Idempotency & Movement Grouping

- Single-item mutations accept an optional `idempotency_key` enforced by both locked transaction lookup and the unique index `(tenant_id, idempotency_key)`.
- Batch mutations (`adjustStockBatch`) link related movements via `movement_group_id` (ULID) and assign deterministic per-operation idempotency keys (`"{baseKey}:{idx}:{productId}"`) when a batch `idempotencyKey` is provided.

## 6. Ledger Verification Command

`php artisan inventory:verify-ledger [--tenant=] [--shop=] [--json]` performs a read-only audit checking:
1. `inventory_stocks.quantity` vs `SUM(stock_movements.quantity)` (excluding zero-delta reservation entries).
2. `balance_before + quantity == balance_after` and continuous chain linking per `(tenant_id, shop_id, product_id)`.
3. `inventory_stocks.reserved_quantity` vs `SUM(sale_stock_reservations.quantity)` (`status = 'reserved'`).
4. Missing `sale` movements for completed `own_stock` sale items and duplicate `void` reversals.
