<?php
/**
 * Tombol Cetak untuk laporan tabel: membuka jendela cetak (PDF atau Excel -> pratinjau -> cetak/unduh), lihat revisi.js.
 * Parameter: $key (kunci laporan), $canExport (boleh unduh Excel), $excelPath (jalur unduhan Excel).
 * Saringan diambil dari alamat halaman, jadi pratinjau dan unduhan memakai saringan yang sedang dipakai di layar.
 */
?>
<button type="button" class="btn btn--secondary" data-print data-print-key="<?= e($key) ?>"<?= $key === 'shu' ? ' data-print-pdf-first' : '' ?>
    data-print-preview="<?= e(url('/cetak/' . $key . '/pratinjau')) ?>" data-print-pdf="<?= e(url('/cetak/' . $key . '/pdf')) ?>"<?= $canExport ? ' data-print-xlsx="' . e(url($excelPath)) . '"' : '' ?>>Cetak</button>
