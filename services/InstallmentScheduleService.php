<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Jadwal Cicilan: kewajiban pembayaran pinjaman, per pinjaman dan per cicilan. HANYA MEMBACA.
 *
 * Tidak ada tabel atau saldo baru. Seluruh angka berasal dari struktur existing, jadi tidak mungkin ada hitungan ganda:
 *   - jadwal                : loan_installments (nominal cicilan, hasil rumus pinjaman saat pencairan) + due_date
 *   - tanggal jatuh tempo   : v_installment_status.due_date (tanggal nyata; pinjaman lama = akhir bulan jatuh tempo), aturan DueSchedule
 *   - dibayar / sisa cicilan: v_installment_status (HANYA alokasi pembayaran berstatus DISETUJUI dan belum dihapus; pembayaran yang
 *                             masih menunggu validasi, ditolak, dibatalkan, atau dihapus tidak mengurangi; pembalik bernilai negatif)
 *   - pinjaman              : v_loan_balances (pencairan DISETUJUI dan belum dibalik): total tagihan, terbayar, sisa, Lunas/Aktif
 *   - regu / ketua regu     : keanggotaan regu SAAT INI (member_team_assignments.valid_to IS NULL)
 * Pembayaran, validasi, pembalikan, atau penghapusan mengubah transaksi di sumbernya; halaman ini selalu dihitung ulang dari sana.
 *
 * Status cicilan (dari tanggal jatuh tempo dan sisa kewajiban):
 *   sisa 0 -> Sudah Dibayar | jatuh tempo lewat -> Terlambat | hari ini -> Jatuh Tempo Hari Ini |
 *   1 sampai WINDOW_DAYS hari lagi -> Segera Jatuh Tempo | selebihnya -> Belum Jatuh Tempo.
 * Status pinjaman: Lunas bila sisa pinjaman 0; selain itu = status cicilan terlama yang belum lunas.
 *
 * Cakupan data dipaksa di SQL (Scope::memberCondition, sumber 'transaction'): Superadmin semua, Ketua Regu anggota regunya, Anggota dirinya.
 */
final class InstallmentScheduleService
{
    public const WINDOW_DAYS = DueNotificationService::WINDOW_DAYS;
    public const PER_PAGE    = 25;
    public const PER_PAGE_INSTALLMENT = 50;

    public const BELUM = 'BELUM', SEGERA = 'SEGERA', HARI_INI = 'HARI_INI', TERLAMBAT = 'TERLAMBAT', SUDAH = 'SUDAH', LUNAS = 'LUNAS';

    public const LABELS = [
        self::BELUM => 'Belum Jatuh Tempo', self::SEGERA => 'Segera Jatuh Tempo', self::HARI_INI => 'Jatuh Tempo Hari Ini',
        self::TERLAMBAT => 'Terlambat', self::SUDAH => 'Sudah Dibayar', self::LUNAS => 'Lunas',
    ];
    /** Kelas lencana (lihat CSS .badge--*). */
    public const BADGES = [
        self::BELUM => 'draft', self::SEGERA => 'menunggu-validasi', self::HARI_INI => 'menunggu-validasi',
        self::TERLAMBAT => 'ditolak', self::SUDAH => 'disetujui', self::LUNAS => 'disetujui',
    ];
    private const TRX_STATUS = [
        'DRAFT' => 'Draft', 'MENUNGGU_VALIDASI' => 'Menunggu validasi', 'DISETUJUI' => 'Disetujui', 'DITOLAK' => 'Ditolak', 'DIBATALKAN' => 'Dibatalkan',
    ];

    /** Status cicilan dari tanggal jatuh tempo dan sisa. @return array{key:string,days:int} days > 0 terlambat, < 0 menuju jatuh tempo */
    public static function installmentStatus(string $dueDate, int $remaining, ?string $today = null): array
    {
        $s = DueSchedule::status($dueDate, $remaining, $today);
        return match ($s['key']) {
            DueSchedule::LUNAS     => ['key' => self::SUDAH, 'days' => 0],
            DueSchedule::TERLAMBAT => ['key' => self::TERLAMBAT, 'days' => $s['days']],
            DueSchedule::HARI_INI  => ['key' => self::HARI_INI, 'days' => 0],
            default                => ['key' => $s['days'] >= -self::WINDOW_DAYS ? self::SEGERA : self::BELUM, 'days' => $s['days']],
        };
    }

