@extends('public-site.layout')

@section('title', 'SangoPOS | Point of Sale and Business Operations')

@section('content')
<main>
    <section class="banner-section">
        <div class="main-slider-carousel owl-carousel owl-theme">
            @foreach([
                ['heros1.jpeg', 'SangoPOS for businesses everywhere', 'Connect sales, payments, inventory and business records in one workspace.'],
                ['heros2.jpg', 'Keep daily service moving', 'Give your team a clear way to manage checkout and follow business activity.'],
                ['heros3.jpg', 'Stay in control at every counter', 'Bring product sales, stock and reporting together with SangoPOS.'],
            ] as [$heroImage, $heroTitle, $heroText])
                <div class="slide" style="background-image:url('{{ asset('Assets/'.$heroImage) }}')">
                    <div class="patern-layer-one" style="background-image:url('{{ asset('sangopos-template/assets/images/main-slider/pattern-1.png') }}')"></div>
                    <div class="patern-layer-two" style="background-image:url('{{ asset('sangopos-template/assets/images/main-slider/pattern-2.png') }}')"></div>
                    <div class="auto-container"><div class="content-column"><div class="inner-column">
                        <div class="patern-layer-three" style="background-image:url('{{ asset('sangopos-template/assets/images/main-slider/pattern-3.png') }}')"></div>
                        <div class="title">SangoPOS Business Systems</div>
                        <h1>{{ $heroTitle }}</h1>
                        <div class="text">{{ $heroText }}</div>
                        <div class="btns-box"><a href="{{ route('public.about') }}" class="theme-btn btn-style-one"><span class="txt">Learn More</span></a><a href="{{ route('public.contact') }}" class="theme-btn btn-style-two"><span class="txt">Get Started</span></a></div>
                    </div></div></div>
                </div>
            @endforeach
        </div>
    </section>

    <section class="about-section">
        <div class="auto-container"><div class="sec-title"><div class="title">ABOUT SANGOPOS</div></div>
            <div class="row clearfix">
                <div class="content-column col-lg-6 col-md-12 col-sm-12"><div class="inner-column">
                    <div class="text">SangoPOS is a business management and point of sale platform developed for growing businesses. It brings checkout, stock, payments, customers and business reporting into one connected place, with industry workflows that help teams manage their daily work.</div>
                    <div class="blocks-outer">
                        <div class="feature-block"><div class="inner-box"><div class="icon flaticon-award-1"></div><h6>OUR MISSION</h6><div class="feature-text">Give businesses dependable, practical tools that make everyday operations clearer and easier to manage.</div></div></div>
                        <div class="feature-block"><div class="inner-box"><div class="icon flaticon-technical-support"></div><h6>OUR VISION</h6><div class="feature-text">Help growing teams make informed decisions with connected business information and workflows.</div></div></div>
                    </div>
                    <a href="{{ route('public.about') }}" class="theme-btn btn-style-one"><span class="txt">About SangoPOS</span></a>
                </div></div>
                <div class="images-column col-lg-6 col-md-12 col-sm-12"><div class="inner-column" style="background-image:url('{{ asset('sangopos-template/assets/images/icons/globe.png') }}')"><div class="pattern-layer" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-1.png') }}')"></div><div class="images-outer parallax-scene-1"><div class="image sango-dashboard-shot" data-depth="0.10"><img src="{{ asset('Assets/SangoPOS/dashboard.png') }}" alt="SangoPOS business dashboard screenshot" loading="lazy"></div><div class="image-two" data-depth="0.30"></div><div class="image-three" data-depth="0.20"></div><div class="image-four" data-depth="0.30"></div></div></div><a href="{{ route('public.solutions') }}" class="learn"><span class="arrow flaticon-long-arrow-pointing-to-the-right"></span>Explore SangoPOS solutions</a></div>
            </div>
        </div>
    </section>

    <section class="services-section-two margin-top padding-top pt-5">
        <div class="auto-container"><div class="upper-box"><div class="icon-one" style="background-image:url('{{ asset('sangopos-template/assets/images/icons/icon-1.png') }}')"></div><div class="icon-two" style="background-image:url('{{ asset('sangopos-template/assets/images/icons/icon-2.png') }}')"></div><div class="icon-three" style="background-image:url('{{ asset('sangopos-template/assets/images/icons/icon-3.png') }}')"></div><div class="sec-title light centered"><div class="title">OUR VALUES</div><h2>Built around your business.</h2></div></div>
            <div class="inner-container"><div class="row clearfix">
                @foreach([
                    ['Clarity', 'Keep sales, stock and business activity visible in one shared workspace.'],
                    ['Practicality', 'Use familiar tools that support the work teams do every day.'],
                    ['Trust', 'Keep business information within its own workspace with role-based access.'],
                    ['Adaptability', 'Choose workflows that match your industry and operating needs.'],
                    ['Consistency', 'Follow transactions and stock movement through connected records.'],
                    ['Growth', 'Support additional staff, shops and business workflows as your operations expand.'],
                ] as [$name, $description])
                    <div class="service-block-two col-lg-4 col-md-6 col-sm-12"><div class="inner-box"><div class="shape-one"></div><div class="shape-two"></div><h5><a href="{{ route('public.about') }}">{{ $name }}</a></h5><div class="text">{{ $description }}</div></div></div>
                @endforeach
            </div></div>
        </div>
    </section>

    <section class="featured-section"><div class="auto-container"><div class="row clearfix"><div class="feature-block-two col-lg-12 col-md-12 col-sm-12"><div class="inner-box wow fadeInLeft" data-wow-delay="0ms" data-wow-duration="1500ms" style="background-image:url('{{ asset('Assets/SangoPOS/dashboard.png') }}')"><div class="number">ONE</div><h4>Connected tools for everyday business</h4><div class="text">Bring customer sales, stock activity, payments and business records together with SangoPOS.</div></div></div></div></div></section>

    <section class="services-section margin-top"><div class="pattern-layer" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-2.png') }}')"></div><div class="auto-container"><div class="sec-title light centered"><div class="title">WHAT YOU CAN DO</div><h2>Business management from counter to back office.</h2></div><div class="row clearfix">
        @foreach([
            ['flaticon-monitor', 'Point of sale', 'Record sales, manage checkout activity and keep transactions available for review.'],
            ['flaticon-laptop', 'Business reports', 'Review business summaries, sales activity, expenses and financial records.'],
            ['flaticon-coding', 'Inventory management', 'Receive stock, review movements and monitor product quantities.'],
            ['flaticon-responsive', 'Teams and branches', 'Manage shops, registers and staff access from a connected account.'],
        ] as [$icon, $title, $description])
            <div class="service-block col-lg-3 col-md-6 col-sm-12"><div class="inner-box"><div class="icon-box"><span class="icon {{ $icon }}"></span></div><h5><a href="{{ route('public.solutions') }}">{{ $title }}</a></h5><div class="text">{{ $description }}</div></div></div>
        @endforeach
    </div></div></section>

    <section class="faq-page-section"><div class="auto-container"><div class="sec-title centered"><div class="title">SANGOPOS SOLUTIONS</div><h2>TOOLS FOR YOUR DAILY OPERATIONS</h2></div><div class="row clearfix">
        @foreach([
            ['POINT OF SALE', ['Cash and supported digital tenders', 'Customer and transaction records', 'Cashier shifts and register activity']],
            ['INVENTORY', ['Product catalogue and categories', 'Stock receipts and movements', 'Batch and expiry tracking where supported']],
            ['CUSTOMERS & SUPPLIERS', ['Customer and supplier records', 'Purchase and sales history', 'Balances and account activity']],
            ['REPORTS & TEAMS', ['Sales and operating reports', 'Staff roles and permissions', 'Shops, registers and business workspaces']],
        ] as [$heading, $items])
            <div class="column col-lg-6 col-md-12 col-sm-12"><ul class="accordion-box"><li class="accordion block"><div class="acc-btn active">{{ $heading }}<div class="icon fa fa-angle-right"></div></div><div class="acc-content current"><div class="content"><div class="text">@foreach($items as $item)<div class="text"><span class="arrow fa fa-check"></span> {{ $item }}</div>@endforeach</div></div></div></li></ul></div>
        @endforeach
    </div></div></section>

    <section class="call-to-action-section" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-3.png') }}')"><div class="auto-container"><div class="row clearfix"><div class="heading-column col-lg-8 col-md-12 col-sm-12"><div class="inner-column"><h2>Bring your business operations together with SangoPOS.</h2></div></div><div class="button-column col-lg-4 col-md-12 col-sm-12"><div class="inner-column"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-two"><span class="txt">Get Started</span></a></div></div></div></div></section>

    <section class="cases-section"><div class="auto-container"><div class="sec-title centered"><div class="title">SANGOPOS WORKFLOWS</div><h2>One platform. Different ways to work.</h2></div><div class="row clearfix">
        @foreach([
            ['point-of-sale.png', 'Retail & supermarkets', 'Connect fast checkout, product catalogue and stock control.'],
            ['sales.png', 'Restaurants & hospitality', 'Coordinate orders, tables, guest activity and business sales.'],
            ['inventory.png', 'Specialist businesses', 'Use dedicated workflows for pharmacies, gyms, garages and more.'],
            ['dashboard.png', 'Operations & distribution', 'Manage parcels, fleet activity, branches and wholesale workflows.'],
        ] as [$image, $title, $description])
            <div class="case-block col-lg-6 col-md-12 col-sm-12"><div class="inner-box"><div class="image"><img class="sango-screen-shot" src="{{ asset('Assets/SangoPOS/'.$image) }}" alt="{{ $title }} — SangoPOS screenshot" loading="lazy"><div class="overlay-box"><a href="{{ asset('Assets/SangoPOS/'.$image) }}" data-fancybox="workflows" data-caption="{{ $title }}" class="search-icon"><span class="icon flaticon-search"></span></a><div class="content"><h4><a href="{{ route('public.solutions') }}">{{ $title }}</a></h4><div class="text">{{ $description }}</div></div></div></div></div></div>
        @endforeach
    </div></div></section>

    <section class="technology-section" style="background-image:url('{{ asset('sangopos-template/assets/images/background/1.jpg') }}')"><div class="auto-container"><div class="row clearfix"><div class="content-column col-lg-5 col-md-12 col-sm-12"><div class="inner-column"><div class="sec-title light"><div class="title">BUILT FOR BUSINESS</div><h2>Clearer decisions start with connected records.</h2><div class="text">SangoPOS keeps everyday workflows close to the information teams need to understand business activity and plan the next step.</div></div><a href="{{ route('public.solutions') }}" class="theme-btn btn-style-two"><span class="txt">Explore Solutions</span></a></div></div><div class="blocks-column col-lg-7 col-md-12 col-sm-12"><div class="row clearfix">
        @foreach([['flaticon-shield', 'Role-based access', 'Give team members access suited to their responsibilities.'], ['flaticon-settings', 'Connected workflows', 'Keep sales, stock and business records in step.'], ['flaticon-graph', 'Operational visibility', 'Review business activity with practical reports.'], ['flaticon-support', 'Industry tools', 'Support specialist workflows for different business types.']] as [$icon, $title, $description])
            <div class="technology-block col-lg-6 col-md-6 col-sm-12"><div class="inner-box"><div class="icon-box"><span class="icon {{ $icon }}"></span></div><h5>{{ $title }}</h5><div class="text">{{ $description }}</div></div></div>
        @endforeach
    </div></div></div></div></section>
</main>
@endsection
