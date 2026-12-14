<?php
use App\Core\View;

$isGlobal = $level === 'all';
$hasTeam  = isset($team);
$hasMe    = isset($me);
$types    = \App\Models\Transaction::TYPE_LABELS;
$chart    = static fn (?array $c): string => $c === null ? '' : View::include('partials/chart', ['c' => $c]);
$stat     = static fn (string $label, int $value, string $hint = '', bool $negativeIsBad = false): string =>
    '<div class="stat"><span class="stat__label">' . e($label) . '</span><strong class="stat__value' . ($negativeIsBad && $value < 0 ? ' stat__value--negative' : '') . '">' . e(money($value)) . '</strong>'
    . ($hint !== '' ? '<span class="stat__hint">' . e($hint) . '</span>' : '') . '</div>';
$count    = static fn (string $label, int $value, string $hint = ''): string =>
    '<div class="stat"><span class="stat__label">' . e($label) . '</span><strong class="stat__value">' . e(number_format($value, 0, ',', '.')) . '</strong>'
    . ($hint !== '' ? '<span class="stat__hint">' . e($hint) . '</span>' : '') . '</div>';
?>
<section class="hero">
    <h2 class="hero__title">Halo, <?= e($user['name'] ?? '') ?></h2>
    <p class="hero__text">
        <?= e($roleLabel) ?><?= $period !== null ? ' · ' . e($period) : '' ?> · <?= e($month) ?>.
        <?php if ($level === 'none'): ?>Akun Anda belum tertaut ke data anggota, jadi belum ada angka yang bisa ditampilkan. Hubungi Superadmin koperasi.<?php else: ?>Semua angka dihitung dari transaksi yang sudah disetujui.<?php endif; ?>
    </p>
</section>

<?php /* ---------- ringkasan seluruh Ketua Regu: paling atas dashboard Ketua Regu ---------- */ ?>
<?php if ($hasTeam && !empty($team['coop'])): $co = $team['coop']; ?>
<section class="section" id="ringkasan-ketua-regu" aria-labelledby="ringkasan-kr-title">
    <h2 class="section__title" id="ringkasan-kr-title">Ringkasan Seluruh Ketua Regu</h2>
    <div class="stats stats--five stats--coop">
        <?php foreach ([
            ['Saldo Tabungan Total Semua Ketua Regu', (int) $co['savings'], 'Seluruh anggota dari semua regu', 'savings'],
            ['Total Sisa Pinjaman', (int) $co['outstanding'], 'Belum dilunasi, seluruh anggota semua regu', 'loan'],
            ['Bunga Dibukukan', (int) $co['interest_booked'], 'Dari pinjaman yang berlaku, sama dengan dashboard Superadmin', 'interest'],
            ['Pengeluaran Kas SHU', (int) $co['shu_expense'], 'Biaya operasional yang sudah disetujui', 'expense'],
            ['Sisa Saldo Kas', (int) $co['cash'], 'Kas koperasi setelah semua pemasukan dan pengeluaran', 'cash'],
        ] as [$label, $value, $hint, $kind]): ?>
            <div class="stat stat--coop stat--<?= e($kind) ?>">
                <span class="stat__label"><?= e($label) ?></span>
                <strong class="stat__value<?= $value < 0 ? ' stat__value--negative' : '' ?>"><?= e(money($value)) ?></strong>
                <span class="stat__hint"><?= e($hint) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if (is_head()): ?><p class="muted">Angka ini mencakup seluruh Ketua Regu, bukan hanya regu Anda. Hanya transaksi yang sudah disetujui; diperbarui otomatis saat ada transaksi, pembayaran, atau validasi.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php /* ---------- perlu perhatian ---------- */ ?>
<?php if (!empty($queue) && $queue['n'] > 0): ?>
    <div class="alert alert--warning" role="note"><strong><?= (int) $queue['n'] ?> transaksi</strong> menunggu validasi (<?= e(money((int) $queue['sum'])) ?>). <a href="<?= e(url('/validasi')) ?>">Buka antrean validasi</a></div>
<?php endif; ?>
<?php if (!empty($issues) || ($isGlobal && $summary['selisih'] !== 0)): ?>
    <div class="alert alert--danger" role="alert"><strong>Ada masalah integritas data</strong><?= !empty($issues) ? ' (' . (int) $issues . ' temuan)' : '' ?><?= $isGlobal && $summary['selisih'] !== 0 ? ', selisih pembukuan ' . e(money($summary['selisih'])) : '' ?>. Jangan menyetujui transaksi baru sebelum diperiksa: jalankan <code>php database/tools/check_integrity.php</code>.</div>
