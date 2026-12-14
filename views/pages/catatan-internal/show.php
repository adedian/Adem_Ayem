<?php /** Rincian catatan internal. Parameter: $n */ ?>
<article class="card">
    <div class="card__head">
        <h2 class="card__title"><?= e($n['title']) ?></h2>
        <span class="badge badge--draft">Khusus Superadmin</span>
    </div>
    <p class="muted">Dibuat <?= e(date('d-m-Y H:i', strtotime((string) $n['created_at']))) ?> oleh <?= e($n['author']) ?><?= (string) $n['updated_at'] !== (string) $n['created_at'] ? ' · diubah ' . e(date('d-m-Y H:i', strtotime((string) $n['updated_at']))) : '' ?></p>
    <div class="info-body"><?= nl2br(e((string) $n['body'])) ?></div>
    <div class="actions">
        <a class="btn btn--secondary" href="<?= e(url('/catatan-internal/' . (int) $n['id'] . '/ubah')) ?>">Ubah</a>
        <form class="inline" method="post" action="<?= e(url('/catatan-internal/' . (int) $n['id'] . '/hapus')) ?>">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn--danger" data-confirm="Hapus catatan ini? Catatan disembunyikan dari daftar; jejaknya tetap tersimpan.">Hapus</button>
        </form>
        <a class="btn btn--link" href="<?= e(url('/catatan-internal')) ?>">Daftar catatan</a>
    </div>
</article>
