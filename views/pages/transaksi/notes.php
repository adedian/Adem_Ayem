<?php
/** Catatan Pinjaman & Simpanan. Parameter: $rows, $pager, $totals, $filters, $teams, $allTeams */
$typeLabels   = \App\Services\NoteService::TYPE_LABELS;
$statusLabels = \App\Services\NoteService::STATUS_LABELS;
$filterActive = $filters['type'] !== '' || $filters['status'] !== '' || $filters['team'] > 0 || $filters['q'] !== '' || $filters['from'] !== '' || $filters['to'] !== '';
?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Catatan Pinjaman &amp; Simpanan <span class="muted">· <?= (int) $pager['total'] ?></span></h2>
        <?= \App\Core\View::include('partials/print-button', ['key' => 'catatan', 'canExport' => \App\Core\Gate::allows($user, 'report.export'), 'excelPath' => '/cetak/catatan/excel']) ?>
    </div>
    <?php if (is_head()): ?><p class="muted">Catatan ini dibuat otomatis dari transaksi simpanan, penarikan, pinjaman, dan angsuran, lalu ikut berubah bila transaksinya divalidasi, ditolak, dibatalkan, dikoreksi, atau dihapus. Satu transaksi = satu catatan.</p><?php endif; ?>

    <div class="stats">
        <div class="stat"><span class="stat__label">Jumlah catatan</span><strong class="stat__value"><?= (int) $totals['n'] ?></strong><span class="stat__hint">sesuai saringan</span></div>
        <div class="stat"><span class="stat__label">Nominal disetujui</span><strong class="stat__value"><?= e(money((int) $totals['approved'])) ?></strong><span class="stat__hint">Pembalik dihitung negatif</span></div>
    </div>

    <form class="toolbar" method="get" action="<?= e(url('/transaksi/catatan')) ?>">
        <div class="toolbar__search">
            <label class="sr-only" for="q">Cari anggota atau nomor dokumen</label>
            <input id="q" class="input" type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Cari anggota atau no. dokumen" maxlength="60">
        </div>
        <div>
            <label class="sr-only" for="jenis">Jenis</label>
            <select id="jenis" class="input" name="jenis">
                <option value="">Semua jenis</option>
                <?php foreach ($typeLabels as $code => $label): ?><option value="<?= e($code) ?>"<?= $filters['type'] === $code ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="sr-only" for="status">Status</label>
            <select id="status" class="input" name="status">
                <option value="">Semua status</option>
                <?php foreach ($statusLabels as $code => $label): ?><option value="<?= e($code) ?>"<?= $filters['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php if ($allTeams): ?>
        <div>
            <label class="sr-only" for="regu">Ketua regu</label>
            <select id="regu" class="input" name="regu">
                <option value="">Semua regu</option>
                <?php foreach ($teams as $t): ?><option value="<?= (int) $t['id'] ?>"<?= $filters['team'] === (int) $t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div><label class="sr-only" for="dari">Dari tanggal</label><input id="dari" class="input" type="date" name="dari" value="<?= e($filters['from']) ?>"></div>
        <div><label class="sr-only" for="sampai">Sampai tanggal</label><input id="sampai" class="input" type="date" name="sampai" value="<?= e($filters['to']) ?>"></div>
        <button type="submit" class="btn btn--secondary">Cari</button>
        <?php if ($filterActive): ?><a class="btn btn--link" href="<?= e(url('/transaksi/catatan')) ?>">Atur ulang</a><?php endif; ?>
    </form>

    <?php if ($rows === []): ?>
        <p class="empty">Belum ada catatan yang cocok.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Tanggal</th><th>Anggota</th><th>Ketua regu</th><th>Jenis</th><th class="num">Nominal</th><th>Status</th><th>Keterangan</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td data-label="Tanggal" class="nowrap"><?= e(date_id((string) $r['note_date'])) ?></td>
                    <td data-label="Anggota"><?= e($r['member_name']) ?> <span class="muted">· <?= e($r['member_no']) ?></span></td>
                    <td data-label="Ketua regu"><?= $r['leader_name'] !== null ? e($r['leader_name']) : '<span class="muted">-</span>' ?><?= $r['team_name'] !== null ? ' <span class="muted">· ' . e($r['team_name']) . '</span>' : '' ?></td>
                    <td data-label="Jenis" class="nowrap"><?= e($typeLabels[$r['type']] ?? $r['type']) ?><?= (int) $r['is_reversal'] === 1 ? ' <span class="tag">Pembalik</span>' : '' ?></td>
                    <td data-label="Nominal" class="num"><?= e(money(((int) $r['is_reversal'] === 1 ? -1 : 1) * (int) $r['amount'])) ?></td>
                    <td data-label="Status"><?= $r['status'] === 'DIHAPUS' ? '<span class="badge badge--ditolak">Dihapus</span>' : status_badge((string) $r['status']) ?></td>
                    <td data-label="Keterangan">
                        <?= e(\App\Services\NoteService::describe($r)) ?>
                        <?php if ($r['status'] !== 'DIHAPUS'): ?><br><a class="muted" href="<?= e(url('/transaksi/' . (int) $r['transaction_id'])) ?>"><?= e($r['doc_no']) ?></a><?php else: ?><br><span class="muted"><?= e($r['doc_no']) ?></span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= \App\Core\View::include('partials/pagination', ['pager' => $pager, 'basePath' => '/transaksi/catatan',
        'query' => ['q' => $filters['q'], 'jenis' => $filters['type'], 'status' => $filters['status'], 'regu' => $filters['team'] ?: '', 'dari' => $filters['from'], 'sampai' => $filters['to']]]) ?>
    <?php endif; ?>
</section>
