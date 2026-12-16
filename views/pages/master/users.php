<?php
/** Data Pengguna per kelompok. Parameter: $groups (kode => label, hint, role, users), $selected ('' = semua), $total, $labels, $me, $secret. */
$shown = $selected === '' ? $groups : [$selected => $groups[$selected]];
$addUrl = '/master/pengguna/baru' . ($selected !== '' ? '?kelompok=' . rawurlencode($selected) : '');
?>
<?php if (!empty($secret)): ?>
<section class="card card--secret" aria-live="polite">
    <h2 class="card__title">Kata sandi awal untuk <strong><?= e($secret['username']) ?></strong> (<?= e($secret['action']) ?>)</h2>
    <p class="secret" id="secret-value"><?= e($secret['password']) ?></p>
    <p class="muted">Kata sandi awal selalu <strong>nama pengguna + 123</strong>. Sampaikan langsung kepada yang bersangkutan (jangan lewat grup) dan sarankan menggantinya lewat menu Profil setelah masuk.</p>
</section>
<?php endif; ?>

<section class="card">
    <div class="card__head">
        <h2 class="card__title">Pengguna <span class="muted">· <?= (int) $total ?></span></h2>
        <?php if (can('user.manage')): ?><a class="btn btn--primary" href="<?= e(url($addUrl)) ?>">Tambah pengguna</a><?php endif; ?>
    </div>

    <div class="chips" role="tablist" aria-label="Kelompok pengguna">
        <a class="chip<?= $selected === '' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $selected === '' ? 'true' : 'false' ?>" href="<?= e(url('/master/pengguna')) ?>">Semua · <?= (int) $total ?></a>
        <?php foreach ($groups as $code => $g): ?>
            <a class="chip<?= $code === $selected ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $code === $selected ? 'true' : 'false' ?>" href="<?= e(url('/master/pengguna?kelompok=' . rawurlencode($code))) ?>"><?= e($g['label']) ?> · <?= count($g['users']) ?></a>
        <?php endforeach; ?>
    </div>
</section>

<?php foreach ($shown as $code => $g): ?>
<section class="card" id="kelompok-<?= e($code) ?>">
    <div class="card__head">
        <div>
            <h3 class="card__title"><?= e($g['label']) ?> <span class="muted">· <?= count($g['users']) ?></span></h3>
            <p class="muted"><?= e($g['hint']) ?></p>
        </div>
        <?php if (can('user.manage')): ?><a class="btn btn--secondary btn--sm" href="<?= e(url('/master/pengguna/baru?kelompok=' . rawurlencode($code))) ?>">Tambah <?= e(mb_strtolower($g['label'])) ?></a><?php endif; ?>
    </div>

    <?php if ($g['users'] === []): ?>
        <p class="muted">Belum ada akun di kelompok ini.</p>
    <?php else: ?>
    <div class="table-wrap">
        <table class="table table--stack">
            <thead><tr><th>Pengguna</th><th>Peran</th><th>Anggota</th><th>Terakhir masuk</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($g['users'] as $u): ?>
                <?php $roles = array_filter(explode(',', (string) $u['role_codes'])); $self = (int) $u['id'] === (int) $me; ?>
                <tr>
                    <td data-label="Pengguna"><strong><?= e($u['name']) ?></strong><br><span class="muted"><?= e($u['username']) ?></span><?= $self ? ' <span class="tag">Anda</span>' : '' ?></td>
                    <td data-label="Peran"><?= e(implode(', ', array_map(static fn ($r) => $labels[$r] ?? $r, $roles))) ?></td>
                    <td data-label="Anggota"><?= $u['member_no'] ? e($u['member_no']) . ' · ' . e($u['member_name']) : '<span class="muted">-</span>' ?></td>
                    <td data-label="Terakhir masuk"><?= $u['last_login_at'] ? e(date('d-m-Y H:i', strtotime((string) $u['last_login_at']))) : '<span class="muted">Belum pernah</span>' ?></td>
                    <td data-label="Status">
                        <span class="badge badge--<?= $u['is_active'] ? 'disetujui' : 'draft' ?>"><?= $u['is_active'] ? 'Aktif' : 'Nonaktif' ?></span>
                        <?php if ($u['is_locked']): ?><span class="badge badge--ditolak">Terkunci</span><?php endif; ?>
                    </td>
                    <td class="cell-actions">
                        <?php if (can('user.manage')): ?><a class="btn btn--secondary btn--sm" href="<?= e(url('/master/pengguna/' . (int) $u['id'] . '/ubah')) ?>">Ubah</a><?php endif; ?>
                        <?php if (!$self && can('user.manage')): ?>
                            <details class="menu">
                                <summary class="btn btn--secondary btn--sm">Lainnya</summary>
                                <div class="menu__list">
                                    <form method="post" action="<?= e(url('/master/pengguna/' . (int) $u['id'] . '/reset-password')) ?>">
                                        <?= csrf_field() ?><input type="hidden" name="_version" value="<?= e($u['updated_at']) ?>">
                                        <button type="submit" class="menu__item" data-confirm="Kembalikan kata sandi <?= e($u['username']) ?> ke kata sandi awal (nama pengguna + 123)? Semua sesinya akan dikeluarkan.">Reset kata sandi</button>
                                    </form>
                                    <?php if ($u['is_locked']): ?>
                                        <form method="post" action="<?= e(url('/master/pengguna/' . (int) $u['id'] . '/buka-kunci')) ?>"><?= csrf_field() ?><button type="submit" class="menu__item">Buka kunci</button></form>
                                    <?php endif; ?>
                                    <form method="post" action="<?= e(url('/master/pengguna/' . (int) $u['id'] . '/hapus')) ?>">
                                        <?= csrf_field() ?><input type="hidden" name="_version" value="<?= e($u['updated_at']) ?>">
                                        <button type="submit" class="menu__item menu__item--danger" data-confirm="Hapus akun <?= e($u['username']) ?> (<?= e($u['name']) ?>)? Orang ini tidak bisa masuk lagi dan akunnya hilang dari daftar. Riwayat transaksi dan audit yang pernah ia buat tetap tersimpan. Tindakan ini tidak bisa diurungkan.">Hapus akun</button>
                                    </form>
                                    <form method="post" action="<?= e(url('/master/pengguna/' . (int) $u['id'] . '/status')) ?>">
                                        <?= csrf_field() ?><input type="hidden" name="_version" value="<?= e($u['updated_at']) ?>"><input type="hidden" name="active" value="<?= $u['is_active'] ? '0' : '1' ?>">
                                        <button type="submit" class="menu__item<?= $u['is_active'] ? ' menu__item--danger' : '' ?>" <?= $u['is_active'] ? 'data-confirm="Nonaktifkan akun ' . e($u['username']) . '? Orang ini tidak bisa masuk lagi."' : '' ?>><?= $u['is_active'] ? 'Nonaktifkan akun' : 'Aktifkan akun' ?></button>
                                    </form>
                                </div>
                            </details>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<?php endforeach; ?>
