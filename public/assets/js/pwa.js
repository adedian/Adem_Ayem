/* PWA: pendaftaran service worker, tombol "Pasang aplikasi", dan tombol "Coba lagi" halaman offline.
 * Tanpa dependensi, tanpa inline script (CSP). Alamat service worker datang dari data-sw pada tag <script>. */
(function () {
    'use strict';

    var script = document.currentScript;
    var swUrl = script ? script.getAttribute('data-sw') : null;

    // ---- Service worker (hanya HTTPS atau localhost; di luar itu browser menolak sendiri) ----
    if ('serviceWorker' in navigator && swUrl) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register(swUrl).catch(function () { /* aplikasi tetap jalan tanpa PWA */ });
        });
    }

    // ---- Pembaruan otomatis (aplikasi terpasang bisa hidup berhari-hari tanpa memuat halaman baru) ----
    // Versi server diperiksa saat aplikasi dibuka lagi dan tiap 5 menit. Bila berbeda, halaman dimuat ulang sendiri
    // selama tidak ada isian yang sedang dikerjakan; bila ada, muncul tombol "Perbarui" dan isian tidak disentuh.
    var versionUrl = script ? script.getAttribute('data-version') : null;
    var build = script ? script.getAttribute('data-build') : null;
    var TRIED = 'aa-build-tried';
    var dirty = false;
    var pending = null;
    var lastCheck = Date.now();

    function markDirty(event) {
        var form = event.target instanceof Element ? event.target.closest('form') : null;
        if (form && form.method === 'post') { dirty = true; }
    }
    document.addEventListener('input', markDirty, true);
    document.addEventListener('change', markDirty, true);

    /** Sedang mengisi, membaca pesan galat formulir, atau membuka jendela: jangan dimuat ulang tanpa diminta. */
    function busy() {
        var focused = document.activeElement;
        return dirty
            || !!(focused && focused.matches('input, textarea, select'))
            || !!document.querySelector('.pvmodal, dialog[open], .field--error, .alert--danger, body.drawer-open');
    }

    // replace() alih-alih reload(): selalu permintaan GET, tidak pernah mengirim ulang formulir.
    function refresh() {
        try { window.sessionStorage.setItem(TRIED, pending); } catch (e) { /* mode privat */ }
        window.location.replace(window.location.href.split('#')[0]);
    }

    function offer() {
        if (document.querySelector('.app-update')) { return; }
        var bar = document.createElement('div');
        bar.className = 'app-update';
        bar.setAttribute('role', 'status');
        var text = document.createElement('span');
        text.textContent = 'Versi baru aplikasi tersedia.';
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn--sm';
        button.textContent = 'Perbarui';
        button.addEventListener('click', refresh);
        bar.appendChild(text);
        bar.appendChild(button);
        document.body.appendChild(bar);
    }

    function apply() {
        var tried = null;
        try { tried = window.sessionStorage.getItem(TRIED); } catch (e) { /* mode privat */ }
        // Sudah dimuat ulang untuk versi ini tetapi server masih berbeda: cukup tawarkan, jangan berputar terus.
        if (!busy() && tried !== pending) { refresh(); } else { offer(); }
    }

    function checkVersion() {
        if (!versionUrl || !build || !window.fetch || navigator.onLine === false || Date.now() - lastCheck < 30000) { return; }
        lastCheck = Date.now();
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.getRegistration().then(function (reg) { if (reg) { reg.update().catch(function () {}); } });
        }
        fetch(versionUrl, { cache: 'no-store', credentials: 'same-origin' })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) {
                if (data && data.build && data.build !== build) { pending = data.build; apply(); }
            })
            .catch(function () { /* offline atau hosting membalas halaman lain: dicoba lagi nanti */ });
    }

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') { checkVersion(); } else if (pending && !busy()) { refresh(); }
    });
    window.addEventListener('pageshow', function (event) { if (event.persisted) { lastCheck = 0; checkVersion(); } });
    window.setInterval(function () { if (document.visibilityState === 'visible') { checkVersion(); } }, 5 * 60 * 1000);

    // ---- Tombol "Coba lagi" di halaman offline ----
    document.addEventListener('click', function (event) {
        var target = event.target;
        if (target instanceof Element && target.closest('[data-reload]')) { window.location.reload(); }
    });

    // ---- Pasang aplikasi ----
    var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    var boxes = document.querySelectorAll('[data-pwa-box]');
    var deferred = null;

    function show(selector) {
        boxes.forEach(function (box) {
            box.hidden = false;
            box.querySelectorAll('[data-pwa-install], [data-pwa-ios]').forEach(function (el) { el.hidden = !el.matches(selector); });
        });
    }
    function hideAll() { boxes.forEach(function (box) { box.hidden = true; }); }

    if (standalone || !boxes.length) { return; }

    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        deferred = event;
        show('[data-pwa-install]');
    });
    window.addEventListener('appinstalled', function () { deferred = null; hideAll(); });

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!(target instanceof Element) || !target.closest('[data-pwa-install]') || !deferred) { return; }
        var prompt = deferred;
        deferred = null;
        prompt.prompt();
        prompt.userChoice.then(hideAll, hideAll);
    });

    // iPhone/iPad (Safari) tidak punya beforeinstallprompt: tampilkan petunjuk manual.
    var ua = window.navigator.userAgent;
    var ios = /iphone|ipad|ipod/i.test(ua) || (/macintosh/i.test(ua) && window.navigator.maxTouchPoints > 1);
    if (ios) { show('[data-pwa-ios]'); }
})();
