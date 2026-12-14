<?php
/** Formulir pengumuman. Parameter: $a, $values, $action, $version, $targets, $teams, $members, $errors */
$type = (string) ($values['target_type'] ?? 'SEMUA');
$ids  = array_map('intval', (array) ($values['target_ids'] ?? []));
?>
<section class="card">
    <h2 class="card__title"><?= $a === null ? 'Pengumuman baru' : 'Ubah pengumuman' ?></h2>
    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <form class="form form--wide" method="post" action="<?= e($action) ?>" novalidate data-target-form>
        <?= csrf_field() ?>
        <?php if ($a !== null): ?><input type="hidden" name="_version" value="<?= e($version) ?>"><?php endif; ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'title', 'label' => 'Judul', 'value' => $values['title'] ?? '', 'error' => $errors['title'] ?? null, 'required' => true, 'maxlength' => 150]]) ?>
        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'body', 'type' => 'textarea', 'label' => 'Isi pengumuman', 'value' => $values['body'] ?? '', 'error' => $errors['body'] ?? null, 'required' => true, 'maxlength' => 5000]]) ?>
        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'target_type', 'type' => 'select', 'label' => 'Ditujukan kepada', 'value' => $type, 'options' => $targets, 'error' => $errors['target_type'] ?? null,
            'hint' => 'Hanya penerima yang dipilih yang bisa melihat pengumuman ini.']]) ?>

        <div class="field<?= !empty($errors['target_ids']) ? ' field--error' : '' ?>" data-target-group="KETUA REGU"<?= in_array($type, ['KETUA', 'REGU'], true) ? '' : ' hidden' ?>>
            <span class="field__label">Pilih regu</span>
            <div class="check-list">
                <?php foreach ($teams as $t): ?>
                    <label class="check"><input type="checkbox" name="target_ids[]" value="<?= (int) $t['id'] ?>" data-target-input="teams"<?= in_array((int) $t['id'], $ids, true) ? ' checked' : '' ?>><span><?= e($t['name']) ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="field<?= !empty($errors['target_ids']) ? ' field--error' : '' ?>" data-target-group="ANGGOTA"<?= $type === 'ANGGOTA' ? '' : ' hidden' ?>>
            <span class="field__label">Pilih anggota</span>
            <div class="check-list check-list--scroll">
                <?php foreach ($members as $m): ?>
                    <label class="check"><input type="checkbox" name="target_ids[]" value="<?= (int) $m['id'] ?>" data-target-input="members"<?= in_array((int) $m['id'], $ids, true) ? ' checked' : '' ?>><span><?= e($m['name']) ?> <span class="muted">· <?= e($m['member_no']) ?><?= $m['team'] !== null ? ' · ' . e($m['team']) : '' ?></span></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if (!empty($errors['target_ids'])): ?><small class="field__error"><?= e($errors['target_ids']) ?></small><?php endif; ?>

        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'status', 'type' => 'select', 'label' => 'Status', 'value' => $values['status'] ?? 'TERBIT', 'options' => ['TERBIT' => 'Terbitkan sekarang', 'DRAFT' => 'Simpan sebagai draft (belum terlihat penerima)']]]) ?>

        <div class="actions">
            <button type="submit" class="btn btn--primary">Simpan</button>
            <a class="btn btn--secondary" href="<?= e(url($a === null ? '/informasi' : '/informasi/' . (int) $a['id'])) ?>">Batal</a>
        </div>
    </form>
</section>
