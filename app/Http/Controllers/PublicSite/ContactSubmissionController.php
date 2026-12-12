<?php

namespace App\Http\Controllers\PublicSite;

use App\Http\Controllers\Controller;
use App\Mail\PublicContactMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

class ContactSubmissionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        if ($request->filled('website')) {
            return response()->json(['message' => 'Thanks for contacting SangoPOS.']);
        }

        $submission = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'business_name' => ['nullable', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'industry' => ['required', 'string', Rule::in(array_keys(config('public_site.industries', [])))],
            'location' => ['required', 'string', 'max:160'],
            'message' => ['required', 'string', 'max:4000'],
        ]);

        $recipient = config('public_site.onboarding_recipient', 'sales@sangopos.co.ke');
        if (! is_string($recipient) || $recipient === '') {
            return response()->json(['message' => 'The contact form is temporarily unavailable. Please email sales@sangopos.co.ke.'], 503);
        }

        try {
            Mail::to($recipient)->send(new PublicContactMail(
                name: $submission['name'],
                email: $submission['email'],
                businessName: $submission['business_name'] ?? null,
                phone: $submission['phone'] ?? null,
                industry: $submission['industry'],
                location: $submission['location'],
                body: $submission['message'],
            ));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'We could not send your message right now. Please email sales@sangopos.co.ke or contact us on WhatsApp.'], 503);
        }

        return response()->json(['message' => 'Thanks for contacting SangoPOS. We will get back to you soon.']);
    }
}
