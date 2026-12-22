<?php $isEdit = $trx !== null; $revise = !empty($revise); $approved = !empty($approved); $v = static fn (string $k, string $d = ''): string => (string) ($values[$k] ?? $d); ?>
<section class="card">
    <h2 class="card__title"><?php if ($revise): ?>Ubah <?= e($trx['doc_no']) ?> <span class="muted">· <?= $approved ? 'sudah divalidasi' : 'menunggu validasi' ?></span><?php else: ?><?= $isEdit ? 'Ubah draft ' . e($trx['doc_no']) : 'Catat pinjaman' ?><?php endif; ?></h2>
    <?php if ($approved): ?><?= \App\Core\View::include('partials/approved-notice', ['warnings' => $warnings ?? []]) ?><?php endif; ?>
    <?php if ($revise && !$approved && is_head()): ?><p class="muted">Perubahan disimpan langsung dan pinjaman tetap <strong>menunggu validasi</strong>; bunga dan jadwal cicilan dihitung ulang dengan tarif saat ini. Isi sebelum dan sesudah tercatat di audit dan riwayat status.</p><?php endif; ?>
    <?php if (is_head() && !$approved): ?><p class="muted">
        Bunga <strong><?= e(number_format((float) $rate, 2, ',', '.')) ?>% per bulan</strong> flat, dibayar di muka sebagai bagian cicilan.
        Tenor <?= (int) $tenorMin ?>–<?= (int) $tenorMax ?> bulan<?= $ceiling > 0 ? ', maksimum ' . e(money($ceiling)) . ' per pencairan' : '' ?>.
        Cicilan pertama jatuh tempo bulan setelah bulan pencairan. Jadwal dihitung otomatis dan tampil setelah disimpan;
        <a href="<?= e(url('/transaksi/pinjaman/simulasi')) ?>">coba simulasi dulu</a>.
    </p><?php endif; ?>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <form class="form form--wide" method="post" action="<?= e($action) ?>" novalidate>
        <?= csrf_field() ?>
        <?php if ($isEdit): ?><input type="hidden" name="_version" value="<?= e($version) ?>"><?php else: ?><input type="hidden" name="_form_id" value="<?= e($formId) ?>"><?php endif; ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'member_id', 'label' => 'Peminjam', 'type' => 'member', 'context' => 'catat', 'value' => $v('member_id'), 'error' => $errors['member_id'] ?? null, 'required' => true,
            'hint' => 'Hanya anggota aktif di regu Anda.']]) ?>

        <?= \App\Core\View::include('partials/cycle-note', ['cycleNote' => $cycleNote ?? '']) ?>
        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'period_month_id', 'label' => 'Bulan pencairan', 'type' => 'select', 'options' => $monthOptions, 'quick' => \App\Services\PeriodService::quickField($user), 'value' => $v('period_month_id'), 'error' => $errors['period_month_id'] ?? null, 'required' => true]]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'trx_date', 'label' => 'Tanggal pencairan', 'type' => 'date', 'value' => $v('trx_date', $today), 'min' => $dateMin ?? '', 'max' => $today, 'error' => $errors['trx_date'] ?? null, 'required' => true]]) ?>
        </div>

        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'principal', 'label' => 'Jumlah pinjaman (pokok)', 'value' => $v('principal'), 'error' => $errors['principal'] ?? null, 'required' => true, 'inputmode' => 'numeric', 'money' => true, 'maxlength' => 15, 'placeholder' => '5.000.000', 'suffix' => 'Rupiah',
                'hint' => 'Angka bulat tanpa desimal.']]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'tenor', 'label' => 'Tenor', 'value' => $v('tenor'), 'error' => $errors['tenor'] ?? null, 'required' => true, 'inputmode' => 'numeric', 'maxlength' => 2, 'suffix' => 'bulan']]) ?>
        </div>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'description', 'label' => 'Keterangan', 'value' => $v('description'), 'error' => $errors['description'] ?? null, 'maxlength' => 255, 'hint' => 'Opsional, mis. keperluan pinjaman.']]) ?>

        <?php if (isset($errors['duplicate']) || !empty($values['confirm_duplicate'])): ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'confirm_duplicate', 'type' => 'checkbox', 'label' => 'Ini memang pinjaman terpisah, bukan input ganda', 'value' => $values['confirm_duplicate'] ?? 0, 'error' => $errors['duplicate'] ?? null]]) ?>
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
            <button type="submit" class="btn btn--primary" name="action" value="submit" data-confirm="Ajukan pinjaman ini ke validasi? Setelah diajukan, jumlah dan jadwalnya tidak bisa diubah lagi.">Simpan dan ajukan</button>
            <?php endif; ?>
            <a class="btn btn--link" href="<?= e($isEdit ? url('/transaksi/' . (int) $trx['id']) : url('/transaksi/pinjaman')) ?>">Batal</a>
        </div>
    </form>
</section>
