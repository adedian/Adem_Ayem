<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;

/**
 * Master Kode: kode anggota, kode regu, dan kode ketua regu.
 *
 * Setiap kode berbentuk KODE-DEPAN + "-" + NOMOR (mis. AGT-001, RG-02, KR-02). Yang bisa diatur HANYA kode depannya; nomor di belakang
 * tidak bisa diubah. Mengganti kode depan otomatis mengganti kode semua baris sejenis (nomor tetap), di satu transaksi.
 *
 * Kode tersimpan SATU kali di master (members.member_no, team_leaders.team_code, team_leaders.leader_code) dan semua halaman,
 * laporan, dan cetak membacanya dari sana lewat relasi, jadi tidak ada salinan yang perlu disusul. Kode depan yang berlaku disimpan di tabel
 * settings (kunci code_prefix_<jenis>) agar anggota/regu baru memakai kode depan yang sama. Mengubah kode tidak mengubah id/relasi,
 * jadi tidak ada transaksi yang bergeser.
 */
final class CodeService
{
    /** jenis => tabel, kolom kode, izin, teks, kode depan bawaan. */
    public const KINDS = [
        'anggota' => ['table' => 'members',      'col' => 'member_no',   'perm' => 'member.manage',      'label' => 'Kode Anggota',     'short' => 'anggota',    'default' => 'AGT', 'hint' => 'Kode tiap anggota, mis. AGT-001.'],
        'regu'    => ['table' => 'team_leaders', 'col' => 'team_code',   'perm' => 'team_leader.manage', 'label' => 'Kode Regu',        'short' => 'regu',       'default' => 'RG',  'hint' => 'Kode tiap regu, mis. RG-01.'],
        'ketua'   => ['table' => 'team_leaders', 'col' => 'leader_code', 'perm' => 'team_leader.manage', 'label' => 'Kode Ketua Regu',  'short' => 'ketua regu', 'default' => 'KR',  'hint' => 'Kode tiap ketua regu, mis. KR-01.'],
    ];

    public const MAX_LEN = 12;

    /** Jenis yang boleh dikelola pengguna ini. @param array<string,mixed>|null $user @return array<string,array<string,string>> */
    public static function allowedKinds(?array $user): array
    {
        return array_filter(self::KINDS, static fn (array $k): bool => Gate::allows($user, $k['perm']));
    }

    /** Pisahkan kode menjadi [kode depan, nomor]; null bila tidak berpola KODE-NOMOR. @return array{0:string,1:string}|null */
    public static function split(string $code): ?array
    {
        return preg_match('/^(.+)-(\d+)$/', $code, $m) === 1 ? [$m[1], $m[2]] : null;
    }

    /** Kode depan yang berlaku untuk jenis ini: pengaturan tersimpan, kalau belum ada diambil dari data, kalau kosong kode bawaan. */
    public static function prefix(string $kind): string
    {
        $cfg = self::KINDS[$kind];
        $row = Database::select('SELECT setting_value FROM settings WHERE setting_key = ?', ['code_prefix_' . $kind]);
        if ($row !== []) {
            return (string) $row[0]['setting_value'];
        }
        foreach (Database::select("SELECT {$cfg['col']} AS c FROM {$cfg['table']} WHERE {$cfg['col']} IS NOT NULL ORDER BY id LIMIT 20") as $r) {
            $p = self::split((string) $r['c']);
            if ($p !== null) {
                return $p[0];
            }
        }
        return $cfg['default'];
    }

    /** Panjang nomor terpanjang yang ada (menentukan panjang maksimum kode depan). */
    private static function longestNumber(string $kind): int
    {
        $cfg = self::KINDS[$kind];
        $max = 3;
        foreach (Database::select("SELECT {$cfg['col']} AS c FROM {$cfg['table']} WHERE {$cfg['col']} IS NOT NULL") as $r) {
            $p = self::split((string) $r['c']);
            if ($p !== null) {
                $max = max($max, strlen($p[1]));
            }
        }
        return $max;
    }

