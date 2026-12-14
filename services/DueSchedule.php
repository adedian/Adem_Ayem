<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;

/**
 * Aturan tanggal jatuh tempo angsuran (satu sumber; dipakai saat persetujuan dan oleh semua tampilan).
 *
 * Jatuh tempo cicilan ke-n = HARI TETAP pada MINGGU TETAP di bulan ke-n sesudah BULAN PINJAMAN (bulan transaksi pencairan yang
 * diinput, yaitu due_month_id cicilan), BUKAN bulan pinjaman itu divalidasi. Bawaan: Minggu pertama setiap bulan. Hari dan minggunya
 * diatur Superadmin di Pengaturan (due_weekday: 1 Senin .. 7 Minggu; due_week_of_month: 1..4).
 * Contoh: tagihan Juli berisi cicilan 1 dari pinjaman Juni, cicilan 2 dari Mei, cicilan 3 dari April, cicilan 4 dari Maret
 * (pinjaman yang sama divalidasi kapan pun tidak menggeser bulannya).
 *
 * Perubahan aturan (atau koreksi bulan) hanya menggeser cicilan yang BELUM ada pembayarannya (reapply). Cicilan yang sudah ada
 * pembayaran atau riwayatnya, dan riwayat pembayaran itu sendiri, tidak pernah diubah.
 *
 * Status ditentukan dari tanggal jatuh tempo, sisa kewajiban (hanya pembayaran DISETUJUI yang mengurangi), dan hari ini:
 *   sisa 0                    -> Lunas
 *   jatuh tempo < hari ini    -> Terlambat
 *   jatuh tempo = hari ini    -> Jatuh Tempo Hari Ini
 *   jatuh tempo > hari ini    -> Belum Jatuh Tempo
 */
final class DueSchedule
{
    public const LUNAS = 'LUNAS', TERLAMBAT = 'TERLAMBAT', HARI_INI = 'HARI_INI', BELUM = 'BELUM';

    /** Hanya untuk tes: menggantikan "hari ini" sebagai tanggal persetujuan agar pinjaman lama bisa disimulasikan. */
    private static ?string $approvalDateOverride = null;

    /** Tanggal pinjaman disetujui (zona waktu aplikasi); dicatat di audit. Tidak lagi menentukan bulan jatuh tempo. */
    public static function approvalDate(): string
    {
        return self::$approvalDateOverride ?? date('Y-m-d');
    }

    /** Hanya dipanggil dari tes. null = kembali ke hari ini. */
    public static function pretendApprovalDate(?string $date): void
    {
        self::$approvalDateOverride = $date;
    }

    public const DEFAULT_WEEK = 1, DEFAULT_WEEKDAY = 7;   // Minggu pertama

    /**
     * Aturan berlaku (dari tabel settings; bila barisnya belum ada, bawaan Minggu pertama).
     * @return array{week:int,weekday:int}
     */
    public static function rule(): array
    {
        $rows = Database::select("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('due_week_of_month', 'due_weekday')");
        $v = array_column($rows, 'setting_value', 'setting_key');
        $week    = (int) ($v['due_week_of_month'] ?? self::DEFAULT_WEEK);
        $weekday = (int) ($v['due_weekday'] ?? self::DEFAULT_WEEKDAY);
        return [
            'week'    => $week >= 1 && $week <= 4 ? $week : self::DEFAULT_WEEK,
            'weekday' => $weekday >= 1 && $weekday <= 7 ? $weekday : self::DEFAULT_WEEKDAY,
        ];
    }

    /** Tanggal hari ke-$weekday (ISO: 1 Senin .. 7 Minggu) pada minggu ke-$week bulan itu. Selalu masih di bulan yang sama (minggu 1..4). */
    public static function weekdayOfMonth(int $year, int $month, int $week, int $weekday): string
    {
        $first  = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $offset = ($weekday - (int) $first->format('N') + 7) % 7;
        return $first->modify('+' . ($offset + 7 * ($week - 1)) . ' days')->format('Y-m-d');
    }

