# Service Consumption Integration

## Overview

Service and production-adjacent modules use the shared universal inventory engine rather than maintaining bespoke deduction logic. `StockConsumptionResolver` resolves each consumed item's `ConsumptionPolicy` and routes stock mutations atomically through `InventoryService::adjustStockBatch` with a shared `movement_group_id` and tenant-scoped `idempotency_key`.

## Routing by Module

### 1. Salon & Service POS Checkout (`PosController`, `SaleService`)
- Salon and general service items (`item_type = service`) are sellable through `catalog_items` and `PosController`.
- Depending on `products.consumption_policy`:
  - `none` (consultations, labour-only services): creates `sale_items` without stock deductions.
  - `recipe` (e.g., hair treatment or oil change service package): expands the active `RecipeVersion` through `StockConsumptionResolver`, verifies component availability, deducts component stocks with a shared `movement_group_id`, and records movement issue costs into `sale_items.cogs_total`.
  - `manual` (when enabled on the sale line via `items.*.manual_consumptions` and `unit_id`): resolves explicit consumable quantities and units into base-unit deductions inside the same `sale` transaction.

### 2. Garage Part & Consumable Usage (`GarageController::consumePart`)
- Preserves the Garage module's operational record (`GaragePartConsumption`) and vehicle/job workflows.
- Accepts either `part_id` or `product_id` (plus optional `manual_consumptions`) and resolves deductions through `StockConsumptionResolver`.
- Issues stock via `InventoryService::adjustStockBatch` using `StockMovementType::INTERNAL_USE`, assigning a `movement_group_id` and `idempotency_key` so repeated requests cannot double-deduct parts, oils, or service-recipe consumables.

### 3. Printing Materials & Cancellation (`PrintJobService`)
- `PrintJobService::consumeMaterials()` expands each job material through `StockConsumptionResolver` and deducts stock via `InventoryService::adjustStockBatch`, preserving `PrintJobMaterial` records and unit pricing/revenue accounting.
- `PrintJobService::cancel()` reverses previously consumed materials cleanly through `InventoryService`, referencing the original movement group and maintaining idempotency and ledger balance consistency.

## Cross-Cutting Guarantees

- **Single Balance Writer:** `InventoryService` remains the sole writer of `inventory_stocks`.
- **Group Traceability:** Multi-ingredient service packages and multi-part consumptions share a single `movement_group_id` for auditability and reversal.
- **Cost Preservation:** Weighted average issue cost (`avg_cost`) is captured on every movement (`cost_total`) at the moment of consumption.
