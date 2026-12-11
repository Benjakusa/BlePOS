<!doctype html>
<html lang="en" data-industry="{{ $tenant->industry ?? 'retail' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') · {{ $tenant->name ?? 'SangoPOS' }}</title>
    <link rel="icon" type="image/png" href="{{ asset('Assets/Logo blue.png') }}" data-theme-favicon data-light-href="{{ asset('Assets/Logo blue.png') }}" data-dark-href="{{ asset('Assets/Logo white.png') }}">
    <script nonce="{{ request()->attributes->get('csp_nonce') }}">
        (function(){try{var t=localStorage.getItem('sangopos_theme')||localStorage.getItem('blepos_theme');if(t==='light'||t==='dark'){document.documentElement.setAttribute('data-theme',t);}else if(window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches){document.documentElement.setAttribute('data-theme','dark');}else{document.documentElement.setAttribute('data-theme','light');}}catch(e){}})();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')
</head>
<body class="@hasSection('body_class')@yield('body_class')@elseif(request()->routeIs('tenant.pos.checkout') && in_array(request('mode', 'retail'), ['retail', 'salon'], true))pos-terminal-layout @endif">

<div class="app-shell" id="app">

    {{-- ── Tenant Sidebar ──────────────────────────────────────── --}}
    @auth
    <aside class="sidebar" id="sidebar" aria-label="Tenant navigation">

        {{-- Brand --}}
        <div class="sidebar-brand">
            <div class="sidebar-brand-content">
                <div class="sidebar-brand-logo" aria-hidden="true">
                    <x-brand-mark />
                </div>
                <div class="sidebar-brand-text">
                    <strong>@if(isset($tenant) && $tenant->name){{ $tenant->name }}@else<x-brand-name />@endif</strong>
                    @if(\App\Services\ShopContext::hasShop())
                        <span>{{ \App\Services\ShopContext::getShop()->name }}</span>
                    @else
                        <span>Tenant workspace</span>
                    @endif
                </div>
            </div>
            <button type="button" class="sidebar-hamburger-btn" id="sidebar-hamburger" aria-label="Toggle sidebar" title="Toggle sidebar">
                <i class="bi bi-list"></i>
            </button>
        </div>

        {{-- Nav --}}
        @php
            $currentTenant = $tenant ?? \App\Services\TenantContext::getTenant();
            $moduleService = app(\App\Services\ModuleService::class);
            $industry = $currentTenant?->industry ?? 'retail';
            $isServiceVertical = in_array($industry, ['gym-fitness', 'gym', 'car-hire-fleet', 'fleet', 'parcel-delivery', 'courier', 'auto-garage', 'garage']);
        @endphp
        <nav class="sidebar-nav">

            {{-- Dashboard --}}
            <a href="{{ route('tenant.dashboard') }}"
               class="nav-link {{ request()->routeIs('tenant.dashboard') ? 'active' : '' }}"
               data-tooltip="Dashboard"
               aria-label="Dashboard">
                <i class="bi bi-speedometer2"></i>
                <span class="nav-label">Dashboard</span>
            </a>

            {{-- Point of Sale (for Retail, Wholesale, Hospitality, and Non-Service Verticals) --}}
            @if(!$isServiceVertical && (auth()->user()->hasPermission('pos.sale.create') || auth()->user()->hasPermission('pos.sales.view') || auth()->user()->hasPermission('shifts.view')))
            <span class="nav-section">Point of Sale</span>
            @if(auth()->user()->hasPermission('pos.sale.create'))
            <a href="{{ route('tenant.pos.checkout') }}"
               class="nav-link {{ request()->routeIs('tenant.pos.checkout') ? 'active' : '' }}"
               data-tooltip="POS Terminal"
               aria-label="POS Terminal">
                <i class="bi bi-display"></i>
                <span class="nav-label">POS Terminal</span>
            </a>
            @endif

            @if(in_array($industry, ['restaurant', 'hotel', 'bar'], true) && auth()->user()->hasPermission('pos.sale.create'))
            <a href="{{ route('tenant.tables.index') }}"
               class="nav-link {{ request()->routeIs('tenant.tables.*') ? 'active' : '' }}"
               data-tooltip="Floor Plan & Tables"
               aria-label="Floor Plan & Tables">
                <i class="bi bi-grid-3x3"></i>
                <span class="nav-label">Floor Plan & Tables</span>
            </a>
            @endif
            @if($moduleService->isCashierShiftsAccessible($currentTenant) && auth()->user()->hasPermission('shifts.view'))
            <a href="{{ route('tenant.shifts.index') }}"
               class="nav-link {{ request()->routeIs('tenant.shifts.*') ? 'active' : '' }}"
               data-tooltip="Cashier Shifts"
               aria-label="Cashier Shifts">
                <i class="bi bi-clock-history"></i>
                <span class="nav-label">Cashier Shifts</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('pos.sales.view'))
            <a href="{{ route('tenant.pos.sales') }}"
               class="nav-link {{ request()->routeIs('tenant.pos.sales') ? 'active' : '' }}"
               data-tooltip="Sales History"
               aria-label="Sales History">
                <i class="bi bi-receipt"></i>
                <span class="nav-label">Sales History</span>
            </a>
            @endif
            @endif

            {{-- Industry-specific operations follow Point of Sale. --}}
            @if($currentTenant && auth()->user()->hasPermission('printing.view') && $moduleService->isModuleAccessible($currentTenant, 'printing'))
            <span class="nav-section">Printing &amp; Branding</span>
            <a href="{{ route('tenant.printing.index') }}"
               class="nav-link {{ request()->routeIs('tenant.printing.index') ? 'active' : '' }}"
               data-tooltip="Printing Management" aria-label="Printing Management">
                <i class="bi bi-printer"></i>
                <span class="nav-label">Print &amp; Branding</span>
            </a>
            @if(auth()->user()->hasPermission('print.job.create'))
            <a href="{{ route('tenant.printing.jobs') }}"
               class="nav-link {{ request()->routeIs('tenant.printing.jobs*') ? 'active' : '' }}"
               data-tooltip="Print Jobs" aria-label="Print Jobs">
                <i class="bi bi-file-earmark-plus"></i>
                <span class="nav-label">Print Jobs</span>
            </a>
            @endif
            @endif

            @if($currentTenant && auth()->user()->hasPermission('agrovet.view') && $moduleService->isModuleAccessible($currentTenant, 'agrovet'))
            <span class="nav-section">Agrovet</span>
            <a href="{{ route('tenant.agrovet.index') }}"
               class="nav-link {{ request()->routeIs('tenant.agrovet.index') ? 'active' : '' }}"
               data-tooltip="Agrovet Management" aria-label="Agrovet Management">
                <i class="bi bi-flower1"></i>
                <span class="nav-label">Agrovet Operations</span>
            </a>
            @if(auth()->user()->hasPermission('agrovet.customer.manage'))
            <a href="{{ route('tenant.agrovet.customers') }}"
               class="nav-link {{ request()->routeIs('tenant.agrovet.customers*') ? 'active' : '' }}"
               data-tooltip="Farmer Credit Ledger" aria-label="Farmer Credit Ledger">
                <i class="bi bi-journal-check"></i>
                <span class="nav-label">Farmer Credit</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('agrovet.purchase.manage'))
            <a href="{{ route('tenant.agrovet.purchases') }}"
               class="nav-link {{ request()->routeIs('tenant.agrovet.purchases*') ? 'active' : '' }}"
               data-tooltip="Stock Purchases" aria-label="Stock Purchases">
                <i class="bi bi-box-arrow-in-down"></i>
                <span class="nav-label">Purchases</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('agrovet.sales.manage'))
            <a href="{{ route('tenant.agrovet.sales') }}"
               class="nav-link {{ request()->routeIs('tenant.agrovet.sales*') ? 'active' : '' }}"
               data-tooltip="Sales Log" aria-label="Sales Log">
                <i class="bi bi-receipt"></i>
                <span class="nav-label">Sales Log</span>
            </a>
            @endif
            @endif

            {{-- Analytics & Reports --}}
            @if(auth()->user()->hasPermission('reports.sales.view'))
            <span class="nav-section">Analytics &amp; Reports</span>
            <a href="{{ route('tenant.analytics.index') }}"
               class="nav-link {{ request()->routeIs('tenant.analytics.index') ? 'active' : '' }}"
               data-tooltip="Business Analytics"
               aria-label="Business Analytics">
                <i class="bi bi-graph-up"></i>
                <span class="nav-label">Business Analytics</span>
            </a>
            <a href="{{ route('tenant.analytics.export-center') }}"
               class="nav-link {{ request()->routeIs('tenant.analytics.export*') ? 'active' : '' }}"
               data-tooltip="Data Export Center"
               aria-label="Data Export Center">
                <i class="bi bi-file-earmark-spreadsheet"></i>
                <span class="nav-label">Data Export Center</span>
            </a>
            @endif

            {{-- Support & Communication --}}
            <span class="nav-section">Support &amp; Communication</span>
            <a href="{{ route('tenant.support.cases.index') }}"
               class="nav-link {{ request()->routeIs('tenant.support.*') ? 'active' : '' }}"
               data-tooltip="Support Tickets" aria-label="Support Tickets">
                <i class="bi bi-life-preserver"></i><span class="nav-label">Support Tickets</span>
            </a>
            <a href="{{ route('tenant.announcements.index') }}"
               class="nav-link {{ request()->routeIs('tenant.announcements.*') ? 'active' : '' }}"
               data-tooltip="Platform Announcements" aria-label="Platform Announcements">
                <i class="bi bi-megaphone"></i><span class="nav-label">Announcements</span>
            </a>
            <a href="{{ route('tenant.legal.index') }}"
               class="nav-link {{ request()->routeIs('tenant.legal.*') ? 'active' : '' }}"
               data-tooltip="Legal & Compliance" aria-label="Legal & Compliance">
                <i class="bi bi-shield-check"></i><span class="nav-label">Legal &amp; Privacy</span>
            </a>

            {{-- Inventory --}}
            @if($moduleService->isInventoryAccessible($currentTenant) && auth()->user()->hasPermission('inventory.view'))
            <span class="nav-section">Inventory</span>
            <a href="{{ route('tenant.inventory.index') }}"
               class="nav-link {{ request()->routeIs('tenant.inventory.index') ? 'active' : '' }}"
               data-tooltip="Stock Levels"
               aria-label="Stock Levels">
                <i class="bi bi-layers"></i>
                <span class="nav-label">Stock Levels</span>
            </a>
            @if(auth()->user()->hasPermission('users.manage'))
            <a href="{{ route('tenant.audit-issues.index') }}"
               class="nav-link {{ request()->routeIs('tenant.audit-issues.*') ? 'active' : '' }}"
               data-tooltip="Audit & Issues"
               aria-label="Audit & Issues">
                <i class="bi bi-shield-check"></i>
                <span class="nav-label">Audit &amp; Issues</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('inventory.adjust'))
            <a href="{{ route('tenant.inventory.adjust') }}"
               class="nav-link {{ request()->routeIs('tenant.inventory.adjust') ? 'active' : '' }}"
               data-tooltip="Adjust Stock"
               aria-label="Adjust Stock">
                <i class="bi bi-pencil-square"></i>
                <span class="nav-label">Adjust Stock</span>
            </a>
            @endif
            @if(($tenant->industry ?? null) === 'pharmacy' && auth()->user()->hasPermission('inventory.view'))
            <a href="{{ route('tenant.pharmacy.index') }}" class="nav-link {{ request()->routeIs('tenant.pharmacy.*') ? 'active' : '' }}"><span>Pharmacy operations</span></a>
            @endif
            @if(auth()->user()->hasPermission('inventory.receive'))
            <a href="{{ route('tenant.inventory.receive') }}"
               class="nav-link {{ request()->routeIs('tenant.inventory.receive') ? 'active' : '' }}"
               data-tooltip="Receive Stock"
               aria-label="Receive Stock">
                <i class="bi bi-box-arrow-in-down"></i>
                <span class="nav-label">Receive Stock</span>
            </a>
            @endif
            <a href="{{ route('tenant.inventory.movements') }}"
               class="nav-link {{ request()->routeIs('tenant.inventory.movements') ? 'active' : '' }}"
               data-tooltip="Audit Movements"
               aria-label="Audit Movements">
                <i class="bi bi-arrow-left-right"></i>
                <span class="nav-label">Audit Movements</span>
            </a>
            @php
                $tenantCaps = $currentTenant ? app(\App\Services\TenantCapabilities::class)->all($currentTenant) : [];
            @endphp
            @if(($tenantCaps['inventory.recipes'] ?? false) || ($tenantCaps['inventory.bom'] ?? false) || ($tenantCaps['inventory.service_consumption'] ?? false))
            <a href="{{ route('tenant.inventory.recipes.index') }}"
               class="nav-link {{ request()->routeIs('tenant.inventory.recipes.*') ? 'active' : '' }}"
               data-tooltip="Recipes & BOM"
               aria-label="Recipes and Bill of Materials">
                <i class="bi bi-diagram-3"></i>
                <span class="nav-label">Recipes &amp; BOM</span>
            </a>
            @endif
            @endif

            {{-- Catalogue follows Inventory: only registered products can be made sellable. --}}
            @if($moduleService->isRetailCatalogAccessible($currentTenant) && (auth()->user()->hasPermission('catalog.products.manage') || auth()->user()->hasPermission('catalog.categories.manage')))
            <span class="nav-section">Catalogue</span>
            @if(auth()->user()->hasPermission('catalog.products.manage'))
            <a href="{{ route('tenant.products.index') }}"
               class="nav-link {{ request()->routeIs('tenant.products.*') ? 'active' : '' }}"
               data-tooltip="Sales Catalogue"
               aria-label="Sales Catalogue">
                <i class="bi bi-box-seam"></i>
                <span class="nav-label">Sales Catalogue</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('catalog.categories.manage'))
            <a href="{{ route('tenant.categories.index') }}"
               class="nav-link {{ request()->routeIs('tenant.categories.*') ? 'active' : '' }}"
               data-tooltip="Categories"
               aria-label="Categories">
                <i class="bi bi-tags"></i>
                <span class="nav-label">Categories</span>
            </a>
            @endif
            @endif

            {{-- Finance --}}
            @if(auth()->user()->hasPermission('accounting.view'))
            <span class="nav-section">Finance & Ledgers</span>
            <a href="{{ route('tenant.accounting.accounts.index') }}"
               class="nav-link {{ request()->routeIs('tenant.accounting.accounts.*') ? 'active' : '' }}"
               data-tooltip="Chart of Accounts"
               aria-label="Chart of Accounts">
                <i class="bi bi-journal-bookmark"></i>
                <span class="nav-label">Chart of Accounts</span>
            </a>
            <a href="{{ route('tenant.accounting.journals.index') }}"
               class="nav-link {{ request()->routeIs('tenant.accounting.journals.*') ? 'active' : '' }}"
               data-tooltip="Journal Entries"
               aria-label="Journal Entries">
                <i class="bi bi-journal-text"></i>
                <span class="nav-label">Journal Entries</span>
            </a>
            <a href="{{ route('tenant.accounting.expenses.index') }}"
               class="nav-link {{ request()->routeIs('tenant.accounting.expenses.*') ? 'active' : '' }}"
               data-tooltip="Expenses"
               aria-label="Expenses">
                <i class="bi bi-credit-card"></i>
                <span class="nav-label">Expenses</span>
            </a>
            <a href="{{ route('tenant.accounting.reports.trial-balance') }}"
               class="nav-link {{ request()->routeIs('tenant.accounting.reports.trial-balance') ? 'active' : '' }}"
               data-tooltip="Trial Balance"
               aria-label="Trial Balance">
                <i class="bi bi-bar-chart-line"></i>
                <span class="nav-label">Trial Balance</span>
            </a>
            <a href="{{ route('tenant.accounting.reports.profit-loss') }}"
               class="nav-link {{ request()->routeIs('tenant.accounting.reports.profit-loss') ? 'active' : '' }}"
               data-tooltip="Profit & Loss"
               aria-label="Profit & Loss">
                <i class="bi bi-graph-up-arrow"></i>
                <span class="nav-label">Profit & Loss</span>
            </a>
            <a href="{{ route('tenant.accounting.reports.balance-sheet') }}"
               class="nav-link {{ request()->routeIs('tenant.accounting.reports.balance-sheet') ? 'active' : '' }}"
               data-tooltip="Balance Sheet"
               aria-label="Balance Sheet">
                <i class="bi bi-clipboard-data"></i>
                <span class="nav-label">Balance Sheet</span>
            </a>
            <a href="{{ route('tenant.accounting.reports.general-ledger') }}"
               class="nav-link {{ request()->routeIs('tenant.accounting.reports.general-ledger') ? 'active' : '' }}"
               data-tooltip="General Ledger"
               aria-label="General Ledger">
                <i class="bi bi-list-columns"></i>
                <span class="nav-label">General Ledger</span>
            </a>
            @endif

            {{-- Team & Staff Management --}}
            @if(auth()->user()->hasPermission('users.manage'))
            <span class="nav-section">Administration</span>
            <a href="{{ route('tenant.users.index') }}"
               class="nav-link {{ request()->routeIs('tenant.users.*') ? 'active' : '' }}"
               data-tooltip="Staff Members"
               aria-label="Staff Members">
                <i class="bi bi-people"></i>
                <span class="nav-label">Staff & Team</span>
            </a>
            <a href="{{ route('tenant.roles.index') }}"
               class="nav-link {{ request()->routeIs('tenant.roles.*') ? 'active' : '' }}"
               data-tooltip="Roles & Permissions"
               aria-label="Roles & Permissions">
                <i class="bi bi-shield-lock"></i>
                <span class="nav-label">Roles & Permissions</span>
            </a>
            <a href="{{ route('tenant.activity.index') }}"
               class="nav-link {{ request()->routeIs('tenant.activity.*') ? 'active' : '' }}"
               data-tooltip="Employee Activity"
               aria-label="Employee Activity">
                <i class="bi bi-clipboard-data"></i>
                <span class="nav-label">Employee Activity</span>
            </a>
            <a href="{{ route('tenant.mpesa.index') }}"
               class="nav-link {{ request()->routeIs('tenant.mpesa.*') ? 'active' : '' }}"
               data-tooltip="M-Pesa Vault"
               aria-label="M-Pesa Vault">
                <i class="bi bi-phone"></i>
                <span class="nav-label">M-Pesa Settings</span>
            </a>
            @if(auth()->user()->isTenantOwner() || auth()->user()->hasPermission('users.manage'))
            <a href="{{ route('tenant.sms.index') }}"
               class="nav-link {{ request()->routeIs('tenant.sms.*') ? 'active' : '' }}"
               data-tooltip="SMS Messaging"
               aria-label="SMS Messaging">
                <i class="bi bi-chat-dots"></i>
                <span class="nav-label">SMS Messaging</span>
            </a>
            @endif
            <a href="{{ route('tenant.settings.etims.edit') }}"
               class="nav-link {{ request()->routeIs('tenant.settings.etims.*') ? 'active' : '' }}"
               data-tooltip="KRA eTIMS & DigiTax"
               aria-label="KRA eTIMS and DigiTax settings">
                <i class="bi bi-receipt-cutoff"></i>
                <span class="nav-label">KRA eTIMS &amp; DigiTax</span>
            </a>
            <a href="{{ route('tenant.subscription.index') }}"
               class="nav-link {{ request()->routeIs('tenant.subscription.*') ? 'active' : '' }}"
               data-tooltip="Subscription & Billing"
               aria-label="Subscription & Billing">
                <i class="bi bi-credit-card-2-front"></i>
                <span class="nav-label">Subscription &amp; Billing</span>
            </a>
            @endif

            {{-- Industry Vertical Modules --}}
            @if($currentTenant && in_array($currentTenant->industry, ['salon', 'beauty-salon', 'spa']) && auth()->user()->hasPermission('pos.sale.create') && $moduleService->isModuleAccessible($currentTenant, 'salon'))
            <span class="nav-section">Salon &amp; Spa</span>
            <a href="{{ route('tenant.pos.checkout', ['mode' => 'salon']) }}"
               class="nav-link {{ request()->routeIs('tenant.pos.checkout') && request()->query('mode', 'salon') === 'salon' ? 'active' : '' }}"
               data-tooltip="Charge for Services" aria-label="Charge for Services">
                <i class="bi bi-scissors"></i>
                <span class="nav-label">Charge for Services</span>
            </a>
            @if(auth()->user()->hasPermission('pos.sales.view'))
            <a href="{{ route('tenant.pos.sales') }}"
               class="nav-link {{ request()->routeIs('tenant.pos.sales') ? 'active' : '' }}"
               data-tooltip="Salon Receipts" aria-label="Salon Receipts">
                <i class="bi bi-receipt"></i>
                <span class="nav-label">Receipts &amp; Payments</span>
            </a>
            @endif
            @endif

            @if($currentTenant && auth()->user()->hasPermission('gym.view') && $moduleService->isModuleAccessible($currentTenant, 'gym'))
            <span class="nav-section">Gym &amp; Fitness</span>
            <a href="{{ route('tenant.gym.index') }}"
               class="nav-link {{ request()->routeIs('tenant.gym.index') ? 'active' : '' }}"
               data-tooltip="Gym Management" aria-label="Gym Management">
                <i class="bi bi-heart-pulse"></i>
                <span class="nav-label">Gym Overview</span>
            </a>
            @if(auth()->user()->hasPermission('gym.checkin.manage'))
            <a href="{{ route('tenant.gym.checkin') }}"
               class="nav-link {{ request()->routeIs('tenant.gym.checkin*') ? 'active' : '' }}"
               data-tooltip="Member Check-in" aria-label="Member Check-in">
                <i class="bi bi-qr-code-scan"></i>
                <span class="nav-label">Check-in Desk</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('pos.sale.create'))
            <a href="{{ route('tenant.pos.checkout', ['mode' => 'gym']) }}"
               class="nav-link {{ request()->fullUrl() === route('tenant.pos.checkout', ['mode' => 'gym']) ? 'active' : '' }}"
               data-tooltip="Front Desk POS" aria-label="Front Desk POS">
                <i class="bi bi-activity"></i>
                <span class="nav-label">Front Desk POS</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('gym.member.manage'))
            <a href="{{ route('tenant.gym.members') }}"
               class="nav-link {{ request()->routeIs('tenant.gym.members*') ? 'active' : '' }}"
               data-tooltip="Members Roster" aria-label="Members Roster">
                <i class="bi bi-people"></i>
                <span class="nav-label">Members</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('gym.subscription.manage'))
            <a href="{{ route('tenant.gym.plans') }}"
               class="nav-link {{ request()->routeIs('tenant.gym.plans*') ? 'active' : '' }}"
               data-tooltip="Membership Plans" aria-label="Membership Plans">
                <i class="bi bi-card-checklist"></i>
                <span class="nav-label">Plans</span>
            </a>
            <a href="{{ route('tenant.gym.subscriptions') }}"
               class="nav-link {{ request()->routeIs('tenant.gym.subscriptions*') ? 'active' : '' }}"
               data-tooltip="Subscriptions" aria-label="Subscriptions">
                <i class="bi bi-credit-card-2-front"></i>
                <span class="nav-label">Subscriptions</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('gym.class.manage'))
            <a href="{{ route('tenant.gym.classes') }}"
               class="nav-link {{ request()->routeIs('tenant.gym.classes*') ? 'active' : '' }}"
               data-tooltip="Fitness Classes" aria-label="Fitness Classes">
                <i class="bi bi-calendar-event"></i>
                <span class="nav-label">Classes</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('gym.trainer.manage'))
            <a href="{{ route('tenant.gym.trainers') }}"
               class="nav-link {{ request()->routeIs('tenant.gym.trainers*') ? 'active' : '' }}"
               data-tooltip="Trainers" aria-label="Trainers">
                <i class="bi bi-person-badge"></i>
                <span class="nav-label">Trainers</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('pos.sales.view'))
            <a href="{{ route('tenant.pos.sales') }}"
               class="nav-link {{ request()->routeIs('tenant.pos.sales') ? 'active' : '' }}"
               data-tooltip="Sales History" aria-label="Sales History">
                <i class="bi bi-receipt"></i>
                <span class="nav-label">Receipts &amp; Payments</span>
            </a>
            @endif
            @endif

            @if($currentTenant && auth()->user()->hasPermission('fleet.view') && $moduleService->isModuleAccessible($currentTenant, 'fleet'))
            <span class="nav-section">Fleet &amp; Car Hire</span>
            <a href="{{ route('tenant.fleet.index') }}"
               class="nav-link {{ request()->routeIs('tenant.fleet.index') ? 'active' : '' }}"
               data-tooltip="Fleet & Car Hire" aria-label="Fleet & Car Hire">
                <i class="bi bi-car-front"></i>
                <span class="nav-label">Fleet Overview</span>
            </a>
            @if(auth()->user()->hasPermission('pos.sale.create'))
            <a href="{{ route('tenant.pos.checkout', ['mode' => 'fleet']) }}"
               class="nav-link {{ request()->fullUrl() === route('tenant.pos.checkout', ['mode' => 'fleet']) ? 'active' : '' }}"
               data-tooltip="Fleet Dispatch Terminal" aria-label="Fleet Dispatch Terminal">
                <i class="bi bi-speedometer2"></i>
                <span class="nav-label">Dispatch Terminal</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('fleet.booking.manage'))
            <a href="{{ route('tenant.fleet.bookings') }}"
               class="nav-link {{ request()->routeIs('tenant.fleet.bookings*') ? 'active' : '' }}"
               data-tooltip="Fleet Bookings" aria-label="Fleet Bookings">
                <i class="bi bi-calendar-check"></i>
                <span class="nav-label">Bookings</span>
            </a>
            <a href="{{ route('tenant.fleet.drivers') }}"
               class="nav-link {{ request()->routeIs('tenant.fleet.drivers*') ? 'active' : '' }}"
               data-tooltip="Drivers Roster" aria-label="Drivers Roster">
                <i class="bi bi-person-badge"></i>
                <span class="nav-label">Drivers</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('fleet.vehicle.manage'))
            <a href="{{ route('tenant.fleet.vehicles') }}"
               class="nav-link {{ request()->routeIs('tenant.fleet.vehicles*') ? 'active' : '' }}"
               data-tooltip="Fleet Vehicles" aria-label="Fleet Vehicles">
                <i class="bi bi-car-front-fill"></i>
                <span class="nav-label">Vehicles</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('fleet.maintenance.manage'))
            <a href="{{ route('tenant.fleet.maintenance') }}"
               class="nav-link {{ request()->routeIs('tenant.fleet.maintenance*') ? 'active' : '' }}"
               data-tooltip="Vehicle Maintenance" aria-label="Vehicle Maintenance">
                <i class="bi bi-wrench-adjustable"></i>
                <span class="nav-label">Maintenance</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('pos.sales.view'))
            <a href="{{ route('tenant.pos.sales') }}"
               class="nav-link {{ request()->routeIs('tenant.pos.sales') ? 'active' : '' }}"
               data-tooltip="Sales History" aria-label="Sales History">
                <i class="bi bi-receipt"></i>
                <span class="nav-label">Rental Receipts</span>
            </a>
            @endif
            @endif

            @if($currentTenant && auth()->user()->hasPermission('garage.view') && $moduleService->isModuleAccessible($currentTenant, 'garage'))
            <span class="nav-section">Auto Garage</span>
            <a href="{{ route('tenant.garage.index') }}"
               class="nav-link {{ request()->routeIs('tenant.garage.index') ? 'active' : '' }}"
               data-tooltip="Auto Garage" aria-label="Auto Garage">
                <i class="bi bi-tools"></i>
                <span class="nav-label">Garage Overview</span>
            </a>
            @if(auth()->user()->hasPermission('pos.sale.create'))
            <a href="{{ route('tenant.pos.checkout', ['mode' => 'garage']) }}"
               class="nav-link {{ request()->fullUrl() === route('tenant.pos.checkout', ['mode' => 'garage']) ? 'active' : '' }}"
               data-tooltip="Garage Counter" aria-label="Garage Counter">
                <i class="bi bi-display"></i>
                <span class="nav-label">Service Terminal</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('garage.job.manage'))
            <a href="{{ route('tenant.garage.jobs') }}"
               class="nav-link {{ request()->routeIs('tenant.garage.jobs*') ? 'active' : '' }}"
               data-tooltip="Job Cards" aria-label="Job Cards">
                <i class="bi bi-file-earmark-plus"></i>
                <span class="nav-label">Job Cards</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('garage.mechanic.manage'))
            <a href="{{ route('tenant.garage.mechanics') }}"
               class="nav-link {{ request()->routeIs('tenant.garage.mechanics*') ? 'active' : '' }}"
               data-tooltip="Mechanics" aria-label="Mechanics">
                <i class="bi bi-person-gear"></i>
                <span class="nav-label">Mechanics</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('garage.customer.manage'))
            <a href="{{ route('tenant.garage.customers') }}"
               class="nav-link {{ request()->routeIs('tenant.garage.customers*') ? 'active' : '' }}"
               data-tooltip="Customers" aria-label="Customers">
                <i class="bi bi-people"></i>
                <span class="nav-label">Customers</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('pos.sales.view'))
            <a href="{{ route('tenant.pos.sales') }}"
               class="nav-link {{ request()->routeIs('tenant.pos.sales') ? 'active' : '' }}"
               data-tooltip="Sales History" aria-label="Sales History">
                <i class="bi bi-receipt"></i>
                <span class="nav-label">Service Invoices</span>
            </a>
            @endif
            @endif

            @if($currentTenant && auth()->user()->hasPermission('parcel.view') && $moduleService->isModuleAccessible($currentTenant, 'parcel-delivery'))
            <span class="nav-section">Parcel Delivery</span>
            <a href="{{ route('tenant.parcels.index') }}"
               class="nav-link {{ request()->routeIs('tenant.parcels.*') ? 'active' : '' }}"
               data-tooltip="Parcel Desk" aria-label="Parcel Desk">
                <i class="bi bi-box-seam"></i>
                <span class="nav-label">Parcel Desk</span>
            </a>
            @if(auth()->user()->hasPermission('parcel.receive'))
            <a href="{{ route('tenant.parcels.create') }}"
               class="nav-link {{ request()->routeIs('tenant.parcels.create') ? 'active' : '' }}"
               data-tooltip="Receive Inbound Parcel" aria-label="Receive Inbound Parcel">
                <i class="bi bi-box-arrow-in-down"></i>
                <span class="nav-label">Receive Parcel</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('pos.sale.create'))
            <a href="{{ route('tenant.pos.checkout', ['mode' => 'parcels']) }}"
               class="nav-link {{ request()->fullUrl() === route('tenant.pos.checkout', ['mode' => 'parcels']) ? 'active' : '' }}"
               data-tooltip="Parcel Terminal" aria-label="Parcel Terminal">
                <i class="bi bi-truck"></i>
                <span class="nav-label">Parcel Terminal</span>
            </a>
            @endif
            @if(auth()->user()->hasPermission('pos.sales.view'))
            <a href="{{ route('tenant.pos.sales') }}"
               class="nav-link {{ request()->routeIs('tenant.pos.sales') ? 'active' : '' }}"
               data-tooltip="Sales History" aria-label="Sales History">
                <i class="bi bi-receipt"></i>
                <span class="nav-label">Waybill Receipts</span>
            </a>
            @endif
            @endif

        </nav>

        {{-- User footer --}}
        <div class="sidebar-footer">
            <div class="sidebar-user">
                <div class="sidebar-avatar" aria-hidden="true">
                    {{ strtoupper(substr(auth()->user()->name ?? 'U', 0, 1)) }}
                </div>
                <div>
                    <div class="user-name">{{ auth()->user()->name ?? 'Operator' }}</div>
                    <div class="user-email">{{ auth()->user()->email ?? '' }}</div>
                </div>
            </div>
        </div>

    </aside>
    @endauth

    {{-- ── Main Area ───────────────────────────────────────────── --}}
    <div class="main-content">

        {{-- Top Bar --}}
        @auth
        <div class="top-bar" role="banner">
            <button class="top-bar-toggle" id="sidebar-toggle"
                    aria-label="Toggle sidebar" aria-expanded="true" aria-controls="sidebar">
                <i class="bi bi-list" style="font-size:20px;"></i>
            </button>

            <span class="top-bar-title">@if(isset($tenant) && $tenant->name){{ $tenant->name }}@else<x-brand-name />@endif</span>

            <div class="top-bar-actions">
                @if(in_array($industry, ['gym-fitness', 'gym']))
                    @if(auth()->user()->hasPermission('gym.checkin.manage'))
                    <a href="{{ route('tenant.gym.checkin') }}" class="btn btn-sm" aria-label="Member Check-in" style="text-decoration:none;">
                        <i class="bi bi-qr-code-scan"></i>
                        <span class="nav-label">Check-in</span>
                    </a>
                    @elseif(auth()->user()->hasPermission('pos.sale.create'))
                    <a href="{{ route('tenant.pos.checkout', ['mode' => 'gym']) }}" class="btn btn-sm" aria-label="Gym Front Desk" style="text-decoration:none;">
                        <i class="bi bi-activity"></i>
                        <span class="nav-label">Gym Terminal</span>
                    </a>
                    @endif
                @elseif(in_array($industry, ['car-hire-fleet', 'fleet']))
                    @if(auth()->user()->hasPermission('fleet.booking.manage'))
                    <a href="{{ route('tenant.fleet.bookings.create') }}" class="btn btn-sm" aria-label="New Booking" style="text-decoration:none;">
                        <i class="bi bi-calendar-plus"></i>
                        <span class="nav-label">New Booking</span>
                    </a>
                    @elseif(auth()->user()->hasPermission('pos.sale.create'))
                    <a href="{{ route('tenant.pos.checkout', ['mode' => 'fleet']) }}" class="btn btn-sm" aria-label="Fleet Dispatch" style="text-decoration:none;">
                        <i class="bi bi-speedometer2"></i>
                        <span class="nav-label">Fleet Terminal</span>
                    </a>
                    @endif
                @elseif(in_array($industry, ['auto-garage', 'garage']))
                    @if(auth()->user()->hasPermission('garage.job.manage'))
                    <a href="{{ route('tenant.garage.jobs.create') }}" class="btn btn-sm" aria-label="New Job Card" style="text-decoration:none;">
                        <i class="bi bi-file-earmark-plus"></i>
                        <span class="nav-label">New Job</span>
                    </a>
                    @elseif(auth()->user()->hasPermission('pos.sale.create'))
                    <a href="{{ route('tenant.pos.checkout', ['mode' => 'garage']) }}" class="btn btn-sm" aria-label="Garage Terminal" style="text-decoration:none;">
                        <i class="bi bi-tools"></i>
                        <span class="nav-label">Garage Terminal</span>
                    </a>
                    @endif
                @elseif(in_array($industry, ['parcel-delivery', 'courier']))
                    @if(auth()->user()->hasPermission('parcel.receive'))
                    <a href="{{ route('tenant.parcels.create') }}" class="btn btn-sm" aria-label="Receive Parcel" style="text-decoration:none;">
                        <i class="bi bi-box-arrow-in-down"></i>
                        <span class="nav-label">Receive Parcel</span>
                    </a>
                    @elseif(auth()->user()->hasPermission('pos.sale.create'))
                    <a href="{{ route('tenant.pos.checkout', ['mode' => 'parcels']) }}" class="btn btn-sm" aria-label="Parcel Counter" style="text-decoration:none;">
                        <i class="bi bi-truck"></i>
                        <span class="nav-label">Parcel Desk</span>
                    </a>
                    @endif
                @elseif(in_array($industry, ['printing-branding', 'printing']))
                    @if(auth()->user()->hasPermission('print.job.create'))
                    <a href="{{ route('tenant.printing.jobs.create') }}" class="btn btn-sm" aria-label="New Print Job" style="text-decoration:none;">
                        <i class="bi bi-file-earmark-plus"></i>
                        <span class="nav-label">New Job</span>
                    </a>
                    @elseif(auth()->user()->hasPermission('pos.sale.create'))
                    <a href="{{ route('tenant.pos.checkout') }}" class="btn btn-sm" aria-label="New Sale" style="text-decoration:none;">
                        <i class="bi bi-cart3"></i>
                        <span class="nav-label">New Sale</span>
                    </a>
                    @endif
                @elseif(auth()->user()->hasPermission('pos.sale.create'))
                    <a href="{{ route('tenant.pos.checkout') }}"
                       class="btn btn-sm"
                       aria-label="Open POS Terminal"
                       style="text-decoration:none;">
                        <i class="bi bi-cart3"></i>
                        <span class="nav-label">New Sale</span>
                    </a>
                @endif

                <button type="button" id="theme-toggle" class="top-bar-btn" aria-label="Toggle light/dark mode" data-tooltip="Switch to dark mode">
                    <i class="bi bi-sun" id="theme-toggle-icon" style="font-size:17px;"></i>
                </button>

                @php
                    $tenantUnreadCount = auth()->user()->unreadNotifications()->count();
                @endphp
                <a href="{{ route('tenant.notifications.index') }}"
                   class="top-bar-btn notif-bell-btn {{ $tenantUnreadCount > 0 ? 'has-unread' : '' }}"
                   data-notif-bell
                   aria-label="Notifications"
                   data-tooltip="Notifications"
                   style="position:relative">
                    <i class="bi {{ $tenantUnreadCount > 0 ? 'bi-bell-fill' : 'bi-bell' }} notif-bell-icon" style="font-size:17px;"></i>
                    @if($tenantUnreadCount > 0)
                        <span class="notif-count-badge" aria-label="Unread notifications">{{ $tenantUnreadCount > 99 ? '99+' : $tenantUnreadCount }}</span>
                    @endif
                </a>

                @if(Route::has('tenant.logout'))
                <form method="post" action="{{ route('tenant.logout') }}" style="margin:0;">
                    @csrf
                    <button type="submit" class="btn-secondary btn btn-sm" aria-label="Sign out">
                        <i class="bi bi-box-arrow-right"></i>
                        <span class="nav-label">Sign out</span>
                    </button>
                </form>
                @endif
            </div>
        </div>
        @endauth

        {{-- Page body --}}
        <main class="page-body" id="main-content" tabindex="-1">

            {{-- Flash messages --}}
            @if(session('success'))
                <div class="alert alert-success" role="alert">
                    <i class="bi bi-check-circle-fill"></i>
                    {{ session('success') }}
                </div>
            @endif
            @if(session('error'))
                <div class="alert alert-danger" role="alert">
                    <i class="bi bi-x-circle-fill"></i>
                    {{ session('error') }}
                </div>
            @endif
            @if(session('warning'))
                <div class="alert alert-warning" role="alert">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    {{ session('warning') }}
                </div>
            @endif
            @if(session('info'))
                <div class="alert alert-info" role="alert">
                    <i class="bi bi-info-circle-fill"></i>
                    {{ session('info') }}
                </div>
            @endif
            @if($errors->any())
                <div class="alert alert-danger" role="alert">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <div>
                        <strong>Please fix the following errors:</strong>
                        <ul style="margin:6px 0 0; padding-left:16px;">
                            @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
                        </ul>
                    </div>
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</div>

