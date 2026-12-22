<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;
use App\Core\Validator;
use App\Helpers\Money;

/**
 * Pembayaran angsuran yang dicatat Ketua Regu.
 *
 * Pembayaran berupa SATU angka per anggota (seperti di Excel). Sistem membagikannya otomatis ke cicilan
 * pinjaman anggota itu, **cicilan paling tua dulu** (bulan jatuh tempo, lalu pinjaman, lalu urutan cicilan),
 * boleh sebagian, boleh melunasi lebih awal (cicilan yang belum jatuh tempo ikut terisi setelah yang lama
 * lunas), tanpa denda (Q7). Hasil pembagian disimpan di `installment_payments` dan SELALU berjumlah persis
 * nominal pembayaran.
 *
 * Pembagian memperhitungkan pembayaran yang sudah DISETUJUI dan yang sedang MENUNGGU validasi (dicadangkan),
 * sehingga dua pembayaran yang menunggu tidak pernah berebut cicilan yang sama. Rincian tidak bisa diubah
 * setelah diajukan (trigger database), maka pembagian dihitung ulang saat diajukan, ketika keadaannya terbaru.
 * Hanya pinjaman yang dicairkan SEBELUM bulan pembayaran yang bisa dibayar (sama dengan aturan impor Excel).
 * Jumlah yang melebihi sisa tagihan ditolak: tidak ada kelebihan bayar.
 */
final class InstallmentService
{
    public const MAX_AMOUNT = 1000000000;

    /**
     * @param array<string,mixed> $in
     * @return array{0:array<string,string>,1:array<string,mixed>} [galat, data bersih]
     */
    public static function parse(array $in): array
    {
        $description = clean_text($in['description'] ?? '');
        $raw         = trim((string) ($in['amount'] ?? ''));
        // Mode pilih cicilan (formulir): setiap cicilan yang dicentang (pick[id]) dibayar sebesar pay[id]; jumlah pembayaran = jumlah semuanya.
        // Tanpa penanda by_pick, jumlah tunggal dibagi otomatis cicilan tertua dulu (perilaku lama).
        $manual = !empty($in['by_pick']);
        $picks  = [];
        $pickError = null;
        if ($manual) {
            $pickIn = is_array($in['pick'] ?? null) ? $in['pick'] : [];
            $payIn  = is_array($in['pay'] ?? null) ? $in['pay'] : [];
            foreach ($pickIn as $id => $on) {
                $id = (int) $id;
                if ($id <= 0 || empty($on)) {
                    continue;
                }
                $one = Money::parse(trim((string) ($payIn[$id] ?? '')));
                if ($one === null || $one <= 0) {
                    $pickError = 'Jumlah bayar setiap cicilan yang dipilih harus angka bulat rupiah lebih dari nol, mis. 1.100.000.';
                    continue;
                }
                $picks[$id] = $one;
            }
            ksort($picks);
        }
        $data = [
            'member_id'         => (int) ($in['member_id'] ?? 0),
            'period_month_id'   => (int) ($in['period_month_id'] ?? 0),
            'amount'            => $manual ? array_sum($picks) : (Money::parse($raw) ?? 0),
            'trx_date'          => trim((string) ($in['trx_date'] ?? '')),
            'description'       => $description === '' ? null : $description,
            'confirm_duplicate' => !empty($in['confirm_duplicate']),
            'manual'            => $manual,
            'picks'             => $picks,
        ];

        $errors = Validator::validate(['description' => $description], ['description' => 'max:255'], ['description' => 'Keterangan']);
        if ($data['member_id'] <= 0) {
            $errors['member_id'] = 'Anggota wajib dipilih.';
        }
        if ($data['period_month_id'] <= 0) {
            $errors['period_month_id'] = 'Bulan pembayaran wajib dipilih.';
        }
        if ($manual) {
            if ($pickError !== null) {
                $errors['inst'] = $pickError;
            } elseif ($picks === []) {
                $errors['inst'] = 'Pilih minimal satu cicilan yang akan dibayar.';
            } elseif ($data['amount'] > self::MAX_AMOUNT) {
                $errors['inst'] = 'Jumlah terlalu besar. Periksa kembali jumlah nolnya.';
            }
        } elseif ($raw === '') {
            $errors['amount'] = 'Jumlah pembayaran wajib diisi.';
        } elseif (Money::parse($raw) === null) {
            $errors['amount'] = 'Jumlah: isi dengan angka bulat rupiah tanpa desimal, mis. 1.100.000.';
        } elseif ($data['amount'] <= 0) {
            $errors['amount'] = 'Jumlah harus lebih dari nol.';
        } elseif ($data['amount'] > self::MAX_AMOUNT) {
            $errors['amount'] = 'Jumlah terlalu besar. Periksa kembali jumlah nolnya.';
        }
        $date = \DateTime::createFromFormat('!Y-m-d', $data['trx_date']);
        if ($date === false || $date->format('Y-m-d') !== $data['trx_date']) {
            $errors['trx_date'] = 'Tanggal pembayaran tidak valid.';
        }
        return [$errors, $data];
    }

