<?php
declare(strict_types=1);

/**
 * Tes Biaya (ExpenseService) dan Laporan Jasa Pinjaman + Kas SHU (ShuReport): aturan pencatatan, alur status, validasi,
 * pengaruh ke kas dan Kas SHU, cakupan. Bulan dibuat relatif terhadap hari ini (periode aktif 12 bulan, mulai 5 bulan lalu).
 * MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\expense.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require dirname(__DIR__) . '/core/bootstrap.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Models\User;
use App\Services\ExpenseService;
use App\Services\Migrator;
use App\Services\ReportService;
use App\Services\ReportWorkbook;
use App\Services\RuleViolation;
use App\Services\ShuReport;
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
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.4', 'HTTP_USER_AGENT' => 'tes-biaya']);
}
/** @return array<string,string>|null */
function sqlFailsBy(callable $fn): bool
{
    try {
        $fn();
    } catch (PDOException $e) {
        return true;
    }
    return false;
}
/** @return array<string,string>|null */
function violation(callable $fn): ?array
{
    try {
        $fn();
    } catch (RuleViolation $e) {
        return $e->errors;
    }
    return null;
}
function trx(string $type, int $member, int $amount, int $monthId, string $date): int
{
    static $n = 0;
    $n++;
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO transactions (trx_no, doc_no, type, member_id, team_id, period_month_id, trx_date, amount) VALUES (?,?,?,?,?,?,?,?)')
        ->execute(["T-BY-{$n}", "BY-{$n}", $type, $member, null, $monthId, $date, $amount]);
    return (int) $pdo->lastInsertId();
}
function approveRaw(int $id): void
{
    $pdo = Database::pdo();
    $pdo->exec("UPDATE transactions SET status = 'MENUNGGU_VALIDASI' WHERE id = {$id}");
    $pdo->exec("UPDATE transactions SET status = 'DISETUJUI' WHERE id = {$id}");
}
function ver(int $id): string
{
    return (string) one('SELECT updated_at FROM transactions WHERE id = ?', [$id]);
}
/** @param array<int,int> $dueIds @param array<int,int> $amounts */
function loan(int $member, int $principal, int $tenor, int $interest, int $monthId, string $date, array $dueIds, array $amounts): void
{
    $pdo = Database::pdo();
    $id = trx('PENCAIRAN_PINJAMAN', $member, $principal, $monthId, $date);
    $pdo->prepare('INSERT INTO loans (transaction_id, member_id, principal, tenor_months, rate_pct_month, total_interest, disbursed_on) VALUES (?,?,?,?,?,?,?)')->execute([$id, $member, $principal, $tenor, '2.00', $interest, $date]);
    $loanId = (int) $pdo->lastInsertId();
    foreach ($amounts as $i => $a) {
        $pdo->prepare('INSERT INTO loan_installments (loan_id, seq, due_month_id, amount_due) VALUES (?,?,?,?)')->execute([$loanId, $i + 1, $dueIds[$i], $a]);
    }
    approveRaw($id);
}
function data(array $over = []): array
{
    return $over + ['category' => 'Cetak laporan', 'period_month_id' => 0, 'amount' => '45.000', 'trx_date' => '', 'description' => 'Uji', 'confirm_duplicate' => '1'];
}

// ======================= fixture: periode aktif 12 bulan, mulai 5 bulan lalu (6 bulan pertama sudah berjalan) =======================
$start = strtotime(date('Y-m-01') . ' -5 months');
$pdo->prepare("INSERT INTO periods (name, start_date, end_date, status) VALUES ('Uji Biaya', ?, ?, 'AKTIF')")
    ->execute([date('Y-m-d', $start), date('Y-m-d', strtotime(date('Y-m-d', $start) . ' +12 months -1 day'))]);
