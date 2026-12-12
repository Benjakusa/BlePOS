# Performance optimization notes

## Architecture reviewed

The application uses Laravel 13 with PHP 8.3, Blade-rendered tenant and platform pages, a shared browser JavaScript bundle, and SQL-backed services. The POS catalog uses a JSON product lookup endpoint; checkout totals and cart interactions are handled locally in the browser, while payment and stock authorization remain server-side.

## Changes

- Shared form search events now emit after 100 ms instead of 300 ms.
- The shared UI initializer now scans only newly inserted DOM subtrees. Global dropdown listeners bind once, instead of rebinding after each dynamic DOM update.
- POS catalog searches abort the previous request and ignore out-of-order responses. This avoids wasted response rendering and prevents old results replacing newer search results.
- Recipe availability calculation skips unit-cost work and eagerly reuses active recipe data in POS lookup and inventory views. Stock availability remains calculated from unreserved component stock.
- Platform revenue metrics now use three SQL aggregate queries for subscriptions, invoices, and completed payments instead of loading all matching models into PHP.
- Platform dashboard and infrastructure pages read the latest scheduled health results. Opening these pages no longer runs database, cache, filesystem, queue, and recovery probes synchronously. The infrastructure refresh action and scheduled health command still run probes and persist their results.

## Measurements

- Shared search-event delay: 300 ms before, 100 ms after (200 ms / 66.7% lower debounce delay).
- Six-component recipe: the previous costed requirements path reads `inventory_stocks` six times, then availability reads it once more. Availability now reads component stock once (7 reads to 1, 85.7% fewer stock-table reads). The feature test asserts both counts and checks the availability result.
- Revenue aggregates: the previous implementation hydrated all active subscriptions, invoices, and completed payments. The new implementation uses three aggregate queries independent of row count. A feature test asserts those three queries and the exact totals.
- Frontend production bundle built successfully. No browser profiler or production-sized dataset was available, so end-to-end latency and memory deltas are not claimed.

## Verification and limitations

The targeted recipe, barcode lookup, platform analytics, platform dashboard, and infrastructure suites pass. The full-suite result is recorded after the final verification run. Large-dataset, concurrent-user, slow-network, and low-powered-device tests require a representative deployment or benchmark dataset and are not simulated by this local checkout.

The dashboard health display uses the latest scheduled result (the health command runs every minute); results older than two minutes are marked degraded. Platform operators can request an immediate refresh from the infrastructure page. Payment idempotency, server-side stock validation, and transaction boundaries were not weakened.

The final full PHPUnit run completed in 79.4 seconds: 520 passed, 5 failed, 5 errored, and 2 were skipped. The failing cases are in platform transport enforcement and print work-order behavior; errors are in print work-order and tenant analytics behavior. The focused tests for the modified recipe, POS lookup, platform analytics, dashboard, and infrastructure paths passed (26 tests, 172 assertions). The Playwright browser suite passed all 12 tests in 2.7 minutes using the isolated acceptance-seeded SQLite database. Pint, JavaScript syntax validation, and the Vite production build also passed.
