<?php
declare(strict_types=1);

/**
 * Tes REVISI LANJUTAN: (1) pemberitahuan kekurangan Bayar Angsuran dan pembayaran sebagian berkali-kali, (4) Superadmin mengubah transaksi yang
 * sudah divalidasi (jejak, saldo, penolakan peran lain), (5) validasi massal yang aman, (6) Tambah Periode dan filter laporan tanpa rentang.
 * Tes tampilan Kas SHU/PDF ada di tests/expense.php dan tes HTTP (route, izin, header) di tests/http.php.
 * MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\lanjutan.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require dirname(__DIR__) . '/core/bootstrap.php';

use App\Controllers\ReportController;
use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Models\User;
use App\Services\ApprovedRevisionService;
use App\Services\InstallmentService;
use App\Services\LoanService;
use App\Services\Migrator;
use App\Services\PeriodService;
use App\Services\ReportService;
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
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.2', 'HTTP_USER_AGENT' => 'tes-lanjutan']);
}
function audits(string $action): int
{
    return (int) one('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action]);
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
function approveSql(int $id): void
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
function savingsOf(int $memberId): int
{
    return (int) one('SELECT savings_balance FROM v_member_savings WHERE member_id = ?', [$memberId]);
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

foreach ([1 => 'Ketua Alfa', 2 => 'Anggota Alfa', 3 => 'Ketua Beta', 4 => 'Anggota Beta'] as $n => $name) {
    $pdo->prepare('INSERT INTO members (member_no, name, active_from, status) VALUES (?, ?, ?, ?)')->execute([sprintf('AGT-%03d', $n), $name, $mm[6], 'AKTIF']);
}
$pdo->exec("INSERT INTO team_leaders (name, leader_member_id) VALUES ('Regu Alfa', 1), ('Regu Beta', 3)");
$pdo->exec("INSERT INTO member_team_assignments (member_id, team_id, valid_from) VALUES (1,1,'{$mm[6]}'),(2,1,'{$mm[6]}'),(3,2,'{$mm[6]}'),(4,2,'{$mm[6]}')");

$ids = [];
foreach ([['ketua.alfa', ['KETUA_REGU'], 'AGT-001'], ['ketua.beta', ['KETUA_REGU'], 'AGT-003'], ['kepala', ['HEAD'], null], ['anggota.alfa', ['ANGGOTA'], 'AGT-002']] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$alfa = User::findActive($ids['ketua.alfa']);
$beta = User::findActive($ids['ketua.beta']);
$head = User::findActive($ids['kepala']);
$memb = User::findActive($ids['anggota.alfa']);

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
function savingData(array $over = []): array
{
    [$e, $d] = SavingService::parse(sform($over));
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return $d;
}
function lform(array $over = []): array
{
    global $mid, $mm;
    return $over + ['member_id' => 2, 'period_month_id' => $mid[$mm[4]], 'principal' => '1.200.000', 'tenor' => '4', 'trx_date' => $mm[4], 'description' => ''];
}
function loanData(array $over = []): array
{
    [$e, $d] = LoanService::parse(lform($over));
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return $d;
}
function pform(array $over = []): array
{
    global $mid, $mm;
    return $over + ['member_id' => 2, 'period_month_id' => $mid[$mm[3]], 'amount' => '100.000', 'trx_date' => $mm[3], 'description' => ''];
}
function payData(array $over = []): array
{
    [$e, $d] = InstallmentService::parse(pform($over));
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    return $d;
}
function monthOf(int $k): array
{
    global $mid, $mm;
    return ['period_month_id' => $mid[$mm[$k]], 'trx_date' => $mm[$k]];
}
/** Catat pembayaran di bulan ke-$k, setujui lewat validasi, kembalikan id. */
function payApproved(int $k, int $amount): int
{
    global $alfa, $head;
    $id = InstallmentService::create(req(), $alfa, payData(monthOf($k) + ['amount' => number_format($amount, 0, ',', '.')]), true);
    ValidationService::approve(req(), $head, $id, trx($id)['updated_at'], null);
    return $id;
}
function installments(int $loanTrx): array
{
    return Database::select('SELECT s.seq, s.amount_due, s.paid_amount, s.remaining_amount FROM v_installment_status s JOIN loans l ON l.id = s.loan_id WHERE l.transaction_id = ? ORDER BY s.seq', [$loanTrx]);
}
function loanRemaining(int $loanTrx): int
{
    return (int) one('SELECT b.outstanding FROM v_loan_balances b WHERE b.transaction_id = ?', [$loanTrx]);
}

