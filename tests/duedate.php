<?php
declare(strict_types=1);

/**
 * Tes tanggal jatuh tempo per cicilan (migrasi 012): aturan tanggal (hari sama tiap bulan, akhir bulan pendek), status
 * dinamis (Belum / Hari Ini / Terlambat / Lunas), penetapan SEKALI saat pencairan disetujui, penjagaan trigger, dan
 * tunggakan yang memakai tanggal nyata (pinjaman lama tanpa tanggal tetap memakai akhir bulan).
 * MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\duedate.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require dirname(__DIR__) . '/core/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Models\Dashboard;
use App\Models\User;
use App\Services\DueSchedule;
use App\Services\LoanService;
use App\Services\Migrator;
use App\Services\OverdueService;
use App\Services\SavingService;
use App\Services\UserService;
use App\Services\ValidationService;

$testDb = (string) App\Core\Env::get('DB_TEST_NAME', 'adem_ayem_simpan_pinjam_test');
$admin  = [(string) Config::get('database.admin_user'), (string) Config::get('database.admin_pass')];
Database::connect($admin[0], $admin[1], '')->exec("CREATE DATABASE IF NOT EXISTS `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
Database::configure(['name' => $testDb, 'user' => $admin[0], 'pass' => $admin[1]]);
$pdo = Database::pdo();
$migrator = new Migrator($pdo, dirname(__DIR__) . '/database/migrations');
$migrator->dropEverything();
$migrator->migrate();

$_SESSION = [];
$passed = 0;
$failed = [];
function check(string $name, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        return;
    }
    $failed[] = $name;
    echo "  GAGAL  {$name}\n";
}
function one(string $sql, array $params = []): mixed
{
    $st = Database::pdo()->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}
function req(): Request
{
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.1', 'HTTP_USER_AGENT' => 'tes-jatuhtempo']);
}
function ver(int $id): string
{
    return (string) one('SELECT updated_at FROM transactions WHERE id = ?', [$id]);
}
function sqlFails(callable $fn): bool
{
    try {
        $fn();
    } catch (PDOException $e) {
        return true;
    }
    return false;
}

// ======================= aturan tanggal (murni) =======================
check('tanggal: bawaan = Minggu pertama (minggu 1, hari 7) dari pengaturan', DueSchedule::rule() === ['week' => 1, 'weekday' => 7]);
check('tanggal: terima 15 Jan 2026 -> Minggu pertama Feb, Mar, Apr (1 Feb, 1 Mar, 5 Apr)', DueSchedule::dates('2026-01-15', 3) === ['2026-02-01', '2026-03-01', '2026-04-05']);
check('tanggal: hari persetujuan tidak berpengaruh, hanya bulannya (31 Jan = 1 Jan)', DueSchedule::dates('2026-01-31', 3) === DueSchedule::dates('2026-01-01', 3));
check('tanggal: pergantian tahun (31 Des 2026 -> 3 Jan 2027, 7 Feb 2027)', DueSchedule::dates('2026-12-31', 2) === ['2027-01-03', '2027-02-07']);
check('tanggal: Feb kabisat 2028 -> 6 Feb (hari Minggu)', DueSchedule::dates('2028-01-10', 1) === ['2028-02-06']);
check('tanggal: semua hasil hari Minggu dan di minggu pertama (tanggal 1-7)', (function (): bool {
    foreach (DueSchedule::dates('2026-01-01', 12) as $d) {
        if ((int) date('N', strtotime($d)) !== 7 || (int) date('j', strtotime($d)) > 7) {
            return false;
        }
    }
    return true;
})());
check('tanggal: aturan lain (Sabtu minggu kedua) dihitung benar: Jan 2027 -> 9 Jan', DueSchedule::dates('2026-12-05', 1, ['week' => 2, 'weekday' => 6]) === ['2027-01-09']);
check('tanggal: tenor 1 menghasilkan satu tanggal', count(DueSchedule::dates('2026-05-10', 1)) === 1);
$bad = false;
try {
    DueSchedule::dates('2026-02-30', 2);
} catch (InvalidArgumentException $e) {
    $bad = true;
}
check('tanggal: tanggal persetujuan tidak valid ditolak', $bad);

// ======================= status dinamis (murni) =======================
$today = '2026-06-15';
check('status: sisa 0 = Lunas, walau tanggalnya sudah lewat', DueSchedule::status('2026-05-01', 0, $today)['key'] === 'LUNAS');
check('status: lewat tanggal dan masih ada sisa = Terlambat (hari dihitung)', DueSchedule::status('2026-06-10', 1000, $today) === ['key' => 'TERLAMBAT', 'label' => 'Terlambat', 'days' => 5]);
check('status: tepat hari ini = Jatuh Tempo Hari Ini (bukan terlambat)', DueSchedule::status('2026-06-15', 1000, $today)['key'] === 'HARI_INI');
check('status: besok = Belum Jatuh Tempo', DueSchedule::status('2026-06-16', 1000, $today)['key'] === 'BELUM' && DueSchedule::status('2026-06-16', 1000, $today)['days'] === -1);
check('status: dibayar sebagian tetap berstatus menurut tanggal (sisa > 0)', DueSchedule::status('2026-06-01', 50, $today)['key'] === 'TERLAMBAT');
check('lencana: terlambat merah, hari ini kuning, lunas hijau', str_contains(due_badge(DueSchedule::status('2026-06-10', 1, $today)), 'badge--ditolak') && str_contains(due_badge(DueSchedule::status('2026-06-15', 1, $today)), 'badge--menunggu-validasi') && str_contains(due_badge(DueSchedule::status('2026-06-10', 0, $today)), 'badge--disetujui'));

// ======================= fixture =======================
$m1 = date('Y-m-01', strtotime('-1 month', strtotime(date('Y-m-01'))));
$m0 = date('Y-m-01');
$later = [];
for ($i = 1; $i <= 6; $i++) {
    $later[] = date('Y-m-01', strtotime("+{$i} month", strtotime($m0)));
}
$pdo->exec("INSERT INTO periods (name, start_date, end_date, status) VALUES ('Uji jatuh tempo', '{$m1}', '" . date('Y-m-t', strtotime($later[5])) . "', 'AKTIF')");
foreach ([$m1, $m0, ...$later] as $d) {
    $pdo->exec("INSERT INTO period_months (period_id, month_date) VALUES (1, '{$d}')");
}
$mid0 = (int) one('SELECT id FROM period_months WHERE month_date = ?', [$m0]);
$todayDate = date('Y-m-d');
foreach ([1 => 'Ketua Alfa', 2 => 'Anggota Alfa', 3 => 'Ketua Beta', 4 => 'Anggota Beta'] as $n => $name) {
    $pdo->prepare('INSERT INTO members (member_no, name, active_from, status) VALUES (?, ?, ?, ?)')->execute([sprintf('AGT-%03d', $n), $name, $m1, 'AKTIF']);
}
$pdo->exec("INSERT INTO team_leaders (name, leader_member_id) VALUES ('Regu Alfa', 1), ('Regu Beta', 3)");
$pdo->exec("INSERT INTO member_team_assignments (member_id, team_id, valid_from) VALUES (1,1,'{$m1}'),(2,1,'{$m1}'),(3,2,'{$m1}'),(4,2,'{$m1}')");
$ids = [];
foreach ([['ketua.beta', ['KETUA_REGU'], 'AGT-003'], ['kepala', ['HEAD'], null]] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$beta = User::findActive($ids['ketua.beta']);
$head = User::findActive($ids['kepala']);

// kas awal
[$e, $d] = SavingService::parse(['member_id' => 4, 'period_month_id' => $mid0, 'kind' => 'SUKARELA', 'amount' => '20.000.000', 'trx_date' => $todayDate, 'confirm_duplicate' => '1']);
$sv = SavingService::create(req(), $beta, $d, true);
ValidationService::approve(req(), $head, $sv, ver($sv), null);

// ======================= penetapan saat disetujui =======================
[$e, $d] = LoanService::parse(['member_id' => 4, 'period_month_id' => $mid0, 'principal' => '3.000.000', 'tenor' => '3', 'trx_date' => $todayDate, 'confirm_duplicate' => '1']);
$loanTrx = LoanService::create(req(), $beta, $d, true);
$loanId  = (int) one('SELECT id FROM loans WHERE transaction_id = ?', [$loanTrx]);
check('draft/menunggu: due_date belum terisi (belum diterima)', (int) one('SELECT COUNT(*) FROM loan_installments WHERE loan_id = ? AND due_date IS NULL', [$loanId]) === 3);
check('menunggu: jadwal tetap tak bisa diubah lewat SQL (trigger lama tetap berlaku)', sqlFails(fn () => $pdo->exec("UPDATE loan_installments SET due_date = '2030-01-01' WHERE loan_id = {$loanId}")));
ValidationService::approve(req(), $head, $loanTrx, ver($loanTrx), null);
$expect = DueSchedule::dates($todayDate, 3);
$got    = array_column(Database::select('SELECT due_date FROM loan_installments WHERE loan_id = ? ORDER BY seq', [$loanId]), 'due_date');
check('disetujui: due_date = Minggu pertama bulan ke-n sesudah bulan disetujui untuk tiap cicilan', $got === $expect);
$a = Database::select("SELECT * FROM audit_logs WHERE action = 'LOAN_SCHEDULE_DATED' ORDER BY id DESC LIMIT 1")[0] ?? null;
$after = $a === null ? [] : (array) json_decode((string) $a['after_data'], true);
check('disetujui: audit LOAN_SCHEDULE_DATED memuat tanggal disetujui, jatuh tempo pertama dan terakhir', $a !== null && ($after['approved_on'] ?? '') === $todayDate && ($after['first_due'] ?? '') === $expect[0] && ($after['last_due'] ?? '') === $expect[2]);
check('disetujui: due_month_id (bulan siklus) tidak berubah', (int) one('SELECT COUNT(*) FROM loan_installments WHERE loan_id = ? AND due_month_id IS NOT NULL', [$loanId]) === 3);
check('disetujui: tanggal tidak boleh dikosongkan lagi (NULL ditolak)', sqlFails(fn () => $pdo->exec("UPDATE loan_installments SET due_date = NULL WHERE loan_id = {$loanId}")));
check('disetujui: nominal cicilan tetap terkunci', sqlFails(fn () => $pdo->exec("UPDATE loan_installments SET amount_due = amount_due + 1 WHERE loan_id = {$loanId}")));
check('disetujui: stamp kedua tidak menimpa dan tidak mengisi ulang', DueSchedule::stamp($pdo, $loanTrx) === [] && array_column(Database::select('SELECT due_date FROM loan_installments WHERE loan_id = ? ORDER BY seq', [$loanId]), 'due_date') === $expect);
check('view status: due_date efektif = tanggal nyata', array_column(Database::select('SELECT due_date FROM v_installment_status WHERE loan_id = ? ORDER BY seq', [$loanId]), 'due_date') === $expect);
check('belum jatuh tempo: pinjaman baru tidak menunggak', OverdueService::items($head) === []);

// ======================= tunggakan memakai tanggal nyata =======================
$tid = static function (string $type, int $member, int $team, int $amount, string $date): int {
    static $n = 0;
    $n++;
    $pdo = Database::pdo();
    global $mid0;
    $pdo->prepare('INSERT INTO transactions (trx_no, doc_no, type, member_id, team_id, period_month_id, trx_date, amount) VALUES (?,?,?,?,?,?,?,?)')
        ->execute(["T-DD-{$n}", "DD-{$n}", $type, $member, $team, $mid0, $date, $amount]);
    return (int) $pdo->lastInsertId();
};
/** Pinjaman dengan due_date eksplisit per cicilan (null = pinjaman lama: akhir bulan due_month). */
$mkLoan = static function (int $member, int $team, array $dueDates, array $monthIds, ?string $trxDate = null) use ($tid): array {
    $pdo = Database::pdo();
    $trxDate ??= date('Y-m-d');
    $id  = $tid('PENCAIRAN_PINJAMAN', $member, $team, 100000, $trxDate);
    $pdo->prepare('INSERT INTO loans (transaction_id, member_id, principal, tenor_months, rate_pct_month, total_interest, disbursed_on) VALUES (?,?,?,?,?,?,?)')
        ->execute([$id, $member, 100000, count($dueDates), '2.00', 0, $trxDate]);
    $loanId = (int) $pdo->lastInsertId();
    $inst = [];
    foreach ($dueDates as $i => $dd) {
        $pdo->prepare('INSERT INTO loan_installments (loan_id, seq, due_month_id, due_date, amount_due) VALUES (?,?,?,?,?)')->execute([$loanId, $i + 1, $monthIds[$i], $dd, intdiv(100000, count($dueDates))]);
        $inst[] = (int) $pdo->lastInsertId();
    }
    $pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$id}");
    $pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$id}");
    return ['trx' => $id, 'loan' => $loanId, 'inst' => $inst];
};
$yesterday = date('Y-m-d', strtotime('-1 day'));
$tomorrow  = date('Y-m-d', strtotime('+1 day'));
$mid1 = (int) one('SELECT id FROM period_months WHERE month_date = ?', [$m1]);
// anggota 2 (regu Alfa): cicilan kemarin (terlambat), hari ini, besok
$l = $mkLoan(2, 1, [$yesterday, $todayDate, $tomorrow], [$mid0, $mid0, $mid0]);
$items = OverdueService::items($head);
$mine  = array_values(array_filter($items, static fn (array $i): bool => $i['member_id'] === 2));
check('tunggakan: hanya cicilan yang jatuh tempo KEMARIN menunggak; hari ini dan besok tidak', count($mine) === 1 && $mine[0]['seq'] === 1 && $mine[0]['due_date'] === $yesterday);
check('tunggakan: terlambat 1 hari dihitung dari tanggal nyata', $mine !== [] && $mine[0]['days_late'] === 1);
check('status cicilan hari ini = Jatuh Tempo Hari Ini, besok = Belum, kemarin = Terlambat',
    DueSchedule::status($todayDate, 33334)['key'] === 'HARI_INI' && DueSchedule::status($tomorrow, 33333)['key'] === 'BELUM' && DueSchedule::status($yesterday, 33333)['key'] === 'TERLAMBAT');

