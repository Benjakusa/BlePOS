@extends('tenant.layout')

@section('title', 'Review Audit Issue')

@section('content')
<div style="margin-bottom:14px;"><a href="{{ route('tenant.audit-issues.index') }}" class="muted">&larr; Audit &amp; Issues</a></div>
@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
@if($errors->any())<div class="alert alert-danger"><strong>Please review:</strong><ul style="margin:8px 0 0 18px;">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

<div class="card" style="margin-bottom:16px;">
    <div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;">
        <div><span class="badge {{ $issue->severity === 'critical' ? 'badge-danger' : 'badge-warning' }}">{{ ucfirst($issue->severity) }}</span> <span class="badge">{{ ucfirst(str_replace('_', ' ', $issue->status)) }}</span>
            <h1 class="page-title" style="margin-top:12px;">{{ $presentation['title'] }}</h1>
            <p style="margin-top:8px;">{{ $presentation['summary'] }}</p>
            <p class="muted" style="margin-top:8px;">First detected {{ $issue->first_detected_at?->format('d M Y, H:i') }} · Last checked {{ $issue->last_detected_at?->format('d M Y, H:i') }}</p>
        </div>
        <div style="min-width:190px;">
            <a class="btn btn-primary" href="{{ $action['url'] }}">{{ $action['label'] }}</a>
            <p class="muted" style="margin-top:8px;max-width:300px;">{{ $action['guidance'] }}</p>
            <div class="muted">Rule: {{ $issue->rule_key }}<br>Issue #{{ $issue->id }}</div>
        </div>
    </div>
</div>