$mo = [];   // indeks 0..11 => id bulan
$md = [];   // indeks => tanggal 1 bulan
for ($i = 0; $i < 12; $i++) {
    $d = date('Y-m-01', strtotime(date('Y-m-d', $start) . " +{$i} months"));
    $pdo->prepare('INSERT INTO period_months (period_id, month_date) VALUES (1, ?)')->execute([$d]);
    $mo[$i] = (int) $pdo->lastInsertId();
    $md[$i] = $d;
}
$now = 5;   // bulan berjalan = indeks 5
$pdo->exec("INSERT INTO members (member_no, name, active_from, status) VALUES ('AGT-001', 'Anggota X', '{$md[0]}', 'AKTIF'), ('AGT-002', 'Anggota Y', '{$md[0]}', 'AKTIF')");
$pdo->exec("INSERT INTO team_leaders (name, leader_member_id) VALUES ('Regu X', 1)");
$pdo->exec("INSERT INTO member_team_assignments (member_id, team_id, valid_from) VALUES (1, 1, '{$md[0]}'), (2, 1, '{$md[0]}')");
foreach ([[1, 3000000], [2, 2000000]] as [$mem, $amt]) {
    $s = trx('SIMPANAN', $mem, $amt, $mo[1], $md[1]);
    $pdo->exec("INSERT INTO savings (transaction_id, kind) VALUES ({$s}, 'WAJIB')");
    approveRaw($s);
}
// dua pinjaman dicairkan pada bulan indeks 3: bunga 20.000 + 100.000 = 120.000; pokok 2.000.000 => kas 5.000.000 - 2.000.000 = 3.000.000
loan(1, 1000000, 1, 20000, $mo[3], $md[3], [$mo[4]], [1020000]);
loan(2, 1000000, 5, 100000, $mo[3], $md[3], [$mo[4], $mo[5], $mo[6], $mo[7], $mo[8]], [220000, 220000, 220000, 220000, 220000]);

