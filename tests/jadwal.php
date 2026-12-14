<?php
declare(strict_types=1);

/**
 * Tes Jadwal Cicilan (InstallmentScheduleService): pinjaman baru, tenor berbeda, pembayaran normal / sebagian / terlambat /
 * pelunasan lebih awal, pembayaran belum divalidasi, dibatalkan, dihapus, dibalik, perubahan status pinjaman, kesesuaian
 * sisa dengan v_loan_balances, tidak ada perubahan saldo, cakupan per peran, saringan, dan struktur ekspor.
 * MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\jadwal.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require dirname(__DIR__) . '/core/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Models\User;
use App\Services\DeletionService;
use App\Services\InstallmentScheduleService as S;
use App\Services\InstallmentService;
use App\Services\LoanService;
use App\Services\Migrator;
use App\Services\ReversalService;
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
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.1', 'HTTP_USER_AGENT' => 'tes-jadwal']);
}
function ver(int $id): string
{
    return (string) one('SELECT updated_at FROM transactions WHERE id = ?', [$id]);
}
function cash(): int
{
    return (int) one('SELECT kas_tersedia FROM v_global_summary');
}
/** Satu pinjaman dalam jadwal (cakupan Superadmin). */
function loanOf(int $loanId): array
{
    global $head;
    return S::detail($head, $loanId)['loan'] ?? [];
}
/** Status transaksi pembayaran di detail pinjaman: [label status, dihitung?] atau null. */
function payInfo(int $loanId, int $trxId): ?array
{
    global $head;
    foreach (S::detail($head, $loanId)['payments'] ?? [] as $p) {
        if ($p['transaction_id'] === $trxId) {
            return [$p['status'], $p['counts']];
        }
    }
    return null;
}

// ======================= status cicilan (murni) =======================
$t = '2026-06-15';
check('status: sisa 0 = Sudah Dibayar (walau tanggal lewat)', S::installmentStatus('2026-05-01', 0, $t)['key'] === S::SUDAH);
check('status: lewat tanggal dan ada sisa = Terlambat', S::installmentStatus('2026-06-14', 5, $t) === ['key' => S::TERLAMBAT, 'days' => 1]);
check('status: tepat hari ini = Jatuh Tempo Hari Ini', S::installmentStatus('2026-06-15', 5, $t)['key'] === S::HARI_INI);
check('status: besok sampai 7 hari = Segera Jatuh Tempo', S::installmentStatus('2026-06-16', 5, $t)['key'] === S::SEGERA && S::installmentStatus('2026-06-22', 5, $t)['key'] === S::SEGERA);
check('status: 8 hari lagi = Belum Jatuh Tempo', S::installmentStatus('2026-06-23', 5, $t)['key'] === S::BELUM);
check('status: dibayar sebagian tetap menurut tanggal (sisa > 0)', S::installmentStatus('2026-06-01', 1, $t)['key'] === S::TERLAMBAT);
check('status: semua kunci punya label dan lencana', array_keys(S::LABELS) === array_keys(S::BADGES) && count(S::LABELS) === 6);

