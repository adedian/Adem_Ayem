/* Simpan Pinjam Adem_Ayem — formulir Biaya: tambah / hapus baris uraian dan hitung total otomatis.
   Server tetap menghitung ulang dan memvalidasi (total = jumlah uraian); ini hanya bantuan di layar. Tanpa inline script (CSP). */
(function () {
    'use strict';

    function digits(text) { return String(text || '').replace(/\D+/g, ''); }

    function fmt(n) {
        return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function init(form) {
        var body = form.querySelector('[data-lines-body]');
        var tpl = form.querySelector('[data-line-template]');
        var addBtn = form.querySelector('[data-line-add]');
        var total = form.querySelector('[data-lines-total]');
        if (!body || !tpl || !total) { return; }
        var next = body.querySelectorAll('[data-line]').length + 100;   // indeks baru tak bentrok dengan baris dari server

        function renumber() {
            var rows = body.querySelectorAll('[data-line]');
            rows.forEach(function (r, i) {
                var no = r.querySelector('[data-line-no]');
                if (no) { no.textContent = String(i + 1); }
                var rm = r.querySelector('[data-line-remove]');
                if (rm) { rm.hidden = rows.length === 1; }   // minimal satu baris
            });
        }

        function recompute() {
            var sum = 0;
            body.querySelectorAll('[data-line-amount]').forEach(function (i) {
                var d = digits(i.value);
                if (d !== '') { sum += parseInt(d, 10); }
            });
            total.value = sum > 0 ? fmt(sum) : '';
        }

        function addRow() {
            var html = tpl.innerHTML.replace(/__i__/g, String(next++));
            var holder = document.createElement('tbody');
            holder.innerHTML = html;
            var row = holder.querySelector('[data-line]');
            body.appendChild(row);
            if (window.AdemMoney) { window.AdemMoney.scan(row); }
            renumber();
            var first = row.querySelector('input');
            if (first) { first.focus(); }
        }

        if (addBtn) { addBtn.addEventListener('click', addRow); }
        form.addEventListener('click', function (e) {
            var rm = e.target.closest ? e.target.closest('[data-line-remove]') : null;
            if (!rm || !form.contains(rm)) { return; }
            var row = rm.closest('[data-line]');
            if (row && body.querySelectorAll('[data-line]').length > 1) {
                row.remove();
                renumber();
                recompute();
            }
        });
        form.addEventListener('input', function (e) {
            if (e.target && e.target.matches && e.target.matches('[data-line-amount]')) { recompute(); }
        });
        // Enter di kolom uraian tidak boleh mengirim formulir tanpa sengaja
        body.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && e.target && e.target.tagName === 'INPUT') { e.preventDefault(); }
        });

        renumber();
        recompute();
    }

    function boot() {
        document.querySelectorAll('[data-expense-form]').forEach(init);
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
