<?php
use App\Core\View;

$isGlobal = $level === 'all';
$hasTeam  = isset($team);
$types    = \App\Models\Transaction::TYPE_LABELS;
$chart    = static fn (?array $c): string => $c === null ? '' : View::include('partials/chart', ['c' => $c]);
$stat     = static fn (string $label, int $value, string $hint = '', bool $negativeIsBad = false, bool $highlight = false, string $extra = ''): string =>
    '<div class="stat' . ($highlight ? ' stat--cash' : '') . '"><span class="stat__label">' . e($label) . '</span><strong class="stat__value' . ($negativeIsBad && $value < 0 ? ' stat__value--negative' : '') . '">' . e(money($value)) . '</strong>'
    . ($hint !== '' ? '<span class="stat__hint">' . e($hint) . '</span>' : '') . $extra . '</div>';   // $extra: HTML jadi, penyusunnya wajib meng-escape
$count    = static fn (string $label, int $value, string $hint = ''): string =>
    '<div class="stat"><span class="stat__label">' . e($label) . '</span><strong class="stat__value">' . e(number_format($value, 0, ',', '.')) . '</strong>'
    . ($hint !== '' ? '<span class="stat__hint">' . e($hint) . '</span>' : '') . '</div>';
?>
<section class="hero">
    <h2 class="hero__title">Halo, <?= e($user['name'] ?? '') ?></h2>
    <p class="hero__text">
        <?= e($roleLabel) ?><?= $period !== null ? ' · ' . e($period) : '' ?> · <?= e($month) ?>.
        <?php if ($level === 'none' || ($level === 'self' && !isset($me))): ?>Akun Anda belum tertaut ke data anggota, jadi belum ada angka yang bisa ditampilkan. Hubungi Superadmin koperasi.<?php else: ?>Semua angka dihitung dari transaksi yang sudah disetujui.<?php endif; ?>
    </p>
</section>

<?php /* ---------- Anggota: tampilan ringkas, tiga angka milik sendiri (saldo tabungan, sisa pinjaman, bunga diperoleh) dan dua grafik dirinya.
          Dua tombol cetak kartu (pinjaman; tabungan dan bunga) ada di dashboard dan di menu Laporan. ---------- */ ?>
<?php if ($level === 'self'): ?>
    <?php if (isset($me)): $bi = $me['interest'] ?? null; ?>
    <section class="section" id="saya" aria-labelledby="saya-title">
        <h2 class="section__title" id="saya-title">Tabungan dan pinjaman saya</h2>
        <div class="stats">
            <?= $stat('Saldo tabungan', (int) $me['savings']) ?>
            <?= $stat('Sisa pinjaman', (int) $me['outstanding'], $me['loans'] === [] ? 'Tidak ada pinjaman berlaku' : '') ?>
            <?= $stat('Bunga diperoleh', (int) ($bi['total'] ?? 0), $bi === null ? 'Belum ada bagi hasil' : ($bi['final'] ? 'Sudah ditetapkan' : 'Perkiraan') . ' · tabungan ' . money((int) $bi['saver']) . ', pinjaman ' . money((int) $bi['borrower'])) ?>
        </div>
    </section>

    <section class="card card--tight" id="cetak-kartu" aria-labelledby="cetak-kartu-title">
        <div class="card__head">
            <div>
                <h2 class="card__title" id="cetak-kartu-title">Cetak kartu</h2>
                <p class="muted">Kartu milik Anda, siap dicetak ukuran A4.</p>
            </div>
            <div class="print-cards">
                <a class="btn btn--primary" href="<?= e(url('/laporan/kartu/pinjaman')) ?>">Kartu Rincian Pinjaman</a>
                <a class="btn btn--primary" href="<?= e(url('/laporan/kartu/tabungan')) ?>">Kartu Rincian Tabungan dan Bunga</a>
            </div>
        </div>
    </section>

    <section class="charts" id="grafik-saya">
        <?= $chart($flowCharts['flow']) ?>
        <?= $chart($flowCharts['growth']) ?>
    </section>
    <?php endif; ?>
    <?php return; ?>
<?php endif; ?>

