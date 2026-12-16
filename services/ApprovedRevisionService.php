<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;
use App\Helpers\Money;

/**
 * Superadmin mengubah transaksi yang SUDAH DISETUJUI (simpanan, pinjaman, angsuran; bukan pembalik). Izin: transaction.revise_approved.
 *
 * Aturan keselamatan (semua dalam SATU transaksi database; gagal satu = batal semua):
 *  1. Alasan wajib. Setiap perubahan dicatat di `transaction_revisions` (append-only: siapa, kapan, alasan, isi sebelum dan sesudah) dan di
 *     audit log. Riwayat validasi (`transaction_validations`) tidak disentuh dan statusnya TETAP DISETUJUI: transaksi tidak pernah
 *     menjadi "belum divalidasi", juga tidak sesaat. Jalan memutar DISETUJUI -> DRAFT -> DISETUJUI hanya terjadi di dalam transaksi
 *     database yang terkunci (TransactionFlow::revising) dan hanya diizinkan trigger selama sesi menandai transaksi ini (migrasi 023).
 *  2. Rincian ditulis ulang oleh layanan jenisnya (SavingService/LoanService/InstallmentService::applyRevision) dengan aturan yang sama
 *     seperti saat mencatat: pembagian angsuran dihitung ulang tanpa menghitung dirinya sendiri (tidak ada hitungan ganda), jadwal
 *     pinjaman dan tanggal jatuh tempo dihitung ulang, tarif pinjaman yang sudah cair dipertahankan.
 *  3. Saldo, pinjaman, simpanan, bunga, dan Kas SHU tidak disimpan sebagai angka: semuanya dihitung dari transaksi DISETUJUI, jadi perubahan
 *     langsung tercermin di dashboard dan semua laporan. Catatan Pinjaman & Simpanan disegarkan (NoteService::sync).
 *  4. Setelah diubah, keadaan keuangan dibandingkan dengan sebelumnya (DeletionService::health): masalah integritas BARU (saldo tabungan
 *     negatif, cicilan kelebihan bayar, selisih global, dsb.) atau kas yang menjadi negatif membatalkan seluruh perubahan.
 *  5. Periode yang sudah ditutup dikunci; transaksi yang sudah dibalik atau sedang dikoreksi tidak bisa diubah.
 */
final class ApprovedRevisionService
{
    public const MAX_REASON = 200;

    /** @var array<string,class-string> */
    private const SERVICE = ['SIMPANAN' => SavingService::class, 'PENCAIRAN_PINJAMAN' => LoanService::class, 'ANGSURAN' => InstallmentService::class];
    /** @var array<string,string> */
    private const AUDIT = ['SIMPANAN' => 'SAVING', 'PENCAIRAN_PINJAMAN' => 'LOAN', 'ANGSURAN' => 'PAYMENT'];

    /**
     * Boleh ditawarkan tombol Ubah untuk transaksi ini? (Penilaian untuk tampilan; yang otoritatif ada di revise().)
     * @param array<string,mixed>|null $user @param array<string,mixed> $trx
     */
    public static function canOffer(?array $user, array $trx): bool
    {
        return $user !== null && Gate::allows($user, 'transaction.revise_approved')
            && isset(self::SERVICE[$trx['type']]) && $trx['status'] === 'DISETUJUI' && $trx['reverses_id'] === null && empty($trx['deleted_at']);
    }

    /** Layanan yang mengurus jenis ini (untuk parse isian formulir). @return class-string|null */
    public static function serviceFor(string $type): ?string
    {
        return self::SERVICE[$type] ?? null;
    }

    /**
     * Peringatan yang ditampilkan di formulir ubah: hal-hal yang TIDAK ikut berubah otomatis.
     * @param array<string,mixed> $trx @return array<int,string>
     */
    public static function warnings(array $trx): array
    {
        $out = [];
        $stmt = Database::select(
            'SELECT s.as_of_month FROM profit_share_snapshots s JOIN period_months pm ON pm.id = ? AND pm.period_id = s.period_id
             WHERE NOT EXISTS (SELECT 1 FROM profit_share_snapshot_voids v WHERE v.snapshot_id = s.id) ORDER BY s.as_of_month DESC LIMIT 1',
            [(int) $trx['period_month_id']]
        );
        if ($stmt !== []) {
            $out[] = 'Snapshot Pembagian Bunga untuk data sampai ' . month_label((string) $stmt[0]['as_of_month'])
                . ' sudah ditetapkan dan tidak ikut berubah (snapshot bersifat tetap). Bila perubahan ini memengaruhinya, batalkan snapshot lalu tetapkan ulang.';
        }
        if ($trx['type'] === 'PENCAIRAN_PINJAMAN') {
            $out[] = 'Tarif bunga pinjaman ini tidak berubah mengikuti Pengaturan: tetap tarif saat pinjaman dicairkan. Pinjaman yang sudah punya pembayaran angsuran hanya boleh diubah tanggal dan keterangannya.';
        }
        return $out;
    }

