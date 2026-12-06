# POS & M-Pesa Integration

## 1. Consumption Resolution (`StockConsumptionResolver`)

`App\Services\StockConsumptionResolver` evaluates each line item's `ConsumptionPolicy`:
- **`own_stock`**: Deducts the sold product itself if `track_stock = true` (with unit conversion if `unit_id` differs from `base_unit_id`).
- **`recipe`**: Resolves the active `RecipeVersion`, expands ingredients/components, applies yield and wastage, converts to each component's `base_unit_id`, and returns component deductions.
- **`manual`**: Validates and converts operator-provided `manual_consumptions` (`product_id`, `quantity`, `unit_id`).
- **`none`**: Produces zero stock deductions and `0.00` COGS.

`resolveBatch()` aggregates component requirements across the entire cart, checks availability against `InventoryStock` (`quantity - reserved_quantity` unless `inventory.negative_stock` is enabled), and sorts affected `product_id`s ascending.

## 2. POS Sale Lifecycle (`SaleService::createSale`)

1. Locks `Product` and `CatalogItem` rows in ascending `product_id` order.
2. Runs `StockConsumptionResolver::resolveBatch()`.
3. Creates `SaleItem` rows recording `recipe_version_id`, `movement_group_id`, `unit_cost`, and `cogs_total`.
4. Executes all deductions via `InventoryService::adjustStockBatch()` with per-line `movement_group_id` and deterministic `idempotency_key` (`sale:{sale_id}:line:{lineIndex}:comp:{product_id}`).
5. Updates each `SaleItem`'s `unit_cost` and `cogs_total` from the actual `StockMovement.cost_total` issue snapshots.
6. `AccountingService::recordSaleJournal()` posts COGS (`5010`) and Inventory Asset (`1050`) from `SaleItem.cogs_total`.

## 3. Sale Voiding (`SaleService::voidSale`)

- Locks `Sale` (`lockForUpdate()`) and verifies `isCompleted()`, plus checks no prior `void` movement exists in `stock_movements`.
- Aggregates original `sale` movements for that `Sale`, subtracts any already-processed `reusable_return` movements for its `SaleItem`s, and marks unreleased reusable items as `availability_released_at = now()`.
- Restores exact deducted quantities and original issue cost snapshots via `InventoryService::adjustStockBatch()` (`type = StockMovementType::VOID`), ensuring recipe updates or supplier price changes after the sale never affect void restoration.
- Reverses `PharmacyBatch` / `PharmacyPrescriptionItem` balances via `PharmacyService::reverseSaleDispensing()`.
- Reverses `cash_sales`, `mpesa_sales`, `card_sales`, and `expected_cash` on open `CashierShift`s.
- Reverses the general ledger journal entry exactly once (`AccountingService::voidSaleJournal()`).

## 4. M-Pesa Pending Reservations

- `InventoryService::reserveForPendingSale()` calls `StockConsumptionResolver::resolveBatch()` so pending M-Pesa checkouts for recipe-based products reserve the **component ingredients** (not the unstocked composite parent) in `sale_stock_reservations` and `inventory_stocks.reserved_quantity`.
- Concurrent cash or M-Pesa checkouts cannot consume reserved ingredients.
- On confirmed callback (`SaleService::finalizeVerifiedMpesaSale()`), `settlePendingSaleReservation($sale, 'consumed')` releases the reservation hold and `createSale()` deducts the ingredients atomically.
- On failure, cancellation, or timeout (`ExpirePendingMpesaTransactionsCommand`), `releasePendingMpesaStock()` releases all ingredient reservations.