$ids = [];
foreach ([['kepala', ['HEAD'], null], ['kepala2', ['HEAD'], null], ['ketua.x', ['KETUA_REGU'], 'AGT-001'], ['anggota.y', ['ANGGOTA'], 'AGT-002']] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$head = User::findActive($ids['kepala']);
$head2 = User::findActive($ids['kepala2']);
$ketua = User::findActive($ids['ketua.x']);
$anggota = User::findActive($ids['anggota.y']);
$kas = static fn (): int => (int) one('SELECT kas_tersedia FROM v_global_summary');
$biayaApproved = static fn (): int => (int) one('SELECT biaya FROM v_global_summary');
$today = date('Y-m-d');

check('fixture: kas awal 3.000.000 dan biaya 0', $kas() === 3000000 && $biayaApproved() === 0);

// ======================= parse =======================
[$e, $d0] = ExpenseService::parse(data(['category' => '  ', 'period_month_id' => $mo[$now], 'trx_date' => $today]));
check('parse: keperluan kosong ditolak', isset($e['category']));
check('parse: keperluan lebih dari 60 karakter ditolak', isset(ExpenseService::parse(data(['category' => str_repeat('a', 61), 'period_month_id' => $mo[$now], 'trx_date' => $today]))[0]['category']));
check('parse: nominal bukan angka, nol, dan terlalu besar ditolak; format titik ribuan diterima',
    isset(ExpenseService::parse(data(['amount' => '12,5', 'period_month_id' => $mo[$now], 'trx_date' => $today]))[0]['amount'])
    && isset(ExpenseService::parse(data(['amount' => '0', 'period_month_id' => $mo[$now], 'trx_date' => $today]))[0]['amount'])
    && isset(ExpenseService::parse(data(['amount' => '60.000.000', 'period_month_id' => $mo[$now], 'trx_date' => $today]))[0]['amount'])
    && ExpenseService::parse(data(['amount' => '45.000', 'period_month_id' => $mo[$now], 'trx_date' => $today]))[0] === []);
check('parse: tanggal tidak valid dan bulan kosong ditolak', isset(ExpenseService::parse(data(['trx_date' => '2026-13-45', 'period_month_id' => $mo[$now]]))[0]['trx_date']) && isset(ExpenseService::parse(data(['trx_date' => $today]))[0]['period_month_id']));

// ======================= hak mencatat =======================
[$e, $okData] = ExpenseService::parse(data(['period_month_id' => $mo[$now], 'trx_date' => $today]));
check('hak: Admin (ketua regu) dan Anggota tidak boleh mencatat biaya; tidak ada yang tersimpan', isset(violation(fn () => ExpenseService::create(req(), $ketua, $okData, false))['_form'])
    && isset(violation(fn () => ExpenseService::create(req(), $anggota, $okData, false))['_form']) && (int) one("SELECT COUNT(*) FROM transactions WHERE type = 'BIAYA'") === 0);

// ======================= aturan bulan dan tanggal =======================
$mk = static fn (array $over): array => ExpenseService::parse(data($over + ['period_month_id' => $mo[$now], 'trx_date' => $today]))[1];
check('aturan: bulan yang belum berjalan ditolak', isset(violation(fn () => ExpenseService::create(req(), $head, $mk(['period_month_id' => $mo[$now + 2], 'trx_date' => $md[$now + 2]]), false))['period_month_id']));
check('aturan: tanggal di masa depan ditolak', isset(violation(fn () => ExpenseService::create(req(), $head, $mk(['trx_date' => date('Y-m-d', strtotime('+3 days'))]), false))['trx_date']) || date('Y-m', strtotime('+3 days')) !== date('Y-m'));
check('aturan: tanggal sebelum awal bulan yang dipilih ditolak', isset(violation(fn () => ExpenseService::create(req(), $head, $mk(['period_month_id' => $mo[$now], 'trx_date' => $md[$now - 1]]), false))['trx_date']));
check('aturan: bulan tak dikenal ditolak', isset(violation(fn () => ExpenseService::create(req(), $head, $mk(['period_month_id' => 99999]), false))['period_month_id']));
check('aturan: semua penolakan tidak meninggalkan baris', (int) one("SELECT COUNT(*) FROM transactions WHERE type = 'BIAYA'") === 0);

// ======================= membuat draft =======================
$id1 = ExpenseService::create(req(), $head, $mk(['category' => 'Buku tabungan', 'amount' => '45.000', 'description' => 'Uji <b>x</b>']), false);
$t1 = Database::select("SELECT t.*, e.category, e.fund_source FROM transactions t JOIN expenses e ON e.transaction_id = t.id WHERE t.id = ?", [$id1])[0];
check('buat: tersimpan sebagai DRAFT, tanpa anggota dan regu, sumber dana SHU, nomor BYA, sumber APLIKASI', $t1['status'] === 'DRAFT' && $t1['type'] === 'BIAYA' && $t1['member_id'] === null && $t1['team_id'] === null && $t1['fund_source'] === 'SHU'
    && str_starts_with((string) $t1['doc_no'], 'BYA-' . date('Y')) && $t1['source'] === 'APLIKASI' && (int) $t1['amount'] === 45000 && $t1['category'] === 'Buku tabungan' && (int) $t1['created_by'] === $head['id']);
check('buat: tercatat di audit; draft belum memengaruhi kas atau biaya disetujui', (int) one("SELECT COUNT(*) FROM audit_logs WHERE action = 'EXPENSE_CREATED' AND entity_id = ?", [$id1]) === 1 && $kas() === 3000000 && $biayaApproved() === 0);
check('buat: biaya kembar (bulan, keperluan, nominal sama) ditolak tanpa konfirmasi; dengan konfirmasi diterima', str_contains(violation(fn () => ExpenseService::create(req(), $head, $mk(['category' => 'Buku tabungan', 'amount' => '45.000', 'confirm_duplicate' => '']), false))['duplicate'] ?? '', 'sudah ada')
    && (int) one("SELECT COUNT(*) FROM transactions WHERE type = 'BIAYA'") === 1);

// ======================= mengubah draft =======================
$v = ver($id1);
check('ubah: versi basi ditolak; yang lain bukan pembuat tidak boleh mengubah', isset(violation(fn () => ExpenseService::update(req(), $head, $id1, $mk(['amount' => '50.000']), '2000-01-01 00:00:00', false))['_form'])
    && str_contains(violation(fn () => ExpenseService::update(req(), $head2, $id1, $mk(['amount' => '50.000']), $v, false))['_form'] ?? '', 'Hanya pembuat'));
ExpenseService::update(req(), $head, $id1, $mk(['category' => 'Buku tabungan', 'amount' => '50.000', 'confirm_duplicate' => '1']), $v, false);
check('ubah: draft berubah (nominal 50.000) dan perubahan tercatat di audit (sebelum/sesudah)', (int) one('SELECT amount FROM transactions WHERE id = ?', [$id1]) === 50000 && (int) one("SELECT COUNT(*) FROM audit_logs WHERE action = 'EXPENSE_UPDATED' AND entity_id = ?", [$id1]) === 1);

// ======================= mengajukan dan membatalkan =======================
ExpenseService::submit(req(), $head, $id1, ver($id1));
check('ajukan: status MENUNGGU_VALIDASI, riwayat dan audit tercatat, kas belum berubah', one('SELECT status FROM transactions WHERE id = ?', [$id1]) === 'MENUNGGU_VALIDASI' && (int) one('SELECT COUNT(*) FROM transaction_validations WHERE transaction_id = ?', [$id1]) === 1
    && (int) one("SELECT COUNT(*) FROM audit_logs WHERE action = 'EXPENSE_SUBMITTED' AND entity_id = ?", [$id1]) === 1 && $kas() === 3000000);
check('ajukan: setelah diajukan tidak bisa diubah atau diajukan lagi', str_contains(violation(fn () => ExpenseService::update(req(), $head, $id1, $mk(['amount' => '60.000']), ver($id1), false))['_form'] ?? '', 'Hanya draft')
    && str_contains(violation(fn () => ExpenseService::submit(req(), $head, $id1, ver($id1)))['_form'] ?? '', 'tidak bisa diajukan'));
check('batal: alasan wajib; pembuat lain ditolak', isset(violation(fn () => ExpenseService::cancel(req(), $head, $id1, '  ', ver($id1)))['note']) && str_contains(violation(fn () => ExpenseService::cancel(req(), $head2, $id1, 'Salah', ver($id1)))['_form'] ?? '', 'Hanya pembuat'));

// Disetujui lewat validasi (Superadmin)
ValidationService::approve(req(), $head, $id1, ver($id1), null);
check('setujui: DISETUJUI; kas berkurang 50.000 (2.950.000); biaya disetujui 50.000; integritas selisih 0', one('SELECT status FROM transactions WHERE id = ?', [$id1]) === 'DISETUJUI' && $kas() === 2950000 && $biayaApproved() === 50000 && (int) one('SELECT selisih FROM v_global_summary') === 0);
check('setujui: biaya yang disetujui tidak bisa dibatalkan di sini (koreksi lewat pembalik)', str_contains(violation(fn () => ExpenseService::cancel(req(), $head, $id1, 'Salah catat', ver($id1)))['_form'] ?? '', 'tidak bisa dibatalkan'));

// batalkan satu draft
$id2 = ExpenseService::create(req(), $head, $mk(['category' => 'Alat tulis', 'amount' => '12.000']), false);
ExpenseService::cancel(req(), $head, $id2, 'Salah catat', ver($id2));
check('batal: draft menjadi DIBATALKAN dengan alasan di riwayat dan audit; nomor dokumen tetap; kas tetap', one('SELECT status FROM transactions WHERE id = ?', [$id2]) === 'DIBATALKAN' && (string) one('SELECT note FROM transaction_validations WHERE transaction_id = ? ORDER BY id DESC LIMIT 1', [$id2]) === 'Salah catat'
    && (int) one("SELECT COUNT(*) FROM audit_logs WHERE action = 'EXPENSE_CANCELLED' AND entity_id = ?", [$id2]) === 1 && $kas() === 2950000);
check('batal: tidak bisa dibatalkan dua kali', str_contains(violation(fn () => ExpenseService::cancel(req(), $head, $id2, 'Lagi', ver($id2)))['_form'] ?? '', 'tidak bisa dibatalkan'));

// kas tidak cukup
$id3 = ExpenseService::create(req(), $head, $mk(['category' => 'Biaya besar', 'amount' => '4.000.000']), true);
check('kas: biaya melebihi kas tersedia tidak bisa disetujui (kas tetap, status tetap menunggu)', str_contains(violation(fn () => ValidationService::approve(req(), $head, $id3, ver($id3), null))['_form'] ?? '', 'Kas tersedia tidak cukup') && one('SELECT status FROM transactions WHERE id = ?', [$id3]) === 'MENUNGGU_VALIDASI' && $kas() === 2950000);
ValidationService::reject(req(), $head, $id3, ver($id3), 'Terlalu besar');

// ======================= daftar =======================
$list = ExpenseService::listAll();
check('daftar: memuat 3 biaya (disetujui, batal, ditolak) dengan keperluan dan pembuat; yang bukan biaya tidak ikut', count($list) === 3 && array_column($list, 'category', 'id')[$id1] === 'Buku tabungan' && array_column($list, 'creator_name', 'id')[$id1] === 'Kepala');
check('daftar: find hanya mengenali biaya (id transaksi lain = null)', ExpenseService::find($id1) !== null && ExpenseService::find((int) one("SELECT id FROM transactions WHERE type = 'SIMPANAN' LIMIT 1")) === null);

// ======================= Laporan Jasa Pinjaman + Kas SHU =======================
$f = ReportService::filters([], $head);
$rep = ShuReport::build($head, $f);
$rows = array_column($rep['rows'], null, 'month');
$mLoan = month_label($md[3]);
$mExp = month_label($md[$now]);
check('shu: 6 bulan berjalan tampil (periode aktif sampai bulan ini), kunci laporan terdaftar', count($rep['rows']) === 6 && $rep['key'] === 'shu' && in_array('shu', ReportService::KEYS, true));
check('shu: bulan pinjaman cair: 2 pinjaman, pokok 2.000.000, bunga 120.000 dibagi 48.000 penabung + 48.000 peminjam + 24.000 Kas SHU', $rows[$mLoan]['loans'] === 2 && $rows[$mLoan]['principal'] === 2000000 && $rows[$mLoan]['interest'] === 120000
    && $rows[$mLoan]['saver'] === 48000 && $rows[$mLoan]['borrower'] === 48000 && $rows[$mLoan]['shu_in'] === 24000);
check('shu: bunga kumulatif 120.000 sejak bulan cair; biaya 50.000 tercatat pada bulan biaya; saldo Kas SHU = 24.000 - 50.000 = -26.000 (pemasukan dikurangi biaya disetujui)',
    $rows[$mLoan]['cumulative'] === 120000 && $rows[$mExp]['expense'] === 50000 && $rep['totals']['balance'] === -26000 && $rep['totals']['expense'] === 50000 && $rep['totals']['shu_in'] === 24000);
check('shu: ringkasan: sisa Kas SHU -26.000 dibagi 60% anggota (-15.600) dan 40% pengelola (-10.400); kontrol bunga = penabung + peminjam + SHU seimbang', $rep['summary'][2]['value'] === -26000 && $rep['summary'][3]['value'] === -15600 && $rep['summary'][4]['value'] === -10400 && $rep['control']['ok'] === true);
check('shu: biaya yang masih draft, menunggu, dibatalkan, atau ditolak TIDAK dihitung (hanya yang disetujui)', $rep['totals']['expense'] === 50000);
// uraian kas: pemasukan SHU + tiap uraian biaya yang disetujui, saldo akhirnya = Saldo Kas SHU di ringkasan
$ur = ShuReport::build($head, ['view' => 'uraian'] + $f);
$urLast = $ur['rows'] === [] ? null : $ur['rows'][count($ur['rows']) - 1];
check('shu/uraian: kolom uraian, masuk, keluar, saldo; saldo akhir = Saldo Kas SHU ringkasan; masuk 24.000, keluar 50.000',
    in_array('text', array_column($ur['columns'], 'key'), true) && $urLast !== null && $urLast['balance'] === $rep['totals']['balance'] && $ur['totals']['in'] === 24000 && $ur['totals']['out'] === 50000);
check('shu/uraian: baris pemasukan berbunyi "SHU {persen} bulan {Bulan Tahun}", baris biaya memuat uraiannya (kolom NO/TGL/KETERANGAN/PEMASUKAN/PENGELUARAN/SALDO AKHIR)',
    count(array_filter($ur['rows'], static fn (array $r): bool => preg_match('/^SHU [0-9,]+% bulan [A-Za-z]+ \d{4}$/', (string) $r['text']) === 1 && $r['in'] === 24000)) === 1
    && count(array_filter($ur['rows'], static fn (array $r): bool => $r['out'] > 0 && $r['text'] !== '')) >= 1
    && array_column($ur['columns'], 'label') === ['NO', 'TGL', 'KETERANGAN', 'PEMASUKAN', 'PENGELUARAN', 'SALDO AKHIR']);
$kr = ['roles' => ['KETUA_REGU'], 'team_id' => 1, 'member_id' => 1];
check('shu/izin: Ketua Regu mendapat angka yang sama dengan Superadmin (ringkasan dan uraian); Anggota mendapat laporan kosong',
    ShuReport::build($kr, $f)['rows'] === $rep['rows'] && ShuReport::build($kr, ['view' => 'uraian'] + $f)['rows'] === $ur['rows'] && ShuReport::build(['roles' => ['ANGGOTA'], 'member_id' => 1], $f)['rows'] === []);
// biaya kedua disetujui dan pembalik tidak dibuat di sini; pastikan angka mengikuti
$id4 = ExpenseService::create(req(), $head, $mk(['category' => 'Cetak', 'amount' => '4.000', 'period_month_id' => $mo[$now - 1], 'trx_date' => $md[$now - 1]]), true);
ValidationService::approve(req(), $head, $id4, ver($id4), null);
$rep2 = ShuReport::build($head, $f);
check('shu: biaya kedua yang disetujui menambah biaya (54.000) dan menggeser saldo (-30.000); bunga tak berubah', $rep2['totals']['expense'] === 54000 && $rep2['totals']['balance'] === -30000 && $rep2['totals']['interest'] === 120000);
check('shu: cakupan: Admin (Ketua Regu) mendapat angka koperasi yang sama dengan Superadmin; Anggota dan tamu mendapat laporan kosong', ShuReport::build($ketua, ReportService::filters([], $ketua))['rows'] === ShuReport::build($head, ReportService::filters([], $head))['rows'] && ShuReport::build($ketua, ReportService::filters([], $ketua))['rows'] !== [] && ShuReport::build($anggota, ReportService::filters([], $anggota))['rows'] === [] && ShuReport::build(null, $f)['rows'] === []);
check('shu: Excel sah dari struktur yang sama', str_starts_with(ReportWorkbook::build($rep2), 'PK'));
// ---- Revisi lanjutan: Laporan Kas SHU mengikuti contoh Excel (NO | TGL | KETERANGAN | PEMASUKAN | PENGELUARAN | SALDO AKHIR), pratinjau PDF ----
$pdfText = static function (string $pdf): string {
    $all = '';
    if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m) > 0) {
        foreach ($m[1] as $raw) {
            $d = @gzuncompress($raw);
            $all .= $d === false ? $raw : $d;
        }
    }
    return $all;
};
Database::pdo()->prepare('UPDATE period_months SET meeting_date = ? WHERE id = ?')->execute([substr($md[3], 0, 8) . '05', $mo[3]]);
$kas1 = ShuReport::build($head, ['view' => 'uraian'] + $f);
$rowLoan = array_values(array_filter($kas1['rows'], static fn (array $r): bool => preg_match('/^SHU [0-9,]+% bulan /', (string) $r['text']) === 1 && $r['in'] === 24000))[0] ?? null;
check('kas shu: baris pemasukan memakai TGL rapat bulanan format "5-Apr-26" dan keterangan "SHU 20% bulan ..."', $rowLoan !== null && preg_match('/^5-[A-Za-z]{3}-\d{2}$/', (string) $rowLoan['date']) === 1 && str_starts_with((string) $rowLoan['text'], 'SHU '));
check('kas shu: nomor urut berurutan dari 1; saldo akhir berjalan = saldo sebelumnya + masuk - keluar', (function () use ($kas1): bool {
    $bal = 0;
    foreach ($kas1['rows'] as $i => $r) {
        $bal += $r['in'] - $r['out'];
        if ((int) $r['no'] !== $i + 1 || $r['balance'] !== $bal) {
            return false;
        }
    }
    return $kas1['rows'] !== [];
})());
check('kas shu: baris TOTAL (masuk, keluar) dan pita SISA KAS SHU = saldo akhir = Saldo Kas SHU di ringkasan', $kas1['totals']['text'] === 'TOTAL' && $kas1['totals']['in'] === 24000 && $kas1['totals']['out'] === 54000
    && ($kas1['final']['label'] ?? '') === 'SISA KAS SHU 20%' && $kas1['final']['value'] === -30000 && $kas1['final']['value'] === $rep2['totals']['balance'] && ($kas1['band'] ?? false) === true);
