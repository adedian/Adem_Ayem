<?php /** Kartu menuju halaman anak. Parameter: $cards (label, desc, url, icon). */ ?>
<div class="hub">
    <?php foreach ($cards as $c): ?>
        <a class="hub__card" href="<?= e(url($c['url'])) ?>">
            <span class="hub__icon" aria-hidden="true"><?= icon($c['icon'], 22) ?></span>
            <span class="hub__text"><strong><?= e($c['label']) ?></strong><small><?= e($c['desc']) ?></small></span>
        </a>
    <?php endforeach; ?>
</div>