<?php endif; ?>
<?php if ($hasTeam && ($team['work']['DITOLAK'] > 0 || $team['work']['DRAFT'] > 0 || $team['work']['MENUNGGU_VALIDASI'] > 0)): $w = $team['work']; ?>
    <div class="alert <?= $w['DITOLAK'] > 0 ? 'alert--warning' : 'alert--info' ?>" role="note">
        Pekerjaan Anda:
        <?php if ($w['DITOLAK'] > 0): ?><a href="<?= e(url('/transaksi/riwayat?status=DITOLAK')) ?>"><strong><?= (int) $w['DITOLAK'] ?> ditolak</strong></a> (30 hari terakhir, perlu dicatat ulang)<?php endif; ?>
        <?php if ($w['DRAFT'] > 0): ?> · <a href="<?= e(url('/transaksi/riwayat?status=DRAFT')) ?>"><?= (int) $w['DRAFT'] ?> draft</a> belum diajukan<?php endif; ?>
        <?php if ($w['MENUNGGU_VALIDASI'] > 0): ?> · <a href="<?= e(url('/transaksi/riwayat?status=MENUNGGU_VALIDASI')) ?>"><?= (int) $w['MENUNGGU_VALIDASI'] ?> menunggu validasi</a><?php endif; ?>
    </div>
<?php endif; ?>

<?php if (!empty($announcements)): ?>
<section class="card card--tight" id="pengumuman">
    <div class="card__head">
        <h2 class="card__title">Pengumuman terbaru</h2>
        <a class="btn btn--secondary btn--sm" href="<?= e(url('/informasi')) ?>">Pusat Informasi</a>
    </div>
    <ul class="info-list info-list--compact">
        <?php foreach ($announcements as $a): ?>
            <li class="info-item"><a class="info-item__title" href="<?= e(url('/informasi/' . (int) $a['id'])) ?>"><?= e($a['title']) ?></a>
                <span class="muted"> · <?= e($a['author']) ?> · <?= e(date_id(substr((string) $a['published_at'], 0, 10))) ?></span></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php /* ---------- global: Superadmin ---------- */ ?>
<?php if ($isGlobal): ?>
<section class="section" id="ringkasan">
    <h2 class="section__title">Ringkasan koperasi</h2>
    <div class="stats stats--five">
        <?= $stat('Kas tersedia', $summary['kas_tersedia'], 'Siap dipinjamkan atau dikeluarkan', true) ?>
        <?= $stat('Saldo tabungan', $summary['saldo_tabungan'], 'Seluruh anggota') ?>
        <?= $stat('Piutang beredar', $summary['piutang_beredar'], 'Sisa tagihan pinjaman') ?>
        <?= $stat('Bunga dibukukan', $summary['bunga_dibukukan'], 'Dari pinjaman yang berlaku') ?>
        <?= $stat('Biaya', $summary['biaya'], 'Pengeluaran operasional') ?>
    </div>
    <?php if (is_head()): ?><p class="muted">Pembukuan seimbang: kas + piutang = tabungan + bunga − biaya.
        <?php if ($summary['selisih'] === 0): ?><span class="badge badge--disetujui">Selisih Rp 0</span><?php else: ?><span class="badge badge--ditolak">Selisih <?= e(money($summary['selisih'])) ?></span><?php endif; ?></p><?php endif; ?>
    <?php if (\App\Services\TransactionFlow::canRecord($user)): ?>
    <div class="actions">
        <a class="btn btn--primary" href="<?= e(url('/transaksi/simpanan/baru')) ?>">Catat simpanan</a>
        <a class="btn btn--secondary" href="<?= e(url('/transaksi/angsuran/baru')) ?>">Catat angsuran</a>
        <a class="btn btn--secondary" href="<?= e(url('/transaksi/pinjaman/baru')) ?>">Catat pinjaman</a>
    </div>
    <?php endif; ?>
</section>

