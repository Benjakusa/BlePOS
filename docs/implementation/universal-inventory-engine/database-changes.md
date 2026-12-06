# Database Changes

All schema changes were implemented as additive migrations compatible with SQLite, MySQL, and PostgreSQL without removing legacy columns or creating parallel stock balance tables.

## 1. `2026_12_06_100000_strengthen_inventory_ledger_and_costing.php`

- **`inventory_stocks`**:
  - Added `avg_cost` (`decimal(15, 4)`, default `'0.0000'`) after `reserved_quantity`.
  - **Backfill approximation**: Existing `inventory_stocks` rows were initialized with `avg_cost = products.cost_price` (formatted to 4 decimal places) via chunked cursor updates because pre-Phase-1 purchase receipts did not persist historical cost snapshots per movement batch.
- **`stock_movements`**:
  - Added `movement_group_id` (`string(64)`, nullable) after `type`.
  - Added `idempotency_key` (`string(120)`, nullable) after `movement_group_id`.
  - Added `unit_id` (`unsignedBigInteger`, nullable) and `quantity_in_unit` (`decimal(15, 4)`, nullable) after `quantity`.
  - Added `cost_total` (`decimal(15, 4)`, nullable) after `unit_cost`.
  - Added indexes:
    - `sm_tenant_shop_idx` on `(tenant_id, shop_id)`
    - `sm_product_history_idx` on `(tenant_id, shop_id, product_id, created_at)`
    - `sm_reference_idx` on `(tenant_id, reference_type, reference_id)`
    - `sm_group_idx` on `(tenant_id, movement_group_id)`
    - `sm_tenant_idempotency_unique` unique on `(tenant_id, idempotency_key)`
- **`sale_items`**:
  - Added `movement_group_id` (`string(64)`, nullable, indexed `si_movement_group_idx`).
  - Added `cogs_total` (`decimal(15, 2)`, default `'0.00'`).

## 2. `2026_12_06_200000_create_units_and_extend_products.php`

- **`units`**:
  - Columns: `id`, `tenant_id` (nullable FK -> `tenants`), `name`, `code`, `dimension`, `is_base`, `is_system`, `is_active`, timestamps.
  - Seeded standard system units (`tenant_id = NULL`): `pcs` (Piece), `kg` (Kilogram), `g` (Gram), `l` (Litre), `ml` (Millilitre), `m` (Metre), `cm` (Centimetre), `pack` (Pack), `box` (Box), `bag` (Bag).
- **`unit_conversions`**:
  - Columns: `id`, `tenant_id` (nullable FK -> `tenants`), `product_id` (nullable FK -> `products`), `from_unit_id`, `to_unit_id`, `factor` (`decimal(18, 8)`), `is_active`, timestamps.
  - Seeded standard metric conversions: `kg -> g` (1000), `l -> ml` (1000), `m -> cm` (100).
- **`products`**:
  - Added `item_type` (`string(32)`, default `'stock_item'`, indexed `products_tenant_item_type_idx`).
  - Added `consumption_policy` (`string(32)`, default `'own_stock'`, indexed `products_tenant_policy_idx`).
  - Added `base_unit_id` (nullable FK -> `units`, `nullOnDelete`).
  - Modified `reorder_level` from `unsignedInteger` to `decimal(15, 4)` default `'5.0000'`.
  - **Conservative backfill**:
    - `track_stock = true` -> `item_type = 'stock_item'`, `consumption_policy = 'own_stock'`.
    - `track_stock = false` & `unit_of_measure = 'service'` -> `item_type = 'service'`, `consumption_policy = 'none'`.
    - `track_stock = false` (all other ambiguous records) -> `item_type = 'non_stock'`, `consumption_policy = 'none'`.
    - `base_unit_id` populated where `unit_of_measure` matched a known standard unit alias.

## 3. `2026_12_06_300000_create_recipes_tables.php`

- **`recipes`**: `id`, `tenant_id`, `product_id`, `name`, `recipe_type` (`recipe`, `bom`, `service_template`), `output_quantity`, `output_unit_id`, `status`, `active_version_id`, `is_default`, `notes`, timestamps.
- **`recipe_versions`**: `id`, `tenant_id`, `recipe_id`, `version_number`, `status`, `output_quantity`, `output_unit_id`, `effective_from`, `effective_to`, `activated_at`, `activated_by`, `created_by`, `notes`, timestamps; unique `(recipe_id, version_number)`.
- **`recipe_lines`**: `id`, `tenant_id`, `recipe_version_id`, `component_product_id`, `quantity`, `unit_id`, `wastage_percent`, `is_optional`, `sort_order`, `notes`, timestamps.
- **`products`**: Added `default_recipe_id` (nullable FK -> `recipes`, `nullOnDelete`).
- **`sale_items`**: Added `recipe_version_id` (nullable FK -> `recipe_versions`, `nullOnDelete`).
