<?php /** Master Data. Parameter: $stats (angka ringkasan), $cards (kartu menuju tiap master). */ ?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title">Master Data</h2>
    </div>
    <p class="muted">Kelola seluruh data acuan yang dipakai di modul transaksi dan laporan. Perubahan tampil langsung di layar pengguna lain.</p>

    <?php if ($stats !== []): ?>
    <div class="stats">
        <?php foreach ($stats as $s): ?>
            <div class="stat">
                <span class="stat__label"><?= e($s['label']) ?></span>
                <span class="stat__value"><?= (int) $s['value'] ?></span>
                <span class="stat__hint"><?= e($s['hint']) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <h3 class="hub__heading">Kelola Master Data</h3>
    <?= \App\Core\View::include('partials/hub-cards', ['cards' => $cards]) ?>
</section>
