# Analytics data sources

Analytics screens and exports are derived from persisted application records. Empty datasets display zero counts or an explicit “No data” state; they do not claim 100% rates or successful certification without evidence.

## Tenant analytics

- POS sales totals, discounts, tenders, trends, and product rankings come from completed tenant sales, sale payments, and sale items.
- Printing sales totals come from accepted print jobs, scoped by tenant, branch, and selected period. Legacy work orders fall back to their stored KES totals when the newer minor-unit total is unset. Split payment tender totals come from paid print-job payments and legacy print-payment rows; backfilled legacy payment rows are deduplicated.
- Printing tax is derived from inclusive job totals using the same 16% VAT calculation as the print-job eTIMS payload because print jobs do not store a separate tax amount.
- Branch comparisons are limited to the requested branch or the user's assigned branches. Tenant owners and users with `shops.all.manage` can compare all tenant branches.
- Product labels are resolved only from products belonging to the same tenant as the sale.
- The owner dashboard's seven-day chart uses completed sales grouped by sale date and approved expenses grouped by expense date. Both datasets are scoped to the tenant and active branch when one is selected.
- Industry cards query the tenant's operational records. Current inventory, membership, vehicle, subscription, and status counts are snapshots; date-range sales figures are period totals.

## Platform analytics

- Tenant, branch, register, subscription, invoice, payment, support, security, module-entitlement, and eTIMS figures come from their respective platform tables.
- Industry distribution groups the industries actually stored for tenants, including unrecognized values and missing values (`unknown`).
- Retention, collection, and support SLA rates are absent when their denominator has no source records.
- eTIMS displays `CERTIFIED` only when every stored certification check passed and the KRA sign-off has its reference, details, verification timestamp, and verifier. No certification rows display `NOT CONFIGURED`.
- MRR and billing totals are current/all-time aggregates. The selected period applies to tenant growth; it does not change the current subscription snapshot or all-time invoice aggregates.

## Exports

CSV exports use the same database records as the associated reports. Tax headings describe recorded tax amounts without assuming a fixed rate.
