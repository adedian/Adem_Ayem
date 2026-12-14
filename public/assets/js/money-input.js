/* Simpan Pinjam Adem_Ayem — kolom nominal rupiah: titik pemisah ribuan muncul otomatis saat mengetik.
   Berlaku untuk setiap <input data-money>. Tampilan "1.000.000"; saat formulir dikirim, titiknya dibuang sehingga server
   menerima angka bersih ("1000000"). Nilai yang sudah terisi (ubah draft, kesalahan validasi) ikut diformat.
   Tanpa dependensi, tanpa inline script (CSP). */
(function () {
    'use strict';

    function digitsOf(text) {
        return String(text || '').replace(/\D+/g, '');
    }

    function group(digits) {
        // buang nol di depan (kecuali satu angka "0"), lalu kelompokkan tiga-tiga dari kanan
        digits = digits.replace(/^0+(?=\d)/, '');
        return digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function prepare(input) {
        if (input.__money) { return; }
        input.__money = true;
        var max = parseInt(input.getAttribute('maxlength') || '15', 10);
        if (!(max > 0)) { max = 15; }
        input.setAttribute('data-digits', String(max));
        // maxlength asli menghitung angka saja; tampilan bertitik lebih panjang
        input.setAttribute('maxlength', String(max + Math.floor((max - 1) / 3)));
        input.setAttribute('inputmode', 'numeric');
        input.setAttribute('autocomplete', 'off');
        format(input, false);
    }

    function format(input, keepCaret) {
        var raw = input.value;
        var caret = keepCaret && typeof input.selectionStart === 'number' ? input.selectionStart : null;
        var digitsBeforeCaret = caret === null ? 0 : digitsOf(raw.slice(0, caret)).length;
        var max = parseInt(input.getAttribute('data-digits') || '15', 10);
        var digits = digitsOf(raw).slice(0, max);
        var next = digits === '' ? '' : group(digits);
        if (next === raw) { return; }
        input.value = next;
        if (caret !== null && document.activeElement === input && input.setSelectionRange) {
            // letakkan kursor setelah angka yang sama banyaknya dengan sebelum diformat ulang
            var pos = 0, seen = 0;
            while (pos < next.length && seen < digitsBeforeCaret) {
                if (/\d/.test(next.charAt(pos))) { seen++; }
                pos++;
            }
            input.setSelectionRange(pos, pos);
        }
    }

    function scan(root) {
        var list = (root || document).querySelectorAll('input[data-money]');
        for (var i = 0; i < list.length; i++) { prepare(list[i]); format(list[i], false); }
    }

    document.addEventListener('input', function (e) {
        var t = e.target;
        if (t && t.matches && t.matches('input[data-money]')) {
            prepare(t);
            format(t, true);
        }
    });

    // Dikirim ke server sebagai angka bersih. Pendengar fase tangkap berjalan sebelum pengendali lain (konfirmasi, status memuat).
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.querySelectorAll) { return; }
        var list = form.querySelectorAll('input[data-money]');
        for (var i = 0; i < list.length; i++) {
            list[i].value = digitsOf(list[i].value);
        }
        // bila pengiriman dibatalkan (mis. konfirmasi ditolak), tampilkan kembali bertitik
        setTimeout(function () { scan(form); }, 80);
    }, true);

    // Setelah submit ditahan (konfirmasi dibatalkan) atau halaman dipulihkan dari riwayat, tampilkan kembali bertitik.
    window.addEventListener('pageshow', function () { scan(document); });
    document.addEventListener('focusin', function (e) {
        if (e.target && e.target.matches && e.target.matches('input[data-money]')) { prepare(e.target); format(e.target, false); }
    });
    document.addEventListener('DOMContentLoaded', function () { scan(document); });
    if (document.readyState !== 'loading') { scan(document); }

    // Baris yang ditambahkan lewat skrip (mis. uraian biaya) juga diformat.
    window.AdemMoney = { scan: scan, format: function (n) { return group(digitsOf(String(n))); } };
})();
