<h1>New SangoPOS onboarding enquiry</h1>
<p><strong>Name:</strong> {{ $name }}</p>
<p><strong>Email:</strong> {{ $email }}</p>
<p><strong>Business:</strong> {{ $businessName ?: 'Not provided' }}</p>
<p><strong>Phone / WhatsApp:</strong> {{ $phone ?: 'Not provided' }}</p>
<p><strong>Industry:</strong> {{ config('public_site.industries.'.$industry, $industry) }}</p>
<p><strong>Business location:</strong> {{ $location }}</p>
<p><strong>Message:</strong></p>
<p>{!! nl2br(e($body)) !!}</p>