    /**
     * Ubah transaksi yang sudah disetujui.
     *
     * @param array{id:int,username:string,roles:array<int,string>,team_id?:?int} $actor
     * @param array<string,mixed> $data hasil parse() layanan jenisnya
     * @return bool false bila tidak ada yang berubah (tidak ada yang ditulis)
     */
    public static function revise(Request $request, array $actor, int $id, array $data, string $reason, string $version): bool
    {
        $reason = clean_text($reason);
        if ($reason === '') {
            throw RuleViolation::field('reason', 'Alasan perubahan wajib diisi.');
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw RuleViolation::field('reason', 'Alasan perubahan maksimal ' . self::MAX_REASON . ' karakter.');
        }
        if (!Gate::allows($actor, 'transaction.revise_approved')) {
            throw RuleViolation::field('_form', 'Hanya Superadmin yang boleh mengubah transaksi yang sudah divalidasi.');
        }
        $type = (string) (Database::select('SELECT type FROM transactions WHERE id = ? AND deleted_at IS NULL', [$id])[0]['type'] ?? '');
        $service = self::SERVICE[$type] ?? null;
        if ($service === null) {
            throw RuleViolation::field('_form', 'Jenis transaksi ini tidak bisa diubah dari sini.');
        }

        return (bool) Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $data, $reason, $version, $type, $service): bool {
            // Kunci kas lebih dulu (sama seperti persetujuan dan penghapusan): perubahan ini dan persetujuan lain bergiliran.
            $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'allow_negative_cash' FOR UPDATE")->fetchAll();
            $trx    = TransactionFlow::lockApprovedForRevision($pdo, $actor, $id, $version, $type);
            $health = DeletionService::health($pdo);

            $res = $service::applyRevision($pdo, $actor, $trx, $data, true);
            if ($res === null) {
                return false;
            }
            $changed = $res['changed'];
            $before  = array_intersect_key($res['before'], array_flip($changed));
            $after   = array_intersect_key($res['after'], array_flip($changed));

            // Status memang tidak berubah: ditegaskan agar tidak ada jalan yang diam-diam menjadikannya belum divalidasi.
            $stmt = $pdo->prepare('SELECT status FROM transactions WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() !== 'DISETUJUI') {
                throw RuleViolation::field('_form', 'Status transaksi tidak boleh berubah. Perubahan dibatalkan.');
            }

            $actorName = (string) ($actor['name'] ?? $actor['username']);
            $pdo->prepare(
                'INSERT INTO transaction_revisions (transaction_id, doc_no, type, status_kept, reason, changed_fields, before_json, after_json, revised_by, revised_by_name)
                 VALUES (?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $id, $trx['doc_no'], $type, 'DISETUJUI', $reason, mb_substr(implode(', ', $changed), 0, 255),
                json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                $actor['id'], $actorName,
            ]);
            AuditLog::record($request, $actor, self::AUDIT[$type] . '_REVISED_APPROVED', 'transaction', $id, (string) $trx['doc_no'],
                $before, $after + ['alasan' => $reason, 'status' => 'DISETUJUI'], $pdo);

            DeletionService::assertHealthy($pdo, $health, 'Perubahan',
                'Sesuaikan isian (mis. nominal) atau selesaikan transaksi terkait lebih dulu; tidak ada yang diubah.');
            return true;
        });
    }

    /**
     * Riwayat perubahan satu transaksi (terbaru dulu), siap tampil.
     * @return array<int,array{id:int,at:string,by:string,reason:string,lines:array<int,string>}>
     */
    public static function history(int $trxId): array
    {
        $rows = Database::select('SELECT id, reason, before_json, after_json, revised_by_name, created_at FROM transaction_revisions WHERE transaction_id = ? ORDER BY id DESC', [$trxId]);
        $out = [];
        foreach ($rows as $r) {
            $b = (array) json_decode((string) $r['before_json'], true);
            $a = (array) json_decode((string) $r['after_json'], true);
            $lines = [];
            foreach ($a as $key => $new) {
                $lines[] = (TransactionFlow::REVISION_LABELS[$key] ?? (string) $key) . ': ' . self::show((string) $key, $b[$key] ?? null) . ' → ' . self::show((string) $key, $new);
            }
            $out[] = ['id' => (int) $r['id'], 'at' => (string) $r['created_at'], 'by' => (string) ($r['revised_by_name'] ?? '-'), 'reason' => (string) $r['reason'], 'lines' => $lines];
        }
        return $out;
    }

    /** Nilai isian dalam bentuk yang mudah dibaca. */
    private static function show(string $key, mixed $v): string
    {
        if ($v === null || $v === '') {
            return '-';
        }
        switch ($key) {
            case 'amount':
            case 'principal':
            case 'interest':
                return Money::format((int) $v);
            case 'trx_date':
                return date_id((string) $v);
            case 'rate_hundredths':
                return number_format(((int) $v) / 100, 2, ',', '.') . '% per bulan';
            case 'tenor':
                return (int) $v . ' bulan';
            case 'period_month_id':
                $d = Database::select('SELECT month_date FROM period_months WHERE id = ?', [(int) $v])[0]['month_date'] ?? null;
                return $d === null ? '#' . (int) $v : month_label((string) $d);
            case 'member_id':
                $m = Database::select('SELECT member_no, name FROM members WHERE id = ?', [(int) $v])[0] ?? null;
                return $m === null ? '#' . (int) $v : $m['name'] . ' (' . $m['member_no'] . ')';
            case 'team_id':
                $t = Database::select('SELECT name FROM team_leaders WHERE id = ?', [(int) $v])[0]['name'] ?? null;
                return $t === null ? '#' . (int) $v : (string) $t;
            case 'kind':
                return SavingService::KIND_LABELS[(string) $v] ?? (string) $v;
            case 'allocations':
                $n = is_array($v) ? count($v) : 0;
                return $n . ' cicilan' . (is_array($v) ? ' (' . Money::format((int) array_sum(array_column($v, 'amount'))) . ')' : '');
            default:
                return is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
        }
    }
}
