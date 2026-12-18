<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Data dua formulir cetak per anggota (tampilan mengikuti formulir Excel koperasi):
 *   - Rekap Pinjaman           : pokok, bunga, bayar angsuran, sisa pinjaman per bulan
 *   - Tabungan Hari Raya       : masuk, keluar, total tabungan per bulan + bagi hasil dan total diterima
 * HANYA MEMBACA. Semua angka dari transaksi DISETUJUI (pembalik mengurangi bulan asalnya); bagi hasil dari ProfitShare.
 * Cakupan anggota ditegakkan di SQL lewat ReportService::memberCondition, sama seperti laporan lain.
 */
final class MemberSheet
{
    /**
     * Satu anggota. Di luar cakupan atau tidak ada = null.
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>|null
     */
    public static function build(?array $user, int $memberId): ?array
    {
        [$scope, $params] = ReportService::memberCondition($user, 'm.id');
        $ok = Database::select(
            "SELECT m.id FROM members m WHERE m.id = ? AND m.deleted_at IS NULL AND ({$scope})",
            array_merge([$memberId], $params)
        );
        if ($ok === []) {
            return null;
        }
        $f = ReportService::filters([], $user);
        return self::load([$memberId], $f['period'])[0] ?? null;
    }

    /**
     * Semua anggota dalam cakupan (dan saringan regu/pencarian) untuk cetak massal.
     * @param array<string,mixed>|null $user
     * @param array<string,mixed> $f hasil ReportService::filters
     * @return array<int,array<string,mixed>>
     */
    public static function buildMany(?array $user, array $f): array
    {
        $ids = array_map(static fn (array $m): int => $m['id'], ReportService::members($user, $f));
        return $ids === [] ? [] : self::load($ids, $f['period']);
    }

