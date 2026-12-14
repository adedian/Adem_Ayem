<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;

/**
 * Pengingat jatuh tempo pinjaman untuk SUPERADMIN (izin due.notify): cicilan yang sudah lewat jatuh tempo dan yang akan
 * jatuh tempo dalam WINDOW_DAYS hari. HANYA MEMBACA dari transaksi sebenarnya (view v_installment_status + v_loan_balances),
 * jadi tidak ada data cadangan yang bisa basi: cicilan yang sudah lunas otomatis hilang, pembayaran sebagian menyisakan sisanya,
 * pinjaman yang dibalik atau dihapus tidak muncul. Satu baris per PINJAMAN (tidak ganda walau beberapa cicilannya menunggak).
 * Pembayaran yang masih menunggu validasi belum mengurangi (sama dengan definisi tunggakan), tetapi ditampilkan sebagai keterangan.
 * Peran lain mendapat larik kosong dari layanan ini, bukan hanya disembunyikan di tampilan.
 */
final class DueNotificationService
{
    /** Cicilan yang jatuh tempo dalam sekian hari ke depan dianggap "mendekati jatuh tempo". */
    public const WINDOW_DAYS = 7;

    /**
     * @param array<string,mixed>|null $user
     * @return array{late:array<int,array<string,mixed>>,soon:array<int,array<string,mixed>>,late_amount:int,soon_amount:int,window:int}
     */
    public static function forUser(?array $user): array
    {
        $empty = ['late' => [], 'soon' => [], 'late_amount' => 0, 'soon_amount' => 0, 'window' => self::WINDOW_DAYS];
        if ($user === null || !Gate::allows($user, 'due.notify')) {
            return $empty;
        }
        $rows = Database::select(
            "SELECT b.loan_id, b.loan_no, b.transaction_id AS loan_trx_id, m.id AS member_id, m.member_no, m.name AS member_name,
                    COALESCE(tl.name, '-') AS team_name, lm.name AS leader_name,
                    MIN(s.due_date) AS due_date, COUNT(*) AS installments,
                    SUM(s.remaining_amount) AS amount, SUM(s.paid_amount) AS paid,
                    DATEDIFF(MIN(s.due_date), CURDATE()) AS days_to_due,
                    (SELECT COALESCE(SUM(ip.amount), 0) FROM installment_payments ip
                       JOIN loan_installments li2 ON li2.id = ip.installment_id AND li2.loan_id = b.loan_id
                       JOIN transactions pt ON pt.id = ip.transaction_id AND pt.status = 'MENUNGGU_VALIDASI' AND pt.deleted_at IS NULL AND pt.reverses_id IS NULL) AS pending
             FROM v_installment_status s
             JOIN v_loan_balances b ON b.loan_id = s.loan_id
             JOIN members m ON m.id = b.member_id AND m.deleted_at IS NULL
             LEFT JOIN member_team_assignments a ON a.member_id = m.id AND a.valid_to IS NULL
             LEFT JOIN team_leaders tl ON tl.id = a.team_id
             LEFT JOIN members lm ON lm.id = tl.leader_member_id
             WHERE s.remaining_amount > 0 AND s.due_date <= DATE_ADD(CURDATE(), INTERVAL " . self::WINDOW_DAYS . " DAY)
             GROUP BY b.loan_id, b.loan_no, b.transaction_id, m.id, m.member_no, m.name, tl.name, lm.name
             ORDER BY days_to_due ASC, m.name, b.loan_id"
        );
        $out = $empty;
        foreach ($rows as $r) {
            $days = (int) $r['days_to_due'];
            $item = [
                'loan_id' => (int) $r['loan_id'], 'loan_no' => (string) $r['loan_no'], 'loan_trx_id' => (int) $r['loan_trx_id'],
                'member_id' => (int) $r['member_id'], 'member_no' => (string) $r['member_no'], 'member_name' => (string) $r['member_name'],
                'team_name' => (string) $r['team_name'], 'leader_name' => $r['leader_name'] === null ? null : (string) $r['leader_name'],
                'due_date' => (string) $r['due_date'], 'installments' => (int) $r['installments'], 'amount' => (int) $r['amount'],
                'days' => $days, 'pending' => (int) $r['pending'],
                'payment_status' => (int) $r['paid'] > 0 ? 'Dibayar sebagian' : 'Belum dibayar',
            ];
            if ($days < 0) {
                $out['late'][]      = $item;
                $out['late_amount'] += $item['amount'];
            } else {
                $out['soon'][]      = $item;
                $out['soon_amount'] += $item['amount'];
            }
        }
        return $out;
    }

    /** Teks status jatuh tempo untuk satu baris. @param array<string,mixed> $item */
    public static function dueText(array $item): string
    {
        $d = (int) $item['days'];
        return $d < 0 ? 'Terlambat ' . (-$d) . ' hari' : ($d === 0 ? 'Jatuh tempo hari ini' : $d . ' hari lagi');
    }
}
