@extends('platform.layout')

@section('title', 'Compliance & eTIMS Console')

@section('content')
<header>
    <div>
        <h1>Compliance & eTIMS Console</h1>
        <div class="muted">KRA eTIMS regulatory certification, shop fiscalization oversight, data protection requests, and legal policy versioning (Annex A, Part 9 & Part 15)</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="{{ route('platform.etims-settings.index') }}" class="btn">Platform eTIMS Account</a>
        <a href="{{ route('platform.compliance.dpa.index') }}" class="btn">Data Protection (DSAR)</a>
        <a href="{{ route('platform.compliance.legal.index') }}" class="btn secondary">Legal Documents</a>
    </div>
</header>

@if(session('notice'))
    <div class="notice" role="alert">{{ session('notice') }}</div>
@endif
@if(session('success'))
    <div class="notice" role="status">{{ session('success') }}</div>
@endif

<div style="background: transparent; border-radius: 8px; padding: 18px 22px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center; box-shadow: var(--shadow-sm);">
    <div>
        <div style="display: flex; align-items: center; gap: 10px;">
            <span style="font-weight: 700; font-size: 16px;">KRA eTIMS Platform Certification Status:</span>
            <span class="badge" style="background: transparent; color: {{ $metrics['etims_status'] === 'CERTIFIED' ? '#16A34A' : '#DC2626' }}; padding: 4px 10px; border-radius: 4px; font-weight: 700; box-shadow: var(--shadow-sm);">
                {{ $metrics['etims_status'] }}
            </span>
        </div>
        <div class="muted" style="font-size: 13px; margin-top: 6px;">
            {{ $metrics['etims_status'] === 'CERTIFIED'
                ? 'All internal checks have passed and KRA approval evidence for this SangoPOS product/version has been recorded.'
                : 'Regulatory placeholder active. This is an internal readiness tracker, not a KRA certification. SangoPOS submits through DigiTax; KRA sandbox vetting and approval evidence for the SangoPOS product/version are not recorded, so production certification remains blocked.' }}
        </div>
        <div class="muted" style="font-size:12px;margin-top:8px;">
            <a href="https://www.kra.go.ke/business/etims-electronic-tax-invoice-management-system/learn-about-etims/etims-system-to-system-integration" target="_blank" rel="noopener noreferrer">KRA system-to-system certification guidance</a>
            <span aria-hidden="true"> · </span>
            <a href="https://www.kra.go.ke/images/publications/List-of-Approved-eTIMS-3rd-party-integrators-as-at-26th-January-2026.pdf" target="_blank" rel="noopener noreferrer">KRA approved integrator list (26 Jan 2026)</a>
        </div>
    </div>
    <div style="text-align: right;">
        <span style="font-size: 20px; font-weight: bold;">{{ $metrics['cert_passed'] }} / {{ $metrics['cert_total'] }}</span>
        <div class="muted" style="font-size: 12px;">Readiness Checks Passed</div>
    </div>
</div>

@include('platform.etims-settings._form')

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 24px;">
    <div class="panel" style="padding: 16px;">
        <span class="muted" style="font-size: 13px; text-transform: uppercase;">Active Tenants</span>
        <div style="font-size: 20px; font-weight: bold; margin-top: 4px;">{{ $metrics['total_tenants'] }}</div>
        <div class="muted" style="font-size: 12px; margin-top: 4px;">Registered organizations</div>
    </div>
    <div class="panel" style="padding: 16px;">
        <span class="muted" style="font-size: 13px; text-transform: uppercase;">Monitored Shops</span>
        <div style="font-size: 20px; font-weight: bold; margin-top: 4px;">{{ $metrics['total_shops'] }}</div>
        <div class="muted" style="font-size: 12px; margin-top: 4px;">Branches and registers</div>
    </div>
    <div class="panel" style="padding: 16px;">
        <span class="muted" style="font-size: 13px; text-transform: uppercase;">Platform Invoices</span>
        <div style="font-size: 20px; font-weight: bold; margin-top: 4px;">{{ $metrics['total_invoices'] }}</div>
        <div class="muted" style="font-size: 12px; margin-top: 4px;">Sequential fiscal records</div>
    </div>
    <div class="panel" style="padding: 16px;">
        <span class="muted" style="font-size: 13px; text-transform: uppercase;">Pending DPA Requests</span>
        <div style="font-size: 20px; font-weight: bold; margin-top: 4px; color: {{ $metrics['dpa_overdue'] > 0 ? '#b91c1c' : 'var(--clr-green)' }};">
            {{ $metrics['dpa_pending'] }}
        </div>
        <div class="muted" style="font-size: 12px; margin-top: 4px;">{{ $metrics['dpa_overdue'] }} statutory overdue</div>
    </div>
</div>

