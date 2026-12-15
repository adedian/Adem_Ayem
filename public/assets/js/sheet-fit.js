/* Memuat lembar formulir (Rekap Pinjaman, Tabungan Hari Raya) selebar layar tanpa mengecilkan menu dan tombol di sekitarnya.
   Lembar ditata selebar angka di atribut data-sheet-fit (px) lalu diperkecil dengan CSS zoom bila layar lebih sempit. Saat mencetak, ukuran dikembalikan. */
(function () {
    'use strict';
    var DEFAULT_DESIGN = 640;   // lebar rancangan bila atribut data-sheet-fit tidak berisi angka

    function reset(inner) { inner.style.zoom = ''; inner.style.width = ''; }

    function fit() {
        document.querySelectorAll('[data-sheet-fit]').forEach(function (box) {
            var inner = box.firstElementChild;
            if (!inner) { return; }
            reset(inner);
            var DESIGN = parseInt(box.getAttribute('data-sheet-fit'), 10) || DEFAULT_DESIGN;
            var available = box.clientWidth;
            if (available > 0 && available < DESIGN) {
                inner.style.width = DESIGN + 'px';
                inner.style.zoom = String(available / DESIGN);
            }
        });
    }

    function clear() { document.querySelectorAll('[data-sheet-fit]').forEach(function (box) { if (box.firstElementChild) { reset(box.firstElementChild); } }); }

    window.addEventListener('load', fit);
    window.addEventListener('resize', fit);
    window.addEventListener('orientationchange', fit);
    window.addEventListener('beforeprint', clear);
    window.addEventListener('afterprint', fit);
    if (document.readyState !== 'loading') { fit(); } else { document.addEventListener('DOMContentLoaded', fit); }
}());
