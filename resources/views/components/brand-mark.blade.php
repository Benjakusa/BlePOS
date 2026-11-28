<svg {{ $attributes->class(['brand-mark-icon']) }} viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false" aria-hidden="true">
    <!-- Motion wind streaks -->
    <path class="plane-streak-1" d="M 7 36 C 12 34 17 30 21 25" stroke-width="2" stroke-linecap="round" stroke-dasharray="2 3" />
    <path class="plane-streak-2" d="M 12 42 C 17 40 22 35 25 30" stroke-width="2.2" stroke-linecap="round" />

    <!-- Flying Paper Plane -->
    <g class="plane-body">
        <!-- Underbody Keel (3D Origami Depth) -->
        <path class="plane-keel" d="M 21.5 28.5 L 24 36 L 29.5 24.5 Z" />
        <!-- Left Main Wing -->
        <path class="plane-wing-left" d="M 43 5.5 L 6 22 L 21.5 28.5 Z" />
        <!-- Right Folded Wing -->
        <path class="plane-wing-right" d="M 43 5.5 L 21.5 28.5 L 28 41.5 Z" />
        <!-- Center Spine Crease Line -->
        <path class="plane-crease" d="M 43 5.5 L 21.5 28.5" stroke-width="1.6" stroke-linecap="round" />
        <!-- Wing Leading Edge Highlight -->
        <path class="plane-edge" d="M 6 22 L 43 5.5" stroke-width="1.2" stroke-linecap="round" opacity="0.9" />
    </g>
</svg>
