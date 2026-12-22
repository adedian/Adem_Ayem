<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;
use App\Core\Validator;
use App\Helpers\Money;

/**
 * Biaya operasional (buku tabungan, cetak laporan, dst.) yang dibebankan ke Kas SHU.
 *
 * Dicatat oleh Superadmin (izin expense.manage): biaya milik koperasi, bukan milik anggota atau regu, jadi tidak ada
 * Ketua Regu yang cakupannya cocok untuk mencatatnya. Alurnya sama dengan transaksi lain: DRAFT -> MENUNGGU_VALIDASI ->
 * DISETUJUI | DITOLAK (validasi di /validasi, izin transaction.validate), atau DIBATALKAN dengan alasan. Draft tidak pernah dihapus.
 * Sumber dana SELALU Kas SHU (keputusan koperasi, mengikuti Excel); kolom fund_source tetap 'SHU'.
 *
 * Biaya baru memengaruhi kas dan Kas SHU hanya setelah DISETUJUI (saldo dihitung dari transaksi disetujui, bukan dari sini).
 * Setiap perubahan terjadi dalam satu transaksi database bersama audit dan riwayat status.
 */
final class ExpenseService
{
    /** Batas kewajaran satu biaya; mencegah salah ketik nol berlebih. */
    public const MAX_AMOUNT = 50000000;
    public const FUND = 'SHU';

    public const MAX_LINES = 50;

