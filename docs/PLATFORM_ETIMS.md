# KRA eTIMS status and certification boundary

## Current status

The platform eTIMS checklist is an internal readiness tracker. It is not a KRA-issued certification or approval. The dashboard must report `BLOCKED-ON-CERTIFICATION` until each internal readiness check is evidenced and an official KRA approval/certificate for the SangoPOS product/version is recorded.

SangoPOS submits tenant sales through the DigiTax SDK using each tenant's DigiTax business credentials. The platform can also store and verify its own DigiTax account for platform billing. DigiTax API endpoints are selected by backend configuration; platform admins enter the KRA PIN, business ID, branch ID, environment, and API key. Platform API keys are encrypted at rest. Platform invoice transmission remains blocked until the SangoPOS certification checklist records the required KRA approval evidence. The app does not implement a direct KRA VSCU/OSCU client. A successful DigiTax API-key verification confirms the configured DigiTax account; it does not establish KRA approval for SangoPOS.

KRA's system-to-system guidance describes VSCU and OSCU integrations and requires development, testing, vetting, and certification. The KRA approved-integrator list dated 26 January 2026 includes Namiri Technology Limited's Digitax Trader Invoicing System (TIS) version 1.4.3 as OSCU. That provider/product listing does not by itself establish approval for the SangoPOS integration, its version, or its use of the provider API. Confirm the exact approved product, version, deployment arrangement, and any required approval with DigiTax/Namiri and KRA before describing SangoPOS as certified or enabling production fiscalization.

References:

- [KRA system-to-system integration and certification guidance](https://www.kra.go.ke/business/etims-electronic-tax-invoice-management-system/learn-about-etims/etims-system-to-system-integration)
- [KRA approved eTIMS integrator list, 26 January 2026](https://www.kra.go.ke/images/publications/List-of-Approved-eTIMS-3rd-party-integrators-as-at-26th-January-2026.pdf)

## What the application implements

- Tenant-specific DigiTax API key, business ID, branch ID, KRA PIN, and sandbox/production setting.
- Platform-specific DigiTax API key, business ID, branch ID, KRA PIN, and sandbox/production setting, verified through DigiTax and resolved separately from tenant credentials.
- API-key/business verification through DigiTax.
- Queue-based sale submission, tax/item mapping, callback handling, retries, duplicate lookup, and receipt fields.
- Internal checklist status and evidence references in the platform compliance console.

These implementation items are not proof of KRA sandbox acceptance, product certification, a KRA-issued approval certificate, or authorization to transmit production invoices. Internal automated tests also do not count as KRA evidence.

## Current blockers

1. Attach KRA sandbox test and technical-vetting evidence for the exact deployed integration.
2. Confirm with the provider and KRA whether the SangoPOS product/version is covered by the Digitax TIS approval or needs its own certification/approval.
3. Record the official approval/certificate reference and evidence before changing the KRA sign-off checklist item to passed.

The platform only reports `CERTIFIED` after all checklist entries are passed and the KRA sign-off entry has a reference, supporting details, verifier, and verification timestamp. Do not enter placeholder or invented KRA references.

## Code references

- Checklist and status calculation: `app/Services/ComplianceService.php`
- Platform checklist UI: `resources/views/platform/compliance/index.blade.php`
- Tenant provider settings: `app/Http/Controllers/Tenant/EtimsSettingsController.php`
- Submission adapter: `app/Services/Etims/EtimsService.php`
- Queued submission: `app/Jobs/SubmitEtimsInvoiceJob.php`