// pinjaman lama (due_date NULL): akhir bulan due_month. Bulan lalu = menunggak, bulan ini = belum.
$old = $mkLoan(1, 1, [null, null], [$mid1, $mid0]);
$oldItems = array_values(array_filter(OverdueService::items($head), static fn (array $i): bool => $i['member_id'] === 1));
check('pinjaman lama: bulan lalu menunggak dengan tanggal = akhir bulan lalu; bulan ini belum', count($oldItems) === 1 && $oldItems[0]['due_date'] === date('Y-m-t', strtotime($m1)));
check('pinjaman lama: view status mengisi due_date = LAST_DAY(bulan)', (string) one('SELECT due_date FROM v_installment_status WHERE installment_id = ?', [$old['inst'][1]]) === date('Y-m-t', strtotime($m0)));

// pembayaran: sebagian mengurangi sisa; yang menunggu validasi tidak mengurangi
$p = $tid('ANGSURAN', 2, 1, 20000, $todayDate);
$pdo->prepare('INSERT INTO installment_payments (transaction_id, installment_id, amount) VALUES (?,?,?)')->execute([$p, $l['inst'][0], 20000]);
$pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$p}");
$rem = (int) one('SELECT remaining_amount FROM v_overdue_installments WHERE installment_id = ?', [$l['inst'][0]]);
check('pembayaran menunggu validasi tidak mengurangi tunggakan', $rem === 33333);
$pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$p}");
check('pembayaran sebagian yang disetujui menyisakan selisihnya', (int) one('SELECT remaining_amount FROM v_overdue_installments WHERE installment_id = ?', [$l['inst'][0]]) === 13333);
$p2 = $tid('ANGSURAN', 2, 1, 13333, $todayDate);
$pdo->prepare('INSERT INTO installment_payments (transaction_id, installment_id, amount) VALUES (?,?,?)')->execute([$p2, $l['inst'][0], 13333]);
$pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$p2}");
$pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$p2}");
check('lunas: cicilan yang sudah dibayar penuh tidak lagi menunggak', (int) one('SELECT COUNT(*) FROM v_overdue_installments WHERE installment_id = ?', [$l['inst'][0]]) === 0);

