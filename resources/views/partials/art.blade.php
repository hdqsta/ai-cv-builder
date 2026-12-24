{{-- Decorative desk illustrations. Expects $name; 'desk' also reads $owner (name printed on the CV). --}}
@switch($name)
@case('desk')
<svg viewBox="0 0 560 390" class="{{ $class ?? '' }}" aria-hidden="true">
    {{-- Coffee --}}
    <g transform="translate(508 62)">
        <circle cx="5" cy="8" r="50" class="fill-ink" opacity=".25"/>
        <rect x="-78" y="-9" width="42" height="18" rx="9" transform="rotate(-38)" class="fill-clay"/>
        <circle r="48" class="fill-clay"/>
        <circle r="40" class="fill-paper"/>
        <circle r="36" fill="#5b3a26"/>
        <path d="M-24-12a27 27 0 0 1 20-15" fill="none" stroke="#9a7050" stroke-width="4" stroke-linecap="round"/>
    </g>

    {{-- Job posting --}}
    <g transform="translate(34 96) rotate(-9)">
        <rect x="5" y="7" width="186" height="236" class="fill-ink" opacity=".25"/>
        <rect width="186" height="236" class="fill-kraft"/>
        <text x="20" y="44" class="fill-ink font-semibold" font-size="19">Lowongan</text>
        <path d="M20 60h146" class="stroke-ink" stroke-width="1.5"/>
        <g class="fill-mark"><rect x="16" y="99" width="66" height="15"/><rect x="58" y="147" width="78" height="15"/></g>
        <g fill="#7d6440"><rect x="20" y="78" width="138" height="5"/><rect x="20" y="104" width="58" height="5"/><rect x="86" y="104" width="62" height="5"/><rect x="20" y="128" width="120" height="5"/><rect x="20" y="152" width="34" height="5"/><rect x="62" y="152" width="70" height="5"/><rect x="20" y="176" width="110" height="5"/><rect x="20" y="200" width="80" height="5"/></g>
        <path transform="translate(112 0)" d="M30 24V-4a8 8 0 0 1 16 0v32a5 5 0 0 1-10 0V2" fill="none" class="stroke-ink-2" stroke-width="3" stroke-linecap="round"/>
    </g>

    {{-- CV --}}
    <g transform="translate(222 34) rotate(5)">
        <rect x="6" y="9" width="236" height="322" class="fill-ink" opacity=".28"/>
        <rect width="236" height="322" class="fill-paper"/>
        <text x="22" y="46" class="fill-ink font-semibold" font-size="17">{{ Str::limit($owner ?? 'Nama kamu', 14, '…') }}</text>
        <g class="fill-print"><rect x="22" y="58" width="96" height="5"/><rect x="22" y="70" width="120" height="4"/></g>
        <rect x="172" y="22" width="42" height="54" class="fill-denim"/>
        <circle cx="193" cy="43" r="9" class="fill-paper"/><path d="M177 76c0-13 6-20 16-20s16 7 16 20z" class="fill-paper"/>
        @foreach ([98, 176, 254] as $y)
            <rect x="22" y="{{ $y }}" width="{{ [98 => 62, 176 => 48, 254 => 70][$y] }}" height="7" class="fill-ink"/>
            <path d="M22 {{ $y + 13 }}h192" class="stroke-ink" stroke-width="1"/>
        @endforeach
        <g class="fill-mark"><rect x="28" y="133" width="86" height="14"/><rect x="28" y="211" width="102" height="14"/></g>
        <g class="fill-print">
            <rect x="22" y="121" width="150" height="5"/><rect x="32" y="152" width="164" height="5"/>
            <rect x="22" y="199" width="130" height="5"/><rect x="32" y="231" width="140" height="5"/>
            <rect x="22" y="277" width="176" height="5"/><rect x="22" y="290" width="150" height="5"/>
        </g>
        <g class="fill-ink-3"><rect x="32" y="137" width="78" height="5"/><rect x="32" y="215" width="92" height="5"/></g>
        {{-- Highlighter, tip resting at the end of the second marked line --}}
        <g transform="translate(131 219) rotate(212) translate(-202 -14)">
            <rect x="-2" y="-7" width="176" height="26" rx="5" class="fill-ink" opacity=".22"/>
            <rect width="154" height="28" rx="5" class="fill-mark"/>
            <rect width="12" height="28" rx="4" class="fill-ink"/>
            <rect x="40" y="6" width="78" height="16" rx="2" class="fill-paper"/>
            <path d="M152 0h18l16 7v14l-16 7h-18z" class="fill-ink"/>
            <path d="M186 8l16 3v7l-16 2z" fill="#d9bd34"/>
        </g>
    </g>

    {{-- Sticky note --}}
    <g transform="translate(462 268) rotate(-6)">
        <path d="M4 6h78v78H4z" class="fill-ink" opacity=".22"/>
        <path d="M0 0h78v62L62 78H0z" fill="#d99a86"/><path d="M78 62H62v16z" class="fill-clay"/>
        <g fill="none" class="stroke-ink" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m12 20 4 5 8-10M12 40l4 5 8-10M32 21h32M32 41h24"/><path d="M12 56h10v10H12zM32 61h20"/></g>
    </g>
