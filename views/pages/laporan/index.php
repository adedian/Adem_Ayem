<?php /** Laporan. Parameter: $cards (kartu menuju tiap laporan). */ ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Laporan</h2>
    </div>
    <?php if (is_head()): ?><p class="muted">Pilih laporan. Laporan yang tampil mengikuti hak akses akun Anda, dan angkanya ikut diperbarui langsung saat ada data baru.</p><?php endif; ?>

    <h3 class="hub__heading">Pilih Laporan</h3>
    <?= \App\Core\View::include('partials/hub-cards', ['cards' => $cards]) ?>
</section>
