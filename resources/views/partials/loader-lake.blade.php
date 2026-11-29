<div class="lake-loader" role="status" aria-live="polite" aria-label="SangoPOS is loading" data-reset-storage="{{ ($resetIntro ?? false) ? '1' : '0' }}">
    <svg class="lake-svg" viewBox="0 0 600 600" aria-hidden="true" focusable="false">
        <defs>
            <path id="lake-shape" fill-rule="evenodd" d="M24,522 L23,514 L27,505 L25,483 L33,458 L31,440 L27,439 L15,455 L6,456 L4,454 L4,447 L13,432 L9,409 L11,392 L34,336 L42,305 L41,278 L36,267 L24,252 L23,239 L31,218 L43,200 L76,165 L70,150 L76,130 L94,119 L116,116 L132,108 L150,107 L161,99 L179,99 L186,92 L197,91 L202,84 L204,68 L211,64 L218,68 L220,77 L221,92 L213,107 L213,113 L216,113 L226,96 L235,89 L248,88 L264,95 L282,84 L297,80 L317,53 L337,43 L349,46 L353,50 L354,57 L363,61 L362,68 L367,79 L373,79 L391,67 L410,67 L425,87 L443,97 L454,107 L455,120 L461,134 L485,156 L493,176 L498,176 L504,171 L511,151 L517,148 L538,147 L558,139 L567,140 L575,160 L591,172 L591,178 L586,182 L569,182 L559,177 L553,165 L547,165 L527,172 L521,179 L513,197 L507,202 L498,201 L486,191 L477,191 L472,194 L464,204 L458,227 L466,244 L465,254 L457,262 L432,277 L431,290 L427,295 L410,299 L410,304 L415,310 L414,318 L400,314 L392,317 L390,325 L395,331 L395,336 L381,337 L375,341 L376,346 L389,352 L389,358 L374,360 L354,357 L352,378 L336,379 L331,384 L331,391 L335,396 L333,405 L315,412 L280,413 L275,416 L276,419 L283,420 L288,426 L294,428 L299,421 L309,421 L313,415 L319,413 L389,415 L393,417 L391,425 L372,437 L384,463 L409,461 L415,454 L417,457 L410,466 L403,469 L382,468 L367,488 L366,516 L361,520 L346,524 L331,525 L320,522 L292,504 L266,500 L260,492 L222,493 L215,498 L214,507 L223,520 L224,529 L221,532 L210,533 L199,538 L193,554 L188,558 L181,558 L178,553 L181,531 L194,519 L196,514 L187,482 L179,475 L172,475 L161,480 L147,479 L128,463 L119,459 L101,464 L96,475 L82,483 L81,490 L84,499 L82,505 L79,505 L66,490 L62,489 L56,494 L62,505 L62,515 L57,520 L51,520 L43,514 L33,522Z M333,114 L337,112 L337,105 L326,94 L319,98 L319,107 L324,113Z M395,114 L398,108 L391,104 L387,105 L386,110 L389,114Z M247,141 L253,135 L253,127 L248,122 L241,122 L236,125 L233,134 L236,140Z M159,164 L161,159 L159,155 L154,154 L151,159 L153,163Z M108,210 L117,209 L148,178 L148,172 L142,162 L124,158 L117,163 L123,180 L106,197Z M167,201 L176,200 L191,181 L190,178 L178,174 L163,191 L163,196Z M445,196 L448,196 L453,188 L451,183 L446,188Z M137,209 L141,208 L150,196 L150,193 L147,193 L138,201Z M158,219 L162,216 L162,212 L157,211 L153,213 L153,216Z M269,398 L267,386 L264,387 L264,392Z M243,403 L252,407 L254,402 L259,402 L261,399 L260,395 L256,395 L254,398 L244,397Z M51,486 L63,484 L60,472 L61,450 L59,449 L52,453 L51,464 L47,471Z"/>
            <clipPath id="lake-clip" clipPathUnits="userSpaceOnUse">
                <use href="#lake-shape"/>
            </clipPath>
            <linearGradient id="lake-water-gradient" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="var(--lake-water-light, #75c9ed)"/>
                <stop offset="1" stop-color="var(--lake-water-dark, #168fc1)"/>
            </linearGradient>
        </defs>

        <g class="lake-feeders" fill="none" stroke="var(--lake-water-light, #75c9ed)" stroke-width="3" stroke-linecap="round">
            <path class="lake-feeder lake-feeder-one" d="M0 0 L75 135" pathLength="1"/>
            <path class="lake-feeder lake-feeder-two" d="M600 0 L530 135" pathLength="1"/>
            <path class="lake-feeder lake-feeder-three" d="M0 600 L55 505" pathLength="1"/>
            <path class="lake-feeder lake-feeder-four" d="M600 600 L415 465" pathLength="1"/>
        </g>

        <use href="#lake-shape" class="lake-outline"/>

        <g clip-path="url(#lake-clip)">
            <rect class="lake-water" x="0" y="0" width="600" height="600" fill="url(#lake-water-gradient)"/>
            <g class="lake-wave-rise">
                <g class="lake-wave-scroll">
                    <path class="lake-wave" d="M-600 300 Q-550 280 -500 300 T-400 300 T-300 300 T-200 300 T-100 300 T0 300 T100 300 T200 300 T300 300 T400 300 T500 300 T600 300 T700 300 T800 300 T900 300 T1000 300 T1100 300 T1200 300 L1200 700 L-600 700 Z"/>
                </g>
            </g>
        </g>

        <circle class="lake-ripple" cx="300" cy="300" r="0"/>
    </svg>
    <div class="lake-wordmark" aria-hidden="true"><x-brand-name /></div>
    <button type="button" class="lake-skip" autofocus>Skip intro</button>
</div>
