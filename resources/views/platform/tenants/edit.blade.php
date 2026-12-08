@extends('platform.layout')

@section('title', 'Edit '.$tenant->name)

@section('content')
<section class="panel" style="max-width: 900px;">
    <h2>Edit Tenant</h2>
    <p class="muted">Update tenant onboarding details and owner access. Setting a new owner password will require them to change it when they next sign in.</p>

    <form method="post" action="{{ route('platform.tenants.update', $tenant) }}" class="form" style="max-width:100%;">
        @csrf
        @method('PUT')

        <h3>Business details</h3>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
            <x-input type="text" name="name" label="Legal Business Name" :value="old('name', $tenant->name)" required />
            <x-input type="text" name="trading_name" label="Trading Name" :value="old('trading_name', $tenant->trading_name)" />
            <x-input type="text" name="code" label="Tenant Number" :value="old('code', $tenant->code)" maxlength="32" required />
            <x-input type="text" name="slug" label="Tenant Slug" :value="old('slug', $tenant->slug)" maxlength="64" required />
            <x-input type="text" name="kra_pin" label="KRA PIN" :value="old('kra_pin', $tenant->kra_pin)" />
            <x-input type="text" name="registration_number" label="Registration Number" :value="old('registration_number', $tenant->registration_number)" />
            <x-input type="text" name="business_type" label="Business Type" :value="old('business_type', $tenant->business_type)" required />
            @php
                $selectedIndustry = old('industry', $tenant->industry);
                $industrySlugs = isset($industries) ? $industries->pluck('slug')->all() : [];
            @endphp
            @if(isset($industries) && $industries->isNotEmpty())
                <x-input type="select" name="industry" label="Industry" required>
                    @foreach($industries as $ind)
                        <option value="{{ $ind->slug }}" @selected($selectedIndustry === $ind->slug)>{{ $ind->name }}</option>
                    @endforeach
                    @if($selectedIndustry && ! in_array($selectedIndustry, $industrySlugs, true))
                        <option value="{{ $selectedIndustry }}" selected>{{ ucfirst(str_replace(['_', '-'], ' ', $selectedIndustry)) }}</option>
                    @endif
                </x-input>
            @else
                <x-input type="text" name="industry" label="Industry" :value="$selectedIndustry" required />
            @endif
        </div>

        @if($tenant->shops->isNotEmpty())
            <h3 style="margin-top:22px;">Branches &amp; Shops</h3>
            <div style="display:grid;gap:10px;">
                @foreach($tenant->shops as $shop)
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
                        <x-input type="text" name="shops[{{ $shop->id }}][name]" label="Branch Name" :value="old('shops.'.$shop->id.'.name', $shop->name)" required />
                        <x-input type="text" name="shops[{{ $shop->id }}][code]" label="Shop Code" :value="old('shops.'.$shop->id.'.code', $shop->code)" maxlength="32" required />
                    </div>
                @endforeach
            </div>
        @endif

        <h3 style="margin-top:22px;">Owner account</h3>
        @unless($owner)
            <p class="field-error">No owner account matches this tenant’s registered owner email. Tenant contact details can still be changed.</p>
        @endunless
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
            <x-input type="text" name="owner_name" label="Owner Full Name" :value="old('owner_name', $tenant->owner_name)" required />
            <x-input type="email" name="owner_email" label="Owner Email" :value="old('owner_email', $tenant->owner_email)" required />
            <x-input type="tel" name="owner_phone" label="Owner Phone" :value="old('owner_phone', $tenant->owner_phone)" />
            <x-input type="password" name="password" label="Set a New Owner Password (Optional)" autocomplete="new-password" />
            <x-input type="password" name="password_confirmation" label="Confirm New Password" autocomplete="new-password" />
        </div>
        <p class="muted" style="margin-top:0;">Leave both password fields blank to keep the current password. A new password must have at least 12 characters with uppercase, lowercase, a number, and a symbol.</p>

        <h3 style="margin-top:22px;">Location and regional settings</h3>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
            <x-input type="text" name="country" label="Country Code" :value="old('country', $tenant->country)" maxlength="3" required />
            <x-input type="text" name="county" label="County" :value="old('county', $tenant->county)" />
            <x-input type="text" name="city" label="City" :value="old('city', $tenant->city)" />
            <x-input type="text" name="currency" label="Currency Code" :value="old('currency', $tenant->currency)" maxlength="3" required />
            <x-input type="text" name="timezone" label="Time Zone" :value="old('timezone', $tenant->timezone)" required />
            <x-input type="text" name="domain" label="Primary Tenant Domain" :value="old('domain', $tenant->primaryDomain()?->domain)" required />
        </div>
        <x-input type="textarea" name="address" label="Business Address" :value="old('address', $tenant->address)" maxlength="2000" />

        <div style="display:flex;gap:10px;margin-top:18px;">
            <button type="submit" class="btn btn-primary">Save Tenant Changes</button>
            <a href="{{ route('platform.tenants.show', $tenant) }}" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</section>
@endsection