    /**
     * Saringan dari query string, dibersihkan dan dibatasi.
     * @param array<string,mixed> $q @param array<string,mixed>|null $user
     * @return array{q:string,anggota:int,team:int,ketua:int,status:string,dari:string,sampai:string,view:string,page:int}
     */
    public static function filters(array $q, ?array $user): array
    {
        $q    = array_map(static fn (mixed $v): mixed => is_scalar($v) ? $v : '', $q);
        $date = static function (mixed $v): string {
            $v = trim((string) $v);
            $d = \DateTime::createFromFormat('!Y-m-d', $v);
            return $d !== false && $d->format('Y-m-d') === $v ? $v : '';
        };
        $view   = ($q['tampilan'] ?? '') === 'cicilan' ? 'cicilan' : 'pinjaman';
        $status = (string) ($q['status'] ?? '');
        if (!isset(self::LABELS[$status]) || ($view === 'pinjaman' && $status === self::SUDAH) || ($view === 'cicilan' && $status === self::LUNAS)) {
            $status = '';
        }
        $from = $date($q['dari'] ?? '');
        $to   = $date($q['sampai'] ?? '');
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        $all = Scope::level($user, 'transaction') === Scope::ALL;
        return [
            'q' => mb_substr(clean_text($q['q'] ?? ''), 0, 60), 'anggota' => max(0, (int) ($q['anggota'] ?? 0)),
            'team' => $all ? max(0, (int) ($q['regu'] ?? 0)) : 0, 'ketua' => $all ? max(0, (int) ($q['ketua'] ?? 0)) : 0,
            'status' => $status, 'dari' => $from, 'sampai' => $to, 'view' => $view, 'page' => max(1, (int) ($q['page'] ?? 1)),
        ];
    }

