<?php
declare(strict_types=1);

/**
 * Membuat semua ikon aplikasi dari satu gambar sumber (database/tools/logo-source-adem-ayem-emas.jpg 1024x1024: lambang rumah
 * biru-emas "Adem Ayem Simpan Pinjam") dengan GD. Ikon memakai LAMBANGNYA saja: tulisan tidak terbaca pada ukuran kecil, dan
 * nama aplikasi sudah tertulis di samping atau di bawah logo. Jalankan sekali bila logo berubah:
 *   C:\xampp\php\php.exe database\tools\make-pwa-icons.php
 *
 *   logo.png (256) / logo-64.png / favicon-32.png   tanda merek (sidebar, tab peramban): ubin terang bersudut membulat
 *   apple-touch-icon.png (180)                      layar utama iPhone: penuh tanpa transparansi (iOS membulatkan sendiri)
 *   pwa-192.png / pwa-512.png                       tujuan "any": ubin terang bersudut membulat
 *   pwa-maskable-512.png                            tujuan "maskable": penuh sampai tepi, lambang di zona aman (OS yang memotongnya)
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
if (!extension_loaded('gd')) {
    fwrite(STDERR, "Ekstensi GD tidak aktif.\n");
    exit(1);
}

const EMBLEM = [265, 156, 494, 522];   // [x, y, lebar, tinggi] lambang pada gambar sumber (tanpa tulisan)
const BG     = [248, 247, 243];        // warna latar krem gambar sumber

$dir = dirname(__DIR__, 2) . '/public/assets/img/';
$src = imagecreatefromjpeg(__DIR__ . '/logo-source-adem-ayem-emas.jpg');
if ($src === false) {
    fwrite(STDERR, "logo-source-adem-ayem-emas.jpg tidak terbaca.\n");
    exit(1);
}

/** Lambang di tengah ubin krem berukuran $size; $fill = bagian sisi ubin yang dipakai tinggi lambang, $round = radius sudut. */
function tile(\GdImage $src, int $size, float $fill, float $round): \GdImage
{
    [$x, $y, $w, $h] = EMBLEM;
    $side = (int) round($h / $fill);            // ubin dibuat pada resolusi sumber, lalu dikecilkan (tepi halus)
    $big  = imagecreatetruecolor($side, $side);
    $bg   = imagecolorallocate($big, BG[0], BG[1], BG[2]);
    imagefill($big, 0, 0, $bg);
    $ox = intdiv($side - $w, 2);
    $oy = intdiv($side - $h, 2);
    for ($py = 0; $py < $h; $py++) {
        for ($px = 0; $px < $w; $px++) {
            $c = imagecolorat($src, $x + $px, $y + $py);
            $r = ($c >> 16) & 255;
            $g = ($c >> 8) & 255;
            $b = $c & 255;
            if (max(abs($r - BG[0]), abs($g - BG[1]), abs($b - BG[2])) > 10) {   // selain latar (garis tekstur ikut dibuang)
                imagesetpixel($big, $ox + $px, $oy + $py, imagecolorallocate($big, $r, $g, $b));
            }
        }
    }

    $out = imagecreatetruecolor($size, $size);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagecopyresampled($out, $big, 0, 0, 0, 0, $size, $size, $side, $side);
    if ($round > 0) {
        $rad = $size * $round;
        for ($py = 0; $py < $size; $py++) {
            for ($px = 0; $px < $size; $px++) {
                $dx = max($rad - ($px + 0.5), ($px + 0.5) - ($size - $rad), 0);
                $dy = max($rad - ($py + 0.5), ($py + 0.5) - ($size - $rad), 0);
                $cover = max(0.0, min(1.0, $rad - sqrt($dx * $dx + $dy * $dy) + 0.5));
                if ($cover < 1) {
                    $c = imagecolorat($out, $px, $py);
                    imagesetpixel($out, $px, $py, imagecolorallocatealpha($out, ($c >> 16) & 255, ($c >> 8) & 255, $c & 255, (int) round(127 * (1 - $cover))));
                }
            }
        }
    }
    return $out;
}

function save(\GdImage $im, string $path): void
{
    imagepng($im, $path, 9);
    echo $path, ' (', filesize($path), " B)\n";
}

// [nama, ukuran, tinggi lambang, radius sudut]
foreach ([
    ['logo.png', 256, 0.84, 0.225], ['logo-64.png', 64, 0.90, 0.225], ['favicon-32.png', 32, 0.94, 0.18],
    ['apple-touch-icon.png', 180, 0.80, 0.0], ['pwa-192.png', 192, 0.82, 0.225], ['pwa-512.png', 512, 0.82, 0.225],
    ['pwa-maskable-512.png', 512, 0.64, 0.0],
] as [$name, $size, $fill, $round]) {
    save(tile($src, $size, $fill, $round), $dir . $name);
}