    /**
     * Tanggal jatuh tempo untuk satu bulan siklus (tanggal mana pun di bulan itu, mis. month_date).
     * @param array{week:int,weekday:int}|null $rule null = aturan berlaku
     */
    public static function forMonth(string $monthDate, ?array $rule = null): string
    {
        $rule ??= self::rule();
        return self::weekdayOfMonth((int) substr($monthDate, 0, 4), (int) substr($monthDate, 5, 2), $rule['week'], $rule['weekday']);
    }

    /**
     * Tanggal jatuh tempo bila pinjaman dicairkan pada $approvedOn: bulan ke-n sesudah bulan itu. Dipakai untuk simulasi dan tes;
     * penetapan sungguhan (stamp) memakai due_month_id cicilan yang sudah tersimpan.
     * @param array{week:int,weekday:int}|null $rule null = aturan berlaku
     * @return array<int,string> tanggal Y-m-d untuk cicilan 1..$tenor (indeks 0 = cicilan ke-1)
     */
    public static function dates(string $approvedOn, int $tenor, ?array $rule = null): array
    {
        $base = \DateTimeImmutable::createFromFormat('!Y-m-d', $approvedOn);
        if ($base === false || $base->format('Y-m-d') !== $approvedOn) {
            throw new \InvalidArgumentException('Tanggal persetujuan tidak valid.');
        }
        $rule ??= self::rule();
        $year = (int) $base->format('Y');
        $mon  = (int) $base->format('n');
        $out  = [];
        for ($n = 1; $n <= $tenor; $n++) {
            $index = $mon - 1 + $n;
            $out[] = self::weekdayOfMonth($year + intdiv($index, 12), $index % 12 + 1, $rule['week'], $rule['weekday']);
        }
        return $out;
    }

    /**
     * Terapkan aturan yang berlaku ke cicilan yang BELUM dibayar (belum ada satu pun baris pembayaran, disetujui maupun
     * dibalik) milik pinjaman yang sudah DISETUJUI: tanggalnya dihitung ulang ke hari/minggu aturan di BULAN JATUH TEMPO cicilan
     * (due_month_id = bulan pinjaman + n), sehingga tanggal yang dulu mengikuti tanggal validasi ikut dikoreksi. Cicilan yang sudah
     * ada pembayaran dibiarkan; jumlah tagihan dan urutan tidak berubah. Dipanggil di dalam transaksi database.
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array{installments:int,loans:int,unchanged:int}
     */
    public static function reapply(\PDO $pdo, Request $request, array $actor): array
    {
        $rule = self::rule();
        $upd = $pdo->prepare('UPDATE loan_installments SET due_date = ? WHERE id = ?');
        $loans = [];
        $changed = 0;
        $plan = self::plan($pdo);
        foreach ($plan['changes'] as $c) {
            $upd->execute([$c['new'], $c['id']]);
            $changed++;
            $loans[$c['loan_id']] = true;
        }
        $result = ['installments' => $changed, 'loans' => count($loans), 'unchanged' => $plan['unchanged']];
        AuditLog::record($request, $actor, 'LOAN_SCHEDULE_REAPPLIED', 'setting', null, 'due_rule', null, $result + ['week' => $rule['week'], 'weekday' => $rule['weekday'], 'become_late' => $plan['become_late']], $pdo);
        return $result;
    }

