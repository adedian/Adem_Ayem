<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;

/**
 * Master Kode: kode anggota, kode regu, dan kode ketua regu yang bisa diatur sendiri.
 *
 * Kode tersimpan SATU kali di master (members.member_no, team_leaders.team_code, team_leaders.leader_code) dan semua halaman,
 * laporan, dan cetak membacanya dari sana lewat relasi, jadi mengubah kode di sini otomatis tampil di seluruh data tanpa
 * menyalin ulang. Kode harus unik per jenis. Mengubah kode tidak mengubah id/relasi, jadi tidak ada transaksi yang bergeser.
 */
final class CodeService
{
    /** jenis => tabel, kolom kode, izin, teks. */
    public const KINDS = [
        'anggota' => ['table' => 'members',      'col' => 'member_no',   'perm' => 'member.manage',      'label' => 'Kode Anggota',      'short' => 'anggota',     'hint' => 'Kode unik tiap anggota (mis. AGT-001). Tampil di data anggota, transaksi, laporan, dan cetak.'],
        'regu'    => ['table' => 'team_leaders', 'col' => 'team_code',   'perm' => 'team_leader.manage', 'label' => 'Kode Regu',         'short' => 'regu',        'hint' => 'Kode unik tiap regu (mis. RG-01).'],
        'ketua'   => ['table' => 'team_leaders', 'col' => 'leader_code', 'perm' => 'team_leader.manage', 'label' => 'Kode Ketua Regu',   'short' => 'ketua regu',  'hint' => 'Kode unik tiap ketua regu (mis. KR-01).'],
    ];

    public const MAX_LEN = 12;

    /** Jenis yang boleh dikelola pengguna ini. @param array<string,mixed>|null $user @return array<string,array<string,string>> */
    public static function allowedKinds(?array $user): array
    {
        return array_filter(self::KINDS, static fn (array $k): bool => Gate::allows($user, $k['perm']));
    }

    /** @return array{0:?string,1:string} [galat|null, kode bersih (huruf besar)] */
    public static function parse(mixed $raw): array
    {
        $code = strtoupper(trim(is_scalar($raw) ? (string) $raw : ''));
        if ($code === '') {
            return ['Kode wajib diisi.', ''];
        }
        if (strlen($code) > self::MAX_LEN) {
            return ['Kode paling banyak ' . self::MAX_LEN . ' karakter.', $code];
        }
        if (preg_match('/^[A-Z0-9][A-Z0-9._\/-]*$/', $code) !== 1) {
            return ['Kode hanya boleh huruf, angka, titik, garis miring, atau tanda hubung (tanpa spasi).', $code];
        }
        return [null, $code];
    }

    /**
     * Daftar untuk halaman Master Kode.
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
     * Simpan satu kode. Unik per jenis (anggota yang sudah dihapus tetap menahan kodenya karena kunci unik berlaku untuk semua baris).
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     */
    public static function save(Request $request, array $actor, string $kind, int $id, mixed $raw): void
    {
        $cfg = self::KINDS[$kind] ?? throw RuleViolation::field('_form', 'Jenis kode tidak dikenal.');
        [$error, $code] = self::parse($raw);
        if ($error !== null) {
            throw RuleViolation::field('code', $error);
        }
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $kind, $cfg, $id, $code): void {
            $stmt = $pdo->prepare("SELECT * FROM {$cfg['table']} WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row === false || ($kind === 'anggota' && $row['deleted_at'] !== null)) {
                throw RuleViolation::field('_form', 'Data tidak ditemukan.');
            }
            $old = (string) ($row[$cfg['col']] ?? '');
            if ($old === $code) {
                return;
            }
            $stmt = $pdo->prepare("SELECT 1 FROM {$cfg['table']} WHERE {$cfg['col']} = ? AND id <> ? LIMIT 1");
            $stmt->execute([$code, $id]);
            if ($stmt->fetchColumn() !== false) {
                throw RuleViolation::field('code', "Kode {$code} sudah dipakai {$cfg['short']} lain. Pilih kode yang berbeda.");
            }
            $pdo->prepare("UPDATE {$cfg['table']} SET {$cfg['col']} = ? WHERE id = ?")->execute([$code, $id]);
            $action = $kind === 'anggota' ? 'MEMBER_UPDATED' : 'TEAM_UPDATED';
            $entity = $kind === 'anggota' ? 'member' : 'team';
            AuditLog::record($request, $actor, $action, $entity, $id, $kind === 'anggota' ? $old : (string) $row['name'], [$cfg['col'] => $old], [$cfg['col'] => $code], $pdo);
        });
    }

    /** Kode awal regu baru (dalam transaksi pembuatnya): RG-nn / KR-nn, dengan akhiran bila kebetulan sudah dipakai. */
    public static function assignTeamDefaults(\PDO $pdo, int $teamId): void
    {
        foreach (['team_code' => 'RG', 'leader_code' => 'KR'] as $col => $prefix) {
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