<div class="grid-cards" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));align-items:start;">
    <section class="card">
        <h2 class="section-title">Related records</h2>
        <details style="margin-top:10px;">
            <summary class="muted" style="cursor:pointer;">Show technical evidence</summary>
        <dl style="display:grid;grid-template-columns:1fr auto;gap:10px;margin-top:12px;">
            @foreach($issue->evidence ?? [] as $key => $value)
                @if(!is_array($value))
                    <dt class="muted">{{ ucwords(str_replace('_', ' ', $key)) }}</dt>
                    <dd style="margin:0;text-align:right;">
                        @if($key === 'product_id' && auth()->user()->hasPermission('inventory.view'))
                            <a href="{{ route('tenant.inventory.index', ['product_id' => $value, 'shop_id' => $issue->shop_id]) }}">Product #{{ $value }}</a>
                        @elseif($key === 'latest_movement_id' && auth()->user()->hasPermission('inventory.view'))
                            <a href="{{ route('tenant.inventory.movements', ['product_id' => $issue->subject_type === \App\Models\Product::class ? $issue->subject_id : null, 'shop_id' => $issue->shop_id]) }}">Movement #{{ $value }}</a>
                        @elseif($key === 'sale_id' && auth()->user()->hasPermission('pos.sales.view'))
                            <a href="{{ route('tenant.pos.receipt', $value) }}">Sale #{{ $value }}</a>
                        @elseif($key === 'shift_id' && auth()->user()->hasPermission('shifts.view'))
                            <a href="{{ route('tenant.shifts.show', $value) }}">Shift {{ $issue->evidence['shift_number'] ?? '#'.$value }}</a>
                        @elseif($key === 'last_actor_user_id' && $value && auth()->user()->hasPermission('users.manage'))
                            <a href="{{ route('tenant.activity.employee', $value) }}">User #{{ $value }}</a>
                        @else
                            {{ is_scalar($value) ? $value : json_encode($value) }}
                        @endif
                    </dd>
                @endif
            @endforeach
        </dl>
        </details>
    </section>

    <section class="card" id="resolution">
        <h2 class="section-title">{{ in_array($issue->rule_key, ['inventory.quantity_mismatch','inventory.missing_stock_row'], true) ? 'Investigation and correction' : 'Investigation and resolution' }}</h2>
        @if(in_array($issue->rule_key, ['inventory.quantity_mismatch','inventory.missing_stock_row'], true))
            @php
                $stockEvidence = $issue->evidence ?? [];
                $unitLabel = $relatedProduct?->baseUnit?->code ?? $relatedProduct?->unit_of_measure ?? 'units';
            @endphp
            <p class="muted" style="margin-top:8px;">{{ $relatedProduct?->name ?? 'Product #'.($stockEvidence['product_id'] ?? $issue->subject_id) }}@if($relatedProduct?->sku) · SKU {{ $relatedProduct->sku }}@endif · Branch #{{ $issue->shop_id }}</p>
            @if(auth()->user()->hasPermission('inventory.view'))
                <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:8px;">
                    <a href="{{ route('tenant.inventory.index', ['product_id' => $stockEvidence['product_id'] ?? $issue->subject_id, 'shop_id' => $issue->shop_id]) }}">Open this product in inventory</a>
                    <a href="#movement-history">Review movement history</a>
                </div>
            @endif
        @endif

        @if($proposal)
            <div class="alert alert-warning" style="margin-top:16px;">
                Proposed physical count: <strong>{{ number_format((float)($proposal->details['actual_quantity'] ?? 0), 4) }} {{ $unitLabel }}</strong>
            </div>
            @if(auth()->user()->hasPermission('inventory.adjust'))
                <form method="POST" action="{{ route('tenant.audit-issues.correction.approve', $issue) }}" onsubmit="return confirm('Apply this physical count?');">
                    @csrf<input type="hidden" name="version" value="{{ $issue->version }}">
                    <button class="btn btn-primary" type="submit">Apply verified count</button>
                </form>
            @else
                <p class="muted">A tenant administrator with inventory adjustment permission can apply this count.</p>
            @endif
        @elseif(in_array($issue->rule_key, ['inventory.quantity_mismatch','inventory.missing_stock_row'], true) && in_array($issue->status, ['open','investigating'], true) && auth()->user()->hasPermission('inventory.adjust'))
            <form method="POST" action="{{ route('tenant.audit-issues.correction.apply', $issue) }}" style="margin-top:18px;" onsubmit="return confirm('Apply this physical count?');">
                @csrf<input type="hidden" name="version" value="{{ $issue->version }}">
                <x-input type="number" id="verified-physical-count" name="actual_quantity" label="Physical count ({{ $unitLabel }})" min="0" step="0.0001" value="{{ old('actual_quantity') }}" required />
                <button class="btn btn-primary" type="submit">Confirm count</button>
            </form>
        @elseif($relatedShift && in_array($issue->status, ['open','investigating'], true))
            <div class="card" style="padding:12px;margin-top:10px;">
                <strong>Shift {{ $relatedShift->shift_number }} · {{ $relatedShift->shop?->name }}</strong>
                <div style="display:flex;gap:18px;flex-wrap:wrap;margin-top:8px;">
                    <span>Expected: KES {{ number_format((float)$relatedShift->expected_cash, 2) }}</span>
                    <span>Counted: KES {{ number_format((float)$relatedShift->actual_cash, 2) }}</span>
                    <strong>Variance: KES {{ number_format((float)$relatedShift->variance, 2) }}</strong>
                    @if(auth()->user()->hasPermission('shifts.view'))<a href="{{ route('tenant.shifts.z-report', $relatedShift) }}">Open Z report</a>@endif
                </div>
            </div>
            <div class="alert alert-info" style="margin-top:10px;">Cash discrepancies do not have an automatic correction. Review the shift count and record how the difference was investigated. If it has been reconciled outside the system, include the reference and outcome in your resolution note.</div>
            @if($issue->status === 'open')
                <form method="POST" action="{{ route('tenant.audit-issues.investigate', $issue) }}" style="margin-top:12px;">
                    @csrf
                    <x-input type="textarea" name="note" label="Investigation note" required rows="3" placeholder="Review the shift and Z report. Describe the cash count and checks performed." />
                    <button class="btn btn-secondary" type="submit">Start cash review</button>
                </form>
            @else
                <form method="POST" action="{{ route('tenant.audit-issues.resolve', $issue) }}" style="margin-top:12px;">
                    @csrf<input type="hidden" name="version" value="{{ $issue->version }}">
                    <x-input type="textarea" name="note" label="Resolution and reconciliation reference" required rows="3" placeholder="Record the outcome, who handled the shortage, and any external reference." />
                    <button class="btn btn-primary" type="submit">Record review and resolve finding</button>
                </form>
            @endif
        @elseif($issue->status === 'open' || $issue->status === 'investigating')
            <form method="POST" action="{{ route('tenant.audit-issues.investigate', $issue) }}" style="margin-top:12px;">
                @csrf
                <x-input type="textarea" name="note" label="Investigation note" required rows="3" placeholder="What did you check? Include the records reviewed and any correction reference." />
                <button class="btn btn-secondary" type="submit">{{ $issue->status === 'open' ? 'Start investigation' : 'Save investigation note' }}</button>
            </form>
            @if($issue->status === 'investigating')
                <form method="POST" action="{{ route('tenant.audit-issues.resolve', $issue) }}" style="margin-top:12px;">
                    @csrf<input type="hidden" name="version" value="{{ $issue->version }}">
                    <x-input type="textarea" name="note" label="Resolution note" required rows="2" placeholder="Explain what was resolved and include any related record reference." />
                    <button class="btn btn-primary" type="submit">Mark finding resolved</button>
                </form>
            @endif
        @elseif(!in_array($issue->status, ['open','investigating'], true))
            <p class="muted" style="margin-top:12px;">This issue is resolved. Its resolution can be reviewed in the history below.</p>
        @endif
    </section>