<section class="section" id="saldo-regu">
    <h2 class="section__title">Saldo per Ketua Regu</h2>
    <?php if ($teams === []): ?>
        <p class="empty">Belum ada regu.</p>
    <?php else:
        $sumSav = (int) array_sum(array_column($teams, 'savings'));
        $unassigned = $summary['saldo_tabungan'] - $sumSav;
    ?>
    <div class="team-cards">
        <?php foreach ($teams as $t): ?>
            <article class="team-card">
                <header class="team-card__head">
                    <strong class="team-card__name"><?= e($t['name']) ?><?php if (($t['code'] ?? '') !== ''): ?> <span class="muted">· <?= e($t['code']) ?></span><?php endif; ?></strong>
                    <span class="muted"><?= $t['leader'] !== null ? 'Ketua: ' . e($t['leader']) : 'Belum ada ketua' ?></span>
                </header>
                <p class="team-card__value"><?= e(money($t['savings'])) ?></p>
                <p class="team-card__label muted">Saldo tabungan regu</p>
                <dl class="team-card__rows">
                    <div><dt>Anggota</dt><dd><?= (int) $t['members'] ?></dd></div>
                    <div><dt>Sisa pinjaman</dt><dd><?= e(money($t['outstanding'])) ?></dd></div>
                    <div><dt>Tunggakan</dt><dd><?= $t['overdue'] > 0 ? '<span class="badge badge--ditolak">' . e(money($t['overdue'])) . '</span>' : '<span class="muted">-</span>' ?></dd></div>
                    <div><dt>Cadangan bunga <?= e(rtrim(rtrim(number_format((float) $t['reserve_pct'], 2, ',', '.'), '0'), ',')) ?>%</dt><dd><?= e(money((int) $t['reserve_amount'])) ?></dd></div>
                </dl>
            </article>
        <?php endforeach; ?>
        <?php if ($unassigned !== 0): ?>
            <article class="team-card team-card--other">
                <header class="team-card__head"><strong class="team-card__name">Tanpa regu aktif</strong><span class="muted">Anggota belum/tidak lagi di regu aktif</span></header>
                <p class="team-card__value"><?= e(money($unassigned)) ?></p>
                <p class="team-card__label muted">Saldo tabungan</p>
            </article>
        <?php endif; ?>
    </div>
    <?php if (is_head()): ?><p class="muted">Total saldo semua regu <strong><?= e(money($sumSav + $unassigned)) ?></strong> sama dengan Saldo tabungan koperasi di atas<?= $unassigned !== 0 ? ' (termasuk anggota tanpa regu aktif)' : '' ?>. Tunggakan seluruh regu <?= e(money((int) array_sum(array_column($teams, 'overdue')))) ?>. Cadangan <?= e(rtrim(rtrim(number_format((float) ($reserveTotal['pct'] ?? 5), 2, ',', '.'), '0'), ',')) ?>% per regu dijumlahkan dari kolom Cadangan di Report Pembagian Bunga (periode aktif, perhitungan langsung); jumlah seluruhnya <?= e(money((int) ($reserveTotal['total'] ?? 0))) ?><?= (int) ($reserveTotal['unassigned'] ?? 0) !== 0 ? ', termasuk ' . e(money((int) $reserveTotal['unassigned'])) . ' dari anggota tanpa regu aktif' : '' ?>.</p><?php endif; ?>
    <?php endif; ?>
</section>

<?php if (isset($due)): ?>
    <?= \App\Core\View::include('partials/due-notice', ['due' => $due]) ?>
<?php endif; ?>

<section class="charts">
    <?= $chart($flowCharts['flow']) ?>
    <?= $chart($flowCharts['growth']) ?>
    <?= $chart($teamChart) ?>
    <?= $chart($splitChart) ?>
</section>

<?php endif; ?>

<?php /* ---------- regu saya: Ketua Regu (dan Purwati) ---------- */ ?>
<?php if ($hasTeam): $fin = $team['finance']; ?>
<section class="section" id="keuangan-regu">
    <h2 class="section__title">Ringkasan Keuangan Regu<?= $team['name'] !== '' ? ' · ' . e($team['name']) : '' ?></h2>
    <div class="stats stats--fin">
        <?= $stat('Saldo Total', (int) $fin['savings'], 'Tabungan anggota regu Anda') ?>
        <?= $stat('Sisa Pinjaman', (int) $fin['outstanding'], 'Sisa tagihan pinjaman anggota regu Anda') ?>
        <?php if (!empty($team['reserve'])): $rv = $team['reserve']; ?>
            <?= $stat('Cadangan Bunga ' . rtrim(rtrim(number_format((float) $rv['pct'], 2, ',', '.'), '0'), ',') . '%', (int) $rv['amount'], 'Dipotong dari bagi hasil anggota regu Anda (sama dengan Report Pembagian Bunga)') ?>
        <?php endif; ?>
    </div>
    <?php if (is_head()): ?><p class="muted">Hanya transaksi yang sudah disetujui, hanya anggota regu Anda.</p><?php endif; ?>