// ======================= fixture =======================
$m1 = date('Y-m-01', strtotime('-1 month', strtotime(date('Y-m-01'))));
$m0 = date('Y-m-01');
$later = [];
for ($i = 1; $i <= 14; $i++) {
    $later[] = date('Y-m-01', strtotime("+{$i} month", strtotime($m0)));
}
$pdo->exec("INSERT INTO periods (name, start_date, end_date, status) VALUES ('Uji jadwal', '{$m1}', '" . date('Y-m-t', strtotime($later[13])) . "', 'AKTIF')");
foreach ([$m1, $m0, ...$later] as $d) {
    $pdo->exec("INSERT INTO period_months (period_id, month_date) VALUES (1, '{$d}')");
}
$mid1 = (int) one('SELECT id FROM period_months WHERE month_date = ?', [$m1]);
$mid0 = (int) one('SELECT id FROM period_months WHERE month_date = ?', [$m0]);
$today = date('Y-m-d');
foreach ([1 => 'Ketua Alfa', 2 => 'Anggota Alfa', 3 => 'Ketua Beta', 4 => 'Anggota Beta', 5 => 'Anggota Beta Lima'] as $n => $name) {
    $pdo->prepare('INSERT INTO members (member_no, name, active_from, status) VALUES (?, ?, ?, ?)')->execute([sprintf('AGT-%03d', $n), $name, $m1, 'AKTIF']);
}
$pdo->exec("INSERT INTO team_leaders (name, leader_member_id) VALUES ('Regu Alfa', 1), ('Regu Beta', 3)");
$pdo->exec("INSERT INTO member_team_assignments (member_id, team_id, valid_from) VALUES (1,1,'{$m1}'),(2,1,'{$m1}'),(3,2,'{$m1}'),(4,2,'{$m1}'),(5,2,'{$m1}')");
$ids = [];
foreach ([['ketua.alfa', ['KETUA_REGU'], 'AGT-001'], ['ketua.beta', ['KETUA_REGU'], 'AGT-003'], ['kepala', ['HEAD'], null], ['anggota4', ['ANGGOTA'], 'AGT-004'], ['anggota2', ['ANGGOTA'], 'AGT-002']] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$alfa = User::findActive($ids['ketua.alfa']);
$beta = User::findActive($ids['ketua.beta']);
$head = User::findActive($ids['kepala']);
$a4   = User::findActive($ids['anggota4']);
$a2   = User::findActive($ids['anggota2']);

// kas awal (simpanan yang disetujui)
foreach ([[$beta, 4], [$alfa, 2]] as [$actor, $member]) {
    [$e, $d] = SavingService::parse(['member_id' => $member, 'period_month_id' => $mid0, 'kind' => 'SUKARELA', 'amount' => '50.000.000', 'trx_date' => $today, 'confirm_duplicate' => '1']);
    $sv = SavingService::create(req(), $actor, $d, true);
    ValidationService::approve(req(), $head, $sv, ver($sv), null);
}
/**
 * Tanggal hasil penetapan (mengikuti BULAN PINJAMAN = bulan lalu, jadi cicilan 1 jatuh tempo bulan ini) dicatat di $GLOBALS['stamped'],
 * lalu jadwal dipindah ke "pinjaman dicairkan bulan ini" (bulan ke-n sesudah hari ini) agar skenario status di suite ini tidak
 * bergantung pada tanggal berjalannya tes. Penetapan menurut bulan pinjaman diuji tersendiri di tests/duedate.php dan di pemeriksaan tenor.
 */
function approveNormalize(int $loanId): void
{
    global $today, $pdo;
    $rows = Database::select('SELECT id FROM loan_installments WHERE loan_id = ? ORDER BY seq', [$loanId]);
    $GLOBALS['stamped'][$loanId] = array_column(Database::select('SELECT due_date FROM loan_installments WHERE loan_id = ? ORDER BY seq', [$loanId]), 'due_date');
    $dates = App\Services\DueSchedule::dates($today, count($rows));
    foreach ($rows as $i => $r) {
        $pdo->prepare('UPDATE loan_installments SET due_date = ? WHERE id = ?')->execute([$dates[$i], (int) $r['id']]);
    }
}
/** Pinjaman dicairkan bulan lalu (supaya bisa dibayar bulan ini); disetujui sekarang bila $approve. @return array{trx:int,loan:int} */
function newLoan(array $actor, int $member, string $principal, int $tenor, bool $approve = true): array
{
    global $mid1, $m1, $head;
    [$e, $d] = LoanService::parse(['member_id' => $member, 'period_month_id' => $mid1, 'principal' => $principal, 'tenor' => (string) $tenor, 'trx_date' => $m1, 'confirm_duplicate' => '1']);
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    $trx = LoanService::create(req(), $actor, $d, true);
    $loanId = (int) one('SELECT id FROM loans WHERE transaction_id = ?', [$trx]);
    if ($approve) {
        ValidationService::approve(req(), $head, $trx, ver($trx), null);
        approveNormalize($loanId);
    }
    return ['trx' => $trx, 'loan' => $loanId];
}
/** Pembayaran angsuran bulan ini; $approve=false = dibiarkan menunggu validasi. */
function pay(array $actor, int $member, string $amount, bool $approve = true): int
{
    global $mid0, $today, $head;
    [$e, $d] = InstallmentService::parse(['member_id' => $member, 'period_month_id' => $mid0, 'amount' => $amount, 'trx_date' => $today, 'confirm_duplicate' => '1']);
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    $id = InstallmentService::create(req(), $actor, $d, true);
    if ($approve) {
        ValidationService::approve(req(), $head, $id, ver($id), null);
    }
    return $id;
}
$pdo->exec("UPDATE settings SET setting_value = '12' WHERE setting_key = 'loan_tenor_max'");   // pengaturan sah (batas 1-12) agar tenor 6 dan 12 bisa diuji
$pdo->exec("UPDATE settings SET setting_value = '50000000' WHERE setting_key = 'loan_max_amount'");
$noFilter = ['q' => '', 'anggota' => 0, 'team' => 0, 'ketua' => 0, 'status' => '', 'dari' => '', 'sampai' => '', 'view' => 'pinjaman', 'page' => 1];

// ======================= pinjaman baru dan tenor berbeda =======================
check('belum ada pinjaman: daftar kosong, ringkasan nol', S::page($head, $noFilter)['rows'] === [] && S::page($head, $noFilter)['summary']['loans'] === 0);
$tenors = [1 => ['500.000', 4], 3 => ['3.000.000', 4], 6 => ['6.000.000', 2], 12 => ['12.000.000', 2]];
$L = [];
foreach ($tenors as $tenor => [$pr, $member]) {
    $L[$tenor] = newLoan($member === 4 ? $beta : $alfa, $member, $pr, $tenor, false);
}
check('pinjaman belum disetujui (menunggu validasi) tidak muncul di jadwal', S::page($head, $noFilter)['rows'] === [] && S::detail($head, $L[3]['loan']) === null);
foreach ($L as $l) {
    ValidationService::approve(req(), $head, $l['trx'], ver($l['trx']), null);
    approveNormalize($l['loan']);
}
$all = S::page($head, $noFilter);
check('setelah disetujui: keempat pinjaman muncul, semuanya Belum Jatuh Tempo', $all['summary']['loans'] === 4 && count($all['rows']) === 4 && array_values(array_unique(array_column($all['rows'], 'status'))) === [S::BELUM]);
foreach ($tenors as $tenor => [$pr, $member]) {
    $ln  = loanOf($L[$tenor]['loan']);
    $row = Database::select('SELECT principal, total_interest FROM loans WHERE id = ?', [$L[$tenor]['loan']])[0];
    $sumDue = (int) array_sum(array_column($ln['items'], 'amount_due'));
    check("tenor {$tenor}: jumlah cicilan = tenor, jumlah kewajiban = pokok + bunga", count($ln['items']) === $tenor && $sumDue === (int) $row['principal'] + (int) $row['total_interest'] && $ln['total_due'] === $sumDue);
    check("tenor {$tenor}: seq 1..n, jatuh tempo naik tiap bulan dari tanggal persetujuan", array_column($ln['items'], 'seq') === range(1, $tenor) && array_column($ln['items'], 'due_date') === App\Services\DueSchedule::dates($today, $tenor));
    check("tenor {$tenor}: penetapan saat disetujui mengikuti bulan pinjaman (bulan lalu): cicilan 1 jatuh tempo bulan ini, bukan bulan validasi", ($GLOBALS['stamped'][$L[$tenor]['loan']] ?? null) === App\Services\DueSchedule::dates($m1, $tenor));
    check("tenor {$tenor}: belum dibayar, sisa = total tagihan, berikutnya cicilan ke-1", $ln['paid'] === 0 && $ln['outstanding'] === $sumDue && $ln['next']['seq'] === 1 && $ln['status'] === S::BELUM);
}
$cashAfterLoans = cash();
S::page($head, $noFilter);
S::report($head, S::filters([], $head));
check('membuka jadwal dan ekspor tidak mengubah kas', cash() === $cashAfterLoans);
check('bunga dan tenor tampil dari data pinjaman (bukan dihitung ulang)', loanOf($L[12]['loan'])['tenor'] === 12 && loanOf($L[12]['loan'])['interest'] === (int) one('SELECT total_interest FROM loans WHERE id = ?', [$L[12]['loan']]));

// ======================= pembayaran: menunggu validasi, dibatalkan, normal, sebagian =======================
$beta4 = $L[3]['loan'];   // pinjaman anggota 4, tenor 3
$ln0   = loanOf($beta4);
$inst1 = $ln0['items'][0]['amount_due'];
$pending = pay($beta, 4, '300.000', false);   // pinjaman tertua anggota 4 = tenor 1   // pinjaman tertua anggota 4 (tenor 1) dibayar dulu
$one = loanOf($L[1]['loan']);
check('menunggu validasi: sisa dan status TIDAK berubah, hanya tercatat sebagai menunggu', $one['paid'] === 0 && $one['status'] === S::BELUM && $one['items'][0]['pending'] === 300000 && payInfo($L[1]['loan'], $pending) === ['Menunggu validasi', false]);
InstallmentService::cancel(req(), $beta, $pending, 'Salah catat', ver($pending));
check('dibatalkan: tidak pernah mengurangi sisa; tidak dihitung', loanOf($L[1]['loan'])['paid'] === 0 && loanOf($L[1]['loan'])['items'][0]['pending'] === 0 && payInfo($L[1]['loan'], $pending) === ['Dibatalkan', false]);
$cashBeforePay = cash();
$p1 = pay($beta, 4, (string) loanOf($L[1]['loan'])['total_due']);   // pokok + bunga di muka (2% x 1 bulan)
$l1 = loanOf($L[1]['loan']);
check('pembayaran normal melunasi pinjaman tenor 1: Lunas, tanpa cicilan berikutnya', $l1['status'] === S::LUNAS && $l1['outstanding'] === 0 && $l1['next'] === null && $l1['items'][0]['status'] === S::SUDAH);
$bal = Database::select('SELECT loan_status, paid, outstanding FROM v_loan_balances WHERE loan_id = ?', [$L[1]['loan']])[0];
check('lunas: terbayar/sisa/status jadwal = v_loan_balances', $bal['loan_status'] === 'LUNAS' && $l1['paid'] === (int) $bal['paid'] && $l1['outstanding'] === (int) $bal['outstanding']);
check('pembayaran menambah kas sebesar pembayaran (sumber kas tetap transaksi, bukan jadwal)', cash() === $cashBeforePay + $l1['total_due']);

// pembayaran sebagian cicilan ke-1 pinjaman tenor 3
$part = pay($beta, 4, '100.000');
$ln = loanOf($beta4);
check('sebagian: sisa cicilan ke-1 = kewajiban - 100.000, bertanda sebagian, berikutnya tetap cicilan ke-1', $ln['items'][0]['paid'] === 100000 && $ln['items'][0]['remaining'] === $inst1 - 100000 && $ln['items'][0]['partial'] === true && $ln['next']['seq'] === 1 && $ln['next']['remaining'] === $inst1 - 100000);
check('sebagian: tanggal bayar terakhir dari transaksi yang disetujui; cicilan lain kosong', $ln['items'][0]['last_paid_on'] === $today && $ln['items'][1]['last_paid_on'] === null);
check('sebagian: total terbayar 100.000, sisa = total - 100.000 (tidak dihitung ganda)', $ln['paid'] === 100000 && $ln['outstanding'] === $ln['total_due'] - 100000);
$rest = pay($beta, 4, (string) ($inst1 - 100000));
$ln = loanOf($beta4);
check('cicilan ke-1 dilunasi: Sudah Dibayar, berikutnya ke-2', $ln['items'][0]['status'] === S::SUDAH && $ln['items'][0]['remaining'] === 0 && $ln['next']['seq'] === 2 && $ln['paid'] === $inst1);

// ======================= dihapus dan dibalik =======================
DeletionService::delete(req(), $head, $rest, 'Salah nominal');
$ln = loanOf($beta4);
check('pembayaran dihapus: cicilan ke-1 kembali memiliki sisa (hanya 100.000 terbayar)', $ln['items'][0]['paid'] === 100000 && $ln['items'][0]['remaining'] === $inst1 - 100000 && $ln['paid'] === 100000 && $ln['next']['seq'] === 1);
check('pembayaran dihapus: tampil di detail sebagai Dihapus dan tidak dihitung', payInfo($beta4, $rest) === ['Dihapus', false]);
$rest2 = pay($beta, 4, (string) ($inst1 - 100000));
$rev = ReversalService::request(req(), $beta, $rest2, 'Salah anggota');
check('pembalik menunggu validasi: pembayaran asli tetap dihitung', loanOf($beta4)['items'][0]['status'] === S::SUDAH);
ValidationService::approve(req(), $head, $rev, ver($rev), null);
$ln = loanOf($beta4);
check('pembalik disetujui: cicilan ke-1 kembali memiliki sisa; tidak dihitung ganda', $ln['items'][0]['paid'] === 100000 && $ln['paid'] === 100000 && $ln['next']['seq'] === 1);

// ======================= pelunasan lebih awal =======================
$out = loanOf($beta4)['outstanding'];
pay($beta, 4, (string) $out);
$ln = loanOf($beta4);
check('pelunasan lebih awal: semua cicilan Sudah Dibayar, pinjaman Lunas, tanpa cicilan berikutnya', $ln['status'] === S::LUNAS && $ln['outstanding'] === 0 && $ln['next'] === null && array_values(array_unique(array_column($ln['items'], 'status'))) === [S::SUDAH]);
check('pelunasan lebih awal: terbayar = total tagihan dan v_loan_balances LUNAS', $ln['paid'] === $ln['total_due'] && one('SELECT loan_status FROM v_loan_balances WHERE loan_id = ?', [$beta4]) === 'LUNAS');
$ex = null;
try {
    pay($beta, 4, '1.000');
} catch (Throwable $t2) {
    $ex = $t2;
}
check('kelebihan bayar ditolak oleh aturan existing; sisa tidak pernah negatif', $ex !== null && loanOf($beta4)['outstanding'] === 0);

// ======================= pembalik pinjaman (status pinjaman berubah) =======================
$six = $L[6]['loan'];
check('pinjaman tenor 6 aktif sebelum dibalik', loanOf($six)['status'] === S::BELUM);
$lrev = ReversalService::request(req(), $alfa, $L[6]['trx'], 'Pinjaman keliru');
check('pembalik pinjaman menunggu: pinjaman tetap tampil', S::detail($head, $six) !== null);
ValidationService::approve(req(), $head, $lrev, ver($lrev), null);
check('pinjaman dibalik: hilang dari jadwal (bukan lagi kewajiban)', S::detail($head, $six) === null && !in_array($six, array_column(S::page($head, $noFilter, true)['rows'], 'loan_id'), true));

// ======================= status menurut tanggal (fixture tanggal eksplisit) =======================
$tid = static function (string $type, int $member, int $team, int $amount, string $date): int {
    static $n = 0;
    $n++;
    global $mid0;
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO transactions (trx_no, doc_no, type, member_id, team_id, period_month_id, trx_date, amount) VALUES (?,?,?,?,?,?,?,?)')
        ->execute(["T-JD-{$n}", "JD-{$n}", $type, $member, $team, $mid0, $date, $amount]);
    return (int) $pdo->lastInsertId();
};
$mk = static function (int $member, int $team, array $dueDates, array $months, int $each = 100) use ($tid): array {
    $pdo = Database::pdo();
    $id  = $tid('PENCAIRAN_PINJAMAN', $member, $team, $each * count($dueDates), date('Y-m-d'));
    $pdo->prepare('INSERT INTO loans (transaction_id, member_id, principal, tenor_months, rate_pct_month, total_interest, disbursed_on) VALUES (?,?,?,?,?,?,?)')
        ->execute([$id, $member, $each * count($dueDates), count($dueDates), '2.00', 0, date('Y-m-d')]);
    $loanId = (int) $pdo->lastInsertId();
    $inst = [];
    foreach ($dueDates as $i => $dd) {
        $pdo->prepare('INSERT INTO loan_installments (loan_id, seq, due_month_id, due_date, amount_due) VALUES (?,?,?,?,?)')->execute([$loanId, $i + 1, $months[$i], $dd, $each]);
        $inst[] = (int) $pdo->lastInsertId();
    }
    $pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$id}");
    $pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$id}");
    return ['trx' => $id, 'loan' => $loanId, 'inst' => $inst];
};
$d  = static fn (int $days): string => date('Y-m-d', strtotime(($days >= 0 ? '+' : '') . $days . ' day'));
$fx = $mk(5, 2, [$d(-5), $d(0), $d(3), $d(30)], [$mid1, $mid0, $mid0, $mid0]);
$ln = loanOf($fx['loan']);
check('fixture tanggal: Terlambat / Hari Ini / Segera / Belum menurut tanggal jatuh tempo', array_column($ln['items'], 'status') === [S::TERLAMBAT, S::HARI_INI, S::SEGERA, S::BELUM]);
check('fixture tanggal: status pinjaman = cicilan terlama yang belum lunas (Terlambat), berikutnya ke-1', $ln['status'] === S::TERLAMBAT && $ln['next']['seq'] === 1 && $ln['late'] === 1 && $ln['soon'] === 1 && $ln['today'] === 1 && $ln['items'][0]['days'] === 5);
$p = $tid('ANGSURAN', 5, 2, 40, $today);
$pdo->prepare('INSERT INTO installment_payments (transaction_id, installment_id, amount) VALUES (?,?,?)')->execute([$p, $fx['inst'][0], 40]);
$pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$p}");
check('terlambat + pembayaran menunggu validasi: sisa belum berkurang', loanOf($fx['loan'])['items'][0]['remaining'] === 100 && loanOf($fx['loan'])['items'][0]['pending'] === 40);
$pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$p}");
$ln = loanOf($fx['loan']);
check('terlambat + pembayaran sebagian disetujui: sisa 60, tetap Terlambat, dibayar sebagian', $ln['items'][0]['remaining'] === 60 && $ln['items'][0]['status'] === S::TERLAMBAT && $ln['items'][0]['partial'] === true);
$p = $tid('ANGSURAN', 5, 2, 60, $today);
$pdo->prepare('INSERT INTO installment_payments (transaction_id, installment_id, amount) VALUES (?,?,?)')->execute([$p, $fx['inst'][0], 60]);
$pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$p}");
$pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$p}");
$ln = loanOf($fx['loan']);
check('terlambat lalu dilunasi: Sudah Dibayar; pinjaman beralih ke status cicilan berikut (Hari Ini)', $ln['items'][0]['status'] === S::SUDAH && $ln['status'] === S::HARI_INI && $ln['next']['seq'] === 2 && $ln['late'] === 0);

