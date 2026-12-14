<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Transaction;

/**
 * Notifikasi dalam aplikasi untuk anggota: dibuat TEPAT SATU kali setiap transaksinya selesai divalidasi (disetujui atau ditolak),
 * hanya untuk anggota pemilik transaksi (kunci member_id), dan dibuat di dalam transaksi database validasinya sendiri.
 * Kunci unik validation_id mencegah ganda walau kode dijalankan ulang. Tidak ada integrasi luar (WhatsApp, email, dsb).
 */
final class NotificationService
{
    public const PER_PAGE = 20;

    /** Dipanggil TransactionFlow::move. Hanya perpindahan MENUNGGU_VALIDASI → DISETUJUI/DITOLAK yang menghasilkan notifikasi. */
    public static function onStatusChange(\PDO $pdo, int $transactionId, string $from, string $to, int $validationId, ?string $note): void
    {
        if ($from !== 'MENUNGGU_VALIDASI' || !in_array($to, ['DISETUJUI', 'DITOLAK'], true) || $validationId <= 0) {
            return;
        }
        $stmt = $pdo->prepare('SELECT id, type, doc_no, member_id, amount, trx_date, reverses_id FROM transactions WHERE id = ?');
        $stmt->execute([$transactionId]);
        $t = $stmt->fetch();
        if ($t === false || $t['member_id'] === null || !in_array($t['type'], NoteService::TYPES, true)) {
            return;
        }
        $pdo->prepare(
            'INSERT IGNORE INTO notifications (member_id, transaction_id, validation_id, kind, trx_type, doc_no, amount, is_reversal, trx_date, note)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $t['member_id'], $t['id'], $validationId, $to, $t['type'], $t['doc_no'], $t['amount'],
            $t['reverses_id'] === null ? 0 : 1, $t['trx_date'], $to === 'DITOLAK' ? ($note === null ? null : mb_substr($note, 0, 255)) : null,
        ]);
    }

    /** Pemilik notifikasi: anggota yang terhubung ke akun. @param array<string,mixed>|null $user */
    private static function memberOf(?array $user): ?int
    {
        return $user !== null && ($user['member_id'] ?? null) !== null ? (int) $user['member_id'] : null;
    }

    /** @param array<string,mixed>|null $user */
    public static function unreadCount(?array $user): int
    {
        $member = self::memberOf($user);
        if ($member === null) {
            return 0;
        }
        return (int) Database::select('SELECT COUNT(*) AS n FROM notifications WHERE member_id = ? AND read_at IS NULL', [$member])[0]['n'];
    }

    /**
     * Notifikasi terbaru milik pengguna ini (tidak pernah milik anggota lain).
     * @param array<string,mixed>|null $user
     * @return array{rows:array<int,array<string,mixed>>,pager:array<string,int>,unread:int}
     */
    public static function listFor(?array $user, int $page, bool $unreadOnly = false): array
    {
        $member = self::memberOf($user);
        if ($member === null) {
            return ['rows' => [], 'pager' => Pagination::make(0, 1, self::PER_PAGE), 'unread' => 0];
        }
        $where = 'n.member_id = ?' . ($unreadOnly ? ' AND n.read_at IS NULL' : '');
        $total = (int) Database::select("SELECT COUNT(*) AS n FROM notifications n WHERE {$where}", [$member])[0]['n'];
        $pager = Pagination::make($total, $page, self::PER_PAGE);
        $rows  = Database::select(
            "SELECT n.id, n.transaction_id, n.kind, n.trx_type, n.doc_no, n.amount, n.is_reversal, n.trx_date, n.note, n.read_at, n.created_at,
                    (t.id IS NOT NULL AND t.deleted_at IS NULL) AS linkable
             FROM notifications n LEFT JOIN transactions t ON t.id = n.transaction_id
             WHERE {$where} ORDER BY n.id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}",
            [$member]
        );
        return ['rows' => $rows, 'pager' => $pager, 'unread' => self::unreadCount($user)];
    }

    /** Beberapa terbaru untuk menu lonceng. @param array<string,mixed>|null $user @return array<int,array<string,mixed>> */
    public static function recent(?array $user, int $limit = 6): array
    {
        $member = self::memberOf($user);
        if ($member === null) {
            return [];
        }
        $limit = max(1, min(20, $limit));
        return Database::select(
            "SELECT n.id, n.transaction_id, n.kind, n.trx_type, n.doc_no, n.amount, n.is_reversal, n.note, n.read_at, n.created_at,
                    (t.id IS NOT NULL AND t.deleted_at IS NULL) AS linkable
             FROM notifications n LEFT JOIN transactions t ON t.id = n.transaction_id
             WHERE n.member_id = ? ORDER BY n.id DESC LIMIT {$limit}",
            [$member]
        );
    }

    /** Tandai satu notifikasi (milik pengguna ini saja) sudah dibaca. Mengembalikan true bila ada yang berubah. @param array<string,mixed>|null $user */
    public static function markRead(?array $user, int $id): bool
    {
        $member = self::memberOf($user);
        if ($member === null) {
            return false;
        }
        return Database::execute('UPDATE notifications SET read_at = NOW() WHERE id = ? AND member_id = ? AND read_at IS NULL', [$id, $member]) > 0;
    }

    /** @param array<string,mixed>|null $user */
    public static function markAllRead(?array $user): int
    {
        $member = self::memberOf($user);
        return $member === null ? 0 : Database::execute('UPDATE notifications SET read_at = NOW() WHERE member_id = ? AND read_at IS NULL', [$member]);
    }

    /**
     * Angka di lonceng atas (semua peran): notifikasi belum dibaca milik anggota yang tertaut, ditambah (khusus Superadmin)
     * pinjaman yang terlambat atau jatuh tempo dalam 7 hari, sama dengan Pengingat Jatuh Tempo di dashboard.
     * @param array<string,mixed>|null $user
     */
    public static function bellCount(?array $user): int
    {
        $n = self::unreadCount($user);
        if ($user !== null && \App\Core\Gate::allows($user, 'due.notify')) {
            $due = DueNotificationService::forUser($user);
            $n  += count($due['late']) + count($due['soon']);
        }
        return $n;
    }

    /**
     * Isi menu lonceng: notifikasi transaksi milik anggota, pengingat jatuh tempo (Superadmin), antrean validasi (yang berhak), dan
     * pengumuman terbaru. Hanya data yang memang boleh dilihat pengguna ini; tautan selalu lewat route yang menegakkan izin.
     * @param array<string,mixed>|null $user
     * @return array{items:array<int,array<string,mixed>>,count:int,all:string,all_label:string}
     */
    public static function feed(?array $user, int $limit = 8): array
    {
        $items = [];
        foreach (self::recent($user, 5) as $n) {
            $items[] = [
                'tone' => $n['kind'] === 'DISETUJUI' ? 'ok' : 'bad', 'title' => self::title($n),
                'text' => (string) $n['doc_no'] . ' · ' . money((int) $n['amount']), 'time' => date_id((string) $n['created_at']),
                'unread' => $n['read_at'] === null, 'href' => url((int) $n['linkable'] === 1 ? '/notifikasi/' . (int) $n['id'] . '/buka' : '/notifikasi'),
            ];
        }
        $isHead = $user !== null && \App\Core\Gate::allows($user, 'due.notify');
        if ($isHead) {
            $due = DueNotificationService::forUser($user);
            foreach (array_merge(array_slice($due['late'], 0, 4), array_slice($due['soon'], 0, 3)) as $i) {
                $items[] = [
                    'tone' => $i['days'] < 0 ? 'bad' : 'warn', 'title' => ($i['days'] < 0 ? 'Terlambat: ' : 'Segera jatuh tempo: ') . $i['member_name'],
                    'text' => DueNotificationService::dueText($i) . ' · ' . money((int) $i['amount']) . ' · ' . $i['loan_no'],
                    'time' => date_id((string) $i['due_date']), 'unread' => $i['days'] < 0, 'href' => url('/transaksi/' . (int) $i['loan_trx_id']),
                ];
            }
            $more = count($due['late']) + count($due['soon']) - min(4, count($due['late'])) - min(3, count($due['soon']));
            if ($more > 0) {
                $items[] = ['tone' => 'warn', 'title' => "dan {$more} pengingat lainnya", 'text' => 'Lihat semua tagihan jatuh tempo', 'time' => '', 'unread' => false, 'href' => url('/transaksi/angsuran/tagihan')];
            }
        }
        if ($user !== null && \App\Core\Gate::allows($user, 'transaction.validate')) {
            $q = (int) Database::select("SELECT COUNT(*) AS n FROM transactions WHERE status = 'MENUNGGU_VALIDASI' AND deleted_at IS NULL")[0]['n'];
            if ($q > 0) {
                array_unshift($items, ['tone' => 'info', 'title' => "{$q} transaksi menunggu validasi", 'text' => 'Buka antrean validasi', 'time' => '', 'unread' => true, 'href' => url('/validasi')]);
            }
        }
        if ($user !== null && \App\Core\Gate::allows($user, 'announcement.view')) {
            foreach (AnnouncementService::latestFor($user, 2) as $a) {
                $items[] = ['tone' => 'info', 'title' => (string) $a['title'], 'text' => 'Pengumuman · ' . (string) $a['author'], 'time' => date_id((string) $a['published_at']), 'unread' => false, 'href' => url('/informasi/' . (int) $a['id'])];
            }
        }
        return [
            'items' => array_slice($items, 0, max(1, min(14, $limit))), 'count' => self::bellCount($user),
            'all' => url(self::memberOf($user) !== null ? '/notifikasi' : ($isHead ? '/transaksi/angsuran/tagihan' : '/informasi')),
            'all_label' => self::memberOf($user) !== null ? 'Lihat semua' : ($isHead ? 'Lihat tagihan' : 'Pengumuman'),
        ];
    }

    /** Kalimat notifikasi. @param array<string,mixed> $n */
    public static function title(array $n): string
    {
        $label = ((int) ($n['is_reversal'] ?? 0) === 1 ? 'Koreksi ' : '') . (Transaction::TYPE_LABELS[(string) $n['trx_type']] ?? (string) $n['trx_type']);
        return $n['kind'] === 'DISETUJUI' ? "{$label} disetujui" : "{$label} ditolak";
    }
}