// modal kas besar (disetujui langsung) agar pencairan punya kas
$kasId = saving($alfa, ['amount' => '20.000.000', 'kind' => 'SUKARELA', 'period_month_id' => $mid[$mm[6]], 'trx_date' => $mm[6]], true);
ValidationService::approve(req(), $head, $kasId, trx($kasId)['updated_at'], null);

// pinjaman 1.200.000 tenor 4 di bulan ke-4: cicilan jatuh tempo bulan 3, 2, 1, 0
$L = LoanService::create(req(), $alfa, loanData(), true);
ValidationService::approve(req(), $head, $L, trx($L)['updated_at'], null);
$inst = installments($L);
$X    = (int) $inst[0]['amount_due'];
$TOT  = array_sum(array_map(static fn (array $r): int => (int) $r['amount_due'], $inst));
check('fixture: pinjaman disetujui dengan 4 cicilan sama besar (>= 300.000), total tagihan = sisa awal', count($inst) === 4 && $X >= 300000 && loanRemaining($L) === $TOT);

// ======================= 1. Bayar Angsuran: tagihan, kekurangan, sebagian berkali-kali =======================
$s3 = InstallmentService::dueSummaryFor($alfa, 2, $mid[$mm[3]]);
check('tagihan: bulan ke-3 hanya cicilan 1 (jatuh tempo bulan itu); seluruh sisa = total pinjaman',
    $s3['tagihan'] === $X && $s3['outstanding'] === $TOT && count($s3['lines']) === 1 && $s3['lines'][0]['seq'] === 1);
check('tagihan: bulan pinjaman cair belum ada tagihan (cicilan pertama bulan berikutnya)', InstallmentService::dueSummaryFor($alfa, 2, $mid[$mm[4]])['tagihan'] === 0
    || violation(fn () => InstallmentService::dueSummaryFor($alfa, 2, $mid[$mm[4]])) !== null);
check('tagihan: Ketua Regu lain tidak bisa melihat tagihan anggota regu Alfa (cakupan sama seperti mencatat)', isset(violation(fn () => InstallmentService::dueSummaryFor($beta, 2, $mid[$mm[3]]))['member_id']));
check('tagihan: Anggota tidak berhak', violation(fn () => InstallmentService::dueSummaryFor($memb, 2, $mid[$mm[3]])) !== null);

// 1) pembayaran sesuai tagihan: tidak ada kekurangan
check('angsuran sesuai: kekurangan 0', InstallmentService::shortfall($s3['tagihan'], $X) === 0);
payApproved(3, $X);
$i = installments($L);
check('angsuran sesuai: cicilan 1 lunas, sisa pinjaman turun tepat sebesar pembayaran', (int) $i[0]['remaining_amount'] === 0 && (int) $i[0]['paid_amount'] === $X && loanRemaining($L) === $TOT - $X);

// 2) pembayaran kurang: Rp300.000 kurang dari tagihan cicilan 2
$s2 = InstallmentService::dueSummaryFor($alfa, 2, $mid[$mm[2]]);
check('tagihan: bulan ke-2 = cicilan 2 saja (cicilan 1 sudah lunas)', $s2['tagihan'] === $X && count($s2['lines']) === 1 && $s2['lines'][0]['seq'] === 2);
$pay2 = $X - 300000;
$short = InstallmentService::shortfall($s2['tagihan'], $pay2);
check('angsuran kurang: kekurangan Rp300.000 dihitung otomatis', $short === 300000);
check('angsuran kurang: kalimat pemberitahuan sama persis dengan yang diminta', InstallmentService::shortfallMessage($short) === 'Pembayaran belum mencukupi tagihan. Masih terdapat kekurangan sebesar Rp300.000.');
$P2 = InstallmentService::create(req(), $alfa, payData(monthOf(2) + ['amount' => number_format($pay2, 0, ',', '.')]), true);
check('angsuran kurang: tetap bisa dicatat dan diajukan (pembayaran sebagian sah), status menunggu validasi', trx($P2)['status'] === 'MENUNGGU_VALIDASI');
$i = installments($L);
check('angsuran kurang: sebelum divalidasi sisa kewajiban TIDAK berubah', (int) $i[1]['remaining_amount'] === $X && loanRemaining($L) === $TOT - $X);
$dueWhilePending = InstallmentService::dueSummaryFor($alfa, 2, $mid[$mm[2]]);
check('angsuran kurang: pembayaran yang menunggu dicadangkan (tidak dihitung dua kali), tagihan menyisakan Rp300.000', $dueWhilePending['tagihan'] === 300000);
check('angsuran kurang: memeriksa pembayarannya sendiri (kecuali dirinya) tetap tagihan penuh', InstallmentService::dueSummaryFor($alfa, 2, $mid[$mm[2]], $P2)['tagihan'] === $X);
ValidationService::approve(req(), $head, $P2, trx($P2)['updated_at'], null);
$i = installments($L);
check('angsuran kurang: setelah divalidasi sisa cicilan 2 = Rp300.000 dan TIDAK otomatis lunas', (int) $i[1]['remaining_amount'] === 300000 && (int) $i[1]['paid_amount'] === $pay2);
check('sisa angsuran: sisa pinjaman = total - semua pembayaran yang disetujui', loanRemaining($L) === $TOT - $X - $pay2);

