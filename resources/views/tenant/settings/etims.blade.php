@extends('tenant.layout')

@section('title', 'eTIMS Settings')

@section('content')
<div class="page-header" style="margin-bottom: 20px;">
    <h1 style="font-size: 22px; font-weight: 600; margin: 0; color: #0f172a;">DigiTax eTIMS</h1>
    <p style="font-size: 13px; color: #64748b; margin: 4px 0 0;">Connect {{ $tenant->name }} to Kenya Revenue Authority eTIMS through DigiTax.</p>
</div>

@if(session('success'))
    <div class="panel" style="margin-bottom: 16px; color: #166534;">{{ session('success') }}</div>
@endif
@if($errors->any())
    <div class="panel" style="margin-bottom: 16px; color: #b91c1c;">{{ $errors->first() }}</div>
@endif

<div class="panel" style="max-width: 850px;">
    <form id="etims-settings" method="POST" action="{{ route('tenant.settings.etims.update') }}">
        @csrf
        @method('PUT')
        <label style="display:flex;align-items:center;gap:10px;font-weight:600;margin-bottom:20px;">
            <input type="checkbox" id="etims-enabled" name="etims_enabled" value="1" @checked(old('etims_enabled', $tenant->etims_enabled))>
            Enable eTIMS fiscalization for new completed sales
        </label>

        <div id="etims-fields" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;">
            <label>KRA PIN
                <input class="form-control" name="kra_pin" value="{{ old('kra_pin', $tenant->kra_pin) }}" placeholder="P000000000A" required>
            </label>
            <label>DigiTax business ID / serial number
                <input class="form-control" name="digitax_business_id" value="{{ old('digitax_business_id', $tenant->etims_digitax_business_id) }}" required>
                <small style="color:#64748b;">DigiTax provides this ID in your onboarding email. It is a business identifier, not a hardware serial number.</small>
            </label>
            <label>Branch ID
                <input class="form-control" name="branch_id" value="{{ old('branch_id', $tenant->etims_branch_id ?: '00') }}" required>
            </label>
            <label>Environment
                <select class="form-control" name="mode" required>
                    <option value="sandbox" @selected(old('mode', $tenant->etims_mode) === 'sandbox')>Sandbox</option>
                    <option value="production" @selected(old('mode', $tenant->etims_mode) === 'production')>Production</option>
                </select>
            </label>
            <label style="grid-column:1/-1;">DigiTax API key
                <input class="form-control" name="api_key" type="password" autocomplete="new-password" placeholder="{{ $hasApiKey ? 'Saved securely — enter a new key only to rotate it' : 'Paste API key' }}">
                <small style="color:#64748b;">Stored encrypted. The saved key is never shown again.</small>
            </label>
        </div>

        <div id="verify-result" role="status" style="margin-top:14px;font-size:13px;"></div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:18px;">
            <button type="button" id="verify-etims" class="btn">Verify DigiTax connection</button>
            <button type="submit" id="save-etims" class="btn" @disabled($tenant->etims_enabled)>Save settings</button>
        </div>
    </form>

    <hr style="margin:24px 0;border:0;border-top:1px solid #e2e8f0;">
    <h2 style="font-size:15px;margin:0 0 8px;">Onboarding</h2>
    <ol style="font-size:13px;color:#475569;line-height:1.7;padding-left:20px;">
        <li>Register at <a href="https://digitax.tech" target="_blank" rel="noopener">DigiTax</a>, create your organization and business, and follow the onboarding email instructions.</li>
        <li>Complete the eTIMS form and KRA onboarding, then get the business ID / serial number and API key from the DigiTax dashboard.</li>
        <li>Enter your business details, choose Sandbox or Production, verify the connection, then save.</li>
        <li>Configure the tax type and item classification for each product in its catalog record.</li>
    </ol>
    <p style="font-size:12px;color:#64748b;">DigiTax business IDs are issued during onboarding; no physical device is needed. DigiTax pricing is commercial; contact info@namiri.tech for current pricing.</p>
    <p style="font-size:12px;color:#64748b;margin-bottom:0;">Completed POS sales are queued for fiscalization so checkout can finish while DigiTax processes the invoice. A DigiTax receipt number and QR link appear here when available.</p>
</div>

<script>
(() => {
    const form = document.getElementById('etims-settings');
    const enabled = document.getElementById('etims-enabled');
    const fields = document.getElementById('etims-fields');
    const verifyButton = document.getElementById('verify-etims');
    const saveButton = document.getElementById('save-etims');
    const result = document.getElementById('verify-result');
    let verified = false;

    const sync = () => {
        fields.style.opacity = enabled.checked ? '1' : '.55';
        fields.querySelectorAll('input,select').forEach(input => input.disabled = !enabled.checked);
        verifyButton.disabled = !enabled.checked || verifyButton.dataset.actionState === 'loading';
        saveButton.disabled = enabled.checked && !verified;
    };
    enabled.addEventListener('change', () => {
        verified = false;
        if (verifyButton.dataset.actionState !== 'loading') window.ActionButtonStates?.reset(verifyButton);
        result.textContent = '';
        sync();
    });
    form.querySelectorAll('input,select').forEach(input => input.addEventListener('input', () => {
        if (input.name !== 'etims_enabled') verified = false;
        if (verifyButton.dataset.actionState !== 'loading') window.ActionButtonStates?.reset(verifyButton);
        sync();
    }));
    verifyButton.addEventListener('click', async () => {
        window.ActionButtonStates?.start(verifyButton, 'Verifying connection…');
        result.textContent = 'Verifying with DigiTax…';
        saveButton.disabled = true;
        const data = Object.fromEntries(new FormData(form).entries());
        try {
            const response = await fetch(@json(route('tenant.settings.etims.verify')), {
                method: 'POST',
                headers: {'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':form.querySelector('[name="_token"]').value},
                body: JSON.stringify(data),
            });
            const body = await response.json();
            verified = response.ok && body.success === true;
            if (verified) window.ActionButtonStates?.success(verifyButton, 'Connection Verified', false);
            else window.ActionButtonStates?.failure(verifyButton, 'Try Again');
            result.style.color = verified ? '#166534' : '#b91c1c';
            result.textContent = body.message || (verified ? 'Connection verified.' : 'Could not verify the connection.');
        } catch (error) {
            verified = false;
            window.ActionButtonStates?.failure(verifyButton, 'Try Again');
            result.style.color = '#b91c1c';
            result.textContent = 'DigiTax could not be reached. Check the connection and try again.';
        }
        sync();
    });
    sync();
})();
</script>
@endsection