    /**
     * @param array<int,int> $ids
     * @return array<int,array<string,mixed>> urutan mengikuti $ids
     */
    private static function load(array $ids, int $periodId): array
    {
        $in = implode(',', array_fill(0, count($ids), '?'));

        $period = Database::select('SELECT id, name FROM periods WHERE id = ?', [$periodId])[0] ?? ['id' => $periodId, 'name' => ''];
        $months = Database::select('SELECT id, month_date, meeting_date FROM period_months WHERE period_id = ? ORDER BY month_date', [$periodId]);

        $info = [];
        foreach (Database::select(
            "SELECT m.id, m.member_no, m.name, m.address_block, m.active_from, tl.name AS team_name
             FROM members m
             LEFT JOIN member_team_assignments a ON a.member_id = m.id AND a.valid_to IS NULL
             LEFT JOIN team_leaders tl ON tl.id = a.team_id
             WHERE m.id IN ({$in})",
            $ids
        ) as $r) {
            $info[(int) $r['id']] = $r;
        }

        // Jumlah bersih per anggota, bulan, dan jenis (pembalik bertanda negatif).
        $net = [];
        foreach (Database::select(
            "SELECT l.member_id, l.period_month_id, l.type, SUM(l.sign * l.amount) AS a
             FROM v_ledger l JOIN period_months pm ON pm.id = l.period_month_id
             WHERE pm.period_id = ? AND l.member_id IN ({$in}) AND l.type IN ('SIMPANAN','PENARIKAN','PENCAIRAN_PINJAMAN','ANGSURAN')
             GROUP BY l.member_id, l.period_month_id, l.type",
            array_merge([$periodId], $ids)
        ) as $r) {
            $net[(int) $r['member_id']][(int) $r['period_month_id']][(string) $r['type']] = (int) $r['a'];
        }

        // Tanggal riil transaksi per anggota, bulan, dan kartu: tanggal TRANSAKSI yang diinput (trx_date), BUKAN tanggal validasi.
        // Transaksi 7 Juni 2026 yang baru divalidasi 14 Des 2026 tetap tercetak 7 Juni 2026. Bila sebulan ada beberapa transaksi,
        // baris bulan itu memakai tanggal yang paling akhir. trx_date bertipe DATE, jadi tidak ada pergeseran zona waktu.
        $dates = ['save' => [], 'loan' => []];
        foreach (Database::select(
            "SELECT t.member_id, t.period_month_id, t.type,
                    MAX(t.trx_date) AS d
             FROM transactions t
             JOIN period_months pm ON pm.id = t.period_month_id
             WHERE pm.period_id = ? AND t.member_id IN ({$in}) AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL AND t.reverses_id IS NULL
               AND t.type IN ('SIMPANAN','PENARIKAN','PENCAIRAN_PINJAMAN','ANGSURAN')
             GROUP BY t.member_id, t.period_month_id, t.type",
            array_merge([$periodId], $ids)
        ) as $r) {
            $card = in_array($r['type'], ['SIMPANAN', 'PENARIKAN'], true) ? 'save' : 'loan';
            $key  = (int) $r['member_id'] . ':' . (int) $r['period_month_id'];
            if (!isset($dates[$card][$key]) || (string) $r['d'] > $dates[$card][$key]) {
                $dates[$card][$key] = (string) $r['d'];
            }
        }

        // Rincian dari transaksi ASLI (bukan memecah teks keterangan): satu entri per pinjaman yang dicairkan dan satu entri per cicilan
        // yang dibayar. Pembayaran yang dibagi ke beberapa cicilan menjadi beberapa entri; pembayaran dari pinjaman berbeda tidak digabung.
        $events = [];   // anggota => bulan => daftar entri
        $loanSeen = [];   // anggota => pokok => jumlah pinjaman berpokok sama (untuk membedakan dengan tanggal cair)
        foreach (Database::select(
            "SELECT ln.id AS loan_id, ln.member_id, ln.principal, ln.total_interest, ln.tenor_months, t.id AS trx_id, t.period_month_id, t.trx_date
             FROM loans ln JOIN v_loan_balances b ON b.loan_id = ln.id
             JOIN transactions t ON t.id = ln.transaction_id JOIN period_months pm ON pm.id = t.period_month_id
             WHERE pm.period_id = ? AND ln.member_id IN ({$in})",
            array_merge([$periodId], $ids)
        ) as $r) {
            $mid = (int) $r['member_id'];
            $loanSeen[$mid][(int) $r['principal']] = ($loanSeen[$mid][(int) $r['principal']] ?? 0) + 1;
            $events[$mid][(int) $r['period_month_id']][] = [
                'kind' => 'loan', 'date' => (string) $r['trx_date'], 'trx' => (int) $r['trx_id'], 'loan' => (int) $r['loan_id'], 'seq' => 0,
                'p' => (int) $r['principal'], 'pokok' => (int) $r['principal'], 'bunga' => (int) $r['total_interest'], 'bayar' => 0, 'tenor' => (int) $r['tenor_months'],
            ];
        }
        foreach (Database::select(
            "SELECT t.member_id, t.period_month_id, t.id AS trx_id, t.reverses_id, COALESCE(o.trx_date, t.trx_date) AS d, li.id AS inst, li.loan_id,
                    ln.principal, ln.disbursed_on, li.seq, li.amount_due, ip.amount
             FROM installment_payments ip JOIN loan_installments li ON li.id = ip.installment_id JOIN loans ln ON ln.id = li.loan_id
             JOIN transactions t ON t.id = ip.transaction_id AND t.status = 'DISETUJUI' AND t.deleted_at IS NULL
             LEFT JOIN transactions o ON o.id = t.reverses_id
             JOIN period_months pm ON pm.id = t.period_month_id
             WHERE pm.period_id = ? AND t.member_id IN ({$in})",
            array_merge([$periodId], $ids)
        ) as $r) {
            $events[(int) $r['member_id']][(int) $r['period_month_id']][] = [
                'kind' => $r['reverses_id'] === null ? 'pay' : 'rev', 'date' => (string) $r['d'], 'trx' => (int) $r['trx_id'], 'loan' => (int) $r['loan_id'], 'seq' => (int) $r['seq'],
                'p' => (int) $r['principal'], 'disbursed' => (string) $r['disbursed_on'], 'inst' => (int) $r['inst'], 'due' => (int) $r['amount_due'],
                'pokok' => 0, 'bunga' => 0, 'bayar' => (int) $r['amount'],
            ];
        }

        $share = ProfitShare::compute($periodId);

        $out = [];
        foreach ($ids as $id) {
            if (!isset($info[$id])) {
                continue;
            }
            $m = $info[$id];
            $saveRows = [];
            $loanRows = [];
            $total = 0;
            $remain = 0;
            $disbursed = 0;
            $cum = [];   // cicilan => terbayar kumulatif (menandai "(sebagian)")
            foreach ($months as $i => $pm) {
                $pid  = (int) $pm['id'];
                $date = (string) ($pm['meeting_date'] ?? $pm['month_date']);   // bulan tanpa transaksi: tanggal pertemuan, atau tanggal 1
                $dSave = $dates['save'][$id . ':' . $pid] ?? $date;
                $dLoan = $dates['loan'][$id . ':' . $pid] ?? $date;
                $t    = $net[$id][$pid] ?? [];

                $in_  = (int) ($t['SIMPANAN'] ?? 0);
                $outg = (int) ($t['PENARIKAN'] ?? 0);
                $total += $in_ - $outg;
                $saveRows[] = ['no' => $i + 1, 'date' => $dSave, 'in' => $in_, 'out' => $outg, 'total' => $total];

                $pokok = (int) ($t['PENCAIRAN_PINJAMAN'] ?? 0);
                $bayar = (int) ($t['ANGSURAN'] ?? 0);
                $disbursed += $pokok;
                foreach (self::loanMonthRows($events[$id][$pid] ?? [], $pokok, $bayar, $dLoan, $loanSeen[$id] ?? [], $cum) as $part) {
                    $remain += $part['pokok'] + $part['bunga'] - $part['bayar'];
                    $loanRows[] = ['month' => $i + 1] + $part + ['sisa' => $remain];
                }
            }
            $loanRows = self::mergeCells($loanRows);

            $s = $share['members'][$id] ?? ['saver' => 0, 'borrower' => 0];
            $out[] = [
                'member' => [
                    'id' => $id, 'member_no' => (string) $m['member_no'], 'no' => (int) preg_replace('/\D+/', '', (string) $m['member_no']),
                    'name' => (string) $m['name'], 'address' => (string) ($m['address_block'] ?? ''), 'active_from' => (string) $m['active_from'],
                    'team' => (string) ($m['team_name'] ?? ''),
                ],
                'period' => (string) $period['name'],
                'as_of'  => $share['as_of'],
                'note'   => !is_head() ? '' : ($share['excel']
                    ? 'Bagi hasil adalah perkiraan mengikuti perhitungan Excel koperasi: cicilan dianggap dibayar sesuai jadwal. Belum dikurangi sisa pinjaman.'
                    : 'Bagi hasil adalah perkiraan' . ($share['as_of'] !== null ? ' per data ' . month_label((string) $share['as_of']) : '') . '; cicilan yang belum dibayar dihitung sesuai jadwal. Belum dikurangi sisa pinjaman.'),
                'loan'   => ['rows' => $loanRows, 'remaining' => $remain],
                'saving' => [
                    'rows' => $saveRows, 'total' => $total, 'saver_share' => (int) $s['saver'], 'loan_total' => $disbursed,
                    'borrower_share' => (int) $s['borrower'], 'received' => $total + (int) $s['saver'] + (int) $s['borrower'],
                ],
            ];
        }
        return $out;
    }

