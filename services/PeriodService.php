<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;

/**
 * Master periode dan bulan setoran. Satu periode = 12 bulan berturut-turut (bulan_awal sampai bulan ke-12); bulan-bulannya
 * dibuat sekaligus bersama periode, jadi "bulan setoran" di formulir tidak pernah ditambah satu per satu.
 *
 * Tambah cepat dari dropdown bulan: pengguna mengetik bulan yang belum ada (mis. "Maret 2026"); bila bulan itu belum masuk periode
 * mana pun, dibuatlah periode 12 bulan yang DIMULAI dari bulan itu. Bulan yang belum berjalan ditolak (sama seperti aturan mencatat transaksi):
 * bulan berjalan = bulan kalender, atau bulan sesudah bulan yang terakhir ditutup (lihat MonthClose). Bulan yang sudah ditutup juga ditolak.
 * Periode tidak boleh saling tumpang tindih. Periode tidak diubah atau dihapus di sini: transaksi, bagi hasil, dan pencairan bergantung padanya.
 * Yang boleh diatur per bulan hanya jadwal pertemuan (tanggal dan lokasi dari master Lokasi Pertemuan); tanggal pertemuan dipakai
 * sebagai tanggal kolom di lembar tabungan anggota.
 */
final class PeriodService
{
    public const MONTHS = 12;

    private const NAMES = [
        'januari' => 1, 'jan' => 1, 'januarie' => 1, 'january' => 1,
        'februari' => 2, 'feb' => 2, 'pebruari' => 2, 'february' => 2,
        'maret' => 3, 'mar' => 3, 'march' => 3,
        'april' => 4, 'apr' => 4,
        'mei' => 5, 'may' => 5,
        'juni' => 6, 'jun' => 6, 'june' => 6,
        'juli' => 7, 'jul' => 7, 'july' => 7,
        'agustus' => 8, 'agu' => 8, 'agt' => 8, 'ags' => 8, 'aug' => 8, 'august' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9,
        'oktober' => 10, 'okt' => 10, 'oct' => 10, 'october' => 10,
        'november' => 11, 'nov' => 11, 'nopember' => 11,
        'desember' => 12, 'des' => 12, 'dec' => 12, 'december' => 12,
    ];

    /** Isian tambah cepat untuk dropdown bulan; null bila pengguna tidak berhak (tombolnya tidak tampil). */
    public static function quickField(?array $user): ?array
    {
        if ($user === null || !Gate::allows($user, 'option.manage')) {
            return null;
        }
        return [
            'url' => url('/api/bulan'), 'label' => 'bulan', 'max' => 30, 'first' => true, 'hint' => 'Ketik bulan, mis. Maret 2026…',
            'note' => 'Bulan yang belum ada membuat periode baru berisi 12 bulan, mulai dari bulan yang Anda ketik. Bulan berikutnya otomatis ada saat bulan setoran ditutup.',
        ];
    }

