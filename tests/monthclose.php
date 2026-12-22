<?php
declare(strict_types=1);

/**
 * Tes tutup bulan setoran (migrasi 026): jendela tanggal tiap bulan, bulan yang sudah ditutup tidak bisa dicatat Ketua Regu,
 * bulan berikutnya otomatis dibuka, perbaikan transaksi yang sudah diajukan tetap bisa, pembatalan penutupan, saldo pemilih anggota.
 * MENGOSONGKAN database uji; tidak menyentuh data sungguhan.
 *   C:\xampp\php\php.exe tests\monthclose.php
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
use App\Services\MemberLookup;
use App\Services\Migrator;
use App\Services\MonthClose;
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
    return new Request('POST', '/x', [], [], ['REMOTE_ADDR' => '10.1.1.1', 'HTTP_USER_AGENT' => 'tes-tutup-bulan']);
}
/** Jalankan aksi yang HARUS melanggar aturan; kembalikan galat per field atau null bila tidak melanggar. */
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
function ver(int $id): string
{
    return (string) one('SELECT updated_at FROM transactions WHERE id = ?', [$id]);
}
function audits(string $action): int
{
    return (int) one('SELECT COUNT(*) FROM audit_logs WHERE action = ?', [$action]);
}
function addDays(string $date, int $n): string
{
    return date('Y-m-d', strtotime($date . ($n >= 0 ? ' +' : ' ') . $n . ' days'));
}
function monthId(string $monthDate): int
{
    return (int) one('SELECT id FROM period_months WHERE month_date = ?', [$monthDate]);
}

// ---------------- fixture: bulan relatif terhadap hari ini agar tes tidak lapuk ----------------
$today = date('Y-m-d');
$m0 = date('Y-m-01');
$m1 = date('Y-m-01', strtotime('-1 month', strtotime($m0)));
$m2 = date('Y-m-01', strtotime('-2 month', strtotime($m0)));
$mN = date('Y-m-01', strtotime('+1 month', strtotime($m0)));   // bulan setelah bulan berjalan (belum ada di periode mana pun)
// Periode uji hanya sampai bulan berjalan supaya bulan berikutnya belum ada (diuji dibuat otomatis); tanggal akhirnya pas di akhir bulan ini.
$endM0 = date('Y-m-t', strtotime($m0));
$pdo->exec("INSERT INTO periods (name, start_date, end_date, status) VALUES ('Uji', '{$m2}', '{$endM0}', 'AKTIF')");
$pdo->exec("INSERT INTO period_months (period_id, month_date) VALUES (1,'{$m2}'),(1,'{$m1}'),(1,'{$m0}')");
[$mo2, $mo1, $mo0] = array_map('intval', $pdo->query('SELECT id FROM period_months ORDER BY month_date')->fetchAll(PDO::FETCH_COLUMN));

foreach ([1 => 'Ketua Alfa', 2 => 'Anggota Alfa', 3 => 'Anggota Dua'] as $n => $name) {
    $pdo->prepare('INSERT INTO members (member_no, name, active_from, status) VALUES (?, ?, ?, ?)')->execute([sprintf('AGT-%03d', $n), $name, $m2, 'AKTIF']);
}
$pdo->exec("INSERT INTO team_leaders (name, leader_member_id) VALUES ('Regu Alfa', 1)");
$pdo->exec("INSERT INTO member_team_assignments (member_id, team_id, valid_from) VALUES (1,1,'{$m2}'),(2,1,'{$m2}'),(3,1,'{$m2}')");

$ids = [];
foreach ([['ketua.alfa', ['KETUA_REGU'], 'AGT-001'], ['kepala', ['HEAD'], null], ['periksa', ['HEAD'], null]] as [$u, $roles, $no]) {
    $ids[$u] = UserService::create($u, ucfirst($u), $roles, $no, 'Contoh-Uji-2026')['id'];
}
$alfa = User::findActive($ids['ketua.alfa']);
$head = User::findActive($ids['kepala']);
$validator = User::findActive($ids['periksa']);

