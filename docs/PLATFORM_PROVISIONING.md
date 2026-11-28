# BlePOS Platform Provisioning

## What the provisioning history means

The Platform Console creates a provisioning run automatically when a platform admin registers a tenant. Each run has 30 persisted checkpoints. It is application-generated activity history, not a report that an admin must enter manually.

## What a run does

The checkpoints validate tenant, plan, industry template, and module data; create the subscription, domain, roles, owner, shop, register, and warehouse; record the configured database connection; verify required schema and tenant scoping; apply industry modules; record payment and eTIMS setup as not configured until tenant credentials are supplied; verify the created workspace; send the owner a time-limited password setup link; and activate the tenant as trial or active according to its subscription.

The database checkpoints verify the configured application database. They do not allocate a separate database per tenant; this installation stores tenants in a shared database with tenant-scoped records.

Payment gateway and eTIMS credentials are tenant-specific prerequisites. Provisioning records those integrations as not configured; it does not invent credentials or claim that those integrations are ready.

## Failure recovery

Each run and each step is stored in the provisioning history. A failed step records its error, duration, and attempt count. Retry starts at the failed checkpoint, leaving completed checkpoints intact. Provisioning operations use idempotent writes where possible so a retry can recover after a partial write.

Viewing runs requires the platform provisioning view permission. Retrying requires the retry permission and step-up authentication. The detail page shows checkpoint progress, attempts, timestamps, durations, and error details.

## Code references

- Engine: App\Services\ProvisioningEngine
- History models: App\Models\ProvisioningRun and App\Models\ProvisioningStep
- Registration controller: App\Http\Controllers\Platform\PlatformTenantController
- Owner setup: App\Http\Controllers\Tenant\TenantInvitationController
- Platform monitor: resources/views/platform/provisioning
