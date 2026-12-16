<?php
/** Animasi pembuka bertema tabungan: celengan kaca di lantai digital berpendar, koin emas masuk (simpan) lalu keluar melayang (pinjam), kemudian logo.
 *  Meniru suasana video referensi (latar biru gelap, jaringan titik, partikel, lantai kisi, pantulan). Murni CSS dan SVG, tanpa berkas video;
 *  js/splash.js hanya memutuskan perlu tampil atau tidak. */
?>
<div class="splash" id="splash" role="presentation" aria-hidden="true">
    <div class="sp2-bg">
        <svg class="sp2-net" viewBox="0 0 1280 720" preserveAspectRatio="xMidYMid slice" focusable="false">
            <g class="sp2-net__drift">
                <g class="sp2-net__lines">
                    <path d="M40 300 L150 250 L260 310 L360 230 L470 290 M150 250 L190 380 L260 310 M40 300 L120 400 L190 380 M360 230 L400 120 L470 290 M260 310 L330 400 L190 380"/>
                    <path d="M840 300 L930 240 L1030 300 L1130 210 L1250 270 M930 240 L960 130 L1130 210 M1030 300 L1090 400 L1190 360 L1250 270 M840 300 L900 400 L1090 400"/>
                    <path class="sp2-tri" d="M205 245 L330 300 L225 345 Z"/>
                    <path class="sp2-tri" d="M770 255 L850 235 L830 285 Z"/>
                </g>
                <g class="sp2-net__nodes">
                    <circle class="n1" cx="40" cy="300" r="4"/><circle class="n2" cx="150" cy="250" r="3"/><circle class="n3" cx="260" cy="310" r="4"/>
                    <circle class="n1" cx="360" cy="230" r="3"/><circle class="n2" cx="470" cy="290" r="3"/><circle class="n3" cx="190" cy="380" r="3"/>
                    <circle class="n1" cx="120" cy="400" r="3"/><circle class="n2" cx="400" cy="120" r="3"/><circle class="n3" cx="330" cy="400" r="3"/>
                    <circle class="n2" cx="840" cy="300" r="3"/><circle class="n3" cx="930" cy="240" r="4"/><circle class="n1" cx="1030" cy="300" r="3"/>
                    <circle class="n2" cx="1130" cy="210" r="4"/><circle class="n3" cx="1250" cy="270" r="3"/><circle class="n1" cx="960" cy="130" r="3"/>
                    <circle class="n2" cx="1090" cy="400" r="3"/><circle class="n3" cx="1190" cy="360" r="3"/><circle class="n1" cx="900" cy="400" r="3"/>
                </g>
            </g>
        </svg>
        <div class="sp2-dots"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
        <div class="sp2-horizon"></div>
        <div class="sp2-floor"><div class="sp2-floor__grid"></div></div>
    </div>

    <div class="splash__box">
        <div class="splash__stage">
            <svg class="splash__scene" viewBox="0 0 320 240" width="320" height="240" focusable="false">
                <defs>
                    <linearGradient id="spGlass" x1="0" y1="0" x2="1" y2="1">
                        <stop offset="0" stop-color="#E6F6FF" stop-opacity=".55"/>
                        <stop offset=".5" stop-color="#7CC4EE" stop-opacity=".22"/>
                        <stop offset="1" stop-color="#2E8FD0" stop-opacity=".34"/>
                    </linearGradient>
                    <linearGradient id="spCoin" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#FFE27A"/><stop offset="1" stop-color="#F2A900"/></linearGradient>
                    <radialGradient id="spInner" cx=".5" cy=".6" r=".6"><stop offset="0" stop-color="#FFC24A" stop-opacity=".9"/><stop offset="1" stop-color="#FFC24A" stop-opacity="0"/></radialGradient>
                    <radialGradient id="spPad" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#5CD8FF" stop-opacity=".55"/><stop offset="1" stop-color="#5CD8FF" stop-opacity="0"/></radialGradient>
                    <linearGradient id="spFade" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".95"/><stop offset=".75" stop-color="#fff" stop-opacity="0"/></linearGradient>
                    <mask id="spReflMask" maskUnits="userSpaceOnUse" x="0" y="0" width="320" height="240"><rect x="0" y="176" width="320" height="64" fill="url(#spFade)"/></mask>
                    <g id="spCoinShape"><circle r="16" fill="url(#spCoin)" stroke="#C98400" stroke-width="1.5"/><circle class="sp2-rim" r="11.5"/><text class="sp2-rp" font-size="10" y="3.6" text-anchor="middle">Rp</text></g>
                    <g id="spBillShape"><rect x="-21" y="-11" width="42" height="22" rx="3" stroke="#fff" stroke-opacity=".75" stroke-width="1.2"/><circle r="6" fill="none" stroke="#fff" stroke-opacity=".7" stroke-width="1.2"/><rect x="-17" y="-7" width="34" height="14" rx="2" fill="none" stroke="#fff" stroke-opacity=".35" stroke-width="1"/></g>
                    <clipPath id="spSlotClip"><rect x="0" y="-400" width="320" height="490"/></clipPath>

                    <g id="spPigShape">
                        <ellipse cx="160" cy="132" rx="62" ry="46" fill="url(#spGlass)" stroke="#BFE8FF" stroke-opacity=".85" stroke-width="2"/>
                        <path d="M118 112 Q132 92 160 90" fill="none" stroke="#fff" stroke-opacity=".7" stroke-width="3" stroke-linecap="round"/>
                        <path d="M205 150 Q196 168 172 172" fill="none" stroke="#fff" stroke-opacity=".28" stroke-width="3" stroke-linecap="round"/>
                        <rect x="130" y="166" width="16" height="24" rx="7" fill="url(#spGlass)" stroke="#BFE8FF" stroke-opacity=".8" stroke-width="2"/>
                        <rect x="176" y="166" width="16" height="24" rx="7" fill="url(#spGlass)" stroke="#BFE8FF" stroke-opacity=".8" stroke-width="2"/>
                        <path d="M196 94 L206 72 L220 98 Z" fill="url(#spGlass)" stroke="#BFE8FF" stroke-opacity=".8" stroke-width="2" stroke-linejoin="round"/>
                        <ellipse cx="226" cy="132" rx="14" ry="17" fill="url(#spGlass)" stroke="#BFE8FF" stroke-opacity=".9" stroke-width="2"/>
                        <ellipse cx="224" cy="126" rx="2.4" ry="3.6" fill="#0A3A66" fill-opacity=".7"/><ellipse cx="224" cy="139" rx="2.4" ry="3.6" fill="#0A3A66" fill-opacity=".7"/>
                        <circle cx="206" cy="116" r="3.2" fill="#0A3A66" fill-opacity=".85"/>
                        <path d="M98 128 Q84 124 88 112 Q92 104 100 110" fill="none" stroke="#BFE8FF" stroke-opacity=".85" stroke-width="2.5" stroke-linecap="round"/>
                        <rect x="144" y="86" width="34" height="6" rx="3" fill="#07304F" fill-opacity=".8" stroke="#BFE8FF" stroke-opacity=".7" stroke-width="1.2"/>
                    </g>
                </defs>

                <ellipse class="sp2-pad" cx="160" cy="196" rx="104" ry="17" fill="url(#spPad)"/>
                <ellipse class="sp2-ring" cx="160" cy="196" rx="70" ry="11" fill="none" stroke="#7DE3FF" stroke-width="2"/>

                <g class="sp2-refl" mask="url(#spReflMask)"><g transform="translate(0 392) scale(1 -1)"><g class="sp2-pig"><use href="#spPigShape"/></g></g></g>

                <g class="sp2-pig">
                    <use href="#spPigShape"/>
                    <ellipse class="sp2-inner" cx="160" cy="138" rx="44" ry="32" fill="url(#spInner)"/>
                </g>

                <g clip-path="url(#spSlotClip)">
                    <g class="sp2-it sp2-in sp2-in--1"><use href="#spCoinShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--2"><use href="#spCoinShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--3"><use class="sp2-bill sp2-bill--r" href="#spBillShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--4"><use href="#spCoinShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--5"><use href="#spCoinShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--6"><use class="sp2-bill sp2-bill--b" href="#spBillShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--7"><use href="#spCoinShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--8"><use href="#spCoinShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--9"><use class="sp2-bill sp2-bill--g" href="#spBillShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--10"><use href="#spCoinShape" x="161" y="60"/></g>
                    <g class="sp2-it sp2-in sp2-in--11"><use href="#spCoinShape" x="161" y="60"/></g>
                </g>
                <g class="sp2-it sp2-out sp2-out--1"><use href="#spCoinShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--2"><use href="#spCoinShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--3"><use class="sp2-bill sp2-bill--r" href="#spBillShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--4"><use href="#spCoinShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--5"><use href="#spCoinShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--6"><use class="sp2-bill sp2-bill--b" href="#spBillShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--7"><use href="#spCoinShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--8"><use href="#spCoinShape" x="161" y="72"/></g>
                <g class="sp2-it sp2-out sp2-out--9"><use class="sp2-bill sp2-bill--g" href="#spBillShape" x="161" y="72"/></g>
                <g class="sp2-spark"><path d="M161 68 L164 88 L161 108 L158 88 Z"/><path d="M141 88 L161 85 L181 88 L161 91 Z"/></g>
            </svg>
            <img class="splash__logo" src="<?= e(asset('img/logo.png')) ?>" width="128" height="128" alt="" decoding="async">
        </div>
        <div class="splash__caption">
            <span class="splash__words"><b class="splash__w1">Simpan</b><i></i><b class="splash__w2">Pinjam</b></span>
            <span class="splash__final"><strong class="splash__name"><?= e(config('app.short')) ?></strong><?php if ((string) config('app.tagline') !== ''): ?><small class="splash__tag"><?= e(config('app.tagline')) ?></small><?php endif; ?></span>
        </div>
        <span class="splash__bar"><span></span></span>
    </div>
</div>
