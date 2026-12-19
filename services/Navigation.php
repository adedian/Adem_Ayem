<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Gate;

/** Menyusun menu sidebar sesuai peran pengguna dari config/menu.php. */
final class Navigation
{
    /**
     * @param array{roles?:array<int,string>}|null $user
     * @return array<int,array{label:string,items:array<int,array{label:string,path:string,icon:string,phase:int,available:bool,active:bool,badge:?string,drawer:bool}>}>
     */
    public static function forUser(?array $user, string $currentPath): array
    {
        // Satu item aktif saja: yang jalurnya PALING SPESIFIK cocok dengan halaman ini. Tanpa ini /validasi ikut
        // menyala saat membuka /validasi/riwayat karena jalurnya awalan dari jalur itu.
        $activePath = '';
        $bestLen    = -1;
        foreach ((array) Config::get('menu', []) as $group) {
            foreach ($group['items'] as $item) {
                if (!self::anyAllowed($user, $item['can'])) {
                    continue;
                }
                // 'children' = halaman di bawah item ini (mis. Data Anggota di bawah Master Data); membukanya menyalakan item induk.
                foreach (array_merge([$item['path']], array_column((array) ($item['children'] ?? []), 'path')) as $candidate) {
                    if (self::isActive($candidate, $currentPath) && strlen($candidate) > $bestLen) {
                        $activePath = $item['path'];
                        $bestLen    = strlen($candidate);
                    }
                }
            }
        }

        $groups = [];
        foreach ((array) Config::get('menu', []) as $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                if (!self::anyAllowed($user, $item['can'])) {
                    continue;
                }
                $items[] = [
                    'label'     => $item['label'],
                    'path'      => $item['path'],
                    'icon'      => $item['icon'],
                    'phase'     => $item['phase'],
                    'available' => (bool) $item['available'],
                    'active'    => $item['path'] === $activePath,
                    'badge'     => $item['badge'] ?? null,
                    'drawer'    => !(($item['hide_drawer_for_member'] ?? false) && self::isMember($user)),   // false = tidak ditampilkan di sidebar/laci (bilah bawah ponsel tetap memakainya)
                ];
            }
            if ($items !== []) {
                $groups[] = ['label' => $group['label'], 'items' => $items];
            }
        }
        return $groups;
    }

    /**
     * Menu bilah bawah di ponsel: empat menu terpenting yang boleh dibuka peran ini (urutan prioritas tetap), lalu "Lainnya"
     * membuka seluruh menu (laci). Menyembunyikan menu BUKAN pengamanan; route tetap dilindungi middleware 'can:'.
     *
     * @param array<int,array{label:string,items:array<int,array<string,mixed>>}> $nav hasil forUser()
     * @return array<int,array{label:string,path:string,icon:string,active:bool,badge:?string}>
     */
    public static function mobileBar(array $nav, ?array $user = null): array
    {
        $labels = ['/' => 'Beranda', '/validasi' => 'Validasi', '/transaksi/simpanan' => 'Simpanan', '/transaksi/riwayat' => 'Riwayat',
            '/jadwal-cicilan' => 'Jadwal', '/laporan' => 'Laporan', '/informasi' => 'Info', '/profil' => 'Profil'];   // urutan prioritas
        $byPath = [];
        foreach ($nav as $group) {
            foreach ($group['items'] as $item) {
                if ($item['available']) {
                    $byPath[$item['path']] = $item;
                }
            }
        }
        $bar = [];
        $canRecord = $user !== null && TransactionFlow::canRecord($user);
        foreach ($labels as $path => $short) {
            if ($path === '/transaksi/simpanan' && !$canRecord) {
                continue;   // menu catat transaksi hanya untuk yang bisa mencatat; Superadmin dan Anggota mendapat Riwayat dan Laporan
            }
            if ($path === '/jadwal-cicilan' && ($user === null || Scope::level($user, 'transaction') !== Scope::SELF)) {
                continue;   // Jadwal Cicilan di bilah bawah hanya untuk Anggota (jadwal cicilannya sendiri); Superadmin dan Ketua Regu memakai menu Lainnya
            }
            if (isset($byPath[$path]) && count($bar) < 4) {
                $i = $byPath[$path];
                $bar[] = ['label' => $short, 'path' => $path, 'icon' => (string) $i['icon'], 'active' => (bool) $i['active'], 'badge' => $i['badge'] ?? null];
            }
        }
        return $bar;
    }

    /**
     * Tujuan tombol "Kembali" di bilah atas, atau null di beranda.
     * 'parent' = true bila halaman ini anak (formulir, rincian): tombol menuju halaman induknya, bukan riwayat peramban,
     * supaya setelah menyimpan formulir "Kembali" tidak membuka formulir itu lagi. Halaman menu utama memakai riwayat
     * peramban; tautan ini hanya cadangan (tanpa JS atau dibuka langsung) dan mengarah ke beranda.
     *
     * @param array{roles?:array<int,string>}|null $user
     * @return array{path:string,parent:bool}|null
     */
    public static function backTarget(?array $user, string $currentPath): ?array
    {
        $current = '/' . trim($currentPath, '/');
        if ($current === '/') {
            return null;
        }

        $menu = [];       // jalur item menu yang boleh dibuka pengguna ini
        $parentOf = [];   // jalur halaman anak (kartu di Master Data) => jalur induknya
        foreach ((array) Config::get('menu', []) as $group) {
            foreach ($group['items'] as $item) {
                if ($item['path'] === '/' || !self::anyAllowed($user, $item['can'])) {
                    continue;
                }
                $menu[$item['path']] = true;
                foreach ((array) ($item['children'] ?? []) as $child) {
                    if (self::anyAllowed($user, $child['can'])) {
                        $menu[$child['path']]     = true;
                        $parentOf[$child['path']] = $item['path'];
                    }
                }
            }
        }
        if (isset($parentOf[$current])) {   // daftar di bawah hub: Kembali ke hub-nya, bukan ke riwayat peramban
            return ['path' => $parentOf[$current], 'parent' => true];
        }
        if (isset($menu[$current])) {
            return ['path' => '/', 'parent' => false];
        }

        // Rute yang jalurnya bukan turunan jalur menu induknya.
        $special = ['#^/anggota/\d+$#' => '/master/anggota', '#^/transaksi/\d+$#' => '/transaksi/riwayat'];
        foreach ($special as $pattern => $target) {
            if (preg_match($pattern, $current) === 1 && isset($menu[$target])) {
                return ['path' => $target, 'parent' => true];
            }
        }

        // Naik satu segmen demi satu sampai bertemu menu yang boleh dibuka; kalau tak ada, beranda.
        $parts = explode('/', trim($current, '/'));
        array_pop($parts);
        while ($parts !== []) {
            $candidate = '/' . implode('/', $parts);
            if (isset($menu[$candidate])) {
                return ['path' => $candidate, 'parent' => true];
            }
            array_pop($parts);
        }
        return ['path' => '/', 'parent' => true];
    }

    /** Anggota biasa: hanya boleh melihat laporan miliknya sendiri (tanpa cakupan regu atau seluruh koperasi). */
    public static function isMember(?array $user): bool
    {
        return $user !== null && !Gate::allows($user, 'report.view.global') && !Gate::allows($user, 'report.view.team');
    }

    /** @param array<int,string> $permissions */
    private static function anyAllowed(?array $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (Gate::allows($user, $permission)) {
                return true;
            }
        }
        return false;
    }

    private static function isActive(string $itemPath, string $currentPath): bool
    {
        return $itemPath === '/'
            ? $currentPath === '/'
            : $currentPath === $itemPath || str_starts_with($currentPath, $itemPath . '/');
    }

    /** @param array{roles?:array<int,string>}|null $user */
    public static function roleLabel(?array $user): string
    {
        $labels = (array) Config::get('permissions.labels', []);
        $names  = array_map(static fn (string $r): string => $labels[$r] ?? $r, (array) ($user['roles'] ?? []));
        return implode(' · ', $names);
    }
}