    /**
     * Uraian biaya dari isian. Baris yang kosong semua diabaikan. Tanpa kunci 'items' (isian lama: satu nominal) dibuat satu baris
     * dari keperluan dan nominalnya, jadi pemanggil lama tetap jalan.
     * @param array<string,mixed> $in
     * @return array{0:array<string,string>,1:array<int,array{line_no:int,description:string,qty:?string,unit:?string,amount:int}>} [galat per kolom, baris bersih]
     */
    public static function parseItems(array $in): array
    {
        $errors = [];
        $items  = [];
        if (!isset($in['items'])) {
            $raw = trim((string) ($in['amount'] ?? ''));
            $n   = Money::parse($raw);
            if ($raw === '') {
                $errors['amount'] = 'Nominal wajib diisi.';
            } elseif ($n === null) {
                $errors['amount'] = 'Nominal: isi dengan angka bulat rupiah tanpa desimal, mis. 45.000.';
            } elseif ($n <= 0) {
                $errors['amount'] = 'Nominal harus lebih dari nol.';
            } else {
                $items[] = ['line_no' => 1, 'description' => clean_text($in['category'] ?? ''), 'qty' => null, 'unit' => null, 'amount' => $n];
            }
            return [$errors, $items];
        }
        $rows = is_array($in['items']) ? array_values($in['items']) : [];
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $desc = clean_text($row['description'] ?? '');
            $qty  = trim((string) ($row['qty'] ?? ''));
            $unit = clean_text($row['unit'] ?? '');
            $amt  = trim((string) ($row['amount'] ?? ''));
            if ($desc === '' && $qty === '' && $unit === '' && $amt === '') {
                continue;   // baris kosong
            }
            $no = count($items) + 1;
            $key = "items.{$i}";
            if ($desc === '') {
                $errors["{$key}.description"] = "Uraian {$no}: nama uraian wajib diisi.";
            } elseif (mb_strlen($desc) > 160) {
                $errors["{$key}.description"] = "Uraian {$no}: nama uraian maksimal 160 karakter.";
            }
            $qtyClean = null;
            if ($qty !== '') {
                $q = str_replace(',', '.', $qty);
                if (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $q) !== 1 || (float) $q <= 0) {
                    $errors["{$key}.qty"] = "Uraian {$no}: jumlah harus angka lebih dari nol (maksimal 2 desimal).";
                } else {
                    $qtyClean = $q;
                }
            }
            if (mb_strlen($unit) > 20) {
                $errors["{$key}.unit"] = "Uraian {$no}: satuan maksimal 20 karakter.";
            }
            $n = Money::parse($amt);
            if ($amt === '') {
                $errors["{$key}.amount"] = "Uraian {$no}: nominal wajib diisi.";
            } elseif ($n === null) {
                $errors["{$key}.amount"] = "Uraian {$no}: nominal harus angka bulat rupiah tanpa desimal.";
            } elseif ($n <= 0) {
                $errors["{$key}.amount"] = "Uraian {$no}: nominal harus lebih dari nol.";
            }
            $items[] = ['line_no' => $no, 'description' => $desc, 'qty' => $qtyClean, 'unit' => $unit === '' ? null : $unit, 'amount' => $n ?? 0];
        }
        if ($items === []) {
            $errors['items'] = 'Tambahkan minimal satu uraian biaya.';
        } elseif (count($items) > self::MAX_LINES) {
            $errors['items'] = 'Uraian terlalu banyak (maksimal ' . self::MAX_LINES . ' baris).';
        }
        return [$errors, $items];
    }

    /**
     * @param array<string,mixed> $in
     * @return array{0:array<string,string>,1:array<string,mixed>} [galat, data bersih]
     */
    public static function parse(array $in): array
    {
        $category   = clean_text($in['category'] ?? '');
        $description = clean_text($in['description'] ?? '');
        [$itemErrors, $items] = self::parseItems($in);
        $total = (int) array_sum(array_column($items, 'amount'));
        $data = [
            'category'          => $category,
            'period_month_id'   => (int) ($in['period_month_id'] ?? 0),
            'amount'            => $total,   // total = jumlah seluruh uraian (dihitung server; satu-satunya angka yang mengurangi kas)
            'items'             => $items,
            'trx_date'          => trim((string) ($in['trx_date'] ?? '')),
            'description'       => $description === '' ? null : $description,
            'confirm_duplicate' => !empty($in['confirm_duplicate']),
        ];

        $errors = Validator::validate(
            ['category' => $category, 'description' => $description],
            ['category' => 'required|max:60', 'description' => 'max:255'],
            ['category' => 'Keperluan biaya', 'description' => 'Keterangan'],
        );
        if ($data['period_month_id'] <= 0) {
            $errors['period_month_id'] = 'Bulan wajib dipilih.';
        }
        $errors += $itemErrors;
        // Total yang dikirim formulir (hitungan di layar) harus sama dengan jumlah uraian; selisih berarti ada yang salah ketik.
        if (isset($in['items']) && trim((string) ($in['amount'] ?? '')) !== '' && $itemErrors === []) {
            $posted = Money::parse(trim((string) $in['amount']));
            if ($posted === null || $posted !== $total) {
                $errors['amount'] = 'Total (' . Money::format($posted ?? 0) . ') tidak sama dengan jumlah uraian (' . Money::format($total) . '). Periksa kembali nominal tiap uraian.';
            }
        }
        if ($itemErrors === [] && $total > self::MAX_AMOUNT) {
            $errors['amount'] = 'Total terlalu besar (maksimum ' . Money::format(self::MAX_AMOUNT) . ' per biaya). Periksa kembali jumlah nolnya.';
        }
        $date = \DateTime::createFromFormat('!Y-m-d', $data['trx_date']);
        if ($date === false || $date->format('Y-m-d') !== $data['trx_date']) {
            $errors['trx_date'] = 'Tanggal biaya tidak valid.';
        }
        return [$errors, $data];
    }

    // ------------------------------------------------------------------ perintah

    /**
     * Catat biaya baru sebagai DRAFT; bila $submit, langsung diajukan ke validasi.
     * @param array<string,mixed> $data hasil parse()
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @return int id transaksi
     */
    public static function create(Request $request, array $actor, array $data, bool $submit): int
    {
        return (int) Database::transaction(static function (\PDO $pdo) use ($request, $actor, $data, $submit): int {
            self::assertRecordable($pdo, $actor, $data, null);
            $num = NumberSequence::forTransaction($pdo, 'BIAYA', (int) substr((string) $data['trx_date'], 0, 4));
            $pdo->prepare("INSERT INTO transactions (trx_no, doc_no, type, member_id, team_id, period_month_id, trx_date, amount, status, description, source, created_by)
                           VALUES (?, ?, 'BIAYA', NULL, NULL, ?, ?, ?, 'DRAFT', ?, 'APLIKASI', ?)")
                ->execute([$num['trx_no'], $num['doc_no'], $data['period_month_id'], $data['trx_date'], $data['amount'], $data['description'], $actor['id']]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO expenses (transaction_id, category, fund_source) VALUES (?, ?, ?)')->execute([$id, $data['category'], self::FUND]);
            self::writeItems($pdo, $id, $data['items']);

            AuditLog::record($request, $actor, 'EXPENSE_CREATED', 'transaction', $id, $num['doc_no'], null, self::snapshot($data), $pdo);
            if ($submit) {
                TransactionFlow::move($pdo, $request, $actor, ['id' => $id, 'doc_no' => $num['doc_no'], 'status' => 'DRAFT'], 'MENUNGGU_VALIDASI', null, 'EXPENSE_SUBMITTED');
            }
            return $id;
        });
    }

    /**
     * Ubah biaya yang masih DRAFT (hanya pembuatnya). Bila $submit, langsung diajukan.
     * @param array<string,mixed> $data hasil parse()
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     * @param string $version nilai updated_at saat formulir dibuka (deteksi edit bersamaan)
     */
    public static function update(Request $request, array $actor, int $id, array $data, string $version, bool $submit): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $data, $version, $submit): void {
            $trx = self::lockOwned($pdo, $actor, $id, $version);
            if ($trx['status'] !== 'DRAFT') {
                throw RuleViolation::field('_form', 'Hanya draft yang bisa diubah. Biaya ini sudah ' . TransactionFlow::statusPhrase((string) $trx['status']) . '.');
            }
            self::assertRecordable($pdo, $actor, $data, $id);

            $before = self::snapshot(self::rowData($trx) + ['items' => self::loadItems($pdo, $id)]);
            $after  = self::snapshot($data);
            $changed = array_keys(array_filter($after, static fn ($v, $k): bool => (string) ($before[$k] ?? '') !== (string) $v, ARRAY_FILTER_USE_BOTH));
            if ($changed !== []) {
                $pdo->prepare('UPDATE transactions SET period_month_id = ?, trx_date = ?, amount = ?, description = ? WHERE id = ?')
                    ->execute([$data['period_month_id'], $data['trx_date'], $data['amount'], $data['description'], $id]);
                $pdo->prepare('UPDATE expenses SET category = ? WHERE transaction_id = ?')->execute([$data['category'], $id]);
                $pdo->prepare('DELETE FROM expense_items WHERE transaction_id = ?')->execute([$id]);   // draft: uraian diganti seluruhnya, dalam transaksi yang sama
                self::writeItems($pdo, $id, $data['items']);
                AuditLog::record($request, $actor, 'EXPENSE_UPDATED', 'transaction', $id, (string) $trx['doc_no'],
                    array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), $pdo);
            }
            if ($submit) {
                TransactionFlow::move($pdo, $request, $actor, $trx, 'MENUNGGU_VALIDASI', null, 'EXPENSE_SUBMITTED');
            }
        });
    }

    /**
     * Ajukan draft ke validasi; aturan diperiksa ulang (periode bisa saja sudah ditutup sejak draft dibuat).
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     */
    public static function submit(Request $request, array $actor, int $id, string $version): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $version): void {
            $trx = self::lockOwned($pdo, $actor, $id, $version);
            if ($trx['status'] !== 'DRAFT') {
                throw RuleViolation::field('_form', 'Biaya ini sudah ' . TransactionFlow::statusPhrase((string) $trx['status']) . ', tidak bisa diajukan lagi.');
            }
            self::assertTotalMatches($pdo, $id, (int) $trx['amount']);
            self::assertRecordable($pdo, $actor, self::rowData($trx) + ['confirm_duplicate' => true], $id);
            TransactionFlow::move($pdo, $request, $actor, $trx, 'MENUNGGU_VALIDASI', null, 'EXPENSE_SUBMITTED');
        });
    }

    /**
     * Batalkan draft atau biaya yang menunggu validasi, dengan alasan. Yang sudah disetujui dikoreksi lewat transaksi pembalik.
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     */
    public static function cancel(Request $request, array $actor, int $id, string $reason, string $version): void
    {
        $reason = clean_text($reason);
        if ($reason === '') {
            throw RuleViolation::field('note', 'Alasan pembatalan wajib diisi.');
        }
        if (mb_strlen($reason) > 200) {
            throw RuleViolation::field('note', 'Alasan pembatalan maksimal 200 karakter.');
        }
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $reason, $version): void {
            $trx = self::lockOwned($pdo, $actor, $id, $version);
            if (!in_array($trx['status'], ['DRAFT', 'MENUNGGU_VALIDASI'], true)) {
                throw RuleViolation::field('_form', 'Biaya ini sudah ' . TransactionFlow::statusPhrase((string) $trx['status']) . ', tidak bisa dibatalkan.');
            }
            TransactionFlow::move($pdo, $request, $actor, $trx, 'DIBATALKAN', $reason, 'EXPENSE_CANCELLED');
        });
    }

    // ------------------------------------------------------------------ baca

    /**
     * Daftar biaya (terbaru dulu) dengan keperluan, pembuat, dan status.
     * @return array<int,array<string,mixed>>
     */
    public static function listAll(int $limit = 300): array
    {
        return Database::select(
            "SELECT t.id, t.doc_no, t.trx_date, t.amount, t.status, t.description, t.updated_at, t.created_by, t.source, e.category, e.fund_source, pm.month_date, cu.name AS creator_name,
                    (SELECT COUNT(*) FROM expense_items xi WHERE xi.transaction_id = t.id) AS n_items
             FROM transactions t
             JOIN expenses e ON e.transaction_id = t.id
             JOIN period_months pm ON pm.id = t.period_month_id
             LEFT JOIN users cu ON cu.id = t.created_by
             WHERE t.type = 'BIAYA' AND t.reverses_id IS NULL AND t.deleted_at IS NULL
             ORDER BY t.trx_date DESC, t.id DESC LIMIT " . (int) $limit
        );
    }

    /**
     * Satu biaya untuk formulir ubah (null bila bukan biaya).
     * @return array<string,mixed>|null
     */
    public static function find(int $id): ?array
    {
        return Database::select(
            "SELECT t.*, e.category, e.fund_source FROM transactions t JOIN expenses e ON e.transaction_id = t.id
             WHERE t.id = ? AND t.type = 'BIAYA' AND t.deleted_at IS NULL",
            [$id]
        )[0] ?? null;
    }

    // ------------------------------------------------------------------ aturan

    /**
     * Aturan sebelum biaya boleh dicatat atau diajukan: berhak, bulan pada periode aktif dan sudah berjalan, tanggal wajar,
     * dan tidak ada biaya kembar tanpa konfirmasi. Dipanggil di dalam transaksi database.
     * @param array<string,mixed> $data
     * @param array{id:int,roles:array<int,string>} $actor
     */
    private static function assertRecordable(\PDO $pdo, array $actor, array $data, ?int $exceptId): void
    {
        if (!Gate::allows($actor, 'expense.manage')) {
            throw RuleViolation::field('_form', 'Akun Anda tidak berhak mencatat biaya.');
        }
        $stmt = $pdo->prepare("SELECT pm.id, pm.month_date FROM period_months pm JOIN periods p ON p.id = pm.period_id WHERE pm.id = ? AND p.status = 'AKTIF'");
        $stmt->execute([(int) $data['period_month_id']]);
        $month = $stmt->fetch();
        if ($month === false) {
            throw RuleViolation::field('period_month_id', 'Bulan tidak ditemukan atau periodenya sudah ditutup.');
        }
        // Bulan berjalan mengikuti tutup bulan setoran (MonthClose::horizon), tetapi pencatatan biaya tidak ikut ditutup.
        if ((string) $month['month_date'] > MonthClose::horizon()) {
            throw RuleViolation::field('period_month_id', 'Belum bisa mencatat biaya untuk bulan yang belum berjalan.');
        }
        $date = (string) $data['trx_date'];
        if ($date > date('Y-m-d')) {
            throw RuleViolation::field('trx_date', 'Tanggal tidak boleh di masa depan.');
        }
        $start = MonthClose::windowStart((string) $month['month_date']);
        if ($date < $start) {
            throw RuleViolation::field('trx_date', $start === (string) $month['month_date']
                ? 'Tanggal tidak boleh sebelum awal bulan ' . month_label((string) $month['month_date']) . '.'
                : 'Tanggal ' . month_label((string) $month['month_date']) . ' dimulai ' . MonthClose::dayLabel($start) . '; tanggal tidak boleh lebih awal.');
        }
        if (empty($data['confirm_duplicate'])) {
            $q = $pdo->prepare("SELECT t.doc_no FROM transactions t JOIN expenses e ON e.transaction_id = t.id
                                WHERE t.period_month_id = ? AND e.category = ? AND t.amount = ? AND t.reverses_id IS NULL AND t.deleted_at IS NULL
                                  AND t.status IN ('DRAFT','MENUNGGU_VALIDASI','DISETUJUI') AND t.id <> ? LIMIT 1");
            $q->execute([(int) $data['period_month_id'], (string) $data['category'], (int) $data['amount'], $exceptId ?? 0]);
            $dup = $q->fetchColumn();
            if ($dup !== false) {
                throw RuleViolation::field('duplicate', "Biaya yang sama persis (bulan, keperluan, nominal) sudah ada: {$dup}. Centang konfirmasi bila ini memang biaya terpisah.");
            }
        }
    }

    // ------------------------------------------------------------------ internal

    /**
     * Ambil dan kunci biaya milik pembuat (versi harus terbaru), lengkap dengan keperluannya.
     * @param array{id:int,roles:array<int,string>} $actor
     * @return array<string,mixed>
     */
    private static function lockOwned(\PDO $pdo, array $actor, int $id, string $version): array
    {
        $stmt = $pdo->prepare("SELECT t.*, e.category FROM transactions t JOIN expenses e ON e.transaction_id = t.id
                               WHERE t.id = ? AND t.type = 'BIAYA' AND t.reverses_id IS NULL AND t.deleted_at IS NULL FOR UPDATE");
        $stmt->execute([$id]);
        $trx = $stmt->fetch();
        if ($trx === false) {
            throw RuleViolation::field('_form', 'Biaya tidak ditemukan.');
        }
        if (!Gate::allows($actor, 'expense.manage') || (int) $trx['created_by'] !== (int) $actor['id']) {
            throw RuleViolation::field('_form', 'Hanya pembuat biaya yang boleh mengubah, mengajukan, atau membatalkannya.');
        }
        if ((string) $trx['updated_at'] !== $version) {
            throw RuleViolation::field('_form', 'Biaya ini baru saja berubah. Muat ulang halaman lalu ulangi.');
        }
        return $trx;
    }

    /** @param array<string,mixed> $trx baris transaksi + category @return array<string,mixed> */
    private static function rowData(array $trx): array
    {
        return [
            'category' => (string) $trx['category'], 'period_month_id' => (int) $trx['period_month_id'], 'amount' => (int) $trx['amount'],
            'trx_date' => (string) $trx['trx_date'], 'description' => $trx['description'],
        ];
    }

    /**
     * Isi biaya untuk audit (satu bentuk untuk sebelum/sesudah agar mudah dibandingkan).
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function snapshot(array $data): array
    {
        return [
            'category' => (string) $data['category'], 'period_month_id' => (int) $data['period_month_id'], 'amount' => (int) $data['amount'],
            'trx_date' => (string) $data['trx_date'], 'description' => $data['description'] ?? null, 'fund_source' => self::FUND,
            'items' => json_encode(array_map(static fn (array $i): array => [(string) $i['description'], $i['qty'] === null ? null : (string) $i['qty'], $i['unit'], (int) $i['amount']], (array) ($data['items'] ?? [])), JSON_UNESCAPED_UNICODE),
        ];
    }

    // ------------------------------------------------------------------ uraian

    /**
     * Uraian satu biaya berurutan. Biaya lama (sebelum migrasi 020) tidak punya baris: ditampilkan sebagai satu baris keperluan + nominal.
     * @return array<int,array{line_no:int,description:string,qty:?string,unit:?string,amount:int}>
     */
    public static function items(int $id): array
    {
        return self::loadItems(Database::pdo(), $id, true);
    }

    /** @return array<int,array{line_no:int,description:string,qty:?string,unit:?string,amount:int}> */
    private static function loadItems(\PDO $pdo, int $id, bool $legacyFallback = false): array
    {
        $stmt = $pdo->prepare('SELECT line_no, description, qty, unit, amount FROM expense_items WHERE transaction_id = ? ORDER BY line_no');
        $stmt->execute([$id]);
        $items = array_map(static fn (array $r): array => [
            'line_no' => (int) $r['line_no'], 'description' => (string) $r['description'], 'qty' => $r['qty'] === null ? null : rtrim(rtrim((string) $r['qty'], '0'), '.'),
            'unit' => $r['unit'] === null ? null : (string) $r['unit'], 'amount' => (int) $r['amount'],
        ], $stmt->fetchAll());
        if ($items === [] && $legacyFallback) {
            $q = $pdo->prepare("SELECT t.amount, e.category, t.description FROM transactions t JOIN expenses e ON e.transaction_id = t.id WHERE t.id = ?");
            $q->execute([$id]);
            if (($r = $q->fetch()) !== false) {
                $items[] = ['line_no' => 1, 'description' => (string) ($r['description'] ?: $r['category']), 'qty' => null, 'unit' => null, 'amount' => (int) $r['amount']];
            }
        }
        return $items;
    }

    /** @param array<int,array{line_no:int,description:string,qty:?string,unit:?string,amount:int}> $items */
    private static function writeItems(\PDO $pdo, int $id, array $items): void
    {
        $ins = $pdo->prepare('INSERT INTO expense_items (transaction_id, line_no, description, qty, unit, amount) VALUES (?,?,?,?,?,?)');
        foreach (array_values($items) as $i => $it) {
            $ins->execute([$id, $i + 1, $it['description'], $it['qty'], $it['unit'], $it['amount']]);
        }
    }

    /** Penjaga terakhir sebelum diajukan: total transaksi harus sama dengan jumlah uraiannya (bila ada uraian). */
    private static function assertTotalMatches(\PDO $pdo, int $id, int $total): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS s FROM expense_items WHERE transaction_id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if ((int) $r['n'] > 0 && (int) $r['s'] !== $total) {
            throw RuleViolation::field('amount', 'Total biaya tidak sama dengan jumlah uraiannya. Muat ulang halaman, periksa, lalu simpan ulang.');
        }
    }

    /**
     * Laporan satu biaya untuk pratinjau, PDF, dan Excel: kepala (nomor bukti, tanggal, kategori, keperluan, status) di subjudul, lalu semua uraian dan total.
     * @return array<string,mixed>|null null bila bukan biaya
     */
    public static function report(int $id): ?array
    {
        $t = self::find($id);
        if ($t === null) {
            return null;
        }
        $items = self::items($id);
        $rows = [];
        foreach ($items as $it) {
            $rows[] = ['no' => (int) $it['line_no'], 'desc' => $it['description'], 'qty' => $it['qty'] ?? '', 'unit' => $it['unit'] ?? '', 'amount' => (int) $it['amount']];
        }
        $sub = 'No. bukti ' . $t['doc_no'] . ' · Tanggal ' . date_id((string) $t['trx_date']) . ' · Kategori ' . $t['category']
            . (($t['description'] ?? '') !== '' ? ' · Keperluan: ' . $t['description'] : '') . ' · Status ' . (NoteService::STATUS_LABELS[$t['status']] ?? $t['status']) . ' · Dibebankan ke Kas SHU';
        return [
            'key' => 'biaya', 'title' => 'Bukti Biaya ' . $t['doc_no'], 'subtitle' => $sub,
            'columns' => [
                ['key' => 'no', 'label' => 'No', 'type' => 'int'], ['key' => 'desc', 'label' => 'Uraian', 'type' => 'text'],
                ['key' => 'qty', 'label' => 'Jumlah', 'type' => 'text'], ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'],
                ['key' => 'amount', 'label' => 'Nominal', 'type' => 'money'],
            ],
            'rows' => $rows, 'totals' => ['no' => null, 'desc' => 'TOTAL', 'qty' => '', 'unit' => '', 'amount' => (int) $t['amount']], 'note' => '',
        ];
    }
}
