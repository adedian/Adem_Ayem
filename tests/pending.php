<?php
declare(strict_types=1);

/**
 * Tes tombol "Ubah" validator untuk transaksi yang MENUNGGU VALIDASI: simpanan, pinjaman, angsuran.
 * Status tetap menunggu validasi, rincian berubah, jejak (audit + riwayat) tercatat, penjaga database tetap menutup di luar jalur ini.
 * MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\pending.php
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
use App\Services\InstallmentService;
use App\Services\LoanService;
use App\Services\Migrator;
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
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.1', 'HTTP_USER_AGENT' => 'tes-ubah-validator']);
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
    $stmt = Database::pdo()->prepare('SELECT t.*, s.kind FROM transactions t LEFT JOIN savings s ON s.transaction_id = t.id WHERE t.id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: [];
}
function approve(int $id): void
{
    $pdo = Database::pdo();
    if (trx($id)['status'] === 'DRAFT') {
        $pdo->exec("UPDATE transactions SET status='MENUNGGU_VALIDASI' WHERE id={$id}");
    }
    $pdo->exec("UPDATE transactions SET status='DISETUJUI' WHERE id={$id}");
}
function histories(int $id): array
{
    return Database::select('SELECT * FROM transaction_validations WHERE transaction_id = ? ORDER BY id', [$id]);
}
/** Cadangan nilai yang tidak boleh ikut berubah oleh pengubahan (saldo hanya dari yang DISETUJUI). */
function cash(): int
{
    return ValidationService::cash();
}

// ---------------- fixture ----------------
$m0 = date('Y-m-01');
$mm = [];
for ($i = 6; $i >= 1; $i--) {
    $mm[$i] = date('Y-m-01', strtotime("-{$i} month", strtotime($m0)));
}
$mm[0] = $m0;
for ($i = 1; $i <= 3; $i++) {
    $mm[-$i] = date('Y-m-01', strtotime("+{$i} month", strtotime($m0)));
}
$pdo->exec("INSERT INTO periods (name, start_date, end_date, status) VALUES ('Uji', '{$mm[6]}', '{$mm[-3]}', 'AKTIF')");
foreach ($mm as $d) {
    $pdo->exec("INSERT INTO period_months (period_id, month_date) VALUES (1, '{$d}')");
}
$mid = [];
foreach ($pdo->query('SELECT id, month_date FROM period_months')->fetchAll() as $r) {
    $mid[$r['month_date']] = (int) $r['id'];
}
$today = date('Y-m-d');

foreach ([1 => 'Ketua Alfa', 2 => 'Anggota Alfa', 3 => 'Ketua Beta', 4 => 'Anggota Beta', 5 => 'Anggota Nonaktif'] as $n => $name) {
    $pdo->prepare('INSERT INTO members (member_no, name, active_from, status) VALUES (?, ?, ?, ?)')->execute([sprintf('AGT-%03d', $n), $name, $mm[6], $n === 5 ? 'NONAKTIF' : 'AKTIF']);
}
$pdo->exec("INSERT INTO team_leaders (name, leader_member_id) VALUES ('Regu Alfa', 1), ('Regu Beta', 3)");
$pdo->exec("INSERT INTO member_team_assignments (member_id, team_id, valid_from) VALUES (1,1,'{$mm[6]}'),(2,1,'{$mm[6]}'),(3,2,'{$mm[6]}'),(4,2,'{$mm[6]}'),(5,1,'{$mm[6]}')");

