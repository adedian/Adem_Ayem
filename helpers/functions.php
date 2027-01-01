<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Url;
use App\Helpers\Icons;
use App\Helpers\Money;

/** Escape keluaran HTML. Pakai untuk SEMUA data dinamis di view. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = '/'): string
{
    return Url::to($path);
}

function asset(string $path): string
{
    return Url::asset($path);
}

/**
 * Penanda versi tampilan: berubah setiap ada berkas CSS, JS, gambar, atau tampilan yang berubah. Aplikasi terpasang
 * membandingkannya dengan /versi (lihat js/pwa.js) lalu memuat ulang sendiri. Perubahan logika server tidak perlu
 * masuk hitungan: halaman selalu dirender ulang dari server saat dibuka.
 */
function app_build(): string
{
    static $build = null;
    if ($build !== null) {
        return $build;
    }
    $files = array_merge(glob(BASE_PATH . '/public/assets/{css,js,img}/*.{css,js,png}', GLOB_BRACE) ?: [], [BASE_PATH . '/public/sw.js']);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BASE_PATH . '/views', FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = $file->getPathname();
    }
    sort($files);
    $mark = '';
    foreach ($files as $path) {
        $mark .= basename($path) . ':' . @filemtime($path) . ':' . @filesize($path) . ';';
    }
    return $build = substr(hash('sha256', $mark), 0, 12);
}

function config(string $key, mixed $default = null): mixed
{
    return Config::get($key, $default);
}

function csrf_token(): string
{
    return Csrf::token();
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(Csrf::token()) . '">';
}

function money(int $amount): string
{
    return Money::format($amount);
}

/** SVG ikon bawaan (konten tepercaya, bukan input pengguna). */
function icon(string $name, int $size = 20): string
{
    return Icons::svg($name, $size);
}

/** Lencana status transaksi. Label dan kelas CSS dipusatkan di sini agar konsisten di semua halaman. */
function status_badge(string $status): string
{
    $labels = [
        'DRAFT'             => 'Draft',
        'MENUNGGU_VALIDASI' => 'Menunggu Validasi',
        'DISETUJUI'         => 'Disetujui',
        'DITOLAK'           => 'Ditolak',
        'DIBATALKAN'        => 'Dibatalkan',
    ];
    $label = $labels[$status] ?? $status;
    $class = 'badge badge--' . strtolower(str_replace('_', '-', $status));
    return '<span class="' . e($class) . '">' . e($label) . '</span>';
}

/** Lencana status jatuh tempo cicilan (hasil DueSchedule::status). Hari terlambat/menuju ditulis di tooltip. */
function due_badge(array $status): string
{
    $class = match ($status['key']) {
        'LUNAS'    => 'badge--disetujui',
        'TERLAMBAT' => 'badge--ditolak',
        'HARI_INI' => 'badge--menunggu-validasi',
        default    => 'badge--draft',
    };
    $days  = (int) $status['days'];
    $title = $status['key'] === 'TERLAMBAT' ? $days . ' hari terlambat' : ($status['key'] === 'BELUM' ? (-$days) . ' hari lagi' : '');
    return '<span class="badge ' . $class . '"' . ($title === '' ? '' : ' title="' . e($title) . '"') . '>' . e((string) $status['label']) . '</span>';
}

/** Lencana status Jadwal Cicilan (kunci InstallmentScheduleService::LABELS). Label dan kelas dari konstanta, bukan masukan pengguna. */
function jadwal_badge(string $key): string
{
    $label = \App\Services\InstallmentScheduleService::LABELS[$key] ?? $key;
    $class = \App\Services\InstallmentScheduleService::BADGES[$key] ?? 'draft';
    return '<span class="badge badge--' . e($class) . '">' . e($label) . '</span>';
}

/** "2026-03-01" -> "Maret 2026". */
function month_label(string $date): string
{
    static $names = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $ts = strtotime($date);
    return $ts === false ? $date : $names[(int) date('n', $ts)] . ' ' . date('Y', $ts);
}

/** "2026-03-07" -> "07-03-2026". */
function date_id(?string $date): string
{
    $ts = $date === null ? false : strtotime($date);
    return $ts === false ? '-' : date('d-m-Y', $ts);
}

/** Bersihkan teks isian: buang karakter kontrol, pangkas, rapatkan spasi ganda. */
function clean_text(mixed $value): string
{
    if (!is_scalar($value) && $value !== null) {
        return '';   // larik (q[]=x) atau objek: bukan teks isian
    }
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $value) ?? '';
    return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
}

/**
 * Pengguna yang sedang masuk punya SALAH SATU izin ini? Dipakai tampilan untuk menyembunyikan tombol ubah/tambah/hapus
 * dari peran baca-saja (Bendahara). Menyembunyikan tombol BUKAN pengamanan: route tetap dijaga middleware 'can:'.
 */
function can(string ...$permissions): bool
{
    $user = \App\Services\Auth::user();
    foreach ($permissions as $permission) {
        if (\App\Core\Gate::allows($user, $permission)) {
            return true;
        }
    }
    return false;
}

/**
 * Pengguna yang sedang masuk adalah Superadmin? Catatan keterangan (teks penjelas di bawah halaman, komponen, dan laporan)
 * hanya DIRENDER untuk Superadmin: bagi peran lain teksnya tidak pernah dibuat, jadi tidak ikut terkirim ke peramban.
 */
function is_head(): bool
{
    $user = \App\Services\Auth::user();
    return $user !== null && in_array('HEAD', (array) ($user['roles'] ?? []), true);
}

/** Tanggal gaya formulir Excel: "2026-03-07" -> "7-Mar-26" (singkatan bulan tetap, tidak bergantung locale). */
function sheet_date(?string $date): string
{
    static $abbr = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    $ts = $date === null ? false : strtotime($date);
    return $ts === false ? '-' : (int) date('j', $ts) . '-' . $abbr[(int) date('n', $ts)] . '-' . date('y', $ts);
}

/** Angka formulir: nol tampil "-" (seperti Excel), selain itu pemisah ribuan titik. */
function sheet_num(int $amount): string
{
    return $amount === 0 ? '-' : \App\Helpers\Money::format($amount, false);
}