    /**
     * Rencana penerapan aturan (TANPA menulis apa pun): cicilan mana yang bergeser, berapa pinjaman, dan berapa yang akan
     * langsung berstatus Terlambat karena tanggal barunya sudah lewat (sebelumnya belum).
     * @return array{changes:array<int,array{id:int,loan_id:int,old:?string,new:string}>,unchanged:int,loans:int,become_late:int}
     */
    public static function plan(\PDO $pdo, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $rule = self::rule();
        $rows = $pdo->query(
            "SELECT li.id, li.loan_id, li.seq, li.due_date, pm.month_date
             FROM loan_installments li
             JOIN loans l ON l.id = li.loan_id
             JOIN transactions t ON t.id = l.transaction_id AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL
             JOIN period_months pm ON pm.id = li.due_month_id
             WHERE NOT EXISTS (SELECT 1 FROM installment_payments ip WHERE ip.installment_id = li.id)
             ORDER BY li.loan_id, li.seq"
        )->fetchAll();
        $changes = [];
        $unchanged = 0;
        $loans = [];
        $late = 0;
        foreach ($rows as $r) {
            $new = self::forMonth((string) $r['month_date'], $rule);
            if ($r['due_date'] === $new) {
                $unchanged++;
                continue;
            }
            // tanggal lama cicilan tanpa tanggal = akhir bulan jatuh tempo (sama dengan v_installment_status)
            $old = $r['due_date'] ?? date('Y-m-t', strtotime((string) $r['month_date']));
            if ($new < $today && $old >= $today) {
                $late++;
            }
            $changes[] = ['id' => (int) $r['id'], 'loan_id' => (int) $r['loan_id'], 'old' => $r['due_date'], 'new' => $new];
            $loans[(int) $r['loan_id']] = true;
        }
        return ['changes' => $changes, 'unchanged' => $unchanged, 'loans' => count($loans), 'become_late' => $late];
    }

    /**
     * @return array{key:string,label:string,days:int} days > 0 = hari terlambat, < 0 = hari menuju jatuh tempo
     */
    public static function status(string $dueDate, int $remaining, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $days = (int) floor((strtotime($today) - strtotime($dueDate)) / 86400);
        if ($remaining <= 0) {
            return ['key' => self::LUNAS, 'label' => 'Lunas', 'days' => 0];
        }
        if ($days > 0) {
            return ['key' => self::TERLAMBAT, 'label' => 'Terlambat', 'days' => $days];
        }
        if ($days === 0) {
            return ['key' => self::HARI_INI, 'label' => 'Jatuh Tempo Hari Ini', 'days' => 0];
        }
        return ['key' => self::BELUM, 'label' => 'Belum Jatuh Tempo', 'days' => $days];
    }

    /**
     * Isi due_date seluruh cicilan pinjaman yang BARU disetujui (satu kali; pinjaman yang sudah bertanggal tidak diubah).
     * Tanggal tiap cicilan mengikuti bulan jatuh temponya (due_month_id = bulan pinjaman + n), bukan tanggal validasi.
     * Wajib dipanggil di dalam transaksi database persetujuan, sesudah status menjadi DISETUJUI.
     * @return array<int,string> tanggal per cicilan, kosong bila tidak ada yang diisi
     */
    public static function stamp(\PDO $pdo, int $loanTransactionId): array
    {
        $stmt = $pdo->prepare('SELECT id FROM loans WHERE transaction_id = ?');
        $stmt->execute([$loanTransactionId]);
        $loan = $stmt->fetch();
        if ($loan === false) {
            return [];
        }
        $stmt = $pdo->prepare('SELECT li.id, li.due_date, pm.month_date FROM loan_installments li JOIN period_months pm ON pm.id = li.due_month_id WHERE li.loan_id = ? ORDER BY li.seq');
        $stmt->execute([(int) $loan['id']]);
        $rows = $stmt->fetchAll();
        if ($rows === [] || array_filter($rows, static fn (array $r): bool => $r['due_date'] !== null) !== []) {
            return [];
        }
        $rule  = self::rule();
        $upd   = $pdo->prepare('UPDATE loan_installments SET due_date = ? WHERE id = ? AND due_date IS NULL');
        $dates = [];
        foreach ($rows as $r) {
            $dates[] = self::forMonth((string) $r['month_date'], $rule);
            $upd->execute([$dates[count($dates) - 1], (int) $r['id']]);
        }
        return $dates;
    }
}