// tanggal pemeriksaan (per tanggal): keadaan pada tanggal itu, bukan sekarang
$d60 = date('Y-m-d', strtotime('-60 days'));
$d40 = date('Y-m-d', strtotime('-40 days'));
$d10 = date('Y-m-d', strtotime('-10 days'));
$d20 = date('Y-m-d', strtotime('-20 days'));
$asLoan = $mkLoan(3, 2, [$d40, $d10], [$mid1, $mid1], $d60);
$inspect = static fn (?string $asof): array => array_values(array_filter(OverdueService::items($head, $asof === null ? [] : ['asof' => $asof]), static fn (array $i): bool => $i['member_id'] === 3));
check('per tanggal: keadaan sekarang -> kedua cicilan menunggak (10 dan 40 hari)', array_column($inspect(null), 'days_late') === [40, 10]);
$past = $inspect($d20);
check('per tanggal: 20 hari lalu hanya cicilan jatuh tempo 40 hari lalu yang menunggak, terlambat 20 hari', count($past) === 1 && $past[0]['seq'] === 1 && $past[0]['days_late'] === 20);
check('per tanggal: sebelum pinjaman dicairkan tidak ada tunggakan', $inspect(date('Y-m-d', strtotime('-70 days'))) === []);
check('per tanggal: hari ini atau tanggal masa depan diperlakukan sebagai keadaan sekarang', count($inspect($todayDate)) === 2 && count($inspect($tomorrow)) === 2);
$payPast = $tid('ANGSURAN', 3, 2, 50000, $d20);
$pdo->prepare('INSERT INTO installment_payments (transaction_id, installment_id, amount) VALUES (?,?,?)')->execute([$payPast, $asLoan['inst'][0], 50000]);
$pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$payPast}");
$pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$payPast}");
$d30 = date('Y-m-d', strtotime('-30 days'));
check('per tanggal: pembayaran SETELAH tanggal pemeriksaan tidak mengurangi tunggakan pada tanggal itu (-30 hari: sisa 50.000)', ($inspect($d30)[0]['remaining'] ?? -1) === 50000);
check('per tanggal: pembayaran pada atau sebelum tanggal pemeriksaan (inklusif) melunasi cicilan pada tanggal itu (-20 hari: tidak menunggak)', $inspect($d20) === []);
check('per tanggal: keadaan sekarang setelah pembayaran hanya cicilan ke-2 (10 hari)', array_column($inspect(null), 'days_late') === [10]);

