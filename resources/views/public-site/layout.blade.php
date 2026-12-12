<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f2345">
    <meta name="description" content="sangoPOS brings sales, inventory, payments, reporting and industry workflows together for growing businesses.">
    <title>@yield('title', 'sangoPOS | Business Operations')</title>
    <link rel="icon" type="image/png" href="{{ asset('Assets/Logo blue.png') }}">
    <link href="{{ asset('sangopos-template/assets/css/bootstrap.css') }}" rel="stylesheet">
    <link href="{{ asset('sangopos-template/assets/css/style.css') }}" rel="stylesheet">
    <link href="{{ asset('sangopos-template/assets/css/responsive.css') }}" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;400;500;600;700;800;900&amp;family=Nunito+Sans:wght@300;600;700;800;900&amp;display=swap" rel="stylesheet">
    <link href="{{ asset('sangopos-template/assets/css/color-themes/skyblue-theme.css') }}" rel="stylesheet">
    <link href="{{ asset('sangopos-template/assets/css/sangopos-site.css') }}" rel="stylesheet">
    @stack('head')
</head>
<body class="hidden-bar-wrapper">
@php($whatsappNumber = preg_replace('/\D+/', '', (string) config('public_site.whatsapp')))
<div class="page-wrapper">
    <header class="main-header header-style-one">
        <div class="header-top">
            <div class="auto-container">
                <div class="clearfix">
                    <div class="top-left">
                        <ul class="info-list">
                            @if(config('public_site.email'))<li><a href="mailto:{{ config('public_site.email') }}"><span class="icon flaticon-email"></span>{{ config('public_site.email') }}</a></li>@endif
                            @if(config('public_site.phone'))<li><a href="tel:{{ preg_replace('/[^+\d]/', '', config('public_site.phone')) }}"><span class="icon flaticon-telephone"></span>{{ config('public_site.phone') }}</a></li>@endif
                        </ul>
                    </div>
                    <div class="top-right pull-right">
                        <ul class="social-box"><li><a href="{{ route('public.sign-in') }}" class="sango-signin-link" aria-label="Sign in to sangoPOS"><span class="fa fa-user" aria-hidden="true"></span><span>Sign in</span></a></li></ul>
                    </div>
                </div>
            </div>
        </div>
        <div class="header-upper">
            <div class="auto-container clearfix">
                <div class="pull-left logo-box"><div class="logo"><a class="sango-logo-lockup" href="{{ route('home') }}" aria-label="sangoPOS home"><img class="sangopos-brand-logo" src="{{ asset('Assets/Logo blue.png') }}" alt=""><span><span class="sango-brand-sango">sango</span><span class="sango-brand-pos">POS</span></span></a></div></div>
                <div class="nav-outer clearfix">
                    <div class="mobile-nav-toggler" role="button" tabindex="0" aria-label="Open navigation menu" aria-controls="sango-mobile-menu" aria-expanded="false"><span class="icon flaticon-menu"></span></div>
                    <nav class="main-menu navbar-expand-md">
                        <div class="navbar-header"><button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbarSupportedContent" aria-controls="navbarSupportedContent" aria-expanded="false" aria-label="Toggle navigation"><span class="icon-bar"></span><span class="icon-bar"></span><span class="icon-bar"></span></button></div>
                        <div class="navbar-collapse collapse clearfix" id="navbarSupportedContent">
                            <ul class="navigation clearfix">
                                <li><a href="{{ route('home') }}">Home</a></li>
                                <li><a href="{{ route('public.about') }}">About</a></li>
                                <li><a href="{{ route('public.solutions') }}">Solutions</a></li>
                                <li><a href="{{ route('public.pricing') }}">Pricing</a></li>
                                <li><a href="{{ route('public.contact') }}">Contact us</a></li>
                            </ul>
                        </div>
                    </nav>
                    <div class="outer-box clearfix"><div class="nav-btn navSidebar-button" aria-label="Open company information"><span class="icon flaticon-menu-2"></span></div><div class="btn-box"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div>
                </div>
            </div>
        </div>
        <div class="sticky-header"><div class="auto-container clearfix"><div class="logo pull-left"><a class="sango-logo-lockup" href="{{ route('home') }}"><img src="{{ asset('Assets/Logo blue.png') }}" alt=""><span><span class="sango-brand-sango">sango</span><span class="sango-brand-pos">POS</span></span></a></div><div class="pull-right"><nav class="main-menu"></nav><div class="outer-box clearfix"><div class="nav-btn navSidebar-button"><span class="icon flaticon-menu"></span></div><div class="btn-box sango-start-link"><a href="{{ route('public.contact') }}" class="theme-btn btn-style-one"><span class="txt">Get Started</span></a></div></div></div></div></div>
        <div class="mobile-menu" id="sango-mobile-menu"><div class="menu-backdrop"></div><div class="close-btn"><span class="icon flaticon-multiply"></span></div><nav class="menu-box"><div class="nav-logo"><a class="sango-logo-lockup" href="{{ route('home') }}"><img src="{{ asset('Assets/Logo blue.png') }}" alt=""><span><span class="sango-brand-sango">sango</span><span class="sango-brand-pos">POS</span></span></a></div><ul class="navigation clearfix sango-mobile-navigation"><li><a href="{{ route('home') }}">Home</a></li><li><a href="{{ route('public.about') }}">About</a></li><li><a href="{{ route('public.solutions') }}">Solutions</a></li><li><a href="{{ route('public.pricing') }}">Pricing</a></li><li><a href="{{ route('public.contact') }}">Contact us</a></li><li><a href="{{ route('public.contact') }}">Get Started</a></li></ul></nav></div>
    </header>

    <div class="xs-sidebar-group info-group">
        <div class="xs-overlay xs-bg-black"></div>
        <div class="xs-sidebar-widget"><div class="sidebar-widget-container"><div class="widget-heading"><a href="#" class="close-side-widget" aria-label="Close company information">X</a></div>
            <div class="sidebar-textwidget"><div class="sidebar-info-contents"><div class="content-inner">
                <div class="logo"><a class="sango-logo-lockup" href="{{ route('home') }}"><img src="{{ asset('Assets/Logo white.png') }}" alt=""><span><span class="sango-brand-sango">sango</span><span class="sango-brand-pos">POS</span></span></a></div>
                <div class="content-box"><h2>About sangoPOS</h2><p class="text">sangoPOS connects point of sale, inventory, payments and business workflows for growing businesses.</p><a href="{{ route('public.contact') }}" class="theme-btn btn-style-two"><span class="txt">Get Started</span></a></div>
                <nav class="sango-info-nav" aria-label="Public site navigation"><ul><li><a href="{{ route('home') }}">Home</a></li><li><a href="{{ route('public.about') }}">About</a></li><li><a href="{{ route('public.solutions') }}">Solutions</a></li><li><a href="{{ route('public.pricing') }}">Pricing</a></li><li><a href="{{ route('public.contact') }}">Contact us</a></li></ul></nav>
                <div class="contact-info"><h2>Contact Info</h2><ul class="list-style-one">@if(config('public_site.location'))<li><span class="icon fa fa-location-arrow"></span>{{ config('public_site.location') }}</li>@endif @if(config('public_site.phone'))<li><span class="icon fa fa-phone"></span>{{ config('public_site.phone') }}</li>@endif @if(config('public_site.email'))<li><span class="icon fa fa-envelope"></span>{{ config('public_site.email') }}</li>@endif <li><span class="icon fa fa-sign-in"></span><a href="{{ route('public.sign-in') }}">Sign in to sangoPOS</a></li></ul></div>
            </div></div></div>
        </div></div>
    </div>

    @yield('content')

    <footer class="main-footer">
        <div class="pattern-layer-one" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-7.png') }}')"></div>
        <div class="pattern-layer-two" style="background-image:url('{{ asset('sangopos-template/assets/images/background/pattern-8.png') }}')"></div>
        <div class="auto-container"><div class="widgets-section"><div class="row clearfix">
            <div class="big-column col-lg-6 col-md-12 col-sm-12"><div class="row clearfix"><div class="footer-column col-lg-7 col-md-6 col-sm-12"><div class="footer-widget logo-widget">
                <div class="logo"><a class="sango-logo-lockup" href="{{ route('home') }}"><img src="{{ asset('Assets/Logo white.png') }}" alt=""><span><span class="sango-brand-sango">sango</span><span class="sango-brand-pos">POS</span></span></a></div>
                <div class="text">sangoPOS brings point of sale, inventory, payments, reporting and specialist business workflows into one connected workspace for growing businesses.</div>
            </div></div></div></div>
            <div class="big-column col-lg-6 col-md-12 col-sm-12"><div class="row clearfix">
                <div class="footer-column col-lg-6 col-md-6 col-sm-12"><div class="footer-widget contact-widget"><h5>Contact Us</h5><ul>
                    @if(config('public_site.location'))<li><span class="icon flaticon-placeholder-2"></span><strong>Address</strong>{{ config('public_site.location') }}</li>@endif
                    @if(config('public_site.phone'))<li><span class="icon flaticon-phone-call"></span><strong>Phone</strong><a href="tel:{{ preg_replace('/[^+\d]/', '', config('public_site.phone')) }}">{{ config('public_site.phone') }}</a></li>@endif
                    @if(config('public_site.email'))<li><span class="icon flaticon-email-1"></span><strong>E-Mail</strong><a href="mailto:{{ config('public_site.email') }}">{{ config('public_site.email') }}</a></li>@endif
                </ul></div></div>
                <div class="footer-column col-lg-6 col-md-6 col-sm-12"><div class="footer-widget contact-widget sango-explore-widget"><h5>Explore sangoPOS</h5><ul class="footer-nav"><li><a href="{{ route('public.about') }}">About</a></li><li><a href="{{ route('public.solutions') }}">Solutions</a></li><li><a href="{{ route('public.pricing') }}">Pricing</a></li><li><a href="{{ route('public.contact') }}">Get Started</a></li><li><a href="{{ route('public.sign-in') }}">Sign in</a></li></ul></div></div>
            </div></div>
        </div></div><div class="footer-bottom"><div class="auto-container"><div class="row clearfix"><div class="column col-lg-6 col-md-12 col-sm-12"><div class="copyright">Copyright &copy; sangoPOS {{ date('Y') }}. All Rights Reserved.</div></div><div class="column col-lg-6 col-md-12 col-sm-12"><ul class="footer-nav"><li><a href="{{ route('public.about') }}">About Us</a></li><li><a href="{{ route('public.solutions') }}">Solutions</a></li><li><a href="{{ route('public.pricing') }}">Pricing</a></li></ul></div></div></div></div></div>
    </footer>
