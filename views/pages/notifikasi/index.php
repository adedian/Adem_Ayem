<?php /** Notifikasi. Parameter: $rows, $pager, $unread, $unreadOnly, $linked */ ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Notifikasi <span class="muted">· <?= (int) $unread ?> belum dibaca</span></h2>
        <?php if ($unread > 0): ?>
            <form class="inline" method="post" action="<?= e(url('/notifikasi/baca-semua')) ?>"><?= csrf_field() ?><button type="submit" class="btn btn--secondary">Tandai semua dibaca</button></form>
        <?php endif; ?>
    </div>
    <?php if (is_head()): ?><p class="muted">Pemberitahuan saat transaksi Anda sudah divalidasi (disetujui atau ditolak). Hanya Anda yang melihat notifikasi ini.</p><?php endif; ?>
    <div class="tabs" role="tablist">
        <a class="tabs__item<?= $unreadOnly ? '' : ' is-active' ?>" href="<?= e(url('/notifikasi')) ?>">Semua</a>
        <a class="tabs__item<?= $unreadOnly ? ' is-active' : '' ?>" href="<?= e(url('/notifikasi?tampil=belum')) ?>">Belum dibaca</a>
    </div>

    <?php if (!$linked): ?>
        <p class="empty">Akun ini belum terhubung ke data anggota, jadi tidak ada notifikasi transaksi.</p>
    <?php elseif ($rows === []): ?>
        <p class="empty"><?= $unreadOnly ? 'Tidak ada notifikasi yang belum dibaca.' : 'Belum ada notifikasi.' ?></p>
    <?php else: ?>
    <ul class="notif-list">
        <?php foreach ($rows as $n): $isNew = $n['read_at'] === null; ?>
            <li class="notif<?= $isNew ? ' is-unread' : '' ?> notif--<?= $n['kind'] === 'DISETUJUI' ? 'ok' : 'no' ?>">
                <div class="notif__main">
                    <strong><?= e(\App\Services\NotificationService::title($n)) ?></strong>
                    <span class="notif__amount"><?= e(money((int) $n['amount'])) ?></span>
                    <p class="muted"><?= e($n['doc_no']) ?> · tanggal transaksi <?= e(date_id((string) $n['trx_date'])) ?> · <?= e(date('d-m-Y H:i', strtotime((string) $n['created_at']))) ?></p>
                    <?php if ($n['kind'] === 'DITOLAK' && !empty($n['note'])): ?><p class="notif__reason">Alasan penolakan: <?= e($n['note']) ?></p><?php endif; ?>
                </div>
                <div class="notif__actions">
                    <?php if ((int) $n['linkable'] === 1): ?><a class="btn btn--secondary btn--sm" href="<?= e(url('/notifikasi/' . (int) $n['id'] . '/buka')) ?>">Lihat transaksi</a><?php endif; ?>
                    <?php if ($isNew): ?>
                        <form class="inline" method="post" action="<?= e(url('/notifikasi/' . (int) $n['id'] . '/baca')) ?>"><?= csrf_field() ?><button type="submit" class="btn btn--link btn--sm">Tandai dibaca</button></form>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
    <?= \App\Core\View::include('partials/pagination', ['pager' => $pager, 'basePath' => '/notifikasi', 'query' => ['tampil' => $unreadOnly ? 'belum' : '']]) ?>
    <?php endif; ?>
</section>
