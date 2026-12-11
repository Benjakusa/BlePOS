@extends('tenant.layout')
@section('title', 'New Print Work Order')
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">New Print Work Order</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Prices are computed strictly server-side from your active rate card.</p>
    </div>
    <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Back to Jobs</a>
</div>

@if($errors->any())
    <div class="alert alert-danger">
        <ul style="margin: 0; padding-left: 18px;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

<form id="print-intake-form" method="POST" action="{{ route('tenant.printing.jobs.store') }}" style="display: flex; flex-direction: column; gap: 16px;">
    @csrf
    <div class="card" style="display: flex; flex-wrap: wrap; gap: 16px;">
        <div style="flex: 1 1 100%; font-weight: 700; font-size: 15px;">1. Client &amp; Job Details</div>
        <div style="flex: 1 1 280px;">
            <x-input type="select" id="intake-client-id" name="client_id" label="Existing Client (or leave blank for new)" onchange="toggleNewClient()">
                <option value="">— Create New Client Inline —</option>
                @foreach($clients as $c)
                    <option value="{{ $c->id }}" @selected(old('client_id') == $c->id)>{{ $c->name }} ({{ $c->phone }})</option>
                @endforeach
            </x-input>
        </div>
        <div id="new-client-fields" style="flex: 2 1 420px; display: flex; flex-wrap: wrap; gap: 12px;">
            <div style="flex: 1 1 180px;"><x-input type="text" name="client_name" label="Client Name" value="{{ old('client_name') }}" /></div>
            <div style="flex: 1 1 160px;"><x-input type="tel" name="client_phone" label="Client Phone (07...)" value="{{ old('client_phone') }}" /></div>
            <div style="flex: 1 1 160px;"><x-input type="text" name="client_company" label="Company (Optional)" value="{{ old('client_company') }}" /></div>
        </div>
        <div style="flex: 1 1 280px;"><x-input type="text" name="title" label="Work Order Title" value="{{ old('title') }}" required /></div>
        <div style="flex: 1 1 220px;"><x-input type="datetime-local" id="intake-deadline" name="deadline_at" label="Deadline" value="{{ old('deadline_at') }}" onchange="previewServerQuote()" /></div>
        <div style="flex: 1 1 140px; display: flex; align-items: center; padding-top: 8px;">
            <label style="display: inline-flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer;">
                <input type="checkbox" id="intake-rush" name="rush" value="1" @checked(old('rush')) onchange="previewServerQuote()">
                Rush Order
            </label>
        </div>
        <div style="flex: 1 1 100%;"><x-input type="textarea" name="notes" label="Notes" value="{{ old('notes') }}" /></div>
    </div>

    <div class="card" style="display: flex; flex-direction: column; gap: 14px;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
            <div style="font-weight: 700; font-size: 15px;">2. Line Items &amp; Specifications</div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="addPrintItem()">+ Add Item</button>
        </div>
        <div id="items-container" style="display: flex; flex-direction: column; gap: 14px;"></div>

        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; padding-top: 10px;">
            <button type="button" id="refresh-print-quote" class="btn btn-secondary" onclick="previewServerQuote(true)">Refresh Server Quote</button>
            <div style="font-size: 18px; font-weight: 700; color: var(--clr-green);">
                Estimated Total: KES <span id="quote-total-preview">0.00</span>
            </div>
        </div>
        <div id="quote-preview-error" style="font-size: 13px; color: var(--clr-red); display: none;"></div>
    </div>

    <div style="display: flex; justify-content: flex-end; gap: 10px;">
        <a href="{{ route('tenant.printing.jobs') }}" class="btn btn-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary">Create Work Order</button>
    </div>
</form>

<script>
function toggleNewClient() {
    const sel = document.getElementById('intake-client-id');
    const wrap = document.getElementById('new-client-fields');
    if (sel && wrap) wrap.style.display = sel.value ? 'none' : 'flex';
}
toggleNewClient();
</script>
@include('tenant.printing.partials.job-items-builder', ['initialItems' => old('items', [])])
@endsection
