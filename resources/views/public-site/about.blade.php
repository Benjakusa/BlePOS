@extends('public-site.layout')
@section('title', 'About SangoPOS')
@section('content')
<main>
    <section class="banner-section-two">
        <div class="pattern-layer-one" style="background-image:url('{{ asset('sangopos-template/assets/images/main-slider/pattern-4.png') }}')"></div>
        <div class="pattern-layer-two" style="background-image:url('{{ asset('sangopos-template/assets/images/main-slider/pattern-5.png') }}')"></div>
        <div class="pattern-layer-three" style="background-image:url('{{ asset('sangopos-template/assets/images/main-slider/pattern-6.png') }}')"></div>
        <div class="main-slider-carousel owl-carousel owl-theme">
            @foreach([['pos1.jpg', 'Retail checkout POS equipment'], ['pos2.jpg', 'POS equipment at a produce counter']] as [$aboutImage, $aboutAlt])
                <div class="slide"><div class="auto-container"><div class="row clearfix">
                    <div class="image-column col-lg-6 col-md-12 col-sm-12"><div class="inner-column"><div class="image"><img class="sango-about-photo" src="{{ asset('Assets/'.$aboutImage) }}" alt="{{ $aboutAlt }}" loading="lazy"></div></div></div>
                    <div class="content-column col-lg-6 col-md-12 col-sm-12"><div class="inner-column"><h1>SangoPOS Business Systems</h1><div class="text">SangoPOS brings sales, inventory, payments, customers and business workflows together in one connected place.</div><div class="title">Business operations, in sync.</div><div class="play-box"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div></div>
                </div></div></div>
            @endforeach
        </div>
    </section>
    <section class="about-section-two" style="background-image:url('{{ asset('sangopos-template/assets/images/background/3.jpg') }}')"><div class="auto-container"><div class="row clearfix">
        <div class="image-column col-lg-7 col-md-12 col-sm-12"><div class="inner-column"><div class="circle-layer" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-10.png') }}')"></div><div class="image wow fadeInLeft" data-wow-delay="0ms" data-wow-duration="1500ms"><img class="sango-screen-shot" src="{{ asset('Assets/SangoPOS/sales.png') }}" alt="SangoPOS sales history screenshot" loading="lazy"></div></div></div>
        <div class="skill-column col-lg-5 col-md-12 col-sm-12"><div class="inner-column"><div class="sec-title light"><div class="title">ABOUT SANGOPOS</div><h2>Connected tools for growing businesses.</h2><div class="text">SangoPOS is a point of sale and business management platform developed by LAKENODE TECHNOLOGIES. It helps teams connect sales, stock, payments and business records while keeping access aligned with staff roles.</div></div></div></div>
    </div></div></section>
    <section class="pricing-section"><div class="auto-container"><div class="sec-title centered"><h2>SangoPOS Features</h2></div><div class="row clearfix"><div class="price-block col-lg-12 col-md-12 col-sm-12"><div class="inner-box"><div class="row clearfix">
        @foreach([
            ['Point of sale', 'Inventory management', 'Stock receipts and adjustments', 'Payment workflows', 'Staff roles and permissions', 'Product catalogue', 'Customer management', 'Supplier records', 'Sales reports', 'Expense tracking', 'Branch operations', 'Cashier shifts', 'Purchase records', 'Accounting summaries', 'Business activity history'],
            ['Industry workflows', 'M-Pesa workflows when configured', 'Batch and expiry tracking', 'Sales and purchase history', 'Shop and register management', 'Stock movement review', 'Customer and supplier balances', 'Financial journals', 'Role-based access', 'Multi-shop operations', 'Business reports', 'Service and job workflows', 'Membership and parcel workflows', 'Data exports where enabled', 'Platform support tools'],
        ] as $features)
            <div class="col-lg-6 col-md-12 col-sm-12"><ul class="price-list">@foreach($features as $feature)<li>{{ $feature }}</li>@endforeach</ul></div>
        @endforeach
    </div><div class="btn-box"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div></div></div></div></section>
</main>
@endsection
