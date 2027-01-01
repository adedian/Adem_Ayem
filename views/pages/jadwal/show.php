<?php
/** Detail Jadwal Cicilan satu pinjaman. Parameter: $loan, $payments, $history. */
use App\Services\InstallmentScheduleService as S;

$done  = count(array_filter($loan['items'], static fn (array $i): bool => $i['status'] === S::SUDAH));
?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Jadwal <?= e($loan['loan_no']) ?> <?= jadwal_badge($loan['status']) ?></h2>
        <a class="btn btn--secondary" href="<?= e(url('/jadwal-cicilan')) ?>">Kembali ke jadwal</a>
    </div>
    <dl class="dl">
        <div><dt>Anggota</dt><dd><a href="<?= e(url('/anggota/' . (int) $loan['member_id'])) ?>"><?= e($loan['member_name']) ?></a> <span class="muted">· <?= e($loan['member_no']) ?></span></dd></div>
        <div><dt>Regu / Ketua Regu</dt><dd><?= e($loan['team_name']) ?> · <?= e($loan['leader_name']) ?></dd></div>
        <div><dt>Transaksi pinjaman</dt><dd><a href="<?= e(url('/transaksi/' . (int) $loan['loan_trx_id'])) ?>"><?= e($loan['loan_no']) ?></a></dd></div>
        <div><dt>Tanggal pinjaman</dt><dd><?= e(date_id($loan['disbursed_on'])) ?></dd></div>
        <div><dt>Total pinjaman</dt><dd><?= e(money($loan['principal'])) ?></dd></div>
        <div><dt>Bunga</dt><dd><?= e(number_format($loan['rate'], 2, ',', '.')) ?>% per bulan flat = <strong><?= e(money($loan['interest'])) ?></strong> (dibayar di muka)</dd></div>
        <div><dt>Total tagihan</dt><dd><strong><?= e(money($loan['total_due'])) ?></strong></dd></div>
        <div><dt>Tenor</dt><dd><?= (int) $loan['tenor'] ?> bulan · cicilan <?= e(money($loan['installment'])) ?>/bulan</dd></div>
        <div><dt>Terbayar</dt><dd><?= e(money($loan['paid'])) ?> <span class="muted">(<?= (int) $done ?> dari <?= (int) $loan['tenor'] ?> cicilan lunas)</span></dd></div>
        <div><dt>Sisa pinjaman</dt><dd><strong><?= e(money($loan['outstanding'])) ?></strong></dd></div>
        <div><dt>Cicilan berikutnya</dt><dd><?= $loan['next'] === null ? '<span class="muted">Tidak ada (lunas)</span>' : 'Ke-' . (int) $loan['next']['seq'] . ' · ' . e(date_id($loan['next']['due_date'])) . ' · ' . e(money($loan['next']['remaining'])) ?></dd></div>
    </dl>
</section>

