<?php /** Master periode. Parameter: $periods, $close (MonthClose::overview), $errors, $old. */
$close   = $close ?? null;
$canEdit = can('option.manage');
?>
<?php if ($close !== null): $last = $close['last']; $current = $close['current']; ?>
<section class="card" id="tutup-bulan">
    <div class="card__head">
        <h2 class="card__title">Tutup bulan setoran</h2>
    </div>
    <p class="muted">Bulan setoran ditutup pada tanggal tertentu, mis. Desember 2026 ditutup 15 Des 2026. Sejak itu bulannya tidak bisa dicatat lagi oleh Ketua Regu,
        dan bulan berikutnya <strong>otomatis dibuka</strong> mulai sehari sesudahnya (Januari 2027 mulai 16 Des 2026) sampai ia ditutup. Menutup satu bulan juga menutup semua bulan sebelumnya.
        Transaksi yang sudah diajukan tetap divalidasi seperti biasa, dan koreksi tetap tercatat di bulan aslinya.</p>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <ul class="plain-list">
        <li><strong>Terakhir ditutup:</strong>
            <?php if ($last === null): ?>belum ada (bulan berjalan mengikuti kalender).
            <?php else: ?><?= e(month_label($last['month_date'])) ?>, pada <?= e(\App\Services\MonthClose::dayLabel($last['closed_on'])) ?><?= !empty($last['closed_by_name']) ? ' oleh ' . e($last['closed_by_name']) : '' ?>.<?php endif; ?></li>
        <li><strong>Bulan setoran berjalan:</strong>
            <?php if ($current === null): ?>tidak ada bulan yang terbuka. Buat periodenya di bawah.
            <?php else: ?><?= e(month_label((string) $current['month_date'])) ?>, sejak <?= e(\App\Services\MonthClose::dayLabel((string) $close['start'])) ?> sampai ditutup.
                <?php if ($close['drafts'] > 0): ?><span class="muted">(<?= (int) $close['drafts'] ?> draft belum diajukan)</span><?php endif; ?><?php endif; ?></li>
    </ul>

    <?php if ($canEdit && $current !== null):
        $opts = [];
        foreach ($close['open'] as $o) { $opts[(int) $o['id']] = month_label((string) $o['month_date']); }
        $sel  = (string) ($old['month_id'] ?? $current['id']);
    ?>
    <form class="form form--wide" method="post" action="<?= e(url('/master/periode/tutup-bulan')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'month_id', 'label' => 'Bulan yang ditutup', 'type' => 'select', 'options' => $opts, 'value' => $sel, 'error' => $errors['month'] ?? null, 'required' => true,
                'hint' => 'Bulan terbaru di daftar adalah yang sedang berjalan. Memilih bulan lebih lama ikut menutup yang sebelumnya.']]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'closed_on', 'label' => 'Tanggal tutup', 'type' => 'date', 'value' => (string) ($old['closed_on'] ?? date('Y-m-d')),
                'min' => count($opts) === 1 ? (string) $close['start'] : '', 'max' => date('Y-m-d'), 'error' => $errors['closed_on'] ?? null, 'required' => true,
                'hint' => 'Tanggal penutupan yang sebenarnya (boleh yang sudah lewat, mis. 15 Des). Bulan berikutnya mulai sehari sesudahnya.']]) ?>
        </div>
        <div class="actions">
            <button type="submit" class="btn btn--primary" data-confirm="Tutup bulan setoran ini? Bulan itu dan semua bulan sebelumnya tidak bisa dicatat lagi oleh Ketua Regu, dan bulan berikutnya langsung dibuka. Penutupan hanya bisa dibatalkan untuk yang terakhir, selama bulan berikutnya belum punya transaksi.">Tutup bulan</button>
        </div>
    </form>
    <?php endif; ?>

    <?php if ($canEdit && $last !== null): ?>
    <form class="form" method="post" action="<?= e(url('/master/periode/batal-tutup-bulan')) ?>" novalidate>
        <?= csrf_field() ?>
        <?php if ($close['reopen_blocked_by'] !== null): ?>
            <p class="muted">Penutupan <?= e(month_label($last['month_date'])) ?> tidak bisa dibatalkan karena <?= e(month_label(date('Y-m-01', strtotime($last['month_date'] . ' +1 month')))) ?> sudah punya <?= (int) $close['reopen_blocked_by'] ?> transaksi.</p>
        <?php else: ?>
            <div class="actions"><button type="submit" class="btn btn--secondary" data-confirm="Batalkan penutupan <?= e(month_label($last['month_date'])) ?>? Bulan itu bisa dicatat lagi oleh Ketua Regu.">Batalkan penutupan <?= e(month_label($last['month_date'])) ?></button></div>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="card">
    <div class="card__head">
        <h2 class="card__title">Periode dan bulan setoran <span class="muted">· <?= count($periods) ?></span></h2>
    </div>
    <p class="muted">Satu periode berisi 12 bulan berturut-turut; bulan-bulannya dibuat sekaligus. Bulan setoran di formulir transaksi diambil dari periode aktif, sampai bulan berjalan dan selama belum ditutup (lihat <a href="#tutup-bulan">Tutup bulan setoran</a>); saat satu bulan ditutup, bulan berikutnya otomatis dibuat dan dibuka.
        Bulan juga bisa ditambah langsung dari dropdown <strong>Bulan</strong> di formulir: ketik bulannya, dan periode 12 bulan dimulai dari bulan itu dibuat otomatis. Periode tidak boleh tumpang tindih.</p>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <?php if (can('option.manage')): ?>
    <form class="form form--wide" method="post" action="<?= e(url('/master/periode')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'start', 'label' => 'Bulan awal periode', 'type' => 'month', 'value' => $old['start'] ?? '', 'error' => $errors['start'] ?? null, 'required' => true,
                'hint' => '12 bulan dihitung dari bulan ini.']]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'name', 'label' => 'Nama periode', 'value' => $old['name'] ?? '', 'error' => $errors['name'] ?? null, 'maxlength' => 100,
                'hint' => 'Kosongkan untuk nama otomatis, mis. "Periode Maret 2026 - Februari 2027".']]) ?>
        </div>
        <div class="actions"><button type="submit" class="btn btn--primary">Buat periode</button></div>
    </form>
    <?php endif; ?>

    <?php if ($periods === []): ?>
        <p class="muted">Belum ada periode. Buat di atas, atau ketik bulannya langsung di dropdown Bulan saat mencatat transaksi.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Periode</th><th>Rentang</th><th class="num">Bulan</th><th class="num">Transaksi</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($periods as $p): ?>
                <tr>
                    <td data-label="Periode"><strong><?= e($p['name']) ?></strong></td>
                    <td data-label="Rentang"><?= e(month_label((string) $p['start_date'])) ?> - <?= e(month_label((string) $p['end_date'])) ?></td>
                    <td data-label="Bulan" class="num"><?= (int) $p['months'] ?></td>
                    <td data-label="Transaksi" class="num"><?= (int) $p['trx_count'] ?></td>
                    <td data-label="Status"><span class="badge badge--<?= $p['status'] === 'AKTIF' ? 'disetujui' : 'draft' ?>"><?= $p['status'] === 'AKTIF' ? 'Aktif' : 'Ditutup' ?></span></td>
                    <td class="cell-actions"><a class="btn btn--secondary btn--sm" href="<?= e(url('/master/periode/' . (int) $p['id'])) ?>"><?= can('option.manage') ? 'Atur pertemuan' : 'Lihat pertemuan' ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
