<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Gate;

/**
 * Isi halaman induk berkartu (Master Data dan Laporan): ringkasan angka dan kartu menuju tiap halaman anak. Kartu diambil dari 'children' item "Master Data"
 * di config/menu.php (satu sumber dengan menu dan tombol Kembali) dan hanya yang boleh dibuka pengguna ini. Angka ringkasan
 * hanya ditampilkan bila penggunanya berhak atas master itu, jadi tidak membocorkan jumlah data di luar cakupan (mis. anggota regu lain).
 */
final class MasterHub
{
    public const PATH = '/master';

    /**
     * @param array{roles?:array<int,string>}|null $user
     * @param string $hub jalur item induk di config/menu.php (Master Data atau Laporan)
     * @return array<int,array{label:string,desc:string,path:string,url:string,icon:string}>
     */
    public static function cards(?array $user, string $hub = self::PATH): array
    {
        $cards = [];
        foreach ((array) Config::get('menu', []) as $group) {
            foreach ($group['items'] as $item) {
                if ($item['path'] !== $hub) {
                    continue;
                }
                foreach ((array) ($item['children'] ?? []) as $c) {
                    if (!empty($c['hide_for_member']) && Navigation::isMember($user)) {
                        continue;   // kartu yang disembunyikan dari Anggota (mis. rekap seluruh anggota)
                    }
                    if (self::any($user, (array) $c['can'])) {
                        $cards[] = [
                            'label' => (string) $c['label'], 'desc' => (string) $c['desc'], 'path' => (string) $c['path'],
                            'url'   => (string) $c['path'] . (isset($c['query']) ? '?' . $c['query'] : ''), 'icon' => (string) $c['icon'],
                        ];
                    }
                }
            }
        }
        return $cards;
    }

    /**
     * @param array{roles?:array<int,string>}|null $user
     * @return array<int,array{label:string,value:int,hint:string}>
     */
    public static function stats(?array $user): array
    {
        $n = static fn (string $sql): int => (int) (Database::select($sql)[0]['n'] ?? 0);
        $stats = [];
        if (Gate::allows($user, 'team_leader.manage') || Gate::allows($user, 'team_leader.view')) {
            $stats[] = ['label' => 'Regu', 'value' => $n('SELECT COUNT(*) AS n FROM team_leaders WHERE is_active = 1'), 'hint' => 'regu aktif'];
        }
        if (Gate::allows($user, 'member.view.all')) {
            $stats[] = ['label' => 'Anggota', 'value' => $n("SELECT COUNT(*) AS n FROM members WHERE deleted_at IS NULL AND status = 'AKTIF'"), 'hint' => 'anggota aktif'];
        }
        if (Gate::allows($user, 'user.manage') || Gate::allows($user, 'user.view')) {
            $stats[] = ['label' => 'Pengguna', 'value' => $n('SELECT COUNT(*) AS n FROM users WHERE deleted_at IS NULL AND is_active = 1'), 'hint' => 'akun aktif'];
        }
        if (Gate::allows($user, 'option.manage') || Gate::allows($user, 'option.view')) {
            $stats[] = ['label' => 'Periode', 'value' => $n('SELECT COUNT(*) AS n FROM periods'), 'hint' => $n('SELECT COUNT(*) AS n FROM period_months') . ' bulan setoran'];
            $stats[] = ['label' => 'Pilihan Master', 'value' => $n('SELECT COUNT(*) AS n FROM master_options WHERE is_active = 1'), 'hint' => 'kategori biaya, blok, lokasi'];
        }
        return $stats;
    }

    /** @param array{roles?:array<int,string>}|null $user @param array<int,string> $permissions */
    private static function any(?array $user, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (Gate::allows($user, $permission)) {
                return true;
            }
        }
        return false;
    }
}