// jatuh tempo hari ini: pengingat terpisah dari tunggakan, hormati cakupan regu
$dt = OverdueService::dueToday($head);
check('hari ini: cicilan yang jatuh tempo hari ini dihitung terpisah (>= 1 cicilan, >= 33.333) dan BUKAN tunggakan', $dt['installments'] >= 1 && $dt['amount'] >= 33333 && $dt['members'] >= 1
    && count(array_filter(OverdueService::items($head), static fn (array $i): bool => $i['due_date'] === $todayDate)) === 0);
check('hari ini: Ketua Regu Beta tidak melihat jatuh tempo hari ini milik regu Alfa', OverdueService::dueToday($beta)['installments'] === 0);
check('hari ini: panel dashboard membawa ringkasan hari ini', OverdueService::panel($head)['today']['installments'] === $dt['installments']);

// dashboard anggota: cicilan berikutnya memakai tanggal nyata
$card = Dashboard::member(2);
check('dashboard anggota: cicilan berikutnya membawa due_date', isset($card['next']['due_date']) && $card['next']['due_date'] === $todayDate);

// ======================= aturan hari/minggu bisa diubah Superadmin; cicilan belum dibayar ikut bergeser =======================
$saveRule = static function (int $week, int $weekday) use ($head): array {
    $in = \App\Services\SettingsService::values();
    $in['due_week_of_month'] = (string) $week;
    $in['due_weekday'] = (string) $weekday;
    [$errs, $clean] = \App\Services\SettingsService::validate($in);
    if ($errs !== []) {
        return ['errors' => $errs];
    }
    \App\Services\SettingsService::$lastReapply = null;
    $changed = \App\Services\SettingsService::save(req(), $head, $clean);
    return ['changed' => $changed, 'reapply' => \App\Services\SettingsService::$lastReapply];
};
$dueOf  = static fn (int $loan): array => array_column(Database::select('SELECT due_date FROM loan_installments WHERE loan_id = ? ORDER BY seq', [$loan]), 'due_date');
$amtOf  = static fn (int $loan): array => array_column(Database::select('SELECT amount_due FROM loan_installments WHERE loan_id = ? ORDER BY seq', [$loan]), 'amount_due');
$sunday = $dueOf($loanId);   // pinjaman yang disetujui di atas: Minggu pertama
$amtBefore = $amtOf($loanId);
// cicilan ke-1 pinjaman itu dibayar (ada riwayat pembayaran) => terkunci
$payFirst = $tid('ANGSURAN', 4, 2, 100000, $todayDate);
$firstInst = (int) one('SELECT id FROM loan_installments WHERE loan_id = ? AND seq = 1', [$loanId]);
$pdo->prepare('INSERT INTO installment_payments (transaction_id, installment_id, amount) VALUES (?,?,?)')->execute([$payFirst, $firstInst, 100000]);
$pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$payFirst}");
$pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$payFirst}");
check('aturan: SQL langsung menggeser cicilan yang SUDAH ada pembayarannya ditolak trigger', sqlFails(fn () => $pdo->exec("UPDATE loan_installments SET due_date = '2030-01-01' WHERE id = {$firstInst}")));
$nl = $mkLoan(3, 2, [null, null], [$mid1, $mid0]);   // pinjaman lama tanpa tanggal, belum dibayar
$r = $saveRule(2, 6);   // minggu kedua, Sabtu
check('aturan: simpan pengaturan hari/minggu berhasil dan menghasilkan ringkasan penerapan', isset($r['changed']) && in_array('due_weekday', $r['changed'], true) && in_array('due_week_of_month', $r['changed'], true) && is_array($r['reapply']));
$now = $dueOf($loanId);
check('aturan: cicilan yang SUDAH dibayar tidak berubah tanggalnya', $now[0] === $sunday[0]);
$sat = static function (string $ref): string {
    return DueSchedule::weekdayOfMonth((int) substr($ref, 0, 4), (int) substr($ref, 5, 2), 2, 6);
};
check('aturan: cicilan belum dibayar pindah ke Sabtu minggu kedua di BULAN YANG SAMA', $now[1] === $sat($sunday[1]) && $now[2] === $sat($sunday[2]) && substr($now[1], 0, 7) === substr($sunday[1], 0, 7));
check('aturan: nominal tagihan dan riwayat pembayaran tidak berubah, tidak ada pembayaran ganda', $amtOf($loanId) === $amtBefore && (int) one('SELECT COUNT(*) FROM installment_payments WHERE installment_id = ?', [$firstInst]) === 1 && (int) one('SELECT SUM(amount) FROM installment_payments WHERE installment_id = ?', [$firstInst]) === 100000);
$nlDue = $dueOf($nl['loan']);
check('aturan: pinjaman lama tanpa tanggal mendapat tanggal aturan baru di bulan jatuh temponya', $nlDue === [$sat($m1 . '-01'), $sat($m0 . '-01')] || $nlDue === [$sat(date('Y-m-01', strtotime($m1))), $sat(date('Y-m-01', strtotime($m0)))]);
check('aturan: status view memakai tanggal baru', array_column(Database::select('SELECT due_date FROM v_installment_status WHERE loan_id = ? ORDER BY seq', [$loanId]), 'due_date') === $now);
$ra = Database::select("SELECT * FROM audit_logs WHERE action = 'LOAN_SCHEDULE_REAPPLIED' ORDER BY id DESC LIMIT 1")[0] ?? null;
check('aturan: audit LOAN_SCHEDULE_REAPPLIED mencatat jumlah cicilan dan aturan', $ra !== null && (int) (json_decode((string) $ra['after_data'], true)['installments'] ?? -1) >= 3 && (int) (json_decode((string) $ra['after_data'], true)['weekday'] ?? 0) === 6);
$again = $saveRule(2, 6);
check('aturan: menyimpan tanpa perubahan tidak menggeser apa pun (idempoten)', $again['changed'] === [] && $again['reapply'] === null && $dueOf($loanId) === $now);
$bad = $saveRule(9, 7);
check('aturan: nilai di luar pilihan ditolak', isset($bad['errors']['due_week_of_month']));
// pinjaman baru disetujui memakai aturan yang berlaku saat itu
DueSchedule::pretendApprovalDate('2026-12-05');
check('aturan: pinjaman baru memakai aturan yang berlaku (Sabtu minggu kedua Jan 2027 = 9 Jan)', DueSchedule::dates(DueSchedule::approvalDate(), 1) === ['2027-01-09']);
DueSchedule::pretendApprovalDate(null);
$back = $saveRule(1, 7);
$restored = $dueOf($loanId);
check('aturan: dikembalikan ke Minggu pertama menggeser cicilan belum dibayar kembali; yang sudah dibayar tetap', $restored === $sunday && $dueOf($nl['loan']) !== $nlDue && (int) $back['reapply']['installments'] >= 3);
check('aturan: tanggal baru tetap menghasilkan status terlambat/belum sesuai tanggal', DueSchedule::status($restored[1], 1, date('Y-m-d', strtotime($restored[1] . ' +1 day')))['key'] === 'TERLAMBAT' && DueSchedule::status($restored[1], 1, $restored[1])['key'] === 'HARI_INI');

