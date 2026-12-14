<?php
/**
 * Pratinjau cetak (potongan HTML yang disisipkan ke jendela cetak). Parameter: $report, $format (pdf|xlsx), $printedBy, $printedAt.
 * Isi sama dengan PDF dan Excel: kolom, saringan, format tanggal dan nominal yang sama.
 */
?>
<div class="pv" data-format="<?= e($format) ?>">
    <header class="pv__head">
        <h2 class="pv__title"><?= e($report['title']) ?></h2>
        <?php if (!empty($report['subtitle'])): ?><p class="pv__sub"><?= e($report['subtitle']) ?></p><?php endif; ?>
        <p class="pv__stamp">Dicetak <?= e($printedAt) ?> oleh <?= e($printedBy) ?> · <?= e(config('app.name')) ?> · <?= count($report['rows']) ?> baris</p>
    </header>
    <?= \App\Core\View::include('partials/report-table', ['report' => $report, 'plain' => true]) ?>
    <?php if (!empty($report['note']) && is_head()): ?><p class="pv__note"><?= e($report['note']) ?></p><?php endif; ?>
</div>