// ======================= kesesuaian dengan sumber =======================
$every = S::page($head, $noFilter, true);
$ok = true;
foreach ($every['rows'] as $l) {
    $b  = Database::select('SELECT paid, outstanding, total_due FROM v_loan_balances WHERE loan_id = ?', [$l['loan_id']])[0];
    $ok = $ok && $l['paid'] === (int) $b['paid'] && $l['outstanding'] === (int) $b['outstanding'] && $l['total_due'] === (int) $b['total_due']
        && array_sum(array_column($l['items'], 'paid')) === (int) $b['paid'] && array_sum(array_column($l['items'], 'remaining')) === (int) $b['outstanding'];
}
check('konsistensi: tiap pinjaman, jumlah cicilan terbayar/sisa = v_loan_balances', $ok && $every['rows'] !== []);
$sv = $every['summary'];
check('konsistensi: ringkasan sisa dan terbayar = jumlah v_loan_balances (pinjaman efektif)', $sv['outstanding'] === (int) one('SELECT COALESCE(SUM(outstanding),0) FROM v_loan_balances') && $sv['paid'] === (int) one('SELECT COALESCE(SUM(paid),0) FROM v_loan_balances'));
check('ringkasan: aktif + lunas = seluruh pinjaman; lunas = 2 (tenor 1 dan tenor 3)', $sv['active'] + $sv['lunas'] === $sv['loans'] && $sv['lunas'] === 2);
check('ringkasan: terlambat 0, hari ini 1, segera 1 (dihitung per cicilan)', $sv['late'] === 0 && $sv['today'] === 1 && $sv['soon'] === 1);

