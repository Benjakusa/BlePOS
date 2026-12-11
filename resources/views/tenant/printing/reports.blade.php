@extends('tenant.layout')
@section('title', 'Printing Reports & Job Board')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Printing Reports &amp; Daily Job Board</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Daily board, revenue breakdown, job margins, material consumption, client statements, and aged jobs.</p>
    </div>
    <div style="display: flex; gap: 8px;">
        <button type="button" class="btn btn-secondary" onclick="window.print()">Print Job Board</button>
        <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Back to Jobs</a>
    </div>
</div>

<div style="display: flex; flex-wrap: wrap; gap: 16px; margin-bottom: 20px;">
    <div class="card" style="flex: 1 1 200px;">
        <div class="stat-label">Deposits Collected</div>
        <div class="stat-value">KES {{ number_format($revenue['deposits_minor'] / 100, 2) }}</div>
    </div>
    <div class="card" style="flex: 1 1 200px;">
        <div class="stat-label">Balance / Full Payments</div>
        <div class="stat-value">KES {{ number_format($revenue['finals_minor'] / 100, 2) }}</div>
    </div>
    <div class="card" style="flex: 1 1 200px;">
        <div class="stat-label">Refunds</div>
        <div class="stat-value">KES {{ number_format($revenue['refunds_minor'] / 100, 2) }}</div>
    </div>
</div>

<div class="card" style="margin-bottom:20px;">
    <h3 style="margin-top:0;">Staff Activity &amp; Production Contributions</h3>
    <div class="table-container">
        <table>
            <thead><tr><th>Staff member</th><th>Jobs handled</th><th>Recorded actions</th><th>Stages completed</th><th>Last activity</th></tr></thead>
            <tbody>
                @forelse($staffContributions as $contribution)
                    <tr>
                        <td>{{ $contribution['staff'] }}</td>
                        <td>{{ $contribution['jobs_touched'] }}</td>
                        <td>{{ $contribution['actions'] }}</td>
                        <td>{{ $contribution['stages_completed'] }}</td>
                        <td>{{ $contribution['latest_activity']?->format('Y-m-d H:i') ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" style="text-align:center;color:var(--clr-muted);">No staff activity recorded yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Daily Job Board (By Status)</h3>
    <div style="display: flex; flex-wrap: wrap; gap: 14px;">
        @forelse($board as $status => $group)
            <div class="card" style="flex: 1 1 240px; padding: 14px;">
                <div style="font-weight: 700; margin-bottom: 8px;">{{ ucwords(str_replace('_', ' ', $status)) }} ({{ $group->count() }})</div>
                @foreach($group as $j)
                    <div style="font-size: 12.5px; padding: 4px 0;">
                        <a href="{{ route('tenant.printing.jobs.show', $j) }}">{{ $j->job_number }}</a> — {{ $j->client?->name ?? $j->customer_name }}
                    </div>
                @endforeach
            </div>
        @empty
            <div style="color: var(--clr-muted); font-size: 13px;">No active jobs on the board.</div>
        @endforelse
    </div>
</div>

<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Job Margins</h3>
    <div class="table-container">
        <table>
            <thead><tr><th>Job #</th><th>Client</th><th>Quoted</th><th>Material Cost</th><th>Labour Cost</th><th>Margin</th></tr></thead>
            <tbody>
                @forelse($margins as $m)
                    <tr>
                        <td>{{ $m['job']->job_number }}</td>
                        <td>{{ $m['job']->client?->name ?? $m['job']->customer_name }}</td>
                        <td>KES {{ number_format($m['quoted_total_minor'] / 100, 2) }}</td>
                        <td>KES {{ number_format($m['material_cost_minor'] / 100, 2) }}</td>
                        <td>KES {{ number_format($m['labour_cost_minor'] / 100, 2) }}</td>
                        <td><strong>KES {{ number_format($m['margin_minor'] / 100, 2) }}</strong></td>
                    </tr>
                @empty
                    <tr><td colspan="6" style="text-align: center; color: var(--clr-muted);">No jobs yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card" style="margin-bottom: 20px;">
    <h3 style="margin-top: 0;">Material Consumption</h3>
    <div class="table-container">
        <table>
            <thead><tr><th>Inventory Item</th><th>Used</th><th>Wastage</th><th>Total Cost</th></tr></thead>
            <tbody>
                @forelse($consumption as $c)
                    <tr>
                        <td>{{ $c['product']?->name ?? 'Item' }}</td>
                        <td>{{ number_format($c['total_quantity_used'], 3) }} {{ $c['unit'] }}</td>
                        <td>{{ number_format($c['total_wastage'], 3) }} {{ $c['unit'] }}</td>
                        <td>KES {{ number_format($c['total_cost_minor'] / 100, 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" style="text-align: center; color: var(--clr-muted);">No material consumption recorded.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h3 style="margin-top: 0;">Aged Open Jobs (&gt; 7 days)</h3>
    <div class="table-container">
        <table>
            <thead><tr><th>Job #</th><th>Client</th><th>Status</th><th>Created</th><th>Balance Due</th></tr></thead>
            <tbody>
                @forelse($aged as $aj)
                    <tr>
                        <td><a href="{{ route('tenant.printing.jobs.show', $aj) }}">{{ $aj->job_number }}</a></td>
                        <td>{{ $aj->client?->name ?? $aj->customer_name }}</td>
                        <td>{{ $aj->status }}</td>
                        <td>{{ $aj->created_at?->format('Y-m-d') }}</td>
                        <td>KES {{ number_format($aj->balance_due / 100, 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" style="text-align: center; color: var(--clr-muted);">No aged open jobs.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
