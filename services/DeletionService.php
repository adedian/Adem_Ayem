<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;
use App\Helpers\Money;

/**
 * Hapus transaksi (HANYA Superadmin, izin transaction.delete). Penghapusan adalah SOFT DELETE: baris transaksi tetap ada
 * (deleted_at terisi) sehingga nomor, riwayat validasi, dan audit tidak hilang, tetapi transaksi keluar dari semua saldo,
 * laporan, daftar, dan jadwal karena seluruh query keuangan menyaring `deleted_at IS NULL`.
 *
 * Aturan keselamatan (semua di SATU transaksi database; gagal satu = batal semua):
 *  1. Alasan wajib. Setiap transaksi yang terhapus dicatat di `transaction_deletions` (append-only, siapa/kapan/jenis/nominal/
 *     snapshot lengkap) dan di audit log. Baris itu harus ada lebih dulu, kalau tidak trigger database menolak soft delete.
 *  2. Transaksi asal yang punya pembalik ikut terhapus bersama pembaliknya (pengaruh netonya nol, jadi saldo tidak berubah).
 *  3. Pinjaman yang masih punya pembayaran hidup tidak bisa dihapus: hapus/balik pembayarannya dulu.
 *  4. Transaksi DISETUJUI di periode yang sudah ditutup tidak bisa dihapus (laporan periode itu sudah final).
 *  5. Setelah dihapus, keadaan keuangan dibandingkan dengan sebelumnya: bila muncul masalah integritas BARU (saldo tabungan
 *     negatif, selisih global, cicilan kelebihan bayar, dsb.) atau kas menjadi negatif, seluruh penghapusan dibatalkan.
 *  6. Menghapus pembalik yang sudah disetujui menghidupkan kembali transaksi asalnya; aturan 5 menjaga agar itu sah.
 */
final class DeletionService
{
    public const MAX_REASON = 200;

    /** @var array<string,string> */
    private const LIVE_PAYMENT_STATUS = ['DRAFT' => 'draft', 'MENUNGGU_VALIDASI' => 'menunggu validasi', 'DISETUJUI' => 'disetujui'];

    /**
     * Apa yang ditawarkan di halaman detail transaksi untuk pengguna ini.
     * @param array<string,mixed>|null $user
     * @param array<string,mixed> $trx baris dari Transaction::findScoped
     * @return array{can:bool,children:array<int,array<string,mixed>>,warning:?string}
     */
    public static function offer(?array $user, array $trx): array
    {
        $out = ['can' => false, 'children' => [], 'warning' => null];
        if ($user === null || !Gate::allows($user, 'transaction.delete')) {
            return $out;
        }
        $out['can']      = true;
        $out['children'] = Database::select(
            'SELECT id, doc_no, status FROM transactions WHERE reverses_id = ? AND deleted_at IS NULL ORDER BY id',
            [(int) $trx['id']]
        );
        if ($trx['status'] === 'DISETUJUI') {
            $out['warning'] = 'Transaksi ini sudah DISETUJUI dan memengaruhi saldo. Setelah dihapus, ia keluar dari saldo dan semua laporan. '
                . 'Bagi hasil atau pembayaran yang sudah dibuat dari data lama tidak dihitung ulang otomatis.';
        }
        return $out;
    }

