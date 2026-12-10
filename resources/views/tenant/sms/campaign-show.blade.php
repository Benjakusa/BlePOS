@extends('tenant.layout')

@section('title', $campaign->name)

@section('content')
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;"><div><h1 style="margin:0;font-size:24px;">{{ $campaign->name }}</h1><p style="margin:6px 0 0;color:#64748b;">{{ ucfirst($campaign->purpose) }} · {{ ucfirst(str_replace('_',' ',$campaign->status)) }} · {{ $campaign->recipient_count }} recipient(s) · {{ $campaign->estimated_segments }} estimated segment(s)</p></div><a class="btn btn-secondary" href="{{ route('tenant.sms.index') }}">Back to SMS</a></div>
<section class="panel" style="padding:18px;margin-bottom:14px;"><h2 style="font-size:16px;margin:0 0 8px;">Message</h2><p style="white-space:pre-wrap;margin:0;">{{ $campaign->body }}</p></section>
<section class="panel" style="padding:18px;"><div style="overflow:auto;"><table class="table"><thead><tr><th>Recipient</th><th>Phone</th><th>Status</th><th>Segments</th><th>Twilio SID</th><th>Error</th></tr></thead><tbody>@foreach($campaign->recipients as $recipient)<tr><td>{{ $recipient->recipient_name ?: '—' }}</td><td>{{ $recipient->phone_e164 }}</td><td>{{ ucfirst(str_replace('_',' ',$recipient->status)) }}</td><td>{{ $recipient->segments }}</td><td>{{ $recipient->twilio_message_sid ?: '—' }}</td><td>{{ $recipient->error_code ?: '—' }}</td></tr>@endforeach</tbody></table></div></section>
@endsection
