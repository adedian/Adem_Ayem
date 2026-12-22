<?php $isEdit = $trx !== null; $revise = !empty($revise); $approved = !empty($approved); $v = static fn (string $k, string $d = ''): string => (string) ($values[$k] ?? $d); ?>
<section class="card">
    <h2 class="card__title"><?php if ($revise): ?>Ubah <?= e($trx['doc_no']) ?> <span class="muted">· <?= $approved ? 'sudah divalidasi' : 'menunggu validasi' ?></span><?php else: ?><?= $isEdit ? 'Ubah draft ' . e($trx['doc_no']) : 'Catat angsuran' ?><?php endif; ?></h2>
    <?php if ($approved): ?><?= \App\Core\View::include('partials/approved-notice', ['warnings' => $warnings ?? []]) ?><?php endif; ?>
    <?php if ($revise && !$approved && is_head()): ?><p class="muted">Perubahan disimpan langsung dan pembayaran tetap <strong>menunggu validasi</strong>; pembagiannya ke cicilan dihitung ulang. Isi sebelum dan sesudah tercatat di audit dan riwayat status.</p><?php endif; ?>
    <?php if (is_head() && !$approved): ?><p class="muted">
        Pilih anggota dan bulan, lalu <strong>centang cicilan yang dibayar</strong>: boleh satu, beberapa, atau sebagian (ubah jumlah bayarnya). Setiap cicilan dicatat sendiri-sendiri dan terhubung ke pinjamannya.
        Pinjaman yang dicairkan bulan ini baru bisa dibayar bulan berikutnya. Jumlah tidak boleh melebihi sisa tagihan cicilannya; tanpa denda.
        Lihat <a href="<?= e(url('/transaksi/angsuran/tagihan')) ?>">Tagihan</a> untuk jumlah yang jatuh tempo.
    </p><?php endif; ?>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <form class="form form--wide" method="post" action="<?= e($action) ?>" novalidate data-due-form>
        <?= csrf_field() ?>
        <?php if ($isEdit): ?><input type="hidden" name="_version" value="<?= e($version) ?>"><?php else: ?><input type="hidden" name="_form_id" value="<?= e($formId) ?>"><?php endif; ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'member_id', 'label' => 'Anggota', 'type' => 'member', 'context' => 'catat', 'value' => $v('member_id'), 'error' => $errors['member_id'] ?? null, 'required' => true,
            'hint' => 'Hanya anggota aktif di regu Anda.']]) ?>

        <?= \App\Core\View::include('partials/cycle-note', ['cycleNote' => $cycleNote ?? '']) ?>
        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'period_month_id', 'label' => 'Bulan pembayaran', 'type' => 'select', 'options' => $monthOptions, 'quick' => \App\Services\PeriodService::quickField($user), 'value' => $v('period_month_id'), 'error' => $errors['period_month_id'] ?? null, 'required' => true]]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'trx_date', 'label' => 'Tanggal pembayaran', 'type' => 'date', 'value' => $v('trx_date', $today), 'min' => $dateMin ?? '', 'max' => $today, 'error' => $errors['trx_date'] ?? null, 'required' => true]]) ?>
        </div>

        <input type="hidden" name="by_pick" value="1">
        <?php /* Daftar cicilan diisi payment-due.js dari /api/tagihan-angsuran; pilihan awal dari server (ubah draft atau galat validasi) lewat data-picked. */
        $picked = [];
        foreach ((array) ($values['pick'] ?? []) as $pid => $on) {
            if (!empty($on)) { $picked[(int) $pid] = (int) preg_replace('/\D+/', '', (string) (((array) ($values['pay'] ?? []))[$pid] ?? '')); }
        }
        $prefill = $picked === [] ? (int) preg_replace('/\D+/', '', $v('amount')) : 0; ?>
        <div class="due-box" data-due-box data-url="<?= e(url('/api/tagihan-angsuran')) ?>" data-except="<?= $isEdit ? (int) $trx['id'] : '' ?>"
             data-picked="<?= e((string) json_encode((object) $picked)) ?>" data-prefill="<?= $isEdit ? 0 : (int) $prefill ?>" aria-live="polite" hidden></div>
        <?php if (!empty($errors['inst'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['inst']) ?></div><?php endif; ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'amount', 'label' => 'Total pembayaran', 'value' => $v('amount'), 'error' => $errors['amount'] ?? null, 'inputmode' => 'numeric', 'money' => true, 'maxlength' => 15, 'suffix' => 'Rupiah', 'readonly' => true,
            'hint' => 'Terisi otomatis dari cicilan yang dicentang.']]) ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'description', 'label' => 'Keterangan', 'value' => $v('description'), 'error' => $errors['description'] ?? null, 'maxlength' => 255, 'hint' => 'Opsional.']]) ?>

        <?php if (isset($errors['duplicate']) || !empty($values['confirm_duplicate'])): ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'confirm_duplicate', 'type' => 'checkbox', 'label' => 'Ini memang pembayaran terpisah, bukan input ganda', 'value' => $values['confirm_duplicate'] ?? 0, 'error' => $errors['duplicate'] ?? null]]) ?>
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
            <button type="submit" class="btn btn--primary" name="action" value="submit" data-confirm="Ajukan pembayaran ini ke validasi? Setelah diajukan, cicilan yang dipilih dan jumlahnya tidak bisa diubah lagi.">Simpan dan ajukan</button>
            <?php endif; ?>
            <a class="btn btn--link" href="<?= e($isEdit ? url('/transaksi/' . (int) $trx['id']) : url('/transaksi/angsuran')) ?>">Batal</a>
        </div>
    </form>
</section>
