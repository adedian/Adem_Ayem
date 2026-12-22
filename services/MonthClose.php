<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;

/**
 * Tutup bulan setoran.
 *
 * Satu bulan setoran punya tanggal tutup (period_months.closed_on), mis. Desember 2026 ditutup 15 Des 2026. Sejak itu:
 *  - bulan itu (dan semua bulan sebelumnya) tidak bisa dicatat lagi oleh Ketua Regu: simpanan, pinjaman, dan angsuran;
 *  - bulan berikutnya (Januari 2027) otomatis dibuka dan berjalan mulai sehari setelah tanggal tutup (16 Des 2026) sampai ia ditutup.
 * Dengan begitu jendela satu bulan setoran = (tanggal tutup bulan sebelumnya + 1) s.d. tanggal tutupnya sendiri.
 *
 * Selama belum ada bulan yang ditutup, aturan lama berlaku apa adanya: bulan berjalan = bulan kalender, jendela tiap bulan = tanggal 1 s.d. hari ini.
 * Yang dibatasi hanya PENCATATAN BARU atau PEMINDAHAN ke bulan itu. Transaksi yang sudah diajukan tetap divalidasi seperti biasa, koreksi
 * (transaksi pembalik) dan perubahan oleh validator/Superadmin atas transaksi yang sudah ada tetap di bulan aslinya, dan laporan memakai
 * bulan siklusnya (period_month_id), bukan tanggal, sehingga angka tidak bergeser.
 *
 * Menutup bulan tidak bisa dilakukan di tengah jalan: tanggal tutup tidak boleh sebelum awal jendelanya atau di masa depan.
 * Penutupan bisa dibatalkan HANYA untuk bulan yang terakhir ditutup dan selama bulan berikutnya belum punya transaksi.
 */
final class MonthClose
{
    private const SHORT = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    // ------------------------------------------------------------------ baca

    /**
     * Bulan terakhir yang ditutup.
     * @return array{id:int,month_date:string,closed_on:string,closed_by:?int,closed_at:?string}|null
     */
    public static function last(): ?array
    {
        $r = Database::select('SELECT id, month_date, closed_on, closed_by, closed_at FROM period_months WHERE closed_on IS NOT NULL ORDER BY month_date DESC LIMIT 1')[0] ?? null;
        return $r === null ? null : [
            'id' => (int) $r['id'], 'month_date' => (string) $r['month_date'], 'closed_on' => (string) $r['closed_on'],
            'closed_by' => $r['closed_by'] === null ? null : (int) $r['closed_by'], 'closed_at' => $r['closed_at'] === null ? null : (string) $r['closed_at'],
        ];
    }

    /** Tanggal 1 bulan terakhir yang ditutup; null bila belum ada. */
    public static function closedThrough(): ?string
    {
        return self::last()['month_date'] ?? null;
    }

    /** Bulan ini (dan semua bulan sebelumnya) sudah ditutup? */
    public static function isClosed(string $monthDate): bool
    {
        $through = self::closedThrough();
        return $through !== null && $monthDate <= $through;
    }

    /**
     * Bulan setoran terakhir yang sudah berjalan: bulan kalender ini, atau bulan sesudah bulan yang terakhir ditutup bila itu lebih jauh
     * (Januari 2027 berjalan sejak 16 Des 2026 walau kalender masih Desember).
     */
    public static function horizon(): string
    {
        $calendar = date('Y-m-01');
        $through  = self::closedThrough();
        if ($through === null) {
            return $calendar;
        }
        return max($calendar, date('Y-m-01', strtotime($through . ' +1 month')));
    }

    /** Hari pertama yang boleh dipakai untuk transaksi bulan ini: sehari setelah tanggal tutup bulan sebelumnya; tanpa itu, tanggal 1 bulannya. */
    public static function windowStart(string $monthDate): string
    {
        $prev = date('Y-m-01', strtotime($monthDate . ' -1 month'));
        $row  = Database::select('SELECT closed_on FROM period_months WHERE month_date = ? AND closed_on IS NOT NULL LIMIT 1', [$prev])[0] ?? null;
        return $row === null ? $monthDate : date('Y-m-d', strtotime((string) $row['closed_on'] . ' +1 day'));
    }

