<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Cadangan Bunga per Ketua Regu: angka INFORMASI, terpisah dari bagi hasil dan dari "cadangan 5%" bagi-hasil yang sudah ada
 * (settings.reserve_pct). Ia tidak dianggap pendapatan, tidak mengurangi pembayaran, dan tidak masuk ke saldo mana pun.
 *
 *   cadangan satu pinjaman = pokok pinjaman x persentase regu saat pinjaman DICATAT  (Rp10.000.000 x 5% = Rp500.000)
 *
 * Persentase saat pencatatan disimpan di `loan_interest_reserves` (satu baris per pinjaman, kunci = id pinjaman), jadi mengubah
 * persentase regu hanya berlaku untuk pinjaman BARU; riwayat tidak pernah berubah, dan satu pinjaman tidak mungkin terhitung dua kali.
 * Draft yang diubah menghitung ulang pokoknya dengan persentase yang sama (selama reguya sama).
 * Yang dijumlahkan di dashboard hanya pinjaman yang berlaku: DISETUJUI, bukan pembalik, belum dibalik, belum dihapus (v_loan_balances).
 */
final class InterestReserveService
{
    public const DEFAULT_PCT = 5.0;

    /**
     * Baca isian persentase. null/kosong = tidak diubah. Mengembalikan [galat|null, nilai|null].
     * @return array{0:?string,1:?float}
     */
    public static function parsePct(mixed $input): array
    {
        if ($input === null || !is_scalar($input) || trim((string) $input) === '') {
            return [null, null];
        }
        $text = str_replace(',', '.', trim((string) $input));
        $text = rtrim($text, '%');
        if (preg_match('/^\d{1,3}(\.\d{1,2})?$/', $text) !== 1) {
            return ['Cadangan bunga harus berupa angka persen, mis. 5 atau 7,5.', null];
        }
        $pct = (float) $text;
        if ($pct < 0 || $pct > 100) {
            return ['Cadangan bunga harus antara 0 dan 100 persen.', null];
        }
        return [null, round($pct, 2)];
    }

    /** Nominal cadangan: pembulatan ke rupiah terdekat, dihitung dengan bilangan bulat (tanpa float). */
    public static function amount(int $principal, float $pct): int
    {
        $hundredths = (int) round($pct * 100);          // 5,25% -> 525
        return intdiv($principal * $hundredths + 5000, 10000);
    }

    /** Persentase regu saat ini (bawaan 5 bila regu tidak ada). */
    public static function teamPct(\PDO $pdo, int $teamId): float
    {
        $stmt = $pdo->prepare('SELECT interest_reserve_pct FROM team_leaders WHERE id = ?');
        $stmt->execute([$teamId]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? self::DEFAULT_PCT : (float) $v;
    }

    /**
     * Catat (atau perbarui, untuk draft) snapshot cadangan sebuah pinjaman. WAJIB di dalam transaksi database pemanggil,
     * sesudah baris `loans` ditulis. Persentase lama dipertahankan selama regu pinjaman tidak berubah.
     */
    public static function snapshot(\PDO $pdo, int $loanTransactionId, int $teamId): void
    {
        $stmt = $pdo->prepare('SELECT id, principal FROM loans WHERE transaction_id = ?');
        $stmt->execute([$loanTransactionId]);
        $loan = $stmt->fetch();
        if ($loan === false) {
            return;
        }
        $stmt = $pdo->prepare('SELECT pct, team_id FROM loan_interest_reserves WHERE loan_id = ?');
        $stmt->execute([(int) $loan['id']]);
        $old = $stmt->fetch();
        $pct = ($old !== false && (int) $old['team_id'] === $teamId) ? (float) $old['pct'] : self::teamPct($pdo, $teamId);

        $pdo->prepare(
            'INSERT INTO loan_interest_reserves (loan_id, team_id, pct, principal, amount) VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE team_id = VALUES(team_id), pct = VALUES(pct), principal = VALUES(principal), amount = VALUES(amount)'
        )->execute([(int) $loan['id'], $teamId, number_format($pct, 2, '.', ''), (int) $loan['principal'], self::amount((int) $loan['principal'], $pct)]);
    }

    /**
     * Cadangan per regu untuk dashboard. Superadmin: semua regu aktif; Ketua Regu: hanya regunya.
     * @param array<int,int>|null $onlyTeamIds null = semua regu
     * @return array<int,array{team_id:int,name:string,pct:float,amount:int,loans:int,principal:int}>
     */
    public static function byTeam(?int $onlyTeamId): array
    {
        $params = [];
        $where  = '';
        if ($onlyTeamId !== null) {
            $where    = 'WHERE tl.id = ?';
            $params[] = $onlyTeamId;
        }
        $rows = Database::select(
            "SELECT tl.id AS team_id, tl.name, tl.interest_reserve_pct AS pct,
                    COALESCE(SUM(r.amount), 0) AS amount, COUNT(r.loan_id) AS loans, COALESCE(SUM(r.principal), 0) AS principal
             FROM team_leaders tl
             LEFT JOIN (
                 SELECT lr.team_id, lr.loan_id, lr.amount, lr.principal
                 FROM loan_interest_reserves lr JOIN v_loan_balances lb ON lb.loan_id = lr.loan_id
             ) r ON r.team_id = tl.id
             {$where}
             GROUP BY tl.id, tl.name, tl.interest_reserve_pct, tl.is_active
             HAVING tl.is_active = 1 OR COUNT(r.loan_id) > 0
             ORDER BY tl.name",
            $params
        );
        return array_map(static fn (array $r): array => [
            'team_id' => (int) $r['team_id'], 'name' => (string) $r['name'], 'pct' => (float) $r['pct'],
            'amount' => (int) $r['amount'], 'loans' => (int) $r['loans'], 'principal' => (int) $r['principal'],
        ], $rows);
    }
}
