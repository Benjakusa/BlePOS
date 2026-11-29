<div align="center">

<img src="https://capsule-render.vercel.app/api?type=waving&color=0:1a1a2e,50:16213e,100:0f3460&height=200&section=header&text=BlePOS&fontSize=80&fontColor=e94560&animation=fadeIn&fontAlignY=38&desc=Multi-Tenant%20Point-of-Sale%20%26%20Business%20Platform&descAlignY=60&descColor=a8b2d8" />

<br/>

[![PHP](https://img.shields.io/badge/PHP-8.3+-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-4.0-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)](https://tailwindcss.com)
[![Vite](https://img.shields.io/badge/Vite-8.0-646CFF?style=for-the-badge&logo=vite&logoColor=white)](https://vitejs.dev)
[![PHPUnit](https://img.shields.io/badge/PHPUnit-12-3E9C35?style=for-the-badge&logo=php&logoColor=white)](https://phpunit.de)
[![License](https://img.shields.io/badge/License-MIT-F7CA18?style=for-the-badge)](LICENSE)

<br/>

> **Enterprise-grade SaaS POS built for East Africa.**
> One platform. Infinite industries. Total control.

<br/>

[🚀 Quick Start](#-quick-start) · [✨ Features](#-features) · [🏗️ Architecture](#️-architecture) · [📦 Modules](#-industry-modules) · [📚 Docs](#-documentation)

</div>

---

<br/>

## 🌍 What is BlePOS?

**BlePOS** is a production-grade, **multi-tenant SaaS** point-of-sale and business management platform engineered for East Africa's commercial landscape. It delivers a centralised **Platform Control Plane** that provisions fully isolated tenant environments — each with its own users, data, subscriptions, and industry-specific workflows — all governed through a single operator dashboard.

Native integrations with **Safaricom M-Pesa (Daraja)** and **KRA eTIMS** fiscal compliance make BlePOS the definitive business operating system for Kenyan enterprises and beyond.

<br/>

---

## ✨ Features

<br/>

<table>
<tr>
<td width="50%">

### 🏢 Multi-Tenancy & Isolation
- Complete **database-level isolation** per tenant
- Automated **provisioning engine** with step-by-step status tracking
- Per-tenant **custom domains**, branding & entitlements
- Full **tenant lifecycle** — active, suspended, grace & churned states

</td>
<td width="50%">

### 🔐 Security & Compliance
- **SHA-256 hash-chained** append-only cryptographic audit log
- Platform-level **MFA**, IP allow-listing & security event logging
- **Kenya DPA 2019 / GDPR** DSAR workflow & versioned legal documents
- **Role-based access control** at both platform and tenant layers

</td>
</tr>
<tr>
<td width="50%">

### 💳 Payments & Fiscal Compliance
- **M-Pesa Daraja STK Push** — mobile-first checkout experience
- Verified **M-Pesa callbacks** that settle platform invoices instantly
- **KRA eTIMS** fiscal compliance layer with QR code receipt signing
- Encrypted credential storage with per-credential audit trail

</td>
<td width="50%">

### 📊 Enterprise Finance
- Integrated **double-entry accounting** with general ledger & journal entries
- **Automated ledger entries** from POS sales, inventory & expenses
- Formula-safe **CSV reporting** for revenue, tenant directories & adoption
- Full **accounts receivable / payable** tracking

</td>
</tr>
<tr>
<td width="50%">

### 🛠️ Platform Control Plane
- Super-admin dashboard with **real-time infrastructure health probes**
- **Subscription, billing & dunning** automation
- Support case management with case notes & SLA tracking
- Platform-wide **announcements** with per-user read receipts

</td>
<td width="50%">

### 📦 Modular by Design
- Activate only the **modules your business needs**
- Industry-specific templates provisioned at tenant creation
- Module entitlements managed centrally from the **Platform dashboard**
- Zero cross-tenant data bleed — ever

</td>
</tr>
</table>

<br/>

---

## 📦 Industry Modules

BlePOS ships **nine production-ready industry verticals** out of the box:

<br/>

| &nbsp; | Module | Capabilities |
|:---:|:---|:---|
| 🛒 | **Retail / General POS** | Cashier shifts, barcode scanning, stock reservations, thermal receipts |
| 🍽️ | **Restaurant** | Dining tables, kitchen workflow, table-side billing, covers management |
| 💊 | **Pharmacy** | Prescription management, batch tracking, dispensing logs, safety baseline |
| 💪 | **Gym** | Members, plans, subscriptions, class bookings, trainer management, check-ins |
| 🔧 | **Garage / Auto** | Job cards, estimates, parts inventory, mechanic assignments, vehicle history |
| 🚛 | **Fleet Management** | Vehicle tracking, driver management, bookings, inspections, maintenance logs |
| 🌾 | **Agro-Vet** | Credit ledger, livestock supplies, agro-vet sales and purchase management |
| 🖨️ | **Printing & Design** | Quote-to-job workflow, materials, revisions, pricing rules, design rates |
| 📦 | **Courier / Parcel** | Parcel tracking events, delivery status lifecycle, client notifications |

<br/>

---

## 🏗️ Architecture

<br/>

```
┌─────────────────────────────────────────────────────────────┐
│                   PLATFORM CONTROL PLANE                    │
│   Super Admin · Billing · Provisioning · Compliance · Audit │
└──────────────────────┬──────────────────────────────────────┘
                       │  Provisions & governs
          ┌────────────┼────────────┐
          ▼            ▼            ▼
    ┌──────────┐ ┌──────────┐ ┌──────────┐
    │ Tenant A │ │ Tenant B │ │ Tenant C │  ... N tenants
    │ Retail   │ │ Pharmacy │ │   Gym    │
    │ Database │ │ Database │ │ Database │
    └──────────┘ └──────────┘ └──────────┘
          │
          ├── POS Engine
          ├── Inventory
          ├── Accounting Ledger
          ├── M-Pesa / eTIMS
          └── Industry Modules
```

<br/>

---

## 🛠️ Technology Stack

<br/>

<div align="center">

| Layer | Technology |
|:---:|:---|
| ![PHP](https://img.shields.io/badge/-PHP%208.3-777BB4?style=flat-square&logo=php&logoColor=white) | Core runtime — strict types, modern PHP features |
| ![Laravel](https://img.shields.io/badge/-Laravel%2013-FF2D20?style=flat-square&logo=laravel&logoColor=white) | Full-stack framework — routing, ORM, queues, events |
| ![TailwindCSS](https://img.shields.io/badge/-Tailwind%20CSS%204-06B6D4?style=flat-square&logo=tailwindcss&logoColor=white) | Utility-first styling engine |
| ![Vite](https://img.shields.io/badge/-Vite%208-646CFF?style=flat-square&logo=vite&logoColor=white) | Lightning-fast frontend build tooling |
| ![SQLite](https://img.shields.io/badge/-SQLite%20%2F%20MySQL%20%2F%20PostgreSQL-003B57?style=flat-square&logo=sqlite&logoColor=white) | Multi-driver database support |
| ![PHPUnit](https://img.shields.io/badge/-PHPUnit%2012-3E9C35?style=flat-square&logo=php&logoColor=white) | Feature & unit test suite |
| ![Playwright](https://img.shields.io/badge/-Playwright-2EAD33?style=flat-square&logo=playwright&logoColor=white) | End-to-end browser testing |
| ![PHPStan](https://img.shields.io/badge/-PHPStan%20%2F%20Larastan-8B5CF6?style=flat-square&logo=php&logoColor=white) | Level 8 static analysis |

</div>

<br/>

---

## ⚙️ System Requirements

<br/>

| Requirement | Version |
|:---|:---|
| 🐘 PHP | `8.3` or higher |
| 📦 Composer | `2.x` |
| 🟢 Node.js | `20+` with NPM |
| 🗄️ Database | SQLite (dev), MySQL `8.0+`, MariaDB `10.11+`, or PostgreSQL `15+` |
| 🔧 PHP Extensions | `bcmath` `curl` `mbstring` `openssl` `pdo` `xml` `zip` |

<br/>

---

## 🚀 Quick Start

<br/>

```bash
# ── 1. Clone & install dependencies ──────────────────────────────
git clone https://github.com/Benjakusa/BlePOS.git
cd BlePOS
composer install

# ── 2. Configure environment ──────────────────────────────────────
cp .env.example .env
php artisan key:generate

# ── 3. Migrate database & seed ───────────────────────────────────
php artisan migrate --seed

# ── 4. Create Platform Super Administrator ────────────────────────
php artisan platform:create-superadmin \
  --name="Admin User" \
  --email="admin@blepos.co.ke"

# ── 5. Build frontend assets ──────────────────────────────────────
npm install && npm run build

# ── 6. Launch development server ─────────────────────────────────
php artisan serve
```

> 🌐 Visit **http://localhost:8000** to access the platform.

<br/>

---

## 🧪 Development Commands

<br/>

```bash
# Hot-reload development server
npm run dev

# Full test suite
php artisan test --compact

# End-to-end browser tests
npx playwright test

# Static analysis
vendor/bin/phpstan analyse

# Code formatting
vendor/bin/pint

# Verify cryptographic audit chain
php artisan platform:audit-verify

# Validate progress ledger
./scripts/progress-check
```

<br/>

---

## 📁 Project Structure

<br/>

```
BlePOS/
├── 📂 app/
│   ├── 📂 Http/Controllers/
│   │   ├── 📂 Platform/          # Control-plane controllers
│   │   └── 📂 Tenant/            # Tenant POS & industry controllers
│   ├── 📂 Models/                # Eloquent models (platform + all industries)
│   ├── 📂 Services/              # Business logic & integrations
│   └── 📂 Support/               # Shared utilities & helpers
├── 📂 database/
│   ├── 📂 migrations/            # Schema version history
│   └── 📂 seeders/               # Demo data seeders
├── 📂 resources/views/           # Blade templates
├── 📂 routes/                    # Web & API route definitions
├── 📂 tests/                     # PHPUnit feature & unit tests
└── 📂 docs/                      # Full architectural documentation
```

<br/>

---

## 📚 Documentation

<br/>

<details>
<summary><strong>🏗️ Core Architecture</strong></summary>

<br/>

- 📄 [Architecture Specification](docs/ARCHITECTURE.md)
- 📄 [Multi-Tenancy & Isolation](docs/MULTITENANCY.md)
- 📄 [Security Architecture](docs/SECURITY.md)
- 📄 [Module Catalogue](docs/MODULES.md)
- 📄 [Industry Modules](docs/INDUSTRIES.md)
- 📄 [Dashboards & KPIs](docs/DASHBOARDS.md)

</details>

<details>
<summary><strong>🏢 Platform Administration</strong></summary>

<br/>

- 📄 [Platform Architecture](docs/PLATFORM_ARCHITECTURE.md)
- 📄 [Platform Authentication & MFA](docs/PLATFORM_AUTHENTICATION.md)
- 📄 [Platform Security & Hardening](docs/PLATFORM_SECURITY.md)
- 📄 [Platform Roles & Permissions](docs/PLATFORM_ROLES_PERMISSIONS.md)
- 📄 [Platform Tenant Lifecycle](docs/PLATFORM_TENANT_LIFECYCLE.md)
- 📄 [Platform Provisioning Engine](docs/PLATFORM_PROVISIONING.md)
- 📄 [Platform Billing & Subscriptions](docs/PLATFORM_BILLING.md)
- 📄 [Platform Modules & Entitlements](docs/PLATFORM_MODULES_ENTITLEMENTS.md)
- 📄 [Platform Support Centre](docs/PLATFORM_SUPPORT.md)
- 📄 [Platform Incident Response](docs/PLATFORM_INCIDENT_RESPONSE.md)
- 📄 [Platform Dashboards](docs/PLATFORM_DASHBOARDS.md)
- 📄 [Platform Monitoring](docs/PLATFORM_MONITORING.md)

</details>

<details>
<summary><strong>💳 Integrations & Compliance</strong></summary>

<br/>

- 📄 [M-Pesa & eTIMS Integrations](docs/INTEGRATIONS.md)
- 📄 [KRA eTIMS Fiscalization](docs/PLATFORM_ETIMS.md)
- 📄 [M-Pesa Integration Detail](docs/PLATFORM_MPESA.md)
- 📄 [Platform Compliance & DPA](docs/PLATFORM_COMPLIANCE.md)
- 📄 [Data Protection (Kenya DPA 2019)](docs/PLATFORM_DATA_PROTECTION.md)
- 📄 [Platform Audit Trail & Integrity](docs/PLATFORM_AUDIT.md)

</details>

<details>
<summary><strong>⚙️ Operations & Deployment</strong></summary>

<br/>

- 📄 [Production Deployment](docs/DEPLOYMENT.md)
- 📄 [Platform Deployment Guide](docs/PLATFORM_DEPLOYMENT.md)
- 📄 [Backups & Disaster Recovery](docs/BACKUPS_AND_RECOVERY.md)
- 📄 [Platform Backups & Recovery](docs/PLATFORM_BACKUPS_RECOVERY.md)
- 📄 [Testing & QA Standards](docs/TESTING.md)
- 📄 [Platform Testing Standards](docs/PLATFORM_TESTING.md)
- 📄 [Platform REST API](docs/PLATFORM_API.md)

</details>

<br/>

---

## 🤝 Contributing

Contributions, issues, and feature requests are welcome!

1. Fork the repository
2. Create your feature branch: `git checkout -b feature/amazing-feature`
3. Commit your changes: `git commit -m 'feat: add amazing feature'`
4. Push to the branch: `git push origin feature/amazing-feature`
5. Open a Pull Request

<br/>

---

## 📜 License

This project is licensed under the **MIT License** — see the [LICENSE](LICENSE) file for details.

<br/>

---

<div align="center">

<img src="https://capsule-render.vercel.app/api?type=waving&color=0:1a1a2e,50:16213e,100:0f3460&height=100&section=footer" />

**Built with ❤️ for East Africa · Powered by [Laravel](https://laravel.com)**

⭐ Star this repo if BlePOS helps your business!

</div>