// 3) pembayaran sebagian berkali-kali
$s1 = InstallmentService::dueSummaryFor($alfa, 2, $mid[$mm[1]]);
check('tagihan: bulan ke-1 = sisa cicilan 2 (Rp300.000) + cicilan 3', $s1['tagihan'] === 300000 + $X && count($s1['lines']) === 2);
payApproved(1, 100000);
$i = installments($L);
check('sebagian ke-1: cicilan 2 tersisa Rp200.000 (dibayar lebih dulu karena paling tua), cicilan 3 belum tersentuh', (int) $i[1]['remaining_amount'] === 200000 && (int) $i[2]['paid_amount'] === 0);
check('sebagian ke-1: kekurangan terhadap tagihan bulan ke-1 = tagihan - 100.000', InstallmentService::shortfall($s1['tagihan'], 100000) === 300000 + $X - 100000);
$P4 = payApproved(1, 200000);
$i = installments($L);
check('sebagian ke-2: cicilan 2 lunas, cicilan 3 masih penuh, cicilan 4 belum', (int) $i[1]['remaining_amount'] === 0 && (int) $i[2]['remaining_amount'] === $X && (int) $i[3]['remaining_amount'] === $X);
check('sebagian berkali-kali: sisa pinjaman akhir = 2 cicilan, pinjaman belum lunas', loanRemaining($L) === 2 * $X && (int) one('SELECT COUNT(*) FROM v_loan_balances WHERE transaction_id = ? AND outstanding > 0', [$L]) === 1);
check('status cicilan: kolom terbayar + sisa selalu = tagihan di setiap cicilan', (function () use ($L): bool {
    foreach (installments($L) as $r) {
        if ((int) $r['paid_amount'] + (int) $r['remaining_amount'] !== (int) $r['amount_due']) {
            return false;
        }
    }
    return true;
})());
check('integritas: tidak ada selisih/kelebihan bayar di view integritas', (int) one("SELECT COUNT(*) FROM v_integrity_issues WHERE issue <> 'KAS_NEGATIF'") === 0);

// tidak ada pembayaran ganda / kelebihan
check('kelebihan bayar: jumlah di atas seluruh sisa cicilan ditolak, tidak ada yang tersimpan', (function () use ($alfa, $L, $X): bool {
    $before = (int) one("SELECT COUNT(*) FROM transactions WHERE type = 'ANGSURAN'");
    $e = violation(fn () => InstallmentService::create(req(), $alfa, payData(monthOf(0) + ['amount' => number_format(2 * $X + 1, 0, ',', '.')]), true));
    return isset($e['amount']) && (int) one("SELECT COUNT(*) FROM transactions WHERE type = 'ANGSURAN'") === $before;
})());
$full = InstallmentService::create(req(), $alfa, payData(monthOf(0) + ['amount' => number_format(2 * $X, 0, ',', '.')]), true);
check('pembayaran ganda: pelunasan yang menunggu mencadangkan seluruh sisa, pembayaran kedua ditolak', isset(violation(fn () => InstallmentService::create(req(), $alfa, payData(monthOf(0) + ['amount' => '10.000']), true))['amount']));
ValidationService::reject(req(), $head, $full, trx($full)['updated_at'], 'Uji');
check('pembayaran ganda: setelah ditolak, sisa kewajiban tetap 2 cicilan (tidak berubah)', loanRemaining($L) === 2 * $X);

// ======================= 4. Superadmin mengubah transaksi yang sudah divalidasi =======================
$sv = saving($alfa, ['amount' => '50.000', 'description' => 'Awal'] + monthOf(1));
ValidationService::approve(req(), $head, $sv, trx($sv)['updated_at'], null);
check('revisi tervalidasi: fixture simpanan DISETUJUI', trx($sv)['status'] === 'DISETUJUI');
$balBefore  = savingsOf(2);
$cashBefore = ValidationService::cash();
$hBefore    = count(histories($sv));
$changedAt  = trx($sv)['status_changed_at'];

check('peran lain: Ketua Regu tidak ditawari tombol dan ditolak oleh layanan, isi tetap',
    !ApprovedRevisionService::canOffer($alfa, trx($sv)) && ApprovedRevisionService::canOffer($head, trx($sv))
    && isset(violation(fn () => ApprovedRevisionService::revise(req(), $alfa, $sv, savingData(['amount' => '99.000'] + monthOf(1)), 'Coba', trx($sv)['updated_at']))['_form'])
    && (int) trx($sv)['amount'] === 50000);
