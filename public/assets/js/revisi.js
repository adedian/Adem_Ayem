/* Simpan Pinjam Adem_Ayem — skrip revisi: jendela cetak (PDF/Excel + pratinjau), pilihan tujuan pengumuman,
   keadaan memuat saat kirim formulir. Tanpa dependensi, tanpa inline script (CSP). */
(function () {
    'use strict';

    // Memberi tahu app.js bahwa [data-print] ditangani di sini (app.js hanya memanggil window.print() bila penanda ini tidak ada).
    window.__printModal = true;

    var body = document.body;

    /** Satu-satunya tempat HTML dari server sendiri (pratinjau cetak) dipasang ke halaman. */
    function showHtml(holder, html) {
        holder.innerHTML = html;
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined) { n.textContent = text; }
        return n;
    }

    // ------------------------------------------------------------------ jendela cetak
    var modal = null;
    var lastFocus = null;

    function closeModal() {
        if (!modal) { return; }
        modal.root.remove();   // modal = { root, main, foot } dari buildModal, bukan elemen DOM
        modal = null;
        body.classList.remove('pv-open', 'pv-printing');
        if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
    }

    function buildModal(title) {
        var root = el('div', 'pvmodal');
        root.setAttribute('role', 'dialog');
        root.setAttribute('aria-modal', 'true');
        root.setAttribute('aria-label', title);
        var scrim = el('div', 'pvmodal__scrim');
        scrim.setAttribute('data-pv-close', '');
        var box = el('div', 'pvmodal__box');
        var bar = el('div', 'pvmodal__bar');
        bar.appendChild(el('strong', 'pvmodal__title', title));
        var x = el('button', 'icon-btn pvmodal__x', '×');
        x.type = 'button';
        x.setAttribute('aria-label', 'Tutup');
        x.setAttribute('data-pv-close', '');
        bar.appendChild(x);
        var main = el('div', 'pvmodal__body');
        var foot = el('div', 'pvmodal__foot');
        box.appendChild(bar);
        box.appendChild(main);
        box.appendChild(foot);
        root.appendChild(scrim);
        root.appendChild(box);
        return { root: root, main: main, foot: foot };
    }

    function button(label, cls, onClick) {
        var b = el('button', 'btn ' + cls, label);
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }

    function link(label, cls, href) {
        var a = el('a', 'btn ' + cls, label);
        a.href = href;
        return a;
    }

    function withQuery(url, extra) {
        var q = new URLSearchParams(window.location.search);
        q.delete('page');
        Object.keys(extra || {}).forEach(function (k) { q.set(k, extra[k]); });
        var s = q.toString();
        return url + (s ? (url.indexOf('?') >= 0 ? '&' : '?') + s : '');
    }

    function printPreview() {
        body.classList.add('pv-printing');
        window.print();
        window.setTimeout(function () { body.classList.remove('pv-printing'); }, 300);
    }

    // Langkah 1: pilih PDF atau Excel. Langkah 2: pratinjau dengan tombol Cetak / Unduh.
    function openPrint(btn) {
        if (modal) { return; }
        lastFocus = btn;
        var previewUrl = btn.getAttribute('data-print-preview');   // ada = laporan tabel dari server
        var pdfUrl = btn.getAttribute('data-print-pdf');
        var xlsxUrl = btn.getAttribute('data-print-xlsx');          // ada = pengguna boleh mengunduh Excel
        var m = buildModal('Cetak');
        modal = m;
        body.appendChild(m.root);
        body.classList.add('pv-open');

        if (!previewUrl) {
            // Halaman tanpa laporan tabel (formulir anggota, pencairan, dst.): pratinjau salinan isi halaman. Excel memakai tautan unduhan di halaman bila ada.
            var existing = document.querySelector('.content a.btn[href*="/unduh"]');
            xlsxUrl = existing ? existing.getAttribute('href') : null;
        }
        if (btn.hasAttribute('data-print-pdf-first') && pdfUrl) {
            // Jasa Pinjaman dan Kas SHU: Cetak membuka PRATINJAU PDF lebih dulu (tidak langsung ke printer).
            stepPdf(m, { previewUrl: previewUrl, pdfUrl: pdfUrl, xlsxUrl: xlsxUrl });
        } else {
            stepChoose(m, { previewUrl: previewUrl, pdfUrl: pdfUrl, xlsxUrl: xlsxUrl });
        }
        var first = m.root.querySelector('input,button');
        if (first) { first.focus(); }
    }

    // Pratinjau PDF langsung: berkas PDF sungguhan di kotak pratinjau (peramban yang bisa menampilkan PDF di dalam halaman); di ponsel/peramban
    // yang tidak bisa, tampilan tabel yang sama persis dengan isi PDF. Tombol: Cetak (baru mencetak setelah pratinjau), Unduh PDF, dan Excel bila berhak.
    function stepPdf(m, o) {
        m.main.textContent = '';
        m.foot.textContent = '';
        var inline = navigator.pdfViewerEnabled === true && window.matchMedia('(min-width: 721px)').matches;
        var viewUrl = withQuery(o.pdfUrl, {});
        var frame = null;
        var holder = el('div', inline ? 'pvmodal__pdfwrap' : 'pvmodal__paper');
        m.main.appendChild(holder);
        m.foot.appendChild(button('Tutup', 'btn--secondary', closeModal));
        if (o.xlsxUrl) { m.foot.appendChild(link('Unduh Excel', 'btn--secondary', withQuery(o.xlsxUrl, {}))); }

        var addActions = function () {
            m.foot.appendChild(button('Cetak', 'btn--secondary', function () {
                if (frame) {
                    try { frame.contentWindow.focus(); frame.contentWindow.print(); return; } catch (e) { /* tampilan PDF tidak mengizinkan: buka di tab baru */ }
                    window.open(viewUrl, '_blank', 'noopener');
                    return;
                }
                printPreview();
            }));
            m.foot.appendChild(link('Unduh PDF', 'btn--primary', withQuery(o.pdfUrl, { unduh: '1' })));
        };

        if (inline) {
            frame = el('iframe', 'pvmodal__pdf');
            frame.setAttribute('title', 'Pratinjau PDF');
            frame.src = viewUrl;
            holder.appendChild(frame);
            addActions();
            return;
        }
        holder.appendChild(el('p', 'muted', 'Memuat pratinjau…'));
        fetch(withQuery(o.previewUrl, { format: 'pdf' }), { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) {
                if (!r.ok) { throw new Error(r.status === 403 ? 'Anda tidak memiliki izin untuk laporan ini.' : 'Pratinjau gagal dimuat.'); }
                return r.text();
            })
            .then(function (html) {
                showHtml(holder, html);
                var open = link('Buka PDF', 'btn--secondary', viewUrl);
                open.target = '_blank';
                open.rel = 'noopener';
                m.foot.appendChild(open);
                addActions();
            })
            .catch(function (e) {
                holder.textContent = '';
                holder.appendChild(el('p', 'alert alert--danger', e.message || 'Pratinjau gagal dimuat.'));
            });
    }

    function stepChoose(m, o) {
        m.main.textContent = '';
        m.foot.textContent = '';
        m.main.appendChild(el('p', 'muted', 'Pilih format. Anda akan melihat pratinjau lebih dulu sebelum mencetak atau mengunduh.'));
        var group = el('div', 'pvmodal__choices');
        var choices = [{ v: 'pdf', t: 'PDF', d: 'Pratinjau, cetak, atau unduh sebagai berkas PDF' }];
        if (o.xlsxUrl) { choices.push({ v: 'xlsx', t: 'Excel', d: 'Pratinjau tabel lalu unduh sebagai berkas .xlsx' }); }
        choices.forEach(function (c, i) {
            var lab = el('label', 'pvmodal__choice');
            var r = el('input');
            r.type = 'radio';
            r.name = 'pvformat';
            r.value = c.v;
            if (i === 0) { r.checked = true; }
            lab.appendChild(r);
            var t = el('span');
            t.appendChild(el('strong', '', c.t));
            t.appendChild(el('small', 'muted', c.d));
            lab.appendChild(t);
            group.appendChild(lab);
        });
        if (!o.xlsxUrl) { m.main.appendChild(el('p', 'muted pvmodal__hint', 'Unduhan Excel hanya untuk Superadmin.')); }
        m.main.appendChild(group);
        m.foot.appendChild(button('Batal', 'btn--secondary', closeModal));
        m.foot.appendChild(button('Pratinjau', 'btn--primary', function () {
            var f = m.root.querySelector('input[name=pvformat]:checked');
            stepPreview(m, o, f ? f.value : 'pdf');
        }));
    }

    function stepPreview(m, o, format) {
        m.main.textContent = '';
        m.foot.textContent = '';
        var holder = el('div', 'pvmodal__paper');
        m.main.appendChild(holder);
        m.foot.appendChild(button('Kembali', 'btn--secondary', function () { stepChoose(m, o); }));

        var addActions = function () {
            if (format === 'pdf') {
                m.foot.appendChild(button('Cetak', 'btn--secondary', printPreview));
                if (o.pdfUrl) { m.foot.appendChild(link('Unduh PDF', 'btn--primary', withQuery(o.pdfUrl, { unduh: '1' }))); }
            } else if (o.xlsxUrl) {
                m.foot.appendChild(link('Unduh Excel', 'btn--primary', withQuery(o.xlsxUrl, {})));
            }
        };

        if (o.previewUrl) {
            holder.appendChild(el('p', 'muted', 'Memuat pratinjau…'));
            fetch(withQuery(o.previewUrl, { format: format }), { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
                .then(function (r) {
                    if (!r.ok) { throw new Error(r.status === 403 ? 'Anda tidak memiliki izin untuk format ini.' : 'Pratinjau gagal dimuat.'); }
                    return r.text();
                })
                .then(function (html) {
                    showHtml(holder, html);
                    addActions();
                })
                .catch(function (e) {
                    holder.textContent = '';
                    holder.appendChild(el('p', 'alert alert--danger', e.message || 'Pratinjau gagal dimuat.'));
                });
        } else {
            // Salinan isi halaman tanpa tombol, saringan, dan elemen .no-print.
            var src = document.querySelector('.content');
            var clone = src ? src.cloneNode(true) : el('div');
            clone.querySelectorAll('.no-print, .toolbar, .pager, button, .btn, form, .alert, [data-live-region] > .flash').forEach(function (n) { n.remove(); });
            clone.querySelectorAll('[id]').forEach(function (n) { n.removeAttribute('id'); });
            holder.appendChild(clone);
            addActions();
        }
    }

    document.addEventListener('click', function (event) {
        var t = event.target;
        if (!(t instanceof Element)) { return; }
        var btn = t.closest('[data-print]');
        if (btn) {
            event.preventDefault();
            openPrint(btn);
            return;
        }
        if (t.closest('[data-pv-close]')) { closeModal(); }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal) { closeModal(); }
    });

    // ------------------------------------------------------------------ pilihan tujuan pengumuman
    document.querySelectorAll('[data-target-form]').forEach(function (form) {
        var select = form.querySelector('select[name=target_type]');
        if (!select) { return; }
        function apply() {
            var v = select.value;
            form.querySelectorAll('[data-target-group]').forEach(function (g) {
                var names = g.getAttribute('data-target-group').split(' ');   // "KETUA REGU" = tampil untuk KETUA dan REGU
                var show = names.indexOf(v) >= 0;
                g.hidden = !show;
                g.querySelectorAll('input').forEach(function (i) { i.disabled = !show; });   // yang tersembunyi tidak ikut terkirim
            });
        }
        select.addEventListener('change', apply);
        apply();
    });

    // ------------------------------------------------------------------ keadaan memuat saat kirim formulir (POST)
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || (form.method || '').toLowerCase() !== 'post' || event.defaultPrevented) { return; }
        var submitter = event.submitter || form.querySelector('button[type=submit], input[type=submit]');
        if (!submitter || submitter.classList.contains('is-loading')) { return; }
        submitter.classList.add('is-loading');
        submitter.setAttribute('aria-busy', 'true');
        // Dinonaktifkan setelah pengiriman berjalan (menonaktifkan sebelum submit bisa menghilangkan nilai tombol); cegah klik ganda.
        window.setTimeout(function () { submitter.disabled = true; }, 0);
        window.setTimeout(function () { submitter.disabled = false; submitter.classList.remove('is-loading'); submitter.removeAttribute('aria-busy'); }, 8000);
    });
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) {
            document.querySelectorAll('.is-loading').forEach(function (b) { b.disabled = false; b.classList.remove('is-loading'); });
        }
    });
})();
