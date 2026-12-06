# Universal Multi-Industry Inventory & Product Consumption Engine — Implementation Summary

## 1. Overview

This implementation upgrades BlePOS's inventory subsystem into a single, configurable, multi-industry inventory and product consumption engine built directly on the existing Laravel modular monolith (`products`, `catalog_items`, `inventory_stocks`, `stock_movements`, `InventoryService`, `SaleService`, and `AccountingService`).

All five operational models now share the same transactional engine without creating parallel inventory tables or industry-specific inventory engines:
- **Retail finished goods** (`item_type = finished_good` / `stock_item`, `consumption_policy = own_stock`)
- **Restaurants & hotels** (`item_type = composite`, `consumption_policy = recipe`)
- **Manufacturing BOMs** (`item_type = composite`, `consumption_policy = recipe` with `recipe_type = bom`)
- **Material-consuming services** (`item_type = service`, `consumption_policy = recipe` or `manual`)
- **Zero-inventory professional services** (`item_type = service`, `consumption_policy = none`)

## 2. What Was Implemented (By Phase)

- **Phase 0 — Stabilisation & Concurrency**:
  - Added `App\Enums\StockMovementType` centralizing all 13 movement types (`sale`, `void`, `receipt`, `adjustment`, `waste`, `damage`, `return`, `internal_use`, `batch_intake`, `reserve`, `reserve_consume`, `reserve_release`, `reusable_return`).
  - Hardened `InventoryService::adjustStock` and added `InventoryService::adjustStockBatch` with race-safe `insertOrIgnore` + `lockForUpdate` row initialization, ascending `product_id` lock ordering, deadlock retry (`runWithDeadlockRetry`), BCMath decimal arithmetic (`scale = 4`), and distinct errors for insufficient physical stock vs pending M-Pesa reserved stock.
  - Hardened `SaleService::voidSale` with `lockForUpdate()` on `Sale`, rechecked completion status inside the transaction, reversal from original `sale` `StockMovement` rows (including reusable-product `availability_released_at` coordination, pharmacy batch/prescription restoration via `PharmacyService::reverseSaleDispensing`, open `CashierShift` total reversal, and idempotent `AccountingService::voidSaleJournal`).
- **Phase 1 — Ledger Strengthening & Weighted Average Costing**:
  - Extended `stock_movements` with `movement_group_id`, `idempotency_key` (unique per tenant), `cost_total`, `unit_id`, `quantity_in_unit`, and query indexes.
  - Extended `inventory_stocks` with `avg_cost` (`decimal(15,4)`) and `sale_items` with `movement_group_id` and `cogs_total`.
  - Implemented weighted average costing (`((Q_old * C_old) + (Q_new * C_new)) / (Q_old + Q_new)`) on receipts and issue cost snapshots on outbound movements, driving `SaleService` and `AccountingService` COGS.
  - Added `php artisan inventory:verify-ledger` (`App\Console\Commands\VerifyInventoryLedger`).
- **Phase 2 — Universal Item Classification & Units**:
  - Added `App\Enums\ProductItemType`, `App\Enums\ConsumptionPolicy`, `units`, `unit_conversions`, `App\Models\Unit`, `App\Models\UnitConversion`, and `App\Services\UnitConverter`.
  - Extended `products` with `item_type`, `consumption_policy`, `base_unit_id`, and decimal `reorder_level` (`decimal(15,4)`), with conservative data backfill.
- **Phase 3 — Recipe & BOM Engine**:
  - Added `recipes`, `recipe_versions`, `recipe_lines`, `products.default_recipe_id`, `sale_items.recipe_version_id`, and `App\Services\RecipeService`.
  - Enforced immutability on activated `RecipeVersion` and `RecipeLine` models, circular dependency rejection, unit conversion, wastage %, yield scaling, recipe costing, and available-servings calculation (`calculateAvailableServings`).
- **Phases 4 & 5 — Stock Consumption Resolver, POS & M-Pesa Integration**:
  - Created `App\Services\StockConsumptionResolver` supporting `own_stock`, `recipe`, `manual`, and `none` policies with deterministic `product_id` lock sorting.
  - Integrated into `SaleService::createSale`, `InventoryService::reserveForPendingSale`, `PosController`, and `ProductLookupController` (including recipe component M-Pesa reservations and ingredient-level availability in POS lookup).
- **Phase 6 & Section 13 — Service Consumption & Tenant Capabilities**:
  - Created `App\Services\TenantCapabilities` reusing `industry_templates`, `tenant_module_entitlements`, `tenants.settings`, and `ModuleService`.
  - Refactored `GarageController::consumePart` and `PrintJobService` (`consumeMaterials`, `cancel`) to route through `StockConsumptionResolver` and `InventoryService::adjustStockBatch` with movement groups and idempotency keys.
- **Frontend (Blade & Tailwind)**:
  - Updated product creation/editing, stock receiving, inventory stock levels (weighted average cost, valuation, classification, available servings & limiting ingredient), and movement ledger views.
  - Added `RecipeController` and `resources/views/tenant/inventory/recipes/` views (`index`, `create`, `show`, `edit`) plus sidebar navigation.

## 3. Files Created and Modified

### New Migrations
- `database/migrations/2026_12_06_100000_strengthen_inventory_ledger_and_costing.php`
- `database/migrations/2026_12_06_200000_create_units_and_extend_products.php`
- `database/migrations/2026_12_06_300000_create_recipes_tables.php`

### New Enums, Models, Services, Controllers, Commands
- `app/Enums/StockMovementType.php`, `app/Enums/ProductItemType.php`, `app/Enums/ConsumptionPolicy.php`
- `app/Models/Unit.php`, `app/Models/UnitConversion.php`, `app/Models/Recipe.php`, `app/Models/RecipeVersion.php`, `app/Models/RecipeLine.php`
- `app/Services/UnitConverter.php`, `app/Services/RecipeService.php`, `app/Services/StockConsumptionResolver.php`, `app/Services/TenantCapabilities.php`
- `app/Http/Controllers/Tenant/RecipeController.php`
- `app/Console/Commands/VerifyInventoryLedger.php`

### Modified Core Files
- `app/Models/Product.php`, `app/Models/InventoryStock.php`, `app/Models/StockMovement.php`, `app/Models/SaleItem.php`
- `app/Services/InventoryService.php`, `app/Services/SaleService.php`, `app/Services/AccountingService.php`, `app/Services/PharmacyService.php`, `app/Services/Printing/PrintJobService.php`
- `app/Http/Controllers/Tenant/InventoryController.php`, `app/Http/Controllers/Tenant/PosController.php`, `app/Http/Controllers/Tenant/ProductLookupController.php`, `app/Http/Controllers/Tenant/Garage/GarageController.php`, `app/Http/Controllers/Tenant/Agrovet/AgrovetController.php`
- `app/Console/Commands/ReleaseReusableProductStock.php`
- `routes/web.php`
- `resources/views/tenant/layout.blade.php` and `resources/views/tenant/inventory/*`

## 4. Verification Summary

- All 29 newly created feature tests (243 assertions) across Phases 0–7 passed (`InventoryPhase0StabilisationTest` through `InventoryPhase7FrontendAndTenancyTest`), and the broader 19-suite inventory, POS, module, and isolation regression run passed (`91 tests, 556 assertions`).
- PHPStan level 5 (`./vendor/bin/phpstan analyse`) passed with 0 errors.
- Laravel Pint passed on all newly introduced classes (including `RecipeController` and `InventoryController`). `npm run build` succeeded.
- See [testing-report.md](testing-report.md) for full suite numbers, pre-existing baseline failures, and environment database coverage.