check('peran lain: Anggota ditolak juga', isset(violation(fn () => ApprovedRevisionService::revise(req(), $memb, $sv, savingData(['amount' => '99.000'] + monthOf(1)), 'Coba', trx($sv)['updated_at']))['_form']) && (int) trx($sv)['amount'] === 50000);
check('database: UPDATE langsung pada transaksi disetujui tetap ditolak trigger (di luar jalur Superadmin)', (function () use ($pdo, $sv): bool {
    try {
        $pdo->exec("UPDATE transactions SET amount = 1 WHERE id = {$sv}");
    } catch (PDOException $e) {
        return (int) trx($sv)['amount'] === 50000;
    }
    return false;
})());
check('database: DISETUJUI -> DRAFT langsung tetap ditolak trigger', (function () use ($pdo, $sv): bool {
    try {
        $pdo->exec("UPDATE transactions SET status = 'DRAFT' WHERE id = {$sv}");
    } catch (PDOException $e) {
        return trx($sv)['status'] === 'DISETUJUI';
    }
    return false;
})());
check('alasan wajib: tanpa alasan ditolak, isi tetap', isset(violation(fn () => ApprovedRevisionService::revise(req(), $head, $sv, savingData(['amount' => '75.000'] + monthOf(1)), '  ', trx($sv)['updated_at']))['reason']) && (int) trx($sv)['amount'] === 50000);
check('versi basi ditolak', isset(violation(fn () => ApprovedRevisionService::revise(req(), $head, $sv, savingData(['amount' => '75.000'] + monthOf(1)), 'Koreksi', '2000-01-01 00:00:00'))['_form']));

check('Superadmin: ubah nominal simpanan yang sudah disetujui berhasil', ApprovedRevisionService::revise(req(), $head, $sv, savingData(['amount' => '75.000', 'description' => 'Diperbaiki'] + monthOf(1)), 'Salah ketik nominal', trx($sv)['updated_at']) === true);
$t = trx($sv);
check('Superadmin: nominal baru tersimpan, status TETAP Disetujui, waktu status dan nomor dokumen tidak berubah', (int) $t['amount'] === 75000 && $t['status'] === 'DISETUJUI' && $t['status_changed_at'] === $changedAt && $t['description'] === 'Diperbaiki');
check('Superadmin: riwayat validasi lama utuh (tidak ada baris baru, tidak ada status lain)', count(histories($sv)) === $hBefore && histories($sv)[count(histories($sv)) - 1]['to_status'] === 'DISETUJUI');
check('perubahan saldo: tabungan anggota +25.000 dan kas +25.000 seketika (dihitung dari transaksi disetujui)', savingsOf(2) === $balBefore + 25000 && ValidationService::cash() === $cashBefore + 25000);
check('catatan pinjaman & simpanan mengikuti nominal baru', (int) one('SELECT amount FROM ledger_notes WHERE transaction_id = ?', [$sv]) === 75000 && one('SELECT status FROM ledger_notes WHERE transaction_id = ?', [$sv]) === 'DISETUJUI');
$rev = Database::select('SELECT * FROM transaction_revisions WHERE transaction_id = ?', [$sv]);
check('riwayat perubahan: satu baris dengan siapa, alasan, status tetap, isi sebelum dan sesudah',
    count($rev) === 1 && (int) $rev[0]['revised_by'] === $head['id'] && $rev[0]['reason'] === 'Salah ketik nominal' && $rev[0]['status_kept'] === 'DISETUJUI'
    && json_decode($rev[0]['before_json'], true)['amount'] === 50000 && json_decode($rev[0]['after_json'], true)['amount'] === 75000 && $rev[0]['created_at'] !== null);
check('audit: SAVING_REVISED_APPROVED memuat sebelum, sesudah, alasan', audits('SAVING_REVISED_APPROVED') === 1 && str_contains((string) one("SELECT after_data FROM audit_logs WHERE action = 'SAVING_REVISED_APPROVED'"), 'Salah ketik nominal'));
check('riwayat perubahan dapat ditampilkan (sebelum → sesudah)', ApprovedRevisionService::history($sv)[0]['lines'] !== [] && str_contains(implode(' ', ApprovedRevisionService::history($sv)[0]['lines']), '→'));
check('tanda sesi database dibersihkan setelah ubah', $pdo->query('SELECT @revise_approved_id')->fetchColumn() === null);
check('riwayat perubahan append-only: UPDATE dan DELETE ditolak database', (function () use ($pdo, $sv): bool {
    $n = 0;
    foreach (["UPDATE transaction_revisions SET reason = 'x' WHERE transaction_id = {$sv}", "DELETE FROM transaction_revisions WHERE transaction_id = {$sv}"] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            $n++;
        }
    }
    return $n === 2;
})());
check('tidak ada perubahan -> false dan tidak ada riwayat tambahan', ApprovedRevisionService::revise(req(), $head, $sv, savingData(['amount' => '75.000', 'description' => 'Diperbaiki'] + monthOf(1)), 'Sama saja', trx($sv)['updated_at']) === false
    && (int) one('SELECT COUNT(*) FROM transaction_revisions WHERE transaction_id = ?', [$sv]) === 1);

