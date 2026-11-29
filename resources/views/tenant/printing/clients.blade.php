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

<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Add / Update Client</h3>
    <form method="POST" action="{{ route('tenant.printing.clients.store') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        @csrf
        <div style="flex: 1 1 200px;"><x-input type="text" name="name" label="Name" required /></div>
        <div style="flex: 1 1 180px;"><x-input type="tel" name="phone" label="Phone" placeholder="0712345678" required /></div>
        <div style="flex: 1 1 200px;"><x-input type="email" name="email" label="Email" /></div>
        <div style="flex: 1 1 180px;"><x-input type="text" name="company" label="Company" /></div>
        <div style="flex: 1 1 160px;"><x-input type="text" name="tax_pin" label="KRA PIN (B2B)" /></div>
        <button type="submit" class="btn btn-primary">Save Client</button>
    </form>
</div>

<div class="card">
    <form method="GET" action="{{ route('tenant.printing.clients') }}" style="display: flex; gap: 8px; margin-bottom: 14px;">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="Search name, phone, company..." style="flex: 1; padding: 8px 12px; border-radius: 8px;">
        <button type="submit" class="btn btn-secondary">Search</button>
    </form>
    <div class="table-container">
        <table>
            <thead><tr><th>Name</th><th>Phone</th><th>Company</th><th>KRA PIN</th><th>Email</th></tr></thead>
            <tbody>
                @forelse($clients as $c)
                    <tr>
                        <td><strong>{{ $c->name }}</strong></td>
                        <td>{{ $c->phone }}</td>
                        <td>{{ $c->company ?? '—' }}</td>
                        <td>{{ $c->tax_pin ?? '—' }}</td>
                        <td>{{ $c->email ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" style="text-align: center; color: var(--clr-muted);">No clients yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($clients->hasPages())
        <div style="margin-top: 12px;">{{ $clients->links() }}</div>
    @endif
</div>
@endsection