function form(array $over = []): array
{
    global $mo0, $today;
    return $over + ['member_id' => 2, 'period_month_id' => $mo0, 'kind' => 'WAJIB', 'amount' => '50.000', 'trx_date' => $today, 'description' => ''];
}
function make(array $actor, array $over = [], bool $submit = false): int
{
    [$errors, $data] = SavingService::parse(form($over));
    if ($errors !== []) {
        throw new RuntimeException('fixture tidak sah: ' . json_encode($errors));
    }
    return SavingService::create(req(), $actor, $data, $submit);
}
function approve(int $id): void
{
    global $head;
    ValidationService::approve(req(), $head, $id, ver($id), null);
}

// ======================= sebelum ada penutupan: aturan lama berlaku apa adanya =======================
check('awal: belum ada bulan yang ditutup', MonthClose::last() === null && MonthClose::closedThrough() === null && !MonthClose::isClosed($m1));
check('awal: bulan berjalan = bulan kalender', MonthClose::horizon() === $m0);
check('awal: jendela bulan = tanggal 1 bulan itu; saldo sampai akhir bulan lalu', MonthClose::windowStart($m0) === $m0 && MonthClose::cutoffBefore($m0) === addDays($m0, -1));
check('awal: bulan terbuka = semua bulan periode aktif sampai bulan ini, terbaru dulu', array_map(fn ($r) => $r['month_date'], MonthClose::openMonths()) === [$m0, $m1, $m2]
    && array_map(fn ($r) => $r['month_date'], Transaction::openMonths()) === [$m0, $m1, $m2]);
check('awal: catatan siklus kosong', MonthClose::note() === '');
check('awal: tambah cepat bulan berikutnya ditolak, pesan menunjuk Tutup bulan', str_contains(violation(fn () => PeriodService::quickMonth(req(), $head, date('Y-m', strtotime($mN))))['name'] ?? '', 'ditutup'));
check('awal: tanggal sebelum awal bulan tetap ditolak', isset(violation(fn () => make($alfa, ['period_month_id' => $mo1, 'trx_date' => addDays($m1, -1)]))['trx_date']));

// draft dan transaksi menunggu di bulan lalu, dibuat SEBELUM penutupan (untuk diuji setelahnya)
$draftM1   = make($alfa, ['period_month_id' => $mo1, 'trx_date' => addDays($m1, 3), 'amount' => '11.000']);
$pendingM1 = make($alfa, ['period_month_id' => $mo1, 'trx_date' => addDays($m1, 4), 'amount' => '12.000', 'member_id' => 3], true);
$approvedM1 = make($alfa, ['period_month_id' => $mo1, 'trx_date' => addDays($m1, 2), 'amount' => '13.000'], true);
approve($approvedM1);
$pendingOld = make($alfa, ['period_month_id' => $mo1, 'trx_date' => addDays($m1, 6), 'amount' => '14.000', 'member_id' => 3], true);   // menunggu validasi; akan diperbaiki sesudah bulannya ditutup

// ======================= aturan penutupan =======================
check('tutup: Ketua Regu tidak berhak', isset(violation(fn () => MonthClose::close(req(), $alfa, $mo1, addDays($m1, 14)))['_form']));
check('tutup: tanggal ngawur ditolak', isset(violation(fn () => MonthClose::close(req(), $head, $mo1, 'kemarin'))['closed_on']) && isset(violation(fn () => MonthClose::close(req(), $head, $mo1, '2026-02-30'))['closed_on']));
check('tutup: tanggal sebelum awal bulan ditolak', isset(violation(fn () => MonthClose::close(req(), $head, $mo1, addDays($m1, -1)))['closed_on']));
check('tutup: tanggal di masa depan ditolak', isset(violation(fn () => MonthClose::close(req(), $head, $mo0, addDays($today, 1)))['closed_on']));
check('tutup: bulan yang belum berjalan tidak bisa ditutup (tidak ada)', isset(violation(fn () => MonthClose::close(req(), $head, 999999, $today))['month']));
check('tutup: semua penolakan tidak mengubah apa pun', MonthClose::last() === null && audits('MONTH_CLOSED') === 0);

