<div align="center">

# BlePOS

**Multi-Tenant Point-of-Sale & Business Management Platform**

*Built for East Africa. Engineered for scale.*

[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)](https://laravel.com)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind-4.0-06B6D4?logo=tailwindcss&logoColor=white)](https://tailwindcss.com)
[![License](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)

</div>

---

## Overview

**BlePOS** is a production-grade, multi-tenant SaaS point-of-sale and business management platform purpose-built for the East African market. It provides a centralised **Platform Control Plane** that provisions isolated tenant environments, each with its own users, data, subscriptions, and industry-specific workflows — all governed by a single operator dashboard.

The platform integrates natively with **Safaricom M-Pesa (Daraja)** for mobile payments and implements a **KRA eTIMS** fiscal compliance layer, while maintaining an enterprise-grade cryptographic audit trail and double-entry accounting ledger.

---

## Key Capabilities

### 🏢 Multi-Tenancy & Isolation
- Complete database-level tenant isolation — no row-level leakage between accounts
- Automated tenant provisioning engine with step-by-step status tracking
- Per-tenant custom domains, branding, module entitlements, and subscription plans
- Tenant lifecycle management: active, suspended, grace period, and churned states

### 🏪 Industry Verticals
BlePOS ships modular industry templates — tenants activate only what they need:

| Module | Capabilities |
|---|---|
| **Retail / General POS** | Cashier shifts, barcode sales, stock reservations, receipts |
| **Restaurant** | Dining tables, kitchen workflow, table-side billing |
| **Pharmacy** | Prescription management, batch tracking, dispensing logs |
| **Gym** | Members, plans, subscriptions, class bookings, trainer management |
| **Garage / Auto** | Job cards, estimates, parts, mechanic assignments, vehicle history |
| **Fleet** | Vehicle tracking, driver management, bookings, inspections, maintenance |
| **Agro-vet** | Credit ledger, livestock supplies, agro-vet sales and purchases |
| **Printing & Design** | Quote-to-job workflow, materials, revisions, pricing rules |
| **Courier / Parcel** | Parcel tracking events, delivery status lifecycle |

### 💳 Payments & Fiscal Compliance
- **M-Pesa Daraja STK Push** — sandbox-tested initiation; verified callbacks settle platform invoice payments immediately
- **KRA eTIMS** — fiscal compliance placeholder surfacing honest `BLOCKED-ON-CERTIFICATION` status pending regulatory clearance
- Encrypted M-Pesa credential storage with per-credential audit trail

### 📊 Enterprise Finance
- Integrated **double-entry accounting** (general ledger, journal entries, accounts)
- Automated ledger entries from POS sales, inventory receipts, and expenses
- Formula-safe CSV reporting engine for revenue, tenant directories, and module adoption

### 🔐 Security & Compliance
- **Append-only cryptographic audit log** — SHA-256 hash-chained, SQLite trigger-locked, with automated chain-verification commands
- Platform-level MFA, IP allow-listing, and security event logging
- Kenya **Data Protection Act 2019 / GDPR** DSAR workflow and versioned legal documents
- Role-based access control at both the platform and tenant layers
- Encrypted central database snapshots with byte checksums and SQLite sandbox restore verification

### 🛠️ Platform Control Plane
- Super-administrator dashboard with real-time infrastructure health probes
- Subscription plan and billing management with dunning automation
- Support case management with case notes
- Platform-wide announcements with per-user read receipts
- Approval workflows for sensitive tenant operations
- Incident response tooling and security event dashboards

---

## Technology Stack

| Layer | Technology |
|---|---|
| **Backend** | PHP 8.3, Laravel 13 |
| **Frontend** | Blade, Tailwind CSS 4, Bootstrap Icons |
| **Build** | Vite 8, Laravel Vite Plugin |
| **Database** | SQLite (dev/test), MySQL 8+, MariaDB 10.11+, PostgreSQL 15+ |
| **Testing** | PHPUnit 12, Laravel Pail, Playwright (E2E) |
| **Static Analysis** | PHPStan / Larastan (Level 8) |
| **Code Style** | Laravel Pint |
| **QR Codes** | bacon/bacon-qr-code (eTIMS receipt signing) |

---

## System Requirements

- **PHP** 8.3 or higher with extensions: `bcmath`, `curl`, `mbstring`, `openssl`, `pdo`, `xml`, `zip`
- **Composer** 2.x
- **Node.js** 20+ and NPM
- **Database**: SQLite (local), MySQL 8.0+, MariaDB 10.11+, or PostgreSQL 15+

---

## Quick Start

```bash
# 1. Clone and install PHP dependencies
git clone https://github.com/Benjakusa/BlePOS.git && cd BlePOS
composer install

# 2. Configure environment
cp .env.example .env
php artisan key:generate

# 3. Run migrations and seed data
php artisan migrate --seed

# 4. Create the Platform Super Administrator
php artisan platform:create-superadmin \
  --name="Admin User" \
  --email="admin@blepos.co.ke"

# 5. Build frontend assets
npm install && npm run build

# 6. Start development server
php artisan serve
```

Visit `http://localhost:8000` to access the platform login.

---

## Development Workflow

```bash
# Start dev server with hot-reload
npm run dev

# Run the full test suite
php artisan test --compact

# Static analysis
vendor/bin/phpstan analyse

# Code formatting
vendor/bin/pint

# Verify cryptographic audit chain integrity
php artisan platform:audit-verify

# Validate progress ledger
./scripts/progress-check
```

---

## Project Structure

```
BlePOS/
├── app/
│   ├── Http/Controllers/
│   │   ├── Platform/        # Platform control-plane controllers
│   │   └── Tenant/          # Tenant-facing controllers (POS, industry modules)
│   ├── Models/              # Eloquent models (tenants, platform, industry entities)
│   ├── Services/            # Business logic services
│   └── Support/             # Shared utilities and helpers
├── database/
│   ├── migrations/          # Schema version history
│   └── seeders/             # Demo data seeders
├── resources/
│   └── views/               # Blade templates
├── routes/                  # Web and API route definitions
├── tests/                   # PHPUnit feature and unit tests
└── docs/                    # Full architectural and operational documentation
```

---

## Documentation

Comprehensive specifications live in the [`docs/`](docs/) directory:

### Core Architecture
- [Architecture Specification](docs/ARCHITECTURE.md)
- [Multi-Tenancy & Isolation](docs/MULTITENANCY.md)
- [Security Architecture](docs/SECURITY.md)
- [Module Catalogue](docs/MODULES.md)
- [Industry Modules](docs/INDUSTRIES.md)

### Platform Administration
- [Platform Architecture](docs/PLATFORM_ARCHITECTURE.md)
- [Platform Authentication & MFA](docs/PLATFORM_AUTHENTICATION.md)
- [Platform Roles & Permissions](docs/PLATFORM_ROLES_PERMISSIONS.md)
- [Platform Tenant Lifecycle](docs/PLATFORM_TENANT_LIFECYCLE.md)
- [Platform Billing & Subscriptions](docs/PLATFORM_BILLING.md)
- [Platform Provisioning Engine](docs/PLATFORM_PROVISIONING.md)
- [Platform Compliance & DPA](docs/PLATFORM_COMPLIANCE.md)
- [Platform Audit Trail & Integrity](docs/PLATFORM_AUDIT.md)
- [Platform Support Centre](docs/PLATFORM_SUPPORT.md)
- [Platform Incident Response](docs/PLATFORM_INCIDENT_RESPONSE.md)

### Integrations & Compliance
- [M-Pesa Integration](docs/INTEGRATIONS.md)
- [KRA eTIMS Fiscalization](docs/PLATFORM_ETIMS.md)
- [Data Protection (Kenya DPA)](docs/PLATFORM_DATA_PROTECTION.md)

### Operations
- [Production Deployment](docs/DEPLOYMENT.md)
- [Backups & Disaster Recovery](docs/BACKUPS_AND_RECOVERY.md)
- [Testing & QA Standards](docs/TESTING.md)
- [Engineering Roadmap](docs/ROADMAP.md)
- [Development Progress Ledger](docs/PROGRESS.md)

---

## Roadmap Highlights

- [ ] Live M-Pesa POS sale settlement and provider reconciliation
- [ ] KRA eTIMS production certification and QR receipt signing
- [ ] Hotel, wholesale, salon, and fuel station industry modules
- [ ] Multi-currency support
- [ ] REST API for third-party integrations
- [ ] Mobile companion app

---

## Contributing

Contributions, issues, and feature requests are welcome. Please open an issue to discuss major changes before submitting a pull request.

---

## License

This project is licensed under the **MIT License**. See [LICENSE](LICENSE) for details.

---

<div align="center">
  <sub>Built with ❤️ for East Africa · Powered by Laravel</sub>
</div>