// rencana penerapan: hanya membaca, dan cocok dengan hasil penerapan sebenarnya
$pdoPlan = Database::pdo();
$saveRule(2, 3);   // geser dulu ke aturan lain supaya ada yang perlu digeser kembali
$saveRule(1, 7);
$beforePlan = $dueOf($loanId);
$p0 = DueSchedule::plan($pdoPlan);
check('rencana: sesudah semuanya sesuai aturan, tidak ada yang perlu digeser', $p0['changes'] === [] && $p0['loans'] === 0 && $p0['become_late'] === 0);
$unpaidId = (int) $pdoPlan->query('SELECT li.id FROM loan_installments li WHERE li.loan_id = ' . (int) $loanId . ' AND NOT EXISTS (SELECT 1 FROM installment_payments ip WHERE ip.installment_id = li.id) ORDER BY li.seq DESC LIMIT 1')->fetchColumn();
$unpaidDue = (string) $pdoPlan->query('SELECT due_date FROM loan_installments WHERE id = ' . $unpaidId)->fetchColumn();
$pdoPlan->prepare('UPDATE loan_installments SET due_date = ? WHERE id = ?')->execute([date('Y-m-t', strtotime($unpaidDue)), $unpaidId]);
$p1 = DueSchedule::plan($pdoPlan, '2099-01-01');
check('rencana: cicilan yang tanggalnya menyimpang dihitung (belum menulis apa pun), dan yang sudah lewat dihitung akan Terlambat',
    count($p1['changes']) >= 1 && $p1['loans'] >= 1 && $p1['become_late'] === 0 && DueSchedule::plan($pdoPlan, '2000-01-01')['become_late'] === 0
    && (string) $pdoPlan->query('SELECT due_date FROM loan_installments WHERE id = ' . $unpaidId)->fetchColumn() === date('Y-m-t', strtotime($unpaidDue)));
