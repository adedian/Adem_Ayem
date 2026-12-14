<?php
/** Master Kode. Parameter: $kinds (jenis yang boleh dikelola), $kind (terpilih), $q (cari anggota), $rows, $prefixes (kode depan berlaku + panjang maks per jenis). */
$cfg = $kinds[$kind];
$example = static function (string $k, string $prefix): string {
    $rows = \App\Services\CodeService::rows($k);
    $sp = $rows === [] ? null : \App\Services\CodeService::split($rows[0]['code']);
    return $prefix . '-' . ($sp[1] ?? ($k === 'anggota' ? '001' : '01'));
};
?>
<section class="card" id="kode-depan">
    <div class="card__head"><h2 class="card__title">Ganti kode depan</h2></div>
    <p class="muted">Kode berbentuk <strong>kode depan</strong> + nomor, mis. <strong>AGT-001</strong>. Yang bisa diganti hanya kode depannya; nomor di belakang tidak bisa diubah. Setelah disimpan, daftar di bawah dan seluruh data, laporan, dan cetak otomatis memakai kode depan yang baru.</p>
    <form method="post" action="<?= e(url('/master/kode')) ?>" class="form form--wide">
        <?= csrf_field() ?>
        <input type="hidden" name="jenis" value="<?= e($kind) ?>">
        <?php foreach ($kinds as $k => $c): $p = $prefixes[$k]; ?>
            <div class="field">
                <label for="prefix_<?= e($k) ?>"><?= e($c['label']) ?> (kode depan)</label>
                <input id="prefix_<?= e($k) ?>" class="input" type="text" name="prefix[<?= e($k) ?>]" value="<?= e($p['value']) ?>" maxlength="<?= (int) $p['max'] ?>" autocomplete="off" spellcheck="false" required>
                <small class="field__hint">Contoh hasil sekarang: <strong><?= e($example($k, $p['value'])) ?></strong>. Paling banyak <?= (int) $p['max'] ?> karakter: huruf, angka, titik, atau garis miring.</small>
            </div>
        <?php endforeach; ?>
        <div class="actions"><button type="submit" class="btn btn--primary">Simpan kode depan</button></div>
    </form>
</section>

<section class="card">
    <div class="card__head">
        <h2 class="card__title"><?= e($cfg['label']) ?> <span class="muted">· <?= count($rows) ?></span></h2>
    </div>

    <div class="chips" role="tablist" aria-label="Jenis kode">
        <?php foreach ($kinds as $code => $k): ?>
            <a class="chip<?= $code === $kind ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $code === $kind ? 'true' : 'false' ?>" href="<?= e(url('/master/kode?jenis=' . rawurlencode($code))) ?>"><?= e($k['label']) ?></a>
        <?php endforeach; ?>
    </div>

    <p class="muted"><?= e($cfg['hint']) ?> Daftar ini hanya untuk dilihat; kode berubah otomatis mengikuti kode depan di atas.</p>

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
            <thead><tr><th><?= e($cfg['label']) ?></th><th><?= $kind === 'anggota' ? 'Nama' : 'Regu' ?></th><th><?= $kind === 'anggota' ? 'Regu' : 'Ketua' ?></th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td data-label="<?= e($cfg['label']) ?>"><strong><?= e($r['code']) ?></strong></td>
                    <td data-label="<?= $kind === 'anggota' ? 'Nama' : 'Regu' ?>"><?= e($r['name']) ?></td>
                    <td data-label="<?= $kind === 'anggota' ? 'Regu' : 'Ketua' ?>"><?= e($r['extra']) ?></td>
                    <td data-label="Status"><span class="badge badge--<?= $r['active'] ? 'disetujui' : 'draft' ?>"><?= $r['active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
