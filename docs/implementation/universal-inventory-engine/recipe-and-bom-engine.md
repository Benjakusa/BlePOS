# Recipe & Bill of Materials (BOM) Engine

## 1. Data Model

- **`recipes`**: Defines the named recipe, BOM, or service material template for a parent `Product`, including `recipe_type` (`recipe`, `bom`, `service_template`), default yield (`output_quantity`, `output_unit_id`), `status`, `is_default`, and `active_version_id`.
- **`recipe_versions`**: Versioned snapshots (`version_number`, `status` in `draft | active | superseded | archived`, `effective_from`, `effective_to`, `activated_at`, `activated_by`).
- **`recipe_lines`**: Component items (`component_product_id`, `quantity`, `unit_id`, `wastage_percent`, `is_optional`, `sort_order`).

## 2. Immutability & Versioning Rules

- Once `RecipeVersion::activated_at` is set, model boot hooks on `RecipeVersion` and `RecipeLine` prevent modifying `output_quantity`, `output_unit_id`, `version_number`, or adding/updating/deleting lines. Only status superseding (`active -> superseded`) and closing `effective_to` are allowed.
- Updating a recipe creates a new `RecipeVersion` (`version_number + 1`) via `RecipeService::createVersion()` and activates it via `RecipeService::activateVersion()`.
- Historical `sale_items.recipe_version_id` preserves the exact version used at sale time.

## 3. Calculations, Wastage, Yield, and Cycle Prevention

- **Scaling & Wastage**: For a requested quantity $Q_{\text{req}}$ and version yield $Q_{\text{yield}}$:
  $$\text{line\_qty}_{\text{base}} = \text{convert}\left(Q_{\text{line}} \times \frac{Q_{\text{req}}}{Q_{\text{yield}}} \times \left(1 + \frac{\text{wastage\%}}{100}\right)\right)$$
- **Aggregation**: Repeated component lines in the same recipe are summed by `component_product_id` and sorted ascending.
- **Costing**: Each component uses `InventoryService::getApplicableUnitCost($component, $shop)` (`avg_cost` fallback `cost_price`). `RecipeService::calculateRequirements()` returns line costs, total cost, unit cost, selling price, gross profit, and ingredient cost percentage.
- **Circular Recipe Detection**: `RecipeService::validateComponents()` performs BFS graph traversal across all active and draft recipes for the tenant, rejecting self-references (`A -> A`) and transitive cycles (`A -> B -> A`).
- **Available Servings**: `RecipeService::calculateAvailableServings()` computes $\min_i \lfloor \text{available}_i / \text{required}_i \rfloor$ over non-optional ingredients and identifies the limiting ingredient.
