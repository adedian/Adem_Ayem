<?php $isEdit = $trx !== null; $revise = !empty($revise); $approved = !empty($approved); $v = static fn (string $k, string $d = ''): string => (string) ($values[$k] ?? $d); ?>
<section class="card">
    <h2 class="card__title"><?php if ($revise): ?>Ubah <?= e($trx['doc_no']) ?> <span class="muted">· <?= $approved ? 'sudah divalidasi' : 'menunggu validasi' ?></span><?php else: ?><?= $isEdit ? 'Ubah draft ' . e($trx['doc_no']) : 'Catat tabungan' ?><?php endif; ?></h2>
    <?php if ($approved): ?>
        <?= \App\Core\View::include('partials/approved-notice', ['warnings' => $warnings ?? []]) ?>
    <?php elseif ($revise): ?>
        <?php if (is_head()): ?><p class="muted">Perubahan disimpan langsung dan tabungan tetap <strong>menunggu validasi</strong>; belum memengaruhi saldo sampai Anda menyetujuinya. Isi sebelum dan sesudah tercatat di audit dan riwayat status.</p><?php endif; ?>
    <?php elseif (is_head()): ?><p class="muted">Tabungan baru belum memengaruhi saldo. Saldo baru bertambah setelah divalidasi dan disetujui.</p><?php endif; ?>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <form class="form form--wide" method="post" action="<?= e($action) ?>" novalidate>
        <?= csrf_field() ?>
        <?php if ($isEdit): ?><input type="hidden" name="_version" value="<?= e($version) ?>"><?php else: ?><input type="hidden" name="_form_id" value="<?= e($formId) ?>"><?php endif; ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'member_id', 'label' => 'Anggota', 'type' => 'member', 'context' => 'catat', 'value' => $v('member_id'), 'error' => $errors['member_id'] ?? null, 'required' => true,
            'hint' => 'Hanya anggota aktif di regu Anda.']]) ?>

        <?= \App\Core\View::include('partials/cycle-note', ['cycleNote' => $cycleNote ?? '']) ?>
        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'period_month_id', 'label' => 'Bulan setoran', 'type' => 'select', 'options' => $monthOptions, 'quick' => \App\Services\PeriodService::quickField($user), 'value' => $v('period_month_id'), 'error' => $errors['period_month_id'] ?? null, 'required' => true]]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'kind', 'label' => 'Jenis tabungan', 'type' => 'select', 'options' => $kinds, 'value' => $v('kind', 'WAJIB'), 'error' => $errors['kind'] ?? null, 'required' => true]]) ?>
        </div>

        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'amount', 'label' => 'Nominal', 'value' => $v('amount'), 'error' => $errors['amount'] ?? null, 'required' => true, 'inputmode' => 'numeric', 'money' => true, 'maxlength' => 15, 'placeholder' => '50.000', 'suffix' => 'Rupiah',
                'hint' => 'Angka bulat tanpa desimal. Titik pemisah ribuan boleh.']]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'trx_date', 'label' => 'Tanggal setoran', 'type' => 'date', 'value' => $v('trx_date', $today), 'min' => $dateMin ?? '', 'max' => $today, 'error' => $errors['trx_date'] ?? null, 'required' => true]]) ?>
        </div>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'description', 'label' => 'Keterangan', 'value' => $v('description'), 'error' => $errors['description'] ?? null, 'maxlength' => 255, 'hint' => 'Opsional.']]) ?>

        <?php if (isset($errors['duplicate']) || !empty($values['confirm_duplicate'])): ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'confirm_duplicate', 'type' => 'checkbox', 'label' => 'Ini memang setoran terpisah, bukan input ganda', 'value' => $values['confirm_duplicate'] ?? 0, 'error' => $errors['duplicate'] ?? null]]) ?>
        <?php endif; ?>

        <?php if ($approved): ?><?= \App\Core\View::include('partials/approved-reason', ['values' => $values, 'errors' => $errors ?? []]) ?><?php endif; ?>
        <div class="actions">
            <?php if ($approved): ?>
            <button type="submit" class="btn btn--primary" data-confirm="Simpan perubahan pada <?= e($trx['doc_no']) ?>? Transaksi ini sudah divalidasi; saldo dan laporan akan langsung mengikuti perubahan, dan riwayat perubahan tidak bisa dihapus.">Simpan perubahan</button>
            <?php elseif ($revise): ?>
            <button type="submit" class="btn btn--primary">Simpan perubahan</button>
            <?php else: ?>
            <?php /* Draft di urutan pertama: tombol bawaan saat Enter ditekan harus yang paling aman. */ ?>
            <button type="submit" class="btn btn--secondary" name="action" value="draft">Simpan sebagai draft</button>
            <button type="submit" class="btn btn--primary" name="action" value="submit" data-confirm="Ajukan tabungan ini ke validasi? Setelah diajukan, nominalnya tidak bisa diubah lagi.">Simpan dan ajukan</button>
            <?php endif; ?>
            <a class="btn btn--link" href="<?= e($isEdit ? url('/transaksi/' . (int) $trx['id']) : url('/transaksi/simpanan')) ?>">Batal</a>
        </div>
    </form>
</section>
