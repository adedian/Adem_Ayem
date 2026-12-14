/* Animasi pembuka. Dimuat SINKRON di <head> (kecil) agar keputusan diambil sebelum halaman tergambar.
 * Aturan: animasi tampil setiap aplikasi dibuka (tab atau jendela PWA baru) DAN setiap halaman dimuat ulang (refresh), baik sudah
 * login maupun belum. Perpindahan halaman biasa di dalam sesi yang sama (klik menu, kirim formulir, tombol kembali) tidak mengulangnya.
 * Tanpa JavaScript animasi tetap jalan sendiri lewat CSS dan hilang sendiri; penyimpanan yang tak bisa dipakai (mode privat)
 * berarti animasi tampil seperti biasa. */
(function () {
    'use strict';
    var KEY = 'aa-splash-v2';
    var root = document.documentElement;
    var reload = false;
    try {
        var nav = window.performance && performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
        reload = nav ? nav.type === 'reload' : !!(window.performance && performance.navigation && performance.navigation.type === 1);
    } catch (e) { /* anggap bukan refresh */ }
    try {
        if (!reload && window.sessionStorage.getItem(KEY) === '1') { root.className += ' no-splash'; return; }
        window.sessionStorage.setItem(KEY, '1');
    } catch (e) { /* tampilkan saja */ }
})();
