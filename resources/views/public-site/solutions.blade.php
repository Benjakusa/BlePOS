@extends('public-site.layout')
@section('title', 'SangoPOS Solutions')
@section('content')
@include('public-site.partials.page-title', ['pageTitle' => 'Solutions'])
<main>
    <section class="experiance-section" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-6.png') }}')"><div class="auto-container"><div class="sec-title centered"><div class="title">EXPERIENCE. EXECUTION. EXCELLENCE.</div><h2>SangoPOS Business Solutions</h2></div>
        <div class="experiance-info-tabs"><div class="experiance-tabs tabs-box">
            <ul class="tab-btns tab-buttons clearfix">
                <li data-tab="#sango-retail" class="tab-btn active-btn">RETAIL<br>MANAGEMENT</li>
                <li data-tab="#sango-hospitality" class="tab-btn">HOSPITALITY</li>
                <li data-tab="#sango-specialist" class="tab-btn">SPECIALIST<br>BUSINESSES</li>
                <li data-tab="#sango-operations" class="tab-btn">OPERATIONS &amp;<br>DISTRIBUTION</li>
            </ul>
            <div class="tabs-content">
                <div class="tab active-tab" id="sango-retail"><div class="content"><h4 class="pb-3">RETAIL MANAGEMENT</h4><div class="text"><span class="arrow fa fa-angle-double-right"></span> Point of sale and cashier shifts.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Product catalogue and inventory management.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Customer sales and business reports.</div><div class="btn-box text-center"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div></div>
                <div class="tab" id="sango-hospitality"><div class="content"><h4 class="pb-3">RESTAURANT &amp; HOSPITALITY MANAGEMENT</h4><div class="text"><span class="arrow fa fa-angle-double-right"></span> Order, table and service workflows.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Business sales and payment records.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Hospitality operations and reporting.</div><div class="btn-box text-center"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div></div>
                <div class="tab" id="sango-specialist"><div class="content"><h4 class="pb-3">SPECIALIST BUSINESS WORKFLOWS</h4><div class="text"><span class="arrow fa fa-angle-double-right"></span> Pharmacy and agrovet operations.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Garage, gym and printing workflows.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Industry records alongside core sales and stock.</div><div class="btn-box text-center"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div></div>
                <div class="tab" id="sango-operations"><div class="content"><h4 class="pb-3">OPERATIONS &amp; DISTRIBUTION</h4><div class="text"><span class="arrow fa fa-angle-double-right"></span> Parcel movements and delivery handoffs.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Fleet bookings and maintenance records.</div><div class="text"><span class="arrow fa fa-angle-double-right"></span> Warehouse and branch operations.</div><div class="btn-box text-center"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div></div>
            </div>
        </div></div>
    </section>
    <section class="services-section-three margin-top mt-5"><div class="auto-container"><div class="sec-title centered"><div class="title">BUSINESS WORKFLOWS</div><h2>Choose a starting point for your team.</h2></div><div class="inner-container"><div class="row clearfix">
        @foreach([['retail','RETAIL','Checkout, product catalogue and stock control.'],['hospitality','HOSPITALITY','Orders, tables and business sales.'],['specialist','SPECIALIST','Dedicated workflows for specialist businesses.'],['operations','OPERATIONS','Fleet, parcels, branches and distribution.']] as [$slug,$name,$copy])
            <div class="service-block-three col-lg-4 col-md-6 col-sm-12 wow fadeInUp" data-wow-delay="{{ $loop->index * 150 }}ms"><div class="inner-box"><div class="content"><div class="service-number">0{{ $loop->iteration }}</div><h4>{{ $name }}</h4><div class="text">{{ $copy }}</div><a href="{{ route('public.contact') }}" class="more-detail">Get started</a></div></div></div>
        @endforeach
    </div></div></div></section>
    <section class="sango-hardware-section"><div class="auto-container"><div class="sec-title centered"><div class="title">CHECKOUT SETUPS</div><h2>POS equipment for busy counters.</h2><div class="text">Illustrative checkout setups for different retail environments.</div></div><div class="row clearfix">
        @foreach([['pos.jpg','Checkout terminals'],['pos1.jpg','Retail checkout'],['pos2.jpg','Produce counter']] as [$image,$caption])
            <div class="col-lg-4 col-md-6 col-sm-12"><div class="sango-hardware-card"><img src="{{ asset('Assets/'.$image) }}" alt="{{ $caption }} POS equipment example" loading="lazy"><h4>{{ $caption }}</h4></div></div>
        @endforeach
    </div></div></section>
    <section class="faq-page-section"><div class="auto-container"><div class="sec-title centered"><div class="title">SANGOPOS SOLUTIONS</div><h2>SUITABLE FOR DIFFERENT BUSINESSES</h2></div><div class="row clearfix">
        @foreach([['SALES & PAYMENTS','Manage checkout, supported tenders, transactions and cashier shifts.'],['INVENTORY','Maintain product records, stock movements and available quantities.'],['CUSTOMERS & SUPPLIERS','Keep customer and supplier records close to business transactions.'],['REPORTS & TEAMS','Review business activity and give staff role-based access.']] as [$heading,$copy])
            <div class="column col-lg-6 col-md-12 col-sm-12"><ul class="accordion-box"><li class="accordion block"><div class="acc-btn active">{{ $heading }}<div class="icon fa fa-angle-right"></div></div><div class="acc-content current"><div class="content"><div class="text">{{ $copy }}</div></div></div></li></ul></div>
        @endforeach
    </div></div></section>
    <section class="call-to-action-section" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-3.png') }}')"><div class="auto-container"><div class="row clearfix"><div class="heading-column col-lg-8 col-md-12 col-sm-12"><div class="inner-column"><h2>Find the right SangoPOS setup for your business.</h2></div></div><div class="button-column col-lg-4 col-md-12 col-sm-12"><div class="inner-column"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-two"><span class="txt">Get Started</span></a></div></div></div></div></section>
</main>
@endsection
