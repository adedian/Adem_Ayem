<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;

/**
 * Pusat Informasi: pengumuman dengan sasaran terbatas.
 *
 * Sasaran (target_type): SEMUA pengguna | KETUA (ketua regu tertentu) | REGU (ketua DAN anggota regu tertentu) | ANGGOTA (anggota tertentu).
 * Siapa melihat apa dihitung di SQL (visibleCondition), bukan di tampilan, sehingga daftar maupun halaman rincian tidak bisa
 * membocorkan pengumuman regu lain: yang tidak berhak mendapat 404 yang sama dengan pengumuman yang tidak ada.
 *
 *   Superadmin (announcement.manage.all): melihat dan mengelola semuanya, sasaran apa pun.
 *   Admin/Ketua Regu (announcement.manage.team): membuat pengumuman hanya untuk regunya sendiri (REGU atau ANGGOTA regunya);
 *                       hanya boleh mengubah/menghapus buatannya sendiri.
 *   Anggota: hanya membaca pengumuman yang TERBIT dan ditujukan kepadanya (SEMUA, regunya, atau dirinya).
 * Draft hanya terlihat oleh pembuatnya dan Superadmin. Hapus = soft delete (deleted_at); audit mencatat semuanya.
 */
final class AnnouncementService
{
    public const MAX_TITLE = 150;
    public const MAX_BODY  = 5000;

    /** @var array<string,string> */
    public const TARGET_LABELS = [
        'SEMUA'   => 'Semua pengguna',
        'KETUA'   => 'Ketua regu tertentu',
        'REGU'    => 'Regu tertentu (ketua dan anggotanya)',
        'ANGGOTA' => 'Anggota tertentu',
    ];

    /** @param array<string,mixed>|null $user */
    public static function manageAll(?array $user): bool
    {
        return Gate::allows($user, 'announcement.manage.all');
    }

    /** Boleh membuat pengumuman: Superadmin, atau Admin yang memimpin regu aktif. @param array<string,mixed>|null $user */
    public static function canCreate(?array $user): bool
    {
        return self::manageAll($user) || (Gate::allows($user, 'announcement.manage.team') && ($user['team_id'] ?? null) !== null);
    }

    /** @param array<string,mixed>|null $user @param array<string,mixed> $row */
    public static function canEdit(?array $user, array $row): bool
    {
        if ($user === null) {
            return false;
        }
        return self::manageAll($user) || (self::canCreate($user) && (int) $row['created_by'] === (int) $user['id']);
    }

