<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;

/**
 * Pilihan master untuk dropdown yang isinya dikelola pengguna: kategori biaya, blok / alamat anggota, dan lokasi pertemuan.
 *
 * Nilainya tetap disimpan sebagai TEKS di tabel asal (expenses.category, members.address_block, period_months.location); tabel master_options hanya
 * daftar pilihannya. Karena itu pilihan yang sudah dipakai tidak boleh diganti nama atau dihapus (riwayat dan laporan akan
 * bergeser); cukup dinonaktifkan sehingga tidak muncul lagi di dropdown, sedangkan data lama tetap utuh.
 *
 * Regu juga bisa ditambah cepat dari dropdown, tetapi datanya milik TeamService (punya ketua, anggota, dan saldo).
 */
final class MasterOptionService
{
    /**
     * Jenis pilihan. 'can' = izin yang boleh menambah cepat dari formulir; 'usage' = SQL penghitung pemakaian per nama.
     * @var array<string,array{label:string,short:string,can:string,max:int,usage:string,hint:string}>
     */
    public const KINDS = [
        'BIAYA' => [
            'label' => 'Kategori Biaya', 'short' => 'kategori biaya', 'can' => 'expense.manage', 'max' => 60,
            'usage' => 'SELECT COUNT(*) FROM expenses WHERE category = ?',
            'hint'  => 'Dipilih saat mencatat biaya (menu Biaya) dan tampil di Kas SHU dan laporan.',
        ],
        'BLOK' => [
            'label' => 'Blok / Alamat', 'short' => 'blok', 'can' => 'member.manage', 'max' => 40,
            'usage' => 'SELECT COUNT(*) FROM members WHERE address_block = ? AND deleted_at IS NULL',
            'hint'  => 'Dipilih saat mengisi data anggota. Nama blok tampil di daftar dan formulir cetak.',
        ],
        'LOKASI' => [
            'label' => 'Lokasi Pertemuan', 'short' => 'lokasi pertemuan', 'can' => 'option.manage', 'max' => 60,
            'usage' => 'SELECT COUNT(*) FROM period_months WHERE location = ?',
            'hint'  => 'Dipilih saat mengatur jadwal pertemuan tiap bulan di Master Data > Periode dan Bulan.',
        ],
    ];

    public static function kind(string $kind): ?array
    {
        return self::KINDS[$kind] ?? null;
    }

    /**
     * Rapikan dan periksa nama pilihan. Mengembalikan [galat|null, nama bersih].
     * @return array{0:?string,1:string}
     */
    public static function parseName(string $kind, mixed $raw): array
    {
        $cfg  = self::KINDS[$kind] ?? null;
        $name = clean_text($raw);
        if ($cfg === null) {
            return ['Jenis pilihan tidak dikenal.', $name];
        }
        if ($name === '') {
            return ['Nama ' . $cfg['short'] . ' wajib diisi.', $name];
        }
        if (mb_strlen($name) > $cfg['max']) {
            return ['Nama ' . $cfg['short'] . ' maksimal ' . $cfg['max'] . ' karakter.', $name];
        }
        return [null, $name];
    }

    // ------------------------------------------------------------------ baca

    /**
     * Pilihan untuk dropdown (nilai => label), hanya yang aktif, plus nilai yang sedang dipakai data ini bila sudah tidak
     * ada di daftar (mis. data lama atau pilihan yang kini nonaktif), supaya mengubah data tidak diam-diam mengosongkannya.
     * @return array<string,string>
     */
    public static function choices(string $kind, ?string $current = null): array
    {
        $out = [];
        foreach (Database::select('SELECT name FROM master_options WHERE kind = ? AND is_active = 1 ORDER BY name', [$kind]) as $row) {
            $out[(string) $row['name']] = (string) $row['name'];
        }
        $current = $current === null ? '' : trim($current);
        if ($current !== '') {
            $known = false;
            foreach ($out as $name) {
                if (mb_strtolower($name) === mb_strtolower($current)) {
                    $known = true;
                    break;
                }
            }
            if (!$known) {
                $out[$current] = $current;
            }
        }
        return $out;
    }

    /**
     * Semua pilihan satu jenis untuk halaman kelola, lengkap dengan jumlah pemakaiannya.
     * @return array<int,array{id:int,name:string,is_active:int,used:int,updated_at:string}>
     */
    public static function all(string $kind): array
    {
        $cfg = self::KINDS[$kind] ?? null;
        if ($cfg === null) {
            return [];
        }
        $rows = Database::select('SELECT id, name, is_active, updated_at FROM master_options WHERE kind = ? ORDER BY is_active DESC, name', [$kind]);
        $count = Database::pdo()->prepare($cfg['usage']);
        foreach ($rows as &$row) {
            $count->execute([$row['name']]);
            $row['used'] = (int) $count->fetchColumn();
        }
        unset($row);
        return $rows;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        return Database::select('SELECT id, kind, name, is_active, updated_at FROM master_options WHERE id = ?', [$id])[0] ?? null;
    }

    // ------------------------------------------------------------------ perintah

