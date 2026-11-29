<div align="center">

# BlePOS

**Multi-Tenant Point-of-Sale and Business Management Platform**

Built for Kenya and East Africa. Engineered for enterprise scale.

[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3+-777BB4?style=flat-square&logo=php&logoColor=white)](https://php.net)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![Tailwind CSS 4](https://img.shields.io/badge/Tailwind_CSS-4.0-06B6D4?style=flat-square&logo=tailwindcss&logoColor=white)](https://tailwindcss.com)
[![PHPUnit 12](https://img.shields.io/badge/PHPUnit-12-3E9C35?style=flat-square&logo=php&logoColor=white)](https://phpunit.de)
[![License MIT](https://img.shields.io/badge/License-MIT-F59E0B?style=flat-square)](LICENSE)

</div>

---

## Overview

BlePOS is a production-grade, multi-tenant SaaS platform that combines a full point-of-sale engine with industry-specific business management workflows. A central **Platform Control Plane** provisions and governs isolated tenant environments — each with its own users, data, subscription plan, and activated modules — while tenants operate entirely within their own boundaries with zero cross-tenant data exposure.

The platform integrates natively with **Safaricom M-Pesa (Daraja)** for mobile payments and implements a **KRA eTIMS** fiscal compliance layer, making it the definitive business operating system for Kenyan and East African enterprises.

---

## Platform Architecture

BlePOS is structured across two distinct layers:

**Platform Control Plane** (`/platform-console`)
Operated by the platform super-administrator. Manages tenant provisioning, subscription billing, module entitlements, compliance, security, and infrastructure monitoring. Fully isolated from tenant operations with a dedicated authentication guard, session cookie, mandatory TOTP MFA, step-up authentication, and two-person approval workflows.

**Tenant Layer** (`/tenant`)
Each tenant is a fully isolated business environment. Tenants interact only with their own data, users, and activated industry modules. Role-based dashboards surface the right information to the right person — cashier, shop manager, or executive owner.

---

## Key Features

### Multi-Tenancy and Isolation

- Database-level tenant isolation enforced via server-side session resolution and Eloquent global scopes
- Automated provisioning engine with step-by-step status tracking per tenant
- Per-tenant custom domains, branding, module entitlements, and subscription plans
- Full tenant lifecycle management: active, suspended, grace period, and churned states
- Dynamic shop scoping with `EnforceShopIsolation` middleware for multi-branch businesses

### Role-Based Operational Dashboards

| Role | Dashboard Perspective |
|---|---|
| Cashier Terminal | Active shift float, cash and M-Pesa sales, open-shift workflow |
| Shop Manager | Branch sales, cashier shifts, register cash variance, low-stock alerts |
| Executive Owner | Multi-branch comparison matrix, gross/net sales, VAT breakdown, void alerts |

### Industry Modules

BlePOS ships nine production-ready industry verticals. Tenants activate only what their business requires:

| Industry | Core Capabilities |
|---|---|
| Retail / General POS | Cashier shifts, barcode scanning, stock reservations, thermal receipts |
| Restaurant | Dining tables, kitchen workflow, table-side billing, covers management |
| Pharmacy | Prescription management, batch tracking, dispensing logs |
| Gym | Members, plans, subscriptions, class bookings, trainer management, check-ins |
| Garage / Auto | Job cards, estimates, parts inventory, mechanic assignments, vehicle history |
| Fleet Management | Vehicle tracking, driver management, bookings, inspections, maintenance logs |
| Agro-Vet | Credit ledger, livestock supplies, agro-vet sales and purchase management |
| Printing and Design | Quote-to-job workflow, materials, revisions, pricing rules, design rates |
| Courier / Parcel | Parcel tracking events, delivery status lifecycle, client notifications |

### Payments and Fiscal Compliance

- **Safaricom M-Pesa Daraja** STK Push integration with verified callback settlement
- **KRA eTIMS** fiscal compliance with QR code receipt signing
- Encrypted M-Pesa credential storage with per-credential audit trail

### Enterprise Finance

- Integrated double-entry accounting with a full general ledger and journal entries
- Automated ledger entries generated from POS sales, inventory receipts, and expenses
- Formula-safe CSV reporting engine for revenue, tenant directories, and module adoption

### Security and Compliance

- Append-only cryptographic audit log with SHA-256 hash chaining and SQLite trigger locks
- Platform-level MFA, IP allow-listing, security event logging, and incident response lifecycle
- Kenya Data Protection Act 2019 / GDPR DSAR workflow with versioned legal documents
- Role-based access control at both the platform and tenant layers
- Encrypted central database snapshots with byte checksums and sandbox restore verification
- Cryptographic envelope key governance from the Security Centre

### Platform Administration

- Real-time command center dashboard: MRR, ARR, collection efficiency, tenant retention
- Subsystem reliability probes for Database, Cache, Object Storage, and Queues
- Subscription, billing, and dunning automation
- Support case management with case notes and SLA tracking
- Platform-wide announcements with per-user read receipts
- Tenant approval workflows for sensitive operations

---

## Technology Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.3, Laravel 13 |
| Frontend | Blade, Tailwind CSS 4, Bootstrap Icons |
| Build | Vite 8, Laravel Vite Plugin |
| Database | SQLite (dev/test), MySQL 8.0+, MariaDB 10.11+, PostgreSQL 15+ |
| Testing | PHPUnit 12, Playwright (E2E) |
| Static Analysis | PHPStan / Larastan |
| Code Style | Laravel Pint |

---

## System Requirements

| Requirement | Specification |
|---|---|
| PHP | 8.3 or higher |
| Composer | 2.x |
| Node.js | 20+ with NPM |
| Database | SQLite (local), MySQL 8.0+, MariaDB 10.11+, or PostgreSQL 15+ |
| PHP Extensions | `bcmath` `curl` `mbstring` `openssl` `pdo` `xml` `zip` |

---

## Quick Start

```bash
# 1. Clone the repository and install PHP dependencies
git clone https://github.com/Benjakusa/BlePOS.git
cd BlePOS
composer install

# 2. Configure the environment
cp .env.example .env
php artisan key:generate

# 3. Run database migrations and seeders
php artisan migrate --seed

# 4. Create the Platform Super Administrator
php artisan platform:create-superadmin \
  --name="Admin User" \
  --email="admin@blepos.co.ke"

# 5. Build frontend assets
npm install
npm run build

# 6. Start the development server
php artisan serve
```

Visit `http://localhost:8000` to access the platform.

---

## Development Commands

```bash
# Hot-reload development server
npm run dev

# Run the full test suite
php artisan test --compact

# Run end-to-end browser tests
npx playwright test

# Static analysis
vendor/bin/phpstan analyse

# Code style formatting
vendor/bin/pint

# Verify cryptographic audit chain integrity
php artisan platform:audit-verify

# Validate the progress ledger
./scripts/progress-check
```

---

## Project Structure

```
BlePOS/
├── app/
│   ├── Http/Controllers/
│   │   ├── Platform/        Platform control-plane controllers
│   │   └── Tenant/          Tenant POS and industry controllers
│   ├── Models/              Eloquent models for platform and all industry verticals
│   ├── Services/            Business logic, payment, and compliance services
│   └── Support/             Shared utilities and helpers
├── database/
│   ├── migrations/          Full schema version history
│   └── seeders/             Demo data seeders
├── resources/views/         Blade templates
├── routes/                  Web and API route definitions
├── tests/                   PHPUnit feature and unit tests
└── docs/                    Full architectural and operational documentation
```

---

## Documentation

Comprehensive specifications are available in the [`docs/`](docs/) directory.

### Core Architecture

- [Architecture Specification](docs/ARCHITECTURE.md)
- [Multi-Tenancy and Isolation](docs/MULTITENANCY.md)
- [Security Architecture](docs/SECURITY.md)
- [Module Catalogue](docs/MODULES.md)
- [Platform Administration](docs/PLATFORM_ADMIN.md)
- [Dashboards and KPIs](docs/DASHBOARDS.md)
- [Industry Modules](docs/INDUSTRIES.md)
- [Integrations — M-Pesa and eTIMS](docs/INTEGRATIONS.md)
- [Backups and Disaster Recovery](docs/BACKUPS_AND_RECOVERY.md)
- [Testing and Quality Assurance](docs/TESTING.md)
- [Production Deployment](docs/DEPLOYMENT.md)

### Platform Control Plane

- [Platform Architecture](docs/PLATFORM_ARCHITECTURE.md)
- [Platform Authentication and MFA](docs/PLATFORM_AUTHENTICATION.md)
- [Platform Security and Hardening](docs/PLATFORM_SECURITY.md)
- [Platform Roles and Permissions](docs/PLATFORM_ROLES_PERMISSIONS.md)
- [Platform Tenant Lifecycle](docs/PLATFORM_TENANT_LIFECYCLE.md)
- [Platform Provisioning Engine](docs/PLATFORM_PROVISIONING.md)
- [Platform Billing and Subscriptions](docs/PLATFORM_BILLING.md)
- [Platform Modules and Entitlements](docs/PLATFORM_MODULES_ENTITLEMENTS.md)
- [Platform Industry Templates](docs/PLATFORM_INDUSTRY_TEMPLATES.md)
- [Platform Dashboards](docs/PLATFORM_DASHBOARDS.md)
- [Platform Infrastructure Monitoring](docs/PLATFORM_MONITORING.md)
- [Platform Compliance and DPA](docs/PLATFORM_COMPLIANCE.md)
- [Platform eTIMS Fiscalization](docs/PLATFORM_ETIMS.md)
- [Platform M-Pesa Integration](docs/PLATFORM_MPESA.md)
- [Platform Support Centre](docs/PLATFORM_SUPPORT.md)
- [Platform Audit Trail and Integrity](docs/PLATFORM_AUDIT.md)
- [Platform Backups and Recovery](docs/PLATFORM_BACKUPS_RECOVERY.md)
- [Platform Data Protection — Kenya DPA](docs/PLATFORM_DATA_PROTECTION.md)
- [Platform REST API](docs/PLATFORM_API.md)
- [Platform Testing Standards](docs/PLATFORM_TESTING.md)
- [Platform Production Deployment](docs/PLATFORM_DEPLOYMENT.md)
- [Platform Incident Response](docs/PLATFORM_INCIDENT_RESPONSE.md)
- [Platform Milestone Registry](docs/PLATFORM_PROGRESS.md)

---

## License

This project is licensed under the **MIT License**. See [LICENSE](LICENSE) for details.

---

<div align="center">
Built with Laravel &mdash; for East Africa
</div>
