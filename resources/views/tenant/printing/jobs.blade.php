@extends('tenant.layout')
@section('title', 'Print Work Orders')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Print Work Orders</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Filter by status, client, date range, or overdue deadlines.</p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('tenant.pos.sales') }}" class="btn btn-secondary">Sales History</a>
        <a href="{{ route('tenant.printing.reports') }}" class="btn btn-secondary">Reports</a>
        <a href="{{ route('tenant.printing.jobs.create') }}" class="btn btn-primary">New Work Order</a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

<div class="card" style="margin-bottom: 16px;">
    <form method="GET" action="{{ route('tenant.printing.jobs') }}" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end;">
        <div style="flex: 1 1 150px;">
            <x-input type="select" name="status" label="Status">
                <option value="">All Statuses</option>
                @foreach($statuses as $st)
                    <option value="{{ $st }}" @selected(request('status') === $st)>{{ ucwords(str_replace('_', ' ', $st)) }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 170px;">
            <x-input type="select" name="client_id" label="Client">
                <option value="">All Clients</option>
                @foreach($clients as $c)
                    <option value="{{ $c->id }}" @selected((int) request('client_id') === $c->id)>{{ $c->name }}</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 130px;"><x-input type="date" name="date_from" label="From" value="{{ request('date_from') }}" /></div>
        <div style="flex: 1 1 130px;"><x-input type="date" name="date_to" label="To" value="{{ request('date_to') }}" /></div>
        <div style="display: flex; align-items: center; gap: 6px; padding-bottom: 6px;">
            <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer;">
                <input type="checkbox" name="overdue" value="1" @checked(request()->boolean('overdue'))> Overdue
            </label>
        </div>
        <div style="display: flex; gap: 8px;">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Reset</a>
        </div>
    </form>
</div>

@php
    $canEditPrintJob = auth()->user()?->isTenantOwner() || auth()->user()?->hasRole('owner') || auth()->user()?->hasPermission('users.manage') || auth()->user()?->hasPermission('print.job.edit');
    $canDeletePrintJob = auth()->user()?->isTenantOwner() || auth()->user()?->hasRole('owner') || auth()->user()?->hasPermission('users.manage') || auth()->user()?->hasPermission('print.job.delete');
@endphp

<div style="display: flex; flex-wrap: wrap; gap: 14px;">
    @forelse($jobs as $job)
        <div class="card" style="flex: 1 1 310px; display: flex; flex-direction: column; justify-content: space-between; gap: 12px; padding: 16px;">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px;">
                <div>
                    <div style="font-weight: 700; font-size: 15px;">{{ $job->job_number ?? '#'.$job->id }} — {{ $job->title }}</div>
                    <div style="font-size: 12.5px; color: var(--clr-muted);">{{ $job->client?->name ?? $job->customer_name }}</div>
                </div>
                <div style="display: flex; gap: 4px; flex-wrap: wrap;">
                    @if($job->rush)<span class="badge badge-danger">RUSH</span>@endif
                    <span class="badge">{{ ucwords(str_replace('_', ' ', $job->status)) }}</span>
                    @if($job->current_production_stage)<span class="badge">Stage: {{ ucwords(str_replace('_', ' ', $job->current_production_stage)) }}</span>@endif
                </div>
            </div>

            <div style="display: flex; flex-wrap: wrap; gap: 10px 16px; font-size: 12.5px;">
                <div style="flex: 1 1 80px;">
                    <div style="color: var(--clr-muted); font-size: 11px;">Quoted</div>
                    <strong>KES {{ number_format($job->quoted_total / 100, 2) }}</strong>
                </div>
                <div style="flex: 1 1 80px;">
                    <div style="color: var(--clr-muted); font-size: 11px;">Paid</div>
                    <strong>KES {{ number_format(($job->deposit_paid + $job->final_paid) / 100, 2) }}</strong>
                </div>
                <div style="flex: 1 1 80px;">
                    <div style="color: var(--clr-muted); font-size: 11px;">Balance</div>
                    <strong style="color: {{ $job->balance_due > 0 ? 'var(--clr-red)' : 'var(--clr-green)' }};">KES {{ number_format($job->balance_due / 100, 2) }}</strong>
                </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 12px; color: var(--clr-muted);">
                <span>Due: {{ $job->deadline_at ? $job->deadline_at->format('Y-m-d H:i') : '—' }}
                    @if($job->current_production_stage) &middot; Handler: {{ $job->statusHistory->last()?->changer?->name ?? '—' }} @endif
                </span>
                <div style="display: flex; gap: 6px; align-items: center; flex-wrap: wrap;">
                    @if($canEditPrintJob)
                        <a href="{{ route('tenant.printing.jobs.edit', $job) }}" class="btn btn-sm btn-secondary">Edit</a>
                    @endif
                    @if($canDeletePrintJob)
                        <form method="POST" action="{{ route('tenant.printing.jobs.destroy', $job) }}" onsubmit="return confirm('Delete print job {{ $job->job_number ?? '#'.$job->id }}?');" style="display:inline;">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                        </form>
                    @endif
                    <a href="{{ route('tenant.printing.jobs.show', $job) }}" class="btn btn-sm btn-primary">Open &amp; Pay</a>
                </div>
            </div>
        </div>
    @empty
        <div class="card" style="flex: 1 1 100%; text-align: center; color: var(--clr-muted);">No print work orders found.</div>
    @endforelse
</div>

@if($jobs->hasPages())
    <div class="card" style="margin-top: 14px;">{{ $jobs->links() }}</div>
@endif

@if(isset($completedJobs) && $completedJobs->isNotEmpty())
    <div style="margin-top: 28px;">
        <h2 style="font-size: 16px; font-weight: 700; margin: 0 0 12px 0; color: var(--clr-muted);">
            Collected &amp; Completed ({{ $completedJobs->count() }})
        </h2>
        <div class="card">
            <div class="table-container">
                <table>
                    <thead>
                        <tr>
                            <th>Job #</th>
                            <th>Title</th>
                            <th>Client</th>
                            <th>Status</th>
                            <th>Paid</th>
                            <th>Collected / Completed</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($completedJobs as $job)
                            <tr>
                                <td><strong>{{ $job->job_number ?? '#'.$job->id }}</strong></td>
                                <td>{{ $job->title }}</td>
                                <td>{{ $job->client?->name ?? $job->customer_name }}</td>
                                <td><span class="badge badge-success">{{ ucwords(str_replace('_', ' ', $job->status)) }}</span></td>
                                <td>KES {{ number_format(($job->deposit_paid + $job->final_paid) / 100, 2) }}</td>
                                <td>{{ ($job->completed_at ?? $job->collected_at)?->format('Y-m-d H:i') ?? '—' }}</td>
                                <td style="display: flex; gap: 6px; align-items: center;">
                                    @if($canEditPrintJob)
                                        <a href="{{ route('tenant.printing.jobs.edit', $job) }}" class="btn btn-sm btn-secondary">Edit</a>
                                    @endif
                                    @if($canDeletePrintJob)
                                        <form method="POST" action="{{ route('tenant.printing.jobs.destroy', $job) }}" onsubmit="return confirm('Delete print job {{ $job->job_number ?? '#'.$job->id }}?');" style="display:inline;">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                        </form>
                                    @endif
                                    <a href="{{ route('tenant.printing.jobs.show', $job) }}" class="btn btn-sm btn-secondary">View</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif
@endsection