@auth
    @include('partials.notification-popups', ['isPlatform' => false])
@endauth

@stack('scripts')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function () {
    'use strict';
    // ── Sidebar toggle ─────────────────────────────────────────
    const sidebar   = document.getElementById('sidebar');
    const toggle    = document.getElementById('sidebar-toggle');
    const hamburger = document.getElementById('sidebar-hamburger');
    const key       = 'ble_tenant_sidebar_collapsed';
    const scrollKey = 'ble_tenant_sidebar_scroll';

    function setSidebarCollapsed(collapsed) {
        if (!sidebar) return;
        if (collapsed) {
            sidebar.classList.add('collapsed');
            if (toggle) toggle.setAttribute('aria-expanded', 'false');
            if (hamburger) hamburger.setAttribute('aria-expanded', 'false');
        } else {
            sidebar.classList.remove('collapsed');
            if (toggle) toggle.setAttribute('aria-expanded', 'true');
            if (hamburger) hamburger.setAttribute('aria-expanded', 'true');
        }
        localStorage.setItem(key, collapsed ? '1' : '0');
    }

    if (sidebar) {
        const backdrop = document.createElement('div');
        backdrop.className = 'sidebar-backdrop';
        backdrop.setAttribute('aria-hidden', 'true');
        sidebar.parentNode.insertBefore(backdrop, sidebar.nextSibling);

        const drawerQuery = window.matchMedia('(max-width: 1023px)');

        function setMobileDrawer(open) {
            sidebar.classList.toggle('mobile-open', open);
            backdrop.classList.toggle('is-open', open);
            if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (hamburger) hamburger.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        if (localStorage.getItem(key) === '1' && !drawerQuery.matches) {
            setSidebarCollapsed(true);
        }

        // The sidebar is reconstructed on each page navigation. Restore its
        // position so users return to the same place in the navigation list.
        try {
            const savedScroll = sessionStorage.getItem(scrollKey);
            if (savedScroll !== null) sidebar.scrollTop = Number(savedScroll) || 0;
        } catch (_) {}

        function toggleSidebar() {
            if (drawerQuery.matches) {
                setMobileDrawer(!sidebar.classList.contains('mobile-open'));
                return;
            }
            setSidebarCollapsed(!sidebar.classList.contains('collapsed'));
        }

        if (toggle) toggle.addEventListener('click', toggleSidebar);
        if (hamburger) hamburger.addEventListener('click', toggleSidebar);
        backdrop.addEventListener('click', function () { setMobileDrawer(false); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && sidebar.classList.contains('mobile-open')) {
                setMobileDrawer(false);
            }
        });
        sidebar.querySelectorAll('.nav-link').forEach(function (link) {
            link.addEventListener('click', function () {
                try { sessionStorage.setItem(scrollKey, String(sidebar.scrollTop)); } catch (_) {}
                if (drawerQuery.matches) setMobileDrawer(false);
            });
        });
    }

    // ── Table horizontal scroll / slider auto-wrapper ──────────
    document.querySelectorAll('table').forEach(function (table) {
        const parent = table.parentElement;
        if (!parent.classList.contains('table-container') &&
            !parent.classList.contains('table-wrap') &&
            !parent.classList.contains('table-scroll') &&
            !parent.classList.contains('table-scroll-slider') &&
            !parent.classList.contains('overflow-x-auto')) {
            const wrapper = document.createElement('div');
            wrapper.className = 'table-container table-scroll-slider';
            parent.insertBefore(wrapper, table);
            wrapper.appendChild(table);
        } else {
            parent.classList.add('table-scroll-slider');
        }
    });
    document.querySelectorAll('.alert').forEach(function (el) {
        const dismissDelay = window.BleMotion?.duration('--delay-toast-dismiss') ?? 6000;
        const removeDelay = window.BleMotion?.duration('--dur-base') ?? 220;
        setTimeout(function () {
            el.classList.add('motion-closing');
            setTimeout(function () { el.remove(); }, removeDelay);
        }, dismissDelay);
    });
})();
</script>
</body>
</html>
