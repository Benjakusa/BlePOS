<div align="center">

<img src="https://capsule-render.vercel.app/api?type=waving&color=0:0f172a,100:1e3a5f&height=200&section=header&text=SangoPOS&fontSize=72&fontColor=ffffff&animation=fadeIn&fontAlignY=38&desc=by%20Lakenode%20Technologies%20%7C%20Multi-Tenant%20Point-of-Sale%20%26%20Business%20Platform&descAlignY=60&descColor=94a3b8" />

<br/>

[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3+-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![Tailwind CSS 4](https://img.shields.io/badge/Tailwind_CSS-4.0-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)](https://tailwindcss.com)
[![Vite 8](https://img.shields.io/badge/Vite-8.0-646CFF?style=for-the-badge&logo=vite&logoColor=white)](https://vitejs.dev)
[![PHPUnit 12](https://img.shields.io/badge/PHPUnit-12-3E9C35?style=for-the-badge&logo=php&logoColor=white)](https://phpunit.de)
[![License](https://img.shields.io/badge/License-Proprietary-red?style=for-the-badge&logo=keybase&logoColor=white)](#-license)

<br/>

> **Enterprise-grade, multi-tenant SaaS POS built for Kenya and East Africa.**
> Crafted by **Lakenode Technologies** &mdash; One platform. Nine industries. Total operator control.

</div>

---

## Overview

**SangoPOS** is a production-grade multi-tenant SaaS platform that combines a full point-of-sale engine with industry-specific business management workflows. A central **Platform Control Plane** provisions and governs fully isolated tenant environments — each with its own users, data, subscription plan, and activated modules — while tenants operate with zero cross-tenant data exposure.

The platform integrates natively with **Safaricom M-Pesa (Daraja)** for mobile-first payments and implements a **KRA eTIMS** fiscal compliance layer, making SangoPOS the definitive business operating system for Kenyan and East African enterprises.

---

## Platform Architecture

SangoPOS operates across two distinct, fully isolated layers:

**![Platform](https://img.shields.io/badge/Platform_Control_Plane-/platform--console-0f172a?style=flat-square) &nbsp;** Operated by the platform super-administrator. Governs tenant provisioning, subscription billing, module entitlements, compliance, security hardening, and infrastructure monitoring. Protected by a dedicated authentication guard, separate session cookie, mandatory TOTP MFA, step-up authentication, and two-person approval workflows.

**![Tenant](https://img.shields.io/badge/Tenant_Data_Plane-/tenant-1e3a5f?style=flat-square) &nbsp;** Each tenant is a fully isolated business environment. Tenants interact only with their own data, users, and activated industry modules. Dynamic shop scoping with `EnforceShopIsolation` middleware supports multi-branch businesses with strict cashier branch isolation.

---

## Key Features

### ![icon](https://img.shields.io/badge/-Multi--Tenancy_%26_Isolation-0ea5e9?style=flat-square) Multi-Tenancy & Isolation

- Complete **database-level tenant isolation** via server-side session resolution and Eloquent global scopes
- Automated **provisioning engine** with step-by-step status tracking per tenant
- Per-tenant **custom domains**, branding, module entitlements, and subscription plans
- Full **tenant lifecycle management** — active, suspended, grace period, and churned states
- Multi-shop architecture with strict cashier branch isolation and `EnforceShopIsolation` middleware supporting header, route, input, and session-based branch switching

### ![icon](https://img.shields.io/badge/-Payments_%26_Fiscal_Compliance-10b981?style=flat-square) Payments & Fiscal Compliance

- **Safaricom M-Pesa Daraja STK Push** — callback-confirmed platform invoice and POS payments, including cash + M-Pesa split tender ([integration guide](docs/MPESA_INTEGRATION.md))
- Encrypted M-Pesa credential storage with per-credential audit trail and credential rotation logging
- **KRA eTIMS** (Electronic Tax Invoice Management System) fiscal compliance layer with QR code receipt signing
- 16% VAT calculation, VAT liability reporting, and period-closing reconciliation

### ![icon](https://img.shields.io/badge/-Enterprise_Finance-f59e0b?style=flat-square) Enterprise Financial Ledger

- Integrated **double-entry accounting** with a full general ledger and journal entries
- Automated ledger entries generated from every POS sale, inventory receipt, and recorded expense
- **Accounts Receivable and Accounts Payable** ledgers with aging reports
- Real-time Trial Balance and period-based financial statements
- Bank and M-Pesa reconciliation with unmatched receipt tracking
- Formula-safe CSV reporting engine for revenue, tenant directories, and module adoption metrics

### ![icon](https://img.shields.io/badge/-Security_%26_Compliance-ef4444?style=flat-square) Security & Compliance

- **Append-only cryptographic audit log** — SHA-256 hash-chaining with SQLite trigger locks and automated chain-verification commands
- Platform-level **MFA**, progressive lockout, IP allow/deny-listing, security event logging, and full incident response lifecycle
- Cryptographic envelope key governance with key rotation tracking
- **Kenya Data Protection Act 2019 / GDPR** DSAR workflow with statutory 30-day response tracking and versioned legal documents
- Role-based access control at both the platform and tenant layers with granular permissions
- On-demand **encrypted central database snapshots** with byte checksums and sandbox restore verification
- Two-person approval workflows for sensitive platform operations

### ![icon](https://img.shields.io/badge/-Platform_Administration-8b5cf6?style=flat-square) Platform Control Plane

- **Real-time command center dashboard** — MRR, ARR, Net New MRR, ARPU, churn rate, collection efficiency, and tenant retention, all calculated via `bcmath` from live database aggregates
- Subsystem reliability probes monitoring Database, Cache, Object Storage, and Queues with live latency and diagnostic details
- Tenant conversion funnel: Registered → Provisioned → First Login → First Sale → Paid Subscription
- Subscription, billing, and **dunning automation** with overdue invoice tracking
- Support case management with case notes and SLA tracking
- Platform-wide **announcements** with per-user read receipts
- Security Centre: threat intelligence, dynamic IP rules, key governance, and incident response
- Regulatory Compliance console with KRA checklist validation and eTIMS transmission queue monitoring
- Formula-safe **CSV export engine** for commercial revenue, tenant directories, and module adoption reports

---

## Industry Modules

SangoPOS ships **nine production-ready industry verticals**. Tenants activate only what their business needs — provisioned automatically from industry templates at tenant creation.

---

### Retail & General POS

Full cashier-driven point-of-sale with multi-register and multi-branch support.

- Product catalogue with categories, units, and barcode scanning
- Cashier shift management — opening float, cash sales, M-Pesa sales, and shift close reconciliation
- Stock reservations and held-sale drawer
- Thermal receipt printing and KRA eTIMS fiscal receipt acknowledgement
- Register cash variance reporting (over/short) for shop managers
- Loss-prevention void alerts surfaced on the owner dashboard

---

### Restaurant, Bar & Lounge

Table management and food and beverage checkout for dining establishments.

- Dining table records, table status management, and table-side billing
- Order linkage to tables with open-order tracking
- Kitchen workflow and ticket management
- Bill splitting and tab management
- Real-time open-table count and active kitchen ticket dashboard widget

---

### Pharmacy & Healthcare

Medication dispensing controls with batch tracking and prescription management.

- Pharmacy product batch tracking with expiry date management
- Quarantine stock and controlled-substance authorization checks at checkout
- Dispensing log per transaction with pharmacist attribution
- Prescription record linkage — active prescription requirement enforcement
- Near-expiry batch alerts and recall workflow tracking
- Batch availability and policy verification at the POS checkout layer

---

### Gym & Fitness

Full member lifecycle management for fitness facilities.

- Member registration, profiles, and plan subscriptions
- Subscription billing with recurring payment tracking
- Class catalogue, class scheduling, and member class bookings
- Trainer assignment and trainer management
- Member check-in log with attendance history
- Gym KPI dashboard: active members, expiring subscriptions, class occupancy

---

### Garage & Auto Workshop

End-to-end job management for automotive service centres.

- Job card creation with vehicle details and customer attribution
- Labour estimates and parts estimates per job
- Parts inventory with consumption recording per job
- Mechanic assignment and workload management
- Vehicle service history per registration plate
- Job card lifecycle: Received → Diagnosed → In Progress → Ready → Collected → Invoiced

---

### Fleet Management

Vehicle and driver operations management for fleet operators.

- Vehicle registry with make, model, registration, and status
- Driver management and driver-vehicle assignment
- Booking management and booking lifecycle tracking
- Vehicle inspection records and inspection checklists
- Maintenance scheduling, maintenance job logging, and cost tracking
- Fleet payment recording and outstanding payment tracking

---

### Agro-Vet

Agricultural and veterinary supply management with credit sales support.

- Agro-vet product catalogue with supplier management
- Customer credit ledger with credit limit enforcement
- Credit sales with running balance and statement generation
- Purchase management and stock-in recording from suppliers
- Agro-vet sales transactions with stock movement recording
- Supplier ledger and purchase history

---

### Printing & Design

Quote-to-delivery workflow for print and design businesses.

- Design rate catalogue and material catalogue management
- Client quote generation with line-item pricing rules
- Job creation from approved quotes with revision tracking
- Material consumption recording per print job
- Job status lifecycle: Quoted → Approved → In Production → Delivered → Invoiced
- Payment recording and outstanding balance tracking per job

---

### Courier & Parcel Delivery

Parcel lifecycle tracking for courier and logistics operators.

- Parcel registration with sender, recipient, and destination details
- Multi-event tracking log per parcel: Created → Collected → In Transit → Out for Delivery → Delivered
- Client notification on status change
- Parcel payment recording and delivery confirmation
- Parcel search and status lookup by tracking number

---

## Role-Based Dashboards

Every user role in SangoPOS sees a purpose-built dashboard scoped strictly to their permissions and assigned shop. No cross-tenant or cross-role data leakage is architecturally possible.

### Platform Super-Administrator

| Widget | Detail |
|---|---|
| Tenant KPIs | Total, active, provisioning, suspended, churned |
| Revenue Metrics | MRR, ARR, Net New MRR, ARPU, churn rate |
| Collection Performance | Paid vs overdue invoices, M-Pesa collection success rate |
| Revenue Breakdown | By subscription plan and by industry vertical |
| Infrastructure Health | Worker status, scheduler health, queue depth, failed jobs, DB pools |
| Compliance Status | KRA eTIMS queue, M-Pesa webhook latency, reconciliation discrepancies |
| Security Events | Recent login attempts, MFA challenges, audit log activity |
| Conversion Funnel | Registered → Provisioned → First Login → First Sale → Paid |

### Business Owner / Managing Director

| Widget | Detail |
|---|---|
| Revenue Summary | Gross sales, net sales, 16% VAT collected, COGS, gross margin |
| Payment Breakdown | Cash, M-Pesa, card, and credit payment split |
| Inter-Branch Comparison | Top-performing shops vs underperforming branches |
| Inventory Intelligence | Fast movers, slow-moving stock, out-of-stock warnings |
| Cash Position | Consolidated cash position and accounts receivable aging |
| Loss Prevention | Void alerts, refund approvals pending, discrepancy flags |

### Shop Manager

| Widget | Detail |
|---|---|
| Branch Sales Velocity | Daily and hourly sales vs branch target |
| Cashier Shift Monitor | Active shifts, opening floats, register variances (over/short) |
| Pending Actions | Held sales count, returns and refunds requiring approval |
| Stock Intelligence | Branch stock-outs, near-expiry items, incoming stock transfers |

### Cashier POS Terminal

| Widget | Detail |
|---|---|
| Shift Status | Register identifier, shift opening time, opening float |
| Cash Drawer | Cash in drawer, shift net sales, transaction counter |
| Held Sales | Held sales drawer with recall capability |
| Fiscal Status | eTIMS transmission acknowledgement per receipt |
| Restriction | Cost price, gross margin, owner profit, and other-branch data are completely hidden by design |

### Accountant

| Widget | Detail |
|---|---|
| Trial Balance | Real-time trial balance and general ledger activity |
| Receivables & Payables | Debtors ledger, creditors ledger, aging buckets |
| Reconciliation | Bank and M-Pesa unmatched receipts, reconciliation status |
| Tax Summary | VAT / tax liability by period, period-closing status |

### Inventory Manager

| Widget | Detail |
|---|---|
| Inventory Valuation | Total inventory value (FIFO / Weighted Average) |
| Reorder Intelligence | Low-stock and reorder trigger list per shop and warehouse |
| Expiry Management | Expiring batch tracking and quarantine stock list |
| Discrepancy Tracking | Stock count discrepancies and stock movement audit trail |

### Industry-Specific Perspectives

- **Pharmacy** — Near-expiry batch alerts, controlled-substance dispensing log, quarantine stock status
- **Restaurant** — Open table count, active kitchen tickets, table turnover rate
- **Gym** — Active memberships, expiring subscriptions, upcoming class occupancy
- **Garage** — Open job cards by mechanic, parts on order, vehicles awaiting collection
- **Fleet** — Vehicles due for service, overdue inspections, active bookings

---

## Technology Stack

| Layer | Technology |
|---|---|
| ![PHP](https://img.shields.io/badge/-PHP_8.3-777BB4?style=flat-square&logo=php&logoColor=white) | Core runtime — strict types, modern PHP 8.3 features throughout |
| ![Laravel](https://img.shields.io/badge/-Laravel_13-FF2D20?style=flat-square&logo=laravel&logoColor=white) | Full-stack framework — routing, Eloquent ORM, queues, events, Artisan |
| ![Tailwind](https://img.shields.io/badge/-Tailwind_CSS_4-06B6D4?style=flat-square&logo=tailwindcss&logoColor=white) | Utility-first CSS — no external component library dependency |
| ![Vite](https://img.shields.io/badge/-Vite_8-646CFF?style=flat-square&logo=vite&logoColor=white) | Lightning-fast frontend build and hot-reload |
| ![DB](https://img.shields.io/badge/-MySQL_%2F_PostgreSQL_%2F_SQLite-003B57?style=flat-square&logo=postgresql&logoColor=white) | Multi-driver database support with identical migration surface |
| ![PHPUnit](https://img.shields.io/badge/-PHPUnit_12-3E9C35?style=flat-square&logo=php&logoColor=white) | Feature and unit test suite |
| ![Playwright](https://img.shields.io/badge/-Playwright-2EAD33?style=flat-square&logo=playwright&logoColor=white) | End-to-end browser test automation |
| ![PHPStan](https://img.shields.io/badge/-PHPStan_%2F_Larastan-8B5CF6?style=flat-square&logo=php&logoColor=white) | Static analysis — highest confidence level |
| ![Pint](https://img.shields.io/badge/-Laravel_Pint-FF2D20?style=flat-square&logo=laravel&logoColor=white) | Automated code style enforcement |

---

## System Requirements

| Requirement | Specification |
|---|---|
| PHP | `8.3` or higher |
| Composer | `2.x` |
| Node.js | `20+` with NPM |
| Database | SQLite (dev/test), MySQL `8.0+`, MariaDB `10.11+`, or PostgreSQL `15+` |
| PHP Extensions | `bcmath` `curl` `mbstring` `openssl` `pdo` `xml` `zip` |

---

## Quick Start

```bash
# 1. Clone and install PHP dependencies
git clone https://github.com/Benjakusa/SangoPOS.git
cd SangoPOS
composer install

# 2. Configure the environment
cp .env.example .env
php artisan key:generate

# 3. Run database migrations and seeders
php artisan migrate --seed

# 4. Create the Platform Super Administrator
php artisan platform:create-superadmin \
  --name="Admin User" \
  --email="admin@sangoPOS.co.ke"

# 5. Build frontend assets
npm install && npm run build

# 6. Start the development server
php artisan serve
```

> Visit `http://localhost:8000` &nbsp;|&nbsp; Platform console at `http://localhost:8000/platform-console`

---

## Development Commands

```bash
# Hot-reload frontend
npm run dev

# Full PHPUnit test suite
php artisan test --compact

# End-to-end browser tests
npx playwright test

# Static analysis
vendor/bin/phpstan analyse

# Code formatting
vendor/bin/pint

# Verify cryptographic audit chain integrity
php artisan platform:audit-verify

# Validate the progress ledger
./scripts/progress-check
```

Current verified PHP suite: **CURRENT SUITE: 489 tests, 4,371 assertions**.

---

## License

Copyright &copy; 2024–2026 Lakenode Technologies. All rights reserved.

**SangoPOS** is proprietary software developed and owned by **Lakenode Technologies**. Unauthorised copying, distribution, modification, or use of this software, in whole or in part, without the express written permission of Lakenode Technologies is strictly prohibited.

---

<div align="center">
<img src="https://capsule-render.vercel.app/api?type=waving&color=0:0f172a,100:1e3a5f&height=100&section=footer" />

Built by **Lakenode Technologies** &mdash; for Kenya and East Africa

</div>
