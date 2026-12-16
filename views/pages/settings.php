<?php $canEdit = can('settings.manage');   // Bendahara melihat pengaturan, tanpa bisa menyimpan ?>
<form method="post" action="<?= e(url('/sistem/pengaturan')) ?>" novalidate class="settings">
    <?= csrf_field() ?>
    <fieldset class="ro-set"<?= $canEdit ? '' : ' disabled' ?>>

    <?php foreach ($groups as $group => $defs): ?>
        <section class="card">
            <h2 class="card__title"><?= e($group) ?></h2>
            <?php foreach ($defs as $key => $def): ?>
                <?php
                $raw = $values[$key] ?? '';
                if ($def['type'] === 'bool') {
                    $f = ['name' => "s[{$key}]", 'type' => 'checkbox', 'label' => $def['label'], 'value' => $fromOld ? !empty($raw) : $raw === '1', 'hint' => $def['help'] ?? null, 'error' => $errors[$key] ?? null];
                } elseif ($def['type'] === 'choice') {
                    $f = ['name' => "s[{$key}]", 'type' => 'select', 'label' => $def['label'], 'options' => $def['options'], 'value' => (string) $raw, 'hint' => $def['help'] ?? null, 'error' => $errors[$key] ?? null];
                } else {
                    $shown = $raw;
                    if (!$fromOld && !empty($def['money'])) {
                        $shown = number_format((int) $raw, 0, ',', '.');
                    }
                    $f = ['name' => "s[{$key}]", 'label' => $def['label'], 'value' => $shown, 'hint' => $def['help'] ?? null, 'error' => $errors[$key] ?? null,
                        'inputmode' => $def['type'] === 'decimal' ? 'decimal' : 'numeric', 'suffix' => $def['unit'] ?? (!empty($def['money']) ? 'Rp' : null), 'maxlength' => 14, 'money' => !empty($def['money'])];
                }
                ?>
                <?= \App\Core\View::include('partials/field', ['f' => $f]) ?>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    </fieldset>

    <?php if ($canEdit): ?>
    <div class="actions actions--sticky">
        <button type="submit" class="btn btn--primary">Simpan pengaturan</button>
        <span class="muted">Setiap perubahan tercatat di audit log.</span>
    </div>
    <?php endif; ?>
</form>

<section class="card">
    <h2 class="card__title">Terapkan jatuh tempo ke cicilan yang belum dibayar</h2>
    <p class="muted">Memindahkan tanggal jatuh tempo cicilan yang belum ada pembayarannya ke aturan di atas (di bulan jatuh tempo cicilannya, yaitu bulan pinjaman + n; tanggal lama yang mengikuti tanggal validasi ikut dikoreksi). Cicilan yang sudah dibayar, jumlah tagihan, dan riwayat tidak diubah.</p>
    <?php if ($duePlan['changes'] === []): ?>
        <p>Semua cicilan yang belum dibayar sudah sesuai aturan. Tidak ada yang perlu digeser.</p>
    <?php elseif (!$canEdit): ?>
        <p><strong><?= (int) count($duePlan['changes']) ?> cicilan</strong> di <strong><?= (int) $duePlan['loans'] ?> pinjaman</strong> belum sesuai aturan jatuh tempo. Hanya Superadmin yang bisa menerapkannya.</p>
    <?php else: ?>
        <p><strong><?= (int) count($duePlan['changes']) ?> cicilan</strong> di <strong><?= (int) $duePlan['loans'] ?> pinjaman</strong> akan bergeser<?= $duePlan['become_late'] > 0 ? '; <strong>' . (int) $duePlan['become_late'] . ' cicilan</strong> akan langsung berstatus Terlambat karena tanggal barunya sudah lewat' : '' ?>.</p>
        <form method="post" action="<?= e(url('/sistem/pengaturan/jatuh-tempo')) ?>">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn--secondary" data-confirm="Geser jatuh tempo cicilan yang belum dibayar ke aturan di atas?">Terapkan sekarang</button>
        </form>
    <?php endif; ?>
</section>
