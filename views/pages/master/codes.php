<?php
/** Master Kode. Parameter: $kinds (jenis yang boleh dikelola), $kind (terpilih), $q (cari anggota), $rows. */
$cfg = $kinds[$kind];
?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title"><?= e($cfg['label']) ?> <span class="muted">· <?= count($rows) ?></span></h2>
    </div>

    <div class="chips" role="tablist" aria-label="Jenis kode">
        <?php foreach ($kinds as $code => $k): ?>
            <a class="chip<?= $code === $kind ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $code === $kind ? 'true' : 'false' ?>" href="<?= e(url('/master/kode?jenis=' . rawurlencode($code))) ?>"><?= e($k['label']) ?></a>
        <?php endforeach; ?>
    </div>

    <p class="muted"><?= e($cfg['hint']) ?> Kode yang disimpan langsung dipakai di seluruh data, laporan, dan cetak. Kode harus unik, paling banyak <?= (int) \App\Services\CodeService::MAX_LEN ?> karakter (huruf, angka, titik, garis miring, tanda hubung).</p>

    <?php if ($kind === 'anggota'): ?>
    <form class="toolbar" method="get" action="<?= e(url('/master/kode')) ?>">
        <input type="hidden" name="jenis" value="anggota">
        <label class="sr-only" for="kode_q">Cari anggota</label>
        <input id="kode_q" class="input toolbar__search" type="search" name="q" value="<?= e($q) ?>" maxlength="60" placeholder="Cari nama atau kode anggota" autocomplete="off">
        <button type="submit" class="btn btn--secondary">Cari</button>
    </form>
    <?php endif; ?>

    <?php if ($rows === []): ?>
        <p class="muted">Tidak ada data.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th><?= e($cfg['label']) ?></th><th><?= $kind === 'anggota' ? 'Nama' : 'Regu' ?></th><th><?= $kind === 'anggota' ? 'Regu' : 'Ketua' ?></th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $fid = 'kode_' . (int) $r['id']; ?>
                <tr>
                    <td data-label="<?= e($cfg['label']) ?>">
                        <form class="inline-form" method="post" action="<?= e(url('/master/kode/' . $kind . '/' . (int) $r['id'])) ?>" id="<?= e($fid) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="q" value="<?= e($q) ?>">
                            <label class="sr-only" for="<?= e($fid) ?>_in"><?= e($cfg['label']) ?> <?= e($r['name']) ?></label>
                            <input id="<?= e($fid) ?>_in" class="input" type="text" name="code" value="<?= e($r['code']) ?>" maxlength="<?= (int) \App\Services\CodeService::MAX_LEN ?>" autocomplete="off" spellcheck="false">
                        </form>
                    </td>
                    <td data-label="<?= $kind === 'anggota' ? 'Nama' : 'Regu' ?>"><strong><?= e($r['name']) ?></strong></td>
                    <td data-label="<?= $kind === 'anggota' ? 'Regu' : 'Ketua' ?>"><?= e($r['extra']) ?></td>
                    <td data-label="Status"><span class="badge badge--<?= $r['active'] ? 'disetujui' : 'draft' ?>"><?= $r['active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
                    <td class="cell-actions"><button type="submit" form="<?= e($fid) ?>" class="btn btn--secondary btn--sm">Simpan</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
