<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Transaction;

/**
 * Catatan Pinjaman dan Simpanan: satu baris per transaksi simpanan, penarikan, pencairan pinjaman, dan angsuran.
 *
 * Catatan TIDAK dibuat lewat jalur terpisah: ia ditulis oleh aplikasi di dalam transaksi database yang SAMA dengan transaksinya
 * (dipanggil dari layanan pencatat dan TransactionFlow::move), sehingga keduanya tersimpan atau gagal bersama. Kunci unik
 * transaction_id membuat catatan tidak pernah ganda, berapa kali pun form dikirim ulang atau transaksi diproses lagi. Status
 * catatan selalu mengikuti status transaksinya (termasuk DIHAPUS), dan baris catatan tidak pernah dihapus (riwayat audit).
 * Catatan hanya cermin untuk dibaca; saldo tetap dihitung dari transaksi.
 */
final class NoteService
{
    /** Jenis transaksi yang dicatat. */
    public const TYPES = ['SIMPANAN', 'PENARIKAN', 'PENCAIRAN_PINJAMAN', 'ANGSURAN'];

    /** @var array<string,string> */
    public const TYPE_LABELS = [
        'SIMPANAN'           => 'Simpanan',
        'PENARIKAN'          => 'Penarikan',
        'PENCAIRAN_PINJAMAN' => 'Pinjaman',
        'ANGSURAN'           => 'Angsuran',
    ];

    /** @var array<string,string> */
    public const STATUS_LABELS = [
        'DRAFT'             => 'Draft',
        'MENUNGGU_VALIDASI' => 'Menunggu validasi',
        'DISETUJUI'         => 'Disetujui',
        'DITOLAK'           => 'Ditolak',
        'DIBATALKAN'        => 'Dibatalkan',
        'DIHAPUS'           => 'Dihapus',
    ];