</svg>
@break

@case('composer')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-mat"/>
    <path d="M23 11h42v62H23z" class="fill-ink" opacity=".25"/><path d="M20 8h42v62H20z" class="fill-paper"/>
    <path d="M26 15h22v4H26z" class="fill-ink"/><path d="M26 24h30v10H26zM26 54h30v10H26z" class="fill-print"/>
    <path d="M26 39h30v10H26z" fill="none" class="stroke-control" stroke-dasharray="3 2"/>
    <g transform="rotate(6 60 44)"><path d="M46 40h34v13H46z" class="fill-ink" opacity=".3"/><path d="M44 37h34v13H44z" class="fill-clay"/><path d="M49 41h18v2H49zM49 45h24v2H49z" class="fill-paper"/></g>
</svg>
@break

@case('pdf-check')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-denim"/>
    <path d="M25 11h42v62H25z" class="fill-ink" opacity=".25"/><path d="M22 8h32l10 10v52H22z" class="fill-paper"/><path d="M54 8v10h10z" class="fill-print"/>
    <path d="M28 22h20v4H28zM28 32h29v3H28zM28 40h24v3H28zM28 48h29v3H28zM28 56h18v3H28z" class="fill-print"/>
    <path d="m68 60 14 14" class="stroke-ink" stroke-width="7" stroke-linecap="round"/>
    <circle cx="59" cy="49" r="14" class="fill-field stroke-ink" stroke-width="4"/><path d="M50 45h18v8H50z" class="fill-mark"/><path d="M53 48h12v2H53z" class="fill-ink"/>
</svg>
@break

@case('profile-check')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-tan"/>
    <path d="M24 14h50v62H24z" class="fill-ink" opacity=".22"/><rect x="21" y="10" width="50" height="62" rx="3" fill="#7a5533"/>
    <path d="M26 17h40v50H26z" class="fill-paper"/><rect x="35" y="6" width="22" height="9" rx="2" class="fill-ink-2"/>
    <g fill="none" class="stroke-good" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m31 27 3 3 5-6M31 40l3 3 5-6"/></g><path d="M31 50h7v7h-7z" fill="none" class="stroke-control" stroke-width="1.5"/>
    <path d="M44 26h17v3H44zM44 39h13v3H44zM44 52h16v3H44z" class="fill-print"/>
</svg>
@break

@case('upload')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-clay"/>
    <path d="M14 22h24l6 7h38v44H14z" fill="#a4814f"/>
    <g transform="rotate(-5 48 34)"><path d="M29 9h40v50H29z" class="fill-paper"/><path d="M35 16h18v4H35z" class="fill-ink"/><path d="M35 25h28v3H35zM35 32h24v3H35z" class="fill-print"/></g>
    <path d="M10 40h76l-5 33H15z" class="fill-kraft"/><path d="M20 47h18v8H20z" class="fill-paper"/>
</svg>
@break

@case('experience')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-denim"/>
    <path d="M20 31h60v37H20z" class="fill-ink" opacity=".25"/>
    <path d="M38 25v-6a4 4 0 0 1 4-4h12a4 4 0 0 1 4 4v6" fill="none" class="stroke-ink" stroke-width="4"/>
    <rect x="16" y="25" width="64" height="41" rx="4" fill="#8a5a36"/><path d="M16 29a4 4 0 0 1 4-4h56a4 4 0 0 1 4 4v12L52 48h-8L16 41z" fill="#a8713f"/>
    <rect x="43" y="42" width="10" height="11" rx="1.5" class="fill-mark"/><path d="M47 46h2v4h-2z" class="fill-ink"/>
    <path d="M22 31h9v6h-9z" class="fill-paper"/>
</svg>
@break

@case('project')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-clay"/>
    <path d="M22 17h58v42H22z" class="fill-ink" opacity=".25"/>
    <rect x="19" y="13" width="58" height="42" rx="3" class="fill-ink"/><path d="M23 17h50v34H23z" class="fill-paper"/>
    <path d="M23 17h50v6H23z" class="fill-denim"/><path d="M27 28h18v3H27zM31 34h20v3H31zM31 40h13v3H31z" class="fill-print"/><path d="M53 34h14v3H53z" class="fill-mark"/>
    <path d="M56 28h11v3H56zM27 46h9v2h-9z" class="fill-good"/>
    <path d="M11 55h74l-5 9H16z" class="fill-print"/><path d="M40 55h16v3H40z" class="fill-control"/>
</svg>
@break