    /**
     * Baris Rekap Pinjaman untuk SATU bulan, dari transaksi aslinya: satu baris per pinjaman yang dicairkan, satu baris per cicilan yang
     * dibayar (pembayaran yang dibagi ke beberapa cicilan atau pinjaman jadi beberapa baris; pencairan tidak dicampur dengan pembayaran),
     * dan pembalikan sebagai baris negatif. Bulan tanpa transaksi = satu baris kosong. Selisih terhadap jumlah bersih buku besar (data lama
     * yang tidak punya rincian) ditampilkan sebagai satu baris tersendiri, jadi sisa pinjaman tetap sama dengan buku besar dan tidak ada
     * rincian yang dikarang.
     *
     * @param array<int,array<string,mixed>> $ev entri bulan itu @param array<int,int> $samePrincipal pokok => jumlah pinjaman berpokok sama
     * @param array<int,int> $cum terbayar kumulatif per cicilan (diperbarui)
     * @return array<int,array{date:string,kind:string,pokok:int,bunga:int,bayar:int,note:string}>
     */
    private static function loanMonthRows(array $ev, int $netPokok, int $netBayar, string $fallbackDate, array $samePrincipal, array &$cum): array
    {
        $order = ['loan' => 0, 'pay' => 1, 'rev' => 2];
        usort($ev, static fn (array $a, array $b): int => [$a['date'], $order[$a['kind']], $a['trx'], $a['loan'], $a['seq']] <=> [$b['date'], $order[$b['kind']], $b['trx'], $b['loan'], $b['seq']]);

        $rows = [];
        $sumP = 0;
        $sumB = 0;
        foreach ($ev as $e) {
            $label = 'Pinjaman ' . \App\Helpers\Money::format((int) $e['p'], false);
            if ($e['kind'] === 'loan') {
                $rows[] = ['date' => $e['date'], 'kind' => 'loan', 'pokok' => $e['pokok'], 'bunga' => $e['bunga'], 'bayar' => 0, 'note' => $label . ' – Tenor ' . $e['tenor'] . ' bulan'];
                $sumP += $e['pokok'];
                continue;
            }
            if (($samePrincipal[$e['p']] ?? 0) > 1) {
                $label .= ' (' . sheet_date($e['disbursed']) . ')';   // dua pinjaman berpokok sama: bedakan dengan tanggal cair
            }
            $cum[$e['inst']] = ($cum[$e['inst']] ?? 0) + $e['bayar'];
            $note = $e['kind'] === 'rev'
                ? 'Pembalikan: ' . $label . ' – Cicilan ke-' . $e['seq']
                : $label . ' – Cicilan ke-' . $e['seq'] . ($cum[$e['inst']] < $e['due'] ? ' (sebagian)' : '');
            $rows[] = ['date' => $e['date'], 'kind' => $e['kind'], 'pokok' => 0, 'bunga' => 0, 'bayar' => $e['bayar'], 'note' => $note];
            $sumB += $e['bayar'];
        }

        $resP = $netPokok - $sumP;
        $resB = $netBayar - $sumB;
        if ($resP !== 0 || $resB !== 0) {
            $rows[] = [
                'date' => $fallbackDate, 'kind' => 'other', 'pokok' => $resP, 'bunga' => 0, 'bayar' => $resB,
                'note' => implode('; ', array_filter([$resP !== 0 ? 'Pencairan tanpa rincian pinjaman' : '', $resB !== 0 ? 'Pembayaran tanpa rincian cicilan' : ''])),
            ];
        }
        return $rows === [] ? [['date' => $fallbackDate, 'kind' => 'empty', 'pokok' => 0, 'bunga' => 0, 'bayar' => 0, 'note' => '']] : $rows;
    }

