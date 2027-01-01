<?php
/**
 * Tabel laporan dari struktur ReportService (sama persis dengan yang diunduh sebagai Excel).
 * Parameter: $report. Angka uang tanpa "Rp" per sel (judul menyebut rupiah); nol ditulis "-".
 */
$cell = static function (array $col, mixed $v): string {
    if ($v === null) {
        return '';
    }
    return match ($col['type']) {
        'money' => (int) $v === 0 ? '<span class="muted">-</span>' : e(\App\Helpers\Money::format((int) $v, false)),
        'acct'  => (int) $v === 0 ? '<span class="muted">-</span>' : e(\App\Helpers\Money::acct((int) $v)),
        'int'   => e(number_format((int) $v, 0, ',', '.')),
        'pct'   => e(number_format(((int) $v) / 100, 2, ',', '.')) . '%',
        default => e((string) $v),
    };
};
$numeric = static fn (array $c): bool => in_array($c['type'], ['money', 'acct', 'int', 'pct'], true);
$band = !empty($report['band']);
// Laporan dengan banyak kolom angka (rekap per bulan): judul kolom satu baris dan lebar kolom seragam; tabel digeser ke samping.
$wide = count(array_filter($report['columns'], $numeric)) >= 6;   // gaya Laporan Kas SHU: baris TOTAL dan SISA berpita biru
// Lebar kolom mengikuti isi: kolom teks yang isinya pendek (regu, status, bulan, jenis) menyusut sebesar isinya dan tidak patah;
// kolom teks panjang (nama, anggota) mengambil sisa lebar. Ambang berdasarkan isi sebenarnya, bukan angka tetap per laporan.
$fit = [];
foreach ($report['columns'] as $c) {
    if ($numeric($c) || $c['type'] !== 'text') {
        continue;
    }
    $max = 0;
    foreach ($report['rows'] as $row) {
        $max = max($max, mb_strlen((string) ($row[$c['key']] ?? '')));
    }
    $fit[$c['key']] = $max <= 18;
}
$cls = static fn (array $c, bool $isNum, array $fit): string => $isNum ? ' class="num"' : (!empty($fit[$c['key']]) ? ' class="fit"' : '');
// Rekap per anggota: di ponsel yang menempel saat digeser adalah NAMA, bukan nomor anggota.
$person = ($report['columns'][0]['label'] ?? '') === 'No. Anggota' && ($report['columns'][1]['label'] ?? '') === 'Nama';
?>
<div class="table-wrap table-wrap--report">
    <table class="table table--report<?= $band ? ' table--band' : '' ?><?= $wide ? ' table--wide' : '' ?><?= $person ? ' table--person' : '' ?>">
        <thead>
            <tr><?php foreach ($report['columns'] as $c): ?><th<?= $cls($c, $numeric($c), $fit) ?>><?= e($c['label']) ?></th><?php endforeach; ?></tr>
        </thead>
        <tbody>
        <?php if ($report['rows'] === []): ?>
            <tr><td colspan="<?= count($report['columns']) ?>" class="empty">Tidak ada data untuk saringan ini.</td></tr>
        <?php endif; ?>
        <?php foreach ($report['rows'] as $row): ?>
            <tr>
                <?php foreach ($report['columns'] as $c): $v = $row[$c['key']] ?? null; $href = empty($plain) ? ($row['_links'][$c['key']] ?? null) : null; ?>
                    <td<?= $cls($c, $numeric($c), $fit) ?>><?= $href !== null ? '<a href="' . e(url($href)) . '">' . $cell($c, $v) . '</a>' : $cell($c, $v) ?></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <?php if (!empty($report['totals']) && $report['rows'] !== []): ?>
        <tfoot>
            <tr class="tfoot-total"><?php foreach ($report['columns'] as $c): ?><th<?= $numeric($c) ? ' class="num"' : '' ?>><?= $cell($c, $report['totals'][$c['key']] ?? null) ?></th><?php endforeach; ?></tr>
            <?php if (!empty($report['final'])): $fin = $report['final']; $finAt = 0; foreach ($report['columns'] as $i => $c) { if ($c['key'] === $fin['key']) { $finAt = $i; } } $finLeft = $finAt; $finRight = count($report['columns']) - $finAt; ?>
            <tr class="tfoot-final">
                <th<?= $finLeft > 1 ? ' colspan="' . (int) $finLeft . '"' : '' ?>><?= e($fin['label']) ?></th>
                <th class="num"<?= $finRight > 1 ? ' colspan="' . (int) $finRight . '"' : '' ?>><?= $cell($report['columns'][$finAt], $fin['value']) ?></th>
            </tr>
            <?php endif; ?>
        </tfoot>
        <?php endif; ?>
    </table>
</div>