<section class="card">
    <h2 class="card__title">Jadwal per cicilan</h2>
    <div class="table-wrap">
        <table class="table table--stack table--jadwal">
            <thead><tr><th class="num">Cicilan</th><th>Jatuh tempo</th><th class="num">Kewajiban</th><th class="num">Dibayar</th><th class="num">Sisa</th><th>Tgl bayar terakhir</th><th class="num">Menunggu validasi</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($loan['items'] as $i):
                $isNext = $loan['next'] !== null && $loan['next']['installment_id'] === $i['installment_id']; ?>
                <tr class="<?= $i['status'] === S::TERLAMBAT ? 'jadwal-row--late' : ($isNext ? 'jadwal-row--next' : '') ?>">
                    <td data-label="Cicilan" class="num">Ke-<?= (int) $i['seq'] ?> / <?= (int) $loan['tenor'] ?></td>
                    <td data-label="Jatuh tempo" class="nowrap"><?= e(date_id($i['due_date'])) ?></td>
                    <td data-label="Kewajiban" class="num"><?= e(money($i['amount_due'])) ?></td>
                    <td data-label="Dibayar" class="num"><?= $i['paid'] > 0 ? e(money($i['paid'])) : '<span class="muted">-</span>' ?></td>
                    <td data-label="Sisa" class="num"><?= $i['remaining'] > 0 ? '<strong>' . e(money($i['remaining'])) . '</strong>' : '<span class="muted">-</span>' ?></td>
                    <td data-label="Tgl bayar terakhir" class="nowrap"><?= $i['last_paid_on'] === null ? '<span class="muted">-</span>' : e(date_id($i['last_paid_on'])) ?></td>
                    <td data-label="Menunggu validasi" class="num"><?= $i['pending'] > 0 ? e(money($i['pending'])) : '<span class="muted">-</span>' ?></td>
                    <td data-label="Status"><?= jadwal_badge($i['status']) ?><?= $i['partial'] ? '<br><span class="muted">dibayar sebagian</span>' : '' ?><?= $i['status'] === S::TERLAMBAT ? '<br><span class="muted">' . (int) $i['days'] . ' hari</span>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr>
                <th colspan="2">Jumlah</th>
                <th class="num" data-label="Kewajiban"><?= e(money((int) array_sum(array_column($loan['items'], 'amount_due')))) ?></th>
                <th class="num" data-label="Dibayar"><?= e(money((int) array_sum(array_column($loan['items'], 'paid')))) ?></th>
                <th class="num" data-label="Sisa"><?= e(money((int) array_sum(array_column($loan['items'], 'remaining')))) ?></th>
                <th colspan="3"></th>
            </tr></tfoot>
        </table>
    </div>
    <?php if (is_head()): ?><p class="muted">Pembayaran dibagi ke cicilan paling tua dulu. Pembayaran sebagian mengurangi sisa cicilan yang sedang berjalan; pelunasan lebih awal menutup cicilan berikutnya sehingga pinjaman Lunas.</p><?php endif; ?>
</section>

<section class="card">
    <h2 class="card__title">Pembayaran yang dialokasikan</h2>
    <?php if ($payments === []): ?>
        <p class="empty">Belum ada pembayaran angsuran untuk pinjaman ini.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Tanggal bayar</th><th>No. Dokumen</th><th class="num">Dialokasikan</th><th>Untuk cicilan</th><th>Status</th><th>Divalidasi</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $p): ?>
                <tr>
                    <td data-label="Tanggal bayar" class="nowrap"><?= e(date_id($p['date'])) ?></td>
                    <td data-label="No. Dokumen"><a href="<?= e(url('/transaksi/' . (int) $p['transaction_id'])) ?>"><?= e($p['doc_no']) ?></a></td>
                    <td data-label="Dialokasikan" class="num"><?= e(money($p['allocated'])) ?></td>
                    <td data-label="Untuk cicilan">Ke-<?= e($p['seqs']) ?></td>
                    <td data-label="Status"><?= e($p['status']) ?><?= $p['counts'] ? '' : ' <span class="muted">· tidak dihitung</span>' ?></td>
                    <td data-label="Divalidasi"><?= $p['validated_by'] === null ? '<span class="muted">-</span>' : e($p['validated_by']) . ' <span class="muted">· ' . e(date_id(substr($p['validated_at'], 0, 10))) . '</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<section class="card">
    <h2 class="card__title">Riwayat perubahan dan validasi</h2>
    <?php if ($history === []): ?>
        <p class="empty">Belum ada riwayat validasi.</p>
    <?php else: ?>
    <ul class="jadwal-hist">
        <?php foreach ($history as $h): ?>
            <li><strong><?= e($h['doc_no']) ?></strong> · <?= e(str_replace('_', ' ', strtolower((string) ($h['from_status'] ?? 'baru')))) ?> &rarr; <?= e(str_replace('_', ' ', strtolower((string) $h['to_status']))) ?>
                <span class="muted">· <?= e((string) ($h['actor_name'] ?? '-')) ?> · <?= e(date_id(substr((string) $h['created_at'], 0, 10)) . ' ' . substr((string) $h['created_at'], 11, 5)) ?></span><?= !empty($h['note']) ? '<br><span class="muted">' . e((string) $h['note']) . '</span>' : '' ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