</section>

<section class="section" id="regu-saya">
    <h2 class="section__title">Regu saya<?= $team['name'] !== '' ? ' · ' . e($team['name']) : '' ?></h2>
    <div class="stats">
        <?= $count('Anggota aktif', $team['count']) ?>
        <?= $stat('Tunggakan', (int) $team['overdue'], $team['overdue'] > 0 ? 'Cicilan lewat jatuh tempo' : 'Tidak ada tunggakan') ?>
    </div>
    <?php if (\App\Core\Gate::allows($user, 'transaction.create')): ?>
    <div class="actions">
        <a class="btn btn--primary" href="<?= e(url('/transaksi/simpanan/baru')) ?>">Catat simpanan</a>
        <a class="btn btn--secondary" href="<?= e(url('/transaksi/angsuran/baru')) ?>">Catat angsuran</a>
        <a class="btn btn--secondary" href="<?= e(url('/transaksi/pinjaman/baru')) ?>">Catat pinjaman</a>
        <a class="btn btn--secondary" href="<?= e(url('/transaksi/angsuran/tagihan')) ?>">Lihat tagihan</a>
    </div>
    <?php endif; ?>
</section>

<?php if (!$isGlobal): ?>
<section class="charts">
    <?= $chart($flowCharts['flow']) ?>
    <?= $chart($flowCharts['growth']) ?>
    <?= $chart($team['chart']) ?>
</section>
<?php else: ?>
<section class="charts"><?= $chart($team['chart']) ?></section>
<?php endif; ?>

<section class="card">
    <h2 class="card__title">Anggota regu</h2>
    <?php if ($team['members'] === []): ?>
        <p class="empty">Belum ada anggota di regu ini.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Anggota</th><th class="num">Tabungan</th><th class="num">Sisa pinjaman</th><th class="num">Tunggakan</th></tr></thead>
            <tbody>
            <?php foreach ($team['members'] as $m): ?>
                <tr>
                    <td data-label="Anggota"><a href="<?= e(url('/anggota/' . (int) $m['id'])) ?>"><?= e($m['name']) ?></a> <span class="muted">· <?= e($m['member_no']) ?></span><?= $m['status'] !== 'AKTIF' ? ' <span class="tag">Nonaktif</span>' : '' ?></td>
                    <td data-label="Tabungan" class="num"><?= e(money($m['savings'])) ?></td>
                    <td data-label="Sisa pinjaman" class="num"><?= $m['outstanding'] > 0 ? e(money($m['outstanding'])) : '<span class="muted">-</span>' ?></td>
                    <td data-label="Tunggakan" class="num"><?= $m['overdue'] > 0 ? '<span class="badge badge--ditolak">' . e(money($m['overdue'])) . '</span>' : '<span class="muted">-</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php /* ---------- saya: Anggota ---------- */ ?>
<?php if ($hasMe): ?>
<section class="card card--tight" id="regu-anggota">
    <h2 class="card__title">Regu saya</h2>
    <?php $na = '<span class="muted">Belum tersedia</span>'; ?>
    <?php if (empty($myTeam['team'])): ?>
        <p class="empty">Anda belum terdaftar di regu mana pun. Hubungi Superadmin koperasi.</p>
    <?php else: ?>
    <dl class="dl dl--contact">
        <div><dt>Regu</dt><dd><?= e($myTeam['team']) ?></dd></div>
        <div><dt>Ketua regu</dt><dd><?= $myTeam['leader'] !== null ? e($myTeam['leader']) : $na ?></dd></div>
        <div><dt>Nomor HP</dt><dd><?= $myTeam['phone'] !== null ? '<a href="tel:' . e(preg_replace('/[^0-9+]/', '', $myTeam['phone'])) . '">' . e($myTeam['phone']) . '</a>' : $na ?></dd></div>
        <div><dt>Nomor rekening</dt><dd><?= $myTeam['bank_account_no'] !== null ? e(trim(($myTeam['bank_name'] ?? '') . ' ' . $myTeam['bank_account_no'])) : $na ?></dd></div>
    </dl>
    <?php endif; ?>