<?php /* ---------- Ringkasan koperasi di dashboard Ketua Regu: lima angka yang SAMA dengan dashboard Superadmin (v_global_summary).
          Superadmin yang juga Ketua Regu sudah memiliki blok yang sama di bagian global, jadi tidak ditampilkan dua kali. ---------- */ ?>
<?php if ($hasTeam && !$isGlobal && !empty($team['coop'])): $co = $team['coop']; ?>
<section class="section" id="ringkasan-ketua-regu" aria-labelledby="ringkasan-kr-title">
    <h2 class="section__title" id="ringkasan-kr-title">Ringkasan koperasi</h2>
    <div class="stats stats--five">
        <?= $stat('Kas tersedia', (int) $co['cash'], 'Siap dipinjamkan atau dikeluarkan', true, true) ?>
        <?= $stat('Saldo tabungan', (int) $co['savings'], 'Seluruh anggota') ?>
        <?= $stat('Piutang beredar', (int) $co['outstanding'], 'Sisa tagihan pinjaman') ?>
        <?= $stat('Bunga dibukukan', (int) $co['interest_booked'], 'Dari pinjaman yang berlaku') ?>
        <?= $stat('Biaya', (int) $co['shu_expense'], 'Pengeluaran operasional') ?>
    </div>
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
    <?php
    // Rincian tunai/rekening di kartu kas: hanya bagi yang berhak ($cashPos tidak dikirim ke peran lain).
    $split = isset($cashPos) ? $cashPos['row'] : null;
    $splitHtml = $split === null ? '' : '<span class="stat__split"><span>Tunai</span><strong>' . e(money((int) $split['cash_amount'])) . '</strong></span>'
        . '<span class="stat__split"><span>Rekening</span><strong>' . e(money((int) $split['bank_amount'])) . '</strong></span>';
    ?>
    <div class="stats stats--five">
        <?= $stat('Kas tersedia', $summary['kas_tersedia'], 'Siap dipinjamkan atau dikeluarkan', true, true, $splitHtml) ?>
        <?= $stat('Saldo tabungan', $summary['saldo_tabungan'], 'Seluruh anggota') ?>
        <?= $stat('Piutang beredar', $summary['piutang_beredar'], 'Sisa tagihan pinjaman') ?>
        <?= $stat('Bunga dibukukan', $summary['bunga_dibukukan'], 'Dari pinjaman yang berlaku') ?>
        <?= $stat('Biaya', $summary['biaya'], 'Pengeluaran operasional') ?>
    </div>
    <?php if (isset($cashPos)): $canFill = \App\Services\CashPositionService::canManage($user); ?>
    <div class="cash-note" id="rincian-kas">
        <?php if ($split === null): ?>
            <span>Rincian tunai dan rekening belum diisi.</span>
        <?php else: ?>
            <span>Tunai dan rekening diisi <?= e(date_id(substr((string) $split['created_at'], 0, 10))) ?> oleh <?= e($split['author']) ?>.</span>
            <?= View::include('partials/cash-position-status', ['s' => $cashPos]) ?>
        <?php endif; ?>
        <a class="btn btn--secondary btn--sm" href="<?= e(url('/posisi-kas')) ?>"><?= $canFill ? 'Isi tunai &amp; rekening' : 'Riwayat tunai &amp; rekening' ?></a>
    </div>
    <?php endif; ?>
    <?php if (is_head()): ?><p class="muted">Pembukuan seimbang: kas + piutang = tabungan + bunga − biaya.
        <?php if ($summary['selisih'] === 0): ?><span class="badge badge--disetujui">Selisih Rp 0</span><?php else: ?><span class="badge badge--ditolak">Selisih <?= e(money($summary['selisih'])) ?></span><?php endif; ?></p><?php endif; ?>
    <?php if (\App\Services\TransactionFlow::canRecord($user)): ?>
    <div class="actions">
        <a class="btn btn--primary" href="<?= e(url('/transaksi/simpanan/baru')) ?>">Catat tabungan</a>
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
        <a class="btn btn--primary" href="<?= e(url('/transaksi/simpanan/baru')) ?>">Catat tabungan</a>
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