</div>

@if($relatedShift)
<section class="card" style="margin-top:16px;">
    <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap;">
        <div>
            <h2 class="section-title">Related cash shift: {{ $relatedShift->shift_number }}</h2>
            <p class="muted" style="margin-top:6px;">{{ $relatedShift->shop?->name }} · {{ $relatedShift->register?->name }} · Cashier: {{ $relatedShift->user?->name ?? 'Former user' }} · Closed {{ $relatedShift->closed_at?->format('d M Y, H:i') }}</p>
        </div>
        @if(auth()->user()->hasPermission('shifts.view'))
            <a class="btn btn-secondary btn-sm" href="{{ route('tenant.shifts.z-report', $relatedShift) }}">Open shift Z report</a>
        @endif
    </div>
    <div class="grid-cards" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-top:14px;">
        <div><span class="muted">Expected cash</span><div><strong>KES {{ number_format((float)$relatedShift->expected_cash, 2) }}</strong></div></div>
        <div><span class="muted">Counted cash</span><div><strong>KES {{ number_format((float)$relatedShift->actual_cash, 2) }}</strong></div></div>
        <div><span class="muted">Variance</span><div><strong>KES {{ number_format((float)$relatedShift->variance, 2) }}</strong></div></div>
    </div>
    @if($relatedShift->closing_notes)<p style="margin-top:12px;"><strong>Closing notes:</strong> {{ $relatedShift->closing_notes }}</p>@endif
    <p class="alert alert-info" style="margin-top:12px;">This flag records the difference for investigation. It does not create a journal entry or change cash records.</p>
</section>
@endif

@if($movementHistory->isNotEmpty())
<section class="card" id="movement-history" style="margin-top:16px;">
    <h2 class="section-title">Affected product movement history</h2>
    <p class="muted" style="margin:6px 0 12px;">Branch #{{ $issue->shop_id }} · Product #{{ $issue->subject_id ?? ($issue->evidence['product_id'] ?? '—') }} · Most recent 100 movements</p>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Date</th><th>Type</th><th>Quantity</th><th>Balance before</th><th>Balance after</th><th>Reference / reason</th><th>User</th></tr></thead>
            <tbody>
                @foreach($movementHistory as $movement)
                <tr>
                    <td>{{ $movement->created_at?->format('d M Y, H:i:s') }}</td>
                    <td>{{ ucwords(str_replace('_', ' ', $movement->type)) }}</td>
                    <td>{{ number_format((float)$movement->quantity, 4) }}</td>
                    <td>{{ number_format((float)$movement->balance_before, 4) }}</td>
                    <td>{{ number_format((float)$movement->balance_after, 4) }}</td>
                    <td>{{ $movement->reason ?: ($movement->reference_type ? $movement->reference_type.' #'.$movement->reference_id : '—') }}</td>
                    <td>{{ $movement->user?->name ?? 'System / former user' }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endif

<section class="card" style="margin-top:16px;">
    <h2 class="section-title">Issue history</h2>
    <div style="margin-top:12px;">
        @forelse($issue->events as $event)
            <div style="padding:12px 0;border-bottom:1px solid var(--border-color,#e5e7eb);">
                <strong>{{ ucwords(str_replace('_',' ',$event->event_name)) }}</strong>
                <span class="muted"> · {{ $event->created_at?->format('d M Y, H:i') }} @if($event->actor_user_id) · {{ $event->actor?->name ?? 'Former user #'.$event->actor_user_id }} @endif</span>
                @if($event->note)<p style="margin:5px 0 0;">{{ $event->note }}</p>@endif
                @if($event->details && $event->event_name === 'resolved')
                    <p class="muted" style="margin:5px 0 0;">Previous quantity: {{ $event->details['previous_quantity'] ?? '—' }} · Corrected quantity: {{ $event->details['corrected_quantity'] ?? '—' }} · Verified ledger: {{ $event->details['verified_ledger'] ?? '—' }}</p>
                    @if(!empty($event->details['stock_movement_ids']))<p class="muted" style="margin:5px 0 0;">Related movement IDs: {{ implode(', ', $event->details['stock_movement_ids']) }}</p>@endif
                @endif
            </div>
        @empty
            <p class="muted">No history is available.</p>
        @endforelse
    </div>
</section>
@endsection