    /** Tanggal tutup bulan ini bila sudah ditutup sendiri (bukan hanya ikut tertutup); jendelanya berakhir di sini. */
    public static function windowEnd(string $monthDate): ?string
    {
        $row = Database::select('SELECT closed_on FROM period_months WHERE month_date = ? AND closed_on IS NOT NULL LIMIT 1', [$monthDate])[0] ?? null;
        return $row === null ? null : (string) $row['closed_on'];
    }

    /** Hari terakhir yang masih dihitung dalam saldo "akhir bulan sebelumnya" untuk bulan ini (satu hari sebelum jendelanya mulai). */
    public static function cutoffBefore(string $monthDate): string
    {
        return date('Y-m-d', strtotime(self::windowStart($monthDate) . ' -1 day'));
    }

    /**
     * Bulan yang boleh dicatat sekarang oleh Ketua Regu (periode aktif, sudah berjalan, belum ditutup), terbaru dulu.
     * @return array<int,array{id:int,month_date:string}>
     */
    public static function openMonths(): array
    {
        $through = self::closedThrough();
        $sql     = "SELECT pm.id, pm.month_date FROM period_months pm JOIN periods p ON p.id = pm.period_id
                    WHERE p.status = 'AKTIF' AND pm.month_date <= ?" . ($through === null ? '' : ' AND pm.month_date > ?') . ' ORDER BY pm.month_date DESC';
        return Database::select($sql, $through === null ? [self::horizon()] : [self::horizon(), $through]);
    }

    /** "15 Des 2026". */
    public static function dayLabel(string $date): string
    {
        $ts = strtotime($date);
        return $ts === false ? $date : (int) date('j', $ts) . ' ' . self::SHORT[(int) date('n', $ts)] . ' ' . date('Y', $ts);
    }

    /**
     * Penjelasan singkat untuk formulir pencatatan: bulan mana yang sedang berjalan dan sejak kapan, serta bulan yang sudah ditutup.
     * Kosong selama belum ada bulan yang ditutup (aturan lama tidak perlu dijelaskan).
     */
    public static function note(): string
    {
        $last = self::last();
        if ($last === null) {
            return '';
        }
        $open = self::openMonths()[0] ?? null;
        $text = month_label($last['month_date']) . ' sudah ditutup ' . self::dayLabel($last['closed_on']) . ', jadi tidak bisa dicatat lagi.';
        if ($open !== null) {
            $text .= ' ' . month_label((string) $open['month_date']) . ' berjalan sejak ' . self::dayLabel(self::windowStart((string) $open['month_date'])) . ' sampai ditutup.';
        }
        return $text;
    }

    /**
     * Ringkasan untuk halaman Periode dan Bulan.
     * @return array<string,mixed>
     */
    public static function overview(): array
    {
        $last = self::last();
        if ($last !== null) {
            $last['closed_by_name'] = $last['closed_by'] === null ? null : (Database::select('SELECT name FROM users WHERE id = ?', [$last['closed_by']])[0]['name'] ?? null);
        }
        $open    = self::openMonths();
        $current = $open[0] ?? null;
        $drafts  = 0;
        if ($current !== null) {
            $drafts = (int) (Database::select("SELECT COUNT(*) AS n FROM transactions WHERE period_month_id = ? AND status = 'DRAFT' AND deleted_at IS NULL", [(int) $current['id']])[0]['n'] ?? 0);
        }

        $blocker = null;
        if ($last !== null) {
            $n = self::activityIn(date('Y-m-01', strtotime($last['month_date'] . ' +1 month')));
            $blocker = $n > 0 ? $n : null;
        }
        return [
            'last' => $last, 'open' => $open, 'current' => $current,
            'start' => $current === null ? null : self::windowStart((string) $current['month_date']),
            'drafts' => $drafts, 'reopen_blocked_by' => $blocker,
        ];
    }

    // ------------------------------------------------------------------ perintah

