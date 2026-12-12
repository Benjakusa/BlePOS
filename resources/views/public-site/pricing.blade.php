@extends('public-site.layout')

@section('title', 'Pricing | sangoPOS')

@push('head')
<style nonce="{{ request()->attributes->get('csp_nonce') }}">
    .pricing-hero .auto-container { text-align: center; }
    .pricing-hero h1 { color: #fff; letter-spacing: .02em; }
    .pricing-hero h1 span { color: #61d6c4; }
    .pricing-hero .page-breadcrumb { justify-content: center; }
    .pricing-section { padding: 78px 0 88px; background: #fff; }
    .pricing-heading { max-width: 720px; margin: 0 auto 42px; text-align: center; }
    .pricing-heading .eyebrow { color: #078f86; font-size: 13px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
    .pricing-heading h2 { margin: 10px 0 12px; color: #142943; font-size: clamp(30px, 4vw, 42px); font-weight: 800; }
    .pricing-heading h2 span { color: #078f86; }
    .pricing-heading p { color: #62748a; font-size: 16px; }
    .pricing-grid { display: flex; flex-wrap: wrap; align-items: stretch; }
    .pricing-card-col { display: flex; margin-bottom: 24px; }
    .pricing-card { display: flex; width: 100%; flex-direction: column; align-items: stretch; padding: 34px 30px 30px; border: 0; border-radius: 16px; background: #fff; box-shadow: 0 12px 30px rgba(20, 41, 67, .16); text-align: left; transition: transform .2s ease, box-shadow .2s ease; }
    .pricing-card:hover { transform: translateY(-5px); box-shadow: 0 20px 46px rgba(20, 41, 67, .13); }
    .pricing-card h3 { display: flex; align-items: center; gap: 12px; margin: 0 0 16px; color: #142943; font-size: 23px; font-weight: 800; }
    .pricing-plan-icon { display: inline-flex; width: 34px; height: 34px; flex: 0 0 34px; align-items: center; justify-content: center; color: #007f73; font-size: 23px; }
    .pricing-plan-icon.growth { color: #1769d2; }
    .pricing-plan-icon.enterprise { color: #c25c00; }
    .pricing-card-description { min-height: 48px; margin-bottom: 20px; color: #34465c; font-size: 14px; }
    .pricing-price { margin: 0 0 4px; color: #087f78; font-size: 30px; font-weight: 800; line-height: 1.25; }
    .pricing-price-note { margin: 0 0 14px; color: #34465c; font-size: 13px; }
    .pricing-billing { min-height: 22px; margin: 0 0 20px; color: #263b52; font-size: 14px; }
    .pricing-card h4 { margin: 0 0 14px; color: #142943; font-size: 15px; font-weight: 800; }
    .pricing-features { display: flex; width: 100%; flex-direction: column; gap: 11px; margin: 0 0 22px; padding: 0; list-style: none; }
    .pricing-features li { display: flex; align-items: center; justify-content: flex-start; gap: 10px; color: #263b52; font-size: 14px; text-align: left; }
    .pricing-feature-icon { display: inline-flex; width: 21px; height: 21px; flex: 0 0 21px; align-items: center; justify-content: center; background: transparent; color: #007f45; font-size: 17px; font-weight: 900; }
    .pricing-capacity { margin: auto 0 22px; color: #34465c; font-size: 13px; }
    .pricing-card .theme-btn { display: block; width: fit-content; margin: auto auto 0; border-radius: 8px; }
    .pricing-empty { padding: 32px; border: 0; border-radius: 16px; background: #fff; box-shadow: 0 12px 30px rgba(20, 41, 67, .16); color: #263b52; text-align: center; }
    @media (max-width: 767px) {
        .pricing-section { padding: 54px 0 64px; }
        .pricing-card { padding: 28px 22px; }
        .pricing-card-description { min-height: 0; }
    }
</style>
@endpush

@section('content')
<section class="page-title pricing-hero" style="background-image:url('{{ asset('sangopos-template/assets/images/background/8.jpg') }}')">
    <div class="auto-container">
        <h1><span>sangoPOS</span> Pricing</h1>
        <ul class="page-breadcrumb"><li><a href="{{ route('home') }}">Home</a></li><li>Pricing</li></ul>
    </div>
</section>

<section class="pricing-section">
    <div class="auto-container">
        <div class="pricing-heading">
            <div class="eyebrow">Plans for your business</div>
            <h2>Choose your plan. <span>Grow at your pace.</span></h2>
            <p>Compare package features and pricing, then contact our team to get started.</p>
        </div>
        <div class="row pricing-grid">
            @forelse($plans as $plan)
                <div class="pricing-card-col col-lg-4 col-md-6 col-sm-12">
                    <article class="pricing-card">
                        @php($packageTier = explode('-', $plan->code)[0])
                        <h3><span class="pricing-plan-icon {{ $packageTier === 'growth' ? 'growth' : ($packageTier === 'enterprise' ? 'enterprise' : '') }}" aria-hidden="true"><i class="fa {{ $packageTier === 'enterprise' ? 'fa-building' : ($packageTier === 'growth' ? 'fa-line-chart' : 'fa-bolt') }}"></i></span>{{ $plan->name }}</h3>
                        <p class="pricing-card-description">{{ $plan->description ?: 'A sangoPOS package for your day-to-day business operations.' }}</p>
                        @if($plan->pricing_model === 'one_off')
                            <div class="pricing-price">{{ $plan->currency }} {{ number_format((float) $plan->one_time_package_price, 2) }}</div>
                            <p class="pricing-price-note">Perpetual software license, paid once</p>
                            <p class="pricing-billing">Plus first-year support: {{ $plan->currency }} {{ number_format((float) $plan->annual_support_price, 2) }}. Due at purchase: {{ $plan->currency }} {{ number_format((float) $plan->one_time_package_price + (float) $plan->annual_support_price, 2) }}.</p>
                            <h4>Annual hosting and maintenance support</h4>
                            <p class="pricing-billing">{{ $plan->currency }} {{ number_format((float) $plan->annual_support_price, 2) }} per year</p>
                        @else
                            <div class="pricing-price">{{ $plan->currency }} {{ number_format((float) $plan->monthly_price, 2) }}</div>
                            <p class="pricing-price-note">per month</p>
                            <p class="pricing-billing">Annual billing: {{ $plan->currency }} {{ number_format((float) $plan->annual_price, 2) }} per year</p>
                        @endif
                        <h4>Package includes</h4>
                        <ul class="pricing-features">
                            @forelse($plan->featureLabels() as $feature)
                                <li><span class="pricing-feature-icon" aria-hidden="true">✓</span><span>{{ $feature }}</span></li>
                            @empty
                                <li><span class="pricing-feature-icon" aria-hidden="true">✓</span><span>Package details available from our team</span></li>
                            @endforelse
                        </ul>
                        @if($plan->pricing_model === 'one_off')
                            <p class="pricing-capacity">Package limits: {{ $plan->max_shops }} branches, {{ $plan->max_users }} users, {{ $plan->max_registers }} tills and {{ $plan->max_warehouses }} warehouses.</p>
                        @else
                            <p class="pricing-capacity">Up to {{ $plan->max_shops }} branches, {{ $plan->max_users }} users, {{ $plan->max_registers }} tills and {{ $plan->max_warehouses }} warehouses.</p>
                        @endif
                        <a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a>
                    </article>
                </div>
            @empty
                <div class="col-12"><div class="pricing-empty"><p>Pricing packages are being prepared. Contact our team to discuss a package for your business.</p><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Contact Us</span></a></div></div>
            @endforelse
        </div>
    </div>
</section>
@endsection
