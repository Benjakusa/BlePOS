@extends('tenant.layout')
@section('title', 'Print Work Orders')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Print Work Orders</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Filter by status, client, date range, or overdue deadlines.</p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('tenant.printing.reports') }}" class="btn btn-secondary">Reports</a>
        <a href="{{ route('tenant.printing.jobs.create') }}" class="btn btn-primary">New Work Order</a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

<div class="card" style="margin-bottom: 16px;">
    <form method="GET" action="{{ route('tenant.printing.jobs') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        <div style="flex: 1 1 160px;">
            <x-input type="select" name="status" label="Status">
                <option value="">All Statuses</option>
                @foreach($statuses as $st)
                    <option value="{{ $st }}" @selected(request('status') === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 180px;">
            <x-input type="select" name="client_id" label="Client">
                <option value="">All Clients</option>
                @foreach($clients as $c)
                    <option value="{{ $c->id }}" @selected((int) request('client_id') === $c->id)>{{ $c->name }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 140px;">
            <x-input type="date" name="date_from" label="From" value="{{ request('date_from') }}" />
        </div>
        <div style="flex: 1 1 140px;">
            <x-input type="date" name="date_to" label="To" value="{{ request('date_to') }}" />
        </div>
        <div style="display: flex; align-items: center; gap: 8px; padding-bottom: 6px;">
            <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer;">
                <input type="checkbox" name="overdue" value="1" @checked(request()->boolean('overdue'))>
                Overdue only
            </label>
        </div>
        <div style="display: flex; gap: 8px;">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Reset</a>
        </div>
    </form>
</div>

<div class="card">
    <div class="table-container">
        <table>
            <thead>
                <tr>
                    <th>Job #</th>
                    <th>Client</th>
                    <th>Title</th>
                    <th>Status</th>
                    <th>Quoted</th>
                    <th>Paid</th>
                    <th>Balance</th>
                    <th>Deadline</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($jobs as $job)
                    <tr>
                        <td><strong>{{ $job->job_number ?? '#'.$job->id }}</strong> @if($job->rush)<span class="badge badge-danger">RUSH</span>@endif</td>
                        <td>{{ $job->client?->name ?? $job->customer_name }}</td>
                        <td>{{ $job->title }}</td>
                        <td><span class="badge">{{ ucwords(str_replace('_', ' ', $job->status)) }}</span></td>
                        <td>KES {{ number_format($job->quoted_total / 100, 2) }}</td>
                        <td>KES {{ number_format(($job->deposit_paid + $job->final_paid) / 100, 2) }}</td>
                        <td>KES {{ number_format($job->balance_due / 100, 2) }}</td>
                        <td>{{ $job->deadline_at ? $job->deadline_at->format('Y-m-d H:i') : '—' }}</td>
                        <td><a href="{{ route('tenant.printing.jobs.show', $job) }}" class="btn btn-sm btn-secondary">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="9" style="text-align: center; color: var(--clr-muted);">No print work orders found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($jobs->hasPages())
        <div style="margin-top: 12px;">{{ $jobs->links() }}</div>
    @endif
</div>
@endsection