$ap = DueSchedule::reapply($pdoPlan, new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.1']), ['id' => 1, 'username' => 'uji', 'roles' => ['HEAD']]);
check('rencana: penerapan menggeser persis sejumlah rencana lalu rencana kosong lagi', $ap['installments'] === count($p1['changes']) && DueSchedule::plan($pdoPlan)['changes'] === []);

// bulan jatuh tempo mengikuti BULAN PINJAMAN, bukan tanggal validasi: pinjaman bulan lalu yang baru divalidasi hari ini
$mid1x = (int) one('SELECT id FROM period_months WHERE month_date = ?', [$m1]);
[$e, $d] = LoanService::parse(['member_id' => 3, 'period_month_id' => $mid1x, 'principal' => '1.200.000', 'tenor' => '3', 'trx_date' => $m1, 'confirm_duplicate' => '1']);
$loanPrev = LoanService::create(req(), $beta, $d, true);
$loanPrevId = (int) one('SELECT id FROM loans WHERE transaction_id = ?', [$loanPrev]);
DueSchedule::pretendApprovalDate(date('Y-m-d', strtotime('+5 months', strtotime($m0))));   // divalidasi jauh kemudian
ValidationService::approve(req(), $head, $loanPrev, ver($loanPrev), null);
DueSchedule::pretendApprovalDate(null);
$prevDue = array_column(Database::select('SELECT due_date FROM loan_installments WHERE loan_id = ? ORDER BY seq', [$loanPrevId]), 'due_date');
check('bulan pinjaman: pinjaman bulan lalu yang divalidasi belakangan tetap jatuh tempo cicilan 1 = bulan ini, 2 = bulan depan, 3 = dua bulan lagi',
    $prevDue === DueSchedule::dates($m1, 3) && substr($prevDue[0], 0, 7) === substr($m0, 0, 7));

echo "\n";
if ($failed === []) {
    echo "Semua {$passed} pemeriksaan lulus.\n";
    exit(0);
}
echo "{$passed} lulus, " . count($failed) . " gagal.\n";
exit(1);
