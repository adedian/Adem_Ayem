<section class="card">
    <div class="card__head">
        <h2 class="card__title">Regu <span class="muted">· <?= count($teams) ?></span></h2>
        <?php if (can('team_leader.manage')): ?><a class="btn btn--primary" href="<?= e(url('/master/ketua-regu/baru')) ?>">Tambah regu</a><?php endif; ?>
    </div>
    <p class="muted">Saldo dan jumlah anggota dihitung dari keanggotaan regu saat ini, hanya dari transaksi yang sudah disetujui.</p>

    <div class="table-wrap">
        <table class="table table--stack">
            <thead>
                <tr><th>Kode regu</th><th>Regu</th><th>Kode ketua</th><th>Ketua</th><th>No. Telp</th><th>No. Rekening</th><th class="num">Anggota</th><th class="num">Saldo tabungan</th><th class="num">Sisa pinjaman</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($teams as $t): ?>
                <tr>
                    <td data-label="Kode regu"><code><?= e((string) ($t['team_code'] ?? '')) ?></code></td>
                    <td data-label="Regu"><strong><?= e($t['name']) ?></strong></td>
                    <td data-label="Kode ketua"><code><?= e((string) ($t['leader_code'] ?? '')) ?></code></td>
                    <td data-label="Ketua">
                        <?php if ($t['leader_member_id'] === null): ?>
                            <span class="muted">Belum ada ketua</span>
                        <?php else: ?>
                            <a href="<?= e(url('/anggota/' . (int) $t['leader_member_id'])) ?>"><?= e($t['leader_name']) ?></a> <span class="muted"><?= e($t['leader_no']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td data-label="No. Telp"><?= ($t['leader_phone'] ?? '') !== '' && $t['leader_phone'] !== null ? e((string) $t['leader_phone']) : '<span class="muted">-</span>' ?></td>
                    <td data-label="No. Rekening">
                        <?php if (($t['leader_bank_account_no'] ?? '') !== '' && $t['leader_bank_account_no'] !== null): ?>
                            <?= e(trim((string) ($t['leader_bank_name'] ?? '') . ' ' . (string) $t['leader_bank_account_no'])) ?>
                        <?php else: ?>
                            <span class="muted">-</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Anggota" class="num"><?= (int) $t['member_count'] ?></td>
                    <td data-label="Saldo tabungan" class="num"><?= e(money((int) $t['savings_total'])) ?></td>
                    <td data-label="Sisa pinjaman" class="num"><?= e(money((int) $t['outstanding_total'])) ?></td>
                    <td data-label="Status"><span class="badge badge--<?= $t['is_active'] ? 'disetujui' : 'draft' ?>"><?= $t['is_active'] ? 'Aktif' : 'Nonaktif' ?></span></td>
                    <td class="cell-actions"><?php if (can('team_leader.manage')): ?><a class="btn btn--secondary btn--sm" href="<?= e(url('/master/ketua-regu/' . (int) $t['id'] . '/ubah')) ?>">Ubah</a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