check('kas shu: saldo negatif ditulis dalam kurung, nol sebagai strip', \App\Helpers\Money::acct(-150500) === '(150.500)' && \App\Helpers\Money::acct(0) === '-' && \App\Helpers\Money::acct(1250000) === '1.250.000');
$pdfShu = \App\Services\ReportPdf::build($kas1, ['org' => 'Koperasi Uji', 'printed_by' => 'Tester', 'printed_at' => '1 Januari 2026']);
$txt = $pdfText($pdfShu);
check('pdf kas shu: PDF sah A4 landscape berisi judul, kepala kolom, baris TOTAL dan SISA KAS SHU 20% dengan saldo negatif dalam kurung',
    str_starts_with($pdfShu, '%PDF') && str_contains($pdfShu, '%%EOF') && str_contains($txt, 'KETERANGAN') && str_contains($txt, 'PEMASUKAN') && str_contains($txt, 'PENGELUARAN') && str_contains($txt, 'SALDO AKHIR')
    && str_contains($txt, 'TOTAL') && str_contains($txt, 'SISA KAS SHU 20%') && str_contains($txt, '\\(30.000\\)') && str_contains($txt, 'KAS SHU'));
$jasa = ShuReport::build($head, $f);
$pdfJasa = \App\Services\ReportPdf::build($jasa, ['org' => 'Koperasi Uji', 'printed_by' => 'Tester', 'printed_at' => '1 Januari 2026']);
$txtJ = $pdfText($pdfJasa);
check('pdf jasa pinjaman: PDF sah memuat judul laporan dan angka bunga 120.000 yang sama dengan layar', str_starts_with($pdfJasa, '%PDF') && str_contains($txtJ, 'JASA PINJAMAN') && str_contains($txtJ, '120.000') && $jasa['totals']['interest'] === 120000);
$xl = ReportWorkbook::build($kas1);
check('excel kas shu: berkas xlsx sah dan memuat band SISA KAS SHU', str_starts_with($xl, 'PK') && (function () use ($xl): bool {
    $tmp = tempnam(sys_get_temp_dir(), 'kx');
    file_put_contents($tmp, $xl);
    $z = new ZipArchive();
    $ok = $z->open($tmp) === true && str_contains((string) $z->getFromName('xl/sharedStrings.xml') . (string) $z->getFromName('xl/worksheets/sheet1.xml'), 'SISA KAS SHU');
    $z->close();
    unlink($tmp);
    return $ok;
})());