    /**
     * Tandai sel yang digabung: NO ditampilkan sekali per bulan (no_span = jumlah barisnya), tanggal sekali per deretan baris bertanggal sama.
     * @param array<int,array<string,mixed>> $rows baris berurutan, tiap baris punya 'month' dan 'date'
     * @return array<int,array<string,mixed>>
     */
    private static function mergeCells(array $rows): array
    {
        $n = count($rows);
        for ($i = 0; $i < $n; $i++) {
            $newMonth = $i === 0 || $rows[$i]['month'] !== $rows[$i - 1]['month'];
            $newDate  = $newMonth || $rows[$i]['date'] !== $rows[$i - 1]['date'];
            $noSpan = 0;
            $dateSpan = 0;
            if ($newMonth) {
                for ($j = $i; $j < $n && $rows[$j]['month'] === $rows[$i]['month']; $j++) {
                    $noSpan++;
                }
            }
            if ($newDate) {
                for ($j = $i; $j < $n && $rows[$j]['month'] === $rows[$i]['month'] && $rows[$j]['date'] === $rows[$i]['date']; $j++) {
                    $dateSpan++;
                }
            }
            $rows[$i]['no'] = $newMonth ? $rows[$i]['month'] : null;
            $rows[$i]['no_span'] = $noSpan;
            $rows[$i]['date_span'] = $dateSpan;
        }
        return $rows;
    }
}
