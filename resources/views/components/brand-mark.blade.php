@props(['forceLight' => false])

<span {{ $attributes->class(['brand-mark-icon', 'brand-mark-force-light' => $forceLight]) }} aria-hidden="true">
    <img src="{{ asset('Assets/Logo blue.png') }}" alt="" class="brand-mark-img brand-mark-light">
    @unless($forceLight)
        <img src="{{ asset('Assets/Logo white.png') }}" alt="" class="brand-mark-img brand-mark-dark">
    @endunless
</span>