$ids = [];
foreach ([['ketua.alfa', ['KETUA_REGU'], 'AGT-001'], ['ketua.beta', ['KETUA_REGU'], 'AGT-003'], ['kepala', ['HEAD'], null]] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$alfa = User::findActive($ids['ketua.alfa']);
$beta = User::findActive($ids['ketua.beta']);
$head = User::findActive($ids['kepala']);

function sform(array $over = []): array
{
    global $mid, $mm, $today;
    return $over + ['member_id' => 2, 'period_month_id' => $mid[$mm[0]], 'kind' => 'WAJIB', 'amount' => '50.000', 'trx_date' => $today, 'description' => ''];
}
function saving(array $actor, array $over = [], bool $submit = true): int
{
    [$e, $d] = SavingService::parse(sform($over));
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return SavingService::create(req(), $actor, $d, $submit);
}
function reviseSaving(array $actor, int $id, array $over, ?string $version = null): bool
{
    [$e, $d] = SavingService::parse(sform($over));
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return SavingService::revise(req(), $actor, $id, $d, $version ?? trx($id)['updated_at']);
}

// modal kas: simpanan besar yang DISETUJUI, agar pencairan pinjaman punya kas
approve(saving($alfa, ['amount' => '20.000.000', 'kind' => 'SUKARELA', 'period_month_id' => $mid[$mm[6]], 'trx_date' => $mm[6]], false));

// ======================= simpanan =======================
$s1 = saving($alfa, ['description' => 'Awal']);
$t  = trx($s1);
check('simpanan: menunggu validasi dan belum masuk saldo', $t['status'] === 'MENUNGGU_VALIDASI' && (int) one('SELECT savings_balance FROM v_member_savings WHERE member_id = 2') === 20000000);
$cashBefore = cash();
$changedAt  = $t['status_changed_at'];
$hBefore    = count(histories($s1));

check('simpanan: ubah nominal, bulan, jenis, tanggal, keterangan berhasil dan mengembalikan true',
    reviseSaving($head, $s1, ['amount' => '75.000', 'kind' => 'SUKARELA', 'period_month_id' => $mid[$mm[1]], 'trx_date' => $mm[1], 'description' => 'Diperbaiki']) === true);
$t2 = trx($s1);
check('simpanan: isi baru tersimpan', (int) $t2['amount'] === 75000 && $t2['kind'] === 'SUKARELA' && (int) $t2['period_month_id'] === $mid[$mm[1]] && $t2['trx_date'] === $mm[1] && $t2['description'] === 'Diperbaiki');
check('simpanan: status TETAP menunggu validasi, waktu status tidak bergeser, nomor dokumen tetap', $t2['status'] === 'MENUNGGU_VALIDASI' && $t2['status_changed_at'] === $changedAt && $t2['doc_no'] === $t['doc_no'] && (int) $t2['created_by'] === $alfa['id']);
check('simpanan: saldo dan kas tidak berubah (belum disetujui)', cash() === $cashBefore && (int) one('SELECT savings_balance FROM v_member_savings WHERE member_id = 2') === 20000000);
$h = histories($s1);
check('simpanan: riwayat bertambah satu baris MENUNGGU->MENUNGGU oleh validator dengan daftar yang diubah',
    count($h) === $hBefore + 1 && $h[count($h) - 1]['from_status'] === 'MENUNGGU_VALIDASI' && $h[count($h) - 1]['to_status'] === 'MENUNGGU_VALIDASI'
    && (int) $h[count($h) - 1]['actor_user_id'] === $head['id'] && str_starts_with((string) $h[count($h) - 1]['note'], 'Diubah oleh validator:') && str_contains((string) $h[count($h) - 1]['note'], 'nominal'));
check('simpanan: audit SAVING_REVISED memuat sebelum dan sesudah', audits('SAVING_REVISED') === 1 && lastAudit('SAVING_REVISED')['before']['amount'] === 50000 && lastAudit('SAVING_REVISED')['after']['amount'] === 75000);
check('simpanan: catatan (ledger_notes) mengikuti nominal baru dan status menunggu', (int) one('SELECT amount FROM ledger_notes WHERE transaction_id = ?', [$s1]) === 75000 && one('SELECT status FROM ledger_notes WHERE transaction_id = ?', [$s1]) === 'MENUNGGU_VALIDASI');
check('simpanan: tidak ada yang berubah -> false, tanpa riwayat/audit tambahan',
    reviseSaving($head, $s1, ['amount' => '75.000', 'kind' => 'SUKARELA', 'period_month_id' => $mid[$mm[1]], 'trx_date' => $mm[1], 'description' => 'Diperbaiki']) === false
    && count(histories($s1)) === $hBefore + 1 && audits('SAVING_REVISED') === 1);

$v = trx($s1)['updated_at'];
check('simpanan: pembuat (Ketua Regu) tidak boleh mengubah lewat jalur validator',
    isset(violation(fn () => reviseSaving($alfa, $s1, ['amount' => '1.000'], $v))['_form']) && (int) trx($s1)['amount'] === 75000);
check('simpanan: versi basi ditolak', isset(violation(fn () => reviseSaving($head, $s1, ['amount' => '1.000'], '2000-01-01 00:00:00'))['_form']) && (int) trx($s1)['amount'] === 75000);
check('simpanan: anggota nonaktif ditolak, isi lama utuh', isset(violation(fn () => reviseSaving($head, $s1, ['member_id' => 5]))['member_id']) && (int) trx($s1)['member_id'] === 2);
check('simpanan: bulan masa depan ditolak, isi lama utuh', isset(violation(fn () => reviseSaving($head, $s1, ['period_month_id' => $mid[$mm[-1]], 'trx_date' => $today]))['period_month_id']) && (int) trx($s1)['amount'] === 75000);
check('simpanan: duplikat persis dengan transaksi lain ditolak', (function () use ($head, $mid, $mm, $alfa, $s1): bool {
    $other = saving($alfa, ['amount' => '33.000', 'kind' => 'POKOK']);
    return isset(violation(fn () => reviseSaving($head, $s1, ['amount' => '33.000', 'kind' => 'POKOK']))['duplicate']) && (int) trx($s1)['amount'] === 75000 && $other > 0;
})());
check('simpanan: ubah ke anggota lain mengikuti regu anggota itu', reviseSaving($head, $s1, ['member_id' => 4, 'amount' => '75.000', 'kind' => 'SUKARELA', 'period_month_id' => $mid[$mm[1]], 'trx_date' => $mm[1], 'description' => 'Diperbaiki']) === true && (int) trx($s1)['member_id'] === 4 && (int) trx($s1)['team_id'] === 2);

// status lain: tidak bisa diubah lewat jalur ini
$sd = saving($alfa, ['amount' => '12.000'], false);
check('simpanan: DRAFT tidak bisa diubah lewat jalur validator', isset(violation(fn () => reviseSaving($head, $sd, ['amount' => '13.000']))['_form']) && (int) trx($sd)['amount'] === 12000);
$sa = saving($alfa, ['amount' => '14.000']);
approve($sa);
check('simpanan: yang sudah DISETUJUI tidak bisa diubah', isset(violation(fn () => reviseSaving($head, $sa, ['amount' => '15.000']))['_form']) && (int) trx($sa)['amount'] === 14000);

// ======================= penjaga database =======================
$sp = saving($alfa, ['amount' => '16.000']);
$rejected = false;
try {
    $pdo->exec("UPDATE transactions SET status = 'DRAFT' WHERE id = {$sp}");
} catch (PDOException $e) {
    $rejected = str_contains($e->getMessage(), 'tidak diizinkan');
}
check('database: tanpa jalur validator, MENUNGGU -> DRAFT tetap ditolak trigger', $rejected && trx($sp)['status'] === 'MENUNGGU_VALIDASI');
$rejected = false;
try {
    $pdo->exec("UPDATE transactions SET amount = 99 WHERE id = {$sp}");
} catch (PDOException $e) {
    $rejected = str_contains($e->getMessage(), 'tidak boleh diubah');
}
check('database: mengubah nominal langsung pada transaksi menunggu tetap ditolak', $rejected && (int) trx($sp)['amount'] === 16000);
check('database: tanda sesi dibersihkan setelah ubah (tidak bocor ke pengubahan berikutnya)', $pdo->query('SELECT @revise_trx_id')->fetchColumn() === null);
$rejected = false;
try {
    $pdo->exec("UPDATE transactions SET status = 'DRAFT' WHERE id = {$sp}");
} catch (PDOException $e) {
    $rejected = true;
}
check('database: sesudah ubah, MENUNGGU -> DRAFT langsung masih ditolak', $rejected);

// gagal di tengah: tidak ada setengah jadi, tanda dibersihkan
$pdo->exec("CREATE TRIGGER trg_tes_gagal BEFORE UPDATE ON savings FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'gagal sengaja'; END");
$threw = false;
try {
    reviseSaving($head, $sp, ['amount' => '17.000']);
} catch (Throwable $e) {
    $threw = true;
}
$pdo->exec('DROP TRIGGER trg_tes_gagal');
check('atomik: gagal di tengah membatalkan semuanya (nominal, status, riwayat tetap) dan tanda sesi bersih',
    $threw && (int) trx($sp)['amount'] === 16000 && trx($sp)['status'] === 'MENUNGGU_VALIDASI' && count(histories($sp)) === 1 && $pdo->query('SELECT @revise_trx_id')->fetchColumn() === null);

// ======================= setelah diubah, tetap bisa disetujui / ditolak =======================
reviseSaving($head, $sp, ['amount' => '18.000']);
ValidationService::approve(req(), $head, $sp, trx($sp)['updated_at'], null);
check('alur: setelah diubah, disetujui memakai nominal baru dan masuk saldo', trx($sp)['status'] === 'DISETUJUI' && (int) trx($sp)['amount'] === 18000 && (int) one('SELECT amount FROM ledger_notes WHERE transaction_id = ?', [$sp]) === 18000);
$sr = saving($alfa, ['amount' => '19.000']);
$vOld = trx($sr)['updated_at'];
sleep(1);
reviseSaving($head, $sr, ['amount' => '20.000']);
check('alur: persetujuan dengan versi lama (sebelum diubah) ditolak, jadi validator selalu menyetujui isi yang dilihatnya',
    isset(violation(fn () => ValidationService::approve(req(), $head, $sr, $vOld, null))['_form']) && trx($sr)['status'] === 'MENUNGGU_VALIDASI');

// ======================= pinjaman =======================
function lform(array $over = []): array
{
    global $mid, $mm;
    return $over + ['member_id' => 2, 'period_month_id' => $mid[$mm[4]], 'principal' => '1.000.000', 'tenor' => '2', 'trx_date' => $mm[4], 'description' => ''];
}
function loanParse(array $over = []): array
{
    [$e, $d] = LoanService::parse(lform($over));
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return $d;
}
$L = LoanService::create(req(), $alfa, loanParse(), true);
$sched = static fn (int $id): array => array_map('intval', Database::pdo()->query('SELECT li.amount_due FROM loan_installments li JOIN loans l ON l.id = li.loan_id WHERE l.transaction_id = ' . $id . ' ORDER BY li.seq')->fetchAll(PDO::FETCH_COLUMN));
check('pinjaman: menunggu validasi dengan 2 cicilan', trx($L)['status'] === 'MENUNGGU_VALIDASI' && count($sched($L)) === 2);
$oldTotal = array_sum($sched($L));

check('pinjaman: ubah pokok dan tenor mengembalikan true', LoanService::revise(req(), $head, $L, loanParse(['principal' => '3.000.000', 'tenor' => '3']), trx($L)['updated_at']) === true);
check('pinjaman: pokok, tenor, bunga, dan jadwal dihitung ulang (3 cicilan, total = pokok + bunga)',
    (int) trx($L)['amount'] === 3000000 && count($sched($L)) === 3 && array_sum($sched($L)) === 3000000 + (int) one('SELECT total_interest FROM loans WHERE transaction_id = ?', [$L]) && array_sum($sched($L)) !== $oldTotal);
check('pinjaman: status tetap menunggu, audit LOAN_REVISED, riwayat bertambah', trx($L)['status'] === 'MENUNGGU_VALIDASI' && audits('LOAN_REVISED') === 1 && count(histories($L)) === 2 && str_contains((string) histories($L)[1]['note'], 'pokok pinjaman'));
check('pinjaman: melebihi kas ditolak seperti saat diajukan, isi lama utuh', isset(violation(fn () => LoanService::revise(req(), $head, $L, loanParse(['principal' => '90.000.000']), trx($L)['updated_at']))['principal']) && (int) trx($L)['amount'] === 3000000);
check('pinjaman: tenor di luar batas ditolak, isi lama utuh', isset(violation(fn () => LoanService::revise(req(), $head, $L, loanParse(['tenor' => '99']), trx($L)['updated_at']))['tenor']) && count($sched($L)) === 3);
check('pinjaman: pembuat tidak boleh lewat jalur validator', isset(violation(fn () => LoanService::revise(req(), $alfa, $L, loanParse(['principal' => '2.000.000']), trx($L)['updated_at']))['_form']));
ValidationService::approve(req(), $head, $L, trx($L)['updated_at'], null);
check('pinjaman: disetujui sesudah diubah memakai pokok baru dan jadwal utuh', trx($L)['status'] === 'DISETUJUI' && (int) trx($L)['amount'] === 3000000 && count($sched($L)) === 3);

// ======================= angsuran =======================
function pform(array $over = []): array
{
    global $mid, $mm, $today;
    return $over + ['member_id' => 2, 'period_month_id' => $mid[$mm[0]], 'amount' => '1.000.000', 'trx_date' => $today, 'description' => ''];
}
function payParse(array $over = []): array
{
    [$e, $d] = InstallmentService::parse(pform($over));
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return $d;
}
$P = InstallmentService::create(req(), $alfa, payParse(), true);
check('angsuran: menunggu validasi', trx($P)['status'] === 'MENUNGGU_VALIDASI');
$allocSum = static fn (int $id): int => (int) one('SELECT COALESCE(SUM(amount),0) FROM installment_payments WHERE transaction_id = ?', [$id]);
check('angsuran: alokasi awal = 1.000.000', $allocSum($P) === 1000000);
check('angsuran: ubah jumlah mengembalikan true dan alokasi dihitung ulang', InstallmentService::revise(req(), $head, $P, payParse(['amount' => '1.500.000']), trx($P)['updated_at']) === true && (int) trx($P)['amount'] === 1500000 && $allocSum($P) === 1500000);
check('angsuran: status tetap menunggu, audit PAYMENT_REVISED, riwayat bertambah', trx($P)['status'] === 'MENUNGGU_VALIDASI' && audits('PAYMENT_REVISED') === 1 && count(histories($P)) === 2);
check('angsuran: melebihi sisa tagihan ditolak, isi dan alokasi lama utuh', isset(violation(fn () => InstallmentService::revise(req(), $head, $P, payParse(['amount' => '9.000.000']), trx($P)['updated_at']))['amount']) && (int) trx($P)['amount'] === 1500000 && $allocSum($P) === 1500000);
check('angsuran: pembuat tidak boleh lewat jalur validator', isset(violation(fn () => InstallmentService::revise(req(), $alfa, $P, payParse(['amount' => '500.000']), trx($P)['updated_at']))['_form']));
ValidationService::approve(req(), $head, $P, trx($P)['updated_at'], null);
check('angsuran: disetujui sesudah diubah memakai jumlah baru', trx($P)['status'] === 'DISETUJUI' && (int) trx($P)['amount'] === 1500000 && $allocSum($P) === 1500000);

// ======================= pembalik tidak bisa diubah =======================
$rev = \App\Services\ReversalService::request(req(), $alfa, $sa, 'Salah catat');
check('pembalik: transaksi pembalik tidak bisa diubah lewat jalur validator', isset(violation(fn () => reviseSaving($head, $rev, ['amount' => '1.000']))['_form']) && (int) trx($rev)['amount'] === 14000);

echo "\n{$passed} lulus, " . count($failed) . " gagal\n";
exit($failed === [] ? 0 : 1);