    /**
     * Hapus transaksi (dan pembaliknya bila ada). Mengembalikan daftar nomor dokumen yang terhapus (yang dipilih paling depan).
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array<int,string>
     */
    public static function delete(Request $request, array $actor, int $id, string $reason): array
    {
        $reason = clean_text($reason);
        if ($reason === '') {
            throw RuleViolation::field('reason', 'Alasan penghapusan wajib diisi.');
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw RuleViolation::field('reason', 'Alasan penghapusan maksimal ' . self::MAX_REASON . ' karakter.');
        }

        return Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $reason): array {
            // Pemeriksaan izin di server, di dalam layanan (selain di rute): tidak bisa dilewati lewat manipulasi permintaan.
            if (!Gate::allows($actor, 'transaction.delete')) {
                throw RuleViolation::field('_form', 'Hanya Superadmin yang boleh menghapus transaksi.');
            }
            // Kunci kas: persetujuan transaksi lain dan penghapusan ini bergiliran (sama seperti ValidationService).
            $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'allow_negative_cash' FOR UPDATE")->fetchAll();

            $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $stmt->execute([$id]);
            $root = $stmt->fetch();
            if ($root === false) {
                throw RuleViolation::field('_form', 'Transaksi tidak ditemukan atau sudah dihapus.');
            }

            $set = [$root];
            if ($root['reverses_id'] === null) {
                $stmt = $pdo->prepare('SELECT * FROM transactions WHERE reverses_id = ? AND deleted_at IS NULL ORDER BY id FOR UPDATE');
                $stmt->execute([$id]);
                foreach ($stmt->fetchAll() as $child) {
                    $set[] = $child;
                }
            }

            foreach ($set as $trx) {
                self::assertDeletable($pdo, $trx);
            }

            $before = self::health($pdo);

            $deleted = [];
            foreach ($set as $trx) {
                self::softDelete($pdo, $request, $actor, $trx, (int) $root['id'], $reason, $set);
                $deleted[] = (string) $trx['doc_no'];
            }

            self::assertHealthy($pdo, $before);
            return $deleted;
        });
    }

    /**
     * Hapus SATU baris Riwayat Penghapusan (HANYA Superadmin). Yang dihapus hanya catatannya; transaksi yang dulu dihapus tetap
     * tersembunyi dari saldo dan laporan. Trigger database menolak DELETE pada tabel ini kecuali koneksi menyalakan penanda sesi
     * @purge_deletion_log, yang hanya dilakukan di sini setelah izin diperiksa. Isi baris yang dihapus disalin ke audit log.
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return string nomor dokumen transaksi yang catatan penghapusannya dihapus
     */
    public static function purgeLog(Request $request, array $actor, int $logId): string
    {
        return Database::transaction(static function (\PDO $pdo) use ($request, $actor, $logId): string {
            if (!Gate::allows($actor, 'transaction.delete')) {
                throw RuleViolation::field('_form', 'Hanya Superadmin yang boleh menghapus riwayat penghapusan.');
            }
            $stmt = $pdo->prepare('SELECT * FROM transaction_deletions WHERE id = ? FOR UPDATE');
            $stmt->execute([$logId]);
            $row = $stmt->fetch();
            if ($row === false) {
                throw RuleViolation::field('_form', 'Catatan riwayat penghapusan tidak ditemukan atau sudah dihapus.');
            }

            // AuditLog lebih dulu: bila gagal, baris riwayat tidak ikut hilang.
            AuditLog::record($request, $actor, 'DELETION_LOG_PURGED', 'transaction', (int) $row['transaction_id'], (string) $row['doc_no'],
                [
                    'log_id' => (int) $row['id'], 'type' => $row['type'], 'amount' => (int) $row['amount'], 'trx_date' => $row['trx_date'],
                    'status_before' => $row['status_before'], 'member_name' => $row['member_name'], 'team_name' => $row['team_name'],
                    'reason' => $row['reason'], 'deleted_by_name' => $row['deleted_by_name'], 'deleted_at' => $row['created_at'],
                    'root_id' => (int) $row['root_id'],
                ],
                ['purged' => true],
                $pdo);

            $pdo->exec('SET @purge_deletion_log = 1');
            try {
                $del = $pdo->prepare('DELETE FROM transaction_deletions WHERE id = ?');
                $del->execute([$logId]);
            } finally {
                $pdo->exec('SET @purge_deletion_log = NULL');
            }
            if ($del->rowCount() !== 1) {
                throw RuleViolation::field('_form', 'Catatan riwayat penghapusan gagal dihapus. Muat ulang halaman lalu ulangi.');
            }
            return (string) $row['doc_no'];
        });
    }

    /** @param array<string,mixed> $trx */
    private static function assertDeletable(\PDO $pdo, array $trx): void
    {
        if ($trx['status'] === 'DISETUJUI') {
            $stmt = $pdo->prepare('SELECT p.status FROM period_months pm JOIN periods p ON p.id = pm.period_id WHERE pm.id = ?');
            $stmt->execute([(int) $trx['period_month_id']]);
            if ($stmt->fetchColumn() !== 'AKTIF') {
                throw RuleViolation::field('_form', "Transaksi {$trx['doc_no']} berada di periode yang sudah ditutup, jadi tidak bisa dihapus.");
            }
        }
        if ($trx['type'] === 'PENCAIRAN_PINJAMAN' && $trx['reverses_id'] === null) {
            $stmt = $pdo->prepare(
                "SELECT DISTINCT pt.doc_no, pt.status
                 FROM installment_payments ip
                 JOIN loan_installments li ON li.id = ip.installment_id
                 JOIN loans ln ON ln.id = li.loan_id AND ln.transaction_id = ?
                 JOIN transactions pt ON pt.id = ip.transaction_id
                 WHERE pt.deleted_at IS NULL AND pt.reverses_id IS NULL AND pt.status IN ('DRAFT','MENUNGGU_VALIDASI','DISETUJUI')
                 ORDER BY pt.id LIMIT 5"
            );
            $stmt->execute([(int) $trx['id']]);
            $pay = $stmt->fetchAll();
            if ($pay !== []) {
                $list = implode(', ', array_map(static fn (array $p): string => $p['doc_no'] . ' (' . self::LIVE_PAYMENT_STATUS[$p['status']] . ')', $pay));
                throw RuleViolation::field('_form', "Pinjaman {$trx['doc_no']} masih punya pembayaran angsuran: {$list}. Hapus pembayaran itu lebih dulu, baru pinjamannya.");
            }
        }
    }

    /**
     * @param array<string,mixed> $trx
     * @param array<int,array<string,mixed>> $set seluruh transaksi yang terhapus bersama (untuk audit)
     */
    private static function softDelete(\PDO $pdo, Request $request, array $actor, array $trx, int $rootId, string $reason, array $set): void
    {
        $id = (int) $trx['id'];
        $stmt = $pdo->prepare('SELECT m.name AS member_name, tl.name AS team_name FROM transactions t
                               LEFT JOIN members m ON m.id = t.member_id LEFT JOIN team_leaders tl ON tl.id = t.team_id WHERE t.id = ?');
        $stmt->execute([$id]);
        $names = $stmt->fetch() ?: ['member_name' => null, 'team_name' => null];

        $snapshot = ['transaction' => $trx, 'detail' => self::details($pdo, $trx)];
        $actorName = (string) ($actor['name'] ?? $actor['username']);

        $pdo->prepare(
            'INSERT INTO transaction_deletions (transaction_id, trx_no, doc_no, type, member_id, member_name, team_id, team_name, amount, trx_date,
                                                status_before, reverses_id, root_id, reason, snapshot_json, deleted_by, deleted_by_name)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $id, $trx['trx_no'], $trx['doc_no'], $trx['type'], $trx['member_id'], $names['member_name'], $trx['team_id'], $names['team_name'],
            $trx['amount'], $trx['trx_date'], $trx['status'], $trx['reverses_id'], $rootId, $reason,
            json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), $actor['id'], $actorName,
        ]);

        $upd = $pdo->prepare('UPDATE transactions SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL');
        $upd->execute([$id]);
        if ($upd->rowCount() !== 1) {
            throw RuleViolation::field('_form', 'Transaksi berubah saat dihapus. Muat ulang halaman lalu ulangi.');
        }

        NoteService::sync($pdo, $id);

        AuditLog::record($request, $actor, 'TRX_DELETED', 'transaction', $id, (string) $trx['doc_no'],
            [
                'type' => $trx['type'], 'status' => $trx['status'], 'amount' => (int) $trx['amount'], 'trx_date' => $trx['trx_date'],
                'member_id' => $trx['member_id'] === null ? null : (int) $trx['member_id'], 'team_id' => $trx['team_id'] === null ? null : (int) $trx['team_id'],
            ],
            [
                'deleted' => true, 'reason' => $reason, 'root_id' => $rootId,
                'ikut_terhapus' => array_values(array_map(static fn (array $s): string => (string) $s['doc_no'], array_filter($set, static fn (array $s): bool => (int) $s['id'] !== $id))),
            ],
            $pdo);
    }

    /** Rincian jenis (simpanan, pinjaman + jadwal, alokasi angsuran, biaya) untuk snapshot. @param array<string,mixed> $trx @return array<string,mixed> */
    private static function details(\PDO $pdo, array $trx): array
    {
        $id  = (int) $trx['id'];
        $out = [];
        $one = static function (string $sql) use ($pdo, $id): array {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id]);
            return $stmt->fetchAll();
        };
        switch ((string) $trx['type']) {
            case 'SIMPANAN':
                $out['savings'] = $one('SELECT * FROM savings WHERE transaction_id = ?');
                break;
            case 'BIAYA':
                $out['expenses'] = $one('SELECT * FROM expenses WHERE transaction_id = ?');
                break;
            case 'ANGSURAN':
                $out['allocations'] = $one('SELECT installment_id, amount FROM installment_payments WHERE transaction_id = ?');
                break;
            case 'PENCAIRAN_PINJAMAN':
                $out['loan']         = $one('SELECT * FROM loans WHERE transaction_id = ?');
                $out['installments'] = $one('SELECT li.* FROM loan_installments li JOIN loans ln ON ln.id = li.loan_id WHERE ln.transaction_id = ? ORDER BY li.seq');
                break;
            default:
                break;
        }
        return $out;
    }

    // ------------------------------------------------------------------ kesehatan keuangan sebelum/sesudah

    /**
     * Potret kesehatan keuangan (dipakai juga ApprovedRevisionService).
     * @return array{issues:array<string,true>,cash:int}
     */
    public static function health(\PDO $pdo): array
    {
        $issues = [];
        foreach ($pdo->query('SELECT issue, entity_id, detail FROM v_integrity_issues')->fetchAll() as $r) {
            if ($r['issue'] === 'KAS_NEGATIF') {
                continue;   // kas dinilai terpisah di bawah (ada pengaturan "izinkan kas negatif")
            }
            $issues[$r['issue'] . '|' . $r['entity_id'] . '|' . $r['detail']] = true;
        }
        return ['issues' => $issues, 'cash' => (int) $pdo->query('SELECT kas_tersedia FROM v_global_summary')->fetchColumn()];
    }

    /**
     * Bandingkan dengan potret sebelumnya; masalah integritas BARU atau kas yang menjadi negatif membatalkan seluruh tindakan.
     * @param array{issues:array<string,true>,cash:int} $before $verb = nama tindakan untuk pesan galat
     */
    public static function assertHealthy(\PDO $pdo, array $before, string $verb = 'Penghapusan', string $hint = 'Selesaikan dulu transaksi yang terkait, misalnya hapus pembayaran atau koreksi lain yang bergantung padanya.'): void
    {
        $after = self::health($pdo);
        foreach (array_keys($after['issues']) as $key) {
            if (!isset($before['issues'][$key])) {
                [$issue, , $detail] = explode('|', $key, 3);
                throw RuleViolation::field('_form', $verb . ' dibatalkan karena akan membuat data keuangan tidak konsisten ('
                    . str_replace('_', ' ', strtolower($issue)) . ': ' . $detail . '). ' . $hint);
            }
        }
        if ($after['cash'] < 0 && $after['cash'] < $before['cash'] && !(bool) SettingsService::get('allow_negative_cash')) {
            throw RuleViolation::field('_form', $verb . ' dibatalkan karena kas tersedia akan menjadi ' . Money::format($after['cash'])
                . ' (negatif). Uang transaksi ini sudah terpakai untuk transaksi lain.');
        }
    }
}
