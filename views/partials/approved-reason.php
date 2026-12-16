<?php /** Isian alasan wajib untuk perubahan transaksi tervalidasi. Variabel: $values, $errors. */ ?>
<?= \App\Core\View::include('partials/field', ['f' => ['name' => 'reason', 'label' => 'Alasan perubahan', 'value' => (string) ($values['reason'] ?? ''), 'error' => $errors['reason'] ?? null, 'required' => true, 'maxlength' => 200,
    'hint' => 'Wajib. Tersimpan permanen di Riwayat perubahan dan audit.']]) ?>
