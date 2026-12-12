<div class="card" style="margin-bottom: 20px;">
    <div class="card-body">
        <h2 style="margin-top: 0;">Platform DigiTax eTIMS account</h2>
        <p>Connect the platform’s own business account. The backend supplies the DigiTax API endpoints from its server configuration; enter only the platform business credentials here.</p>

        @if($errors->any())
            <div class="notice" role="alert" style="margin-bottom: 16px;">{{ $errors->first() }}</div>
        @endif

        @if(auth('platform')->user()->hasPermission('platform.integrations.etims.manage'))
        <form id="platform-etims-settings" method="POST" action="{{ route('platform.etims-settings.update') }}">
            @csrf
            @method('PUT')
            <label style="display:flex;align-items:center;gap:10px;font-weight:600;margin-bottom:20px;">
                <input type="checkbox" id="platform-etims-enabled" name="etims_enabled" value="1" @checked(old('etims_enabled', $settings?->etims_enabled ?? false))>
                Enable the platform eTIMS account
            </label>

            <div id="platform-etims-fields" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;">
                <label>KRA PIN
                    <input class="form-control" name="kra_pin" value="{{ old('kra_pin', $settings?->kra_pin) }}" placeholder="P000000000A" required>
                </label>
                <label>DigiTax business ID / serial number
                    <input class="form-control" name="digitax_business_id" value="{{ old('digitax_business_id', $settings?->digitax_business_id) }}" required>
                    <small style="color:#64748b;">DigiTax provides this business ID during onboarding.</small>
                </label>
                <label>Branch ID
                    <input class="form-control" name="branch_id" value="{{ old('branch_id', $settings?->branch_id ?: '00') }}" required>
                </label>
                <label>Environment
                    <select class="form-control" name="mode" required>
                        <option value="sandbox" @selected(old('mode', $settings?->mode ?? 'sandbox') === 'sandbox')>Sandbox</option>
                        <option value="production" @selected(old('mode', $settings?->mode) === 'production')>Production</option>
                    </select>
                </label>
                <label style="grid-column:1/-1;">DigiTax API key
                    <input class="form-control" name="api_key" type="password" autocomplete="new-password" placeholder="{{ $hasApiKey ? 'Saved securely — enter a new key only to rotate it' : 'Paste the platform API key' }}">
                    <small style="color:#64748b;">Encrypted at rest. The saved key is never shown again.</small>
                </label>
            </div>

            <p class="muted" style="margin-top:14px;font-size:13px;">Platform invoice fiscalization remains subject to the KRA certification checklist below. Saving credentials does not mark sangoPOS as KRA-certified.</p>
            <div id="platform-etims-verify-result" role="status" style="margin-top:14px;font-size:13px;"></div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:18px;">
                <button type="button" id="platform-etims-verify" class="btn">Verify DigiTax connection</button>
                <button type="submit" id="platform-etims-save" class="btn btn-primary">Save platform credentials</button>
            </div>
        </form>

        <hr style="margin:24px 0;border:0;border-top:1px solid #e2e8f0;">
        <h3 style="font-size:15px;margin:0 0 8px;">Onboarding</h3>
        <ol style="font-size:13px;color:#475569;line-height:1.7;padding-left:20px;">
            <li>Register the platform business with <a href="https://digitax.tech" target="_blank" rel="noopener noreferrer">DigiTax</a> and complete KRA onboarding.</li>
            <li>Get the platform business ID and API key from DigiTax.</li>
            <li>Enter the KRA PIN, branch ID, and environment; verify the account, then save.</li>
        </ol>
        @else
            <p>Platform eTIMS account: <strong>{{ $settings?->etims_enabled ? 'Enabled' : 'Not configured' }}</strong></p>
            @if($settings?->verified_at)
                <p class="muted">Connection last verified {{ $settings->verified_at->format('Y-m-d H:i') }}.</p>
            @endif
            <p class="muted">You need the platform eTIMS integration permission to manage these credentials.</p>
        @endif
    </div>
</div>

@if(auth('platform')->user()->hasPermission('platform.integrations.etims.manage'))
<script>
(() => {
    const form = document.getElementById('platform-etims-settings');
    if (!form) return;
    const enabled = document.getElementById('platform-etims-enabled');
    const fields = document.getElementById('platform-etims-fields');
    const verifyButton = document.getElementById('platform-etims-verify');
    const saveButton = document.getElementById('platform-etims-save');
    const result = document.getElementById('platform-etims-verify-result');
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
    form.querySelectorAll('#platform-etims-fields input, #platform-etims-fields select').forEach(input => input.addEventListener('input', () => {
        verified = false;
        if (verifyButton.dataset.actionState !== 'loading') window.ActionButtonStates?.reset(verifyButton);
        sync();
    }));
    verifyButton.addEventListener('click', async () => {
        window.ActionButtonStates?.start(verifyButton, 'Verifying connection…');
        result.textContent = 'Verifying with DigiTax…';
        result.style.color = '#64748b';
        saveButton.disabled = true;
        const data = Object.fromEntries(new FormData(form).entries());
        try {
            const response = await fetch(@json(route('platform.etims-settings.verify')), {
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
@endif
