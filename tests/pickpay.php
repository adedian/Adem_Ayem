<?php
declare(strict_types=1);

/**
 * Tes pembayaran angsuran DENGAN PILIH CICILAN: satu per satu, beberapa sekaligus, sebagian, ditolak bila tidak sah, cicilan
 * lunas hilang dari tagihan, tetap utuh saat diajukan, dan rincian di Rekap Pinjaman. MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\pickpay.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require dirname(__DIR__) . '/core/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\View;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InstallmentService;
use App\Services\LoanService;
use App\Services\Migrator;
use App\Services\RuleViolation;
use App\Services\SavingService;
use App\Services\MemberSheet;
use App\Services\UserService;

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
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.1', 'HTTP_USER_AGENT' => 'tes-angsuran']);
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
function approve(int $id): void
{
    $pdo = Database::pdo();
    if (trx($id)['status'] === 'DRAFT') {
        $pdo->exec("UPDATE transactions SET status='MENUNGGU_VALIDASI' WHERE id={$id}");
    }
    $pdo->exec("UPDATE transactions SET status='DISETUJUI' WHERE id={$id}");
}
function global_(): array
{
    return Database::pdo()->query('SELECT * FROM v_global_summary')->fetch();
}
/** Alokasi tersimpan: [[doc pinjaman, seq, jumlah], ...] urut cicilan tertua dulu. */
function alloc(int $trxId): array
{
    return array_map(static fn (array $r): array => [$r['loan_no'], (int) $r['seq'], (int) $r['amount']], Transaction::allocations($trxId));
}
function outstanding(int $memberId): int
{
    return (int) one('SELECT COALESCE(SUM(outstanding), 0) FROM v_loan_balances WHERE member_id = ?', [$memberId]);
}

require_once __DIR__ . '/xlsx_reader.php';