    /**
     * Samakan catatan dengan keadaan terkini transaksi. Idempotent: aman dipanggil berkali-kali. WAJIB di dalam transaksi
     * database milik pemanggil. Transaksi yang bukan jenis tercatat (mis. BIAYA) atau tanpa anggota diabaikan.
     */
    public static function sync(\PDO $pdo, int $transactionId): void
    {
        $stmt = $pdo->prepare('SELECT id, type, trx_date, member_id, team_id, amount, status, reverses_id, description, deleted_at FROM transactions WHERE id = ?');
        $stmt->execute([$transactionId]);
        $t = $stmt->fetch();
        if ($t === false || !in_array($t['type'], self::TYPES, true) || $t['member_id'] === null) {
            return;
        }
        $pdo->prepare(
            'INSERT INTO ledger_notes (transaction_id, type, note_date, member_id, team_id, amount, is_reversal, status, description)
             VALUES (?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE type = VALUES(type), note_date = VALUES(note_date), member_id = VALUES(member_id), team_id = VALUES(team_id),
                                     amount = VALUES(amount), is_reversal = VALUES(is_reversal), status = VALUES(status), description = VALUES(description)'
        )->execute([
            $t['id'], $t['type'], $t['trx_date'], $t['member_id'], $t['team_id'], $t['amount'],
            $t['reverses_id'] === null ? 0 : 1, $t['deleted_at'] === null ? $t['status'] : 'DIHAPUS', $t['description'],
        ]);
    }

    /**
     * Daftar catatan dalam cakupan pengguna (Superadmin: semua; Ketua Regu: anggota regunya), dengan saringan dan halaman.
     *
     * @param array<string,mixed>|null $user
     * @param array{type?:string,status?:string,team?:int,member?:int,q?:string,from?:string,to?:string} $f
     * @return array{rows:array<int,array<string,mixed>>,pager:array<string,int>,totals:array<string,int>}
     */
    public static function search(?array $user, array $f, int $page, bool $all = false): array
    {
        [$scope, $params] = Scope::memberCondition($user, 'n.member_id', 'transaction');
        $where = ["({$scope})"];
        if (isset(self::TYPE_LABELS[$f['type'] ?? ''])) {
            $where[]  = 'n.type = ?';
            $params[] = $f['type'];
        }
        if (isset(self::STATUS_LABELS[$f['status'] ?? ''])) {
            $where[]  = 'n.status = ?';
            $params[] = $f['status'];
        }
        if ((int) ($f['team'] ?? 0) > 0) {
            $where[]  = 'n.team_id = ?';
            $params[] = (int) $f['team'];
        }
        if ((int) ($f['member'] ?? 0) > 0) {
            $where[]  = 'n.member_id = ?';
            $params[] = (int) $f['member'];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['from'] ?? '')) === 1) {
            $where[]  = 'n.note_date >= ?';
            $params[] = $f['from'];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['to'] ?? '')) === 1) {
            $where[]  = 'n.note_date <= ?';
            $params[] = $f['to'];
        }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $like     = '%' . Pagination::likeEscape($q) . '%';
            $where[]  = "(m.name LIKE ? ESCAPE '\\\\' OR m.member_no LIKE ? ESCAPE '\\\\' OR t.doc_no LIKE ? ESCAPE '\\\\')";
            array_push($params, $like, $like, $like);
        }
        $from = 'FROM ledger_notes n
                 JOIN transactions t ON t.id = n.transaction_id
                 JOIN members m ON m.id = n.member_id
                 LEFT JOIN team_leaders tl ON tl.id = n.team_id
                 LEFT JOIN members lm ON lm.id = tl.leader_member_id
                 WHERE ' . implode(' AND ', $where);

        $tot = Database::select(
            "SELECT COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN n.status = 'DISETUJUI' THEN IF(n.is_reversal = 1, -n.amount, n.amount) END), 0) AS approved
             {$from}",
            $params
        )[0];
        $pager = $all ? ['page' => 1, 'per_page' => max(1, (int) $tot['n']), 'total' => (int) $tot['n'], 'offset' => 0, 'pages' => 1] : Pagination::make((int) $tot['n'], $page);
        $limit = $all ? '' : " LIMIT {$pager['per_page']} OFFSET {$pager['offset']}";
        $rows  = Database::select(
            "SELECT n.id, n.transaction_id, n.type, n.note_date, n.amount, n.is_reversal, n.status, n.description,
                    t.doc_no, m.id AS member_id, m.member_no, m.name AS member_name, tl.name AS team_name, lm.name AS leader_name
             {$from} ORDER BY n.note_date DESC, n.id DESC{$limit}",
            $params
        );
        return ['rows' => $rows, 'pager' => $pager, 'totals' => ['n' => (int) $tot['n'], 'approved' => (int) $tot['approved']]];
    }

    /** Keterangan tampil: isi keterangan transaksi, atau kalimat otomatis dari jenis dan nomor dokumen. @param array<string,mixed> $row */
    public static function describe(array $row): string
    {
        $text = trim((string) ($row['description'] ?? ''));
        if ($text !== '') {
            return $text;
        }
        $label = self::TYPE_LABELS[(string) $row['type']] ?? (string) $row['type'];
        return ((int) ($row['is_reversal'] ?? 0) === 1 ? 'Koreksi ' : '') . $label . ' ' . (string) ($row['doc_no'] ?? '');
    }

    /** Selaraskan juga bila pembuat transaksi tidak lewat layanan (mis. impor): tambahkan catatan yang belum ada. Mengembalikan jumlah baru. */
    public static function backfill(\PDO $pdo): int
    {
        return (int) $pdo->exec(
            "INSERT IGNORE INTO ledger_notes (transaction_id, type, note_date, member_id, team_id, amount, is_reversal, status, description)
             SELECT t.id, t.type, t.trx_date, t.member_id, t.team_id, t.amount, IF(t.reverses_id IS NULL, 0, 1),
                    IF(t.deleted_at IS NULL, t.status, 'DIHAPUS'), t.description
             FROM transactions t
             WHERE t.type IN ('SIMPANAN','PENARIKAN','PENCAIRAN_PINJAMAN','ANGSURAN') AND t.member_id IS NOT NULL"
        );
    }

    /** @return array<string,string> */
    public static function typeLabels(): array
    {
        return self::TYPE_LABELS;
    }

    /** Dipakai tampilan: jenis transaksi untuk model Transaction. */
    public static function transactionTypeLabel(string $type): string
    {
        return Transaction::TYPE_LABELS[$type] ?? $type;
    }
}
