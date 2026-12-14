<?php
/**
 * Formulir biaya model Laporan Kas: kepala (tanggal, bulan, kategori, keperluan) + banyak uraian + total otomatis.
 * Variabel: $trx (null = baru), $values, $errors, $monthOptions, $categoryOptions, $action, $version, $formId, $today.
 * Total dihitung di layar (expense-lines.js) dan DIVALIDASI ulang di server: total = jumlah seluruh uraian.
 */
$isEdit = $trx !== null;
$v = static fn (string $k, string $d = ''): string => (string) ($values[$k] ?? $d);
$lines = is_array($values['items'] ?? null) && $values['items'] !== [] ? array_values($values['items']) : [['description' => '', 'qty' => '', 'unit' => '', 'amount' => '']];
$lineErr = static fn (int $i, string $f): ?string => $errors["items.{$i}.{$f}"] ?? null;
$row = static function (string $i, array $l, callable $err): string {
    $cell = static fn (string $f, string $label, string $attrs, ?string $e): string =>
        '<td data-label="' . e($label) . '"><input class="input' . ($e ? ' input--error' : '') . '" type="text" name="items[' . e($i) . '][' . $f . ']" value="' . e((string) ($l[$f] ?? '')) . '" ' . $attrs
        . ($e ? ' aria-invalid="true"' : '') . '>' . ($e ? '<small class="field__error">' . e($e) . '</small>' : '') . '</td>';
    return '<tr class="lines__row" data-line>'
        . '<td class="lines__no" data-label="No"><span data-line-no></span></td>'
        . $cell('description', 'Uraian', 'maxlength="160" placeholder="Nama uraian" autocomplete="off"', $err('description'))
        . $cell('qty', 'Jumlah', 'inputmode="decimal" maxlength="13" placeholder="1" autocomplete="off"', $err('qty'))
        . $cell('unit', 'Satuan', 'maxlength="20" placeholder="pcs" autocomplete="off"', $err('unit'))
        . $cell('amount', 'Nominal', 'inputmode="numeric" data-money maxlength="15" data-line-amount placeholder="0" autocomplete="off"', $err('amount'))
        . '<td class="lines__x"><button type="button" class="btn btn--link btn--sm" data-line-remove aria-label="Hapus uraian">Hapus</button></td>'
        . '</tr>';
};
?>
<section class="card">
    <h2 class="card__title"><?= $isEdit ? 'Ubah draft ' . e($trx['doc_no']) : 'Catat biaya' ?></h2>
    <?php if (is_head()): ?><p class="muted">Biaya dibebankan ke Kas SHU. Biaya baru belum memengaruhi kas sampai diajukan dan disetujui di Validasi. Satu biaya = satu nomor bukti dengan banyak uraian; total = jumlah semua uraian.</p><?php endif; ?>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <form class="form form--wide" method="post" action="<?= e($action) ?>" novalidate data-expense-form>
        <?= csrf_field() ?>
        <?php if ($isEdit): ?><input type="hidden" name="_version" value="<?= e($version) ?>"><?php else: ?><input type="hidden" name="_form_id" value="<?= e($formId) ?>"><?php endif; ?>

        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'trx_date', 'label' => 'Tanggal biaya', 'type' => 'date', 'value' => $v('trx_date', $today), 'max' => $today, 'error' => $errors['trx_date'] ?? null, 'required' => true]]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'period_month_id', 'label' => 'Bulan', 'type' => 'select', 'options' => $monthOptions, 'quick' => \App\Services\PeriodService::quickField($user), 'value' => $v('period_month_id'), 'error' => $errors['period_month_id'] ?? null, 'required' => true]]) ?>
        </div>

        <?php if ($isEdit): ?>
            <p class="field"><span class="muted">Nomor bukti</span> <strong><?= e($trx['doc_no']) ?></strong></p>
        <?php else: ?>
            <p class="field"><span class="muted">Nomor bukti</span> <strong>Dibuat otomatis saat disimpan</strong></p>
        <?php endif; ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'category', 'label' => 'Kategori biaya', 'type' => 'select', 'options' => ['' => 'Pilih kategori'] + $categoryOptions, 'value' => $v('category'), 'error' => $errors['category'] ?? null, 'required' => true,
            'quick' => ['url' => url('/api/pilihan'), 'kind' => 'BIAYA', 'label' => 'kategori biaya', 'max' => 60],
            'hint' => 'Tidak ada yang cocok? Ketik namanya di kotak pencarian lalu pilih "Tambah". Daftarnya bisa dikelola di Master Data > Pilihan Master.']]) ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'description', 'label' => 'Keperluan / keterangan umum', 'value' => $v('description'), 'error' => $errors['description'] ?? null, 'maxlength' => 255, 'hint' => 'Opsional. Mis. "Pengeluaran rapat bulanan Desember".']]) ?>

        <fieldset class="lines" data-lines>
            <legend class="lines__title">Uraian biaya</legend>
            <?php if (!empty($errors['items'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['items']) ?></div><?php endif; ?>
            <div class="table-wrap">
                <table class="table table--stack lines__table">
                    <thead><tr><th class="lines__no">No</th><th>Uraian</th><th>Jumlah</th><th>Satuan</th><th class="num">Nominal (Rp)</th><th></th></tr></thead>
                    <tbody data-lines-body>
                    <?php foreach ($lines as $i => $l): ?><?= $row((string) $i, (array) $l, static fn (string $f): ?string => $lineErr((int) $i, $f)) ?><?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <template data-line-template><?= $row('__i__', ['description' => '', 'qty' => '', 'unit' => '', 'amount' => ''], static fn (string $f): ?string => null) ?></template>
            <div class="lines__foot">
                <button type="button" class="btn btn--secondary btn--sm" data-line-add>+ Tambah uraian</button>
                <div class="lines__total">
                    <span class="muted">Total</span>
                    <input class="input input--num lines__total-input" type="text" name="amount" value="<?= e($v('amount')) ?>" readonly tabindex="-1" aria-label="Total biaya" data-lines-total data-money maxlength="15">
                </div>
            </div>
            <?php if (!empty($errors['amount'])): ?><small class="field__error" role="alert"><?= e($errors['amount']) ?></small><?php endif; ?>
            <small class="field__hint">Total terisi otomatis dari jumlah semua uraian dan diperiksa lagi saat disimpan. Jumlah dan satuan boleh dikosongkan; nominal adalah jumlah rupiah baris itu.</small>
        </fieldset>

        <?php if (isset($errors['duplicate']) || !empty($values['confirm_duplicate'])): ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'confirm_duplicate', 'type' => 'checkbox', 'label' => 'Ini memang biaya terpisah, bukan input ganda', 'value' => $values['confirm_duplicate'] ?? 0, 'error' => $errors['duplicate'] ?? null]]) ?>
        <?php endif; ?>

        <div class="actions">
            <?php /* Draft di urutan pertama: tombol bawaan saat Enter ditekan harus yang paling aman. */ ?>
            <button type="submit" class="btn btn--secondary" name="action" value="draft">Simpan sebagai draft</button>
            <button type="submit" class="btn btn--primary" name="action" value="submit" data-confirm="Ajukan biaya ini ke validasi? Setelah diajukan, nominalnya tidak bisa diubah lagi.">Simpan dan ajukan</button>
            <a class="btn btn--link" href="<?= e(url('/biaya')) ?>">Batal</a>
        </div>
    </form>
</section>
