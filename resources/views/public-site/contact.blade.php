@extends('public-site.layout')
@section('title', 'Contact SangoPOS')
@section('content')
@include('public-site.partials.page-title', ['pageTitle' => 'Contact us'])
<main>
    <section class="contact-info-section"><div class="auto-container"><div class="title-box"><div class="title">GET IN TOUCH</div><h2>Get a SangoPOS introduction.</h2><div class="text">Tell us about your business and the workflows your team needs. Contact LAKENODE TECHNOLOGIES to discuss SangoPOS and find a setup that suits your operations.</div></div>
        <div class="row clearfix">
            <div class="info-column col-lg-4 col-md-6 col-sm-12"><div class="inner-column text-center"><div class="content"><div class="icon-box"><span class="flaticon-phone-call"></span></div><ul><li><strong>Phone</strong></li><li>@if(config('public_site.phone'))<a href="tel:{{ preg_replace('/[^+\d]/', '', config('public_site.phone')) }}">{{ config('public_site.phone') }}</a>@else Contact SangoPOS @endif</li></ul></div></div></div>
            <div class="info-column col-lg-4 col-md-6 col-sm-12"><div class="inner-column text-center"><div class="content"><div class="icon-box"><span class="flaticon-email-1"></span></div><ul><li><strong>E-Mail</strong></li><li>@if(config('public_site.email'))<a href="mailto:{{ config('public_site.email') }}">{{ config('public_site.email') }}</a>@else Email LAKENODE TECHNOLOGIES @endif</li></ul></div></div></div>
            <div class="info-column col-lg-4 col-md-6 col-sm-12"><div class="inner-column text-center"><div class="content"><div class="icon-box"><span class="flaticon-pin"></span></div><ul><li><strong>Address</strong></li><li>{{ config('public_site.location') ?: 'Contact us for location information' }}</li></ul></div></div></div>
        </div>
    </div></section>
    <section class="call-to-action-section" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-3.png') }}')"><div class="auto-container"><div class="row clearfix"><div class="heading-column col-lg-8 col-md-12 col-sm-12"><div class="inner-column"><h2>Already using SangoPOS?</h2></div></div><div class="button-column col-lg-4 col-md-12 col-sm-12"><div class="inner-column"><a href="{{ route('tenant.login') }}" class="theme-btn btn-style-two"><span class="txt">Sign in</span></a></div></div></div></div></section>
</main>
@endsection
