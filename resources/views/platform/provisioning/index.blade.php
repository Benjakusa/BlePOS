@extends('platform.layout')

@section('title', 'Tenant Provisioning Monitor')

@section('content')
<section class="panel" style="max-width: 100%;">
    <div style="margin-bottom: 20px;">
        <h2>Provisioning Engine Runs</h2>
        <p class="muted">These runs are generated when a platform admin registers a tenant. Each run stores 30 setup and verification checkpoints; failures remain visible and can be retried from the failed step. SangoPOS currently uses the app's configured shared database, so database checkpoints verify that connection and tenant-scoped schema.</p>
    </div>

    <table style="width: 100%; border-collapse: collapse; text-align: left;">
        <thead>
            <tr style="border-bottom: 2px solid #dce5df; color: #63736b;">
                <th style="padding: 10px 12px;">Run Identifier</th>
                <th style="padding: 10px 12px;">Tenant</th>
                <th style="padding: 10px 12px;">Progress</th>
                <th style="padding: 10px 12px;">Status</th>
                <th style="padding: 10px 12px;">Started</th>
                <th style="padding: 10px 12px;">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse($runs as $run)
                <tr style="border-bottom: 1px solid #eef2ef;">
                    <td style="padding: 12px;"><code>{{ $run->run_identifier }}</code></td>
                    <td style="padding: 12px; font-weight: 600;">
                        <a href="{{ route('platform.tenants.show', $run->tenant) }}">{{ $run->tenant->name }}</a>
                    </td>
                    <td style="padding: 12px;">{{ $run->status === 'completed' ? $run->total_steps : max(0, $run->current_step - 1) }} / {{ $run->total_steps }} steps</td>
                    <td style="padding: 12px;">
                        <span style="font-weight: 600; {{ $run->status === 'completed' ? 'color: var(--clr-green);' : ($run->status === 'failed' ? 'color: var(--clr-red);' : 'color: var(--clr-muted);') }}">
                            {{ ucfirst($run->status) }}
                        </span>
                    </td>
                    <td style="padding: 12px;">{{ $run->created_at->format('Y-m-d H:i') }}</td>
                    <td style="padding: 12px;">
                        <a href="{{ route('platform.provisioning.show', $run) }}">Inspect Steps</a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" style="padding: 30px; text-align: center; color: #63736b;">No provisioning runs recorded.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div style="margin-top: 20px;">
        {{ $runs->links() }}
    </div>
</section>
@endsection
