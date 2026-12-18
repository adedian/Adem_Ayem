/* Formulir Bayar Angsuran: daftar SEMUA cicilan yang bisa dibayar anggota (dari /api/tagihan-angsuran), satu baris per cicilan dengan
   kotak centang dan jumlah bayarnya sendiri. Pencatat memilih cicilan mana yang dibayar (satu, beberapa, atau sebagian); total, rincian,
   dan kekurangan terhadap tagihan dihitung otomatis. Yang dikirim ke server: pick[idCicilan]=1 dan pay[idCicilan]=jumlah.
   Server memeriksa ulang semuanya (cicilan milik anggota itu, masih ada sisa, tidak melebihi sisa). Tanpa inline script (CSP). */
(function () {
    'use strict';
    var form = document.querySelector('[data-due-form]');
    if (!form) { return; }
    var box = form.querySelector('[data-due-box]');
    var member = form.querySelector('[name="member_id"]');
    var month = form.querySelector('[name="period_month_id"]');
    var total = form.querySelector('[name="amount"]');
    if (!box || !member || !month) { return; }

    var url = box.getAttribute('data-url') || '';
    var except = box.getAttribute('data-except') || '';
    var picked = {};      // pilihan awal dari server (ubah draft / galat validasi): idCicilan => jumlah
    try { picked = JSON.parse(box.getAttribute('data-picked') || '{}') || {}; } catch (e) { picked = {}; }
    var prefill = parseInt(box.getAttribute('data-prefill') || '0', 10) || 0;   // jumlah dari halaman Tagihan: pilih cicilan tertua dulu
    var timer = null;
    var seq = 0;
    var last = null;      // jawaban server terakhir
    var rows = {};        // idCicilan => { item, cb, input, warn }
    var summary = null;   // elemen rincian + total (diperbarui tanpa membangun ulang daftar)
    var first = true;

    function rupiah(n) { return 'Rp' + Math.max(0, Math.round(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
    function digits(v) { return parseInt(String(v || '').replace(/\D/g, ''), 10) || 0; }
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
    function name(it) { return 'Pinjaman ' + rupiah(it.principal) + ' (' + it.loan_date_label + ') · cicilan ke-' + it.seq; }

    /** Cicilan yang dicentang beserta jumlahnya. */
    function chosen() {
        var out = [];
        Object.keys(rows).forEach(function (id) {
            var r = rows[id];
            if (r.cb.checked) { out.push({ it: r.item, amount: digits(r.input.value), row: r }); }
        });
        return out;
    }

    /** Teks rincian untuk kotak konfirmasi sebelum menyimpan. */
    function detailText() {
        var c = chosen();
        if (c.length === 0) { return ''; }
        var sum = 0;
        var lines = c.map(function (x) {
            sum += x.amount;
            return '- ' + name(x.it) + ': ' + rupiah(x.amount) + (x.amount < x.it.room ? ' (sebagian)' : '');
        });
        return '\n\nRincian cicilan yang dibayar:\n' + lines.join('\n') + '\n\nTotal pembayaran: ' + rupiah(sum);
    }

    function updateConfirm() {
        var base = detailText();
        form.querySelectorAll('button[type="submit"]').forEach(function (b) {
            if (!b.hasAttribute('data-confirm-base')) {
                b.setAttribute('data-confirm-base', b.getAttribute('data-confirm') || (b.value === 'draft' ? 'Simpan pembayaran ini sebagai draft?' : 'Simpan pembayaran ini?'));
            }
            b.setAttribute('data-confirm', b.getAttribute('data-confirm-base') + base);
        });
    }

    /** Hitung ulang total, rincian, dan peringatan. Tidak menyentuh daftar cicilan (fokus ketikan aman). */
    function recalc() {
        if (!summary) { return; }
        var c = chosen();
        var sum = 0;
        var bad = false;
        Object.keys(rows).forEach(function (id) {
            var r = rows[id];
            var over = r.cb.checked && digits(r.input.value) > r.item.room;
            var zero = r.cb.checked && digits(r.input.value) <= 0;
            r.warn.textContent = over ? 'Melebihi sisa tagihan (' + rupiah(r.item.room) + '). Kelebihan bayar tidak diterima.' : (zero ? 'Isi jumlah bayar.' : '');
            r.warn.hidden = !(over || zero);
            r.el.classList.toggle('is-picked', r.cb.checked);
            if (over || zero) { bad = true; }
        });
        summary.list.textContent = '';
        c.forEach(function (x) {
            sum += x.amount;
            var li = el('li', '', name(x.it) + ': ' + rupiah(x.amount) + (x.amount > 0 && x.amount < x.it.room ? ' (sebagian; sisa ' + rupiah(x.it.room - x.amount) + ')' : ''));
            summary.list.appendChild(li);
        });
        summary.listWrap.hidden = c.length === 0;
        summary.empty.hidden = c.length !== 0;
        summary.sum.textContent = rupiah(sum);
        if (total) { total.value = sum > 0 ? window.AdemMoney ? window.AdemMoney.format(sum) : String(sum) : ''; }

        summary.msg.textContent = '';
        var tagihan = last ? last.tagihan : 0;
        var kurang = Math.max(0, tagihan - sum);
        if (bad) {
            summary.msg.appendChild(el('div', 'alert alert--danger', 'Periksa jumlah bayar: ada cicilan yang kosong atau melebihi sisa tagihannya.'));
        } else if (c.length > 0 && tagihan > 0 && kurang > 0) {
            var warn = el('div', 'alert alert--warning');
            warn.setAttribute('role', 'alert');
            warn.appendChild(el('strong', '', 'Pembayaran belum mencukupi tagihan. Masih terdapat kekurangan sebesar ' + rupiah(kurang) + '.'));
            warn.appendChild(document.createElement('br'));
            warn.appendChild(document.createTextNode('Boleh hanya membayar sebagian cicilan yang dipilih. Sisa kewajiban baru berkurang setelah pembayaran divalidasi, dan cicilan tidak menjadi lunas sebelum seluruhnya terbayar.'));
            summary.msg.appendChild(warn);
        } else if (c.length > 0 && tagihan > 0 && sum === tagihan) {
            summary.msg.appendChild(el('div', 'alert alert--success', 'Pembayaran sesuai tagihan.'));
        } else if (c.length > 0 && tagihan > 0 && sum > tagihan) {
            summary.msg.appendChild(el('div', 'alert alert--success', 'Pembayaran melebihi tagihan sebesar ' + rupiah(sum - tagihan) + '; kelebihannya membayar cicilan yang belum jatuh tempo lebih awal.'));
        }
        updateConfirm();
    }

    function timingBadge(it) {
        var map = { 'menunggak': 'badge badge--bad', 'jatuh tempo': 'badge badge--warn', 'belum jatuh tempo': 'badge' };
        return el('span', map[it.timing] || 'badge', it.timing === 'menunggak' ? 'Menunggak (jatuh tempo ' + it.due_label + ')' : it.timing === 'jatuh tempo' ? 'Jatuh tempo ' + it.due_label : 'Belum jatuh tempo (' + it.due_label + ')');
    }

    function buildItem(it, on, amt) {
        var wrap = el('div', 'pick-item');
        var head = el('label', 'pick-item__head');
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.name = 'pick[' + it.installment_id + ']';
        cb.value = '1';
        cb.checked = on;
        head.appendChild(cb);
        var t = el('span', 'pick-item__title');
        t.appendChild(el('strong', '', 'Pinjaman ' + rupiah(it.principal)));
        t.appendChild(document.createTextNode(' · cair ' + it.loan_date_label + ' · ' + it.loan_no));
        head.appendChild(t);
        wrap.appendChild(head);

        var dl = el('dl', 'dl pick-item__dl');
        row(dl, 'Cicilan', 'ke-' + it.seq, true);
        row(dl, 'Jatuh tempo', it.due_label, false);
        row(dl, 'Angsuran', rupiah(it.amount_due), false);
        row(dl, 'Bunga angsuran', rupiah(it.interest_part), false);
        row(dl, 'Total tagihan', rupiah(it.amount_due), false);
        row(dl, 'Sudah dibayar', rupiah(it.paid + it.reserved), false);
        row(dl, 'Sisa tagihan', rupiah(it.room), true);
        wrap.appendChild(dl);

        var meta = el('div', 'pick-item__meta');
        meta.appendChild(timingBadge(it));
        meta.appendChild(el('span', 'badge' + (it.status === 'Belum dibayar' ? '' : ' badge--warn'), it.status + (it.reserved > 0 ? ' (ada pembayaran menunggu validasi ' + rupiah(it.reserved) + ')' : '')));
        wrap.appendChild(meta);

        var pay = el('div', 'pick-item__pay');
        var lab = el('label', '', 'Jumlah dibayar');
        var inp = document.createElement('input');
        inp.type = 'text';
        inp.className = 'input';
        inp.name = 'pay[' + it.installment_id + ']';
        inp.setAttribute('data-money', '');
        inp.setAttribute('inputmode', 'numeric');
        inp.setAttribute('maxlength', '15');
        inp.setAttribute('autocomplete', 'off');
        inp.setAttribute('aria-label', 'Jumlah dibayar untuk ' + name(it));
        inp.value = amt > 0 ? String(amt) : String(it.room);
        inp.disabled = !on;
        lab.appendChild(inp);
        pay.appendChild(lab);
        pay.appendChild(el('span', 'muted', 'Rupiah. Kurangi bila hanya dibayar sebagian.'));
        var warn = el('small', 'field__error');
        warn.hidden = true;
        pay.appendChild(warn);
        wrap.appendChild(pay);

        cb.addEventListener('change', function () {
            inp.disabled = !cb.checked;
            if (cb.checked && digits(inp.value) <= 0) { inp.value = String(it.room); if (window.AdemMoney) { window.AdemMoney.scan(wrap); } }
            recalc();
        });
        inp.addEventListener('input', recalc);
        inp.addEventListener('change', recalc);
        rows[it.installment_id] = { item: it, cb: cb, input: inp, warn: warn, el: wrap };
        return wrap;
    }

    function render() {
        box.textContent = '';
        rows = {};
        summary = null;
        if (!last) { box.hidden = true; updateConfirm(); return; }
        box.hidden = false;

        var dl = el('dl', 'dl');
        row(dl, 'Tagihan sampai ' + last.month_label, rupiah(last.tagihan), false);
        box.appendChild(dl);

        if (last.items.length === 0) {
            box.appendChild(el('div', 'alert alert--warning', 'Anggota ini tidak punya cicilan yang bisa dibayar pada ' + last.month_label + '. Pinjaman yang dicairkan bulan ini baru bisa dibayar bulan berikutnya, dan pinjaman harus sudah disetujui.'));
            updateConfirm();
            return;
        }
        if (last.tagihan === 0) {
            box.appendChild(el('div', 'alert alert--success', 'Tidak ada tagihan yang jatuh tempo sampai ' + last.month_label + '. Cicilan berikut boleh dibayar lebih awal.'));
        }

        // Pilihan awal: dari server (ubah draft / galat validasi); bila tidak ada dan datang dari halaman Tagihan, cicilan tertua dulu sampai jumlahnya.
        var initial = {};
        var hasPicked = Object.keys(picked).length > 0;
        if (hasPicked) {
            last.items.forEach(function (it) {
                if (picked[it.installment_id] !== undefined) { initial[it.installment_id] = digits(picked[it.installment_id]) || it.room; }
            });
        } else if (first && prefill > 0) {
            var left = prefill;
            last.items.forEach(function (it) {
                if (left > 0) { var take = Math.min(left, it.room); initial[it.installment_id] = take; left -= take; }
            });
        }
        first = false;
        picked = {};

        box.appendChild(el('p', 'muted', 'Centang cicilan yang dibayar sekarang (boleh satu, beberapa, atau sebagian). Setiap cicilan dicatat sendiri-sendiri.'));
        var list = el('div', 'pick-list');
        last.items.forEach(function (it) {
            var on = initial[it.installment_id] !== undefined;
            list.appendChild(buildItem(it, on, initial[it.installment_id] || 0));
        });
        box.appendChild(list);

        var sum = el('div', 'pick-summary');
        sum.appendChild(el('h3', 'pick-summary__title', 'Rincian pembayaran'));
        var empty = el('p', 'muted', 'Belum ada cicilan yang dipilih.');
        var listWrap = el('div');
        var ul = el('ul', 'plain-list');
        listWrap.appendChild(ul);
        sum.appendChild(empty);
        sum.appendChild(listWrap);
        var totalLine = el('p', 'pick-summary__total');
        totalLine.appendChild(document.createTextNode('Total pembayaran: '));
        var totalVal = el('strong', '', 'Rp0');
        totalLine.appendChild(totalVal);
        sum.appendChild(totalLine);
        var msg = el('div');
        msg.setAttribute('aria-live', 'polite');
        sum.appendChild(msg);
        box.appendChild(sum);
        summary = { list: ul, listWrap: listWrap, empty: empty, sum: totalVal, msg: msg };

        if (window.AdemMoney) { window.AdemMoney.scan(box); }
        recalc();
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
                    rows = {}; summary = null;
                    box.hidden = false;
                    box.textContent = '';
                    box.appendChild(el('div', 'alert alert--warning', (res.body && res.body.error) || 'Tagihan tidak bisa dihitung.'));
                    updateConfirm();
                    return;
                }
                render();
            })
            .catch(function () { if (mine === seq) { last = null; rows = {}; summary = null; box.hidden = true; } });
    }

    function schedule() { clearTimeout(timer); timer = setTimeout(load, 150); }

    // Ganti anggota atau bulan = daftar cicilan lain; pilihan lama tidak dibawa.
    member.addEventListener('change', function () { picked = {}; prefill = 0; schedule(); });
    month.addEventListener('change', function () { picked = {}; prefill = 0; schedule(); });

    // Cegah kirim bila belum ada cicilan dicentang (server tetap memeriksa).
    form.addEventListener('submit', function (e) {
        if (last && last.items.length > 0 && chosen().length === 0) {
            e.preventDefault();
            e.stopImmediatePropagation();
            if (summary) { summary.msg.textContent = ''; summary.msg.appendChild(el('div', 'alert alert--danger', 'Pilih minimal satu cicilan yang akan dibayar.')); summary.empty.scrollIntoView({ block: 'center' }); }
        }
    }, true);

    load();
})();
