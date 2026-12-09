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
    <div class="hub">
        <?php foreach ($cards as $c): ?>
            <a class="hub__card" href="<?= e(url($c['url'])) ?>">
                <span class="hub__icon" aria-hidden="true"><?= icon($c['icon'], 22) ?></span>
                <span class="hub__text"><strong><?= e($c['label']) ?></strong><small><?= e($c['desc']) ?></small></span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
