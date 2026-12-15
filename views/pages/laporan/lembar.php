<?php
use App\Core\View;

/**
 * Formulir cetak per anggota (satu anggota atau massal).
 * @var string $kind 'pinjaman' | 'tabungan'
 * @var array<int,array<string,mixed>> $sheets
 * @var array<string,mixed>|null $single anggota tunggal (null = massal)
 */
$partial = $kind === 'pinjaman' ? 'partials/sheet-pinjaman' : 'partials/sheet-tabungan';
$self    = !empty($self);   // kartu milik Anggota sendiri
$names   = $self
    ? ['pinjaman' => 'Kartu Rincian Pinjaman', 'tabungan' => 'Kartu Rincian Tabungan dan Bunga']
    : ['pinjaman' => 'Rekap Pinjaman', 'tabungan' => 'Tabungan Hari Raya'];
$other   = $kind === 'pinjaman' ? 'tabungan' : 'pinjaman';
?>
<section class="card no-print">
    <div class="card__head<?= $self ? ' card__head--stack' : '' ?>">
        <h2 class="card__title"><?= e($names[$kind]) ?><?php if ($self): ?> <span class="muted"><?= e($single['member']['name']) ?></span><?php else: ?><?= $single !== null ? ' · ' . e($single['member']['name']) : ' · semua anggota' ?> <span class="muted">· <?= count($sheets) ?> formulir</span><?php endif; ?></h2>
        <div class="actions">
            <?php if ($self): ?>
                <?php /* dua tombol sama ukuran (kelas .print-cards); kembali ke Laporan lewat tombol Kembali di atas */ ?>
                <div class="print-cards">
                    <a class="btn btn--secondary" href="<?= e(url('/laporan/kartu/' . $other)) ?>"><?= e($names[$other]) ?></a>
                    <button type="button" class="btn btn--primary" data-print>Cetak</button>
                </div>
            <?php elseif ($single !== null): ?>
                <a class="btn btn--link" href="<?= e(url('/laporan/anggota/' . (int) $single['member']['id'])) ?>">Kartu anggota</a>
                <a class="btn btn--secondary" href="<?= e(url('/laporan/anggota/' . (int) $single['member']['id'] . '/' . $other)) ?>"><?= e($names[$other]) ?></a>
            <?php else: ?>
                <a class="btn btn--link" href="<?= e(url('/laporan/anggota')) ?>">Daftar anggota</a>
                <a class="btn btn--secondary" href="<?= e(url('/laporan/anggota/cetak/' . $other . ($query !== '' ? '?' . $query : ''))) ?>"><?= e($names[$other]) ?></a>
            <?php endif; ?>
            <?php if ($canExport): ?><a class="btn btn--secondary" href="<?= e(url('/laporan/anggota/unduh' . ($single !== null ? '?anggota=' . (int) $single['member']['id'] : ($query !== '' ? '?' . $query : '')))) ?>">Unduh Excel</a><?php endif; ?>
            <?php if (!$self): ?><button type="button" class="btn btn--primary" data-print>Cetak</button><?php endif; ?>
        </div>
    </div>
    <?php if (is_head()): ?><p class="muted">Ukuran A4 tegak. Pada kotak cetak peramban, matikan "Header dan footer" dan nyalakan "Background graphics" agar warna kepala tabel ikut tercetak.</p><?php endif; ?>
    <?php if ($single === null): ?>
    <form class="toolbar" method="get" action="<?= e(url('/laporan/anggota/cetak/' . $kind)) ?>">
        <?= \App\Core\View::include('partials/member-filter', ['p' => ['value' => (int) $filters['anggota']]]) ?>
        <?php if ($teams !== []): ?>
        <div>
            <label class="sr-only" for="regu">Regu</label>
            <select id="regu" class="input" name="regu" title="Regu">
                <option value="0">Semua regu</option>
                <?php foreach ($teams as $t): ?><option value="<?= (int) $t['id'] ?>"<?= $filters['team'] === $t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <button type="submit" class="btn btn--secondary">Terapkan</button>
        <?php if ($filters['anggota'] > 0 || $filters['q'] !== '' || $filters['team'] > 0): ?><a class="btn btn--link" href="<?= e(url('/laporan/anggota/cetak/' . $kind)) ?>">Atur ulang</a><?php endif; ?>
    </form>
    <?php endif; ?>
</section>

<?php if ($sheets === []): ?>
    <section class="card no-print"><p class="empty">Tidak ada anggota yang cocok.</p></section>
<?php else: ?>
<?php /* lebar rancangan lembar (px) sebelum diperkecil di layar sempit: Rekap Pinjaman 640; Tabungan satu anggota 360 (satu kolom), massal 700 (dua kolom) */
      $fitWidth = $kind === 'pinjaman' ? 640 : (count($sheets) > 1 ? 700 : 360); ?>
<div class="sheet-fit" data-sheet-fit="<?= $fitWidth ?>">
    <div class="sheet-page sheet-grid sheet-grid--<?= e($kind) ?>">
        <?php foreach ($sheets as $sheet): ?>
            <div class="sheet-cell"><?= View::include($partial, ['sheet' => $sheet]) ?></div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
