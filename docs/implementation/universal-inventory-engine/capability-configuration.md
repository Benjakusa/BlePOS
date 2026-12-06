# Tenant Capability Configuration

## Overview

`App\Services\TenantCapabilities` decouples business behaviour from hardcoded industry-name checks. Rather than restricting features exclusively by tenant industry slug (for example, allowing recipes only for `restaurant`), businesses can combine retail sales, prepared recipes, manufacturing BOMs, and service consumption within the same tenant.

## Capability Keys

`TenantCapabilities::ALL_KEYS` defines the supported operational flags:

| Key | Purpose |
| --- | --- |
| `inventory.direct_sales` | Direct sale of stocked finished goods and merchandise |
| `inventory.recipes` | Multi-ingredient recipe expansion at sale/service time |
| `inventory.bom` | Multi-component Bill of Materials configuration |
| `inventory.production` | Internal assembly / production runs converting raw materials into finished goods |
| `inventory.service_consumption` | Consumables and recipe deductions attached to service delivery |
| `inventory.negative_stock` | Allows stock balance to drop below zero when explicitly permitted |
| `inventory.unit_conversions` | Purchasing and consuming in compatible units via `UnitConverter` |
| `inventory.batch_tracking` | Batch-level inventory intake and dispensing (e.g., pharmacy batches) |
| `inventory.expiry_tracking` | Expiry tracking on batch/perishable stock |
| `inventory.multiple_locations` | Multi-shop / multi-location stock tracking |

## Resolution Precedence

Capabilities are evaluated from lowest to highest precedence:

1. **Industry defaults (with alias normalization):** Default capabilities inferred for the tenant's industry profile.
2. **Module entitlements:** Active `TenantModuleEntitlement` slugs mapped to corresponding inventory capabilities.
3. **Industry template configuration:** Explicit overrides in `IndustryTemplate.settings['capabilities']`.
4. **Tenant configuration overrides:** Explicit tenant overrides in `Tenant.settings['capabilities']` (and `Tenant.settings['allow_negative_stock']` for `inventory.negative_stock`).

> [!NOTE]
> Dotted capability keys such as `'inventory.negative_stock'` are stored as flat keys inside the `capabilities` map and read as flat keys rather than nested dot paths via `data_get()`.

## Hybrid Business Support

Because item classification (`ProductItemType`), consumption behaviour (`ConsumptionPolicy`), and tenant capabilities are independent:

- A hotel or resort can sell bottled beverages (`finished_good` + `own_stock`), kitchen dishes (`composite` + `recipe`), and spa/laundry treatments (`service` + `recipe` or `none`) under one tenant.
- Commercial vs custom overrides are additive per tenant without affecting sibling tenants.
