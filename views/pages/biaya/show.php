<?php
/**
 * Rincian satu biaya (model Laporan Kas): kepala, semua uraian, total, dan cetak.
 * Variabel: $trx, $items, $me, $canExport.
 */
$total = (int) $trx['amount'];
$sum   = (int) array_sum(array_column($items, 'amount'));
$mine  = (int) $trx['created_by'] === $me && $trx['source'] === 'APLIKASI';
?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Bukti Biaya <?= e($trx['doc_no']) ?> <?= status_badge((string) $trx['status']) ?></h2>
        <div class="actions">
            <button type="button" class="btn btn--secondary" data-print data-print-key="biaya"
                data-print-preview="<?= e(url('/cetak/biaya/pratinjau?id=' . (int) $trx['id'])) ?>" data-print-pdf="<?= e(url('/cetak/biaya/pdf?id=' . (int) $trx['id'])) ?>"<?= $canExport ? ' data-print-xlsx="' . e(url('/cetak/biaya/excel?id=' . (int) $trx['id'])) . '"' : '' ?>>Cetak</button>
            <?php if ($mine && $trx['status'] === 'DRAFT'): ?><a class="btn btn--primary" href="<?= e(url('/biaya/' . (int) $trx['id'] . '/ubah')) ?>">Ubah draft</a><?php endif; ?>
            <a class="btn btn--link" href="<?= e(url('/biaya')) ?>">Daftar biaya</a>
        </div>
    </div>
    <dl class="dl dl--biaya">
        <div><dt>Nomor bukti</dt><dd><?= e($trx['doc_no']) ?></dd></div>
        <div><dt>Tanggal</dt><dd><?= e(date_id((string) $trx['trx_date'])) ?></dd></div>
        <div><dt>Kategori</dt><dd><?= e($trx['category']) ?></dd></div>
        <div><dt>Keperluan</dt><dd><?= ($trx['description'] ?? '') !== '' ? e((string) $trx['description']) : '<span class="muted">-</span>' ?></dd></div>
        <div><dt>Sumber dana</dt><dd>Kas SHU</dd></div>
    </dl>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>No</th><th>Uraian</th><th>Jumlah</th><th>Satuan</th><th class="num">Nominal</th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr>
                    <td data-label="No"><?= (int) $it['line_no'] ?></td>
                    <td data-label="Uraian"><?= e($it['description']) ?></td>
                    <td data-label="Jumlah"><?= $it['qty'] !== null && $it['qty'] !== '' ? e((string) $it['qty']) : '<span class="muted">-</span>' ?></td>
                    <td data-label="Satuan"><?= $it['unit'] !== null && $it['unit'] !== '' ? e((string) $it['unit']) : '<span class="muted">-</span>' ?></td>
                    <td data-label="Nominal" class="num"><?= e(money((int) $it['amount'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr><th colspan="4">Total</th><th class="num"><?= e(money($total)) ?></th></tr></tfoot>
        </table>
    </div>
    <?php if ($sum !== $total): ?><div class="alert alert--danger" role="alert">Jumlah uraian (<?= e(money($sum)) ?>) tidak sama dengan total biaya. Hubungi Superadmin.</div><?php endif; ?>
</section>
