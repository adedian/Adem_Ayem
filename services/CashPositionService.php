<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;
use App\Helpers\Money;

/**
 * Rincian "Kas tersedia" menjadi uang tunai dan uang di rekening. Diisi Superadmin (cash_position.manage), dibaca juga Bendahara
 * (cash_position.view); peran lain tidak mendapat angkanya. Ini catatan posisi uang, BUKAN transaksi: kas dan pembukuan tidak
 * berubah. Riwayatnya append-only (akun aplikasi hanya SELECT + INSERT); yang berlaku adalah baris terbaru.
 */
final class CashPositionService
{
    public const MANAGE = 'cash_position.manage';
    public const VIEW   = 'cash_position.view';

    private const SELECT = 'SELECT p.*, u.name AS author FROM cash_positions p JOIN users u ON u.id = p.created_by';

    /** @param array<string,mixed>|null $user */
    public static function canManage(?array $user): bool
    {
        return $user !== null && Gate::allows($user, self::MANAGE);
    }

    /** @param array<string,mixed>|null $user */
    public static function canView(?array $user): bool
    {
        return self::canManage($user) || ($user !== null && Gate::allows($user, self::VIEW));
    }

    /** Kas tersedia menurut pembukuan saat ini (angka yang sama dengan kartu dashboard). */
    public static function bookCash(?\PDO $pdo = null): int
    {
        return (int) ($pdo ?? Database::pdo())->query('SELECT kas_tersedia FROM v_global_summary')->fetchColumn();
    }

    /**
     * @param array<string,mixed> $in
     * @return array{0:array<string,string>,1:array{cash:int,bank:int,note:?string}}
     */
    public static function parse(array $in): array
    {
        $errors = [];
        $data   = ['cash' => 0, 'bank' => 0, 'note' => null];
        foreach (['cash' => 'Saldo tunai', 'bank' => 'Saldo rekening'] as $key => $label) {
            $raw    = is_scalar($in[$key] ?? null) ? trim((string) $in[$key]) : '';
            $amount = Money::parse($raw);
            if ($raw === '') {
                $errors[$key] = "{$label} wajib diisi (isi 0 bila kosong).";
            } elseif ($amount === null) {
                $errors[$key] = "{$label} harus berupa angka rupiah bulat.";
            } else {
                $data[$key] = $amount;
            }
        }
        $note = clean_text($in['note'] ?? '');
        if (mb_strlen($note) > 255) {
            $errors['note'] = 'Catatan maksimal 255 karakter.';
        }
        $data['note'] = $note === '' ? null : $note;
        return [$errors, $data];
    }

    /** @param array{id:int,username:string,roles:array<int,string>} $actor @param array{cash:int,bank:int,note:?string} $data */
    public static function save(Request $request, array $actor, array $data): int
    {
        if (!self::canManage($actor)) {
            throw RuleViolation::field('_form', 'Hanya Superadmin yang boleh mengisi saldo tunai dan rekening.');
        }
        return (int) Database::transaction(static function (\PDO $pdo) use ($request, $actor, $data): int {
            $book = self::bookCash($pdo);
            $pdo->prepare('INSERT INTO cash_positions (cash_amount, bank_amount, book_cash, note, created_by) VALUES (?, ?, ?, ?, ?)')
                ->execute([$data['cash'], $data['bank'], $book, $data['note'], $actor['id']]);
            $id = (int) $pdo->lastInsertId();
            AuditLog::record($request, $actor, 'CASH_POSITION_SAVED', 'cash_position', $id, null, null,
                ['tunai' => $data['cash'], 'rekening' => $data['bank'], 'kas_tersedia' => $book], $pdo);
            return $id;
        });
    }

    /**
     * Isian terbaru dibandingkan dengan pembukuan. row = null bila belum pernah diisi (atau pengguna tidak berhak).
     *   gap   = tunai + rekening - Kas tersedia saat diisi (0 = cocok)
     *   moved = Kas tersedia sekarang - Kas tersedia saat diisi (0 = rincian masih berlaku)
     *
     * @param array<string,mixed>|null $user
     * @return array{row:?array<string,mixed>,book:int,gap:int,moved:int}
     */
    public static function summary(?array $user, int $bookNow): array
    {
        $row = self::canView($user) ? (Database::select(self::SELECT . ' ORDER BY p.id DESC LIMIT 1')[0] ?? null) : null;
        return [
            'row'   => $row,
            'book'  => $bookNow,
            'gap'   => $row === null ? 0 : (int) $row['cash_amount'] + (int) $row['bank_amount'] - (int) $row['book_cash'],
            'moved' => $row === null ? 0 : $bookNow - (int) $row['book_cash'],
        ];
    }

    /**
     * @param array<string,mixed>|null $user
     * @return array{rows:array<int,array<string,mixed>>,pager:array<string,int>}
     */
    public static function history(?array $user, int $page): array
    {
        if (!self::canView($user)) {
            return ['rows' => [], 'pager' => Pagination::make(0, 1, 12)];
        }
        $total = (int) Database::select('SELECT COUNT(*) AS n FROM cash_positions')[0]['n'];
        $pager = Pagination::make($total, $page, 12);
        $rows  = Database::select(self::SELECT . " ORDER BY p.id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}");
        return ['rows' => $rows, 'pager' => $pager];
    }
}
