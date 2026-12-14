<?php /** Animasi pembuka bertema simpan pinjam: koin masuk ke tangan (simpan), berpindah ke tangan lain (pinjam), lalu logo. Murni CSS; js/splash.js hanya memutuskan perlu tampil atau tidak. */ ?>
<div class="splash" id="splash" role="presentation" aria-hidden="true">
    <div class="splash__box">
        <div class="splash__stage">
            <svg class="splash__scene" viewBox="0 0 240 180" width="260" height="195" focusable="false">
                <defs>
                    <linearGradient id="spCoin" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#FFE27A"/><stop offset="1" stop-color="#F2A900"/></linearGradient>
                </defs>
                <circle class="sp-glow" cx="120" cy="108" r="64"/>
                <g transform="translate(240 0) scale(-1 1)"><g class="sp-hand sp-hand--r"><g class="sp-hand-body"><path class="sp-arm" d="M2 178 L46 158"/><ellipse class="sp-palm" cx="64" cy="151" rx="27" ry="13" transform="rotate(-18 64 151)"/><path class="sp-finger" d="M82 144 Q102 142 113 127"/><path class="sp-finger" d="M85 151 Q108 152 119 140"/><path class="sp-finger" d="M82 157 Q102 162 114 153"/><path class="sp-finger" d="M60 141 Q74 121 96 119"/></g></g></g>
                <g class="sp-hand sp-hand--l"><g class="sp-hand-body"><path class="sp-arm" d="M2 178 L46 158"/><ellipse class="sp-palm" cx="64" cy="151" rx="27" ry="13" transform="rotate(-18 64 151)"/><path class="sp-finger" d="M82 144 Q102 142 113 127"/><path class="sp-finger" d="M85 151 Q108 152 119 140"/><path class="sp-finger" d="M82 157 Q102 162 114 153"/><path class="sp-finger" d="M60 141 Q74 121 96 119"/></g></g>
                <g class="sp-coin sp-coin--1"><circle cx="120" cy="118" r="15"/><circle class="sp-rim" cx="120" cy="118" r="11"/><text font-size="9" x="120" y="123" text-anchor="middle">Rp</text></g>
                <g class="sp-coin sp-coin--2"><circle cx="112" cy="116" r="15"/><circle class="sp-rim" cx="112" cy="116" r="11"/><text font-size="9" x="112" y="120" text-anchor="middle">Rp</text></g>
                <g class="sp-coin sp-coin--3"><circle cx="128" cy="116" r="15"/><circle class="sp-rim" cx="128" cy="116" r="11"/><text font-size="9" x="128" y="120" text-anchor="middle">Rp</text></g>
                <g class="sp-coin sp-coin--move"><circle cx="80" cy="120" r="15"/><circle class="sp-rim" cx="80" cy="120" r="11"/><text font-size="9" x="80" y="124" text-anchor="middle">Rp</text></g>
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
