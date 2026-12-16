/* Validasi massal: kotak centang per baris, pilih semua, penghitung terpilih, dan konfirmasi dengan jumlah. */
(function () {
    'use strict';
    var form = document.querySelector('[data-bulk-form]');
    if (!form) { return; }

    var master  = form.querySelector('[data-bulk-all]');
    var rows    = Array.prototype.slice.call(form.querySelectorAll('[data-bulk-row]'));
    var counter = form.querySelector('[data-bulk-count]');
    var button  = form.querySelector('[data-bulk-submit]');

    function update() {
        var checked = rows.filter(function (c) { return c.checked; }).length;
        if (counter) { counter.textContent = String(checked); }
        if (button) {
            button.disabled = checked === 0;
            button.setAttribute('data-confirm', 'Validasi ' + checked + ' transaksi terpilih? Yang disetujui langsung dihitung dalam saldo dan anggota diberi tahu. Yang tidak memenuhi syarat dilewati dan ditampilkan beserta alasannya.');
        }
        if (master) {
            master.checked = rows.length > 0 && checked === rows.length;
            master.indeterminate = checked > 0 && checked < rows.length;
        }
    }

    if (master) {
        master.addEventListener('change', function () {
            rows.forEach(function (c) { c.checked = master.checked; });
            update();
        });
    }
    rows.forEach(function (c) { c.addEventListener('change', update); });

    // Cegah kirim ganda (klik dua kali): sesudah terkirim, tombol dikunci.
    form.addEventListener('submit', function (event) {
        if (form.getAttribute('data-sent') === '1') { event.preventDefault(); return; }
        if (rows.every(function (c) { return !c.checked; })) { event.preventDefault(); return; }
        form.setAttribute('data-sent', '1');
        if (button) { button.disabled = true; }
    });

    // Halaman dipulihkan dari cache peramban (tombol Kembali): hitung ulang dari kotak yang tercentang.
    window.addEventListener('pageshow', function () { form.removeAttribute('data-sent'); update(); });
    update();
})();