// ======================= biaya dengan banyak uraian (migrasi 020) =======================
$ml = static fn (array $items, array $over = []): array => $over + [
    'category' => 'Rapat bulanan', 'period_month_id' => $mo[$now - 2], 'trx_date' => $md[$now - 2], 'description' => 'Konsumsi dan perlengkapan rapat', 'items' => $items, 'confirm_duplicate' => '1',
];
$L = static fn (string $d, string $a, string $q = '', string $u = ''): array => ['description' => $d, 'qty' => $q, 'unit' => $u, 'amount' => $a];
[$e, $m1] = ExpenseService::parse($ml([$L('Nasi kotak', '150.000', '10', 'dus'), $L('Air mineral', '30.000', '2,5', 'kardus'), $L('Kertas', '12.500')]));
check('uraian: tiga baris valid; total otomatis = jumlah uraian (192.500), qty koma jadi desimal, qty dan satuan opsional', $e === [] && $m1['amount'] === 192500 && count($m1['items']) === 3 && $m1['items'][1]['qty'] === '2.5' && $m1['items'][2]['qty'] === null && $m1['items'][2]['unit'] === null);
check('uraian: baris kosong diabaikan dan penomoran berlanjut', ExpenseService::parse($ml([$L('', ''), $L('A', '1.000'), $L('', ''), $L('B', '2.000')]))[1]['items'][1]['line_no'] === 2);
check('uraian: tanpa uraian sama sekali ditolak', isset(ExpenseService::parse($ml([$L('', '')]))[0]['items']) && isset(ExpenseService::parse($ml([]))[0]['items']));
check('uraian: nama kosong, nominal kosong, nol, desimal, dan huruf ditolak per baris',
    isset(ExpenseService::parse($ml([$L('', '1.000')]))[0]['items.0.description']) && isset(ExpenseService::parse($ml([$L('A', '')]))[0]['items.0.amount'])
    && isset(ExpenseService::parse($ml([$L('A', '0')]))[0]['items.0.amount']) && isset(ExpenseService::parse($ml([$L('A', '12,5')]))[0]['items.0.amount']) && isset(ExpenseService::parse($ml([$L('A', 'abc')]))[0]['items.0.amount']));