</section>
<section class="section" id="saya">
    <h2 class="section__title">Tabungan dan pinjaman saya</h2>
    <div class="stats">
        <?= $stat('Saldo tabungan', $me['savings']) ?>
        <?= $stat('Sisa pinjaman', $me['outstanding'], $me['loans'] === [] ? 'Tidak ada pinjaman berlaku' : '') ?>
        <?= $stat('Cicilan berikutnya', $me['next']['remaining'] ?? 0, $me['next'] !== null ? 'Jatuh tempo ' . date_id($me['next']['due_date']) : 'Tidak ada tagihan') ?>
        <?= $stat('Tunggakan', $me['overdue'], $me['overdue'] > 0 ? 'Cicilan lewat jatuh tempo' : 'Tidak ada tunggakan') ?>
    </div>
</section>

<section class="charts">
    <?= $chart($flowCharts['flow']) ?>
    <?= $chart($flowCharts['growth']) ?>
</section>

<section class="card">
    <h2 class="card__title">Rincian simpanan</h2>
    <?php if ($me['byKind'] === []): ?>
        <p class="empty">Belum ada simpanan yang disetujui.</p>
    <?php else: $kindLabels = \App\Services\SavingService::KIND_LABELS; ?>
        <dl class="dl">
            <?php foreach ($me['byKind'] as $kind => $total): ?>
                <div><dt><?= e($kindLabels[$kind] ?? $kind) ?></dt><dd><?= e(money((int) $total)) ?></dd></div>
            <?php endforeach; ?>
        </dl>
    <?php endif; ?>
</section>

<section class="card">
    <h2 class="card__title">Pinjaman saya</h2>
    <?php if ($me['loans'] === []): ?>
        <p class="empty">Tidak ada pinjaman yang berlaku.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Pinjaman</th><th class="num">Total tagihan</th><th class="num">Terbayar</th><th class="num">Sisa</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($me['loans'] as $l): ?>
                <tr>
                    <td data-label="Pinjaman"><a href="<?= e(url('/transaksi/' . (int) $l['transaction_id'])) ?>"><?= e($l['loan_no']) ?></a></td>
                    <td data-label="Total tagihan" class="num"><?= e(money((int) $l['total_due'])) ?></td>
                    <td data-label="Terbayar" class="num"><?= e(money((int) $l['paid'])) ?></td>
                    <td data-label="Sisa" class="num"><strong><?= e(money((int) $l['outstanding'])) ?></strong></td>
                    <td data-label="Status"><?= $l['loan_status'] === 'LUNAS' ? '<span class="badge badge--disetujui">Lunas</span>' : '<span class="badge badge--menunggu-validasi">Aktif</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php /* ---------- tunggakan pinjaman: Superadmin (seluruh koperasi) dan Ketua Regu (regunya) ---------- */ ?>
<?php if (isset($overdue)): ?>
    <?= \App\Core\View::include('partials/overdue-panel', ['overdue' => $overdue, 'global' => $isGlobal]) ?>
<?php endif; ?>

<?php /* ---------- transaksi terbaru ---------- */ ?>
<?php if ($level !== 'none'): ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Transaksi terbaru</h2>
        <a class="btn btn--secondary btn--sm" href="<?= e(url('/transaksi/riwayat')) ?>">Semua riwayat</a>
    </div>
    <?php if ($recent === []): ?>
        <p class="empty">Belum ada transaksi.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Dokumen</th><th>Jenis</th><th>Anggota</th><th class="num">Nominal</th><th>Status</th><th>Tanggal</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $r): ?>
                <tr>
                    <td data-label="Dokumen"><a href="<?= e(url('/transaksi/' . (int) $r['id'])) ?>"><?= e($r['doc_no']) ?></a><?= $r['reverses_id'] !== null ? '<span class="tag">Pembalik</span>' : '' ?></td>
                    <td data-label="Jenis"><?= e($types[$r['type']] ?? $r['type']) ?></td>
                    <td data-label="Anggota"><?= e((string) ($r['member_name'] ?? '-')) ?></td>
                    <td data-label="Nominal" class="num"><?= e(money(($r['reverses_id'] !== null ? -1 : 1) * (int) $r['amount'])) ?></td>
                    <td data-label="Status"><?= status_badge((string) $r['status']) ?></td>
                    <td data-label="Tanggal"><?= e(date_id((string) $r['trx_date'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
