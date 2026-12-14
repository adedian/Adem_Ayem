<?php
/**
 * Jadwal Cicilan: ringkasan, saringan, dan daftar pinjaman (atau cicilan). Hanya membaca dari pinjaman dan pembayaran yang ada.
 * Parameter: $filters, $rows, $summary, $pager, $teams, $leaders, $showTeam, $canExport.
 */
use App\Services\InstallmentScheduleService as S;

$cicilan = $filters['view'] === 'cicilan';
$query   = ['q' => $filters['q'], 'anggota' => $filters['anggota'], 'regu' => $filters['team'], 'ketua' => $filters['ketua'], 'status' => $filters['status'],
            'dari' => $filters['dari'], 'sampai' => $filters['sampai'], 'tampilan' => $cicilan ? 'cicilan' : ''];
$tab     = static fn (string $v): string => url('/jadwal-cicilan?' . http_build_query(array_filter(['tampilan' => $v === 'cicilan' ? 'cicilan' : ''] + $query, static fn ($x) => $x !== '' && $x !== 0)));
$statuses = $cicilan ? array_diff_key(S::LABELS, ['LUNAS' => 1]) : array_diff_key(S::LABELS, ['SUDAH' => 1]);
?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Jadwal Cicilan <span class="muted">· <?= (int) $summary['loans'] ?> pinjaman</span></h2>
        <div class="card__actions no-print">
            <?= \App\Core\View::include('partials/print-button', ['key' => 'jadwal', 'canExport' => $canExport, 'excelPath' => '/cetak/jadwal/excel']) ?>
        </div>
    </div>
    <?php if (is_head()): ?><p class="muted">
        Kewajiban pembayaran dari pinjaman yang sudah disetujui, per <strong><?= e(date_id(date('Y-m-d'))) ?></strong>. Halaman ini hanya menampilkan: nominal cicilan dari jadwal pinjaman,
        dibayar dan sisa dari pembayaran angsuran yang <em>sudah disetujui</em> (pembayaran yang menunggu validasi, ditolak, dibatalkan, atau dihapus tidak mengurangi sisa).
        Jatuh tempo = hari dan minggu yang diatur Superadmin di Pengaturan (bawaan: Minggu pertama) pada bulan ke-n sesudah pinjaman disetujui; <em>Segera jatuh tempo</em> = dalam <?= (int) S::WINDOW_DAYS ?> hari. Tidak ada denda.
    </p><?php endif; ?>

    <div class="stats stats--report stats--jadwal">
        <div class="stat"><span class="stat__label">Total pinjaman aktif</span><strong class="stat__value"><?= e(number_format($summary['active'], 0, ',', '.')) ?></strong><span class="stat__hint">Tagihan <?= e(money($summary['active_total'])) ?></span></div>
        <div class="stat"><span class="stat__label">Total cicilan terbayar</span><strong class="stat__value"><?= e(money($summary['paid'])) ?></strong></div>
        <div class="stat"><span class="stat__label">Total sisa pinjaman</span><strong class="stat__value"><?= e(money($summary['outstanding'])) ?></strong></div>
        <div class="stat"><span class="stat__label">Cicilan segera jatuh tempo</span><strong class="stat__value"><?= e(number_format($summary['soon'] + $summary['today'], 0, ',', '.')) ?></strong><span class="stat__hint"><?= (int) $summary['today'] ?> jatuh tempo hari ini</span></div>
        <div class="stat"><span class="stat__label">Cicilan terlambat</span><strong class="stat__value<?= $summary['late'] > 0 ? ' stat__value--negative' : '' ?>"><?= e(number_format($summary['late'], 0, ',', '.')) ?></strong></div>
        <div class="stat"><span class="stat__label">Pinjaman lunas</span><strong class="stat__value"><?= e(number_format($summary['lunas'], 0, ',', '.')) ?></strong></div>
    </div>

    <form class="toolbar no-print" method="get" action="<?= e(url('/jadwal-cicilan')) ?>" data-jadwal-filter>
        <?php if ($cicilan): ?><input type="hidden" name="tampilan" value="cicilan"><?php endif; ?>
        <?= \App\Core\View::include('partials/member-filter', ['p' => ['value' => (int) $filters['anggota']]]) ?>
        <div class="toolbar__field toolbar__field--text">
            <label class="sr-only" for="j_q">Nomor pinjaman atau nama anggota</label>
            <input id="j_q" class="input" type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Cari no. pinjaman / nama" maxlength="60">
        </div>
        <?php if ($teams !== []): ?>
        <div class="toolbar__field toolbar__field--select">
            <label class="sr-only" for="j_regu">Regu</label>
            <select id="j_regu" class="input" name="regu" title="Regu">
                <option value="0">Semua regu</option>
                <?php foreach ($teams as $t): ?><option value="<?= (int) $t['id'] ?>"<?= (int) $filters['team'] === (int) $t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if ($leaders !== []): ?>
        <div class="toolbar__field toolbar__field--select">
            <label class="sr-only" for="j_ketua">Ketua Regu</label>
            <select id="j_ketua" class="input" name="ketua" title="Ketua Regu">
                <option value="0">Semua Ketua Regu</option>
                <?php foreach ($leaders as $l): ?><option value="<?= (int) $l['id'] ?>"<?= (int) $filters['ketua'] === (int) $l['id'] ? ' selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="toolbar__field toolbar__field--select">
            <label class="sr-only" for="j_status">Status</label>
            <select id="j_status" class="input" name="status" title="Status">
                <option value="">Semua status</option>
                <?php foreach ($statuses as $k => $label): ?><option value="<?= e($k) ?>"<?= $filters['status'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="toolbar__field toolbar__field--date">
            <label class="toolbar__label" for="j_dari">Jatuh tempo dari</label>
            <input id="j_dari" class="input" type="date" name="dari" value="<?= e($filters['dari']) ?>">
        </div>
        <div class="toolbar__field toolbar__field--date">
            <label class="toolbar__label" for="j_sampai">sampai</label>
            <input id="j_sampai" class="input" type="date" name="sampai" value="<?= e($filters['sampai']) ?>">
        </div>
        <button type="submit" class="btn btn--primary">Terapkan Filter</button>
        <a class="btn btn--link" href="<?= e(url('/jadwal-cicilan' . ($cicilan ? '?tampilan=cicilan' : ''))) ?>">Reset</a>
    </form>

    <nav class="tabs no-print" aria-label="Tampilan jadwal">
        <a class="tabs__item<?= $cicilan ? '' : ' is-active' ?>" href="<?= e($tab('pinjaman')) ?>"<?= $cicilan ? '' : ' aria-current="page"' ?>>Per pinjaman</a>
        <a class="tabs__item<?= $cicilan ? ' is-active' : '' ?>" href="<?= e($tab('cicilan')) ?>"<?= $cicilan ? ' aria-current="page"' : '' ?>>Per cicilan</a>
    </nav>

    <?php if ($rows === []): ?>
        <p class="empty">Tidak ada <?= $cicilan ? 'cicilan' : 'pinjaman' ?> untuk saringan ini.</p>
    <?php elseif (!$cicilan): ?>
    <div class="table-wrap">
        <table class="table table--stack table--jadwal">
            <thead><tr>
                <th>Anggota</th><?php if ($showTeam): ?><th>Regu / Ketua Regu</th><?php endif; ?><th>No. Pinjaman</th><th>Tgl pinjaman</th>
                <th class="num">Total pinjaman</th><th class="num">Bunga</th><th class="num">Tenor</th><th class="num">Cicilan/bulan</th>
                <th class="num">Terbayar</th><th class="num">Sisa pinjaman</th><th>Cicilan berikutnya</th><th>Status</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $l):
                $done = count(array_filter($l['items'], static fn (array $i): bool => $i['status'] === S::SUDAH)); ?>
                <tr>
                    <td data-label="Anggota"><a href="<?= e(url('/anggota/' . (int) $l['member_id'])) ?>"><?= e($l['member_name']) ?></a> <span class="muted">· <?= e($l['member_no']) ?></span></td>
                    <?php if ($showTeam): ?><td data-label="Regu / Ketua Regu"><?= e($l['team_name']) ?><br><span class="muted"><?= e($l['leader_name']) ?></span></td><?php endif; ?>
                    <td data-label="No. Pinjaman" class="nowrap"><a href="<?= e(url('/jadwal-cicilan/' . (int) $l['loan_id'])) ?>"><?= e($l['loan_no']) ?></a></td>
                    <td data-label="Tgl pinjaman" class="nowrap"><?= e(date_id($l['disbursed_on'])) ?></td>
                    <td data-label="Total pinjaman" class="num"><?= e(money($l['principal'])) ?></td>
                    <td data-label="Bunga" class="num"><?= e(money($l['interest'])) ?></td>
                    <td data-label="Tenor" class="num"><?= (int) $l['tenor'] ?> bln</td>
                    <td data-label="Cicilan/bulan" class="num"><?= e(money($l['installment'])) ?></td>
                    <td data-label="Terbayar" class="num"><?= e(money($l['paid'])) ?><br><span class="muted"><?= (int) $done ?> / <?= (int) $l['tenor'] ?> cicilan</span></td>
                    <td data-label="Sisa pinjaman" class="num"><strong><?= e(money($l['outstanding'])) ?></strong></td>
                    <td data-label="Cicilan berikutnya">
                        <?php if ($l['next'] === null): ?><span class="muted">-</span>
                        <?php else: ?>Ke-<?= (int) $l['next']['seq'] ?> · <?= e(date_id($l['next']['due_date'])) ?><br><span class="muted"><?= e(money($l['next']['remaining'])) ?><?= $l['next']['partial'] ? ' (sisa)' : '' ?></span><?php endif; ?>
                    </td>
                    <td data-label="Status"><?= jadwal_badge($l['status']) ?><?= $l['late'] > 1 ? '<br><span class="muted">' . (int) $l['late'] . ' cicilan terlambat</span>' : '' ?></td>
                    <td class="cell-actions"><a class="btn btn--secondary btn--sm" href="<?= e(url('/jadwal-cicilan/' . (int) $l['loan_id'])) ?>">Detail</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack table--jadwal">
            <thead><tr>
                <th>Anggota</th><?php if ($showTeam): ?><th>Regu / Ketua Regu</th><?php endif; ?><th>No. Pinjaman</th><th>Pinjaman bulan</th><th class="num">Cicilan</th><th>Jatuh tempo</th>
                <th class="num">Nominal</th><th class="num">Dibayar</th><th class="num">Sisa</th><th>Tgl bayar terakhir</th><th>Status</th>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $l = $r['loan']; ?>
                <tr>
                    <td data-label="Anggota"><a href="<?= e(url('/anggota/' . (int) $l['member_id'])) ?>"><?= e($l['member_name']) ?></a> <span class="muted">· <?= e($l['member_no']) ?></span></td>
                    <?php if ($showTeam): ?><td data-label="Regu / Ketua Regu"><?= e($l['team_name']) ?><br><span class="muted"><?= e($l['leader_name']) ?></span></td><?php endif; ?>
                    <td data-label="No. Pinjaman" class="nowrap"><a href="<?= e(url('/jadwal-cicilan/' . (int) $l['loan_id'])) ?>"><?= e($l['loan_no']) ?></a></td>
                    <td data-label="Pinjaman bulan" class="nowrap"><?= e(month_label($l['disbursed_on'])) ?></td>
                    <td data-label="Cicilan" class="num">Ke-<?= (int) $r['seq'] ?> / <?= (int) $l['tenor'] ?></td>
                    <td data-label="Jatuh tempo" class="nowrap"><?= e(date_id($r['due_date'])) ?></td>
                    <td data-label="Nominal" class="num"><?= e(money($r['amount_due'])) ?></td>
                    <td data-label="Dibayar" class="num"><?= $r['paid'] > 0 ? e(money($r['paid'])) : '<span class="muted">-</span>' ?></td>
                    <td data-label="Sisa" class="num"><?= $r['remaining'] > 0 ? '<strong>' . e(money($r['remaining'])) . '</strong>' : '<span class="muted">-</span>' ?></td>
                    <td data-label="Tgl bayar terakhir" class="nowrap"><?= $r['last_paid_on'] === null ? '<span class="muted">-</span>' : e(date_id($r['last_paid_on'])) ?></td>
                    <td data-label="Status"><?= jadwal_badge($r['status']) ?><?= $r['partial'] ? '<br><span class="muted">dibayar sebagian</span>' : '' ?><?= $r['status'] === S::TERLAMBAT ? '<br><span class="muted">' . (int) $r['days'] . ' hari</span>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <div class="no-print"><?= \App\Core\View::include('partials/pagination', ['pager' => $pager, 'query' => $query, 'basePath' => '/jadwal-cicilan']) ?></div>
</section>