// ======================= cakupan peran =======================
$members = static fn (?array $u): array => array_values(array_unique(array_column(S::page($u, S::filters([], $u), true)['rows'], 'member_id')));
$seen    = $members($head);
sort($seen);
check('Superadmin melihat semua regu (anggota 2, 4, 5)', $seen === [2, 4, 5]);
check('Ketua Regu Alfa hanya anggota regunya (2)', $members($alfa) === [2]);
$sb = $members($beta);
sort($sb);
check('Ketua Regu Beta hanya anggota regunya (4, 5)', $sb === [4, 5]);
check('Anggota hanya miliknya sendiri', $members($a4) === [4] && $members($a2) === [2]);
check('akun tanpa tautan anggota tidak melihat apa pun', S::page(['id' => 999, 'roles' => ['ANGGOTA'], 'member_id' => null, 'team_id' => null], $noFilter, true)['rows'] === []);
check('detail di luar cakupan = tidak ada (Alfa -> pinjaman Beta, Anggota 2 -> pinjaman 4, Beta -> pinjaman 2)', S::detail($alfa, $beta4) === null && S::detail($a2, $beta4) === null && S::detail($beta, $L[12]['loan']) === null && S::detail($a4, $beta4) !== null);
check('detail yang tidak ada = null', S::detail($head, 999999) === null);
check('saringan regu/ketua dipaksa 0 selain Superadmin', S::filters(['regu' => '2', 'ketua' => '3'], $alfa)['team'] === 0 && S::filters(['regu' => '2', 'ketua' => '3'], $alfa)['ketua'] === 0 && S::filters(['regu' => '2'], $head)['team'] === 2);
check('parameter anggota milik regu lain tidak membuka data (Alfa meminta anggota 4)', S::page($alfa, S::filters(['anggota' => '4'], $alfa), true)['rows'] === []);
check('pilihan Ketua Regu hanya untuk Superadmin', S::leaders($alfa) === [] && S::leaders($a4) === [] && count(S::leaders($head)) === 2);

