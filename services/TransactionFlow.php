<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;

/**
 * Bagian yang SAMA untuk semua transaksi yang dicatat Ketua Regu (simpanan, pinjaman): pemeriksaan anggota,
 * bulan, dan tanggal; penguncian + pemeriksaan pembuat dan versi; perpindahan status dengan riwayat dan audit;
 * pembatalan. Aturan khas tiap jenis ada di SavingService dan LoanService.
 *
 * Semua metode (kecuali cancel) WAJIB dipanggil di dalam transaksi database milik pemanggil.
 */
final class TransactionFlow
{
    /**
     * Boleh mencatat transaksi: Admin (ketua regu aktif) untuk regunya, atau Superadmin untuk regu mana pun.
     * @param array<string,mixed>|null $user
     */
    public static function canRecord(?array $user): bool
    {
        return $user !== null && Gate::allows($user, 'transaction.create')
            && (self::recordsForAllTeams($user) || ($user['team_id'] ?? null) !== null);
    }

    /**
     * Pencatat yang cakupan transaksinya seluruh koperasi (Superadmin) tidak dibatasi satu regu.
     * @param array<string,mixed> $user
     */
    public static function recordsForAllTeams(array $user): bool
    {
        return Gate::allows($user, 'transaction.view.all');
    }

    /**
     * Anggota harus aktif dan berada di regu pencatat (Superadmin: regu mana pun); bulan harus di periode aktif, sudah berjalan, dan
     * belum ditutup; tanggal tidak di masa depan dan tidak sebelum awal jendela bulan siklus (MonthClose::assertWindow).
     *
     * @param array<string,mixed> $data member_id, period_month_id, trx_date; opsional _existing = ['period_month_id', 'trx_date'] tersimpan (perubahan atas transaksi yang sudah diajukan)
     * @param array{id:int,roles:array<int,string>,team_id?:?int} $actor
     * @param bool $lookup hanya melihat data (mis. tagihan di formulir): jendela tanggal tidak diperiksa
     * @return array{team_id:int,member_id:int,member_no:string,member_name:string,month:string,month_id:int,period_id:int}
     */
    public static function assertRecordable(\PDO $pdo, array $actor, array $data, bool $lookup = false): array
    {
        if (!Gate::allows($actor, 'transaction.create')) {
            throw RuleViolation::field('_form', 'Akun Anda tidak berhak mencatat transaksi.');
        }
        $allTeams = self::recordsForAllTeams($actor);
        $teamId   = $actor['team_id'] ?? null;
        if ($teamId === null && !$allTeams) {
            throw RuleViolation::field('_form', 'Akun Anda belum menjadi ketua regu aktif, jadi belum bisa mencatat transaksi.');
        }

        // Kunci baris anggota: dua pencatatan serentak untuk anggota yang sama diproses berurutan,
        // sehingga pemeriksaan duplikat dan batas pinjaman tidak bisa terlewati.
        $stmt = $pdo->prepare('SELECT id, member_no, name, status, active_from FROM members WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
        $stmt->execute([(int) $data['member_id']]);
        $member = $stmt->fetch();
        if ($member === false) {
            throw RuleViolation::field('member_id', 'Anggota tidak ditemukan.');
        }
        $memberTeam = MemberService::currentTeamId($pdo, (int) $member['id']);
        if ($allTeams) {
            // Superadmin: regu transaksi mengikuti regu anggota saat ini; anggota tanpa regu belum bisa dicatat.
            if ($memberTeam === null) {
                throw RuleViolation::field('member_id', 'Anggota ini belum punya regu. Atur regunya di Data Anggota dulu.');
            }
            $teamId = $memberTeam;
        } elseif ($memberTeam !== (int) $teamId) {
            // Pesan sama untuk "anggota regu lain" dan "tidak ada": tidak membocorkan anggota regu lain.
            throw RuleViolation::field('member_id', 'Anggota ini bukan anggota regu Anda.');
        }
        if ($member['status'] !== 'AKTIF') {
            throw RuleViolation::field('member_id', 'Anggota nonaktif tidak bisa menerima transaksi baru.');
        }

        $stmt = $pdo->prepare("SELECT pm.id, pm.period_id, pm.month_date
                               FROM period_months pm JOIN periods p ON p.id = pm.period_id
                               WHERE pm.id = ? AND p.status = 'AKTIF'");
        $stmt->execute([(int) $data['period_month_id']]);
        $month = $stmt->fetch();
        if ($month === false) {
            throw RuleViolation::field('period_month_id', 'Bulan tidak ditemukan atau periodenya sudah ditutup.');
        }
        // Bulan berjalan, belum ditutup, dan tanggal di dalam jendelanya (lihat MonthClose). Perubahan atas transaksi yang sudah diajukan
        // menyertakan _existing (bulan dan tanggal tersimpan) agar bulan yang kini sudah ditutup tidak menghalangi perbaikannya.
        $existing = isset($data['_existing']) && is_array($data['_existing']) ? $data['_existing'] : null;
        $date     = (string) $data['trx_date'];
        MonthClose::assertWindow($month, $date, $existing, $lookup);
        if ((string) $month['month_date'] < (string) $member['active_from']) {
            throw RuleViolation::field('period_month_id', 'Anggota ini baru aktif sejak ' . month_label((string) $member['active_from']) . '; tidak bisa dicatat untuk bulan sebelumnya.');
        }
        if ($date > date('Y-m-d')) {
            throw RuleViolation::field('trx_date', 'Tanggal tidak boleh di masa depan.');
        }

        return [
            'team_id' => (int) $teamId, 'member_id' => (int) $member['id'], 'member_no' => (string) $member['member_no'], 'member_name' => (string) $member['name'],
            'month' => (string) $month['month_date'], 'month_id' => (int) $month['id'], 'period_id' => (int) $month['period_id'],
        ];
    }

    /**
     * Ambil dan kunci transaksi; pastikan pemanggil adalah pembuatnya dan versi data masih terbaru.
     * @param array{id:int,roles:array<int,string>} $actor
     * @return array<string,mixed>
     */
    public static function lockOwned(\PDO $pdo, array $actor, int $id, string $version, string $type): array
    {
        $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND type = ? AND deleted_at IS NULL FOR UPDATE');
        $stmt->execute([$id, $type]);
        $trx = $stmt->fetch();
        if ($trx === false) {
            throw RuleViolation::field('_form', 'Transaksi tidak ditemukan.');
        }
        if (!Gate::allows($actor, 'transaction.create') || (int) $trx['created_by'] !== (int) $actor['id']) {
            throw RuleViolation::field('_form', 'Hanya pembuat transaksi yang boleh mengubah, mengajukan, atau membatalkannya.');
        }
        if ((string) $trx['updated_at'] !== $version) {
            throw RuleViolation::field('_form', 'Transaksi ini baru saja berubah. Muat ulang halaman lalu ulangi.');
        }
        return $trx;
    }

    /** Nama kolom (kunci snapshot audit) untuk catatan riwayat saat validator mengubah transaksi. */
    public const REVISION_LABELS = [
        'member_id' => 'anggota', 'team_id' => 'regu', 'period_month_id' => 'bulan', 'kind' => 'jenis tabungan', 'amount' => 'nominal', 'principal' => 'pokok pinjaman',
        'tenor' => 'tenor', 'rate_hundredths' => 'tarif bunga', 'interest' => 'bunga', 'trx_date' => 'tanggal', 'description' => 'keterangan', 'allocations' => 'pembagian cicilan',
    ];

    /**
     * Ambil dan kunci transaksi yang MENUNGGU_VALIDASI untuk diubah VALIDATOR (bukan pembuatnya). Pembalik tidak bisa diubah:
     * isinya harus sama persis dengan transaksi asal. Versi harus yang dilihat validator di formulir.
     * @param array{id:int,roles:array<int,string>} $actor
     * @return array<string,mixed>
     */
    public static function lockPendingForRevision(\PDO $pdo, array $actor, int $id, string $version, string $type): array
    {
        $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND type = ? AND deleted_at IS NULL FOR UPDATE');
        $stmt->execute([$id, $type]);
        $trx = $stmt->fetch();
        if ($trx === false) {
            throw RuleViolation::field('_form', 'Transaksi tidak ditemukan.');
        }
        if (!Gate::allows($actor, 'transaction.validate')) {
            throw RuleViolation::field('_form', 'Hanya validator yang boleh mengubah transaksi yang sedang menunggu validasi.');
        }
        if ($trx['reverses_id'] !== null) {
            throw RuleViolation::field('_form', 'Transaksi pembalik tidak bisa diubah. Tolak lalu ajukan koreksi baru bila ada yang salah.');
        }
        if ($trx['status'] !== 'MENUNGGU_VALIDASI') {
            throw RuleViolation::field('_form', 'Hanya transaksi yang menunggu validasi yang bisa diubah di sini. Transaksi ini sudah ' . self::statusPhrase((string) $trx['status']) . '.');
        }
        if ((string) $trx['updated_at'] !== $version) {
            throw RuleViolation::field('_form', 'Transaksi ini baru saja berubah. Muat ulang halaman, periksa lagi, lalu ulangi.');
        }
        return $trx;
    }

    /**
     * Jalankan $apply (ubah rincian) pada transaksi MENUNGGU_VALIDASI dengan jalan memutar yang sah: kembali ke DRAFT, ubah dengan
     * kode DRAFT yang sama, lalu kembali ke MENUNGGU_VALIDASI, semuanya dalam transaksi database pemanggil dengan baris terkunci.
     * Trigger hanya mengizinkan MENUNGGU_VALIDASI -> DRAFT selama @revise_trx_id menandai transaksi ini; tanda dihapus selalu,
     * juga saat gagal. Waktu status (status_changed_at) tidak disentuh: transaksi tetap "diajukan" sejak waktu semula.
     *
     * $approved = true: jalan memutar yang sama untuk transaksi yang sudah DISETUJUI (Superadmin, migrasi 023): DISETUJUI -> DRAFT ->
     * ubah -> DISETUJUI, ditandai @revise_approved_id. Status, waktu status, dan riwayat validasi tidak berubah; hanya rinciannya.
     */
    public static function revising(\PDO $pdo, int $id, callable $apply, bool $approved = false): void
    {
        $var  = $approved ? '@revise_approved_id' : '@revise_trx_id';
        $from = $approved ? 'DISETUJUI' : 'MENUNGGU_VALIDASI';
        $pdo->prepare("SET {$var} = ?")->execute([$id]);
        try {
            $down = $pdo->prepare("UPDATE transactions SET status = 'DRAFT' WHERE id = ? AND status = ?");
            $down->execute([$id, $from]);
            if ($down->rowCount() !== 1) {
                throw RuleViolation::field('_form', 'Status transaksi berubah saat diproses. Muat ulang halaman lalu ulangi.');
            }
            $apply();
            $up = $pdo->prepare("UPDATE transactions SET status = ? WHERE id = ? AND status = 'DRAFT'");
            $up->execute([$from, $id]);
            if ($up->rowCount() !== 1) {
                throw RuleViolation::field('_form', 'Status transaksi tidak bisa dikembalikan. Perubahan dibatalkan.');
            }
        } finally {
            $pdo->exec("SET {$var} = NULL");
        }
    }

    /**
     * Ambil dan kunci transaksi yang sudah DISETUJUI untuk diubah SUPERADMIN. Pembalik tidak bisa diubah; transaksi yang sudah dibalik
     * (atau sedang dikoreksi) tidak bisa diubah; periodenya harus masih aktif; versi harus yang dilihat pengguna di formulir.
     * @param array{id:int,roles:array<int,string>} $actor
     * @return array<string,mixed>
     */
    public static function lockApprovedForRevision(\PDO $pdo, array $actor, int $id, string $version, string $type): array
    {
        if (!Gate::allows($actor, 'transaction.revise_approved')) {
            throw RuleViolation::field('_form', 'Hanya Superadmin yang boleh mengubah transaksi yang sudah divalidasi.');
        }
        $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND type = ? AND deleted_at IS NULL FOR UPDATE');
        $stmt->execute([$id, $type]);
        $trx = $stmt->fetch();
        if ($trx === false) {
            throw RuleViolation::field('_form', 'Transaksi tidak ditemukan.');
        }
        if ($trx['reverses_id'] !== null) {
            throw RuleViolation::field('_form', 'Transaksi pembalik tidak bisa diubah. Hapus atau ajukan koreksi baru bila ada yang salah.');
        }
        if ($trx['status'] !== 'DISETUJUI') {
            throw RuleViolation::field('_form', 'Hanya transaksi yang sudah disetujui yang bisa diubah dari sini. Transaksi ini ' . self::statusPhrase((string) $trx['status']) . '.');
        }
        if ((string) $trx['updated_at'] !== $version) {
            throw RuleViolation::field('_form', 'Transaksi ini baru saja berubah. Muat ulang halaman, periksa lagi, lalu ulangi.');
        }
        $stmt = $pdo->prepare('SELECT p.status, p.name FROM period_months pm JOIN periods p ON p.id = pm.period_id WHERE pm.id = ?');
        $stmt->execute([(int) $trx['period_month_id']]);
        $period = $stmt->fetch();
        if ($period === false || $period['status'] !== 'AKTIF') {
            throw RuleViolation::field('_form', 'Transaksi ini berada di periode yang sudah ditutup (' . ($period['name'] ?? '-') . '), jadi tidak bisa diubah.');
        }
        $stmt = $pdo->prepare("SELECT doc_no, status FROM transactions WHERE reverses_id = ? AND deleted_at IS NULL AND status IN ('MENUNGGU_VALIDASI','DISETUJUI') LIMIT 1");
        $stmt->execute([$id]);
        $rev = $stmt->fetch();
        if ($rev !== false) {
            throw RuleViolation::field('_form', 'Transaksi ini ' . ($rev['status'] === 'DISETUJUI' ? 'sudah dibalik oleh ' : 'sedang dikoreksi oleh ') . $rev['doc_no'] . ', jadi tidak bisa diubah.');
        }
        return $trx;
    }

    /**
     * Jejak perubahan oleh validator: satu baris riwayat status (MENUNGGU_VALIDASI tetap MENUNGGU_VALIDASI) dengan daftar yang
     * diubah, di samping catatan audit isi sebelum/sesudah yang ditulis layanan.
     * @param array{id:int} $actor @param array<int,string> $changed kunci snapshot yang berubah
     */
    public static function recordRevision(\PDO $pdo, array $actor, int $id, array $changed): void
    {
        $labels = array_values(array_unique(array_map(static fn (string $k): string => self::REVISION_LABELS[$k] ?? $k, $changed)));
        $pdo->prepare("INSERT INTO transaction_validations (transaction_id, from_status, to_status, actor_user_id, note) VALUES (?, 'MENUNGGU_VALIDASI', 'MENUNGGU_VALIDASI', ?, ?)")
            ->execute([$id, $actor['id'], mb_substr('Diubah oleh validator: ' . implode(', ', $labels), 0, 255)]);
    }

    /**
     * Pindahkan status + catat riwayat validasi + audit. Trigger database menolak lompatan status yang tidak sah.
     * @param array{id:int|string,doc_no:string,status:string} $trx
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     */
    public static function move(\PDO $pdo, Request $request, array $actor, array $trx, string $to, ?string $note, string $auditAction): void
    {
        $id = (int) $trx['id'];
        $pdo->prepare('UPDATE transactions SET status = ?, status_changed_at = NOW() WHERE id = ? AND status = ?')->execute([$to, $id, $trx['status']]);
        $pdo->prepare('INSERT INTO transaction_validations (transaction_id, from_status, to_status, actor_user_id, note) VALUES (?,?,?,?,?)')
            ->execute([$id, $trx['status'], $to, $actor['id'], $note]);
        $validationId = (int) $pdo->lastInsertId();
        AuditLog::record($request, $actor, $auditAction, 'transaction', $id, (string) $trx['doc_no'],
            ['status' => $trx['status']], ['status' => $to] + ($note === null ? [] : ['note' => $note]), $pdo);
        // Catatan Pinjaman & Simpanan dan notifikasi anggota ikut dalam transaksi database yang sama.
        NoteService::sync($pdo, $id);
        NotificationService::onStatusChange($pdo, $id, (string) $trx['status'], $to, $validationId, $note);
    }

    /**
     * Batalkan draft atau transaksi yang menunggu validasi, dengan alasan. Yang sudah disetujui tidak bisa
     * dibatalkan di sini (koreksinya lewat transaksi pembalik).
     * @param array{id:int,username:string,roles:array<int,string>} $actor
     */
    public static function cancel(Request $request, array $actor, int $id, string $reason, string $version, string $type, string $auditAction): void
    {
        $reason = clean_text($reason);
        if ($reason === '') {
            throw RuleViolation::field('note', 'Alasan pembatalan wajib diisi.');
        }
        if (mb_strlen($reason) > 200) {
            throw RuleViolation::field('note', 'Alasan pembatalan maksimal 200 karakter.');
        }
        Database::transaction(static function (\PDO $pdo) use ($request, $actor, $id, $reason, $version, $type, $auditAction): void {
            $trx = self::lockOwned($pdo, $actor, $id, $version, $type);
            if (!in_array($trx['status'], ['DRAFT', 'MENUNGGU_VALIDASI'], true)) {
                throw RuleViolation::field('_form', 'Transaksi ini sudah ' . self::statusPhrase((string) $trx['status']) . ', tidak bisa dibatalkan.');
            }
            self::move($pdo, $request, $actor, $trx, 'DIBATALKAN', $reason, $auditAction);
        });
    }

    public static function statusPhrase(string $status): string
    {
        return match ($status) {
            'MENUNGGU_VALIDASI' => 'diajukan ke validasi',
            'DISETUJUI'         => 'disetujui',
            'DITOLAK'           => 'ditolak',
            'DIBATALKAN'        => 'dibatalkan',
            default             => 'berstatus ' . strtolower($status),
        };
    }
}