check('penjaga integritas: mengecilkan modal kas hingga kas negatif ditolak seluruhnya, isi lama utuh',
    isset(violation(fn () => ApprovedRevisionService::revise(req(), $head, $kasId, savingData(['amount' => '1.000', 'kind' => 'SUKARELA'] + monthOf(6)), 'Uji kas', trx($kasId)['updated_at']))['_form'])
    && (int) trx($kasId)['amount'] === 20000000 && (int) one('SELECT COUNT(*) FROM transaction_revisions WHERE transaction_id = ?', [$kasId]) === 0);

// angsuran yang sudah disetujui diubah: pembagian dihitung ulang tanpa menghitung dirinya dua kali
$remBefore = loanRemaining($L);
$p3 = (int) one("SELECT t.id FROM transactions t WHERE t.type = 'ANGSURAN' AND t.amount = 100000 AND t.status = 'DISETUJUI'");
check('angsuran tervalidasi: fixture pembayaran sebagian Rp100.000 ada', $p3 > 0);
check('angsuran tervalidasi: ubah 100.000 -> 150.000 berhasil', ApprovedRevisionService::revise(req(), $head, $p3, payData(monthOf(1) + ['amount' => '150.000']), 'Selisih setoran', trx($p3)['updated_at']) === true);
check('angsuran tervalidasi: sisa pinjaman turun tepat 50.000 (tidak dihitung ganda), status tetap Disetujui, alokasi = jumlah baru',
    loanRemaining($L) === $remBefore - 50000 && trx($p3)['status'] === 'DISETUJUI' && (int) one('SELECT SUM(amount) FROM installment_payments WHERE transaction_id = ?', [$p3]) === 150000);
check('angsuran tervalidasi: total terbayar = jumlah pembayaran disetujui, tidak ada isu integritas', (int) one("SELECT COALESCE(SUM(paid_amount),0) FROM v_installment_status s JOIN loans l ON l.id = s.loan_id WHERE l.transaction_id = ?", [$L])
    === (int) one("SELECT SUM(t.amount) FROM transactions t WHERE t.type = 'ANGSURAN' AND t.status = 'DISETUJUI' AND t.member_id = 2") && (int) one("SELECT COUNT(*) FROM v_integrity_issues WHERE issue <> 'KAS_NEGATIF'") === 0);
check('angsuran tervalidasi: melebihi seluruh sisa cicilan ditolak, isi lama utuh', isset(violation(fn () => ApprovedRevisionService::revise(req(), $head, $p3, payData(monthOf(1) + ['amount' => number_format(2 * $X + 5 * $X, 0, ',', '.')]), 'Terlalu besar', trx($p3)['updated_at']))['amount'])
    && (int) trx($p3)['amount'] === 150000);

// pinjaman yang sudah disetujui: yang sudah ada pembayaran hanya tanggal/keterangan; yang belum, jadwal dihitung ulang
check('pinjaman tervalidasi: pokok pinjaman yang sudah punya pembayaran tidak boleh diubah', violation(fn () => ApprovedRevisionService::revise(req(), $head, $L, loanData(['principal' => '2.000.000']), 'Uji', trx($L)['updated_at'])) !== null
    && (int) trx($L)['amount'] === 1200000);
check('pinjaman tervalidasi: keterangan pinjaman yang sudah punya pembayaran boleh diubah, jadwal dan sisa tetap', ApprovedRevisionService::revise(req(), $head, $L, loanData(['description' => 'Catatan baru']), 'Tambah keterangan', trx($L)['updated_at']) === true
    && trx($L)['description'] === 'Catatan baru' && loanRemaining($L) === $remBefore - 50000 && count(installments($L)) === 4);