// ---------------- fixture: bulan relatif terhadap hari ini ----------------
$mm = [];
for ($i = 6; $i >= 1; $i--) {
    $mm[$i] = date('Y-m-01', strtotime("-{$i} month", strtotime(date('Y-m-01'))));
}
$mm[0] = date('Y-m-01');
$pdo->exec("INSERT INTO periods (name, start_date, end_date, status) VALUES ('Uji', '{$mm[6]}', '" . date('Y-m-t', strtotime($mm[0] . ' +3 month')) . "', 'AKTIF')");
foreach (array_merge($mm, [-1 => date('Y-m-01', strtotime($mm[0] . ' +1 month'))]) as $d) {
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
foreach ([['ketua.alfa', ['KETUA_REGU'], 'AGT-001'], ['ketua.beta', ['KETUA_REGU'], 'AGT-003'], ['kepala', ['HEAD'], null]] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$alfa = User::findActive($ids['ketua.alfa']);
$beta = User::findActive($ids['ketua.beta']);
$head = User::findActive($ids['kepala']);

$sv = SavingService::create(req(), $alfa, SavingService::parse(['member_id' => 2, 'period_month_id' => $mid[$mm[6]], 'kind' => 'SUKARELA', 'amount' => '30.000.000', 'trx_date' => $mm[6]])[1], false);
approve($sv);
$sv4 = SavingService::create(req(), $beta, SavingService::parse(['member_id' => 4, 'period_month_id' => $mid[$mm[6]], 'kind' => 'SUKARELA', 'amount' => '30.000.000', 'trx_date' => $mm[6]])[1], false);
approve($sv4);
function loan(array $actor, int $memberId, string $monthDate, string $principal, string $tenor): int
{
    global $mid;
    [$e, $d] = LoanService::parse(['member_id' => $memberId, 'period_month_id' => $mid[$monthDate], 'principal' => $principal, 'tenor' => $tenor, 'trx_date' => $monthDate]);
    if ($e !== []) {
        throw new RuntimeException(json_encode($e));
    }
    $id = LoanService::create(req(), $actor, $d, false);
    approve($id);
    return $id;
}
// Seperti contoh revisi: pinjaman 5 juta (cicilan 1.100.000 x 5, bunga 500.000) dan 3 juta (cicilan 660.000 x 5, bunga 300.000).
$loanA = loan($alfa, 2, $mm[6], '5.000.000', '5');   // jatuh tempo m5 .. m1
$loanB = loan($alfa, 2, $mm[5], '3.000.000', '5');   // jatuh tempo m4 .. m0
$loanC = loan($beta, 4, $mm[5], '1.000.000', '2');
$idLoanA = (int) one('SELECT id FROM loans WHERE transaction_id = ?', [$loanA]);
$idLoanB = (int) one('SELECT id FROM loans WHERE transaction_id = ?', [$loanB]);
/** id cicilan ke-$seq dari pinjaman (id loans). */
function inst(int $loanId, int $seq): int
{
    return (int) one('SELECT id FROM loan_installments WHERE loan_id = ? AND seq = ?', [$loanId, $seq]);
}
function room(int $installmentId): int
{
    return (int) one('SELECT remaining_amount FROM v_installment_status WHERE installment_id = ?', [$installmentId]);
}
/** Formulir mode pilih: $picks = [id cicilan => 'jumlah bertitik']. */
function pform(array $picks, array $over = []): array
{
    global $mid, $mm, $today;
    $pick = [];
    $pay  = [];
    foreach ($picks as $id => $amt) {
        $pick[$id] = '1';
        $pay[$id]  = $amt;
    }
    return $over + ['member_id' => 2, 'period_month_id' => $mid[$mm[0]], 'trx_date' => $today, 'description' => '', 'by_pick' => '1', 'pick' => $pick, 'pay' => $pay];
}
function ppay(array $actor, array $picks, array $over = [], bool $submit = false): int
{
    [$errors, $data] = InstallmentService::parse(pform($picks, $over));
    if ($errors !== []) {
        throw new RuntimeException('fixture tidak sah: ' . json_encode($errors));
    }
    return InstallmentService::create(req(), $actor, $data, $submit);
}
/** Baris pembayaran tersimpan: [[loans.id, seq, jumlah], ...] urut id cicilan. */
function rows(int $trxId): array
{
    return array_map(static fn (array $r): array => [(int) $r['loan_id'], (int) $r['seq'], (int) $r['amount']],
        Database::pdo()->query("SELECT li.loan_id, li.seq, ip.amount FROM installment_payments ip JOIN loan_installments li ON li.id = ip.installment_id WHERE ip.transaction_id = {$trxId} ORDER BY li.loan_id, li.seq")->fetchAll());
}
function items(int $member, string $month): array
{
    global $pdo;
    return InstallmentService::dueSummary($pdo, $member, $month, null)['items'];
}
function ikey(array $items): array
{
    return array_map(static fn (array $i): array => [(int) $i['loan_id'], (int) $i['seq']], $items);
}

check('fixture: bunga dan cicilan sesuai rumus yang ada (5 juta: 1.100.000 x 5; 3 juta: 660.000 x 5)', (int) one('SELECT amount_due FROM loan_installments WHERE id = ?', [inst($idLoanA, 1)]) === 1100000 && (int) one('SELECT amount_due FROM loan_installments WHERE id = ?', [inst($idLoanB, 1)]) === 660000
    && (int) one('SELECT total_interest FROM loans WHERE id = ?', [$idLoanA]) === 500000 && (int) one('SELECT total_interest FROM loans WHERE id = ?', [$idLoanB]) === 300000);

// ======================= daftar tagihan per cicilan =======================
$list = items(2, $mm[0]);
check('tagihan: setiap cicilan dari pinjaman berbeda muncul sebagai pilihan sendiri (5 + 5 = 10), urut jatuh tempo', count($list) === 10 && $list[0]['loan_id'] === $idLoanA && $list[0]['seq'] === 1);
$a1 = $list[0];
check('tagihan: tiap pilihan memuat asal pinjaman, pokok, cicilan ke-, angsuran, bunga angsuran, total, sisa, dan status', $a1['principal'] === 5000000 && $a1['tenor'] === 5 && $a1['seq'] === 1 && $a1['amount_due'] === 1100000 && $a1['interest_part'] === 100000
    && $a1['principal_part'] === 1000000 && $a1['paid'] === 0 && $a1['room'] === 1100000 && $a1['status'] === 'Belum dibayar' && $a1['timing'] === 'menunggak' && $a1['loan_date'] !== '' && $a1['loan_no'] === trx($loanA)['doc_no']);
check('tagihan: pinjaman yang baru cair di bulan pembayaran belum bisa dibayar bulan itu (bulan cair pinjaman 5 juta: tidak ada pilihan)', count(items(2, $mm[6])) === 0);
$byTiming = array_count_values(array_column($list, 'timing'));
check('tagihan: status waktu = menunggak / jatuh tempo bulan ini / belum jatuh tempo', ($byTiming['jatuh tempo'] ?? 0) === 1 && ($byTiming['menunggak'] ?? 0) === 9);

// ======================= parse mode pilih =======================
[$e0, $d0] = InstallmentService::parse(pform([inst($idLoanA, 1) => '1.100.000', inst($idLoanB, 1) => '660.000']));
check('parse: jumlah pembayaran = jumlah semua cicilan yang dipilih (1.760.000), tanpa galat', $e0 === [] && $d0['amount'] === 1760000 && $d0['manual'] === true && $d0['picks'] === [inst($idLoanA, 1) => 1100000, inst($idLoanB, 1) => 660000]);
check('parse: tanpa cicilan dipilih ditolak', isset(InstallmentService::parse(pform([]))[0]['inst']) && isset(InstallmentService::parse(['by_pick' => '1'] + pform([]))[0]['inst']));
check('parse: jumlah per cicilan kosong, nol, huruf, atau desimal ditolak', isset(InstallmentService::parse(pform([inst($idLoanA, 1) => '']))[0]['inst']) && isset(InstallmentService::parse(pform([inst($idLoanA, 1) => '0']))[0]['inst'])
    && isset(InstallmentService::parse(pform([inst($idLoanA, 1) => 'abc']))[0]['inst']) && isset(InstallmentService::parse(pform([inst($idLoanA, 1) => '1.5']))[0]['inst']));
$unchecked = pform([inst($idLoanA, 1) => '1.100.000']);
$unchecked['pick'][inst($idLoanB, 1)] = '';
$unchecked['pay'][inst($idLoanB, 1)] = '660.000';
check('parse: cicilan yang tidak dicentang diabaikan walau jumlahnya terisi', InstallmentService::parse($unchecked)[1]['picks'] === [inst($idLoanA, 1) => 1100000]);

// ======================= 1. satu tagihan dibayar =======================
$p1 = ppay($alfa, [inst($idLoanA, 1) => '1.100.000'], [], true);
check('satu tagihan: tercatat dengan penanda pilih manual, nominal, dan SATU catatan terhubung ke pinjaman 5 juta cicilan ke-1', (int) trx($p1)['alloc_manual'] === 1 && (int) trx($p1)['amount'] === 1100000 && rows($p1) === [[$idLoanA, 1, 1100000]] && trx($p1)['status'] === 'MENUNGGU_VALIDASI');
check('satu tagihan: yang menunggu validasi sudah dicadangkan (tidak muncul lagi sebagai tagihan aktif, tidak bisa dibayar dobel)', count(items(2, $mm[0])) === 9 && !in_array([$idLoanA, 1], ikey(items(2, $mm[0])), true));
check('satu tagihan: membayar cicilan yang sama lagi ditolak (tidak tercatat ganda)', isset(violation(fn () => ppay($alfa, [inst($idLoanA, 1) => '1.100.000'], ['confirm_duplicate' => '1']))['inst']));
approve($p1);
check('satu tagihan: disetujui -> cicilan lunas, tidak muncul lagi, sisa pinjaman turun tepat 1.100.000', room(inst($idLoanA, 1)) === 0 && count(items(2, $mm[0])) === 9 && outstanding(2) === 5500000 + 3300000 - 1100000);

// ======================= 2. dua tagihan dari pinjaman berbeda dibayar bersamaan =======================
$p2 = ppay($alfa, [inst($idLoanA, 2) => '1.100.000', inst($idLoanB, 1) => '660.000'], [], true);
check('dua tagihan: satu pembayaran 1.760.000 punya DUA catatan terpisah, masing-masing terhubung ke pinjaman dan cicilan yang benar', rows($p2) === [[$idLoanA, 2, 1100000], [$idLoanB, 1, 660000]] && (int) trx($p2)['amount'] === 1760000);
approve($p2);
check('dua tagihan: kedua cicilan lunas; cicilan lain tidak tersentuh', room(inst($idLoanA, 2)) === 0 && room(inst($idLoanB, 1)) === 0 && room(inst($idLoanA, 3)) === 1100000 && room(inst($idLoanB, 2)) === 660000);

// ======================= 3. hanya salah satu dari beberapa yang dipilih =======================
$p3 = ppay($alfa, [inst($idLoanB, 2) => '660.000'], [], true);
approve($p3);
check('salah satu saja: hanya pinjaman 3 juta cicilan ke-2 yang dibayar; pinjaman 5 juta cicilan ke-3 tetap tertagih utuh', rows($p3) === [[$idLoanB, 2, 660000]] && room(inst($idLoanA, 3)) === 1100000);

// ======================= 4. pembayaran sebagian =======================
$p4 = ppay($alfa, [inst($idLoanA, 3) => '500.000'], [], true);
check('sebagian: 500.000 dari 1.100.000 diterima dan menunggu validasi', rows($p4) === [[$idLoanA, 3, 500000]] && trx($p4)['status'] === 'MENUNGGU_VALIDASI');
$mid3 = array_values(array_filter(items(2, $mm[0]), static fn (array $i): bool => $i['loan_id'] === $idLoanA && $i['seq'] === 3))[0];
check('sebagian: sisa tagihan 600.000 dan statusnya "Dibayar sebagian" (bukan lunas), bagian yang menunggu tercatat', $mid3['room'] === 600000 && $mid3['status'] === 'Dibayar sebagian' && $mid3['reserved'] === 500000);
approve($p4);
check('sebagian: setelah disetujui cicilan TIDAK lunas (sisa 600.000), tetap muncul sebagai tagihan, terbayar 500.000', room(inst($idLoanA, 3)) === 600000 && in_array([$idLoanA, 3], ikey(items(2, $mm[0])), true) && (int) one('SELECT paid_amount FROM v_installment_status WHERE installment_id = ?', [inst($idLoanA, 3)]) === 500000);
$mid3 = array_values(array_filter(items(2, $mm[0]), static fn (array $i): bool => $i['loan_id'] === $idLoanA && $i['seq'] === 3))[0];
check('sebagian: item memuat sudah dibayar 500.000 dan sisa 600.000', $mid3['paid'] === 500000 && $mid3['room'] === 600000 && $mid3['status'] === 'Dibayar sebagian');
check('sebagian: melebihi sisa tagihan cicilannya ditolak (600.001) walau total bulan masih cukup', isset(violation(fn () => ppay($alfa, [inst($idLoanA, 3) => '600.001'], ['confirm_duplicate' => '1']))['inst']));
$p4b = ppay($alfa, [inst($idLoanA, 3) => '600.000'], [], true);
approve($p4b);
check('sebagian: dilunasi sisanya 600.000 -> cicilan lunas dan hilang dari tagihan', room(inst($idLoanA, 3)) === 0 && !in_array([$idLoanA, 3], ikey(items(2, $mm[0])), true));

// ======================= validasi pemilihan =======================
check('validasi: cicilan milik anggota lain ditolak (tidak bisa membayar lewat id sembarang)', isset(violation(fn () => ppay($alfa, [inst((int) one('SELECT id FROM loans WHERE transaction_id = ?', [$loanC]), 1) => '500.000']))['inst']));
check('validasi: ketua regu lain tidak boleh mencatat untuk anggota regu Alfa', isset(violation(fn () => ppay($beta, [inst($idLoanA, 4) => '1.100.000']))['member_id']));
check('validasi: id cicilan yang tidak ada ditolak', isset(violation(fn () => ppay($alfa, [999999 => '1.000']))['inst']));
check('validasi: cicilan yang sudah lunas tidak bisa dibayar lagi', isset(violation(fn () => ppay($alfa, [inst($idLoanA, 1) => '1.000'], ['confirm_duplicate' => '1']))['inst']));
check('validasi: pinjaman yang baru cair bulan pembayaran tidak bisa dibayar bulan itu', isset(violation(fn () => ppay($alfa, [inst($idLoanB, 1) => '660.000'], ['period_month_id' => $mid[$mm[5]]]))['inst']) || isset(violation(fn () => ppay($alfa, [inst($idLoanB, 1) => '660.000'], ['period_month_id' => $mid[$mm[5]]]))['period_month_id']));

// ======================= pilihan tetap utuh saat diajukan =======================
$dx = ppay($alfa, [inst($idLoanB, 3) => '660.000']);   // draft
check('draft: pilihan tersimpan apa adanya', rows($dx) === [[$idLoanB, 3, 660000]] && trx($dx)['status'] === 'DRAFT' && (int) trx($dx)['alloc_manual'] === 1);
$dy = ppay($alfa, [inst($idLoanB, 3) => '660.000'], ['confirm_duplicate' => '1'], true);   // pembayaran lain mengajukan cicilan yang sama lebih dulu
$e = violation(fn () => InstallmentService::submit(req(), $alfa, $dx, trx($dx)['updated_at']));
check('ajukan: pilihan yang ruangnya sudah diambil pembayaran lain DITOLAK, tidak dibagi ulang diam-diam ke cicilan lain; tetap DRAFT dan utuh', isset($e['inst']) && trx($dx)['status'] === 'DRAFT' && rows($dx) === [[$idLoanB, 3, 660000]]);
InstallmentService::cancel(req(), $alfa, $dy, 'dibatalkan untuk uji', trx($dy)['updated_at']);
InstallmentService::submit(req(), $alfa, $dx, trx($dx)['updated_at']);
check('ajukan: setelah ruangnya kembali, draft diajukan dengan pilihan yang sama persis', trx($dx)['status'] === 'MENUNGGU_VALIDASI' && rows($dx) === [[$idLoanB, 3, 660000]]);

// ======================= ubah draft =======================
$du = ppay($alfa, [inst($idLoanA, 4) => '1.100.000']);
$ver = trx($du)['updated_at'];
sleep(1);
[, $dd] = InstallmentService::parse(pform([inst($idLoanA, 4) => '700.000', inst($idLoanB, 4) => '660.000']));
InstallmentService::update(req(), $alfa, $du, $dd, $ver, false);
check('ubah draft: pilihan diganti (dua cicilan, 1.360.000) dan jumlah mengikuti; audit memuat perubahan', rows($du) === [[$idLoanA, 4, 700000], [$idLoanB, 4, 660000]] && (int) trx($du)['amount'] === 1360000 && lastAudit('PAYMENT_UPDATED')['after']['amount'] === 1360000);
InstallmentService::cancel(req(), $alfa, $du, 'batal uji', trx($du)['updated_at']);

// ======================= pembayaran mode lama (jumlah tunggal) tetap jalan =======================
[$el, $dl] = InstallmentService::parse(['member_id' => 2, 'period_month_id' => $mid[$mm[0]], 'amount' => '500.000', 'trx_date' => $today, 'description' => '', 'confirm_duplicate' => '1']);
$old = InstallmentService::create(req(), $alfa, $dl, false);
check('mode lama: jumlah tunggal tetap dibagi otomatis cicilan tertua dulu dan tidak bertanda pilih manual', $el === [] && (int) trx($old)['alloc_manual'] === 0 && rows($old) === [[$idLoanA, 4, 500000]]);
InstallmentService::cancel(req(), $alfa, $old, 'batal uji', trx($old)['updated_at']);

// ======================= beberapa cicilan pada tanggal yang sama + Rekap Pinjaman =======================
$p5 = ppay($alfa, [inst($idLoanA, 4) => '1.100.000', inst($idLoanB, 4) => '660.000', inst($idLoanB, 5) => '660.000'], [], true);
approve($p5);
check('tiga cicilan sekaligus: tiga catatan terpisah dan masing-masing lunas', rows($p5) === [[$idLoanA, 4, 1100000], [$idLoanB, 4, 660000], [$idLoanB, 5, 660000]] && room(inst($idLoanA, 4)) === 0 && room(inst($idLoanB, 4)) === 0 && room(inst($idLoanB, 5)) === 0);
$sheet = MemberSheet::build($head, 2);
$cur = array_values(array_filter($sheet['loan']['rows'], static fn (array $r): bool => $r['kind'] === 'pay' && $r['date'] === $today));
$last3 = array_slice($cur, -3);
check('rekap: tiga cicilan yang dibayar sekaligus tampil sebagai TIGA baris terpisah dengan nominal masing-masing (bukan satu keterangan bertumpuk)', count($last3) === 3 && array_column($last3, 'bayar') === [1100000, 660000, 660000] && count(array_unique(array_column($last3, 'date'))) === 1 && $last3[1]['date_span'] === 0 && $last3[2]['date_span'] === 0 && $cur[0]['date_span'] === count(array_filter($sheet['loan']['rows'], static fn (array $r): bool => $r['month'] === $cur[0]['month'] && $r['date'] === $today)));
$curNotes = array_column($cur, 'note');
$tgl = static fn (int $loanId): string => ' (' . sheet_date((string) one('SELECT disbursed_on FROM loans WHERE id = ?', [$loanId])) . ')';   // tanggal cair di keterangan
check('rekap: keterangan satu baris = satu pinjaman + satu cicilan', in_array('Pinjaman 5.000.000' . $tgl($idLoanA) . ' – Cicilan ke-4', $curNotes, true) && in_array('Pinjaman 3.000.000' . $tgl($idLoanB) . ' – Cicilan ke-4', $curNotes, true) && in_array('Pinjaman 3.000.000' . $tgl($idLoanB) . ' – Cicilan ke-5', $curNotes, true) && !str_contains(implode('|', $curNotes), ';'));
$bayarTotal = array_sum(array_column($sheet['loan']['rows'], 'bayar'));
$pokokTotal = array_sum(array_column($sheet['loan']['rows'], 'pokok'));
$bungaTotal = array_sum(array_column($sheet['loan']['rows'], 'bunga'));
check('rekap: sisa pinjaman akhir = pokok + bunga - semua pembayaran = sisa di buku besar (tidak terduplikasi akibat pemecahan baris)', $sheet['loan']['remaining'] === $pokokTotal + $bungaTotal - $bayarTotal && $sheet['loan']['remaining'] === outstanding(2) && $pokokTotal === 8000000 && $bungaTotal === 800000);
$run = 0;
$okRun = true;
foreach ($sheet['loan']['rows'] as $r) {
    $run += $r['pokok'] + $r['bunga'] - $r['bayar'];
    $okRun = $okRun && $r['sisa'] === $run;
}
check('rekap: sisa di setiap baris = saldo berjalan berurutan', $okRun);
$wb = xlsx_read(\App\Services\SheetWorkbook::build([$sheet]));
$lp = $wb['sheets']['Rekap Pinjaman'];
$noteCol = [];
foreach ($lp['cells'] as $ref => $c) {
    if ($ref[0] === 'G' && is_string($c['v'] ?? null) && str_starts_with($c['v'], 'Pinjaman ')) {
        $noteCol[] = $c['v'];
    }
}
check('excel rekap: setiap cicilan juga baris tersendiri di Excel (keterangan sama dengan layar)', array_values(array_intersect(array_column($sheet['loan']['rows'], 'note'), $noteCol)) === array_values(array_filter(array_column($sheet['loan']['rows'], 'note'), static fn (string $n): bool => $n !== '')) && $noteCol !== []);
$html = View::include('partials/sheet-pinjaman', ['sheet' => $sheet]);
check('tampilan rekap: keterangan per cicilan muncul dan NO digabung (rowspan)', str_contains($html, 'Pinjaman 3.000.000' . $tgl($idLoanB) . ' – Cicilan ke-5') && str_contains($html, 'rowspan='));

// ======================= konsistensi =======================
check('konsistensi: invarian buku besar tetap 0 dan pemeriksa integritas bersih (alokasi = nominal, tak ada kelebihan bayar)', (int) global_()['selisih'] === 0 && (int) one('SELECT COUNT(*) FROM v_integrity_issues') === 0);
check('konsistensi: tidak ada cicilan yang dicadangkan/dibayar melebihi tagihannya', (int) one("SELECT COUNT(*) FROM (SELECT li.id FROM installment_payments ip JOIN transactions t ON t.id = ip.transaction_id AND t.status IN ('MENUNGGU_VALIDASI','DISETUJUI') JOIN loan_installments li ON li.id = ip.installment_id GROUP BY li.id, li.amount_due HAVING SUM(ip.amount) > li.amount_due) x") === 0);
check('konsistensi: pembayaran dengan cicilan dipilih tidak ganda (tiap pasangan transaksi-cicilan muncul sekali)', (int) one('SELECT COUNT(*) FROM (SELECT transaction_id, installment_id FROM installment_payments GROUP BY transaction_id, installment_id HAVING COUNT(*) > 1) x') === 0);

echo "\n{$passed} lulus, " . count($failed) . " gagal\n";
exit($failed === [] ? 0 : 1);