    /**
     * Kondisi SQL pengumuman yang boleh dilihat pengguna ini (alias tabel `a`). Pengumuman terhapus tidak pernah terlihat.
     * @param array<string,mixed>|null $user
     * @return array{0:string,1:array<int,int>}
     */
    public static function visibleCondition(?array $user): array
    {
        if ($user === null) {
            return ['1 = 0', []];
        }
        if (self::manageAll($user)) {
            return ['a.deleted_at IS NULL', []];
        }
        $member = (int) ($user['member_id'] ?? 0);
        $led    = (int) ($user['team_id'] ?? 0);
        $sql = "a.deleted_at IS NULL AND (
                    a.created_by = ?
                    OR (a.status = 'TERBIT' AND (
                        a.target_type = 'SEMUA'
                        OR (a.target_type = 'KETUA'   AND ? > 0 AND EXISTS (SELECT 1 FROM announcement_targets t WHERE t.announcement_id = a.id AND t.ref_id = ?))
                        OR (a.target_type = 'REGU'    AND EXISTS (SELECT 1 FROM announcement_targets t WHERE t.announcement_id = a.id AND (
                                (? > 0 AND t.ref_id = ?)
                                OR t.ref_id IN (SELECT mta.team_id FROM member_team_assignments mta WHERE mta.member_id = ? AND mta.valid_to IS NULL))))
                        OR (a.target_type = 'ANGGOTA' AND ? > 0 AND EXISTS (SELECT 1 FROM announcement_targets t WHERE t.announcement_id = a.id AND t.ref_id = ?))
                    ))
                )";
        return [$sql, [(int) $user['id'], $led, $led, $led, $led, $member, $member, $member]];
    }

    /**
     * @param array<string,mixed>|null $user
     * @return array{rows:array<int,array<string,mixed>>,pager:array<string,int>}
     */
    public static function listFor(?array $user, int $page, string $q = ''): array
    {
        [$cond, $params] = self::visibleCondition($user);
        $where = [$cond];
        if ($q !== '') {
            $where[]  = "(a.title LIKE ? ESCAPE '\\\\' OR a.body LIKE ? ESCAPE '\\\\')";
            $like     = '%' . Pagination::likeEscape($q) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $from  = 'FROM announcements a JOIN users u ON u.id = a.created_by WHERE ' . implode(' AND ', $where);
        $total = (int) Database::select("SELECT COUNT(*) AS n {$from}", $params)[0]['n'];
        $pager = Pagination::make($total, $page, 12);
        $rows  = Database::select(
            "SELECT a.id, a.title, a.body, a.status, a.target_type, a.created_by, a.published_at, a.created_at, a.updated_at, u.name AS author
             {$from} ORDER BY COALESCE(a.published_at, a.created_at) DESC, a.id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}",
            $params
        );
        return ['rows' => $rows, 'pager' => $pager];
    }

    /** Pengumuman terbaru untuk kartu dashboard (hanya yang TERBIT dan terlihat). @param array<string,mixed>|null $user @return array<int,array<string,mixed>> */
    public static function latestFor(?array $user, int $limit = 3): array
    {
        [$cond, $params] = self::visibleCondition($user);
        $limit = max(1, min(10, $limit));
        return Database::select(
            "SELECT a.id, a.title, a.body, a.published_at, u.name AS author
             FROM announcements a JOIN users u ON u.id = a.created_by
             WHERE {$cond} AND a.status = 'TERBIT' ORDER BY a.published_at DESC, a.id DESC LIMIT {$limit}",
            $params
        );
    }

    /** Satu pengumuman bila terlihat oleh pengguna ini, kalau tidak null (= 404). @param array<string,mixed>|null $user @return array<string,mixed>|null */
    public static function findVisible(?array $user, int $id): ?array
    {
        [$cond, $params] = self::visibleCondition($user);
        $rows = Database::select(
            "SELECT a.*, u.name AS author FROM announcements a JOIN users u ON u.id = a.created_by WHERE a.id = ? AND {$cond}",
            array_merge([$id], $params)
        );
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $row['target_ids']    = array_map('intval', array_column(Database::select('SELECT ref_id FROM announcement_targets WHERE announcement_id = ?', [$id]), 'ref_id'));
        $row['target_labels'] = self::targetLabels((string) $row['target_type'], $row['target_ids']);
        return $row;
    }

    /** @param array<int,int> $ids @return array<int,string> */
    public static function targetLabels(string $type, array $ids): array
    {
        if ($ids === [] || $type === 'SEMUA') {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = $type === 'ANGGOTA'
            ? "SELECT name FROM members WHERE id IN ({$in}) ORDER BY name"
            : "SELECT name FROM team_leaders WHERE id IN ({$in}) ORDER BY name";
        return array_column(Database::select($sql, $ids), 'name');
    }

    /** Pilihan regu yang boleh jadi sasaran pengguna ini. @param array<string,mixed> $user @return array<int,array{id:int,name:string}> */
    public static function teamChoices(array $user): array
    {
        if (self::manageAll($user)) {
            return Database::select('SELECT id, name FROM team_leaders WHERE is_active = 1 ORDER BY name');
        }
        return Database::select('SELECT id, name FROM team_leaders WHERE is_active = 1 AND id = ?', [(int) ($user['team_id'] ?? 0)]);
    }

    /** Pilihan anggota yang boleh jadi sasaran pengguna ini. @param array<string,mixed> $user @return array<int,array{id:int,name:string,member_no:string,team:?string}> */
    public static function memberChoices(array $user): array
    {
        $sql = "SELECT m.id, m.name, m.member_no, tl.name AS team
                FROM members m
                LEFT JOIN member_team_assignments a ON a.member_id = m.id AND a.valid_to IS NULL
                LEFT JOIN team_leaders tl ON tl.id = a.team_id
                WHERE m.status = 'AKTIF' AND m.deleted_at IS NULL";
        $params = [];
        if (!self::manageAll($user)) {
            $sql     .= ' AND a.team_id = ?';
            $params[] = (int) ($user['team_id'] ?? 0);
        }
        return Database::select($sql . ' ORDER BY tl.name, m.name', $params);
    }

    /**
     * @param array<string,mixed> $in
     * @return array{0:array<string,string>,1:array<string,mixed>}
     */
    public static function parse(array $in): array
    {
        $title  = clean_text($in['title'] ?? '');
        $body   = trim(str_replace("\r\n", "\n", (string) (is_scalar($in['body'] ?? null) ? $in['body'] : '')));
        $body   = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '';
        $type   = (string) ($in['target_type'] ?? 'SEMUA');
        $status = ($in['status'] ?? 'DRAFT') === 'TERBIT' ? 'TERBIT' : 'DRAFT';
        $ids    = [];
        foreach ((array) ($in['target_ids'] ?? []) as $v) {
            if (is_scalar($v) && (int) $v > 0) {
                $ids[(int) $v] = (int) $v;
            }
        }
        $errors = [];
        if ($title === '') {
            $errors['title'] = 'Judul wajib diisi.';
        } elseif (mb_strlen($title) > self::MAX_TITLE) {
            $errors['title'] = 'Judul maksimal ' . self::MAX_TITLE . ' karakter.';
        }
        if ($body === '') {
            $errors['body'] = 'Isi pengumuman wajib diisi.';
        } elseif (mb_strlen($body) > self::MAX_BODY) {
            $errors['body'] = 'Isi maksimal ' . self::MAX_BODY . ' karakter.';
        }
        if (!isset(self::TARGET_LABELS[$type])) {
            $errors['target_type'] = 'Sasaran tidak dikenal.';
            $type = 'SEMUA';
        }
        return [$errors, ['title' => $title, 'body' => $body, 'target_type' => $type, 'status' => $status, 'target_ids' => array_values($ids)]];
    }

    /** Periksa sasaran sesuai wewenang pembuat dan keberadaan regu/anggotanya. @param array<string,mixed> $data @param array<string,mixed> $actor */
    private static function assertTargets(\PDO $pdo, array $actor, array $data): void
    {
        $type = (string) $data['target_type'];
        $ids  = $data['target_ids'];
        if ($type === 'SEMUA') {
            if (!self::manageAll($actor)) {
                throw RuleViolation::field('target_type', 'Anda hanya boleh mengirim pengumuman ke regu atau anggota regu Anda sendiri.');
            }
            return;
        }
        if ($ids === []) {
            throw RuleViolation::field('target_ids', $type === 'ANGGOTA' ? 'Pilih minimal satu anggota.' : 'Pilih minimal satu regu.');
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        if ($type === 'ANGGOTA') {
            $stmt = $pdo->prepare("SELECT m.id, a.team_id FROM members m LEFT JOIN member_team_assignments a ON a.member_id = m.id AND a.valid_to IS NULL
                                   WHERE m.id IN ({$in}) AND m.deleted_at IS NULL");
            $stmt->execute($ids);
            $found = $stmt->fetchAll();
            if (count($found) !== count($ids)) {
                throw RuleViolation::field('target_ids', 'Ada anggota yang tidak ditemukan.');
            }
            if (!self::manageAll($actor)) {
                foreach ($found as $f) {
                    if ((int) ($f['team_id'] ?? 0) !== (int) ($actor['team_id'] ?? -1)) {
                        throw RuleViolation::field('target_ids', 'Anda hanya boleh memilih anggota regu Anda sendiri.');
                    }
                }
            }
            return;
        }
        // KETUA atau REGU: id regu
        if (!self::manageAll($actor)) {
            if ($type === 'KETUA' || $ids !== [(int) ($actor['team_id'] ?? -1)]) {
                throw RuleViolation::field('target_ids', 'Anda hanya boleh memilih regu Anda sendiri.');
            }
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM team_leaders WHERE id IN ({$in})");
        $stmt->execute($ids);
        if ((int) $stmt->fetchColumn() !== count($ids)) {
            throw RuleViolation::field('target_ids', 'Ada regu yang tidak ditemukan.');
        }
    }

    /** @param array<int,int> $ids */
    private static function writeTargets(\PDO $pdo, int $id, string $type, array $ids): void
    {
        $pdo->prepare('DELETE FROM announcement_targets WHERE announcement_id = ?')->execute([$id]);
        if ($type === 'SEMUA') {
            return;
        }
        $ins = $pdo->prepare('INSERT INTO announcement_targets (announcement_id, ref_id) VALUES (?, ?)');
        foreach ($ids as $ref) {
            $ins->execute([$id, $ref]);
        }
    }

    /** @param array<string,mixed> $data @param array<string,mixed> $actor */
    public static function create(Request $request, array $actor, array $data): int
    {
        if (!self::canCreate($actor)) {
            throw RuleViolation::field('_form', 'Akun Anda tidak berhak membuat pengumuman.');
        }
        return (int) Database::transaction(static function (\PDO $pdo) use ($request, $actor, $data): int {
            self::assertTargets($pdo, $actor, $data);
            $pdo->prepare('INSERT INTO announcements (title, body, status, target_type, created_by, published_at) VALUES (?,?,?,?,?,?)')
                ->execute([$data['title'], $data['body'], $data['status'], $data['target_type'], $actor['id'], $data['status'] === 'TERBIT' ? date('Y-m-d H:i:s') : null]);
            $id = (int) $pdo->lastInsertId();
            self::writeTargets($pdo, $id, $data['target_type'], $data['target_ids']);
            AuditLog::record($request, $actor, 'ANNOUNCEMENT_CREATED', 'announcement', $id, mb_substr($data['title'], 0, 30), null,
                ['status' => $data['status'], 'target_type' => $data['target_type'], 'targets' => $data['target_ids']], $pdo);
            return $id;
        });
    }

    /** @param array<string,mixed> $data @param array<string,mixed> $actor */
    public static function update(Request $request, array $actor, int $id, array $data, string $version): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $data, $version): void {
            $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            // Pesan sama untuk "tidak ada" dan "bukan milik Anda": tidak membocorkan keberadaannya.
            if ($row === false || !self::canEdit($actor, $row)) {
                throw RuleViolation::field('_form', 'Pengumuman tidak ditemukan.');
            }
            if ((string) $row['updated_at'] !== $version) {
                throw RuleViolation::field('_form', 'Pengumuman ini baru saja diubah. Muat ulang halaman lalu ulangi.');
            }
            self::assertTargets($pdo, $actor, $data);
            $publishedAt = $row['published_at'];
            if ($data['status'] === 'TERBIT' && $publishedAt === null) {
                $publishedAt = date('Y-m-d H:i:s');
            }
            $pdo->prepare('UPDATE announcements SET title = ?, body = ?, status = ?, target_type = ?, published_at = ? WHERE id = ?')
                ->execute([$data['title'], $data['body'], $data['status'], $data['target_type'], $publishedAt, $id]);
            self::writeTargets($pdo, $id, $data['target_type'], $data['target_ids']);
            AuditLog::record($request, $actor, 'ANNOUNCEMENT_UPDATED', 'announcement', $id, mb_substr($data['title'], 0, 30),
                ['title' => $row['title'], 'status' => $row['status'], 'target_type' => $row['target_type']],
                ['title' => $data['title'], 'status' => $data['status'], 'target_type' => $data['target_type'], 'targets' => $data['target_ids']], $pdo);
        });
    }

    /** @param array<string,mixed> $actor */
    public static function delete(Request $request, array $actor, int $id): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id): void {
            $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row === false || !self::canEdit($actor, $row)) {
                throw RuleViolation::field('_form', 'Pengumuman tidak ditemukan.');
            }
            $pdo->prepare('UPDATE announcements SET deleted_at = NOW() WHERE id = ?')->execute([$id]);
            AuditLog::record($request, $actor, 'ANNOUNCEMENT_DELETED', 'announcement', $id, mb_substr((string) $row['title'], 0, 30),
                ['status' => $row['status'], 'target_type' => $row['target_type']], ['deleted' => true], $pdo);
        });
    }
}
