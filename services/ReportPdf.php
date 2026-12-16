<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Pembuat PDF murni PHP untuk laporan tabel (tanpa pustaka luar: hosting bersama tidak menjamin ekstensi atau composer).
 * Memakai font inti PDF (Helvetica dan Helvetica-Bold, sandi WinAnsi) sehingga tidak perlu menyematkan font.
 * Struktur masukan sama dengan ReportWorkbook (ReportService::build): isi PDF = isi layar = isi Excel.
 *
 * Tata letak: A4 lanskap, kepala tabel diulang di tiap halaman, kolom angka rata kanan tanpa patah, kolom teks boleh turun baris,
 * ukuran huruf mengecil otomatis (sampai batas terbaca) bila kolomnya banyak, nomor halaman di kaki.
 */
final class ReportPdf
{
    private const PAGE_W = 842.0;   // A4 lanskap, satuan poin
    private const PAGE_H = 595.0;
    private const MARGIN = 28.0;

    /** Lebar huruf Helvetica per 1000 em untuk ASCII 32..126. */
    private const W_REG = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    /** Lebar huruf Helvetica-Bold per 1000 em untuk ASCII 32..126. */
    private const W_BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];

    /** @var array<int,string> isi aliran konten tiap halaman */
    private array $pages = [];
    private string $cur = '';

    /**
     * @param array<string,mixed> $report struktur ReportService::build (title, subtitle, columns, rows, totals, note)
     * @param array{printed_by?:string,printed_at?:string,org?:string} $meta
     */
    public static function build(array $report, array $meta = []): string
    {
        return (new self())->render($report, $meta);
    }

    /** @param array<string,mixed> $report @param array<string,string> $meta */
    private function render(array $report, array $meta): string
    {
        $columns = $report['columns'];
        $rows    = (array) $report['rows'];
        $totals  = !empty($report['totals']) && $rows !== [] ? $report['totals'] : null;
        $avail   = self::PAGE_W - 2 * self::MARGIN;

        // Teks tiap sel sebagai string tercetak (sama dengan tampilan layar).
        $text = static function (array $col, mixed $v): string {
            if ($v === null || $v === '') {
                return '';
            }
            return match ($col['type']) {
                'money' => (int) $v === 0 ? '-' : \App\Helpers\Money::format((int) $v, false),
                'acct'  => \App\Helpers\Money::acct((int) $v),
                'int'   => number_format((int) $v, 0, ',', '.'),
                'pct'   => number_format(((int) $v) / 100, 2, ',', '.') . '%',
                default => (string) $v,
            };
        };
        $grid = [];
        foreach ($rows as $r) {
            $line = [];
            foreach ($columns as $c) {
                $line[] = $text($c, $r[$c['key']] ?? null);
            }
            $grid[] = $line;
        }
        $totalLine = null;
        if ($totals !== null) {
            $totalLine = [];
            foreach ($columns as $c) {
                $totalLine[] = $text($c, $totals[$c['key']] ?? null);
            }
        }

        // Ukuran huruf: turun dari 8 sampai 5,5 sampai lebar alami (kolom teks dibatasi 38 karakter lebar) muat.
        $size = 8.0;
        $widths = [];
        for (; $size >= 5.5; $size -= 0.5) {
            $widths = $this->columnWidths($columns, $grid, $totalLine, $size, $avail);
            if (array_sum($widths) <= $avail + 0.01) {
                break;
            }
        }
        // Masih melebihi lebar kertas: kecilkan semua kolom sebanding (teks tetap boleh turun baris).
        $sum = array_sum($widths);
        if ($sum > $avail) {
            $k = $avail / $sum;
            $widths = array_map(static fn (float $w): float => $w * $k, $widths);
        } elseif ($sum < $avail) {
            // Tabel sempit: sisa lebar kertas dibagi ke kolom teks (kolom angka tetap seukuran isinya) agar baris tidak terlalu tinggi.
            $textCols = array_keys(array_filter($columns, static fn (array $c): bool => !in_array($c['type'], ['money', 'acct', 'int', 'pct'], true)));
            if ($textCols !== []) {
                // Sisa dibagi sebanding lebar alami kolom: kolom sempit (NO, TGL) tetap sempit, kolom uraian yang menyerap sisanya.
                // Kolom angka diberi lebar nyaman (sampai 66 pt) lebih dulu supaya kepala kolom tidak terpenggal; sisanya ke kolom teks.
                foreach (array_diff(array_keys($columns), $textCols) as $i) {
                    $room = $avail - array_sum($widths);
                    $widths[$i] += max(0.0, min(66.0 - $widths[$i], $room));
                }
                $base = 0.0;
                foreach ($textCols as $i) {
                    $base += $widths[$i] ** 2;
                }
                $extra = $avail - array_sum($widths);
                foreach ($textCols as $i) {
                    $widths[$i] += $base > 0 ? $extra * ($widths[$i] ** 2) / $base : $extra / count($textCols);
                }
            }
        }

        $leading = $size * 1.25;
        $padX    = 3.0;
        $padY    = 2.5;
        $x0      = self::MARGIN;

        $this->newPage();
        $y = self::PAGE_H - self::MARGIN;

        // Judul
        $title = mb_strtoupper((string) ($report['title'] ?? 'Laporan'));
        $org   = (string) ($meta['org'] ?? '');
        $this->text($x0, $y - 12, $org !== '' ? $title . ' "' . mb_strtoupper($org) . '"' : $title, 13, true);
        $y -= 18;
        if (!empty($report['subtitle'])) {
            foreach ($this->wrap((string) $report['subtitle'], $avail, 8.5, false) as $ln) {
                $this->text($x0, $y - 8, $ln, 8.5, false, '444444');
                $y -= 11;
            }
        }
        $stamp = trim(($meta['printed_at'] ?? '') !== '' ? 'Dicetak ' . $meta['printed_at'] . (($meta['printed_by'] ?? '') !== '' ? ' oleh ' . $meta['printed_by'] : '') : '');
        if ($stamp !== '') {
            $this->text($x0, $y - 8, $stamp, 7.5, false, '666666');
            $y -= 11;
        }
        $y -= 6;

        $top = $y;
        $drawHeader = function (float $yTop) use ($columns, $widths, $size, $x0, $padX, $padY, $leading): float {
            $lines = [];
            $h = 0;
            foreach ($columns as $i => $c) {
                $lines[$i] = $this->wrap((string) $c['label'], $widths[$i] - 2 * $padX, $size, true);
                $h = max($h, count($lines[$i]));
            }
            $height = $h * $leading + 2 * $padY;
            $x = $x0;
            foreach ($columns as $i => $c) {
                $this->rect($x, $yTop - $height, $widths[$i], $height, 'EAF4FC', '7A8DA6');
                $num = in_array($c['type'], ['money', 'acct', 'int', 'pct'], true);
                foreach ($lines[$i] as $k => $ln) {
                    $tw = $this->width($ln, $size, true);
                    $tx = $num ? $x + $widths[$i] - $padX - $tw : $x + $padX;
                    $this->text($tx, $yTop - $padY - ($k + 1) * $leading + ($leading - $size) / 2 + 0.5, $ln, $size, true, '003B70');
                }
                $x += $widths[$i];
            }
            return $yTop - $height;
        };
        $y = $drawHeader($y);

        $band = !empty($report['band']);
        $drawRow = function (array $cells, float $yTop, bool $bold, bool $zebra, ?string $fillOverride = null, ?string $ink = null) use ($columns, $widths, $size, $x0, $padX, $padY, $leading): float {
            $lines = [];
            $h = 1;
            foreach ($columns as $i => $c) {
                $num = in_array($c['type'], ['money', 'acct', 'int', 'pct'], true);
                $lines[$i] = $num ? [$cells[$i]] : $this->wrap($cells[$i], $widths[$i] - 2 * $padX, $size, $bold);
                $h = max($h, count($lines[$i]));
            }
            $height = $h * $leading + 2 * $padY;
            $x = $x0;
            foreach ($columns as $i => $c) {
                $this->rect($x, $yTop - $height, $widths[$i], $height, $fillOverride ?? ($bold ? 'EAF4FC' : ($zebra ? 'F5F8FC' : null)), $fillOverride !== null ? $fillOverride : 'C9D6E4');
                $num = in_array($c['type'], ['money', 'acct', 'int', 'pct'], true);
                foreach ($lines[$i] as $k => $ln) {
                    if ($ln === '') {
                        continue;
                    }
                    $tw = $this->width($ln, $size, $bold);
                    $tx = $num ? $x + $widths[$i] - $padX - $tw : $x + $padX;
                    $this->text($tx, $yTop - $padY - ($k + 1) * $leading + ($leading - $size) / 2 + 0.5, $ln, $size, $bold, $ink ?? '10233A');
                }
                $x += $widths[$i];
            }
            return $yTop - $height;
        };
        $rowHeight = function (array $cells, bool $bold) use ($columns, $widths, $size, $padX, $padY, $leading): float {
            $h = 1;
            foreach ($columns as $i => $c) {
                $num = in_array($c['type'], ['money', 'acct', 'int', 'pct'], true);
                $h = max($h, $num ? 1 : count($this->wrap($cells[$i], $widths[$i] - 2 * $padX, $size, $bold)));
            }
            return $h * $leading + 2 * $padY;
        };

        $bottom = self::MARGIN + 14;
        if ($grid === []) {
            $this->text($x0 + 4, $y - 14, 'Tidak ada data untuk saringan ini.', 9, false, '666666');
        }
        foreach ($grid as $n => $cells) {
            if ($y - $rowHeight($cells, false) < $bottom) {
                $this->newPage();
                $y = $drawHeader(self::PAGE_H - self::MARGIN);
            }
            $y = $drawRow($cells, $y, false, $n % 2 === 1);
        }
        if ($totalLine !== null) {
            if ($y - $rowHeight($totalLine, true) < $bottom) {
                $this->newPage();
                $y = $drawHeader(self::PAGE_H - self::MARGIN);
            }
            $y = $drawRow($totalLine, $y, true, false, $band ? '0B6BB8' : null, $band ? 'FFFFFF' : null);
            if (!empty($report['final'])) {
                $fin   = $report['final'];
                $at    = 0;
                foreach ($columns as $i => $c) {
                    if ($c['key'] === $fin['key']) {
                        $at = $i;
                    }
                }
                $valueText = $text($columns[$at], $fin['value']);
                $hFin = $leading * 1 + 2 * $padY + 2;
                if ($y - $hFin < $bottom) {
                    $this->newPage();
                    $y = $drawHeader(self::PAGE_H - self::MARGIN);
                }
                $labelW = array_sum(array_slice($widths, 0, $at));
                $valueW = array_sum(array_slice($widths, $at));
                $this->rect($x0, $y - $hFin, $labelW, $hFin, '0A4F87', '0A4F87');
                $this->rect($x0 + $labelW, $y - $hFin, $valueW, $hFin, '0A4F87', '0A4F87');
                $ty = $y - $padY - $leading + ($leading - $size) / 2 + 0.5 - 1;
                $this->text($x0 + $padX, $ty, (string) $fin['label'], $size, true, 'FFFFFF');
                $this->text($x0 + $labelW + $valueW - $padX - $this->width($valueText, $size, true), $ty, $valueText, $size, true, 'FFFFFF');
                $y -= $hFin;
            }
        }
        if (!empty($report['note'])) {
            $y -= 8;
            foreach ($this->wrap((string) $report['note'], $avail, 7.5, false) as $ln) {
                if ($y - 10 < $bottom) {
                    $this->newPage();
                    $y = self::PAGE_H - self::MARGIN;
                }
                $this->text($x0, $y - 8, $ln, 7.5, false, '555555');
                $y -= 10;
            }
        }
        unset($top);
        $this->closePage();

        return $this->assemble();
    }

    // ------------------------------------------------------------------ tata letak

    /**
     * @param array<int,array<string,mixed>> $columns
     * @param array<int,array<int,string>> $grid
     * @param array<int,string>|null $totalLine
     * @return array<int,float>
     */
    private function columnWidths(array $columns, array $grid, ?array $totalLine, float $size, float $avail): array
    {
        $widths = [];
        $maxText = 38 * $size * 0.5;   // kolom teks tidak perlu lebih lebar dari ~38 karakter; sisanya turun baris
        foreach ($columns as $i => $c) {
            $num = in_array($c['type'], ['money', 'acct', 'int', 'pct'], true);
            $w = 0.0;
            $headWords = 0.0;
            foreach (preg_split('/\s+/', (string) $c['label']) ?: [] as $word) {
                $headWords = max($headWords, $this->width($word, $size, true));
            }
            $w = $num ? max($headWords, 0.0) : $headWords;
            foreach ($grid as $cells) {
                $w = max($w, $this->width($cells[$i], $size, false));
            }
            if ($totalLine !== null) {
                $w = max($w, $this->width($totalLine[$i], $size, true));
            }
            if (!$num) {
                $w = min($w, $maxText);
                $w = max($w, $headWords);
            }
            $widths[$i] = $w + 6.0 + 1.0;
        }
        return $widths;
    }

    /** @return array<int,string> baris-baris hasil pemenggalan kata sesuai lebar */
    private function wrap(string $s, float $maxW, float $size, bool $bold): array
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if ($s === '') {
            return [''];
        }
        $lines = [];
        $cur = '';
        foreach (explode(' ', $s) as $word) {
            $try = $cur === '' ? $word : $cur . ' ' . $word;
            if ($this->width($try, $size, $bold) <= $maxW || $cur === '') {
                $cur = $try;
                // kata tunggal yang lebih panjang dari kolom: pecah per huruf
                while ($this->width($cur, $size, $bold) > $maxW && mb_strlen($cur) > 1) {
                    $cut = mb_strlen($cur) - 1;
                    while ($cut > 1 && $this->width(mb_substr($cur, 0, $cut), $size, $bold) > $maxW) {
                        $cut--;
                    }
                    $lines[] = mb_substr($cur, 0, $cut);
                    $cur = mb_substr($cur, $cut);
                }
            } else {
                $lines[] = $cur;
                $cur = $word;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines;
    }

    private function width(string $s, float $size, bool $bold): float
    {
        $t = $this->toWin($s);
        $table = $bold ? self::W_BOLD : self::W_REG;
        $sum = 0;
        $n = strlen($t);
        for ($i = 0; $i < $n; $i++) {
            $o = ord($t[$i]);
            $sum += $o >= 32 && $o <= 126 ? $table[$o - 32] : 556;
        }
        return $sum * $size / 1000;
    }

    // ------------------------------------------------------------------ primitif PDF

    private function newPage(): void
    {
        if ($this->cur !== '') {
            $this->closePage();
        }
        $this->cur = '';
    }

    private function closePage(): void
    {
        $this->pages[] = $this->cur;
        $this->cur = '';
    }

    private function toWin(string $s): string
    {
        $t = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        return $t === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '' : $t;
    }

    private function esc(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s);
    }

    private function color(string $hex, bool $stroke): string
    {
        $r = hexdec(substr($hex, 0, 2)) / 255;
        $g = hexdec(substr($hex, 2, 2)) / 255;
        $b = hexdec(substr($hex, 4, 2)) / 255;
        return sprintf('%.3F %.3F %.3F %s ', $r, $g, $b, $stroke ? 'RG' : 'rg');
    }

    private function text(float $x, float $y, string $s, float $size, bool $bold, string $color = '000000'): void
    {
        if ($s === '') {
            return;
        }
        $this->cur .= 'BT ' . $this->color($color, false) . '/' . ($bold ? 'F2' : 'F1') . sprintf(' %.2F Tf %.2F %.2F Td (', $size, $x, $y)
            . $this->esc($this->toWin($s)) . ") Tj ET\n";
    }

    private function rect(float $x, float $y, float $w, float $h, ?string $fill, string $stroke): void
    {
        $this->cur .= 'q 0.4 w ' . $this->color($stroke, true) . ($fill !== null ? $this->color($fill, false) : '')
            . sprintf('%.2F %.2F %.2F %.2F re ', $x, $y, $w, $h) . ($fill !== null ? 'B' : 'S') . " Q\n";
    }

    private function assemble(): string
    {
        $count = count($this->pages);
        $objs  = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        for ($i = 0; $i < $count; $i++) {
            $kids[] = (6 + $i * 2) . ' 0 R';
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $count . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objs[5] = '<< /Producer (Adem Ayem) /Title (Laporan) >>';
        foreach ($this->pages as $i => $content) {
            $footer = sprintf('BT %s/F1 7 Tf %.2F %.2F Td (Halaman %d dari %d) Tj ET' . "\n", $this->color('666666', false), self::MARGIN, self::MARGIN - 8, $i + 1, $count);
            $stream = $content . $footer;
            $filter = '';
            if (function_exists('gzcompress')) {
                $stream = (string) gzcompress($stream, 6);
                $filter = ' /Filter /FlateDecode';
            }
            $pageNo = 6 + $i * 2;
            $objs[$pageNo] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_W . ' ' . self::PAGE_H . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($pageNo + 1) . ' 0 R >>';
            $objs[$pageNo + 1] = "<< /Length " . strlen($stream) . $filter . " >>\nstream\n" . $stream . "\nendstream";
        }

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        ksort($objs);
        foreach ($objs as $n => $body) {
            $offsets[$n] = strlen($out);
            $out .= $n . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $max = max(array_keys($objs));
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($n = 1; $n <= $max; $n++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$n]);
        }
        $out .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $out;
    }
}
