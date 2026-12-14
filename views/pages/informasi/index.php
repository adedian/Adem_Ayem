<?php /** Pusat Informasi. Parameter: $rows, $pager, $q, $canCreate, $targets */ ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Pusat Informasi <span class="muted">· <?= (int) $pager['total'] ?></span></h2>
        <?php if ($canCreate): ?><a class="btn btn--primary" href="<?= e(url('/informasi/baru')) ?>">Pengumuman baru</a><?php endif; ?>
    </div>
    <form class="toolbar" method="get" action="<?= e(url('/informasi')) ?>">
        <div class="toolbar__search">
            <label class="sr-only" for="q">Cari pengumuman</label>
            <input id="q" class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Cari judul atau isi" maxlength="60">
        </div>
        <button type="submit" class="btn btn--secondary">Cari</button>
        <?php if ($q !== ''): ?><a class="btn btn--link" href="<?= e(url('/informasi')) ?>">Atur ulang</a><?php endif; ?>
    </form>

    <?php if ($rows === []): ?>
        <p class="empty">Belum ada pengumuman untuk Anda.</p>
    <?php else: ?>
    <ul class="info-list">
        <?php foreach ($rows as $a): ?>
            <li class="info-item">
                <a class="info-item__title" href="<?= e(url('/informasi/' . (int) $a['id'])) ?>"><?= e($a['title']) ?></a>
                <p class="info-item__body"><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', (string) $a['body']) ?? '', 0, 160, '…')) ?></p>
                <p class="info-item__meta muted">
                    <?= e($a['author']) ?> · <?= e(date('d-m-Y H:i', strtotime((string) ($a['published_at'] ?? $a['created_at'])))) ?>
                    · <?= e($targets[$a['target_type']] ?? $a['target_type']) ?>
                    <?php if ($a['status'] !== 'TERBIT'): ?><span class="badge badge--draft">Draft</span><?php endif; ?>
                </p>
            </li>
        <?php endforeach; ?>
    </ul>
    <?= \App\Core\View::include('partials/pagination', ['pager' => $pager, 'basePath' => '/informasi', 'query' => ['q' => $q]]) ?>
    <?php endif; ?>
</section>
