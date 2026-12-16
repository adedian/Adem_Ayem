<?php
/** Pilihan master. Parameter: $kinds (jenis => konfigurasi), $kind (jenis terpilih), $rows (pilihan + pemakaian), $errors. */
$cfg = $kinds[$kind];
$canEdit = can('option.manage');   // Bendahara hanya melihat daftar
?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title"><?= e($cfg['label']) ?> <span class="muted">· <?= count($rows) ?></span></h2>
    </div>

    <div class="chips" role="tablist" aria-label="Jenis pilihan">
        <?php foreach ($kinds as $code => $k): ?>
            <a class="chip<?= $code === $kind ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $code === $kind ? 'true' : 'false' ?>" href="<?= e(url('/master/pilihan?jenis=' . rawurlencode($code))) ?>"><?= e($k['label']) ?></a>
        <?php endforeach; ?>
        <a class="chip" href="<?= e(url('/master/ketua-regu')) ?>">Regu</a>
    </div>

    <p class="muted"><?= e($cfg['hint']) ?> Pilihan juga bisa ditambah langsung dari dropdown di formulirnya. Pilihan yang sudah dipakai tidak bisa diganti nama atau dihapus; nonaktifkan agar tidak muncul lagi di dropdown, data lama tetap utuh.</p>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <?php if ($canEdit): ?>
    <form class="toolbar" method="post" action="<?= e(url('/master/pilihan')) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="kind" value="<?= e($kind) ?>">
        <label class="sr-only" for="opt_new">Nama <?= e($cfg['short']) ?> baru</label>
        <input id="opt_new" class="input toolbar__search" type="text" name="name" value="<?= e($old['name'] ?? '') ?>" maxlength="<?= (int) $cfg['max'] ?>" placeholder="Nama <?= e($cfg['short']) ?> baru" autocomplete="off"<?= !empty($errors['name']) ? ' aria-invalid="true" aria-describedby="opt_new_err"' : '' ?>>
        <button type="submit" class="btn btn--primary">Tambah</button>
    </form>
    <?php endif; ?>
    <?php if ($canEdit && !empty($errors['name'])): ?><small class="field__error" id="opt_new_err"><?= e($errors['name']) ?></small><?php endif; ?>

    <?php if ($rows === []): ?>
        <p class="muted">Belum ada <?= e($cfg['short']) ?>. Tambahkan di atas, atau langsung dari formulirnya.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Nama</th><th class="num">Dipakai</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $locked = (int) $r['used'] > 0; ?>
                <tr>
                    <td data-label="Nama">
                        <?php if ($locked || !$canEdit): ?>
                            <strong><?= e($r['name']) ?></strong>
                        <?php else: ?>
                            <form class="opt-rename" method="post" action="<?= e(url('/master/pilihan/' . (int) $r['id'])) ?>">
                                <?= csrf_field() ?>
                                <label class="sr-only" for="opt_<?= (int) $r['id'] ?>">Nama</label>
                                <input id="opt_<?= (int) $r['id'] ?>" class="input" type="text" name="name" value="<?= e($r['name']) ?>" maxlength="<?= (int) $cfg['max'] ?>" autocomplete="off">
                                <button type="submit" class="btn btn--secondary btn--sm">Simpan nama</button>
                            </form>
                        <?php endif; ?>
                    </td>
                    <td data-label="Dipakai" class="num"><?= $locked ? (int) $r['used'] . ' data' : '<span class="muted">Belum</span>' ?></td>
                    <td data-label="Status"><span class="badge badge--<?= $r['is_active'] ? 'disetujui' : 'draft' ?>"><?= $r['is_active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
                    <td class="cell-actions">
                        <?php if ($canEdit): ?>
                        <form class="inline" method="post" action="<?= e(url('/master/pilihan/' . (int) $r['id'] . '/status')) ?>">
                            <?= csrf_field() ?><input type="hidden" name="active" value="<?= $r['is_active'] ? '0' : '1' ?>">
                            <button type="submit" class="btn btn--secondary btn--sm"><?= $r['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                        </form>
                        <?php if (!$locked): ?>
                            <form class="inline" method="post" action="<?= e(url('/master/pilihan/' . (int) $r['id'] . '/hapus')) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn--secondary btn--sm" data-confirm="Hapus &quot;<?= e($r['name']) ?>&quot; dari daftar?">Hapus</button>
                            </form>
                        <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