@case('education')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-mat"/>
    <path d="M22 60h56v13H22z" class="fill-ink" opacity=".25"/>
    <rect x="18" y="58" width="58" height="12" rx="2" class="fill-clay"/><path d="M24 61h52v6H24z" class="fill-paper"/>
    <rect x="22" y="46" width="52" height="12" rx="2" class="fill-denim"/><path d="M22 49h46v6H22z" class="fill-paper"/>
    <path d="M33 29v11c0 4 30 4 30 0V29z" class="fill-ink-2"/><path d="M48 12 82 26 48 40 14 26z" class="fill-ink"/>
    <path d="M48 26 74 30v12" fill="none" class="stroke-mark" stroke-width="2"/><path d="M71 41h6l1 9h-8z" class="fill-mark"/>
</svg>
@break

@case('skill')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-tan"/>
    <ellipse cx="51" cy="71" rx="22" ry="4" class="fill-ink" opacity=".25"/>
    <g transform="rotate(-12 40 44)"><path d="M36 18h8v36h-8z" class="fill-mark"/><path d="m36 18 4-9 4 9z" class="fill-paper"/><path d="m38.5 12.5 1.5-3.5 1.5 3.5z" class="fill-ink"/></g>
    <path d="M45 10h7v44h-7z" class="fill-clay"/><path d="M45 10h7v6h-7z" class="fill-ink"/>
    <g transform="rotate(13 58 44)"><path d="M55 14h10v40H55z" class="fill-paper"/><path d="M55 20h5M55 26h3M55 32h5M55 38h3" class="stroke-ink" stroke-width="1.5"/></g>
    <path d="M31 38h36l-3 33H34z" class="fill-denim"/><path d="M32 46h34l-.7 7H32.7z" class="fill-paper"/>
</svg>
@break

@case('certificate')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-plum"/>
    <path d="M18 17h66v46H18z" class="fill-ink" opacity=".25"/><path d="M15 13h66v46H15z" class="fill-paper"/>
    <path d="M19 17h58v38H19z" fill="none" class="stroke-kraft" stroke-width="1.5"/>
    <path d="M32 24h32v4H32z" class="fill-ink"/><path d="M27 34h30v3H27zM27 41h24v3H27z" class="fill-print"/>
    <path d="m60 52-3 20 8-5 8 5-3-20z" class="fill-clay"/><circle cx="65" cy="48" r="10" class="fill-mark"/><circle cx="65" cy="48" r="6" fill="none" class="stroke-ink" stroke-width="1.5"/>
</svg>
@break

@case('profile')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-mat"/>
    <path d="M36 0h7l5 17-5 3zM60 0h-7l-5 17 5 3z" class="fill-clay"/>
    <rect x="23" y="23" width="56" height="48" rx="4" class="fill-ink" opacity=".25"/><rect x="20" y="19" width="56" height="48" rx="4" class="fill-paper"/>
    <rect x="41" y="15" width="14" height="8" rx="2" class="fill-print"/>
    <path d="M26 30h18v26H26z" class="fill-denim"/><circle cx="35" cy="39" r="5" class="fill-paper"/><path d="M27 56c0-7 3-10 8-10s8 3 8 10z" class="fill-paper"/>
    <path d="M50 31h20v4H50z" class="fill-ink"/><path d="M50 40h17v3H50zM50 47h20v3H50zM50 54h12v3H50z" class="fill-print"/>
</svg>
@break

@case('docs')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-denim"/>
    <path d="M17 18h64v50H17z" class="fill-ink" opacity=".25"/>
    <path d="M13 16h70v50H13z" class="fill-clay"/><path d="M17 13c12-3 24-2 31 4 7-6 19-7 31-4v48c-12-3-24-2-31 3-7-5-19-6-31-3z" class="fill-paper"/><path d="M48 17v47" class="stroke-print" stroke-width="2"/>
    <path d="M23 23h16v3H23z" class="fill-ink"/><path d="M23 31h19v3H23zM23 38h15v3H23zM23 45h19v3H23zM54 23h19v3H54zM54 38h19v3H54zM54 45h13v3H54z" class="fill-print"/>
    <path d="M53 29h17v7H53z" class="fill-mark"/><path d="M54 31h15v3H54z" class="fill-ink-3"/><path d="M66 8h8v18l-4-4-4 4z" class="fill-good"/>
</svg>
@break

@case('agent')
<svg viewBox="0 0 96 80" class="{{ $class ?? '' }}" aria-hidden="true">
    <rect width="96" height="80" rx="4" class="fill-plum"/>
    <path d="M17 14h44v26H33l-9 9v-9h-7z" class="fill-ink" opacity=".25"/><path d="M14 10h44v26H30l-9 9v-9h-7z" class="fill-paper"/>
    <path d="M20 17h30v3H20zM20 24h22v3H20z" class="fill-print"/>
    <path d="M41 39h44v26h-5v9l-9-9H41z" class="fill-ink" opacity=".25"/><path d="M38 35h44v26h-5v9l-9-9H38z" class="fill-mark"/>
    <g fill="none" class="stroke-ink" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m44 44 3 3 5-6M44 53l3 3 5-6"/></g><path d="M57 43h19v3H57zM57 52h14v3H57z" class="fill-ink"/>
</svg>
@break

@endswitch