    // ------------------------------------------------------------------ perintah

    /**
     * Catat pembayaran sebagai DRAFT (alokasi sudah dihitung); bila $submit, langsung diajukan.
     * @param array<string,mixed> $data hasil parse()
     * @param array{id:int,username:string,roles:array<int,string>,team_id?:?int} $actor
     * @return int id transaksi
     */
    public static function create(Request $request, array $actor, array $data, bool $submit): int
    {
        return (int) Database::transaction(static function (\PDO $pdo) use ($request, $actor, $data, $submit): int {
            $plan = self::plan($pdo, $actor, $data, null);
            $num  = NumberSequence::forTransaction($pdo, 'ANGSURAN', (int) substr((string) $data['trx_date'], 0, 4));

            $pdo->prepare("INSERT INTO transactions (trx_no, doc_no, type, member_id, team_id, period_month_id, trx_date, amount, status, description, alloc_manual, source, created_by)
                           VALUES (?, ?, 'ANGSURAN', ?, ?, ?, ?, ?, 'DRAFT', ?, ?, 'APLIKASI', ?)")
                ->execute([$num['trx_no'], $num['doc_no'], $data['member_id'], $plan['ctx']['team_id'], $data['period_month_id'], $data['trx_date'], $data['amount'], $data['description'], empty($data['manual']) ? 0 : 1, $actor['id']]);
            $id = (int) $pdo->lastInsertId();
            self::writeAllocations($pdo, $id, $plan['allocations']);
            NoteService::sync($pdo, $id);

            AuditLog::record($request, $actor, 'PAYMENT_CREATED', 'transaction', $id, $num['doc_no'], null, self::snapshot($data, $plan), $pdo);
            if ($submit) {
                TransactionFlow::move($pdo, $request, $actor, ['id' => $id, 'doc_no' => $num['doc_no'], 'status' => 'DRAFT'], 'MENUNGGU_VALIDASI', null, 'PAYMENT_SUBMITTED');
            }
            return $id;
        });
    }

    /**
     * Ubah pembayaran yang masih DRAFT (hanya pembuatnya); alokasi dihitung ulang. Bila $submit, langsung diajukan.
     * @param array<string,mixed> $data hasil parse()
     * @param array{id:int,username:string,roles:array<int,string>,team_id?:?int} $actor
     * @param string $version nilai updated_at saat formulir dibuka (deteksi edit bersamaan)
     */
    public static function update(Request $request, array $actor, int $id, array $data, string $version, bool $submit): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $data, $version, $submit): void {
            $trx = TransactionFlow::lockOwned($pdo, $actor, $id, $version, 'ANGSURAN');
            if ($trx['status'] !== 'DRAFT') {
                throw RuleViolation::field('_form', 'Hanya draft yang bisa diubah. Transaksi ini sudah ' . TransactionFlow::statusPhrase((string) $trx['status']) . '.');
            }
            $plan      = self::plan($pdo, $actor, $data, $id);
            $oldAlloc  = self::storedAllocations($pdo, $id);
            $before    = self::snapshot(self::rowData($trx), ['ctx' => ['team_id' => (int) $trx['team_id']], 'allocations' => $oldAlloc]);
            $after     = self::snapshot($data, $plan);
            $changed   = array_keys(array_filter($after, static fn ($v, $k): bool => json_encode($before[$k] ?? null) !== json_encode($v), ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                $pdo->prepare('UPDATE transactions SET member_id = ?, team_id = ?, period_month_id = ?, trx_date = ?, amount = ?, description = ?, alloc_manual = ? WHERE id = ?')
                    ->execute([$data['member_id'], $plan['ctx']['team_id'], $data['period_month_id'], $data['trx_date'], $data['amount'], $data['description'], empty($data['manual']) ? 0 : 1, $id]);
                self::writeAllocations($pdo, $id, $plan['allocations']);
                NoteService::sync($pdo, $id);
                AuditLog::record($request, $actor, 'PAYMENT_UPDATED', 'transaction', $id, (string) $trx['doc_no'],
                    array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)), $pdo);
            }
            if ($submit) {
                TransactionFlow::move($pdo, $request, $actor, $trx, 'MENUNGGU_VALIDASI', null, 'PAYMENT_SUBMITTED');
            }
        });
    }

    /**
     * Ubah pembayaran yang MENUNGGU VALIDASI (validator); pembagian ke cicilan dihitung ulang. Status tetap menunggu validasi;
     * yang berubah tercatat di audit dan riwayat.
     * @param array<string,mixed> $data hasil parse()
     * @param array{id:int,username:string,roles:array<int,string>,team_id?:?int} $actor
     * @return bool false bila tidak ada yang berubah
     */
    public static function revise(Request $request, array $actor, int $id, array $data, string $version): bool
    {
        return (bool) Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $data, $version): bool {
            $trx = TransactionFlow::lockPendingForRevision($pdo, $actor, $id, $version, 'ANGSURAN');
            $res = self::applyRevision($pdo, $actor, $trx, $data, false);
            if ($res === null) {
                return false;
            }
            AuditLog::record($request, $actor, 'PAYMENT_REVISED', 'transaction', $id, (string) $trx['doc_no'],
                array_intersect_key($res['before'], array_flip($res['changed'])), array_intersect_key($res['after'], array_flip($res['changed'])), $pdo);
            TransactionFlow::recordRevision($pdo, $actor, $id, $res['changed']);
            return true;
        });
    }

    /**
     * Inti perubahan pembayaran yang sudah diajukan (validator untuk yang MENUNGGU, Superadmin untuk yang DISETUJUI): pembagian ke
     * cicilan dihitung ulang tanpa memperhitungkan alokasi pembayaran ini sendiri, lalu ditulis lewat jalan memutar yang sah.
     * Wajib di dalam transaksi database pemanggil, dengan baris transaksi sudah terkunci.
     * @param array<string,mixed> $trx @param array<string,mixed> $data hasil parse()
     * @param array{id:int,roles:array<int,string>,team_id?:?int} $actor
     * @return array{before:array<string,mixed>,after:array<string,mixed>,changed:array<int,string>}|null null bila tidak ada yang berubah
     */
    public static function applyRevision(\PDO $pdo, array $actor, array $trx, array $data, bool $approved): ?array
    {
        $id      = (int) $trx['id'];
        // Bulan dan tanggal yang tidak diubah tidak diperiksa lagi (bulan itu bisa saja sudah ditutup sejak pembayaran diajukan).
        $plan    = self::plan($pdo, $actor, $data + ['_existing' => ['period_month_id' => (int) $trx['period_month_id'], 'trx_date' => (string) $trx['trx_date']]], $id);
        $before  = self::snapshot(self::rowData($trx), ['ctx' => ['team_id' => (int) $trx['team_id']], 'allocations' => self::storedAllocations($pdo, $id)]);
        $after   = self::snapshot($data, $plan);
        $changed = array_keys(array_filter($after, static fn ($v, $k): bool => json_encode($before[$k] ?? null) !== json_encode($v), ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return null;
        }
        TransactionFlow::revising($pdo, $id, static function () use ($pdo, $id, $data, $plan): void {
            $pdo->prepare('UPDATE transactions SET member_id = ?, team_id = ?, period_month_id = ?, trx_date = ?, amount = ?, description = ?, alloc_manual = ? WHERE id = ?')
                ->execute([$data['member_id'], $plan['ctx']['team_id'], $data['period_month_id'], $data['trx_date'], $data['amount'], $data['description'], empty($data['manual']) ? 0 : 1, $id]);
            self::writeAllocations($pdo, $id, $plan['allocations']);
        }, $approved);
        NoteService::sync($pdo, $id);
        return ['before' => $before, 'after' => $after, 'changed' => $changed];
    }

    /**
     * Ajukan draft ke validasi. Semua aturan dan PEMBAGIAN dihitung ulang dengan keadaan terkini (pembayaran lain
     * mungkin sudah disetujui atau dicadangkan sejak draft dibuat); rincian tidak bisa diubah lagi setelah ini.
     * @param array{id:int,username:string,roles:array<int,string>,team_id?:?int} $actor
     */
    public static function submit(Request $request, array $actor, int $id, string $version): void
    {
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $version): void {
            $trx = TransactionFlow::lockOwned($pdo, $actor, $id, $version, 'ANGSURAN');
            if ($trx['status'] !== 'DRAFT') {
                throw RuleViolation::field('_form', 'Transaksi ini sudah ' . TransactionFlow::statusPhrase((string) $trx['status']) . ', tidak bisa diajukan lagi.');
            }
            $old  = self::storedAllocations($pdo, $id);
            $data = self::rowData($trx) + ['confirm_duplicate' => true, 'picks' => []];
            if ($data['manual']) {
                // Cicilan yang dipilih pencatat dipertahankan apa adanya; bila ruangnya sudah berubah, pengajuan ditolak (tidak dibagi ulang diam-diam).
                foreach ($old as $a) {
                    $data['picks'][$a['installment_id']] = $a['amount'];
                }
            }
            $plan = self::plan($pdo, $actor, $data, $id);

            if (json_encode($old) !== json_encode(self::compact($plan['allocations']))) {
                self::writeAllocations($pdo, $id, $plan['allocations']);
                AuditLog::record($request, $actor, 'PAYMENT_REALLOCATED', 'transaction', $id, (string) $trx['doc_no'], ['allocations' => $old], ['allocations' => self::compact($plan['allocations'])], $pdo);
            }
            TransactionFlow::move($pdo, $request, $actor, $trx, 'MENUNGGU_VALIDASI', null, 'PAYMENT_SUBMITTED');
        });
    }

    /**
     * Batalkan draft atau pembayaran yang menunggu validasi, dengan alasan. Cicilan yang dicadangkan terlepas.
     * @param array{id:int,username:string,roles:array<int,string>,team_id?:?int} $actor
     */
    public static function cancel(Request $request, array $actor, int $id, string $reason, string $version): void
    {
        TransactionFlow::cancel($request, $actor, $id, $reason, $version, 'ANGSURAN', 'PAYMENT_CANCELLED');
    }

    // ------------------------------------------------------------------ aturan dan alokasi

    /**
     * @param array<string,mixed> $data
     * @param array{id:int,roles:array<int,string>,team_id?:?int} $actor
     * @return array{ctx:array<string,mixed>,allocations:array<int,array<string,mixed>>}
     */
    private static function plan(\PDO $pdo, array $actor, array $data, ?int $exceptId): array
    {
        $ctx = TransactionFlow::assertRecordable($pdo, $actor, $data);

        // Mode pilih cicilan tidak memakai penjaga "jumlah sama": tiap cicilan hanya bisa dibayar sebesar sisanya (pembayaran lain yang disetujui
        // atau menunggu sudah mengurangi sisa itu), jadi pembayaran ganda atas cicilan yang sama mustahil dan dua cicilan berbeda boleh bernilai sama.
        if (empty($data['confirm_duplicate']) && empty($data['manual'])) {
            $stmt = $pdo->prepare("SELECT doc_no FROM transactions
                                   WHERE type = 'ANGSURAN' AND member_id = ? AND period_month_id = ? AND amount = ? AND reverses_id IS NULL
                                     AND deleted_at IS NULL AND status IN ('DRAFT','MENUNGGU_VALIDASI','DISETUJUI') AND id <> ? LIMIT 1");
            $stmt->execute([$ctx['member_id'], (int) $data['period_month_id'], (int) $data['amount'], $exceptId ?? 0]);
            $dup = $stmt->fetchColumn();
            if ($dup !== false) {
                throw RuleViolation::field('duplicate', "Pembayaran yang sama persis (anggota, bulan, jumlah) sudah ada: {$dup}. Centang konfirmasi bila ini memang pembayaran terpisah.");
            }
        }
        $allocations = !empty($data['manual'])
            ? self::allocateSelected($pdo, $ctx['member_id'], $ctx['month'], (array) ($data['picks'] ?? []), $exceptId)
            : self::allocate($pdo, $ctx['member_id'], $ctx['month'], (int) $data['amount'], $exceptId);
        return ['ctx' => $ctx, 'allocations' => $allocations];
    }

    /**
     * Cicilan yang masih punya sisa untuk dibayar anggota ini pada bulan tertentu, paling tua dulu.
     * Memperhitungkan pembayaran DISETUJUI dan pembayaran lain yang MENUNGGU validasi (dicadangkan).
     *
     * @return array<int,array{installment_id:int,loan_id:int,loan_no:string,seq:int,due_month:string,room:int,amount_due:int,paid:int,reserved:int,principal:int,total_interest:int,tenor:int,loan_date:string}>
     */
    public static function payableInstallments(\PDO $pdo, int $memberId, string $monthDate, ?int $exceptTrxId): array
    {
        $stmt = $pdo->prepare("SELECT li.id AS installment_id, li.loan_id, lt.doc_no AS loan_no, li.seq, pm.month_date AS due_month,
                                      li.amount_due - COALESCE(ap.amt, 0) - COALESCE(rp.amt, 0) AS room,
                                      li.amount_due, COALESCE(ap.amt, 0) AS paid, COALESCE(rp.amt, 0) AS reserved,
                                      b.principal, b.total_interest, ln.tenor_months, lt.trx_date AS loan_date
                               FROM v_loan_balances b
                               JOIN loans ln ON ln.id = b.loan_id
                               JOIN loan_installments li ON li.loan_id = b.loan_id
                               JOIN period_months pm ON pm.id = li.due_month_id
                               JOIN transactions lt ON lt.id = b.transaction_id
                               JOIN period_months lpm ON lpm.id = lt.period_month_id
                               LEFT JOIN (SELECT ip.installment_id, SUM(ip.amount) AS amt FROM installment_payments ip
                                          JOIN transactions pt ON pt.id = ip.transaction_id AND pt.status = 'DISETUJUI' AND pt.deleted_at IS NULL AND pt.id <> ?   /* pembayaran yang sedang diubah tidak menghitung dirinya sendiri */
                                          GROUP BY ip.installment_id) ap ON ap.installment_id = li.id
                               LEFT JOIN (SELECT ip.installment_id, SUM(ip.amount) AS amt FROM installment_payments ip
                                          JOIN transactions pt ON pt.id = ip.transaction_id AND pt.status = 'MENUNGGU_VALIDASI' AND pt.deleted_at IS NULL AND pt.id <> ?
                                          WHERE ip.amount > 0   /* pembalik yang menunggu (alokasi negatif) tidak melonggarkan cadangan */
                                          GROUP BY ip.installment_id) rp ON rp.installment_id = li.id
                               WHERE b.member_id = ? AND lpm.month_date < ?
                               HAVING room > 0
                               ORDER BY pm.month_date, li.loan_id, li.seq");
        $stmt->execute([$exceptTrxId ?? 0, $exceptTrxId ?? 0, $memberId, $monthDate]);
        return array_map(static fn (array $r): array => [
            'installment_id' => (int) $r['installment_id'], 'loan_id' => (int) $r['loan_id'], 'loan_no' => (string) $r['loan_no'],
            'seq' => (int) $r['seq'], 'due_month' => (string) $r['due_month'], 'room' => (int) $r['room'],
            'amount_due' => (int) $r['amount_due'], 'paid' => (int) $r['paid'], 'reserved' => (int) $r['reserved'],
            'principal' => (int) $r['principal'], 'total_interest' => (int) $r['total_interest'], 'tenor' => (int) $r['tenor_months'], 'loan_date' => (string) $r['loan_date'],
        ], $stmt->fetchAll());
    }

    /**
     * Tagihan angsuran anggota pada suatu bulan: total sisa cicilan yang jatuh tempo SAMPAI bulan itu (termasuk tunggakan bulan-bulan
     * sebelumnya), sesudah dikurangi pembayaran yang sudah disetujui dan yang sedang menunggu validasi. Pembayaran $exceptTrxId
     * (yang sedang diperiksa/diubah) tidak ikut mengurangi. Dasar pemberitahuan kekurangan; tidak mengubah apa pun.
     *
     * `items` = SEMUA cicilan yang bisa dibayar (satu baris per cicilan) untuk daftar pilihan di formulir Bayar Angsuran.
     *
     * @return array{month:string,month_label:string,tagihan:int,outstanding:int,lines:array<int,array{loan_no:string,seq:int,due_month:string,room:int}>,items:array<int,array<string,mixed>>}
     */
    public static function dueSummary(\PDO $pdo, int $memberId, string $monthDate, ?int $exceptTrxId): array
    {
        $tagihan = 0;
        $outstanding = 0;
        $lines = [];
        $items = [];
        foreach (self::payableInstallments($pdo, $memberId, $monthDate, $exceptTrxId) as $r) {
            $outstanding += $r['room'];
            if ($r['due_month'] <= $monthDate) {
                $tagihan += $r['room'];
                $lines[] = ['loan_no' => $r['loan_no'], 'seq' => $r['seq'], 'due_month' => $r['due_month'], 'room' => $r['room']];
            }
            $items[] = self::item($r, $monthDate);
        }
        return ['month' => $monthDate, 'month_label' => month_label($monthDate), 'tagihan' => $tagihan, 'outstanding' => $outstanding, 'lines' => $lines, 'items' => $items];
    }

    /**
     * Tagihan untuk formulir/riwayat: cakupan anggota dan bulan diperiksa sama seperti saat mencatat (Ketua Regu hanya anggota regunya),
     * jadi tidak membuka data anggota lain. @param array{id:int,roles:array<int,string>,team_id?:?int} $actor
     * @return array{month:string,month_label:string,tagihan:int,outstanding:int,lines:array<int,array{loan_no:string,seq:int,due_month:string,room:int}>}
     */
    public static function dueSummaryFor(array $actor, int $memberId, int $monthId, ?int $exceptTrxId = null): array
    {
        return Database::transaction(static function (\PDO $pdo) use ($actor, $memberId, $monthId, $exceptTrxId): array {
            $ctx = TransactionFlow::assertRecordable($pdo, $actor, ['member_id' => $memberId, 'period_month_id' => $monthId, 'trx_date' => date('Y-m-d')], true);
            return self::dueSummary($pdo, $ctx['member_id'], $ctx['month'], $exceptTrxId);
        });
    }

    /**
     * Satu cicilan sebagai baris pilihan di formulir: asal pinjaman, pokok, cicilan ke-berapa, angsuran, bagian bunganya, sisa, dan status.
     * Bagian bunga hanya keterangan (angsuran dibagi sebanding pokok : bunga pinjamannya); tidak mengubah angsuran atau rumus bunga.
     * @param array<string,mixed> $r baris payableInstallments
     * @return array<string,mixed>
     */
    private static function item(array $r, string $monthDate): array
    {
        $due      = (int) $r['amount_due'];
        $total    = (int) $r['principal'] + (int) $r['total_interest'];
        $interest = $total > 0 ? (int) round($due * (int) $r['total_interest'] / $total) : 0;
        $partial  = (int) $r['paid'] > 0 || (int) $r['reserved'] > 0;
        $timing   = $r['due_month'] < $monthDate ? 'menunggak' : ($r['due_month'] === $monthDate ? 'jatuh tempo' : 'belum jatuh tempo');
        return [
            'installment_id' => (int) $r['installment_id'], 'loan_id' => (int) $r['loan_id'], 'loan_no' => (string) $r['loan_no'],
            'loan_date' => (string) $r['loan_date'], 'loan_date_label' => date('j', strtotime((string) $r['loan_date'])) . ' ' . month_label(substr((string) $r['loan_date'], 0, 7) . '-01'),
            'principal' => (int) $r['principal'], 'tenor' => (int) $r['tenor'], 'seq' => (int) $r['seq'],
            'due_month' => (string) $r['due_month'], 'due_label' => month_label((string) $r['due_month']),
            'amount_due' => $due, 'principal_part' => $due - $interest, 'interest_part' => $interest,
            'paid' => (int) $r['paid'], 'reserved' => (int) $r['reserved'], 'room' => (int) $r['room'],
            'timing' => $timing,
            'status' => $partial ? 'Dibayar sebagian' : 'Belum dibayar',
        ];
    }

    /** Kekurangan pembayaran terhadap tagihan (0 bila cukup atau lebih). */
    public static function shortfall(int $tagihan, int $paid): int
    {
        return max(0, $tagihan - $paid);
    }

    /** Kalimat pemberitahuan kekurangan yang sama di formulir, pesan setelah simpan, dan halaman detail. */
    public static function shortfallMessage(int $shortfall): string
    {
        return 'Pembayaran belum mencukupi tagihan. Masih terdapat kekurangan sebesar Rp' . number_format($shortfall, 0, ',', '.') . '.';
    }

    /**
     * Bagikan $amount ke cicilan paling tua dulu. Jumlah hasil bagi SELALU = $amount, atau melempar RuleViolation.
     * @return array<int,array{installment_id:int,loan_no:string,seq:int,due_month:string,amount:int}>
     */
    public static function allocate(\PDO $pdo, int $memberId, string $monthDate, int $amount, ?int $exceptTrxId): array
    {
        $rows = self::payableInstallments($pdo, $memberId, $monthDate, $exceptTrxId);
        if ($rows === []) {
            throw RuleViolation::field('amount', 'Anggota ini tidak punya cicilan yang bisa dibayar pada ' . month_label($monthDate) . '. Pinjaman yang dicairkan bulan ini baru bisa dibayar bulan berikutnya, dan pinjaman harus sudah disetujui.');
        }
        $total = array_sum(array_column($rows, 'room'));
        if ($amount > $total) {
            throw RuleViolation::field('amount', 'Melebihi sisa tagihan yang bisa dibayar (' . Money::format($total) . '). Kelebihan bayar tidak diterima; kurangi jumlahnya.');
        }
        $left = $amount;
        $out  = [];
        foreach ($rows as $r) {
            if ($left <= 0) {
                break;
            }
            $take  = min($r['room'], $left);
            $out[] = ['installment_id' => $r['installment_id'], 'loan_no' => $r['loan_no'], 'seq' => $r['seq'], 'due_month' => $r['due_month'], 'amount' => $take];
            $left -= $take;
        }
        return $out;
    }

    /**
     * Bayar cicilan yang DIPILIH (id cicilan => jumlah). Setiap cicilan harus termasuk yang bisa dibayar anggota ini pada bulan itu
     * (pinjaman disetujui, dicairkan sebelum bulan itu, masih punya ruang setelah pembayaran lain yang disetujui/menunggu) dan jumlahnya
     * tidak boleh melebihi sisa tagihan cicilan itu. Hasilnya urut jatuh tempo; tiap cicilan tetap punya catatan pembayarannya sendiri.
     * @param array<int,int> $picks
     * @return array<int,array{installment_id:int,loan_no:string,seq:int,due_month:string,amount:int}>
     */
    public static function allocateSelected(\PDO $pdo, int $memberId, string $monthDate, array $picks, ?int $exceptTrxId): array
    {
        if ($picks === []) {
            throw RuleViolation::field('inst', 'Pilih minimal satu cicilan yang akan dibayar.');
        }
        $byId = [];
        foreach (self::payableInstallments($pdo, $memberId, $monthDate, $exceptTrxId) as $r) {
            $byId[$r['installment_id']] = $r;
        }
        $out = [];
        foreach ($picks as $id => $amount) {
            $r = $byId[(int) $id] ?? null;
            if ($r === null) {
                throw RuleViolation::field('inst', 'Ada cicilan yang dipilih yang tidak bisa dibayar pada ' . month_label($monthDate) . ' (sudah lunas, sudah dicadangkan pembayaran lain, bukan milik anggota ini, atau pinjamannya baru cair bulan ini). Muat ulang daftar tagihan lalu pilih lagi.');
            }
            if ($amount <= 0) {
                throw RuleViolation::field('inst', 'Jumlah bayar harus lebih dari nol.');
            }
            if ($amount > $r['room']) {
                throw RuleViolation::field('inst', $r['loan_no'] . ' cicilan ke-' . $r['seq'] . ': jumlah ' . Money::format((int) $amount) . ' melebihi sisa tagihan ' . Money::format($r['room']) . '. Kelebihan bayar tidak diterima.');
            }
            $out[] = ['installment_id' => $r['installment_id'], 'loan_no' => $r['loan_no'], 'seq' => $r['seq'], 'due_month' => $r['due_month'], 'amount' => (int) $amount, 'loan_id' => $r['loan_id']];
        }
        usort($out, static fn (array $a, array $b): int => [$a['due_month'], $a['loan_id'], $a['seq']] <=> [$b['due_month'], $b['loan_id'], $b['seq']]);
        return array_map(static function (array $a): array {
            unset($a['loan_id']);
            return $a;
        }, $out);
    }

    // ------------------------------------------------------------------ internal

    /** @param array<int,array<string,mixed>> $allocations */
    private static function writeAllocations(\PDO $pdo, int $trxId, array $allocations): void
    {
        $pdo->prepare('DELETE FROM installment_payments WHERE transaction_id = ?')->execute([$trxId]);
        $ins = $pdo->prepare('INSERT INTO installment_payments (transaction_id, installment_id, amount) VALUES (?,?,?)');
        foreach ($allocations as $a) {
            $ins->execute([$trxId, $a['installment_id'], $a['amount']]);
        }
    }

    /** @return array<int,array{installment_id:int,amount:int}> */
    private static function storedAllocations(\PDO $pdo, int $trxId): array
    {
        $stmt = $pdo->prepare('SELECT ip.installment_id, ip.amount FROM installment_payments ip
                               JOIN loan_installments li ON li.id = ip.installment_id
                               JOIN period_months pm ON pm.id = li.due_month_id
                               WHERE ip.transaction_id = ? ORDER BY pm.month_date, li.loan_id, li.seq');
        $stmt->execute([$trxId]);
        return array_map(static fn (array $r): array => ['installment_id' => (int) $r['installment_id'], 'amount' => (int) $r['amount']], $stmt->fetchAll());
    }

    /**
     * @param array<int,array<string,mixed>> $allocations
     * @return array<int,array{installment_id:int,amount:int}>
     */
    private static function compact(array $allocations): array
    {
        return array_map(static fn (array $a): array => ['installment_id' => (int) $a['installment_id'], 'amount' => (int) $a['amount']], $allocations);
    }

    /**
     * @param array<string,mixed> $trx
     * @return array<string,mixed>
     */
    private static function rowData(array $trx): array
    {
        return [
            'member_id' => (int) $trx['member_id'], 'period_month_id' => (int) $trx['period_month_id'], 'amount' => (int) $trx['amount'],
            'trx_date' => (string) $trx['trx_date'], 'description' => $trx['description'], 'manual' => !empty($trx['alloc_manual']),
        ];
    }

    /**
     * Isi pembayaran untuk audit (satu bentuk untuk sebelum/sesudah agar mudah dibandingkan).
     * @param array<string,mixed> $data @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    private static function snapshot(array $data, array $plan): array
    {
        return [
            'member_id' => (int) $data['member_id'], 'team_id' => (int) $plan['ctx']['team_id'], 'period_month_id' => (int) $data['period_month_id'],
            'amount' => (int) $data['amount'], 'trx_date' => (string) $data['trx_date'], 'description' => $data['description'] ?? null,
            'manual' => !empty($data['manual']),
            'allocations' => self::compact((array) $plan['allocations']),
        ];
    }
}