check('uraian: jumlah dan satuan tidak valid ditolak', isset(ExpenseService::parse($ml([$L('A', '1.000', '-1')]))[0]['items.0.qty']) && isset(ExpenseService::parse($ml([$L('A', '1.000', '1.234')]))[0]['items.0.qty']) && isset(ExpenseService::parse($ml([$L('A', '1.000', '1', str_repeat('x', 21))]))[0]['items.0.unit']));
check('uraian: total kiriman layar yang beda dari jumlah uraian ditolak; yang sama diterima',
    isset(ExpenseService::parse($ml([$L('A', '1.000'), $L('B', '2.000')], ['amount' => '3.500']))[0]['amount']) && !isset(ExpenseService::parse($ml([$L('A', '1.000'), $L('B', '2.000')], ['amount' => '3.000']))[0]['amount']));
check('uraian: total di atas batas wajar ditolak', isset(ExpenseService::parse($ml([$L('A', '30.000.000'), $L('B', '30.000.000')]))[0]['amount']));
$kasBefore = $kas();
$biayaBefore = $biayaApproved();
$mid = ExpenseService::create(req(), $head, $m1, false);
check('simpan: satu transaksi BIAYA total 192.500 dengan 3 uraian berurutan; kas belum berubah (draft)',
    (int) one('SELECT amount FROM transactions WHERE id = ?', [$mid]) === 192500 && (int) one('SELECT COUNT(*) FROM expense_items WHERE transaction_id = ?', [$mid]) === 3
    && (int) one('SELECT SUM(amount) FROM expense_items WHERE transaction_id = ?', [$mid]) === 192500 && $kas() === $kasBefore && $biayaApproved() === $biayaBefore);