// ======================= tutup bulan lalu pada tanggal 15 =======================
$close15 = addDays($m1, 14);
$r = MonthClose::close(req(), $head, $mo1, $close15);
check('tutup: hasil memuat bulan, tanggal, dan bulan berikutnya', $r['month'] === $m1 && $r['closed_on'] === $close15 && $r['next_month'] === $m0 && $r['next_created'] === false);
check('tutup: menghitung draft yang belum diajukan dan transaksi bertanggal sesudah tanggal tutup', $r['drafts'] === 1 && $r['later'] === 0);
check('tutup: tercatat di audit dengan nilai sebelum/sesudah', audits('MONTH_CLOSED') === 1
    && json_decode((string) one("SELECT after_data FROM audit_logs WHERE action = 'MONTH_CLOSED'"), true)['closed_on'] === $close15);
check('tutup: pengguna dan waktu tersimpan', (int) one('SELECT closed_by FROM period_months WHERE id = ?', [$mo1]) === $head['id'] && one('SELECT closed_at FROM period_months WHERE id = ?', [$mo1]) !== null);
check('tutup: bulan itu dan bulan sebelumnya tertutup; bulan berjalan tetap terbuka', MonthClose::isClosed($m1) && MonthClose::isClosed($m2) && !MonthClose::isClosed($m0)
    && MonthClose::closedThrough() === $m1 && MonthClose::windowEnd($m1) === $close15 && MonthClose::windowEnd($m2) === null);
check('tutup: bulan terbuka tinggal bulan berjalan', array_map(fn ($x) => $x['month_date'], Transaction::openMonths()) === [$m0]);
check('tutup: jendela bulan berjalan mulai sehari setelah tanggal tutup', MonthClose::windowStart($m0) === addDays($close15, 1));
check('tutup: saldo pemilih anggota sampai tanggal tutup', MonthClose::cutoffBefore($m0) === $close15);
check('tutup: catatan siklus menyebut bulan tertutup dan awal jendela', str_contains(MonthClose::note(), 'sudah ditutup') && str_contains(MonthClose::note(), MonthClose::dayLabel($close15)) && str_contains(MonthClose::note(), MonthClose::dayLabel(addDays($close15, 1))));
check('tutup: menutup ulang bulan yang sama ditolak', isset(violation(fn () => MonthClose::close(req(), $head, $mo1, $close15))['month']) && isset(violation(fn () => MonthClose::close(req(), $head, $mo2, addDays($m2, 3)))['month']));
check('tutup: tanggal tutup bulan berjalan tidak boleh sebelum awal jendelanya', isset(violation(fn () => MonthClose::close(req(), $head, $mo0, $close15))['closed_on']));

// ======================= pencatatan sesudah penutupan =======================
$e = violation(fn () => make($alfa, ['period_month_id' => $mo1, 'trx_date' => addDays($m1, 5)]));
check('catat: bulan yang sudah ditutup ditolak dengan alasan dan arahan', str_contains($e['period_month_id'] ?? '', 'sudah ditutup') && str_contains($e['period_month_id'] ?? '', month_label($m0)));
check('catat: bulan yang lebih lama (ikut tertutup) juga ditolak', str_contains(violation(fn () => make($alfa, ['period_month_id' => $mo2, 'trx_date' => addDays($m2, 5)]))['period_month_id'] ?? '', 'sudah ditutup'));
check('catat: Superadmin pun tidak mencatat ke bulan tertutup', isset(violation(fn () => make($head, ['period_month_id' => $mo1, 'trx_date' => addDays($m1, 5)]))['period_month_id']));
check('catat: tanggal bulan berjalan sebelum jendelanya mulai ditolak', str_contains(violation(fn () => make($alfa, ['period_month_id' => $mo0, 'trx_date' => $close15]))['trx_date'] ?? '', 'dimulai'));
$inWindow = make($alfa, ['period_month_id' => $mo0, 'trx_date' => addDays($close15, 1), 'amount' => '21.000'], true);
check('catat: tanggal tepat di hari pertama jendela (sehari setelah tutup) diterima, bulan = bulan berjalan', trx($inWindow)['trx_date'] === addDays($close15, 1) && (int) trx($inWindow)['period_month_id'] === $mo0);
$todayRec = make($alfa, ['period_month_id' => $mo0, 'trx_date' => $today, 'amount' => '22.000', 'member_id' => 3]);
check('catat: tanggal hari ini di bulan berjalan diterima', (int) trx($todayRec)['period_month_id'] === $mo0);
check('catat: tanggal di masa depan tetap ditolak', isset(violation(fn () => make($alfa, ['period_month_id' => $mo0, 'trx_date' => addDays($today, 1)]))['trx_date']));