$L2 = LoanService::create(req(), $beta, loanData(['member_id' => 4, 'principal' => '1.000.000', 'tenor' => '2']), true);
ValidationService::approve(req(), $head, $L2, trx($L2)['updated_at'], null);
$rate2 = (int) one('SELECT rate_pct_month FROM loans WHERE transaction_id = ?', [$L2]);
check('pinjaman tervalidasi (belum ada pembayaran): ubah pokok dan tenor menghitung ulang bunga dan jadwal, tarif lama dipertahankan',
    ApprovedRevisionService::revise(req(), $head, $L2, loanData(['member_id' => 4, 'principal' => '1.500.000', 'tenor' => '3']), 'Pokok disepakati ulang', trx($L2)['updated_at']) === true
    && (int) trx($L2)['amount'] === 1500000 && count(installments($L2)) === 3 && trx($L2)['status'] === 'DISETUJUI' && (int) one('SELECT rate_pct_month FROM loans WHERE transaction_id = ?', [$L2]) === $rate2
    && loanRemaining($L2) === array_sum(array_map(static fn (array $r): int => (int) $r['amount_due'], installments($L2))) && loanRemaining($L2) === 1500000 + (int) one('SELECT total_interest FROM loans WHERE transaction_id = ?', [$L2]));
check('audit: LOAN_REVISED_APPROVED dan PAYMENT_REVISED_APPROVED tercatat', audits('LOAN_REVISED_APPROVED') === 2 && audits('PAYMENT_REVISED_APPROVED') === 1);
check('transaksi yang masih menunggu atau draft tidak bisa lewat jalur ini', (function () use ($alfa, $head): bool {
    $p = saving($alfa, ['amount' => '12.000']);
    return isset(violation(fn () => ApprovedRevisionService::revise(req(), $head, $p, savingData(['amount' => '13.000']), 'Uji', trx($p)['updated_at']))['_form']) && !ApprovedRevisionService::canOffer($head, trx($p));
})());

// ======================= 5. Validasi massal =======================
$bulk = [];
foreach ([11000, 12000, 13000, 14000, 15000] as $n => $amt) {
    $bulk[$n] = saving($alfa, ['amount' => number_format($amt, 0, ',', '.'), 'kind' => 'SUKARELA'] + monthOf(2));
}
$draftId  = saving($alfa, ['amount' => '16.000', 'kind' => 'SUKARELA'] + monthOf(2), false);
$doneId   = saving($alfa, ['amount' => '17.000', 'kind' => 'SUKARELA'] + monthOf(2));
ValidationService::approve(req(), $head, $doneId, trx($doneId)['updated_at'], null);
$rejId    = saving($alfa, ['amount' => '18.000', 'kind' => 'SUKARELA'] + monthOf(2));
ValidationService::reject(req(), $head, $rejId, trx($rejId)['updated_at'], 'Uji');
$ver = static function (array $list): array {
    $v = [];
    foreach ($list as $i) {
        $v[$i] = trx($i)['updated_at'];
    }
    return $v;
};
$pick = [$bulk[0], $bulk[1], $bulk[2], $bulk[0], $draftId, $doneId, $rejId, 99999999];   // ganda + yang tidak layak + tidak ada
$bal0 = savingsOf(2);
$res  = ValidationService::approveMany(req(), $head, $pick, $ver(array_merge($bulk, [$draftId, $doneId, $rejId])));
check('massal: tiga yang layak disetujui (ganda diproses sekali), requested = 7 id unik', count($res['approved']) === 3 && $res['requested'] === 7);
check('massal: draft, sudah disetujui, sudah ditolak, dan tidak ada masuk daftar gagal beserta alasan', count($res['failed']) === 4
    && count(array_filter($res['failed'], static fn (array $f): bool => $f['reason'] !== '' && $f['doc_no'] !== '')) === 4);
check('massal: yang tidak dipilih tidak tersentuh (tetap menunggu), draft/ditolak tetap statusnya', trx($bulk[3])['status'] === 'MENUNGGU_VALIDASI' && trx($bulk[4])['status'] === 'MENUNGGU_VALIDASI' && trx($draftId)['status'] === 'DRAFT' && trx($rejId)['status'] === 'DITOLAK');
check('massal: saldo bertambah TEPAT satu kali per transaksi yang disetujui (11+12+13 ribu)', savingsOf(2) === $bal0 + 36000);
check('massal: satu baris riwayat validasi DISETUJUI per transaksi, yang sudah disetujui sebelumnya tidak mendapat baris baru',
    (int) one("SELECT COUNT(*) FROM transaction_validations WHERE to_status = 'DISETUJUI' AND transaction_id IN (?,?,?)", [$bulk[0], $bulk[1], $bulk[2]]) === 3
    && (int) one("SELECT COUNT(*) FROM transaction_validations WHERE to_status = 'DISETUJUI' AND transaction_id = ?", [$bulk[0]]) === 1
    && (int) one("SELECT COUNT(*) FROM transaction_validations WHERE to_status = 'DISETUJUI' AND transaction_id = ?", [$doneId]) === 1);