    /** Panjang maksimum kode depan agar seluruh kode muat dalam MAX_LEN. */
    public static function maxPrefixLen(string $kind): int
    {
        return max(1, self::MAX_LEN - 1 - self::longestNumber($kind));
    }

    /** @return array{0:?string,1:string} [galat|null, kode depan bersih (huruf besar)] */
    public static function parsePrefix(string $kind, mixed $raw): array
    {
        $p = strtoupper(trim(is_scalar($raw) ? (string) $raw : ''));
        $label = self::KINDS[$kind]['label'];
        if ($p === '') {
            return ["{$label}: kode depan wajib diisi.", ''];
        }
        $max = self::maxPrefixLen($kind);
        if (strlen($p) > $max) {
            return ["{$label}: kode depan paling banyak {$max} karakter (kode lengkap paling banyak " . self::MAX_LEN . ' karakter).', $p];
        }
        if (preg_match('/^[A-Z0-9][A-Z0-9._\/]*$/', $p) !== 1) {
            return ["{$label}: kode depan hanya boleh huruf, angka, titik, atau garis miring (tanpa spasi dan tanpa tanda hubung; tanda hubung dan nomor ditambahkan otomatis).", $p];
        }
        return [null, $p];
    }

    /**
     * Daftar (hanya baca) untuk halaman Master Kode.
     * @return array<int,array{id:int,code:string,name:string,extra:string,active:bool}>
     */
    public static function rows(string $kind, string $q = ''): array
    {
        $like = '%' . Pagination::likeEscape($q) . '%';
        if ($kind === 'anggota') {
            $sql = "SELECT m.id, m.member_no AS code, m.name, COALESCE(tl.name, '-') AS extra, (m.status = 'AKTIF') AS active
                    FROM members m
                    LEFT JOIN member_team_assignments a ON a.member_id = m.id AND a.valid_to IS NULL
                    LEFT JOIN team_leaders tl ON tl.id = a.team_id
                    WHERE m.deleted_at IS NULL" . ($q !== '' ? " AND (m.name LIKE ? ESCAPE '\\\\' OR m.member_no LIKE ? ESCAPE '\\\\')" : '') . ' ORDER BY m.member_no, m.id';
            $params = $q !== '' ? [$like, $like] : [];
        } else {
            $col    = self::KINDS[$kind]['col'];
            $sql    = "SELECT tl.id, tl.{$col} AS code, tl.name, COALESCE(lm.name, 'Belum ada ketua') AS extra, tl.is_active AS active
                       FROM team_leaders tl LEFT JOIN members lm ON lm.id = tl.leader_member_id
                       ORDER BY tl.is_active DESC, tl.name";
            $params = [];
        }
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'code' => (string) ($r['code'] ?? ''), 'name' => (string) $r['name'], 'extra' => (string) $r['extra'], 'active' => (int) $r['active'] === 1,
        ], Database::select($sql, $params));
    }

    /**
     * Ganti kode depan satu atau beberapa jenis sekaligus (semua atau tidak sama sekali). Nomor di belakang tidak berubah.
     * Kode yang tidak berpola KODE-NOMOR dibiarkan apa adanya. Kode lengkap harus unik (anggota yang sudah dihapus tetap menahan kodenya).
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @param array<string,mixed> $prefixes jenis => kode depan baru (hanya jenis yang boleh dikelola $actor yang diproses)
     * @return array<string,array{changed:int,skipped:int}> per jenis yang diproses
     */
    public static function changePrefixes(Request $request, array $actor, array $prefixes): array
    {
        $allowed = self::allowedKinds($actor);
        $clean   = [];
        $errors  = [];
        foreach ($prefixes as $kind => $raw) {
            if (!isset($allowed[$kind])) {
                continue;
            }
            [$err, $p] = self::parsePrefix((string) $kind, $raw);
            if ($err !== null) {
                $errors[(string) $kind] = $err;
            } else {
                $clean[(string) $kind] = $p;
            }
        }
        if ($errors !== []) {
            throw new RuleViolation($errors);
        }
        if ($clean === []) {
            throw RuleViolation::field('_form', 'Tidak ada kode yang boleh Anda ubah.');
        }

        return Database::transaction(static function (\PDO $pdo) use ($request, $actor, $clean): array {
            $result = [];
            foreach ($clean as $kind => $new) {
                $cfg  = self::KINDS[$kind];
                $rows = $pdo->query("SELECT * FROM {$cfg['table']} ORDER BY id FOR UPDATE")->fetchAll();
                $plan = [];
                $final = [];
                $skipped = 0;
                foreach ($rows as $r) {
                    $old = $r[$cfg['col']] === null ? null : (string) $r[$cfg['col']];
                    $sp  = $old === null ? [$new, sprintf('%02d', (int) $r['id'])] : self::split($old);   // regu lama tanpa kode: nomor dari id regu
                    if ($sp === null) {
                        $skipped++;
                        $final[(string) $old][] = (int) $r['id'];
                        continue;
                    }
                    $code = $new . '-' . $sp[1];
                    if (strlen($code) > self::MAX_LEN) {
                        throw RuleViolation::field($kind, "{$cfg['label']}: kode {$code} lebih dari " . self::MAX_LEN . ' karakter. Pakai kode depan yang lebih pendek.');
                    }
                    $final[$code][] = (int) $r['id'];
                    if ($code !== $old) {
                        $plan[] = ['row' => $r, 'old' => $old, 'new' => $code];
                    }
                }
                foreach ($final as $code => $ids) {
                    if (count($ids) > 1) {
                        throw RuleViolation::field($kind, "{$cfg['label']}: kode {$code} akan dipakai lebih dari satu {$cfg['short']}. Pilih kode depan yang berbeda.");
                    }
                }
                // Dua jenis berbagi tabel (regu dan ketua): ubah satu kolom per jenis, tiap baris cukup satu UPDATE.
                foreach ($plan as $p) {
                    $pdo->prepare("UPDATE {$cfg['table']} SET {$cfg['col']} = ? WHERE id = ?")->execute([$p['new'], $p['row']['id']]);
                    $action = $kind === 'anggota' ? 'MEMBER_UPDATED' : 'TEAM_UPDATED';
                    $entity = $kind === 'anggota' ? 'member' : 'team';
                    AuditLog::record($request, $actor, $action, $entity, (int) $p['row']['id'], $kind === 'anggota' ? (string) $p['new'] : (string) $p['row']['name'],
                        [$cfg['col'] => $p['old']], [$cfg['col'] => $p['new']], $pdo);
                }
                $pdo->prepare("INSERT INTO settings (setting_key, setting_value, value_type, description, updated_by) VALUES (?, ?, 'STRING', ?, ?)
                               ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)")
                    ->execute(['code_prefix_' . $kind, $new, 'Kode depan ' . $cfg['short'] . ' (Master Kode)', (int) $actor['id']]);
                $result[$kind] = ['changed' => count($plan), 'skipped' => $skipped];
            }
            return $result;
        });
    }

    /** Kode berikutnya untuk anggota/regu baru: kode depan yang berlaku + nomor, dengan akhiran bila kebetulan sudah dipakai. */
    public static function assignTeamDefaults(\PDO $pdo, int $teamId): void
    {
        foreach (['team_code' => 'regu', 'leader_code' => 'ketua'] as $col => $kind) {
            $st = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
            $st->execute(['code_prefix_' . $kind]);
            $prefix = $st->fetchColumn();
            $prefix = $prefix === false ? self::prefix($kind) : (string) $prefix;
            $base = sprintf('%s-%02d', $prefix, $teamId);
            $code = $base;
            for ($i = 2; $i < 50; $i++) {
                $stmt = $pdo->prepare("SELECT 1 FROM team_leaders WHERE {$col} = ? LIMIT 1");
                $stmt->execute([$code]);
                if ($stmt->fetchColumn() === false) {
                    break;
                }
                $code = $base . '-' . $i;
            }
            $pdo->prepare("UPDATE team_leaders SET {$col} = ? WHERE id = ? AND {$col} IS NULL")->execute([$code, $teamId]);
        }
    }
}
