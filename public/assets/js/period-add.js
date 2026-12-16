/* Tambah Periode di filter laporan (Superadmin): pilih bulan awal (+ nama opsional), periode 12 bulan dibuat di server,
   langsung masuk ke daftar Periode dan terpilih, lalu laporan (layar, pratinjau PDF, Excel) mengikuti periode itu. */
(function () {
    'use strict';
    var trigger = document.querySelector('[data-period-add]');
    if (!trigger) { return; }

    var select = document.querySelector('select[name="periode"]');
    var form = select ? select.closest('form') : null;
    if (!select || !form) { return; }
    var url = trigger.getAttribute('data-period-url') || '';
    var root = null;
    var busy = false;

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined) { n.textContent = text; }
        return n;
    }

    function close() {
        if (!root) { return; }
        root.remove();
        root = null;
        document.body.classList.remove('pv-open');
        trigger.focus();
    }

    function open() {
        if (root) { return; }
        root = el('div', 'pvmodal');
        root.setAttribute('role', 'dialog');
        root.setAttribute('aria-modal', 'true');
        root.setAttribute('aria-label', 'Tambah Periode');
        var scrim = el('div', 'pvmodal__scrim');
        scrim.addEventListener('click', close);
        var box = el('div', 'pvmodal__box pvmodal__box--sm');
        var bar = el('div', 'pvmodal__bar');
        bar.appendChild(el('strong', 'pvmodal__title', 'Tambah Periode'));
        var x = el('button', 'icon-btn pvmodal__x', '×');
        x.type = 'button';
        x.setAttribute('aria-label', 'Tutup');
        x.addEventListener('click', close);
        bar.appendChild(x);

        var body = el('form', 'pvmodal__body form');
        body.noValidate = true;
        body.appendChild(el('p', 'muted', 'Periode berisi 12 bulan, dimulai dari bulan yang Anda pilih. Periode yang sudah ada tidak dibuat ganda.'));

        var f1 = el('div', 'field');
        var l1 = el('label', 'field__label', 'Bulan awal');
        l1.setAttribute('for', 'pa_start');
        var start = el('input', 'input');
        start.type = 'month';
        start.id = 'pa_start';
        start.required = true;
        start.placeholder = 'YYYY-MM';
        start.pattern = '\\d{4}-\\d{2}';
        f1.appendChild(l1);
        f1.appendChild(start);

        var f2 = el('div', 'field');
        var l2 = el('label', 'field__label', 'Nama periode (boleh dikosongkan)');
        l2.setAttribute('for', 'pa_name');
        var name = el('input', 'input');
        name.type = 'text';
        name.id = 'pa_name';
        name.maxLength = 100;
        name.placeholder = 'Otomatis dari rentang bulan';
        f2.appendChild(l2);
        f2.appendChild(name);

        var msg = el('div', 'alert alert--danger');
        msg.setAttribute('role', 'alert');
        msg.hidden = true;

        var foot = el('div', 'pvmodal__foot');
        var cancel = el('button', 'btn btn--secondary', 'Batal');
        cancel.type = 'button';
        cancel.addEventListener('click', close);
        var save = el('button', 'btn btn--primary', 'Tambah dan pilih');
        save.type = 'submit';
        foot.appendChild(cancel);
        foot.appendChild(save);

        body.appendChild(f1);
        body.appendChild(f2);
        body.appendChild(msg);
        body.appendChild(foot);
        box.appendChild(bar);
        box.appendChild(body);
        root.appendChild(scrim);
        root.appendChild(box);
        document.body.appendChild(root);
        document.body.classList.add('pv-open');
        start.focus();

        body.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) { return; }
            if (start.value.trim() === '') {
                msg.textContent = 'Pilih bulan awal periode.';
                msg.hidden = false;
                start.focus();
                return;
            }
            busy = true;
            save.disabled = true;
            msg.hidden = true;
            window.AdemAyem.request(url, { method: 'POST', json: { start: start.value.trim(), name: name.value.trim() } })
                .then(function (data) {
                    var value = String(data.value);
                    var opt = Array.prototype.filter.call(select.options, function (o) { return o.value === value; })[0];
                    if (!opt) {
                        opt = new Option(data.label + ' (aktif)', value);
                        select.add(opt, select.options[0] || null);   // periode baru paling atas, seperti urutan daftar
                    }
                    select.value = value;
                    close();
                    form.submit();   // laporan, pratinjau PDF, dan unduhan Excel mengikuti periode yang dipilih
                })
                .catch(function (err) {
                    msg.textContent = err && err.status ? err.message : 'Gagal menambah periode. Muat ulang halaman lalu coba lagi.';
                    msg.hidden = false;
                    busy = false;
                    save.disabled = false;
                });
        });
    }

    trigger.addEventListener('click', open);
    document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && root) { close(); } });
})();