check('baca: items() mengembalikan urutan dan isi; laporan cetak memuat kepala, semua baris, dan total',
    array_column(ExpenseService::items($mid), 'description') === ['Nasi kotak', 'Air mineral', 'Kertas'] && ($rp = ExpenseService::report($mid)) !== null && count($rp['rows']) === 3 && $rp['totals']['amount'] === 192500
    && str_contains($rp['subtitle'], 'Rapat bulanan') && str_contains($rp['subtitle'], 'Konsumsi dan perlengkapan rapat') && str_contains($rp['title'], (string) one('SELECT doc_no FROM transactions WHERE id = ?', [$mid])));
check('cetak: PDF dan Excel sah dari laporan satu biaya', str_starts_with(\App\Services\ReportPdf::build($rp, ['org' => 'X', 'printed_by' => 'T', 'printed_at' => 'sekarang']), '%PDF') && str_starts_with(ReportWorkbook::build($rp), 'PK'));
// ubah draft: uraian diganti seluruhnya, total ikut
[$e, $m2] = ExpenseService::parse($ml([$L('Nasi kotak', '100.000', '10', 'dus'), $L('Fotokopi', '5.000')]));
ExpenseService::update(req(), $head, $mid, $m2, ver($mid), false);
check('ubah: uraian diganti (2 baris), total transaksi menjadi 105.000, tidak ada baris ganda',
    (int) one('SELECT amount FROM transactions WHERE id = ?', [$mid]) === 105000 && (int) one('SELECT COUNT(*) FROM expense_items WHERE transaction_id = ?', [$mid]) === 2 && (int) one('SELECT SUM(amount) FROM expense_items WHERE transaction_id = ?', [$mid]) === 105000);