</div>
<div class="scroll-to-top scroll-to-target" data-target="html"><span class="fa fa-arrow-up"></span></div>
@if($whatsappNumber)
<a class="sango-whatsapp-widget" href="https://wa.me/{{ $whatsappNumber }}?text={{ rawurlencode('Hello, I would like to learn about sangoPOS onboarding.') }}" target="_blank" rel="noopener noreferrer" aria-label="Chat with sangoPOS onboarding on WhatsApp">
    <span class="fa fa-whatsapp" aria-hidden="true"></span><span>Chat with us</span>
</a>
@endif
<script src="{{ asset('sangopos-template/assets/js/jquery.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/popper.min.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/bootstrap.min.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/jquery.mCustomScrollbar.concat.min.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/jquery.fancybox.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/appear.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/parallax.min.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/tilt.jquery.min.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/jquery.paroller.min.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/owl.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/wow.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/nav-tool.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/jquery-ui.js') }}"></script>
<script src="{{ asset('sangopos-template/assets/js/script.js') }}"></script>
<script>
(() => {
    const toggle = document.querySelector('.mobile-nav-toggler');
    const mobileMenu = document.getElementById('sango-mobile-menu');
    if (!toggle || !mobileMenu) return;

    const openMenu = () => {
        document.body.classList.add('mobile-menu-visible');
        toggle.setAttribute('aria-expanded', 'true');
    };
    const closeMenu = () => {
        document.body.classList.remove('mobile-menu-visible');
        toggle.setAttribute('aria-expanded', 'false');
    };

    toggle.addEventListener('click', openMenu);
    toggle.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            openMenu();
        }
    });
    mobileMenu.querySelectorAll('.menu-backdrop, .close-btn, .sango-mobile-navigation a').forEach((element) => {
        element.addEventListener('click', closeMenu);
    });
})();
</script>
<script>
(() => {
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    const textNodes = [];
    while (walker.nextNode()) {
        const node = walker.currentNode;
        if (/\b(?:SangoPOS|SANGOPOS|sangoPOS)\b/.test(node.nodeValue) && !node.parentElement.closest('.sango-brand-pos, .sango-brand-sango, script, style, noscript, textarea, code, pre')) {
            textNodes.push(node);
        }
    }

    textNodes.forEach((node) => {
        const text = node.nodeValue;
        const pattern = /\b(?:SangoPOS|SANGOPOS|sangoPOS)\b/g;
        const fragment = document.createDocumentFragment();
        let lastIndex = 0;
        let match;

        while ((match = pattern.exec(text)) !== null) {
            fragment.append(document.createTextNode(text.slice(lastIndex, match.index)));
            const sango = document.createElement('span');
            sango.className = 'sango-brand-sango';
            sango.textContent = 'sango';
            fragment.append(sango);
            const brandPos = document.createElement('span');
            brandPos.className = 'sango-brand-pos';
            brandPos.textContent = match[0].slice(-3);
            fragment.append(brandPos);
            lastIndex = pattern.lastIndex;
        }

        fragment.append(document.createTextNode(text.slice(lastIndex)));
        node.parentNode.replaceChild(fragment, node);
    });

    const canonicalBrand = (value) => value.replace(/\b(?:SangoPOS|SANGOPOS|sangoPOS)\b/g, 'sangoPOS');
    document.title = canonicalBrand(document.title);
    document.querySelectorAll('[aria-label], [alt], [title], [placeholder]').forEach((element) => {
        ['aria-label', 'alt', 'title', 'placeholder'].forEach((attribute) => {
            if (element.hasAttribute(attribute)) element.setAttribute(attribute, canonicalBrand(element.getAttribute(attribute)));
        });
    });
})();
</script>
@if($whatsappNumber)
<script>
window.setTimeout(() => document.querySelector('.sango-whatsapp-widget')?.classList.add('is-visible'), 10000);
</script>
@endif
@stack('scripts')
</body>
</html>
