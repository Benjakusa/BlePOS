@extends('tenant.layout')
@section('title', 'Printing & Branding')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Printing &amp; Branding</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Work-order intake, server-side rate card pricing, production tracking, M-Pesa deposits, and eTIMS.</p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('tenant.printing.jobs.create') }}" class="btn btn-primary">New Work Order</a>
        <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">All Jobs</a>
    </div>
</div>

<div style="display: flex; flex-wrap: wrap; gap: 16px; margin-bottom: 24px;">
    <div class="stat-card" style="flex: 1 1 200px;">
        <div class="stat-body">
            <div class="stat-label">Total Jobs</div>
            <div class="stat-value">{{ $totalJobs }}</div>
        </div>
    </div>
    <div class="stat-card" style="flex: 1 1 200px;">
        <div class="stat-body">
            <div class="stat-label">In Production</div>
            <div class="stat-value">{{ $inProduction }}</div>
        </div>
    </div>
    <div class="stat-card" style="flex: 1 1 200px;">
        <div class="stat-body">
            <div class="stat-label">Ready for Pickup</div>
            <div class="stat-value">{{ $readyForCollection }}</div>
        </div>
    </div>
    <div class="stat-card" style="flex: 1 1 200px;">
        <div class="stat-body">
            <div class="stat-label">Overdue</div>
            <div class="stat-value" style="color: {{ $overdueJobs > 0 ? 'var(--clr-red)' : 'inherit' }};">{{ $overdueJobs }}</div>
        </div>
    </div>
</div>

<div class="card" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: center;">
    <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Work Orders</a>
    <a href="{{ route('tenant.printing.jobs.create') }}" class="btn btn-primary">New Work Order</a>
    <a href="{{ route('tenant.printing.clients') }}" class="btn btn-secondary">Clients</a>
    <a href="{{ route('tenant.printing.pricing-rules') }}" class="btn btn-secondary">Rate Card</a>
    <a href="{{ route('tenant.printing.reports') }}" class="btn btn-secondary">Reports &amp; Job Board</a>
    <a href="{{ route('tenant.inventory.index') }}" class="btn btn-secondary">Inventory &amp; Materials ({{ $lowStockMaterials }} low)</a>
</div>
@endsection