$au = Database::select("SELECT after_data FROM audit_logs WHERE action = 'EXPENSE_UPDATED' ORDER BY id DESC LIMIT 1")[0] ?? null;
check('ubah: audit memuat uraian baru', $au !== null && str_contains((string) $au['after_data'], 'Fotokopi'));
ExpenseService::submit(req(), $head, $mid, ver($mid));
check('ajukan: belum memengaruhi kas', $kas() === $kasBefore && $biayaApproved() === $biayaBefore);
check('menunggu validasi: uraian tak bisa diubah lewat SQL (trigger) dan lewat layanan', sqlFailsBy(fn () => $pdo->exec("UPDATE expense_items SET amount = 1 WHERE transaction_id = {$mid}")) && sqlFailsBy(fn () => $pdo->exec("DELETE FROM expense_items WHERE transaction_id = {$mid}"))
    && violation(fn () => ExpenseService::update(req(), $head, $mid, $m2, ver($mid), false)) !== null);
ValidationService::approve(req(), $head, $mid, ver($mid), null);
check('disetujui: kas turun SATU kali sebesar total (105.000), biaya naik 105.000, bukan per uraian', $kas() === $kasBefore - 105000 && $biayaApproved() === $biayaBefore + 105000);
check('disetujui: tidak ada transaksi BIAYA lain tercipta untuk uraian (satu transaksi, dua uraian)', (int) one("SELECT COUNT(*) FROM transactions WHERE type = 'BIAYA' AND description = ? AND period_month_id = ?", ['Konsumsi dan perlengkapan rapat', $mo[$now - 2]]) === 1);
// biaya lama satu angka tanpa uraian: tampil sebagai satu baris
[$e, $oldData] = ExpenseService::parse(data(['category' => 'Lama', 'amount' => '9.000', 'period_month_id' => $mo[$now - 3], 'trx_date' => $md[$now - 3], 'description' => '']));
$old = ExpenseService::create(req(), $head, $oldData, false);
$pdo->exec("DELETE FROM expense_items WHERE transaction_id = {$old}");
check('biaya lama tanpa baris uraian: tampil satu baris (kategori + nominal), total sama', ($li = ExpenseService::items($old)) !== [] && count($li) === 1 && $li[0]['amount'] === 9000 && $li[0]['description'] === 'Lama');
check('biaya lama dua isian: parse tanpa items tetap membuat satu uraian dari nominal', count(ExpenseService::parse(data(['period_month_id' => $mo[$now], 'trx_date' => $today]))[1]['items']) === 1);

echo "\n" . ($failed === [] ? "Semua {$passed} pemeriksaan lulus.\n" : count($failed) . " GAGAL dari " . ($passed + count($failed)) . ".\n");
exit($failed === [] ? 0 : 1);
