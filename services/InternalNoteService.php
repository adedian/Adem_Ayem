<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;
use App\Core\Validator;

/**
 * Catatan Internal: catatan kerja KHUSUS Superadmin (izin internal_note.manage, hanya peran HEAD). Terpisah dari Pusat Informasi:
 * tidak ada penerima, tidak tampil di dashboard, notifikasi, atau API peran lain. Izin dicek di route DAN di setiap metode tulis di sini
 * (pertahanan berlapis); peran lain mendapat 404/403, bukan datanya. Penghapusan hanya menandai deleted_at.
 */
final class InternalNoteService
{
    public const PERMISSION = 'internal_note.manage';

    /**
     * @param array<string,mixed> $in
     * @return array{0:array<string,string>,1:array{title:string,body:string}}
     */
    public static function parse(array $in): array
    {
        $title = clean_text($in['title'] ?? '');
        $body  = is_scalar($in['body'] ?? null) ? trim(str_replace("\r\n", "\n", (string) $in['body'])) : '';
        $errors = Validator::validate(['title' => $title], ['title' => 'required|max:150'], ['title' => 'Judul']);
        if ($body === '') {
            $errors['body'] = 'Isi catatan wajib diisi.';
        } elseif (mb_strlen($body) > 5000) {
            $errors['body'] = 'Isi catatan maksimal 5000 karakter.';
        }
        return [$errors, ['title' => $title, 'body' => $body]];
    }

    /** @param array<string,mixed>|null $user */
    public static function allowed(?array $user): bool
    {
        return $user !== null && Gate::allows($user, self::PERMISSION);
    }

    /**
     * @param array<string,mixed>|null $user
     * @return array{rows:array<int,array<string,mixed>>,pager:array<string,int>}
     */
    public static function listFor(?array $user, int $page, string $q = ''): array
    {
        if (!self::allowed($user)) {
            return ['rows' => [], 'pager' => Pagination::make(0, 1, 12)];
        }
        $where  = ['n.deleted_at IS NULL'];
        $params = [];
        if ($q !== '') {
            $where[]  = "(n.title LIKE ? ESCAPE '\\\\' OR n.body LIKE ? ESCAPE '\\\\')";
            $like     = '%' . Pagination::likeEscape($q) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $from  = 'FROM internal_notes n JOIN users u ON u.id = n.created_by WHERE ' . implode(' AND ', $where);
        $total = (int) Database::select("SELECT COUNT(*) AS n {$from}", $params)[0]['n'];
        $pager = Pagination::make($total, $page, 12);
        $rows  = Database::select(
            "SELECT n.id, n.title, n.body, n.created_at, n.updated_at, u.name AS author {$from} ORDER BY n.created_at DESC, n.id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}",
            $params
        );
        return ['rows' => $rows, 'pager' => $pager];
    }

    /** @param array<string,mixed>|null $user @return array<string,mixed>|null null bila bukan Superadmin atau tidak ada */
    public static function find(?array $user, int $id): ?array
    {
        if (!self::allowed($user)) {
            return null;
        }
        return Database::select(
            'SELECT n.*, u.name AS author FROM internal_notes n JOIN users u ON u.id = n.created_by WHERE n.id = ? AND n.deleted_at IS NULL',
            [$id]
        )[0] ?? null;
    }

    /** @param array{id:int,username:string,roles:array<int,string>} $actor @param array{title:string,body:string} $data */
    public static function create(Request $request, array $actor, array $data): int
    {
        self::assertAllowed($actor);
        return (int) Database::transaction(static function (\PDO $pdo) use ($request, $actor, $data): int {
            $pdo->prepare('INSERT INTO internal_notes (title, body, created_by) VALUES (?, ?, ?)')->execute([$data['title'], $data['body'], $actor['id']]);
            $id = (int) $pdo->lastInsertId();
            AuditLog::record($request, $actor, 'INTERNAL_NOTE_CREATED', 'internal_note', $id, mb_substr($data['title'], 0, 30), null, ['title' => $data['title']], $pdo);
            return $id;
        });
    }

    /** @param array{id:int,username:string,roles:array<int,string>} $actor @param array{title:string,body:string} $data */
    public static function update(Request $request, array $actor, int $id, array $data, string $version): void
    {
        self::assertAllowed($actor);
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $data, $version): void {
            $stmt = $pdo->prepare('SELECT * FROM internal_notes WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row === false) {
                throw RuleViolation::field('_form', 'Catatan tidak ditemukan.');
            }
            if ((string) $row['updated_at'] !== $version) {
                throw RuleViolation::field('_form', 'Catatan ini baru saja diubah. Muat ulang halaman lalu ulangi.');
            }
            $pdo->prepare('UPDATE internal_notes SET title = ?, body = ?, updated_by = ? WHERE id = ?')->execute([$data['title'], $data['body'], $actor['id'], $id]);
            AuditLog::record($request, $actor, 'INTERNAL_NOTE_UPDATED', 'internal_note', $id, mb_substr($data['title'], 0, 30), ['title' => $row['title']], ['title' => $data['title']], $pdo);
        });
    }

    /** @param array{id:int,username:string,roles:array<int,string>} $actor */
    public static function delete(Request $request, array $actor, int $id): void
    {
        self::assertAllowed($actor);
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id): void {
            $stmt = $pdo->prepare('SELECT * FROM internal_notes WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row === false) {
                throw RuleViolation::field('_form', 'Catatan tidak ditemukan.');
            }
            $pdo->prepare('UPDATE internal_notes SET deleted_at = NOW(), updated_by = ? WHERE id = ?')->execute([$actor['id'], $id]);
            AuditLog::record($request, $actor, 'INTERNAL_NOTE_DELETED', 'internal_note', $id, mb_substr((string) $row['title'], 0, 30), ['title' => $row['title']], ['deleted' => true], $pdo);
        });
    }

    /** @param array<string,mixed> $actor */
    private static function assertAllowed(array $actor): void
    {
        if (!self::allowed($actor)) {
            throw RuleViolation::field('_form', 'Catatan Internal hanya untuk Superadmin.');
        }
    }
}
