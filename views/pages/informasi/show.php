<?php /** Rincian pengumuman. Parameter: $a, $canEdit, $targets */ ?>
<article class="card">
    <div class="card__head">
        <h2 class="card__title"><?= e($a['title']) ?></h2>
        <?php if ($a['status'] !== 'TERBIT'): ?><span class="badge badge--draft">Draft</span><?php endif; ?>
    </div>
    <p class="muted">
        Oleh <?= e($a['author']) ?> · <?= e(date('d-m-Y H:i', strtotime((string) ($a['published_at'] ?? $a['created_at'])))) ?>
        · Untuk: <?= e($targets[$a['target_type']] ?? $a['target_type']) ?><?= $a['target_labels'] !== [] ? ' (' . e(implode(', ', $a['target_labels'])) . ')' : '' ?>
    </p>
    <div class="info-body"><?= nl2br(e((string) $a['body'])) ?></div>

    <?php if ($canEdit): ?>
    <div class="actions">
        <a class="btn btn--secondary" href="<?= e(url('/informasi/' . (int) $a['id'] . '/ubah')) ?>">Ubah</a>
        <form class="inline" method="post" action="<?= e(url('/informasi/' . (int) $a['id'] . '/hapus')) ?>">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn--danger" data-confirm="Hapus pengumuman ini?">Hapus</button>
        </form>
    </div>
    <?php endif; ?>
</article>
