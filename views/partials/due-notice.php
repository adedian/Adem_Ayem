<?php
/**
 * Pengingat jatuh tempo (khusus Superadmin). Parameter: $due (DueNotificationService::forUser).
 * Dirender dari data terkini setiap halaman dibuka dan ikut pembaruan langsung dashboard.
 */
$total = count($due['late']) + count($due['soon']);
$show  = 5;   // dashboard ringkas: lima teratas per kelompok; selebihnya lewat tautan "lihat semua"
$moreLate = max(0, count($due['late']) - $show);
$moreSoon = max(0, count($due['soon']) - $show);
$row = static function (array $i): string {
    $cls = $i['days'] < 0 ? 'due-item--late' : ($i['days'] === 0 ? 'due-item--today' : 'due-item--soon');
    return '<li class="due-item ' . $cls . '">'
        . '<div class="due-item__main"><span><strong>' . e($i['member_name']) . '</strong> <span class="muted">· ' . e($i['member_no']) . '</span></span>'
        . '<span class="due-item__team muted">Ketua regu: ' . e($i['leader_name'] ?? $i['team_name']) . '</span></div>'
        . '<div class="due-item__amount">' . e(money($i['amount'])) . '<small class="muted">' . (int) $i['installments'] . ' cicilan · ' . e($i['loan_no']) . '</small></div>'
        . '<div class="due-item__when"><span class="badge ' . ($i['days'] < 0 ? 'badge--ditolak' : ($i['days'] === 0 ? 'badge--menunggu-validasi' : 'badge--draft')) . '">' . e(\App\Services\DueNotificationService::dueText($i)) . '</span>'
        . '<small class="muted">Jatuh tempo ' . e(date_id($i['due_date'])) . '</small></div>'
        . '<div class="due-item__status"><span>' . e($i['payment_status']) . '</span>'
        . ($i['pending'] > 0 ? '<small class="muted">' . e(money($i['pending'])) . ' menunggu validasi</small>' : '') . '</div>'
        . '<a class="btn btn--secondary btn--sm" href="' . e(url('/transaksi/' . (int) $i['loan_trx_id'])) . '">Lihat pinjaman</a></li>';
};
?>
<section class="card" id="jatuh-tempo">
    <div class="card__head">
        <h2 class="card__title">Pengingat Jatuh Tempo
            <?php if (count($due['late']) > 0): ?><span class="badge badge--ditolak"><?= count($due['late']) ?> terlambat</span><?php endif; ?>
            <?php if (count($due['soon']) > 0): ?><span class="badge badge--menunggu-validasi"><?= count($due['soon']) ?> segera</span><?php endif; ?>
        </h2>
        <a class="btn btn--secondary btn--sm" href="<?= e(url('/transaksi/angsuran/tagihan')) ?>">Lihat tagihan</a>
    </div>
    <?php if ($total === 0): ?>
        <p class="empty">Tidak ada pinjaman yang terlambat atau jatuh tempo dalam <?= (int) $due['window'] ?> hari ke depan.</p>
    <?php else: ?>
        <?php if ($due['late'] !== []): ?>
            <h3 class="due-group">Terlambat · <?= e(money($due['late_amount'])) ?></h3>
            <ul class="due-list"><?php foreach (array_slice($due['late'], 0, $show) as $i) { echo $row($i); } ?></ul>
            <?php if (count($due['late']) > $show): ?><p class="muted">dan <?= (int) $moreLate ?> pinjaman terlambat lainnya · <a href="<?= e(url('/transaksi/angsuran/tunggakan')) ?>">lihat semua</a></p><?php endif; ?>
        <?php endif; ?>
        <?php if ($due['soon'] !== []): ?>
            <h3 class="due-group">Mendekati jatuh tempo (<?= (int) $due['window'] ?> hari) · <?= e(money($due['soon_amount'])) ?></h3>
            <ul class="due-list"><?php foreach (array_slice($due['soon'], 0, $show) as $i) { echo $row($i); } ?></ul>
            <?php if (count($due['soon']) > $show): ?><p class="muted">dan <?= (int) $moreSoon ?> pinjaman lainnya · <a href="<?= e(url('/transaksi/angsuran/tagihan')) ?>">lihat semua</a></p><?php endif; ?>
        <?php endif; ?>
        <p class="muted report__note">Satu baris per pinjaman, dihitung dari transaksi yang sebenarnya: cicilan yang sudah dibayar (disetujui) hilang dari daftar ini otomatis. Hanya Superadmin yang melihat pengingat ini.</p>
    <?php endif; ?>
</section>