    /**
     * Tutup bulan setoran pada tanggal tertentu. Bulan itu dan semua bulan sebelumnya tidak bisa dicatat lagi; bulan berikutnya dibuka
     * (dan dibuatkan periodenya bila belum ada) mulai sehari setelah tanggal tutup.
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array{month:string,closed_on:string,next_month:string,next_created:bool,next_in_closed_period:bool,drafts:int,later:int}
     */
    public static function close(Request $request, array $actor, int $monthId, mixed $closedOn): array
    {
        if (!Gate::allows($actor, 'option.manage')) {
            throw RuleViolation::field('_form', 'Akun Anda tidak berhak menutup bulan.');
        }
        $raw  = clean_text($closedOn);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($date === false || $date->format('Y-m-d') !== $raw) {
            throw RuleViolation::field('closed_on', 'Tanggal tutup tidak valid.');
        }

        return Database::transaction(static function (\PDO $pdo) use ($request, $actor, $monthId, $raw): array {
            $stmt = $pdo->prepare('SELECT pm.id, pm.month_date, pm.closed_on, p.status FROM period_months pm JOIN periods p ON p.id = pm.period_id WHERE pm.id = ? FOR UPDATE');
            $stmt->execute([$monthId]);
            $m = $stmt->fetch();
            if ($m === false) {
                throw RuleViolation::field('month', 'Bulan tidak ditemukan.');
            }
            $month = (string) $m['month_date'];
            $label = month_label($month);
            if ($m['status'] !== 'AKTIF') {
                throw RuleViolation::field('month', $label . ' ada di periode yang sudah ditutup.');
            }
            if (self::isClosed($month)) {
                throw RuleViolation::field('month', $label . ' sudah ditutup.');
            }
            if ($month > self::horizon()) {
                throw RuleViolation::field('month', $label . ' belum berjalan. Tutup bulan yang sedang berjalan lebih dulu.');
            }
            $start = self::windowStart($month);
            if ($raw < $start) {
                throw RuleViolation::field('closed_on', 'Tanggal tutup ' . $label . ' tidak boleh sebelum ' . self::dayLabel($start) . ' (awal bulan setoran ini).');
            }
            if ($raw > date('Y-m-d')) {
                throw RuleViolation::field('closed_on', 'Tanggal tutup tidak boleh di masa depan.');
            }

            $pdo->prepare('UPDATE period_months SET closed_on = ?, closed_by = ?, closed_at = NOW() WHERE id = ?')->execute([$raw, $actor['id'], $monthId]);

            // Bulan berikutnya langsung tersedia: dibuatkan periode 12 bulan bila belum ada di periode mana pun.
            $next = date('Y-m-01', strtotime($month . ' +1 month'));
            $q = $pdo->prepare('SELECT p.status FROM period_months pm JOIN periods p ON p.id = pm.period_id WHERE pm.month_date = ? LIMIT 1');
            $q->execute([$next]);
            $nextStatus = $q->fetchColumn();
            $created    = false;
            if ($nextStatus === false) {
                PeriodService::createWithin($pdo, $request, $actor, new \DateTimeImmutable($next));
                $created    = true;
                $nextStatus = 'AKTIF';
            }

            $c = $pdo->prepare("SELECT SUM(status = 'DRAFT') AS drafts, SUM(trx_date > ?) AS later FROM transactions
                                WHERE period_month_id = ? AND deleted_at IS NULL AND status <> 'DIBATALKAN'");
            $c->execute([$raw, $monthId]);
            $n = $c->fetch() ?: [];

            AuditLog::record($request, $actor, 'MONTH_CLOSED', 'period_month', $monthId, $label,
                ['closed_on' => null], ['closed_on' => $raw, 'next_month' => $next, 'next_period_created' => $created], $pdo);
            return [
                'month' => $month, 'closed_on' => $raw, 'next_month' => $next, 'next_created' => $created, 'next_in_closed_period' => $nextStatus !== 'AKTIF',
                'drafts' => (int) ($n['drafts'] ?? 0), 'later' => (int) ($n['later'] ?? 0),
            ];
        });
    }

    /**
     * Batalkan penutupan bulan yang TERAKHIR ditutup (salah tanggal atau salah bulan). Ditolak bila bulan berikutnya sudah punya transaksi,
     * karena tanggal-tanggalnya sudah mengikuti jendela yang baru.
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array{month:string,closed_on:string}
     */
    public static function reopen(Request $request, array $actor): array
    {
        if (!Gate::allows($actor, 'option.manage')) {
            throw RuleViolation::field('_form', 'Akun Anda tidak berhak membatalkan penutupan bulan.');
        }
        return Database::transaction(static function (\PDO $pdo) use ($request, $actor): array {
            $m = $pdo->query('SELECT id, month_date, closed_on FROM period_months WHERE closed_on IS NOT NULL ORDER BY month_date DESC LIMIT 1 FOR UPDATE')->fetch();
            if ($m === false) {
                throw RuleViolation::field('_form', 'Belum ada bulan yang ditutup.');
            }
            $month = (string) $m['month_date'];
            $next  = date('Y-m-01', strtotime($month . ' +1 month'));
            $n     = self::activityIn($next);
            if ($n > 0) {
                throw RuleViolation::field('_form', 'Penutupan ' . month_label($month) . ' tidak bisa dibatalkan: ' . month_label($next) . ' sudah punya ' . $n
                    . ' transaksi. Batalkan atau pindahkan transaksi itu dulu.');
            }
            $pdo->prepare('UPDATE period_months SET closed_on = NULL, closed_by = NULL, closed_at = NULL WHERE id = ?')->execute([(int) $m['id']]);
            AuditLog::record($request, $actor, 'MONTH_REOPENED', 'period_month', (int) $m['id'], month_label($month), ['closed_on' => (string) $m['closed_on']], ['closed_on' => null], $pdo);
            return ['month' => $month, 'closed_on' => (string) $m['closed_on']];
        });
    }

    // ------------------------------------------------------------------ aturan pencatatan

    /**
     * Aturan bulan dan tanggal bagi transaksi yang dicatat Ketua Regu (dipakai TransactionFlow::assertRecordable).
     *
     * $existing diisi bila yang diperiksa adalah PERUBAHAN transaksi yang sudah diajukan (validator/Superadmin): bulan dan tanggal yang sama
     * dengan yang tersimpan tidak diperiksa lagi, jadi memperbaiki nominal transaksi di bulan yang sudah ditutup tetap bisa.
     * $lookup = hanya melihat data (mis. tagihan di formulir): aturan "sudah ditutup" tetap berlaku, jendela tanggal tidak diperiksa.
     *
     * @param array{id:int|string,month_date:string} $month
     * @param array{period_month_id:int|string,trx_date:string}|null $existing
     */
    public static function assertWindow(array $month, string $date, ?array $existing = null, bool $lookup = false): void
    {
        $monthDate = (string) $month['month_date'];
        if ($monthDate > self::horizon()) {
            throw RuleViolation::field('period_month_id', 'Belum bisa mencatat transaksi untuk bulan yang belum berjalan.');
        }
        $sameMonth = $existing !== null && (int) $existing['period_month_id'] === (int) $month['id'];
        if (self::isClosed($monthDate) && !$sameMonth) {
            $closedOn = self::windowEnd($monthDate);
            $open     = self::openMonths()[0] ?? null;
            throw RuleViolation::field('period_month_id', month_label($monthDate) . ' sudah ditutup' . ($closedOn !== null ? ' ' . self::dayLabel($closedOn) : '') . ', jadi tidak bisa dicatat lagi.'
                . ($open !== null ? ' Pilih ' . month_label((string) $open['month_date']) . '.' : ''));
        }
        if ($lookup) {
            return;
        }
        if ($existing !== null && $sameMonth && (string) $existing['trx_date'] === $date) {
            return;   // bulan dan tanggal tidak berubah
        }
        $start = self::windowStart($monthDate);
        if ($date < $start) {
            throw RuleViolation::field('trx_date', $start === $monthDate
                ? 'Tanggal tidak boleh sebelum awal bulan ' . month_label($monthDate) . '.'
                : 'Tanggal ' . month_label($monthDate) . ' dimulai ' . self::dayLabel($start) . ' (sehari setelah bulan sebelumnya ditutup); tanggal tidak boleh lebih awal.');
        }
    }

    // ------------------------------------------------------------------ internal

    /** Jumlah transaksi (selain yang dibatalkan atau dihapus) pada bulan siklus yang jatuh pada tanggal 1 ini. */
    private static function activityIn(string $monthDate): int
    {
        $r = Database::select(
            "SELECT COUNT(*) AS n FROM transactions t JOIN period_months pm ON pm.id = t.period_month_id
             WHERE pm.month_date = ? AND t.deleted_at IS NULL AND t.status <> 'DIBATALKAN'",
            [$monthDate]
        );
        return (int) ($r[0]['n'] ?? 0);
    }
}
