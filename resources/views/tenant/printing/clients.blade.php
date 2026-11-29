@extends('tenant.layout')
@section('title', 'Printing Clients')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Printing Clients</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Normalized client directory with phone deduplication (2547XXXXXXXX).</p>
    </div>
    <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Back to Jobs</a>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

<div class="card" style="margin-bottom: 16px;">
    <h3 style="margin-top: 0; font-size: 16px;">Add / Update Client</h3>
    <form method="POST" action="{{ route('tenant.printing.clients.store') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        @csrf
        <div style="flex: 1 1 180px;"><x-input type="text" name="name" label="Name" required /></div>
        <div style="flex: 1 1 160px;"><x-input type="tel" name="phone" label="Phone" placeholder="0712345678" required /></div>
        <div style="flex: 1 1 180px;"><x-input type="email" name="email" label="Email" /></div>
        <div style="flex: 1 1 160px;"><x-input type="text" name="company" label="Company" /></div>
        <div style="flex: 1 1 140px;"><x-input type="text" name="tax_pin" label="KRA PIN (B2B)" /></div>
        <button type="submit" class="btn btn-primary">Save Client</button>
    </form>
</div>

<div class="card" style="margin-bottom: 16px;">
    <form method="GET" action="{{ route('tenant.printing.clients') }}" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="Search name, phone, company..." style="flex: 1 1 220px; padding: 8px 12px; border-radius: 8px;">
        <button type="submit" class="btn btn-secondary">Search</button>
    </form>
</div>

<div style="display: flex; flex-wrap: wrap; gap: 12px;">
    @forelse($clients as $c)
        <div class="card" style="flex: 1 1 260px; padding: 14px; display: flex; flex-direction: column; gap: 6px; font-size: 13px;">
            <div style="font-weight: 700; font-size: 15px;">{{ $c->name }}</div>
            <div style="color: var(--clr-muted);">{{ $c->phone }}</div>
            @if($c->company)<div>Company: {{ $c->company }}</div>@endif
            @if($c->tax_pin)<div>KRA PIN: {{ $c->tax_pin }}</div>@endif
            @if($c->email)<div>{{ $c->email }}</div>@endif
        </div>
    @empty
        <div class="card" style="flex: 1 1 100%; text-align: center; color: var(--clr-muted);">No clients yet.</div>
    @endforelse
</div>

@if($clients->hasPages())
    <div class="card" style="margin-top: 12px;">{{ $clients->links() }}</div>
@endif
@endsection
