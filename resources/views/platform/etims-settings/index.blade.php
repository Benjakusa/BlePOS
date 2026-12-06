@extends('platform.layout')

@section('title', 'Platform eTIMS Account')

@section('content')
<div class="page-header">
    <div>
        <h1>Platform eTIMS Account</h1>
        <p>Connect the platform’s own DigiTax account. API endpoints are configured by the backend.</p>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

@include('platform.etims-settings._form')

<div class="card">
    <div class="card-body">
        <h2 style="margin-top: 0;">Tenant connection details</h2>
        <p>Each tenant keeps a separate DigiTax business ID and API key in its own <strong>Settings → eTIMS</strong> page. These platform credentials apply only to the platform business account.</p>
        <a href="{{ route('platform.compliance.index') }}" class="btn btn-outline-secondary">Open eTIMS certification checklist</a>
    </div>
</div>
@endsection
