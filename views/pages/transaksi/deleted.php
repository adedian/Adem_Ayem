<?php $canPurge = can('transaction.delete'); ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Riwayat penghapusan transaksi <span class="muted">· <?= (int) $pager['total'] ?></span></h2>
    </div>
    <p class="muted">Setiap transaksi yang dihapus Superadmin tercatat di sini selamanya (siapa, kapan, alasan, isi lama). Isi catatan tidak bisa diubah<?= can('transaction.delete') ? '; hanya Superadmin yang bisa menghapus satu catatan, dan isinya tetap terekam di Audit' : '' ?>.</p>
    <?php if ($rows === []): ?>
        <p class="empty">Belum ada transaksi yang dihapus.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Dihapus</th><th>No. dokumen</th><th>Jenis</th><th>Anggota</th><th class="num">Nominal</th><th>Status saat dihapus</th><th>Alasan</th><th>Oleh</th><?php if ($canPurge): ?><th></th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td data-label="Dihapus" class="nowrap"><?= e(date('d-m-Y H:i', strtotime((string) $r['created_at']))) ?></td>
                    <td data-label="No. dokumen" class="nowrap"><?= e($r['doc_no']) ?><?= $r['reverses_id'] !== null ? ' <span class="tag">Pembalik</span>' : '' ?>
                        <?php if ((int) $r['root_id'] !== (int) $r['transaction_id']): ?><span class="tag">Ikut terhapus</span><?php endif; ?></td>
                    <td data-label="Jenis"><?= e($types[$r['type']] ?? $r['type']) ?></td>
                    <td data-label="Anggota"><?= $r['member_name'] !== null ? e($r['member_name']) . ($r['team_name'] !== null ? ' <span class="muted">· ' . e($r['team_name']) . '</span>' : '') : '<span class="muted">-</span>' ?></td>
                    <td data-label="Nominal" class="num"><?= e(money(($r['reverses_id'] !== null ? -1 : 1) * (int) $r['amount'])) ?></td>
                    <td data-label="Status"><?= status_badge((string) $r['status_before']) ?></td>
                    <td data-label="Alasan"><?= e($r['reason']) ?></td>
                    <td data-label="Oleh"><?= e($r['deleted_by_name']) ?></td>
                    <?php if ($canPurge): ?>
                    <td class="nowrap">
                        <form class="inline" method="post" action="<?= e(url('/transaksi/dihapus/' . (int) $r['id'] . '/hapus')) ?>">
                            <?= csrf_field() ?><input type="hidden" name="page" value="<?= (int) $pager['page'] ?>">
                            <button type="submit" class="btn btn--danger btn--sm" data-confirm="Hapus catatan penghapusan <?= e($r['doc_no']) ?> dari riwayat? Catatan ini hilang dari daftar dan tidak bisa dikembalikan (isinya tetap terekam di Audit). Transaksinya sendiri tetap terhapus.">Hapus</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= \App\Core\View::include('partials/pagination', ['pager' => $pager, 'basePath' => '/transaksi/dihapus', 'query' => []]) ?>
    <?php endif; ?>
</section>
