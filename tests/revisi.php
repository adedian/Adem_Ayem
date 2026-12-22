<?php
declare(strict_types=1);

/**
 * Tes revisi besar (hapus transaksi Superadmin, catatan otomatis, cadangan bunga, notifikasi validasi, pusat informasi,
 * kontak regu, notifikasi jatuh tempo, dashboard per regu). MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\revisi.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require dirname(__DIR__) . '/core/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Validation;
use App\Services\InstallmentService;
use App\Services\LoanService;
use App\Services\Migrator;
use App\Services\ReversalService;
use App\Services\RuleViolation;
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
    $stmt = Database::pdo()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}
function req(): Request
{
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.1', 'HTTP_USER_AGENT' => 'tes-revisi']);
}
function audits(string $action): int
{
    return (int) one('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action]);
}
function lastAudit(string $action): array
{
    $stmt = Database::pdo()->prepare('SELECT * FROM audit_logs WHERE action = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$action]);
    $r = $stmt->fetch() ?: [];
    $r['before'] = isset($r['before_data']) ? json_decode((string) $r['before_data'], true) : null;
    $r['after']  = isset($r['after_data']) ? json_decode((string) $r['after_data'], true) : null;
    return $r;
}
function violation(callable $fn): ?array
{
    try {
        $fn();
    } catch (RuleViolation $e) {
        return $e->errors;
    }
    return null;
}
function trx(int $id): array
{
    $stmt = Database::pdo()->prepare('SELECT * FROM transactions WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: [];
}
function ver(int $id): string
{
    return (string) trx($id)['updated_at'];
}
function setting(string $key, string $value): void
{
    Database::pdo()->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$value, $key]);
}
function global_(): array
{
    return Database::pdo()->query('SELECT * FROM v_global_summary')->fetch();
}
function cash(): int
{
    return (int) global_()['kas_tersedia'];
}
function savingsOf(int $member): int
{
    return (int) one('SELECT savings_balance FROM v_member_savings WHERE member_id = ?', [$member]);
}
function issues(): int
{
    return (int) one('SELECT COUNT(*) FROM v_integrity_issues');
}
function trxCount(): int
{
    return (int) one('SELECT COUNT(*) FROM transactions');
}
/** Sisipkan transaksi mentah (opsional pembalik) lalu pindahkan ke status yang diminta lewat SQL langsung. */
function rawTrx(string $type, ?int $memberId, ?int $teamId, ?int $createdBy, int $amount, ?int $reverses = null, ?callable $prep = null, string $status = 'MENUNGGU_VALIDASI'): int
{
    static $n = 0;
    global $mid0;
    $n++;
    $pdo = Database::pdo();
    $stmt = $pdo->prepare('INSERT INTO transactions (trx_no, doc_no, type, member_id, team_id, period_month_id, trx_date, amount, reverses_id, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute(["T-RAW-{$n}", "RAW-{$n}", $type, $memberId, $teamId, $mid0, date('Y-m-d'), $amount, $reverses, $createdBy]);
    $id = (int) $pdo->lastInsertId();
    if ($type === 'SIMPANAN') {
        $pdo->exec("INSERT INTO savings (transaction_id, kind) VALUES ({$id}, 'SUKARELA')");
    }
    if ($prep !== null) {
        $prep($id);
    }
    $pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI', status_changed_at = NOW() WHERE id = {$id}");
    if ($status === 'DISETUJUI') {
        $pdo->exec("UPDATE transactions SET status = 'DISETUJUI', status_changed_at = NOW() WHERE id = {$id}");
    }
    return $id;
}

// ---------------- fixture ----------------
$m1 = date('Y-m-01', strtotime('-1 month', strtotime(date('Y-m-01'))));
$m0 = date('Y-m-01');
$later = [date('Y-m-01', strtotime('+1 month', strtotime($m0))), date('Y-m-01', strtotime('+2 month', strtotime($m0)))];
$pdo->exec("INSERT INTO periods (name, start_date, end_date, status) VALUES ('Uji', '{$m1}', '{$later[1]}', 'AKTIF')");
foreach ([$m1, $m0, ...$later] as $d) {
    $pdo->exec("INSERT INTO period_months (period_id, month_date) VALUES (1, '{$d}')");
}
$mid1 = (int) one('SELECT id FROM period_months WHERE month_date = ?', [$m1]);
$mid0 = (int) one('SELECT id FROM period_months WHERE month_date = ?', [$m0]);
$today = date('Y-m-d');

foreach ([1 => 'Ketua Alfa (Head)', 2 => 'Anggota Alfa', 3 => 'Ketua Beta', 4 => 'Anggota Beta', 5 => 'Anggota Beta 2', 6 => 'Anggota Beta 3'] as $n => $name) {
    $pdo->prepare('INSERT INTO members (member_no, name, active_from, status) VALUES (?, ?, ?, ?)')->execute([sprintf('AGT-%03d', $n), $name, $m1, 'AKTIF']);
}
$pdo->exec("INSERT INTO team_leaders (name, leader_member_id) VALUES ('Regu Alfa', 1), ('Regu Beta', 3)");
$pdo->exec("INSERT INTO member_team_assignments (member_id, team_id, valid_from) VALUES (1,1,'{$m1}'),(2,1,'{$m1}'),(3,2,'{$m1}'),(4,2,'{$m1}'),(5,2,'{$m1}'),(6,2,'{$m1}')");

$ids = [];
foreach ([['purwati', ['HEAD', 'KETUA_REGU'], 'AGT-001'], ['ketua.beta', ['KETUA_REGU'], 'AGT-003'], ['kepala2', ['HEAD'], null], ['periksa', ['HEAD'], null], ['anggota4', ['ANGGOTA'], 'AGT-004']] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$purwati  = User::findActive($ids['purwati']);
$beta     = User::findActive($ids['ketua.beta']);
$head     = User::findActive($ids['kepala2']);
$periksa  = User::findActive($ids['periksa']);
$anggota4 = User::findActive($ids['anggota4']);
setting('loan_max_amount', '0');

function saving(array $actor, int $member, string $amount, bool $submit = true): int
{
    global $mid0, $today;
    [$e, $d] = SavingService::parse(['member_id' => $member, 'period_month_id' => $mid0, 'kind' => 'SUKARELA', 'amount' => $amount, 'trx_date' => $today, 'confirm_duplicate' => '1']);
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return SavingService::create(req(), $actor, $d, $submit);
}
/** Pinjaman dicairkan bulan LALU supaya bisa dibayar bulan ini. */
function loanLastMonth(array $actor, int $member, string $principal, string $tenor): int
{
    global $mid1, $m1;
    [$e, $d] = LoanService::parse(['member_id' => $member, 'period_month_id' => $mid1, 'principal' => $principal, 'tenor' => $tenor, 'trx_date' => $m1, 'confirm_duplicate' => '1']);
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return LoanService::create(req(), $actor, $d, true);
}
function payment(array $actor, int $member, string $amount): int
{
    global $mid0, $today;
    [$e, $d] = InstallmentService::parse(['member_id' => $member, 'period_month_id' => $mid0, 'amount' => $amount, 'trx_date' => $today, 'confirm_duplicate' => '1']);
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return InstallmentService::create(req(), $actor, $d, true);
}
function approved(array $validator, int $id): int
{
    ValidationService::approve(req(), $validator, $id, ver($id), null);
    return $id;
}


use App\Services\DeletionService;
use App\Services\InterestReserveService;
use App\Services\NoteService;
use App\Services\NotificationService;
use App\Services\TeamService;

function noteRow(int $trxId): ?array
{
    $stmt = Database::pdo()->prepare('SELECT * FROM ledger_notes WHERE transaction_id = ?');
    $stmt->execute([$trxId]);
    return $stmt->fetch() ?: null;
}
function notes(): int
{
    return (int) one('SELECT COUNT(*) FROM ledger_notes');
}
function delRows(): int
{
    return (int) one('SELECT COUNT(*) FROM transaction_deletions');
}
function trxVisibleCount(): int
{
    return (int) one('SELECT COUNT(*) FROM transactions WHERE deleted_at IS NULL');
}

// ======================= dana awal =======================
$s0 = approved($head, saving($beta, 4, '20.000.000'));
check('awal: kas dan tabungan Rp 20.000.000, integritas bersih', cash() === 20000000 && savingsOf(4) === 20000000 && issues() === 0);

// ======================= #2 catatan otomatis =======================
$n0 = noteRow($s0);
check('catatan: simpanan yang disetujui langsung punya satu catatan DISETUJUI (tanggal, anggota, regu, jenis, nominal, status)', $n0 !== null && $n0['status'] === 'DISETUJUI' && $n0['type'] === 'SIMPANAN'
    && (int) $n0['member_id'] === 4 && (int) $n0['team_id'] === 2 && (int) $n0['amount'] === 20000000 && $n0['note_date'] === $today && (int) $n0['is_reversal'] === 0);
$d1 = saving($beta, 4, '300.000', false);
check('catatan: draft baru langsung tercatat berstatus DRAFT', noteRow($d1)['status'] === 'DRAFT');
[$e, $d] = SavingService::parse(['member_id' => 4, 'period_month_id' => $mid0, 'kind' => 'SUKARELA', 'amount' => '350.000', 'trx_date' => $today, 'confirm_duplicate' => '1']);
SavingService::update(req(), $beta, $d1, $d, ver($d1), false);
check('catatan: draft diubah -> catatan yang SAMA ikut berubah (tidak ganda)', (int) noteRow($d1)['amount'] === 350000 && (int) one('SELECT COUNT(*) FROM ledger_notes WHERE transaction_id = ?', [$d1]) === 1);
$before = notes();
NoteService::sync($pdo, $d1);
NoteService::sync($pdo, $d1);
check('catatan: sync berulang tidak membuat catatan ganda', notes() === $before);
SavingService::cancel(req(), $beta, $d1, 'Salah catat', ver($d1));
check('catatan: dibatalkan -> status catatan DIBATALKAN, riwayat tetap ada', noteRow($d1)['status'] === 'DIBATALKAN');
$s2 = saving($beta, 4, '1.000.000');
check('catatan: diajukan -> MENUNGGU_VALIDASI', noteRow($s2)['status'] === 'MENUNGGU_VALIDASI');
ValidationService::reject(req(), $head, $s2, ver($s2), 'Nominal tidak cocok');
check('catatan: ditolak -> DITOLAK', noteRow($s2)['status'] === 'DITOLAK');
check('catatan: biaya tidak dicatat (hanya simpanan/penarikan/pinjaman/angsuran)', (int) one("SELECT COUNT(*) FROM ledger_notes WHERE type NOT IN ('SIMPANAN','PENARIKAN','PENCAIRAN_PINJAMAN','ANGSURAN')") === 0);
$all = NoteService::search($head, [], 1);
$scoped = NoteService::search($beta, [], 1);
$alfaScoped = NoteService::search($purwati, [], 1);
check('catatan: Superadmin melihat semua; Ketua Regu hanya regunya (Beta) dan data regu lain tidak bocor', $all['totals']['n'] === notes() && $scoped['totals']['n'] === notes()
    && array_sum(array_map(static fn (array $r): int => (int) in_array((int) $r['member_id'], [3, 4, 5, 6], true), $scoped['rows'])) === count($scoped['rows']));
check('catatan: Anggota tidak punya cakupan daftar catatan (tidak ada izin)', !App\Core\Gate::allows($anggota4, 'transaction.view.all') && !App\Core\Gate::allows($anggota4, 'transaction.view.team'));

// ======================= #5 cadangan bunga =======================
$loanA = loanLastMonth($beta, 5, '10.000.000', '3');
check('cadangan: pinjaman dicatat -> snapshot 5% (bawaan) dan nominal Rp 500.000 untuk pokok Rp 10.000.000',
    (float) one('SELECT pct FROM loan_interest_reserves WHERE loan_id = (SELECT id FROM loans WHERE transaction_id = ?)', [$loanA]) === 5.0
    && (int) one('SELECT amount FROM loan_interest_reserves WHERE loan_id = (SELECT id FROM loans WHERE transaction_id = ?)', [$loanA]) === 500000);
approved($head, $loanA);
$res = array_column(InterestReserveService::byTeam(null), null, 'name');
check('cadangan: dashboard Regu Beta = Rp 500.000 setelah pinjaman disetujui; Regu Alfa 0 (tidak tercampur)', $res['Regu Beta']['amount'] === 500000 && $res['Regu Alfa']['amount'] === 0 && $res['Regu Beta']['pct'] === 5.0);
check('cadangan: pinjaman yang masih draft/menunggu tidak ikut dijumlah', array_sum(array_column(InterestReserveService::byTeam(null), 'amount')) === 500000);

// Persen cadangan per regu sudah DIHAPUS dari Master Regu (dashboard memakai Cadangan laporan bagi hasil): isian lama diabaikan.
$beta2 = Database::select('SELECT id, updated_at FROM team_leaders WHERE id = 2')[0];
[$e, $td] = TeamService::parse(['name' => 'Regu Beta', 'leader_member_id' => 3, 'is_active' => 1, 'interest_reserve_pct' => '7,5']);
check('regu: isian persen cadangan lama diabaikan (tidak ada di data terparse, tanpa galat)', $e === [] && !array_key_exists('reserve_pct', $td));
TeamService::update(req(), $head, 2, $td, (string) $beta2['updated_at']);
check('regu: menyimpan regu tidak mengubah kolom persen lama dan tidak mencatat perubahan persen', (float) one('SELECT interest_reserve_pct FROM team_leaders WHERE id = 2') === 5.0);
check('regu: form Master Regu tidak lagi memuat isian cadangan bunga', !str_contains((string) file_get_contents(dirname(__DIR__) . '/views/pages/master/team-form.php'), 'interest_reserve_pct')
    && !str_contains((string) file_get_contents(dirname(__DIR__) . '/views/pages/master/teams.php'), 'interest_reserve_pct'));
// Pengujian snapshot internal pinjaman: atur persen regu langsung di basis data (tidak ada lagi lewat tampilan).
Database::execute('UPDATE team_leaders SET interest_reserve_pct = 7.5 WHERE id = 2');
check('cadangan: riwayat TIDAK berubah (pinjaman lama tetap 5% / Rp 500.000)', (float) one('SELECT pct FROM loan_interest_reserves WHERE loan_id = (SELECT id FROM loans WHERE transaction_id = ?)', [$loanA]) === 5.0
    && InterestReserveService::byTeam(2)[0]['amount'] === 500000);
$loanB = loanLastMonth($beta, 6, '4.000.000', '3');
check('cadangan: pinjaman baru memakai 7,5% -> Rp 300.000', (float) one('SELECT pct FROM loan_interest_reserves WHERE loan_id = (SELECT id FROM loans WHERE transaction_id = ?)', [$loanB]) === 7.5
    && (int) one('SELECT amount FROM loan_interest_reserves WHERE loan_id = (SELECT id FROM loans WHERE transaction_id = ?)', [$loanB]) === 300000);
approved($head, $loanB);
check('cadangan: total Regu Beta = 500.000 + 300.000 = 800.000 (tidak dihitung ganda saat halaman dimuat ulang)', InterestReserveService::byTeam(2)[0]['amount'] === 800000 && InterestReserveService::byTeam(2)[0]['amount'] === 800000);
$loanC = loanLastMonth($purwati, 2, '2.000.000', '3');
check('cadangan: regu lain (Alfa) tetap 5% -> Rp 100.000 (persentase berbeda per regu)', (float) one('SELECT pct FROM loan_interest_reserves WHERE loan_id = (SELECT id FROM loans WHERE transaction_id = ?)', [$loanC]) === 5.0
    && (int) one('SELECT amount FROM loan_interest_reserves WHERE loan_id = (SELECT id FROM loans WHERE transaction_id = ?)', [$loanC]) === 100000);
check('cadangan: pembulatan bilangan bulat (Rp 1.000.001 x 5% = 50.000; x 2,5% = 25.000)', InterestReserveService::amount(1000001, 5.0) === 50000 && InterestReserveService::amount(1000001, 2.5) === 25000 && InterestReserveService::amount(10000000, 5.0) === 500000);
check('cadangan: saldo keuangan tidak terpengaruh (selisih 0, integritas bersih)', (int) global_()['selisih'] === 0 && issues() === 0);

// ======================= #13 notifikasi validasi =======================
$nBefore = (int) one('SELECT COUNT(*) FROM notifications');
$s3 = saving($beta, 4, '500.000');
check('notifikasi: diajukan saja belum membuat notifikasi', (int) one('SELECT COUNT(*) FROM notifications') === $nBefore);
approved($head, $s3);
$nt = Database::select('SELECT * FROM notifications WHERE transaction_id = ?', [$s3]);
check('notifikasi: disetujui -> TEPAT SATU notifikasi untuk anggota pemilik (anggota 4), belum dibaca', count($nt) === 1 && (int) $nt[0]['member_id'] === 4 && $nt[0]['kind'] === 'DISETUJUI' && $nt[0]['read_at'] === null && (int) $nt[0]['amount'] === 500000);
check('notifikasi: pemilik melihatnya dan jumlah belum dibaca benar; Ketua Regu/anggota lain tidak', NotificationService::unreadCount($anggota4) >= 1
    && array_filter(NotificationService::recent($anggota4), static fn (array $r): bool => (int) $r['transaction_id'] === $s3) !== []
    && NotificationService::unreadCount($beta) === 0 && NotificationService::recent($beta) === []);
$s4 = saving($beta, 4, '700.000');
ValidationService::reject(req(), $head, $s4, ver($s4), 'Bukti setoran tidak ada');
$rj = Database::select("SELECT * FROM notifications WHERE transaction_id = ? AND kind = 'DITOLAK'", [$s4]);
check('notifikasi: ditolak -> satu notifikasi DITOLAK dengan alasan penolakan', count($rj) === 1 && $rj[0]['note'] === 'Bukti setoran tidak ada' && NotificationService::title($rj[0]) === 'Tabungan ditolak');
$cnt = (int) one('SELECT COUNT(*) FROM notifications');
Database::pdo()->beginTransaction();
NotificationService::onStatusChange(Database::pdo(), $s4, 'MENUNGGU_VALIDASI', 'DITOLAK', (int) $rj[0]['validation_id'], 'ulang');
Database::pdo()->commit();
check('notifikasi: peristiwa validasi yang sama diproses ulang tidak membuat notifikasi ganda', (int) one('SELECT COUNT(*) FROM notifications') === $cnt);
$sX = saving($beta, 4, '100.000', false);
SavingService::cancel(req(), $beta, $sX, 'Batal', ver($sX));
check('notifikasi: pembatalan oleh pembuat tidak membuat notifikasi (bukan hasil validasi)', (int) one('SELECT COUNT(*) FROM notifications WHERE transaction_id = ?', [$sX]) === 0);
$mark = Database::select('SELECT id FROM notifications WHERE member_id = 4 AND read_at IS NULL ORDER BY id LIMIT 1')[0]['id'];
check('notifikasi: tandai dibaca hanya untuk pemilik (Ketua Regu lain gagal, pemilik berhasil)', NotificationService::markRead($beta, (int) $mark) === false && NotificationService::markRead($anggota4, (int) $mark) === true && NotificationService::markRead($anggota4, (int) $mark) === false);
$unread = NotificationService::unreadCount($anggota4);
NotificationService::markAllRead($anggota4);
check('notifikasi: tandai semua dibaca -> 0 belum dibaca; kunci member tetap', $unread >= 1 && NotificationService::unreadCount($anggota4) === 0);
$rev = ReversalService::request(req(), $beta, $s3, 'Salah anggota');
approved($head, $rev);
$nr = Database::select('SELECT * FROM notifications WHERE transaction_id = ?', [$rev]);
check('notifikasi: pembalik disetujui -> notifikasi bertanda koreksi ("Koreksi Simpanan disetujui")', count($nr) === 1 && NotificationService::title($nr[0]) === 'Koreksi Tabungan disetujui');

// ======================= #1 hapus transaksi =======================
$kasBefore = cash();
$savBefore = savingsOf(4);
check('hapus: Ketua Regu/Anggota ditolak di server walau memanggil layanan langsung', isset(violation(fn () => DeletionService::delete(req(), $beta, $s3, 'Coba'))['_form']) && isset(violation(fn () => DeletionService::delete(req(), $anggota4, $s3, 'Coba'))['_form'])
    && trx($s3)['deleted_at'] === null && delRows() === 0);
check('hapus: izin transaction.delete hanya milik Superadmin (rute dan Gate)', App\Core\Gate::allows($head, 'transaction.delete') && !App\Core\Gate::allows($beta, 'transaction.delete') && !App\Core\Gate::allows($anggota4, 'transaction.delete'));
check('hapus: alasan wajib dan maks 200 karakter', isset(violation(fn () => DeletionService::delete(req(), $head, $d1, ' '))['reason']) && isset(violation(fn () => DeletionService::delete(req(), $head, $d1, str_repeat('a', 201)))['reason']) && delRows() === 0);
check('hapus: transaksi yang tidak ada -> galat, tidak ada perubahan', isset(violation(fn () => DeletionService::delete(req(), $head, 999999, 'x'))['_form']));

// hapus draft/dibatalkan (tanpa efek saldo)
$trxVisible = trxVisibleCount();
$del = DeletionService::delete(req(), $head, $d1, 'Draft salah buat');
check('hapus: transaksi DIBATALKAN dihapus tanpa mengubah saldo; catatan jadi DIHAPUS; jejak penghapusan dan audit ada',
    $del === [trx($d1)['doc_no']] && trx($d1)['deleted_at'] !== null && cash() === $kasBefore && noteRow($d1)['status'] === 'DIHAPUS' && delRows() === 1
    && lastAudit('TRX_DELETED')['reference_no'] === trx($d1)['doc_no'] && lastAudit('TRX_DELETED')['after']['reason'] === 'Draft salah buat' && trxVisibleCount() === $trxVisible - 1);
$dr = Database::select('SELECT * FROM transaction_deletions WHERE transaction_id = ?', [$d1])[0];
check('hapus: jejak berisi siapa, jenis, nominal, status sebelum, snapshot lengkap', (int) $dr['deleted_by'] === $head['id'] && $dr['type'] === 'SIMPANAN' && (int) $dr['amount'] === 350000 && $dr['status_before'] === 'DIBATALKAN'
    && str_contains((string) $dr['snapshot_json'], 'SUKARELA') && $dr['reason'] === 'Draft salah buat');
check('hapus: dua kali berturut-turut (kirim ulang) ditolak, tidak ada baris ganda', isset(violation(fn () => DeletionService::delete(req(), $head, $d1, 'Lagi'))['_form']) && delRows() === 1);
check('hapus: transaksi terhapus tidak muncul lagi di pencarian/detail', Transaction::findScoped($head, $d1) === null && array_filter(Transaction::search($head, [], 1)['rows'], static fn (array $r): bool => (int) $r['id'] === $d1) === []);

// hapus simpanan DISETUJUI: saldo berkurang konsisten
$s5 = approved($head, saving($beta, 4, '2.000.000'));
$kas5 = cash();
$sav5 = savingsOf(4);
DeletionService::delete(req(), $head, $s5, 'Salah input nominal');
check('hapus: simpanan DISETUJUI Rp 2.000.000 dihapus -> kas dan tabungan turun tepat Rp 2.000.000, selisih 0, integritas bersih',
    cash() === $kas5 - 2000000 && savingsOf(4) === $sav5 - 2000000 && (int) global_()['selisih'] === 0 && issues() === 0 && noteRow($s5)['status'] === 'DIHAPUS');
check('hapus: transaksi terhapus tidak bisa dikoreksi/ditolak/disetujui lagi', isset(violation(fn () => ReversalService::request(req(), $beta, $s5, 'x'))['_form']) && isset(violation(fn () => ValidationService::approve(req(), $head, $s5, ver($s5), null))['_form']));
check('hapus: trigger database menolak soft-delete tanpa jejak penghapusan', (function () use ($pdo): bool {
    $id = (int) one("SELECT id FROM transactions WHERE status = 'DISETUJUI' AND deleted_at IS NULL AND type = 'SIMPANAN' ORDER BY id LIMIT 1");
    try {
        $pdo->exec("UPDATE transactions SET deleted_at = NOW() WHERE id = {$id}");
        $pdo->exec("UPDATE transactions SET deleted_at = NULL WHERE id = {$id}");
        return false;
    } catch (PDOException) {
        return true;
    }
})());
check('hapus: jejak penghapusan append-only (tidak bisa diubah atau dihapus)', (function () use ($pdo): bool {
    $n = 0;
    foreach (["UPDATE transaction_deletions SET reason = 'x'", 'DELETE FROM transaction_deletions'] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException) {
            $n++;
        }
    }
    return $n === 2;
})());

// hapus satu baris riwayat penghapusan: hanya lewat layanan (Superadmin), jejaknya masuk audit, transaksi tetap terhapus
check('hapus riwayat: DELETE langsung lewat SQL tetap ditolak trigger (penanda sesi tidak menyala)', (function () use ($pdo): bool {
    try {
        $pdo->exec('DELETE FROM transaction_deletions');
        return false;
    } catch (PDOException) {
        return true;
    }
})());
$purgeBefore = delRows();
$purgeDoc = DeletionService::purgeLog(req(), $head, (int) $dr['id']);
check('hapus riwayat: Superadmin menghapus satu baris; baris hilang, transaksi tetap terhapus, penanda sesi dimatikan lagi',
    $purgeDoc === $dr['doc_no'] && delRows() === $purgeBefore - 1 && (int) one('SELECT COUNT(*) FROM transaction_deletions WHERE id = ?', [$dr['id']]) === 0
    && trx($d1)['deleted_at'] !== null && one('SELECT @purge_deletion_log') === null);
$purgeAudit = lastAudit('DELETION_LOG_PURGED');
check('hapus riwayat: isi baris yang dihapus tersalin ke audit (nomor, alasan, pelaku asal, nominal)',
    $purgeAudit['reference_no'] === $dr['doc_no'] && $purgeAudit['before']['reason'] === 'Draft salah buat' && (int) $purgeAudit['before']['amount'] === 350000
    && (int) $purgeAudit['before']['log_id'] === (int) $dr['id']);
check('hapus riwayat: kirim ulang (baris sudah tidak ada) ditolak dengan pesan', isset(violation(fn () => DeletionService::purgeLog(req(), $head, (int) $dr['id']))['_form']));
check('hapus riwayat: setelah satu baris dihapus, DELETE langsung tetap ditolak lagi', (function () use ($pdo): bool {
    try {
        $pdo->exec('DELETE FROM transaction_deletions');
        return false;
    } catch (PDOException) {
        return true;
    }
})());
check('hapus riwayat: pengguna non-Superadmin ditolak layanan, baris utuh', (function () use ($purgeBefore): bool {
    $row = (int) one('SELECT MIN(id) FROM transaction_deletions');
    $other = ['id' => 0, 'username' => 'bukan-superadmin', 'roles' => ['BENDAHARA']];
    return isset(violation(fn () => DeletionService::purgeLog(req(), $other, $row))['_form']) && delRows() === $purgeBefore - 1;
})());

// hapus ditolak bila membuat saldo tabungan negatif / kas negatif
$sA = approved($head, saving($beta, 5, '1.000.000'));
$wd = (int) one('SELECT 1');   // placeholder agar variabel terpakai
check('hapus: simpanan yang uangnya sudah terpakai pinjaman -> ditolak (kas akan negatif) dan SEMUA berubah kembali', (function () use ($head, $s0, $pdo): bool {
    $kas = cash();
    $sav = savingsOf(4);
    $cntNotes = notes();
    $v = violation(fn () => DeletionService::delete(req(), $head, $s0, 'Mau hapus dana awal'));
    return $v !== null && trx($s0)['deleted_at'] === null && cash() === $kas && savingsOf(4) === $sav && notes() === $cntNotes && noteRow($s0)['status'] === 'DISETUJUI' && issues() === 0;
})());

// pinjaman dengan pembayaran: diblokir sampai pembayaran dihapus
$pay1 = approved($head, payment($beta, 5, '500.000'));
$v = violation(fn () => DeletionService::delete(req(), $head, $loanA, 'Pinjaman salah'));
check('hapus: pinjaman yang punya pembayaran angsuran diblokir dengan menyebut nomor pembayarannya', $v !== null && str_contains((string) $v['_form'], trx($pay1)['doc_no']) && trx($loanA)['deleted_at'] === null);
$piutangBefore = (int) global_()['piutang_beredar'];
DeletionService::delete(req(), $head, $pay1, 'Pembayaran salah anggota');
check('hapus: pembayaran dihapus -> piutang naik sebesar angsuran, cicilan terbuka lagi, integritas bersih', (int) global_()['piutang_beredar'] > $piutangBefore && issues() === 0 && (int) global_()['selisih'] === 0);
$kasL = cash();
DeletionService::delete(req(), $head, $loanA, 'Pinjaman dibatalkan');
check('hapus: setelah pembayaran terhapus, pinjaman bisa dihapus; piutang turun, kas naik sebesar pokok, cadangan keluar dari dashboard',
    cash() === $kasL + 10000000 && issues() === 0 && InterestReserveService::byTeam(2)[0]['amount'] === 300000 && noteRow($loanA)['status'] === 'DIHAPUS');

// hapus transaksi asal beserta pembaliknya (cascade, saldo netto tetap)
$s6 = approved($head, saving($beta, 4, '800.000'));
$rev6 = approved($head, ReversalService::request(req(), $beta, $s6, 'Salah'));
$kas6 = cash();
$del6 = DeletionService::delete(req(), $head, $s6, 'Koreksi dobel');
check('hapus: asal + pembalik yang sama-sama disetujui terhapus bersama; saldo tidak berubah; satu root, dua jejak',
    count($del6) === 2 && trx($s6)['deleted_at'] !== null && trx($rev6)['deleted_at'] !== null && cash() === $kas6 && issues() === 0
    && (int) one('SELECT COUNT(DISTINCT root_id) FROM transaction_deletions WHERE transaction_id IN (?, ?)', [$s6, $rev6]) === 1 && noteRow($rev6)['status'] === 'DIHAPUS');
// hapus pembalik saja -> asal hidup lagi
$s7 = approved($head, saving($beta, 4, '900.000'));
$rev7 = approved($head, ReversalService::request(req(), $beta, $s7, 'Salah'));
$kas7 = cash();
DeletionService::delete(req(), $head, $rev7, 'Pembalik keliru');
check('hapus: pembalik saja dihapus -> transaksi asal berlaku lagi dan saldo naik Rp 900.000', trx($s7)['deleted_at'] === null && cash() === $kas7 + 900000 && issues() === 0);
check('hapus: transaksi asal yang hidup lagi bisa dikoreksi ulang (pembalik hidup sudah tidak ada)', ReversalService::offer($beta, array_merge(trx($s7), ['reverses_doc_no' => null]))['live'] === null);

// periode tertutup
$closedTrx = approved($head, saving($beta, 4, '111.000'));
$pdo->exec("UPDATE periods SET status = 'DITUTUP' WHERE id = 1");
$v = violation(fn () => DeletionService::delete(req(), $head, $closedTrx, 'Coba di periode tutup'));
check('hapus: transaksi DISETUJUI di periode yang sudah ditutup ditolak', $v !== null && str_contains((string) $v['_form'], 'periode') && trx($closedTrx)['deleted_at'] === null);
$pdo->exec("UPDATE periods SET status = 'AKTIF' WHERE id = 1");

check('akhir bagian 1: selisih global 0 dan integritas bersih; semua penghapusan punya audit', (int) global_()['selisih'] === 0 && issues() === 0 && audits('TRX_DELETED') === delRows() + audits('DELETION_LOG_PURGED'));


// ======================================================================================================================
// BAGIAN 2: Pusat Informasi (pengumuman), pengingat jatuh tempo, dashboard, kontak regu, navigasi bawah, PDF
// ======================================================================================================================
use App\Services\AnnouncementService;
use App\Services\DueNotificationService;
use App\Services\Navigation;
use App\Services\ReportPdf;

function ann(array $actor, array $in): int
{
    [$e, $d] = AnnouncementService::parse($in);
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return AnnouncementService::create(req(), $actor, $d);
}
function visibleIds(array $user): array
{
    return array_map(static fn (array $r): int => (int) $r['id'], AnnouncementService::listFor($user, 1)['rows']);
}
$betaLeader = User::findActive($ids['ketua.beta']);

// --- pengumuman: sasaran dan kebocoran antar-regu ---
$aAll   = ann($head, ['title' => 'Untuk semua', 'body' => 'Isi A', 'target_type' => 'SEMUA', 'status' => 'TERBIT']);
$aAlfa  = ann($head, ['title' => 'Regu Alfa saja', 'body' => 'Isi B', 'target_type' => 'REGU', 'target_ids' => [1], 'status' => 'TERBIT']);
$aBeta  = ann($head, ['title' => 'Regu Beta saja', 'body' => 'Isi C', 'target_type' => 'REGU', 'target_ids' => [2], 'status' => 'TERBIT']);
$aA4    = ann($head, ['title' => 'Khusus anggota 4', 'body' => 'Isi D', 'target_type' => 'ANGGOTA', 'target_ids' => [4], 'status' => 'TERBIT']);
$aDraft = ann($head, ['title' => 'Masih draf', 'body' => 'Isi E', 'target_type' => 'SEMUA', 'status' => 'DRAFT']);
$aKetua = ann($head, ['title' => 'Untuk Ketua Beta', 'body' => 'Isi F', 'target_type' => 'KETUA', 'target_ids' => [2], 'status' => 'TERBIT']);

$vHead = visibleIds($head);
check('pengumuman: Superadmin melihat semua termasuk draf', count(array_intersect([$aAll, $aAlfa, $aBeta, $aA4, $aDraft, $aKetua], $vHead)) === 6);
$vA4 = visibleIds($anggota4);
check('pengumuman: anggota hanya melihat yang ditujukan kepadanya (semua, regunya, dirinya); tidak regu lain, tidak draf, tidak khusus ketua',
    in_array($aAll, $vA4, true) && in_array($aBeta, $vA4, true) && in_array($aA4, $vA4, true)
    && !in_array($aAlfa, $vA4, true) && !in_array($aDraft, $vA4, true) && !in_array($aKetua, $vA4, true));
$vBeta = visibleIds($beta);
check('pengumuman: Ketua Regu Beta melihat yang untuk semua, regunya, dan ketua tertentu; tidak regu Alfa, tidak khusus anggota 4, tidak draf Superadmin',
    in_array($aAll, $vBeta, true) && in_array($aBeta, $vBeta, true) && in_array($aKetua, $vBeta, true)
    && !in_array($aAlfa, $vBeta, true) && !in_array($aDraft, $vBeta, true));
check('pengumuman: anggota tidak bisa membuka detail pengumuman regu lain atau draf (findVisible = null)',
    AnnouncementService::findVisible($anggota4, $aAlfa) === null && AnnouncementService::findVisible($anggota4, $aDraft) === null && AnnouncementService::findVisible($anggota4, $aBeta) !== null);
check('pengumuman: anggota tidak punya hak membuat; Ketua Regu dan Superadmin punya', !AnnouncementService::canCreate($anggota4) && AnnouncementService::canCreate($beta) && AnnouncementService::canCreate($head));
$v = violation(fn () => ann($beta, ['title' => 'Bocor ke Alfa', 'body' => 'x', 'target_type' => 'REGU', 'target_ids' => [1], 'status' => 'TERBIT']));
check('pengumuman: Ketua Regu Beta ditolak menujukan pengumuman ke regu Alfa (tidak ada kebocoran silang regu)', $v !== null);
$v = violation(fn () => ann($beta, ['title' => 'Semua', 'body' => 'x', 'target_type' => 'SEMUA', 'status' => 'TERBIT']));
check('pengumuman: Ketua Regu tidak boleh menyiarkan ke semua pengguna', $v !== null);
$v = violation(fn () => ann($beta, ['title' => 'Ke anggota alfa', 'body' => 'x', 'target_type' => 'ANGGOTA', 'target_ids' => [2], 'status' => 'TERBIT']));
check('pengumuman: Ketua Regu Beta ditolak menujukan ke anggota regu Alfa', $v !== null);
$aOwn = ann($beta, ['title' => 'Rapat regu Beta', 'body' => 'Kumpul Sabtu', 'target_type' => 'REGU', 'target_ids' => [2], 'status' => 'TERBIT']);
check('pengumuman: Ketua Regu membuat untuk regunya sendiri; anggota regu Beta melihatnya, Superadmin juga',
    in_array($aOwn, visibleIds($anggota4), true) && in_array($aOwn, $vHead === [] ? [] : visibleIds($head), true));
check('pengumuman: judul/isi kosong dan sasaran tak dikenal ditolak oleh parse', AnnouncementService::parse(['title' => '', 'body' => '', 'target_type' => 'X'])[0] !== []);
$xss = ann($head, ['title' => '<script>alert(1)</script>', 'body' => 'a', 'target_type' => 'SEMUA', 'status' => 'TERBIT']);
check('pengumuman: judul disimpan sebagai teks (tag tidak dieksekusi; di tampilan selalu e())', str_contains((string) one('SELECT title FROM announcements WHERE id = ?', [$xss]), 'alert(1)'));
AnnouncementService::delete(req(), $head, $aAll);
check('pengumuman: hapus = soft delete; hilang dari semua daftar, jejak audit tercatat', !in_array($aAll, visibleIds($head), true) && !in_array($aAll, visibleIds($anggota4), true) && (int) one('SELECT COUNT(*) FROM announcements WHERE id = ? AND deleted_at IS NOT NULL', [$aAll]) === 1 && audits('ANNOUNCEMENT_DELETED') >= 1);
$verBeta = (string) one('SELECT updated_at FROM announcements WHERE id = ?', [$aBeta]);
$denied = false;
try {
    AnnouncementService::update(req(), $beta, $aBeta, ['title' => 'Ubah', 'body' => 'y', 'target_type' => 'REGU', 'target_ids' => [2], 'status' => 'TERBIT'], $verBeta);
} catch (Throwable $e) {
    $denied = true;
}
check('pengumuman: Ketua Regu tidak bisa mengubah pengumuman milik Superadmin (hanya miliknya sendiri)', $denied && (string) one('SELECT title FROM announcements WHERE id = ?', [$aBeta]) === 'Regu Beta saja' && !AnnouncementService::canEdit($beta, ['created_by' => (int) $head['id']]) && AnnouncementService::canEdit($beta, ['created_by' => (int) $beta['id']]));
$verOwn = (string) one('SELECT updated_at FROM announcements WHERE id = ?', [$aOwn]);
AnnouncementService::update(req(), $beta, $aOwn, ['title' => 'Rapat regu Beta (ubah)', 'body' => 'Kumpul Minggu', 'target_type' => 'REGU', 'target_ids' => [2], 'status' => 'TERBIT'], $verOwn);
check('pengumuman: pemilik (Ketua Regu) bisa mengubah miliknya; perubahan tercatat di audit', (string) one('SELECT title FROM announcements WHERE id = ?', [$aOwn]) === 'Rapat regu Beta (ubah)' && audits('ANNOUNCEMENT_UPDATED') >= 1);

// --- pengingat jatuh tempo: hanya Superadmin, mengikuti transaksi sungguhan ---
// Jadwal cicilan hanya bisa diatur saat DRAFT (pemicu basis data): atur tanggal jatuh tempo uji pada draf, lalu ajukan dan setujui.
[$eL, $dL] = LoanService::parse(['member_id' => 5, 'period_month_id' => $mid1, 'principal' => '3.000.000', 'tenor' => '3', 'trx_date' => $m1, 'confirm_duplicate' => '1']);
$dueLoan = LoanService::create(req(), $beta, $dL, false);
$loanId  = (int) one('SELECT id FROM loans WHERE transaction_id = ?', [$dueLoan]);
$pdo->exec("UPDATE loan_installments SET due_date = DATE_SUB(CURDATE(), INTERVAL 10 DAY) WHERE loan_id = {$loanId} AND seq = 1");
$pdo->exec("UPDATE loan_installments SET due_date = DATE_ADD(CURDATE(), INTERVAL 40 DAY) WHERE loan_id = {$loanId} AND seq > 1");
LoanService::submit(req(), $beta, $dueLoan, ver($dueLoan));
approved($head, $dueLoan);
$dueH = DueNotificationService::forUser($head);
$mine = array_values(array_filter($dueH['late'], static fn (array $i): bool => $i['loan_id'] === $loanId));
check('jatuh tempo: Superadmin melihat pinjaman terlambat 10 hari dengan anggota, ketua regu, nominal, jatuh tempo, status bayar',
    count($mine) === 1 && $mine[0]['days'] === -10 && $mine[0]['member_name'] === 'Anggota Beta 2' && $mine[0]['leader_name'] === 'Ketua Beta' && $mine[0]['amount'] > 0 && $mine[0]['payment_status'] === 'Belum dibayar' && $mine[0]['due_date'] === date('Y-m-d', strtotime('-10 days')));
check('jatuh tempo: peran lain mendapat daftar kosong dari layanan (bukan hanya disembunyikan di tampilan)',
    DueNotificationService::forUser($beta)['late'] === [] && DueNotificationService::forUser($anggota4)['late'] === [] && (DueNotificationService::forUser($purwati)['late'] !== []) === Gate_allows_due($purwati));
$firstDue = (int) one('SELECT amount_due FROM loan_installments WHERE loan_id = ? AND seq = 1', [$loanId]);
$pay = payment($beta, 5, (string) $firstDue);   // menunggu validasi
$pend = array_values(array_filter(DueNotificationService::forUser($head)['late'], static fn (array $i): bool => $i['loan_id'] === $loanId));
check('jatuh tempo: pembayaran yang masih menunggu validasi belum menghapus pengingat, tetapi dicatat sebagai keterangan', count($pend) === 1 && $pend[0]['pending'] === $firstDue);
approved($head, $pay);
$after = array_values(array_filter(DueNotificationService::forUser($head)['late'], static fn (array $i): bool => $i['loan_id'] === $loanId));
check('jatuh tempo: setelah pembayaran disetujui, pinjaman itu otomatis hilang dari pengingat (tanpa data ganda)', $after === []);
[$eS, $dS] = LoanService::parse(['member_id' => 6, 'period_month_id' => $mid1, 'principal' => '2.000.000', 'tenor' => '3', 'trx_date' => $m1, 'confirm_duplicate' => '1']);
$soonTrx = LoanService::create(req(), $beta, $dS, false);
$soonLoan = (int) one('SELECT id FROM loans WHERE transaction_id = ?', [$soonTrx]);
$pdo->exec("UPDATE loan_installments SET due_date = DATE_ADD(CURDATE(), INTERVAL 3 DAY) WHERE loan_id = {$soonLoan} AND seq = 1");
$pdo->exec("UPDATE loan_installments SET due_date = DATE_ADD(CURDATE(), INTERVAL 60 DAY) WHERE loan_id = {$soonLoan} AND seq > 1");
LoanService::submit(req(), $beta, $soonTrx, ver($soonTrx));
approved($head, $soonTrx);
$dueNow = DueNotificationService::forUser($head);
$soonRows = array_values(array_filter($dueNow['soon'], static fn (array $i): bool => $i['loan_id'] === $soonLoan));
check('jatuh tempo: cicilan 3 hari lagi masuk kelompok "mendekati", bukan terlambat; tepat satu baris per pinjaman',
    count($soonRows) === 1 && $soonRows[0]['days'] === 3 && count(array_filter($dueNow['late'], static fn (array $i): bool => $i['loan_id'] === $soonLoan)) === 0);
check('jatuh tempo: pinjaman yang jatuh temponya jauh (40+ hari) tidak muncul', count(array_filter(array_merge($dueNow['late'], $dueNow['soon']), static fn (array $i): bool => $i['due_date'] > date('Y-m-d', strtotime('+7 days')))) === 0);
// pinjaman yang dihapus Superadmin hilang dari pengingat (mengikuti transaksi sebenarnya)
$rows = array_filter(DueNotificationService::forUser($head)['soon'], static fn (array $i): bool => $i['loan_id'] === $soonLoan);
check('jatuh tempo: pinjaman uji "segera" ada sebelum dihapus', count($rows) === 1);
DeletionService::delete(req(), $head, $soonTrx, 'Uji hapus pinjaman jatuh tempo');
check('jatuh tempo: pinjaman yang dihapus hilang dari pengingat otomatis', array_filter(DueNotificationService::forUser($head)['soon'], static fn (array $i): bool => $i['loan_id'] === $soonLoan) === []);

function Gate_allows_due(array $u): bool
{
    return App\Core\Gate::allows($u, 'due.notify');
}

// --- dashboard: saldo per Ketua Regu, tanpa campur / ganda ---
$teams = App\Models\Dashboard::teams();
$sumTeams = array_sum(array_column($teams, 'savings'));
$g = global_();
check('dashboard: jumlah saldo tabungan semua regu = saldo tabungan koperasi (tanpa anggota tanpa regu di fixture)', $sumTeams === (int) $g['saldo_tabungan']);
$byName = array_column($teams, null, 'name');
check('dashboard: tiap kartu regu membawa nama ketua regu dari data master', $byName['Regu Alfa']['leader'] === 'Ketua Alfa (Head)' && $byName['Regu Beta']['leader'] === 'Ketua Beta');
check('dashboard: saldo regu Beta = jumlah tabungan anggota Beta saja (cocok dengan v_member_savings)',
    (int) $byName['Regu Beta']['savings'] === (int) one("SELECT COALESCE(SUM(s.savings_balance),0) FROM v_member_savings s JOIN member_team_assignments a ON a.member_id = s.member_id AND a.valid_to IS NULL WHERE a.team_id = 2"));
$resAll = array_column(InterestReserveService::byTeam(null), null, 'team_id');
check('dashboard: cadangan bunga per regu ditampilkan hanya milik regu itu; Ketua Regu hanya melihat regunya sendiri',
    count(InterestReserveService::byTeam(2)) <= 1 && (InterestReserveService::byTeam(2)[0]['team_id'] ?? 2) === 2 && ($resAll[2]['amount'] ?? 0) === (InterestReserveService::byTeam(2)[0]['amount'] ?? 0));
// Cadangan di kartu regu = kolom "Cadangan" Report Pembagian Bunga (sumber sama), bukan persen x pokok pinjaman.
$headU = ['id' => 1, 'roles' => ['HEAD'], 'member_id' => null, 'team_id' => null];
$rep = App\Services\ProfitReport::build($headU, App\Services\ReportService::filters([], $headU) + ['snap' => 0]);
$repByTeam = [];
foreach ($rep['rows'] as $row) {
    $repByTeam[$row['team']] = ($repByTeam[$row['team']] ?? 0) + (int) $row['reserve'];
}
$rsv = App\Services\ProfitReport::reserveByTeam(null);
$tnames = array_column(Database::select('SELECT id, name FROM team_leaders'), 'name', 'id');
$same = true;
foreach ($rsv['teams'] as $tid => $amt) {
    $same = $same && ($repByTeam[$tnames[$tid]] ?? 0) === $amt;
}
check('cadangan dashboard: total semua regu + tanpa regu = kartu "Cadangan" laporan bagi hasil', $rsv['total'] === (int) ($rep['totals']['reserve'] ?? 0) && array_sum($rsv['teams']) + $rsv['unassigned'] === $rsv['total']);
check('cadangan dashboard: nominal tiap regu = jumlah kolom Cadangan anggota regu itu di laporan', $same);
check('cadangan dashboard: Ketua Regu hanya mendapat angka regunya sendiri', array_keys(App\Services\ProfitReport::reserveByTeam(2)['teams']) === [2] || App\Services\ProfitReport::reserveByTeam(2)['teams'] === []);

// --- kartu "Regu saya" anggota: dari data master, jujur bila kosong ---
$card = App\Models\Dashboard::memberTeamCard(4);
check('regu saya: nama regu dan ketua dari master; kontak kosong = null (tampilan: "Belum tersedia")', $card['team'] === 'Regu Beta' && $card['leader'] === 'Ketua Beta' && $card['phone'] === null && $card['bank_account_no'] === null);
$pdo->exec("UPDATE members SET phone = '0812-3456-7890', bank_name = 'BCA', bank_account_no = '1234567890' WHERE id = 3");
$card = App\Models\Dashboard::memberTeamCard(4);
check('regu saya: setelah master diisi, kartu menampilkan HP dan rekening ketua regu', $card['phone'] === '0812-3456-7890' && $card['bank_name'] === 'BCA' && $card['bank_account_no'] === '1234567890');
check('regu saya: anggota hanya mendapat kartu regunya sendiri (anggota Alfa -> Regu Alfa)', App\Models\Dashboard::memberTeamCard(2)['team'] === 'Regu Alfa' && App\Models\Dashboard::memberTeamCard(2)['phone'] === null);
check('regu saya: anggota tanpa regu = kartu kosong (tidak ada data regu lain)', App\Models\Dashboard::memberTeamCard(999999)['team'] === null);

// --- navigasi bawah ponsel per peran ---
$navOf = static fn (array $u): array => array_column(Navigation::mobileBar(Navigation::forUser($u, '/'), $u), 'path');
$nh = $navOf($head);
$nb = $navOf($beta);
$na = $navOf($anggota4);
check('nav ponsel: Superadmin = Beranda, Validasi, ... (maks. 4 + Lainnya); Anggota tidak mendapat Validasi', $nh[0] === '/' && in_array('/validasi', $nh, true) && count($nh) <= 4 && !in_array('/validasi', $na, true));
check('nav ponsel: Ketua Regu mendapat Simpanan (mencatat) tetapi tidak Validasi; Anggota tidak mendapat menu catat', in_array('/transaksi/simpanan', $nb, true) && !in_array('/validasi', $nb, true) && !in_array('/transaksi/simpanan', $na, true));
check('nav ponsel: Jadwal Cicilan di bilah bawah hanya untuk Anggota; Superadmin dan Ketua Regu bilahnya tidak berubah', in_array('/jadwal-cicilan', $na, true) && count($na) <= 4 && !in_array('/jadwal-cicilan', $nh, true) && !in_array('/jadwal-cicilan', $nb, true) && in_array('/laporan', $nb, true));
check('nav ponsel: hanya menu yang boleh dibuka peran itu (tidak ada /sistem/ di bilah)', count(array_filter(array_merge($nh, $nb, $na), static fn (string $p): bool => str_starts_with($p, '/sistem'))) === 0);

// --- PDF laporan: berkas PDF sah, semua baris, halaman bertambah, format Rupiah sama dengan layar ---
$cols = [['key' => 'a', 'label' => 'Tanggal', 'type' => 'text'], ['key' => 'b', 'label' => 'Anggota', 'type' => 'text'], ['key' => 'c', 'label' => 'Nominal', 'type' => 'money']];
$rowsP = [];
for ($i = 1; $i <= 150; $i++) {
    $rowsP[] = ['a' => '14 Des 2026', 'b' => "Anggota {$i} é ü", 'c' => $i * 1000];
}
$pdf = ReportPdf::build(['title' => 'Uji', 'subtitle' => 'Sub', 'columns' => $cols, 'rows' => $rowsP, 'totals' => ['a' => 'Jumlah', 'b' => '', 'c' => 11325000], 'note' => ''], ['org' => 'Adem Ayem', 'printed_by' => 'T', 'printed_at' => 'x']);
check('pdf: berkas diawali %PDF-1.4 dan diakhiri %%EOF dengan tabel xref sah', str_starts_with($pdf, '%PDF-1.4') && str_ends_with(trim($pdf), '%%EOF') && preg_match('/startxref\s+(\d+)/', $pdf, $mm) === 1 && substr($pdf, (int) $mm[1], 4) === 'xref');
preg_match('/\/Count (\d+)/', $pdf, $cm);
check('pdf: 150 baris menjadi lebih dari satu halaman', (int) ($cm[1] ?? 0) > 1);
$empty = ReportPdf::build(['title' => 'Kosong', 'columns' => $cols, 'rows' => [], 'totals' => null], []);
check('pdf: laporan tanpa data tetap menghasilkan PDF sah satu halaman', str_starts_with($empty, '%PDF') && preg_match('/\/Count 1\b/', $empty) === 1);

// --- Master Kode: hanya KODE DEPAN yang bisa diganti; nomor di belakang tetap; semua data langsung mengikuti ---
use App\Services\CodeService;
check('kode depan: wajib, huruf besar, tanpa spasi/tanda hubung/simbol liar, dan batas panjang mengikuti nomor terpanjang',
    CodeService::parsePrefix('anggota', '')[0] !== null && CodeService::parsePrefix('anggota', 'AB 1')[0] !== null && CodeService::parsePrefix('anggota', 'A-B')[0] !== null && CodeService::parsePrefix('anggota', "A'B")[0] !== null
    && CodeService::parsePrefix('anggota', 'ABCDEFGHIJ')[0] !== null && CodeService::parsePrefix('anggota', ' bt ') === [null, 'BT'] && CodeService::split('AGT-007') === ['AGT', '007'] && CodeService::split('ABC') === null);
$noBefore = array_column(Database::select('SELECT id, member_no FROM members ORDER BY id'), 'member_no', 'id');
$suffix = static fn (string $c): string => (string) (CodeService::split($c)[1] ?? '');
$res = CodeService::changePrefixes(req(), $head, ['anggota' => 'bt']);
$noAfter = array_column(Database::select('SELECT id, member_no FROM members ORDER BY id'), 'member_no', 'id');
$allSame = true; $allNew = true;
foreach ($noBefore as $id => $old) { $allSame = $allSame && $suffix($old) === $suffix($noAfter[$id]); $allNew = $allNew && str_starts_with($noAfter[$id], 'BT-'); }
check('kode anggota: semua kode berganti ke kode depan baru, nomor di belakang TETAP sama untuk setiap anggota', $allNew && $allSame && $res['anggota']['changed'] === count($noBefore) && CodeService::prefix('anggota') === 'BT');
check('kode anggota: tercatat di audit (kode lama dan baru) dan daftar/laporan langsung memakai kode baru (tanpa salinan lama)',
    lastAudit('MEMBER_UPDATED')['before']['member_no'] !== lastAudit('MEMBER_UPDATED')['after']['member_no'] && str_starts_with((string) lastAudit('MEMBER_UPDATED')['after']['member_no'], 'BT-')
    && (array_column(App\Services\ReportService::members($head, ['team' => 0, 'q' => '', 'anggota' => 0]), 'member_no', 'id')[3] ?? '') === $noAfter[3]
    && array_column(CodeService::rows('anggota'), 'code', 'id')[3] === $noAfter[3]);
$same = CodeService::changePrefixes(req(), $head, ['anggota' => 'BT']);
check('kode anggota: menyimpan kode depan yang sama tidak mengubah apa pun', $same['anggota']['changed'] === 0);
Database::execute('UPDATE members SET member_no = ? WHERE id = 6', ['XX-' . $suffix($noAfter[6])]);
Database::execute('UPDATE members SET member_no = ? WHERE id = 5', ['BT-' . $suffix($noAfter[6])]);   // sengaja bentrok nomor: dua anggota akan jadi kode yang sama
$dup = false; $before5 = (string) one('SELECT member_no FROM members WHERE id = 5');
try { CodeService::changePrefixes(req(), $head, ['anggota' => 'NW']); } catch (App\Services\RuleViolation $e) { $dup = isset($e->errors['anggota']); }
check('kode anggota: bila hasil akan kembar, seluruh perubahan ditolak dan tidak ada kode yang berubah', $dup && (string) one('SELECT member_no FROM members WHERE id = 5') === $before5 && (string) one('SELECT COUNT(*) FROM members WHERE member_no LIKE ?', ['NW-%']) === '0');
Database::execute('UPDATE members SET member_no = ? WHERE id = 5', [$noAfter[5]]);
Database::execute('UPDATE members SET member_no = ? WHERE id = 6', [$noAfter[6]]);
$nextBefore = (int) one("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(member_no, '-', -1) AS UNSIGNED)), 0) + 1 FROM members");
$pdoK = Database::pdo(); $pdoK->beginTransaction();
$auto1 = App\Services\NumberSequence::nextMemberNo($pdoK); $auto2 = App\Services\NumberSequence::nextMemberNo($pdoK);
$pdoK->rollBack();
check('kode anggota: anggota baru memakai kode depan yang berlaku dan nomor berikutnya (tidak bentrok)', str_starts_with($auto1, 'BT-') && str_starts_with($auto2, 'BT-') && $auto1 !== $auto2 && (int) one('SELECT COUNT(*) FROM members WHERE member_no IN (?, ?)', [$auto1, $auto2]) === 0);
$rg = Database::select('SELECT id, team_code, leader_code FROM team_leaders ORDER BY id');
CodeService::changePrefixes(req(), $head, ['regu' => 'blu', 'ketua' => 'kb']);
$rg2 = array_column(Database::select('SELECT id, team_code, leader_code FROM team_leaders ORDER BY id'), null, 'id');
$okT = true;
foreach ($rg as $t) { $okT = $okT && str_starts_with((string) $rg2[$t['id']]['team_code'], 'BLU-') && str_starts_with((string) $rg2[$t['id']]['leader_code'], 'KB-') && ($suffix((string) $t['team_code']) ?: sprintf('%02d', $t['id'])) === $suffix((string) $rg2[$t['id']]['team_code']) && ($suffix((string) $t['leader_code']) ?: sprintf('%02d', $t['id'])) === $suffix((string) $rg2[$t['id']]['leader_code']); }
check('kode regu dan ketua regu: kode depan berganti di semua regu, nomor tetap; tampil di data regu (master dan kartu dashboard)', $okT
    && (array_column(App\Models\Team::all(), 'team_code', 'id')[$rg[0]['id']] ?? '') === $rg2[$rg[0]['id']]['team_code'] && (array_column(App\Models\Dashboard::teams(), 'code', 'id')[$rg[0]['id']] ?? '') === $rg2[$rg[0]['id']]['team_code']);
$tNew = TeamService::create(req(), $head, TeamService::parse(['name' => 'Regu Kode Uji'])[1]);
check('kode regu/ketua: regu baru otomatis memakai kode depan yang berlaku (BLU-nn / KB-nn) dan unik', (string) one('SELECT team_code FROM team_leaders WHERE id = ?', [$tNew]) === sprintf('BLU-%02d', $tNew) && (string) one('SELECT leader_code FROM team_leaders WHERE id = ?', [$tNew]) === sprintf('KB-%02d', $tNew));
check('kode: izin per jenis (Ketua Regu tidak boleh mengelola; Superadmin boleh ketiganya) dan jenis di luar izin diabaikan',
    array_keys(CodeService::allowedKinds($head)) === ['anggota', 'regu', 'ketua'] && CodeService::allowedKinds($beta) === [] && CodeService::allowedKinds($anggota4) === []
    && (function () use ($beta): bool { try { CodeService::changePrefixes(req(), $beta, ['anggota' => 'ZZ']); } catch (App\Services\RuleViolation $e) { return true; } return false; })() && CodeService::prefix('anggota') === 'BT');
check('kode: keuangan tidak terpengaruh mengganti kode (selisih 0, integritas bersih)', (int) global_()['selisih'] === 0 && issues() === 0);

// --- Dashboard Ketua Regu: lima ringkasan seluruh koperasi ---
$co = App\Services\TeamFinance::cooperative();
$gs = global_();
$sumTeams = 0; $sumOut = 0;
foreach (App\Services\TeamFinance::all() as $tf) { $sumTeams += $tf['savings']; $sumOut += $tf['outstanding']; }
check('ringkasan ketua regu: saldo tabungan dan sisa pinjaman = angka global koperasi (semua regu, bukan satu regu)',
    $co['savings'] === (int) $gs['saldo_tabungan'] && $co['outstanding'] === (int) $gs['piutang_beredar'] && $co['savings'] >= $sumTeams && $co['outstanding'] >= $sumOut);
check('ringkasan ketua regu: pengeluaran Kas SHU = biaya disetujui; sisa kas = kas tersedia global',
    $co['shu_expense'] === (int) $gs['biaya'] && $co['cash'] === (int) $gs['kas_tersedia']);
check('ringkasan ketua regu: Bunga Dibukukan = bunga dibukukan dashboard Superadmin (v_global_summary), bukan bunga terbayar dan bukan cadangan',
    $co['interest_booked'] === (int) $gs['bunga_dibukukan'] && !array_key_exists('interest_received', $co));
$before = $co;
$tsum = App\Services\TeamFinance::summary(1);
check('ringkasan ketua regu: tidak bergantung pada regu pengguna (angka regu tetap sebagian dari total) dan hanya membaca (tidak mengubah apa pun)',
    $tsum['savings'] <= $co['savings'] && App\Services\TeamFinance::cooperative() === $before && (int) global_()['selisih'] === 0);

// --- audit: semua aksi baru tercatat ---
check('akhir bagian 2: selisih global 0 dan integritas bersih', (int) global_()['selisih'] === 0 && issues() === 0);

echo "\n{$passed} lulus, " . count($failed) . " gagal\n";
exit($failed === [] ? 0 : 1);