    /** Pilihan Ketua Regu (anggota yang memimpin regu aktif) untuk saringan; hanya cakupan seluruh koperasi. @return array<int,array{id:int,name:string}> */
    public static function leaders(?array $user): array
    {
        if (Scope::level($user, 'transaction') !== Scope::ALL) {
            return [];
        }
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']], Database::select(
            'SELECT DISTINCT lm.id, lm.name FROM team_leaders tl JOIN members lm ON lm.id = tl.leader_member_id WHERE tl.is_active = 1 ORDER BY lm.name'
        ));
    }

    /**
     * Semua cicilan dalam cakupan dan saringan anggota/regu/ketua/pencarian (belum disaring status dan tanggal), dikelompokkan per pinjaman.
     * @param array<string,mixed>|null $user @param array<string,mixed> $f
     * @return array<int,array<string,mixed>> loan_id => pinjaman dengan 'items' (cicilan berurutan)
     */
    private static function loans(?array $user, array $f, ?int $onlyLoan = null): array
    {
        [$scope, $params] = Scope::memberCondition($user, 'm.id', 'transaction');
        $where = ['m.deleted_at IS NULL', "({$scope})"];
        if ($onlyLoan !== null) {
            $where[]  = 's.loan_id = ?';
            $params[] = $onlyLoan;
        }
        if ((int) ($f['anggota'] ?? 0) > 0) {
            $where[]  = 'm.id = ?';
            $params[] = (int) $f['anggota'];
        }
        if ((int) ($f['team'] ?? 0) > 0) {
            $where[]  = 'a.team_id = ?';
            $params[] = (int) $f['team'];
        }
        if ((int) ($f['ketua'] ?? 0) > 0) {
            $where[]  = 'tl.leader_member_id = ?';
            $params[] = (int) $f['ketua'];
        }
        $q = (string) ($f['q'] ?? '');
        if ($q !== '') {
            $like     = '%' . Pagination::likeEscape($q) . '%';
            $where[]  = "(m.name LIKE ? ESCAPE '\\\\' OR m.member_no LIKE ? ESCAPE '\\\\' OR b.loan_no LIKE ? ESCAPE '\\\\')";
            array_push($params, $like, $like, $like);
        }
        $rows = Database::select(
            "SELECT s.installment_id, s.loan_id, s.seq, s.amount_due, s.paid_amount, s.remaining_amount, s.due_date,
                    b.loan_no, b.transaction_id AS loan_trx_id, b.member_id, b.principal, b.total_interest, b.total_due, b.paid, b.outstanding,
                    ln.tenor_months, ln.rate_pct_month, ln.disbursed_on,
                    m.name AS member_name, m.member_no, a.team_id, tl.name AS team_name, lm.name AS leader_name,
                    (SELECT MAX(pt.trx_date) FROM installment_payments ip
                       JOIN transactions pt ON pt.id = ip.transaction_id AND pt.status = 'DISETUJUI' AND pt.deleted_at IS NULL AND pt.reverses_id IS NULL
                      WHERE ip.installment_id = s.installment_id AND ip.amount > 0) AS last_paid_on,
                    (SELECT COALESCE(SUM(ip.amount), 0) FROM installment_payments ip
                       JOIN transactions pt ON pt.id = ip.transaction_id AND pt.status = 'MENUNGGU_VALIDASI' AND pt.deleted_at IS NULL AND pt.reverses_id IS NULL
                      WHERE ip.installment_id = s.installment_id) AS pending_amount
             FROM v_installment_status s
             JOIN v_loan_balances b ON b.loan_id = s.loan_id
             JOIN loans ln ON ln.id = s.loan_id
             JOIN members m ON m.id = b.member_id
             LEFT JOIN member_team_assignments a ON a.member_id = m.id AND a.valid_to IS NULL
             LEFT JOIN team_leaders tl ON tl.id = a.team_id
             LEFT JOIN members lm ON lm.id = tl.leader_member_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY b.loan_id, s.seq',
            $params
        );
        $today = date('Y-m-d');
        $out   = [];
        foreach ($rows as $r) {
            $id = (int) $r['loan_id'];
            if (!isset($out[$id])) {
                $out[$id] = [
                    'loan_id' => $id, 'loan_no' => (string) $r['loan_no'], 'loan_trx_id' => (int) $r['loan_trx_id'], 'member_id' => (int) $r['member_id'],
                    'member_name' => (string) $r['member_name'], 'member_no' => (string) $r['member_no'],
                    'team_id' => $r['team_id'] === null ? null : (int) $r['team_id'], 'team_name' => (string) ($r['team_name'] ?? '-'), 'leader_name' => (string) ($r['leader_name'] ?? '-'),
                    'disbursed_on' => (string) $r['disbursed_on'], 'principal' => (int) $r['principal'], 'interest' => (int) $r['total_interest'], 'total_due' => (int) $r['total_due'],
                    'rate' => (float) $r['rate_pct_month'], 'tenor' => (int) $r['tenor_months'], 'paid' => (int) $r['paid'], 'outstanding' => (int) $r['outstanding'],
                    'items' => [],
                ];
            }
            $remaining = (int) $r['remaining_amount'];
            $st        = self::installmentStatus((string) $r['due_date'], $remaining, $today);
            $out[$id]['items'][] = [
                'installment_id' => (int) $r['installment_id'], 'seq' => (int) $r['seq'], 'due_date' => (string) $r['due_date'], 'amount_due' => (int) $r['amount_due'],
                'paid' => (int) $r['paid_amount'], 'remaining' => $remaining, 'status' => $st['key'], 'days' => $st['days'],
                'last_paid_on' => $r['last_paid_on'] === null || (int) $r['paid_amount'] <= 0 ? null : (string) $r['last_paid_on'],
                'pending' => (int) $r['pending_amount'], 'partial' => (int) $r['paid_amount'] > 0 && $remaining > 0,
            ];
        }
        foreach ($out as &$l) {
            $l['installment'] = $l['items'][0]['amount_due'] ?? 0;   // cicilan per bulan (cicilan terakhir menyerap sisa pembulatan)
            $next = null;
            foreach ($l['items'] as $it) {
                if ($it['remaining'] > 0) {
                    $next = $it;
                    break;
                }
            }
            $l['next']   = $next;
            $l['status'] = $l['outstanding'] <= 0 ? self::LUNAS : ($next['status'] ?? self::LUNAS);
            $l['late']   = count(array_filter($l['items'], static fn (array $i): bool => $i['status'] === self::TERLAMBAT));
            $l['soon']   = count(array_filter($l['items'], static fn (array $i): bool => $i['status'] === self::SEGERA));
            $l['today']  = count(array_filter($l['items'], static fn (array $i): bool => $i['status'] === self::HARI_INI));
        }
        unset($l);
        return $out;
    }

    /**
     * Halaman daftar: baris yang tampil (per pinjaman atau per cicilan), ringkasan, dan paginasi.
     * @param array<string,mixed>|null $user @param array<string,mixed> $f hasil filters()
     * @return array{rows:array<int,array<string,mixed>>,summary:array<string,int>,pager:array<string,int>}
     */
    public static function page(?array $user, array $f, bool $all = false): array
    {
        $loans   = self::loans($user, $f);
        $inRange = static fn (array $i): bool => ($f['dari'] === '' || $i['due_date'] >= $f['dari']) && ($f['sampai'] === '' || $i['due_date'] <= $f['sampai']);
        $rows    = [];
        $keep    = [];   // pinjaman yang tampil (untuk ringkasan)
        if ($f['view'] === 'cicilan') {
            foreach ($loans as $id => $l) {
                foreach ($l['items'] as $i) {
                    if (!$inRange($i)) {
                        continue;
                    }
                    if ($f['status'] === self::LUNAS ? false : ($f['status'] !== '' && $i['status'] !== $f['status'])) {
                        continue;
                    }
                    $rows[]    = $i + ['loan' => $l];
                    $keep[$id] = $l;
                }
            }
            usort($rows, static fn (array $a, array $b): int => [$a['due_date'], $a['loan']['member_name'], $a['loan']['loan_id'], $a['seq']] <=> [$b['due_date'], $b['loan']['member_name'], $b['loan']['loan_id'], $b['seq']]);
        } else {
            foreach ($loans as $id => $l) {
                if ($f['status'] !== '' && $l['status'] !== $f['status']) {
                    continue;
                }
                if (($f['dari'] !== '' || $f['sampai'] !== '') && array_filter($l['items'], $inRange) === []) {
                    continue;
                }
                $rows[]    = $l;
                $keep[$id] = $l;
            }
            // yang paling mendesak dulu: terlambat, hari ini, segera, belum, lalu lunas; dalam kelompok menurut jatuh tempo berikutnya
            $rank = [self::TERLAMBAT => 0, self::HARI_INI => 1, self::SEGERA => 2, self::BELUM => 3, self::LUNAS => 4];
            usort($rows, static fn (array $a, array $b): int => [$rank[$a['status']], $a['next']['due_date'] ?? '9999-12-31', $a['member_name'], $a['loan_id']] <=> [$rank[$b['status']], $b['next']['due_date'] ?? '9999-12-31', $b['member_name'], $b['loan_id']]);
        }
        $summary = ['active' => 0, 'active_total' => 0, 'paid' => 0, 'outstanding' => 0, 'soon' => 0, 'today' => 0, 'late' => 0, 'lunas' => 0, 'loans' => count($keep)];
        foreach ($keep as $l) {
            $summary['paid']        += $l['paid'];
            $summary['outstanding'] += $l['outstanding'];
            $summary['soon']        += $l['soon'];
            $summary['today']       += $l['today'];
            $summary['late']        += $l['late'];
            if ($l['status'] === self::LUNAS) {
                $summary['lunas']++;
            } else {
                $summary['active']++;
                $summary['active_total'] += $l['total_due'];
            }
        }
        $per   = $f['view'] === 'cicilan' ? self::PER_PAGE_INSTALLMENT : self::PER_PAGE;
        $pager = Pagination::make(count($rows), $all ? 1 : (int) $f['page'], $all ? max(1, count($rows)) : $per);
        return ['rows' => $all ? $rows : array_slice($rows, $pager['offset'], $pager['per_page']), 'summary' => $summary, 'pager' => $pager];
    }

    /**
     * Detail satu pinjaman, atau null bila tidak ada / di luar cakupan pengguna (sama dengan tidak ada).
     * @param array<string,mixed>|null $user
     * @return array{loan:array<string,mixed>,payments:array<int,array<string,mixed>>,validations:array<int,array<string,mixed>>}|null
     */
    public static function detail(?array $user, int $loanId): ?array
    {
        $loans = self::loans($user, [], $loanId);
        if (!isset($loans[$loanId])) {
            return null;
        }
        $loan = $loans[$loanId];
        // Semua pembayaran yang dialokasikan ke pinjaman ini, apa pun statusnya (yang belum sah tidak mengurangi sisa; ditampilkan sebagai catatan).
        $payments = Database::select(
            "SELECT pt.id AS transaction_id, pt.doc_no, pt.trx_date, pt.status, pt.reverses_id, pt.deleted_at,
                    SUM(ip.amount) AS allocated, GROUP_CONCAT(li.seq ORDER BY li.seq SEPARATOR ',') AS seqs
             FROM installment_payments ip
             JOIN loan_installments li ON li.id = ip.installment_id AND li.loan_id = ?
             JOIN transactions pt ON pt.id = ip.transaction_id
             GROUP BY pt.id, pt.doc_no, pt.trx_date, pt.status, pt.reverses_id, pt.deleted_at
             ORDER BY pt.trx_date, pt.id",
            [$loanId]
        );
        $trxIds = array_merge([(int) $loan['loan_trx_id']], array_map(static fn (array $p): int => (int) $p['transaction_id'], $payments));
        $in     = implode(',', array_fill(0, count($trxIds), '?'));
        $validations = Database::select(
            "SELECT v.transaction_id, t.doc_no, v.from_status, v.to_status, v.note, v.created_at, u.name AS actor_name
             FROM transaction_validations v JOIN transactions t ON t.id = v.transaction_id LEFT JOIN users u ON u.id = v.actor_user_id
             WHERE v.transaction_id IN ({$in}) ORDER BY v.created_at, v.id",
            $trxIds
        );
        $validated = [];
        foreach ($validations as $v) {
            if ($v['to_status'] === 'DISETUJUI') {
                $validated[(int) $v['transaction_id']] = ['by' => (string) $v['actor_name'], 'at' => (string) $v['created_at']];
            }
        }
        $pay = array_map(static function (array $p) use ($validated): array {
            $reversal = $p['reverses_id'] !== null;
            $label    = self::TRX_STATUS[(string) $p['status']] ?? (string) $p['status'];
            $status   = $p['deleted_at'] !== null ? 'Dihapus' : ($reversal ? 'Pembalik · ' . $label : $label);
            $id       = (int) $p['transaction_id'];
            return [
                'transaction_id' => $id, 'doc_no' => (string) $p['doc_no'], 'date' => (string) $p['trx_date'], 'status' => $status,
                'counts' => $p['deleted_at'] === null && $p['status'] === 'DISETUJUI', 'allocated' => (int) $p['allocated'],
                'seqs' => implode(', ', array_map('intval', explode(',', (string) $p['seqs']))),
                'validated_by' => $validated[$id]['by'] ?? null, 'validated_at' => $validated[$id]['at'] ?? null,
            ];
        }, $payments);
        return ['loan' => $loan, 'payments' => $pay, 'validations' => $validations];
    }

    // ------------------------------------------------------------------ ekspor (PDF/Excel/pratinjau)

    /**
     * Struktur tabel yang sama dengan laporan lain (ReportPdf, ReportWorkbook, pratinjau cetak): SELURUH hasil saringan, bukan satu halaman.
     * @param array<string,mixed>|null $user @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    public static function report(?array $user, array $f): array
    {
        $res = self::page($user, $f, true);
        $out = [];
        if ($f['view'] === 'cicilan') {
            $columns = [
                ['key' => 'member', 'label' => 'Anggota', 'type' => 'text'], ['key' => 'team', 'label' => 'Regu', 'type' => 'text'], ['key' => 'leader', 'label' => 'Ketua Regu', 'type' => 'text'],
                ['key' => 'loan_no', 'label' => 'No. Pinjaman', 'type' => 'text'], ['key' => 'loan_month', 'label' => 'Pinjaman Bulan', 'type' => 'text'],
                ['key' => 'seq', 'label' => 'Cicilan', 'type' => 'text'], ['key' => 'due', 'label' => 'Jatuh Tempo', 'type' => 'text'],
                ['key' => 'amount', 'label' => 'Nominal Cicilan', 'type' => 'money'], ['key' => 'paid', 'label' => 'Dibayar', 'type' => 'money'], ['key' => 'remaining', 'label' => 'Sisa Cicilan', 'type' => 'money'],
                ['key' => 'paid_on', 'label' => 'Tgl Bayar Terakhir', 'type' => 'text'], ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
            ];
            foreach ($res['rows'] as $r) {
                $l = $r['loan'];
                $out[] = [
                    'member' => $l['member_name'] . ' (' . $l['member_no'] . ')', 'team' => $l['team_name'], 'leader' => $l['leader_name'], 'loan_no' => $l['loan_no'],
                    'loan_month' => month_label($l['disbursed_on']), 'seq' => $r['seq'] . ' / ' . $l['tenor'], 'due' => date_id($r['due_date']), 'amount' => $r['amount_due'], 'paid' => $r['paid'], 'remaining' => $r['remaining'],
                    'paid_on' => $r['last_paid_on'] === null ? '-' : date_id($r['last_paid_on']), 'status' => self::LABELS[$r['status']] . ($r['partial'] ? ' (dibayar sebagian)' : ''),
                ];
            }
            $totals = ['member' => 'Jumlah ' . count($out) . ' cicilan', 'amount' => (int) array_sum(array_column($out, 'amount')), 'paid' => (int) array_sum(array_column($out, 'paid')), 'remaining' => (int) array_sum(array_column($out, 'remaining'))];
        } else {
            $columns = [
                ['key' => 'member', 'label' => 'Anggota', 'type' => 'text'], ['key' => 'team', 'label' => 'Regu', 'type' => 'text'], ['key' => 'leader', 'label' => 'Ketua Regu', 'type' => 'text'],
                ['key' => 'loan_no', 'label' => 'No. Pinjaman', 'type' => 'text'], ['key' => 'date', 'label' => 'Tgl Pinjaman', 'type' => 'text'], ['key' => 'principal', 'label' => 'Total Pinjaman', 'type' => 'money'],
                ['key' => 'interest', 'label' => 'Bunga', 'type' => 'money'], ['key' => 'total', 'label' => 'Total Tagihan', 'type' => 'money'], ['key' => 'tenor', 'label' => 'Tenor (bln)', 'type' => 'int'],
                ['key' => 'installment', 'label' => 'Cicilan/Bulan', 'type' => 'money'], ['key' => 'paid', 'label' => 'Dibayar', 'type' => 'money'], ['key' => 'outstanding', 'label' => 'Sisa Pinjaman', 'type' => 'money'],
                ['key' => 'next', 'label' => 'Cicilan Berikutnya', 'type' => 'text'], ['key' => 'next_due', 'label' => 'Jatuh Tempo Berikutnya', 'type' => 'text'], ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
            ];
            foreach ($res['rows'] as $l) {
                $out[] = [
                    'member' => $l['member_name'] . ' (' . $l['member_no'] . ')', 'team' => $l['team_name'], 'leader' => $l['leader_name'], 'loan_no' => $l['loan_no'],
                    'date' => date_id($l['disbursed_on']), 'principal' => $l['principal'], 'interest' => $l['interest'], 'total' => $l['total_due'], 'tenor' => $l['tenor'],
                    'installment' => $l['installment'], 'paid' => $l['paid'], 'outstanding' => $l['outstanding'],
                    'next' => $l['next'] === null ? '-' : 'Ke-' . $l['next']['seq'] . ' dari ' . $l['tenor'] . ' (' . money($l['next']['remaining']) . ')',
                    'next_due' => $l['next'] === null ? '-' : date_id($l['next']['due_date']), 'status' => self::LABELS[$l['status']],
                ];
            }
            $totals = ['member' => 'Jumlah ' . count($out) . ' pinjaman', 'principal' => (int) array_sum(array_column($out, 'principal')), 'interest' => (int) array_sum(array_column($out, 'interest')),
                'total' => (int) array_sum(array_column($out, 'total')), 'paid' => (int) array_sum(array_column($out, 'paid')), 'outstanding' => (int) array_sum(array_column($out, 'outstanding'))];
        }
        $desc = [];
        if ($f['q'] !== '') {
            $desc[] = 'cari "' . $f['q'] . '"';
        }
        if ($f['status'] !== '') {
            $desc[] = 'status ' . self::LABELS[$f['status']];
        }
        if ($f['dari'] !== '' || $f['sampai'] !== '') {
            $desc[] = 'jatuh tempo ' . ($f['dari'] !== '' ? date_id($f['dari']) : '…') . ' s.d. ' . ($f['sampai'] !== '' ? date_id($f['sampai']) : '…');
        }
        return [
            'key' => 'jadwal', 'title' => 'Jadwal Cicilan' . ($f['view'] === 'cicilan' ? ' (per cicilan)' : ''),
            'subtitle' => 'Per ' . date_id(date('Y-m-d')) . ($desc === [] ? '' : ' · ' . implode(', ', $desc)) . ' · rupiah',
            'columns' => $columns, 'rows' => $out, 'totals' => $totals,
            'note' => 'Dibayar dan sisa hanya dari pembayaran yang sudah disetujui. Jatuh tempo = hari dan minggu yang diatur Superadmin (bawaan Minggu pertama) di bulan ke-n sesudah BULAN PINJAMAN, bukan bulan validasi (tagihan Juli = cicilan 1 pinjaman Juni, cicilan 2 pinjaman Mei, dst.; pinjaman lama tanpa tanggal: akhir bulan jatuh tempo). Tidak ada denda.',
        ];
    }
}
