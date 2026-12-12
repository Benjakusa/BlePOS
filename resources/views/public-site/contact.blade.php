@extends('public-site.layout')
@section('title', 'Contact sangoPOS')
@section('content')
@include('public-site.partials.page-title', ['pageTitle' => 'Contact us'])
@php($whatsappNumber = preg_replace('/\D+/', '', (string) config('public_site.whatsapp')))
@php($whatsappDisplayNumber = preg_replace('/^254/', '0', $whatsappNumber))
<main>
    <section class="contact-info-section"><div class="auto-container"><div class="title-box"><div class="title">GET IN TOUCH</div><h2>Get started with sangoPOS.</h2><div class="text">For onboarding, contact us by email or WhatsApp. Tell us about your business and we’ll help you find a setup that suits your operations.</div></div>
        <div class="row clearfix">
            <div class="info-column col-lg-4 col-md-6 col-sm-12"><div class="inner-column text-center"><div class="content"><div class="icon-box"><span class="flaticon-email-1"></span></div><ul><li><strong>Email</strong></li><li><a href="mailto:{{ config('public_site.email') }}">{{ config('public_site.email') }}</a></li></ul></div></div></div>
            <div class="info-column col-lg-4 col-md-6 col-sm-12"><div class="inner-column text-center"><div class="content"><div class="icon-box"><span class="flaticon-phone-call"></span></div><ul><li><strong>WhatsApp onboarding</strong></li><li><a href="https://wa.me/{{ $whatsappNumber }}?text={{ rawurlencode('Hello, I would like to learn about sangoPOS onboarding.') }}" target="_blank" rel="noopener noreferrer">{{ $whatsappDisplayNumber }} · Message us</a></li></ul></div></div></div>
            <div class="info-column col-lg-4 col-md-6 col-sm-12"><div class="inner-column text-center"><div class="content"><div class="icon-box"><span class="flaticon-pin"></span></div><ul><li><strong>Address</strong></li><li>{{ config('public_site.location') }}</li></ul></div></div></div>
        </div>
    </div></section>

    <section class="sango-contact-form-section"><div class="auto-container"><div class="sec-title centered"><div class="title">ONBOARDING</div><h2>Request onboarding</h2><div class="text">Tell us about your business and we’ll help you find the right sangoPOS setup.</div></div>
        <form id="sango-contact-form" class="sango-contact-form" action="{{ route('public.contact.submit') }}" method="post">
            <div class="sango-contact-honeypot" aria-hidden="true"><label for="contact-website">Leave this field empty</label><input id="contact-website" name="website" type="text" tabindex="-1" autocomplete="off"></div>
            <div class="row clearfix">
                <div class="col-lg-6 col-md-6 col-sm-12"><label for="contact-name">Your name</label><input id="contact-name" name="name" type="text" maxlength="120" autocomplete="name" required></div>
                <div class="col-lg-6 col-md-6 col-sm-12"><label for="contact-email">Email address</label><input id="contact-email" name="email" type="email" maxlength="254" autocomplete="email" required></div>
                <div class="col-lg-6 col-md-6 col-sm-12"><label for="contact-business">Business name <span>(optional)</span></label><input id="contact-business" name="business_name" type="text" maxlength="160" autocomplete="organization"></div>
                <div class="col-lg-6 col-md-6 col-sm-12"><label for="contact-phone">Phone or WhatsApp <span>(optional)</span></label><input id="contact-phone" name="phone" type="tel" maxlength="40" autocomplete="tel"></div>
                <div class="col-lg-6 col-md-6 col-sm-12"><label for="contact-industry">Industry</label><select id="contact-industry" name="industry" required><option value="" selected disabled>Select your industry</option>@foreach(config('public_site.industries', []) as $industryValue => $industryLabel)<option value="{{ $industryValue }}">{{ $industryLabel }}</option>@endforeach</select></div>
                <div class="col-lg-6 col-md-6 col-sm-12"><label for="contact-location">Business location</label><input id="contact-location" name="location" type="text" maxlength="160" autocomplete="address-level2" placeholder="City or town, country" required></div>
                <div class="col-12"><label for="contact-message">Tell us about your onboarding needs</label><textarea id="contact-message" name="message" rows="6" maxlength="4000" required></textarea></div>
                <div class="col-12"><p id="sango-contact-status" class="sango-contact-status" role="status" aria-live="polite"></p><button class="theme-btn btn-style-one" type="submit"><span class="txt">Request onboarding</span></button></div>
            </div>
        </form>
    </div></section>

    <section class="call-to-action-section" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-3.png') }}')"><div class="auto-container"><div class="row clearfix"><div class="heading-column col-lg-8 col-md-12 col-sm-12"><div class="inner-column"><h2>Already using sangoPOS?</h2></div></div><div class="button-column col-lg-4 col-md-12 col-sm-12"><div class="inner-column"><a href="{{ route('public.sign-in') }}" class="theme-btn btn-style-two"><span class="txt">Sign in</span></a></div></div></div></div></section>
</main>
@push('scripts')
<script>
(() => {
    const form = document.getElementById('sango-contact-form');
    const status = document.getElementById('sango-contact-status');
    if (!form || !status) return;
    const button = form.querySelector('button[type="submit"]');
    const originalLabel = button?.textContent.trim() || 'Send Message';
    let sending = false;
    let sent = false;

    form.addEventListener('input', () => {
        if (!sent) return;
        sent = false;
        if (button) {
            button.disabled = false;
            button.textContent = originalLabel;
        }
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (sending || sent) return;
        sending = true;
        button.disabled = true;
        button.textContent = 'Sending your message…';
        status.textContent = 'Sending your message…';

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(Object.fromEntries(new FormData(form))),
            });
            const result = await response.json();
            if (!response.ok) {
                status.textContent = result.message || Object.values(result.errors || {}).flat()[0] || 'We could not send your message. Please try email or WhatsApp.';
                button.disabled = false;
                button.textContent = 'Try Again';
                return;
            }
            status.textContent = result.message;
            button.textContent = '✓ Sent Successfully';
            sent = true;
            form.reset();
        } catch (error) {
            status.textContent = 'We could not send your message. Please try email or WhatsApp.';
            button.disabled = false;
            button.textContent = 'Try Again';
        } finally {
            sending = false;
        }
    });
})();
</script>
@endpush
@endsection
