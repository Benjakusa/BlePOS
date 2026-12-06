# Migration and Backward Compatibility

## Schema Migrations Added

Three additive, idempotent-friendly migrations extend the existing inventory schema cleanly on SQLite, MySQL, and PostgreSQL:

1. **`2026_12_06_100000_strengthen_inventory_ledger_and_costing.php`**
   - Extends `inventory_stocks` with `avg_cost` (`decimal(15,4)`).
   - Extends `stock_movements` with `movement_group_id`, tenant-scoped unique `idempotency_key`, `cost_total`, `unit_id`, `quantity_in_unit`, and five query/lookup indexes covering tenant/shop, product/movement history, references, movement groups, and idempotency keys.
   - Extends `sale_items` with `movement_group_id` and `cogs_total`.
   - Backfills initial `inventory_stocks.avg_cost` conservatively from `products.cost_price`.

2. **`2026_12_06_200000_create_units_and_extend_products.php`**
   - Creates `units` and `unit_conversions` tables.
   - Seeds 10 system units (`pcs`, `kg`, `g`, `l`, `ml`, `m`, `cm`, `pack`, `box`, `bag`) and standard metric conversions (`1 kg = 1,000 g`, `1 l = 1,000 ml`, `1 m = 100 cm`).
   - Extends `products` with `item_type`, `consumption_policy`, `base_unit_id`, and changes `reorder_level` to `decimal(15,4)` for fractional stock thresholds.
   - Backfills existing `products` conservatively: `track_stock = true` maps to `stock_item` + `own_stock`; `track_stock = false` avoids guessing service status for ambiguous items unless clearly indicated.

3. **`2026_12_06_300000_create_recipes_tables.php`**
   - Creates `recipes`, `recipe_versions`, and `recipe_lines` with tenant scoping, foreign keys, and constraints.
   - Extends `products` with `default_recipe_id` and `sale_items` with `recipe_version_id`.

## Cross-Database Compatibility

- Uses `insertOrIgnore` in `InventoryService::lockOrCreateStockRow()` and chunked backfills inside migrations so DDL and runtime queries operate identically on SQLite, MySQL, and PostgreSQL.
- Avoids engine-specific `UPERT`/`ON CONFLICT` raw SQL fragments in application code.

## Legacy API & Column Preservation

- **Preserved columns:** `products.track_stock`, `products.unit_of_measure`, `products.cost_price`, and all existing JSON/metadata fields remain intact and populated.
- **POS API compatibility:** Existing checkout payloads continue working unchanged; optional fields (`unit_id`, `manual_consumptions`) are additive, and `Idempotency-Key` header semantics are preserved.
- **Historical movements:** Existing `stock_movements` records retain legacy `type` strings seamlessly via `StockMovementType::tryFromLegacy()`, without mutating historical balances or costs.
- **Reversibility:** All three migrations include explicit `down()` methods dropping added tables, indexes, and columns non-destructively with respect to core POS tables.
