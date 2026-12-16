/* Formulir Bayar Angsuran: tagihan, jumlah dibayar, dan kekurangan dihitung otomatis dari data server (/api/tagihan-angsuran). */
(function () {
    'use strict';
    var form = document.querySelector('[data-due-form]');
    if (!form) { return; }
    var box = form.querySelector('[data-due-box]');
    var member = form.querySelector('[name="member_id"]');
    var month = form.querySelector('[name="period_month_id"]');
    var amount = form.querySelector('[name="amount"]');
    if (!box || !member || !month || !amount) { return; }

    var url = box.getAttribute('data-url') || '';
    var except = box.getAttribute('data-except') || '';
    var timer = null;
    var seq = 0;
    var last = null;   // jawaban server terakhir

    function rupiah(n) { return 'Rp' + Math.max(0, Math.round(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
    function paid() { return parseInt((amount.value || '').replace(/\D/g, ''), 10) || 0; }
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined) { e.textContent = text; }
        return e;
    }
    function row(dl, label, value, strong) {
        var d = el('div');
        d.appendChild(el('dt', '', label));
        var dd = el('dd');
        if (strong) { dd.appendChild(el('strong', '', value)); } else { dd.textContent = value; }
        d.appendChild(dd);
        dl.appendChild(d);
    }

    function render() {
        box.textContent = '';
        if (!last) { box.hidden = true; return; }
        box.hidden = false;
        var p = paid();
        var tagihan = last.tagihan;
        var kurang = Math.max(0, tagihan - p);

        var dl = el('dl', 'dl');
        row(dl, 'Tagihan sampai ' + last.month_label, rupiah(tagihan), false);
        row(dl, 'Jumlah dibayar', rupiah(p), false);
        row(dl, 'Kekurangan', rupiah(kurang), true);
        box.appendChild(dl);

        if (tagihan === 0) {
            box.appendChild(el('div', 'alert alert--success', 'Tidak ada tagihan yang jatuh tempo sampai ' + last.month_label + '.'
                + (last.outstanding > 0 ? ' Sisa cicilan berikutnya ' + rupiah(last.outstanding) + ' boleh dibayar lebih awal.' : '')));
        } else if (p > last.outstanding) {
            box.appendChild(el('div', 'alert alert--danger', 'Jumlah melebihi seluruh sisa cicilan (' + rupiah(last.outstanding) + '). Kelebihan bayar tidak diterima; kurangi jumlahnya.'));
        } else if (p > 0 && kurang > 0) {
            var warn = el('div', 'alert alert--warning');
            warn.setAttribute('role', 'alert');
            warn.appendChild(el('strong', '', 'Pembayaran belum mencukupi tagihan. Masih terdapat kekurangan sebesar ' + rupiah(kurang) + '.'));
            warn.appendChild(document.createElement('br'));
            warn.appendChild(document.createTextNode('Pembayaran sebagian tetap bisa disimpan. Sisa kewajiban baru berkurang setelah pembayaran divalidasi, dan status cicilan tidak menjadi lunas sebelum seluruhnya terbayar.'));
            box.appendChild(warn);
        } else if (p > 0 && p === tagihan) {
            box.appendChild(el('div', 'alert alert--success', 'Pembayaran sesuai tagihan.'));
        } else if (p > tagihan) {
            box.appendChild(el('div', 'alert alert--success', 'Pembayaran melebihi tagihan sebesar ' + rupiah(p - tagihan) + '; kelebihannya membayar cicilan berikutnya lebih awal.'));
        }

        if (last.lines.length > 0) {
            var det = el('details', 'disclosure');
            det.appendChild(el('summary', 'muted', 'Rincian tagihan (' + last.lines.length + ' cicilan)'));
            var ul = el('ul', 'plain-list');
            last.lines.forEach(function (l) {
                ul.appendChild(el('li', '', l.loan_no + ' · cicilan ke-' + l.seq + ' (' + l.due_label + '): ' + l.room_text));
            });
            det.appendChild(ul);
            box.appendChild(det);
        }
    }

    function load() {
        var m = member.value, b = month.value;
        if (!m || !b) { last = null; render(); return; }
        var mine = ++seq;
        var q = '?anggota=' + encodeURIComponent(m) + '&bulan=' + encodeURIComponent(b) + (except ? '&kecuali=' + encodeURIComponent(except) : '');
        fetch(url + q, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
            .then(function (res) {
                if (mine !== seq) { return; }   // jawaban basi
                last = res.ok ? res.body : null;
                if (!res.ok) {
                    box.hidden = false;
                    box.textContent = '';
                    box.appendChild(el('div', 'alert alert--warning', (res.body && res.body.error) || 'Tagihan tidak bisa dihitung.'));
                    return;
                }
                render();
            })
            .catch(function () { if (mine === seq) { last = null; box.hidden = true; } });
    }

    function schedule() { clearTimeout(timer); timer = setTimeout(load, 150); }

    member.addEventListener('change', schedule);
    month.addEventListener('change', schedule);
    amount.addEventListener('input', render);
    amount.addEventListener('change', render);
    load();
})();
