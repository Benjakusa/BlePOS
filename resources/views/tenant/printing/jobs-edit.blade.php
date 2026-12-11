@extends('tenant.layout')
@section('title', 'Edit '.($job->job_number ?? 'Work Order'))
@section('content')
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px;">
    <div>
        <h1 class="page-title" style="margin: 0;">Edit {{ $job->job_number ?? '#'.$job->id }}</h1>
        <p style="font-size: 13px; color: var(--clr-muted); margin: 4px 0 0 0;">Update job details or line items. Prices are recomputed server-side from your active rate card.</p>
    </div>
    <a href="{{ route('tenant.printing.jobs.show', $job) }}" class="btn btn-secondary">Back to Job</a>
</div>

@if($errors->any())
    <div class="alert alert-danger">
        <ul style="margin: 0; padding-left: 18px;">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

@php
    $initialEditItems = old('items') ?? $job->items->map(function ($item): array {
        return [
            'item_type' => $item->item_type,
            'description' => $item->description,
            'quantity' => $item->quantity,
            'artwork_status' => $item->artwork_status ?? 'client_provided',
            'specs' => $item->specs ?? [],
        ];
    })->values()->all();
@endphp

<form id="print-intake-form" method="POST" action="{{ route('tenant.printing.jobs.update', $job) }}" style="display: flex; flex-direction: column; gap: 16px;">
    @csrf
    @method('PUT')
    <div class="card" style="display: flex; flex-wrap: wrap; gap: 16px;">
        <div style="flex: 1 1 100%; font-weight: 700; font-size: 15px;">1. Client &amp; Job Details</div>
        <div style="flex: 1 1 280px;">
            <x-input type="select" id="intake-client-id" name="client_id" label="Client" required>
                @foreach($clients as $c)
                    <option value="{{ $c->id }}" @selected((int) old('client_id', $job->client_id) === $c->id)>{{ $c->name }} ({{ $c->phone }})</option>
                @endforeach
            </x-input>
        </div>
        <div style="flex: 1 1 280px;"><x-input type="text" name="title" label="Work Order Title" value="{{ old('title', $job->title) }}" required /></div>
        <div style="flex: 1 1 220px;"><x-input type="datetime-local" id="intake-deadline" name="deadline_at" label="Deadline" value="{{ old('deadline_at', $job->deadline_at?->format('Y-m-d\TH:i')) }}" onchange="previewServerQuote()" /></div>
        <div style="flex: 1 1 140px; display: flex; align-items: center; padding-top: 8px;">
            <label style="display: inline-flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer;">
                <input type="checkbox" id="intake-rush" name="rush" value="1" @checked(old('rush', $job->rush)) onchange="previewServerQuote()">
                Rush Order
            </label>
        </div>
        <div style="flex: 1 1 100%;"><x-input type="textarea" name="notes" label="Notes" value="{{ old('notes', $job->notes) }}" /></div>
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
                Estimated Total: KES <span id="quote-total-preview">{{ number_format($job->quoted_total / 100, 2) }}</span>
            </div>
        </div>
        <div id="quote-preview-error" style="font-size: 13px; color: var(--clr-red); display: none;"></div>
    </div>

    <div style="display: flex; justify-content: flex-end; gap: 10px;">
        <a href="{{ route('tenant.printing.jobs.show', $job) }}" class="btn btn-secondary">Cancel</a>
        <button type="submit" class="btn btn-primary">Save Changes</button>
    </div>
</form>

@include('tenant.printing.partials.job-items-builder', ['initialItems' => $initialEditItems])
@endsection
