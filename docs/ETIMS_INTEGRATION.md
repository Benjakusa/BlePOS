# DigiTax eTIMS integration

## Initial gap report

- Tenant records already had a KRA PIN and tenant settings JSON, but no dedicated eTIMS credential, activation, callback, or per-sale receipt fields.
- POS sales are finalized by `SaleService` in a database transaction. Sale and payment amounts are stored as decimal KES values.
- The receipt is an HTML thermal receipt and had no eTIMS receipt number or QR block.
- The project did not have the DigiTax SDK or a RabbitMQ/event-bus configuration. The integration therefore uses the SDK with a database queue and resolves credentials directly from each tenant.
- Catalog records did not include the tax type and item classification needed to reliably submit all products, especially 0% products.

## Setup

Install dependencies and run the database migrations. The Laravel queue worker must be running for fiscalization jobs:

```sh
php artisan migrate
php artisan queue:work
```

Set `APP_URL` to the public HTTPS address of the application in production so DigiTax can reach the tenant callback URL. Optional `DIGITAX_*` variables control SDK endpoints, timeouts, replay caps, and request pacing; the default endpoints target DigiTax Kenya. `DIGITAX_MAX_PER_MIN=60` is a starting limit only. Confirm the actual quota on the DigiTax account before launch. The application database encryption key protects tenant API keys and callback secrets.

## KRA certification boundary

This code uses DigiTax's API and does not contain a direct KRA VSCU/OSCU client. KRA's published system-to-system process includes development, testing, vetting, and certification. The KRA list dated 26 January 2026 includes Digitax TIS version 1.4.3 under Namiri Technology Limited; that listing alone does not confirm that the SangoPOS wrapper, deployed version, or tenant arrangement is covered. Confirm coverage and any required approval with DigiTax/Namiri and KRA. Do not treat API-key verification, local tests, or the provider's listing as KRA certification for SangoPOS.

The platform compliance console remains blocked until KRA sandbox/vetting evidence and official approval evidence for the deployed product/version are recorded. References: [KRA system-to-system integration guidance](https://www.kra.go.ke/business/etims-electronic-tax-invoice-management-system/learn-about-etims/etims-system-to-system-integration) and [KRA approved integrator list dated 26 January 2026](https://www.kra.go.ke/images/publications/List-of-Approved-eTIMS-3rd-party-integrators-as-at-26th-January-2026.pdf).

## Tenant onboarding

An authorized tenant administrator opens **Administration → eTIMS Settings** and:

1. Completes KRA and DigiTax onboarding, then enters the KRA PIN, DigiTax business ID, branch ID, environment, and API key.
2. Verifies the API key. The application checks DigiTax's business information and compares its KRA PIN/business ID when supplied.
3. Saves the verified settings. Credentials are encrypted at rest; the API key is not displayed again. Rotating a key requires entering and verifying the replacement.
4. Configures each product's eTIMS tax type, item class code, and item type in the product form.

The `etims_enabled` switch is tenant-specific. Disabling it retains the encrypted credentials and stops submitting new sales. Existing sales and their responses remain in history.

## POS submission and callbacks

After the POS sale transaction commits, a unique queue job submits the completed sale using DigiTax `sales-with-items`. Checkout does not wait for the remote service. The job uses the sale number as the trader invoice number and sends sale items, discounts, tax, and payment type. A queue retry first looks up that invoice number at DigiTax before creating it, reducing duplicate submissions after network timeouts.

DigiTax callback URLs contain a random tenant-specific token. Only a hash of that token is indexed for lookup; the token itself is encrypted. The public callback is rate limited and scopes every sale lookup to the resolved tenant. Sale status, receipt number, and receipt URLs are persisted when DigiTax responds. Receipts show the fiscalization state while a response is pending and show the receipt number and QR code when available.

The integration uses the Laravel database queue; no RabbitMQ service or `ETIMS_CONFIG_KEY` mirror is required. Queue exhaustion or a non-retryable response is recorded on the sale for follow-up. A completed POS sale remains completed even if DigiTax is unavailable.

## Tax and money mapping

POS uses decimal KES amounts, so those exact decimal amounts are sent to the SDK. The SDK normalizes amounts for its JSON API; the integration does not convert KES to minor-unit integers.

Product tax rates of 16% and 8% map to DigiTax's standard and reduced codes. A 0% rate is ambiguous between exempt, zero-rated, and non-VAT treatment, so the product's tax type must be selected explicitly. Product classification defaults to DigiTax's general goods class; businesses should select the class and item type appropriate to their products. A tax code that conflicts with the configured rate is rejected and recorded rather than silently changing tax treatment.

## Verification

The integration feature tests cover tenant isolation, API-key verification, queued sale submission, callback handling, and receipt rendering. Run them with:

```sh
php artisan test --filter=Etims
```