<div class="panel" style="max-width: none; margin-bottom: 24px;">
    <h2 style="font-size: 18px; margin-top: 0;">KRA eTIMS Certification Checklist & Technical Audit</h2>
    <div class="muted" style="margin-bottom: 14px; font-size: 13px;">Internal engineering readiness and KRA evidence tracking. A passed internal check does not itself mean KRA has certified the software.</div>

    <table cellpadding="10" cellspacing="0" border="1" style="width: 100%; border-collapse: collapse; font-size: 13px;">
        <thead>
            <tr>
                <th>Component / Evaluation Item</th>
                <th>Stage</th>
                <th>Status</th>
                <th>Evidence / KRA Reference</th>
                <th>Technical Details</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            @foreach($certifications as $cert)
                <tr>
                    <td><strong>{{ $cert->component_name }}</strong></td>
                    <td><code>{{ $cert->certification_stage }}</code></td>
                    <td>
                        <span class="badge" style="background: transparent; color: {{ $cert->status === 'passed' ? '#16A34A' : ($cert->status === 'blocked' ? '#DC2626' : '#B45309') }}; padding: 3px 8px; border-radius: 4px; font-weight: 600; box-shadow: var(--shadow-sm);">
                            {{ strtoupper($cert->status) }}
                        </span>
                    </td>
                    <td><code>{{ $cert->kra_reference ?? 'Pending' }}</code></td>
                    <td>{{ $cert->details }}</td>
                    <td>
                        @if(auth('platform')->user()->hasPermission('platform.etims.manage'))
                        <details>
                            <summary style="cursor: pointer; color: #16A34A; font-weight: 600;">Update</summary>
                            <form method="POST" action="{{ route('platform.compliance.etims-cert.update', $cert) }}" style="margin-top: 8px; display: flex; flex-direction: column; gap: 6px;">
                                @csrf
                                <x-input type="select" name="status" :compact="true">
                                    <option value="passed" @selected($cert->status === 'passed')>Passed</option>
                                    <option value="pending" @selected($cert->status === 'pending')>Pending</option>
                                    <option value="blocked" @selected($cert->status === 'blocked')>Blocked</option>
                                    <option value="failed" @selected($cert->status === 'failed')>Failed</option>
                                </x-input>
                                <x-input name="kra_reference" label="Evidence / KRA Reference" :value="$cert->kra_reference" :compact="true" />
                                <x-input type="textarea" name="details" label="Details / Evidence Summary" :value="$cert->details" :rows="3" :compact="true" />
                                <button type="submit" class="btn" style="padding: 4px 8px; font-size: 11px;">Save Status</button>
                            </form>
                        </details>
                        @else
                            <span class="muted">View only</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
    <div class="panel" style="max-width: none;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
            <h2 style="font-size: 18px; margin: 0;">Recent Data Protection Requests (Kenya DPA)</h2>
            <a href="{{ route('platform.compliance.dpa.create') }}" class="btn" style="padding: 6px 10px; font-size: 13px;">+ Log Request</a>
        </div>
        <table cellpadding="8" cellspacing="0" border="1" style="width: 100%; border-collapse: collapse; font-size: 13px;">
            <thead>
                <tr>
                    <th>Request #</th>
                    <th>Subject</th>
                    <th>Type</th>
                    <th>Status</th>
                    <th>Due Date</th>
                </tr>
            </thead>
            <tbody>
                @forelse($recentDpa as $dpa)
                    <tr>
                        <td>
                            <a href="{{ route('platform.compliance.dpa.show', $dpa) }}">
                                <strong>{{ $dpa->request_number }}</strong>
                            </a>
                        </td>
                        <td>{{ $dpa->subject_name }}</td>
                        <td><code>{{ $dpa->request_type }}</code></td>
                        <td>
                            <span class="badge" style="background: transparent; color: {{ $dpa->status === 'completed' ? '#16A34A' : ($dpa->status === 'rejected' ? '#DC2626' : '#2563EB') }}; padding: 2px 6px; border-radius: 4px; box-shadow: var(--shadow-sm);">
                                {{ strtoupper($dpa->status) }}
                            </span>
                        </td>
                        <td>
                            <span style="color: {{ $dpa->isOverdue() ? '#b91c1c' : 'inherit' }}; font-weight: {{ $dpa->isOverdue() ? 'bold' : 'normal' }};">
                                {{ $dpa->due_date->format('M d, Y') }}
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="muted" style="text-align: center; padding: 16px;">No data protection requests logged.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="panel" style="max-width: none;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
            <h2 style="font-size: 18px; margin: 0;">Published Legal & Compliance Policies</h2>
            <a href="{{ route('platform.compliance.legal.create') }}" class="btn" style="padding: 6px 10px; font-size: 13px;">+ New Version</a>
        </div>
        <table cellpadding="8" cellspacing="0" border="1" style="width: 100%; border-collapse: collapse; font-size: 13px;">
            <thead>
                <tr>
                    <th>Policy Document</th>
                    <th>Version</th>
                    <th>Effective Date</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @foreach($legalDocuments as $doc)
                    <tr>
                        <td><strong>{{ $doc->title }}</strong></td>
                        <td>v{{ $doc->version }}</td>
                        <td>{{ $doc->effective_from->format('M d, Y') }}</td>
                        <td>
                            <a href="{{ route('platform.compliance.legal.show', $doc) }}" style="font-size: 12px;">View</a>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