check('massal: audit TRX_APPROVED per transaksi dan satu ringkasan TRX_BULK_APPROVE', (int) one("SELECT COUNT(*) FROM audit_logs WHERE action = 'TRX_APPROVED' AND entity_id IN (?,?,?)", [$bulk[0], $bulk[1], $bulk[2]]) === 3 && audits('TRX_BULK_APPROVE') === 1);
check('massal: notifikasi anggota dikirim per transaksi yang berhasil (tepat satu)', (int) one('SELECT COUNT(*) FROM notifications WHERE transaction_id IN (?,?,?)', [$bulk[0], $bulk[1], $bulk[2]]) === 3
    && (int) one('SELECT COUNT(*) FROM notifications WHERE transaction_id IN (?,?)', [$bulk[3], $bulk[4]]) === 0);
$balMid = savingsOf(2);
$res2 = ValidationService::approveMany(req(), $head, [$bulk[0], $bulk[1], $bulk[2]], $ver([$bulk[0], $bulk[1], $bulk[2]]));
check('cegah validasi ganda: mengulang pilihan yang sama tidak menyetujui lagi, saldo tidak berubah', $res2['approved'] === [] && count($res2['failed']) === 3 && savingsOf(2) === $balMid
    && (int) one("SELECT COUNT(*) FROM transaction_validations WHERE to_status = 'DISETUJUI' AND transaction_id = ?", [$bulk[0]]) === 1);

// versi basi: transaksi diubah validator setelah daftar dimuat
$vOld = $ver([$bulk[3], $bulk[4]]);
sleep(1);
SavingService::revise(req(), $head, $bulk[3], savingData(['amount' => '14.500', 'kind' => 'SUKARELA'] + monthOf(2)), trx($bulk[3])['updated_at']);
$res3 = ValidationService::approveMany(req(), $head, [$bulk[3], $bulk[4]], $vOld);
check('massal: transaksi yang berubah sejak daftar dimuat dilewati (versi basi), yang lain tetap diproses', count($res3['approved']) === 1 && count($res3['failed']) === 1 && trx($bulk[3])['status'] === 'MENUNGGU_VALIDASI' && trx($bulk[4])['status'] === 'DISETUJUI');
check('massal: tanpa versi ditolak per transaksi', count(ValidationService::approveMany(req(), $head, [$bulk[3]], [])['failed']) === 1 && trx($bulk[3])['status'] === 'MENUNGGU_VALIDASI');
// bukan validator
$notLeader = saving($alfa, ['amount' => '19.000', 'kind' => 'SUKARELA'] + monthOf(2));
$resA = ValidationService::approveMany(req(), $alfa, [$notLeader], $ver([$notLeader]));
check('massal: Ketua Regu tidak bisa menyetujui (kewenangan diperiksa di server), tidak ada yang berubah', $resA['approved'] === [] && count($resA['failed']) === 1 && trx($notLeader)['status'] === 'MENUNGGU_VALIDASI');
check('massal: pilihan kosong dan terlalu banyak ditolak', isset(violation(fn () => ValidationService::approveMany(req(), $head, [], []))['_form']) && isset(violation(fn () => ValidationService::approveMany(req(), $head, range(1, 101), []))['_form']));
// campuran pencairan + simpanan dalam satu kali massal (kas dicadangkan saat diajukan, jadi semuanya cukup)
$bigLoan  = LoanService::create(req(), $alfa, loanData(['principal' => '15.000.000', 'tenor' => '3', 'description' => 'Besar 1'] + monthOf(1)), true);
$bigLoan2 = LoanService::create(req(), $beta, loanData(['member_id' => 4, 'principal' => '3.000.000', 'tenor' => '3', 'description' => 'Besar 2'] + monthOf(1)), true);
$okSaving = saving($alfa, ['amount' => '21.000', 'kind' => 'SUKARELA'] + monthOf(1));
$resK = ValidationService::approveMany(req(), $head, [$bigLoan, $bigLoan2, $okSaving], $ver([$bigLoan, $bigLoan2, $okSaving]));
check('massal: pencairan pinjaman dan simpanan dalam satu kali proses semuanya disetujui, tiap pinjaman punya jadwal cicilan', count($resK['approved']) === 3 && $resK['failed'] === [] && trx($bigLoan)['status'] === 'DISETUJUI' && trx($bigLoan2)['status'] === 'DISETUJUI'
    && count(installments($bigLoan)) === 3 && count(installments($bigLoan2)) === 3 && ValidationService::cash() >= 0);
check('massal: tidak ada isu integritas sesudahnya', (int) one("SELECT COUNT(*) FROM v_integrity_issues WHERE issue <> 'KAS_NEGATIF'") === 0);