    /**
     * Tambah pilihan. Bila nama yang sama (huruf besar/kecil diabaikan) sudah ada, pilihan itu dipakai lagi (dan diaktifkan
     * bila sebelumnya nonaktif) alih-alih membuat kembar: dua kali menekan "Tambah" tidak merusak apa-apa.
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @param bool $enforcePermission true untuk tambah cepat dari formulir (izin jenisnya diperiksa di sini juga)
     * @return array{id:int,name:string,created:bool}
     */
    public static function add(Request $request, array $actor, string $kind, string $name, bool $enforcePermission = false): array
    {
        [$error, $name] = self::parseName($kind, $name);
        if ($error !== null) {
            throw RuleViolation::field('name', $error);
        }
        if ($enforcePermission && !Gate::allows($actor, self::KINDS[$kind]['can'])) {
            throw RuleViolation::field('name', 'Akun Anda tidak berhak menambah ' . self::KINDS[$kind]['short'] . '.');
        }

        return Database::transaction(static function (\PDO $pdo) use ($request, $actor, $kind, $name): array {
            $stmt = $pdo->prepare('SELECT id, name, is_active FROM master_options WHERE kind = ? AND name = ? FOR UPDATE');
            $stmt->execute([$kind, $name]);
            $row = $stmt->fetch();
            if ($row !== false) {
                if ((int) $row['is_active'] === 0) {
                    $pdo->prepare('UPDATE master_options SET is_active = 1 WHERE id = ?')->execute([$row['id']]);
                    AuditLog::record($request, $actor, 'OPTION_UPDATED', 'option', (int) $row['id'], $kind . ': ' . $row['name'], ['is_active' => 0], ['is_active' => 1], $pdo);
                }
                return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'created' => false];
            }
            $pdo->prepare('INSERT INTO master_options (kind, name) VALUES (?, ?)')->execute([$kind, $name]);
            $id = (int) $pdo->lastInsertId();
            AuditLog::record($request, $actor, 'OPTION_CREATED', 'option', $id, $kind . ': ' . $name, null, ['kind' => $kind, 'name' => $name], $pdo);
            return ['id' => $id, 'name' => $name, 'created' => true];
        });
    }

    /**
     * Ganti nama pilihan. Hanya untuk pilihan yang belum dipakai data apa pun.
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     */
    public static function rename(Request $request, array $actor, int $id, string $name): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $name): void {
            $row = self::lock($pdo, $id);
            [$error, $name] = self::parseName((string) $row['kind'], $name);
            if ($error !== null) {
                throw RuleViolation::field('name', $error);
            }
            if ($name === $row['name']) {
                return;
            }
            if (self::used($pdo, $row) > 0) {
                throw RuleViolation::field('name', '"' . $row['name'] . '" sudah dipakai data lain, jadi namanya tidak bisa diganti. Nonaktifkan lalu buat pilihan baru.');
            }
            $dup = $pdo->prepare('SELECT 1 FROM master_options WHERE kind = ? AND name = ? AND id <> ?');
            $dup->execute([$row['kind'], $name, $id]);
            if ($dup->fetchColumn() !== false) {
                throw RuleViolation::field('name', 'Sudah ada pilihan dengan nama ini.');
            }
            $pdo->prepare('UPDATE master_options SET name = ? WHERE id = ?')->execute([$name, $id]);
            AuditLog::record($request, $actor, 'OPTION_UPDATED', 'option', $id, $row['kind'] . ': ' . $name, ['name' => $row['name']], ['name' => $name], $pdo);
        });
    }

    /** @param array{id:int,username:string,roles:array<int,string>} $actor */
    public static function setActive(Request $request, array $actor, int $id, bool $active): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $active): void {
            $row = self::lock($pdo, $id);
            if ((int) $row['is_active'] === (int) $active) {
                return;
            }
            $pdo->prepare('UPDATE master_options SET is_active = ? WHERE id = ?')->execute([(int) $active, $id]);
            AuditLog::record($request, $actor, 'OPTION_UPDATED', 'option', $id, $row['kind'] . ': ' . $row['name'], ['is_active' => (int) $row['is_active']], ['is_active' => (int) $active], $pdo);
        });
    }

    /**
     * Hapus pilihan yang belum dipakai. Yang sudah dipakai cukup dinonaktifkan.
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     */
    public static function delete(Request $request, array $actor, int $id): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id): void {
            $row = self::lock($pdo, $id);
            if (self::used($pdo, $row) > 0) {
                throw RuleViolation::field('_form', '"' . $row['name'] . '" sudah dipakai data lain, jadi tidak bisa dihapus. Nonaktifkan saja.');
            }
            $pdo->prepare('DELETE FROM master_options WHERE id = ?')->execute([$id]);
            AuditLog::record($request, $actor, 'OPTION_DELETED', 'option', $id, $row['kind'] . ': ' . $row['name'], ['kind' => $row['kind'], 'name' => $row['name']], null, $pdo);
        });
    }

    // ------------------------------------------------------------------ internal

    /** @return array<string,mixed> */
    private static function lock(\PDO $pdo, int $id): array
    {
        $stmt = $pdo->prepare('SELECT id, kind, name, is_active FROM master_options WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw RuleViolation::field('_form', 'Pilihan tidak ditemukan.');
        }
        return $row;
    }

    /** @param array<string,mixed> $row */
    private static function used(\PDO $pdo, array $row): int
    {
        $stmt = $pdo->prepare(self::KINDS[(string) $row['kind']]['usage']);
        $stmt->execute([$row['name']]);
        return (int) $stmt->fetchColumn();
    }
}
