<?php /** Master periode. Parameter: $periods, $errors, $old. */ ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Periode dan bulan setoran <span class="muted">· <?= count($periods) ?></span></h2>
    </div>
    <p class="muted">Satu periode berisi 12 bulan berturut-turut; bulan-bulannya dibuat sekaligus. Bulan setoran di formulir transaksi diambil dari periode aktif, sampai bulan berjalan.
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