// ======================= saringan dan pencarian =======================
$f = static fn (array $q): array => S::page($GLOBALS['head'], S::filters($q, $GLOBALS['head']), true);
check('cari nama anggota', array_values(array_unique(array_column($f(['q' => 'Lima'])['rows'], 'member_id'))) === [5]);
check('cari nomor pinjaman', count($f(['q' => (string) one('SELECT doc_no FROM transactions WHERE id = ?', [$L[12]['trx']])])['rows']) === 1);
check('cari: wildcard % dan _ bukan pola bebas', $f(['q' => '%'])['rows'] === [] && $f(['q' => '_'])['rows'] === []);
check('saring per regu', array_values(array_unique(array_column($f(['regu' => '2'])['rows'], 'team_id'))) === [2] && array_values(array_unique(array_column($f(['regu' => '1'])['rows'], 'team_id'))) === [1]);
check('saring per Ketua Regu', array_values(array_unique(array_column($f(['ketua' => '3'])['rows'], 'team_id'))) === [2] && count($f(['ketua' => '1'])['rows']) === 1);
check('saring per anggota', array_values(array_unique(array_column($f(['anggota' => '5'])['rows'], 'member_id'))) === [5]);
check('saring status per pinjaman: Terlambat 0, Hari Ini 1, Lunas 2', $f(['status' => S::TERLAMBAT])['rows'] === [] && count($f(['status' => S::HARI_INI])['rows']) === 1 && count($f(['status' => S::LUNAS])['rows']) === 2);
check('saring status Belum Jatuh Tempo = pinjaman 12 bulan', array_column($f(['status' => S::BELUM])['rows'], 'loan_id') === [$L[12]['loan']]);
check('status tidak valid diabaikan; Sudah Dibayar hanya untuk tampilan per cicilan', S::filters(['status' => 'NGAWUR'], $head)['status'] === '' && S::filters(['status' => 'SUDAH'], $head)['status'] === '' && S::filters(['status' => 'SUDAH', 'tampilan' => 'cicilan'], $head)['status'] === 'SUDAH');
$per = $f(['tampilan' => 'cicilan']);
check('per cicilan: satu baris per cicilan dari pinjaman efektif', count($per['rows']) === array_sum(array_map(static fn (array $l): int => count($l['items']), $every['rows'])));
check('per cicilan: Terlambat 0; Sudah Dibayar = cicilan lunas (1 + 3 + 1)', $f(['tampilan' => 'cicilan', 'status' => 'TERLAMBAT'])['rows'] === [] && count($f(['tampilan' => 'cicilan', 'status' => 'SUDAH'])['rows']) === 5);
$range = $f(['tampilan' => 'cicilan', 'dari' => $d(1), 'sampai' => $d(10)]);
check('periode jatuh tempo: hanya cicilan dalam rentang (fixture +3 hari)', count($range['rows']) === 1 && $range['rows'][0]['due_date'] === $d(3));
$swapped = S::filters(['dari' => $d(10), 'sampai' => $d(1)], $head);
check('rentang terbalik ditukar; tanggal ngawur dikosongkan', $swapped['dari'] === $d(1) && $swapped['sampai'] === $d(10) && S::filters(['dari' => '2026-02-30'], $head)['dari'] === '');
check('per pinjaman + rentang tanggal: pinjaman yang punya cicilan di rentang', array_column($f(['dari' => $d(1), 'sampai' => $d(10)])['rows'], 'loan_id') === [$fx['loan']]);
$pg = S::page($head, S::filters(['page' => '999'], $head));
check('paginasi aman untuk halaman di luar jangkauan', $pg['pager']['page'] === $pg['pager']['pages'] && count($pg['rows']) >= 1);