// draft lama di bulan tertutup
check('draft: tidak bisa diajukan setelah bulannya ditutup', str_contains(violation(fn () => SavingService::submit(req(), $alfa, $draftM1, ver($draftM1)))['period_month_id'] ?? '', 'sudah ditutup') && trx($draftM1)['status'] === 'DRAFT');
[$errs, $dd] = SavingService::parse(form(['period_month_id' => $mo0, 'trx_date' => addDays($close15, 2), 'amount' => '11.000']));
SavingService::update(req(), $alfa, $draftM1, $dd, ver($draftM1), true);
check('draft: dipindah ke bulan berjalan lalu diajukan berhasil', (int) trx($draftM1)['period_month_id'] === $mo0 && trx($draftM1)['status'] === 'MENUNGGU_VALIDASI');

// transaksi yang sudah diajukan di bulan tertutup
ValidationService::approve(req(), $head, $pendingM1, ver($pendingM1), null);
check('validasi: transaksi yang diajukan sebelum penutupan tetap bisa disetujui', trx($pendingM1)['status'] === 'DISETUJUI');

[$errs, $rv] =SavingService::parse(form(['period_month_id' => $mo1, 'trx_date' => addDays($m1, 6), 'amount' => '15.000', 'member_id' => 3]));
check('revisi: validator memperbaiki nominal transaksi menunggu di bulan tertutup (bulan dan tanggal sama) berhasil', SavingService::revise(req(), $validator, $pendingOld, $rv, ver($pendingOld)) === true && (int) trx($pendingOld)['amount'] === 15000);
[$errs, $rv2] = SavingService::parse(form(['period_month_id' => $mo2, 'trx_date' => addDays($m2, 6), 'amount' => '15.000', 'member_id' => 3]));
check('revisi: memindahkan ke bulan tertutup lain tetap ditolak', isset(violation(fn () => SavingService::revise(req(), $validator, $pendingOld, $rv2, ver($pendingOld)))['period_month_id']));
[$errs, $rv3] = SavingService::parse(form(['period_month_id' => $mo0, 'trx_date' => addDays($close15, 4), 'amount' => '15.000', 'member_id' => 3]));
check('revisi: memindahkan ke bulan terbuka berhasil', SavingService::revise(req(), $validator, $pendingOld, $rv3, ver($pendingOld)) === true && (int) trx($pendingOld)['period_month_id'] === $mo0);

// ======================= saldo pemilih anggota, tambah cepat, laporan =======================
approve($inWindow);   // bertanggal setelah tanggal tutup, tetapi setoran bulan berjalan
$bal = MemberLookup::balanceBeforeMonth(2, $mo0);
check('saldo: akhir bulan lalu dihitung sampai tanggal tutup, tidak ikut setoran jendela baru', $bal !== null && $bal['balance'] === 13000 && str_contains($bal['text'], month_label($close15)));
$bal1 = MemberLookup::balanceBeforeMonth(2, $mo1);
check('saldo: untuk bulan yang sudah ditutup memakai jendelanya sendiri (akhir bulan sebelumnya)', $bal1 !== null && $bal1['balance'] === 0);
check('tambah cepat: bulan yang sudah ditutup ditolak', str_contains(violation(fn () => PeriodService::quickMonth(req(), $head, date('Y-m', strtotime($m1))))['name'] ?? '', 'sudah ditutup'));
check('tambah cepat: bulan berikutnya belum bisa selama bulan berjalan belum ditutup', str_contains(violation(fn () => PeriodService::quickMonth(req(), $head, date('Y-m', strtotime($mN))))['name'] ?? '', 'belum berjalan'));
check('biaya: bulan yang ditutup tidak mempersempit pilihan biaya (Bendahara/Superadmin)', array_map(fn ($x) => $x['month_date'], Transaction::recordableMonths()) === [$m0, $m1, $m2]);

