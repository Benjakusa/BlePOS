@extends('tenant.layout')

@section('title', 'Audit & Issues')

@section('content')
<div class="page-header" style="display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap;margin-bottom:20px;">
    <div>
        <h1 class="page-title">Audit &amp; Issues</h1>
        <p class="muted" style="margin-top:4px;">Review each flagged record and take the suggested action.</p>
    </div>
    <form method="GET" style="display:flex;gap:8px;align-items:flex-end;">
        <x-input type="select" name="status" label="Status">
            <option value="">All issues</option>
            @foreach(['open' => 'Open', 'investigating' => 'Under investigation', 'resolved' => 'Resolved'] as $key => $label)
                <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
            @endforeach
        </x-input>
        <button class="btn btn-secondary" type="submit">Filter</button>
    </form>
</div>

@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
<div class="card" style="padding:0;overflow:hidden;">
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Issue</th><th>Branch</th><th>Severity</th><th>Status</th><th>Last detected</th><th></th></tr></thead>
            <tbody>
                @forelse($issues as $issue)
                    <tr>
                        <td><strong>{{ $issueSummaries[$issue->id]['title'] }}</strong><div class="muted" style="max-width:600px;margin-top:4px;">{{ $issueSummaries[$issue->id]['summary'] }}</div></td>
                        <td>{{ $issue->shop_id ? ($issue->shop?->name ?? 'Branch #'.$issue->shop_id) : 'All branches' }}</td>
                        <td><span class="badge {{ $issue->severity === 'critical' ? 'badge-danger' : 'badge-warning' }}">{{ ucfirst($issue->severity) }}</span></td>
                        <td>{{ ucfirst(str_replace('_', ' ', $issue->status)) }}</td>
                        <td>{{ $issue->last_detected_at?->format('d M Y, H:i') }}</td>
                        <td><a class="btn btn-secondary btn-sm" href="{{ $issueActions[$issue->id]['url'] }}">{{ $issueActions[$issue->id]['label'] }}</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" style="text-align:center;padding:32px;">No audit issues match this filter.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div style="padding:16px;">{{ $issues->links() }}</div>
</div>
<p class="muted" style="margin-top:14px;">Repeated checks update the same finding instead of creating duplicate flags.</p>
@endsection