// ======================= ekspor =======================
$rp = S::report($head, S::filters([], $head));
check('ekspor per pinjaman: kolom wajib lengkap', array_column($rp['columns'], 'key') === ['member', 'team', 'leader', 'loan_no', 'date', 'principal', 'interest', 'total', 'tenor', 'installment', 'paid', 'outstanding', 'next', 'next_due', 'status']);
check('ekspor memuat SELURUH hasil saringan dan jumlahnya cocok dengan ringkasan', count($rp['rows']) === $every['summary']['loans'] && $rp['totals']['outstanding'] === $every['summary']['outstanding']);
check('ekspor mengikuti saringan aktif dan cakupan peran', count(S::report($head, S::filters(['regu' => '1'], $head))['rows']) === 1 && count(S::report($alfa, S::filters(['regu' => '2'], $alfa))['rows']) === 1 && count(S::report($a4, S::filters([], $a4))['rows']) === 2);
$rc = S::report($head, S::filters(['tampilan' => 'cicilan'], $head));
check('ekspor per cicilan: kolom jatuh tempo, nominal, dibayar, sisa, status', array_column($rc['columns'], 'key') === ['member', 'team', 'leader', 'loan_no', 'loan_month', 'seq', 'due', 'amount', 'paid', 'remaining', 'paid_on', 'status'] && count($rc['rows']) === count($per['rows']));
$ctx = ['org' => 'Uji', 'printed_by' => 'Uji', 'printed_at' => date('d-m-Y H:i')];
check('Excel (zip) dan PDF terbentuk dari struktur yang sama', str_starts_with(App\Services\ReportWorkbook::build($rp), 'PK') && str_starts_with(App\Services\ReportPdf::build($rp, $ctx), '%PDF-') && str_starts_with(App\Services\ReportPdf::build($rc, $ctx), '%PDF-'));

echo "\n";
if ($failed === []) {
    echo "Semua {$passed} pemeriksaan lulus.\n";
    exit(0);
}
echo "{$passed} lulus, " . count($failed) . " gagal.\n";
exit(1);