// ======================= 6. Tambah Periode dan filter laporan =======================
$periodsBefore = (int) one('SELECT COUNT(*) FROM periods');
$q1 = PeriodService::quickPeriod(req(), $head, '2031-01', '');
check('tambah periode: dibuat 12 bulan mulai bulan terpilih, nama otomatis dari rentang', $q1['created'] === true && (int) one('SELECT COUNT(*) FROM period_months WHERE period_id = ?', [$q1['id']]) === 12
    && one('SELECT start_date FROM periods WHERE id = ?', [$q1['id']]) === '2031-01-01' && str_contains($q1['name'], 'Januari 2031') && audits('PERIOD_CREATED') === 1);
check('tambah periode: muncul di daftar pilihan periode laporan', in_array($q1['id'], array_column(ReportService::periods(), 'id'), true) && (int) one('SELECT COUNT(*) FROM periods') === $periodsBefore + 1);
$q1b = PeriodService::quickPeriod(req(), $head, 'Januari 2031', 'Nama lain');
check('tambah periode: periode yang sama tidak dibuat ganda (dikembalikan yang sudah ada)', $q1b['created'] === false && $q1b['id'] === $q1['id'] && (int) one('SELECT COUNT(*) FROM periods') === $periodsBefore + 1);
check('tambah periode: rentang yang bertabrakan dengan periode lain ditolak', isset(violation(fn () => PeriodService::quickPeriod(req(), $head, '2031-06', ''))['start']) && (int) one('SELECT COUNT(*) FROM periods') === $periodsBefore + 1);
check('tambah periode: nama yang sama dengan periode lain ditolak', isset(violation(fn () => PeriodService::quickPeriod(req(), $head, '2033-01', $q1['name']))['name']) || isset(violation(fn () => PeriodService::quickPeriod(req(), $head, '2033-01', 'Uji'))['name']));
check('tambah periode: bulan tidak valid ditolak; Ketua Regu dan Anggota tidak berhak', isset(violation(fn () => PeriodService::quickPeriod(req(), $head, 'bukan bulan', ''))['start'])
    && isset(violation(fn () => PeriodService::quickPeriod(req(), $alfa, '2035-01', ''))['start']) && isset(violation(fn () => PeriodService::quickPeriod(req(), $memb, '2035-01', ''))['start']) && (int) one('SELECT COUNT(*) FROM periods') === $periodsBefore + 1);
$f2 = ReportService::filters(['periode' => (string) $q1['id']], $head);
check('periode terpilih mengikuti laporan: filter, laporan Jasa Pinjaman/Kas SHU, dan Laporan Pinjaman memakai periode baru', $f2['period'] === $q1['id']
    && \App\Services\ShuReport::build($head, $f2)['rows'] === [] && ReportService::build('pinjaman', $head, $f2, 1, true)['totals']['total'] === 0);
check('periode terpilih mengikuti tautan cetak: periode dibawa di alamat pratinjau/PDF/Excel (filter dari query)', ReportService::filters(['periode' => (string) $q1['id'], 'tampilan' => 'uraian'], $head)['period'] === $q1['id']);

// penghapusan elemen X: Rentang cepat, Tanggal mulai, Tanggal akhir
$fieldsOf = static function (string $key) use ($head): array {
    $_SESSION['uid'] = $head['id'];
    $m = new ReflectionMethod(ReportController::class, 'fields');
    $m->setAccessible(true);
    $c = (new ReflectionClass(ReportController::class))->newInstanceWithoutConstructor();
    return array_column($m->invoke($c, $key, ReportService::filters([], $head), ReportService::ALL), null, 'name');
};
foreach (['pinjaman', 'simpanan', 'angsuran', 'saldo', 'shu', 'bagihasil', 'regu'] as $k) {
    $fs = $fieldsOf($k);
    check("filter {$k}: Rentang cepat, Tanggal mulai, Tanggal akhir sudah dihapus; Periode tetap ada", !isset($fs['rentang'], $fs['dari']) && !isset($fs['sampai']) && isset($fs['periode']));
}
$fp = $fieldsOf('pinjaman');
check('filter pinjaman: sama dengan rekap simpanan (Periode, Regu, Anggota); tanpa Nomor pinjaman dan Status', array_keys($fp) === array_keys($fieldsOf('simpanan')) && !isset($fp['q']) && !isset($fp['status']));
$ft = $fieldsOf('transaksi');
check('filter transaksi (tanpa pilihan periode) tetap memakai rentang tanggal agar tetap bisa disaring', isset($ft['rentang'], $ft['dari'], $ft['sampai']) && !isset($ft['periode']));

echo "\n{$passed} lulus, " . count($failed) . " gagal\n";
exit($failed === [] ? 0 : 1);