// ======================= tutup bulan berjalan: bulan berikutnya otomatis dibuat =======================
$r2 = MonthClose::close(req(), $head, $mo0, $today);
check('tutup berjalan: periode bulan berikutnya dibuat otomatis (12 bulan)', $r2['next_created'] === true && $r2['next_month'] === $mN
    && (int) one('SELECT COUNT(*) FROM period_months pm JOIN periods p ON p.id = pm.period_id WHERE p.id = 2') === 12
    && one('SELECT MIN(month_date) FROM period_months WHERE period_id = 2') === $mN && audits('PERIOD_CREATED') === 1);
check('tutup berjalan: bulan berjalan menjadi bulan berikutnya, hanya itu yang terbuka', MonthClose::horizon() === $mN && array_map(fn ($x) => $x['month_date'], Transaction::openMonths()) === [$mN]);
check('tutup berjalan: jendela bulan baru mulai besok; mencatat hari ini ditolak pada kolom tanggal', MonthClose::windowStart($mN) === addDays($today, 1)
    && isset(violation(fn () => make($alfa, ['period_month_id' => monthId($mN), 'trx_date' => $today]))['trx_date']));
$farMonth = (int) one('SELECT id FROM period_months WHERE month_date = ?', [date('Y-m-01', strtotime('+2 month', strtotime($m0)))]);
check('tutup berjalan: bulan yang belum berjalan tidak bisa ditutup', str_contains(violation(fn () => MonthClose::close(req(), $head, $farMonth, $today))['month'] ?? '', 'belum berjalan'));
check('tutup berjalan: bulan berjalan lama ikut tertutup untuk Ketua Regu', isset(violation(fn () => make($alfa, ['period_month_id' => $mo0, 'trx_date' => $today]))['period_month_id']));
check('tutup berjalan: laporan ikut menampilkan bulan yang baru dibuka', in_array($mN, array_column(ReportService::months(2), 'month'), true));
check('tutup berjalan: tambah cepat bulan baru kini mengembalikan bulan yang ada, tanpa membuat periode baru', (function () use ($head, $mN) {
    $q = PeriodService::quickMonth(req(), $head, date('Y-m', strtotime($mN)));
    return $q['created'] === false && (int) $q['id'] === monthId($mN);
})());

// ======================= batalkan penutupan =======================
$re = MonthClose::reopen(req(), $head);
check('batal: yang dibatalkan hanya penutupan terakhir, bulan itu terbuka lagi, periode otomatis tetap ada', $re['month'] === $m0 && MonthClose::closedThrough() === $m1
    && MonthClose::horizon() === $m0 && array_map(fn ($x) => $x['month_date'], Transaction::openMonths()) === [$m0] && audits('MONTH_REOPENED') === 1 && (int) one('SELECT COUNT(*) FROM periods') === 2);
check('batal: Ketua Regu tidak berhak', isset(violation(fn () => MonthClose::reopen(req(), $alfa))['_form']));
// m0 punya transaksi -> penutupan m1 tidak bisa dibatalkan
$blocked = violation(fn () => MonthClose::reopen(req(), $head));
check('batal: ditolak bila bulan berikutnya sudah punya transaksi (menyebut jumlahnya)', isset($blocked['_form']) && str_contains($blocked['_form'], 'transaksi') && MonthClose::closedThrough() === $m1);
check('batal: ringkasan halaman menandai penghalang pembatalan', (MonthClose::overview()['reopen_blocked_by'] ?? 0) >= 1);

// ======================= ringkasan halaman =======================
$ov = MonthClose::overview();
check('ringkasan: bulan terakhir ditutup, bulan berjalan, awal jendela, nama penutup', $ov['last']['month_date'] === $m1 && (string) $ov['current']['month_date'] === $m0
    && $ov['start'] === addDays($close15, 1) && $ov['last']['closed_by_name'] === one('SELECT name FROM users WHERE id = ?', [$head['id']]));
check('ringkasan: hanya bulan terbuka yang ditawarkan untuk ditutup', array_map(fn ($x) => $x['month_date'], $ov['open']) === [$m0]);

echo "\n{$passed} lulus, " . count($failed) . " gagal\n";
exit($failed === [] ? 0 : 1);
