<?php /** Formulir catatan internal. Parameter: $n (null = baru), $values, $errors, $action, $version */ ?>
<section class="card">
    <h2 class="card__title"><?= $n === null ? 'Catatan internal baru' : 'Ubah catatan internal' ?></h2>
    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>
    <form class="form form--wide" method="post" action="<?= e($action) ?>" novalidate>
        <?= csrf_field() ?>
        <?php if ($n !== null): ?><input type="hidden" name="_version" value="<?= e($version) ?>"><?php endif; ?>
        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'title', 'label' => 'Judul', 'value' => $values['title'] ?? '', 'error' => $errors['title'] ?? null, 'required' => true, 'maxlength' => 150]]) ?>
        <?= \App\Core\View::include('partials/field', ['f' => ['name' => 'body', 'type' => 'textarea', 'label' => 'Isi catatan', 'value' => $values['body'] ?? '', 'error' => $errors['body'] ?? null, 'required' => true, 'maxlength' => 5000, 'hint' => 'Hanya Superadmin yang bisa melihat catatan ini.']]) ?>
        <div class="actions">
            <button type="submit" class="btn btn--primary">Simpan</button>
            <a class="btn btn--secondary" href="<?= e(url($n === null ? '/catatan-internal' : '/catatan-internal/' . (int) $n['id'])) ?>">Batal</a>
        </div>
    </form>
</section>