    /**
     * Baca teks bulan bebas ("Maret 2026", "mar 2026", "2026-03", "03/2026") menjadi 'YYYY-MM-01'; null bila tidak dikenali.
     */
    public static function parseMonth(mixed $raw): ?string
    {
        $text = mb_strtolower(clean_text($raw));
        if ($text === '') {
            return null;
        }
        $year = $month = 0;
        if (preg_match('/^(\d{4})[-\/](\d{1,2})$/', $text, $m) === 1) {
            [$year, $month] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{1,2})[-\/](\d{4})$/', $text, $m) === 1) {
            [$year, $month] = [(int) $m[2], (int) $m[1]];
        } elseif (preg_match('/^([a-z]+)\.?\s*(\d{4})$/', $text, $m) === 1 && isset(self::NAMES[$m[1]])) {
            [$year, $month] = [(int) $m[2], self::NAMES[$m[1]]];
        }
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return null;
        }
        return sprintf('%04d-%02d-01', $year, $month);
    }

    // ------------------------------------------------------------------ baca

    /**
     * Semua periode (terbaru dulu) dengan jumlah bulan dan jumlah transaksi yang memakainya.
     * @return array<int,array<string,mixed>>
     */
    public static function all(): array
    {
        return Database::select(
            "SELECT p.id, p.name, p.start_date, p.end_date, p.status, COUNT(pm.id) AS months,
                    (SELECT COUNT(*) FROM transactions t JOIN period_months x ON x.id = t.period_month_id WHERE x.period_id = p.id AND t.deleted_at IS NULL) AS trx_count
             FROM periods p LEFT JOIN period_months pm ON pm.period_id = p.id
             GROUP BY p.id, p.name, p.start_date, p.end_date, p.status
             ORDER BY p.start_date DESC"
        );
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        return Database::select('SELECT id, name, start_date, end_date, status FROM periods WHERE id = ?', [$id])[0] ?? null;
    }

    /**
     * Bulan-bulan satu periode berurutan, lengkap dengan jadwal pertemuan dan jumlah transaksi per bulan.
     * @return array<int,array<string,mixed>>
     */
    public static function months(int $periodId): array
    {
        return Database::select(
            "SELECT pm.id, pm.month_date, pm.meeting_date, pm.location,
                    (SELECT COUNT(*) FROM transactions t WHERE t.period_month_id = pm.id AND t.deleted_at IS NULL) AS trx_count
             FROM period_months pm WHERE pm.period_id = ? ORDER BY pm.month_date",
            [$periodId]
        );
    }

    // ------------------------------------------------------------------ perintah

    /**
     * Simpan jadwal pertemuan (tanggal dan lokasi) bulan-bulan sebuah periode. Hanya baris yang berubah ditulis.
     * Tanggal harus di bulan siklusnya; lokasi harus ada di master Lokasi Pertemuan (atau sama dengan yang tersimpan sekarang).
     * Periode yang sudah ditutup tidak diubah. Kunci galat: meeting_{idBulan}_date dan meeting_{idBulan}_location.
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @param array<int|string,mixed> $input idBulan => ['date' => 'YYYY-MM-DD'|'', 'location' => teks]
     * @return int jumlah bulan yang berubah
     */
    public static function saveMeetings(Request $request, array $actor, int $periodId, array $input): int
    {
        if (!Gate::allows($actor, 'option.manage')) {
            throw RuleViolation::field('_form', 'Akun Anda tidak berhak mengatur jadwal pertemuan.');
        }
        return Database::transaction(static function (\PDO $pdo) use ($request, $actor, $periodId, $input): int {
            $stmt = $pdo->prepare('SELECT id, name, status FROM periods WHERE id = ? FOR UPDATE');
            $stmt->execute([$periodId]);
            $period = $stmt->fetch();
            if ($period === false) {
                throw RuleViolation::field('_form', 'Periode tidak ditemukan.');
            }
            if ($period['status'] !== 'AKTIF') {
                throw RuleViolation::field('_form', '"' . $period['name'] . '" sudah ditutup, jadwal pertemuannya tidak bisa diubah.');
            }

            $options = [];
            foreach ($pdo->query("SELECT name FROM master_options WHERE kind = 'LOKASI' AND is_active = 1")->fetchAll(\PDO::FETCH_COLUMN) as $name) {
                $options[mb_strtolower((string) $name)] = (string) $name;
            }

            $errors = $before = $after = [];
            $update = $pdo->prepare('UPDATE period_months SET meeting_date = ?, location = ? WHERE id = ?');
            $rows = $pdo->prepare('SELECT id, month_date, meeting_date, location FROM period_months WHERE period_id = ? ORDER BY month_date FOR UPDATE');
            $rows->execute([$periodId]);
            foreach ($rows->fetchAll() as $m) {
                $id = (int) $m['id'];
                if (!isset($input[$id]) || !is_array($input[$id])) {
                    continue;   // bulan yang tidak dikirim tidak disentuh
                }
                $label = month_label((string) $m['month_date']);
                $date  = clean_text($input[$id]['date'] ?? '');
                $loc   = clean_text($input[$id]['location'] ?? '');

                $newDate = null;
                if ($date !== '') {
                    $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                    if ($d === false || $d->format('Y-m-d') !== $date) {
                        $errors["meeting_{$id}_date"] = "Tanggal pertemuan {$label} tidak valid.";
                    } elseif ($d->format('Y-m') !== substr((string) $m['month_date'], 0, 7)) {
                        $errors["meeting_{$id}_date"] = "Tanggal pertemuan harus di bulan {$label}.";
                    } else {
                        $newDate = $date;
                    }
                }
                $newLoc = null;
                if ($loc !== '') {
                    $current = (string) ($m['location'] ?? '');
                    if (isset($options[mb_strtolower($loc)])) {
                        $newLoc = $options[mb_strtolower($loc)];
                    } elseif ($loc === $current) {
                        $newLoc = $current;   // data lama yang tidak ada (lagi) di master tetap boleh dipertahankan
                    } else {
                        $errors["meeting_{$id}_location"] = "Lokasi \"{$loc}\" belum ada di master Lokasi Pertemuan. Pilih dari daftar atau tambahkan dulu.";
                    }
                }
                if (isset($errors["meeting_{$id}_date"]) || isset($errors["meeting_{$id}_location"])) {
                    continue;
                }
                if ($newDate === ($m['meeting_date'] === null ? null : (string) $m['meeting_date']) && $newLoc === ($m['location'] === null ? null : (string) $m['location'])) {
                    continue;
                }
                $update->execute([$newDate, $newLoc, $id]);
                $before[$label] = ['meeting_date' => $m['meeting_date'], 'location' => $m['location']];
                $after[$label]  = ['meeting_date' => $newDate, 'location' => $newLoc];
            }
            if ($errors !== []) {
                throw new RuleViolation($errors);
            }
            if ($after !== []) {
                AuditLog::record($request, $actor, 'PERIOD_MEETING_UPDATED', 'period', $periodId, mb_substr((string) $period['name'], 0, 30), $before, $after, $pdo);
            }
            return count($after);
        });
    }

    /**
     * Buat periode 12 bulan mulai $startMonth ('YYYY-MM-01'). Nama kosong = dibuat otomatis dari rentangnya.
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array{id:int,name:string,first_month_id:int}
     */
    public static function create(Request $request, array $actor, string $startMonth, string $name = ''): array
    {
        $name = clean_text($name);
        if (mb_strlen($name) > 100) {
            throw RuleViolation::field('name', 'Nama periode maksimal 100 karakter.');
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startMonth);
        if ($start === false || $start->format('d') !== '01') {
            throw RuleViolation::field('start', 'Bulan awal tidak valid.');
        }
        return Database::transaction(static fn (\PDO $pdo): array => self::createWithin($pdo, $request, $actor, $start, $name));
    }

    /**
     * Inti pembuatan periode 12 bulan; WAJIB di dalam transaksi database pemanggil (dipakai juga oleh MonthClose::close yang membuka
     * bulan berikutnya). $start = tanggal 1 bulan awal; nama kosong = dibuat otomatis dari rentangnya.
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array{id:int,name:string,first_month_id:int}
     */
    public static function createWithin(\PDO $pdo, Request $request, array $actor, \DateTimeImmutable $start, string $name = ''): array
    {
        $name = clean_text($name);
        $last = $start->modify('+' . (self::MONTHS - 1) . ' months');
        $end  = $last->modify('last day of this month');
        if ($name === '') {
            $name = 'Periode ' . month_label($start->format('Y-m-d')) . ' - ' . month_label($last->format('Y-m-d'));
        }

        $stmt = $pdo->prepare('SELECT name FROM periods WHERE start_date <= ? AND end_date >= ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$end->format('Y-m-d'), $start->format('Y-m-d')]);
        $clash = $stmt->fetchColumn();
        if ($clash !== false) {
            throw RuleViolation::field('start', '12 bulan mulai ' . month_label($start->format('Y-m-d')) . ' bertabrakan dengan "' . $clash . '". Pilih bulan awal yang tidak tumpang tindih dengan periode lain.');
        }
        $dup = $pdo->prepare('SELECT 1 FROM periods WHERE name = ?');
        $dup->execute([$name]);
        if ($dup->fetchColumn() !== false) {
            throw RuleViolation::field('name', 'Sudah ada periode dengan nama ini.');
        }

        $pdo->prepare('INSERT INTO periods (name, start_date, end_date) VALUES (?,?,?)')->execute([$name, $start->format('Y-m-d'), $end->format('Y-m-d')]);
        $periodId = (int) $pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO period_months (period_id, month_date) VALUES (?,?)');
        $firstId = 0;
        for ($i = 0; $i < self::MONTHS; $i++) {
            $ins->execute([$periodId, $start->modify("+{$i} months")->format('Y-m-d')]);
            $firstId = $firstId === 0 ? (int) $pdo->lastInsertId() : $firstId;
        }
        // reference_no hanya 30 karakter; nama otomatis ("Periode Januari 2027 - Desember 2027") lebih panjang dan ditolak di server MySQL yang strict.
        AuditLog::record($request, $actor, 'PERIOD_CREATED', 'period', $periodId, mb_substr($name, 0, 30), null,
            ['name' => $name, 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'), 'months' => self::MONTHS], $pdo);
        return ['id' => $periodId, 'name' => $name, 'first_month_id' => $firstId];
    }

    /**
     * Tambah Periode dari filter laporan (Superadmin): periode 12 bulan mulai bulan yang dipilih/ditulis. Tidak pernah membuat ganda:
     * bila sudah ada periode yang mulai bulan itu, periode itulah yang dikembalikan (created = false, tidak ada yang ditulis);
     * nama yang sama dengan periode lain atau rentang yang bertabrakan dengan periode lain ditolak dengan pesan yang jelas.
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array{id:int,name:string,created:bool}
     */
    public static function quickPeriod(Request $request, array $actor, mixed $start, mixed $name = ''): array
    {
        if (!Gate::allows($actor, 'option.manage')) {
            throw RuleViolation::field('start', 'Akun Anda tidak berhak menambah periode.');
        }
        $month = self::parseMonth($start);
        if ($month === null) {
            throw RuleViolation::field('start', 'Bulan awal tidak dikenali. Pilih bulan atau tulis seperti "Maret 2026" atau "2026-03".');
        }
        $name = clean_text($name);
        $same = Database::select('SELECT id, name FROM periods WHERE start_date = ? ORDER BY id LIMIT 1', [$month])[0] ?? null;
        if ($same !== null) {
            return ['id' => (int) $same['id'], 'name' => (string) $same['name'], 'created' => false];
        }
        $p = self::create($request, $actor, $month, $name);
        return ['id' => $p['id'], 'name' => $p['name'], 'created' => true];
    }

    /**
     * Tambah cepat dari dropdown bulan: kembalikan bulan yang diketik (membuat periodenya bila bulan itu belum masuk periode mana pun).
     *
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return array{id:int,label:string,created:bool}
     */
    public static function quickMonth(Request $request, array $actor, mixed $text): array
    {
        if (!Gate::allows($actor, 'option.manage')) {
            throw RuleViolation::field('name', 'Akun Anda tidak berhak menambah bulan atau periode.');
        }
        $month = self::parseMonth($text);
        if ($month === null) {
            throw RuleViolation::field('name', 'Bulan tidak dikenali. Tulis seperti "Maret 2026" atau "2026-03".');
        }
        if (MonthClose::isClosed($month)) {
            throw RuleViolation::field('name', month_label($month) . ' sudah ditutup, jadi tidak bisa ditambah atau dicatat lagi.');
        }
        if ($month > MonthClose::horizon()) {
            $prev = date('Y-m-01', strtotime($month . ' -1 month'));
            throw RuleViolation::field('name', month_label($month) . ' belum berjalan, jadi belum bisa dicatat. Bulan baru dibuka setelah ' . month_label($prev)
                . ' ditutup (Master Data > Periode dan Bulan > Tutup bulan setoran).');
        }

        $row = Database::select(
            'SELECT pm.id, p.status, p.name FROM period_months pm JOIN periods p ON p.id = pm.period_id WHERE pm.month_date = ? ORDER BY pm.id LIMIT 1',
            [$month]
        )[0] ?? null;
        if ($row !== null) {
            if ($row['status'] !== 'AKTIF') {
                throw RuleViolation::field('name', month_label($month) . ' ada di "' . $row['name'] . '" yang sudah ditutup, jadi tidak bisa dicatat.');
            }
            return ['id' => (int) $row['id'], 'label' => month_label($month), 'created' => false];
        }

        try {
            $p = self::create($request, $actor, $month);
        } catch (RuleViolation $e) {
            throw RuleViolation::field('name', implode(' ', $e->errors));   // tambah cepat hanya punya satu kotak isian
        }
        return ['id' => $p['first_month_id'], 'label' => month_label($month), 'created' => true];
    }
}
