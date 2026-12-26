<?php $totalPending = array_sum(array_column($byType, 'n')); ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Menunggu validasi <span class="muted">· <?= (int) $totalPending ?></span></h2>
        <a class="btn btn--secondary" href="<?= e(url('/validasi/riwayat')) ?>">Riwayat validasi</a>
    </div>

    <div class="stats">
        <?php foreach ($types as $code => $label): if ($byType[$code]['n'] === 0) { continue; } ?>
            <div class="stat"><span class="stat__label"><?= e($label) ?> · <?= (int) $byType[$code]['n'] ?> transaksi</span><strong class="stat__value"><?= e(money((int) $byType[$code]['sum'])) ?></strong></div>
        <?php endforeach; ?>
        <div class="stat"><span class="stat__label">Kas tersedia sekarang</span><strong class="stat__value"><?= e(money($cash)) ?></strong><span class="stat__hint">Batas pencairan pinjaman</span></div>
    </div>

    <form class="toolbar" method="get" action="<?= e(url('/validasi')) ?>">
        <?= \App\Core\View::include('partials/member-filter', ['p' => ['value' => (int) $filters['member']]]) ?>
        <div>
            <label class="sr-only" for="pengaju">Ketua Regu yang mengajukan</label>
            <select id="pengaju" class="input" name="pengaju">
                <option value="">Semua ketua regu / pengaju</option>
                <?php foreach ($creators as $c): ?>
                    <option value="<?= (int) $c['id'] ?>"<?= $filters['creator'] === $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?> (<?= (int) $c['n'] ?> transaksi)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="toolbar__search">
            <label class="sr-only" for="q">Nomor dokumen</label>
            <input id="q" class="input" type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Cari nomor dokumen" maxlength="60">
        </div>
        <div>
            <label class="sr-only" for="jenis">Jenis</label>
            <select id="jenis" class="input" name="jenis">
                <option value="">Semua jenis</option>
                <?php foreach ($types as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= $filters['type'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn--secondary">Cari</button>
        <?php if ($filters['q'] !== '' || $filters['type'] !== '' || $filters['member'] > 0 || $filters['creator'] > 0): ?><a class="btn btn--link" href="<?= e(url('/validasi')) ?>">Atur ulang</a><?php endif; ?>
    </form>

    <?php if (!empty($bulkResult)): ?>
    <div class="alert <?= $bulkResult['failed'] === [] ? 'alert--success' : 'alert--warning' ?>" role="status" id="hasil-massal">
        <strong>Hasil validasi massal:</strong> <?= count($bulkResult['approved']) ?> dari <?= (int) $bulkResult['requested'] ?> transaksi disetujui<?= $bulkResult['failed'] !== [] ? ', ' . count($bulkResult['failed']) . ' tidak diproses' : '' ?>.
        <?php if ($bulkResult['approved'] !== []): ?><br><span class="muted">Disetujui: <?= e(implode(', ', $bulkResult['approved'])) ?></span><?php endif; ?>
        <?php if ($bulkResult['failed'] !== []): ?>
            <ul class="plain-list">
                <?php foreach ($bulkResult['failed'] as $f): ?><li><strong><?= e($f['doc_no']) ?></strong>: <?= e($f['reason']) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($rows === []): ?>
        <p class="empty">Tidak ada transaksi yang menunggu validasi.</p>
    <?php else: $canBulk = (bool) array_filter($rows, static fn (array $r): bool => $r['verdict']['eligible']); ?>
    <form method="post" action="<?= e(url('/validasi/massal')) ?>" data-bulk-form>
    <?= csrf_field() ?>
    <?php if ($canBulk): ?>
    <div class="toolbar toolbar--bulk">
        <label class="check-inline"><input type="checkbox" data-bulk-all> Pilih semua</label>
        <span><strong data-bulk-count>0</strong> transaksi dipilih</span>
        <button type="submit" class="btn btn--primary" data-bulk-submit disabled data-confirm="Validasi transaksi terpilih?">Validasi Terpilih</button>
    </div>
    <?php endif; ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><?php if ($canBulk): ?><th class="cell-check"><span class="sr-only">Pilih</span></th><?php endif; ?><th>No. dokumen</th><th>Jenis</th><th>Anggota</th><th class="num">Nominal</th><th>Diajukan</th><th>Anda</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $v = $r['verdict']; ?>
                <tr>
                    <?php if ($canBulk): ?><td class="cell-check" data-label="Pilih"><?php if ($v['eligible']): ?><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" data-bulk-row aria-label="Pilih <?= e($r['doc_no']) ?>"><input type="hidden" name="_version[<?= (int) $r['id'] ?>]" value="<?= e((string) $r['updated_at']) ?>"><?php endif; ?></td><?php endif; ?>
                    <td data-label="No. dokumen" class="nowrap"><a href="<?= e(url('/transaksi/' . (int) $r['id'])) ?>"><?= e($r['doc_no']) ?></a></td>
                    <td data-label="Jenis"><?= e($types[$r['type']] ?? $r['type']) ?></td>
                    <td data-label="Anggota"><?= $r['member_id'] !== null ? e($r['member_name']) . ' <span class="muted">· ' . e($r['member_no']) . '</span>' : '<span class="muted">-</span>' ?></td>
                    <td data-label="Nominal" class="num"><?= e(money(($r['reverses_id'] !== null ? -1 : 1) * (int) $r['amount'])) ?></td>
                    <td data-label="Diajukan"><?= e($r['creator_name'] ?? '-') ?><br><span class="muted"><?= $r['status_changed_at'] !== null ? e(date('d-m-Y H:i', strtotime((string) $r['status_changed_at']))) : '-' ?></span></td>
                    <td data-label="Anda"><?= $v['eligible'] ? '<span class="badge badge--disetujui">Bisa divalidasi</span>' : '<span class="muted" title="' . e((string) $v['reason']) . '">Tidak bisa</span>' ?></td>
                    <td class="cell-actions"><a class="btn <?= $v['eligible'] ? 'btn--primary' : 'btn--secondary' ?> btn--sm" href="<?= e(url('/transaksi/' . (int) $r['id'] . '#validasi')) ?>"><?= $v['eligible'] ? 'Periksa' : 'Lihat' ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    </form>
    <?= \App\Core\View::include('partials/pagination', ['pager' => $pager, 'basePath' => '/validasi', 'query' => ['q' => $filters['q'], 'jenis' => $filters['type'], 'anggota' => $filters['member'] ?: '', 'pengaju' => $filters['creator'] ?: '']]) ?>
    <?php endif; ?>
</section>
