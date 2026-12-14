<?php /** Catatan Internal (khusus Superadmin). Parameter: $rows, $pager, $q */ ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Catatan Internal <span class="muted">· <?= (int) $pager['total'] ?></span></h2>
        <a class="btn btn--primary" href="<?= e(url('/catatan-internal/baru')) ?>">Catatan baru</a>
    </div>
    <p class="muted">Hanya Superadmin yang bisa melihat dan mengisi catatan ini. Terpisah dari Pusat Informasi; tidak tampil ke Admin maupun Anggota.</p>
    <form class="toolbar" method="get" action="<?= e(url('/catatan-internal')) ?>">
        <div class="toolbar__search">
            <label class="sr-only" for="q">Cari catatan</label>
            <input id="q" class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Cari judul atau isi" maxlength="60">
        </div>
        <button type="submit" class="btn btn--secondary">Cari</button>
        <?php if ($q !== ''): ?><a class="btn btn--link" href="<?= e(url('/catatan-internal')) ?>">Atur ulang</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?>
        <p class="empty">Belum ada catatan internal.</p>
    <?php else: ?>
    <ul class="info-list">
        <?php foreach ($rows as $n): ?>
            <li class="info-item">
                <a class="info-item__title" href="<?= e(url('/catatan-internal/' . (int) $n['id'])) ?>"><?= e($n['title']) ?></a>
                <p class="info-item__body"><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $n['body']) ?? '', 0, 160, '…')) ?></p>
                <p class="info-item__meta muted"><?= e($n['author']) ?> · <?= e(date('d-m-Y H:i', strtotime((string) $n['created_at']))) ?></p>
            </li>
        <?php endforeach; ?>
    </ul>
    <?= \App\Core\View::include('partials/pagination', ['pager' => $pager, 'basePath' => '/catatan-internal', 'query' => ['q' => $q]]) ?>
    <?php endif; ?>
</section>
