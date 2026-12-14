<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\NotificationService;

/** Notifikasi dalam aplikasi milik anggota yang sedang masuk. Hanya miliknya sendiri yang pernah terbaca atau berubah. */
final class NotificationController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $user       = Auth::user();
        $unreadOnly = $request->queryStr('tampil') === 'belum';
        $result     = NotificationService::listFor($user, (int) ($request->query['page'] ?? 1), $unreadOnly);
        return $this->view($request, 'notifikasi/index', [
            'title'      => 'Notifikasi',
            'rows'       => $result['rows'],
            'pager'      => $result['pager'],
            'unread'     => $result['unread'],
            'unreadOnly' => $unreadOnly,
            'linked'     => ($user['member_id'] ?? null) !== null,
        ]);
    }

    /** Isi menu lonceng (JSON kecil), diambil saat lonceng dibuka dan tiap angka/perubahan data berubah. @param array<string,string> $params */
    public function summary(Request $request, array $params = []): Response
    {
        return Response::json(NotificationService::feed(Auth::user()))->withHeader('Cache-Control', 'no-store');
    }

    /** Buka notifikasi: tandai dibaca lalu menuju transaksinya (bila masih ada). @param array<string,string> $params */
    public function open(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $row  = ($user['member_id'] ?? null) === null ? [] : Database::select(
            'SELECT n.transaction_id, (t.id IS NOT NULL AND t.deleted_at IS NULL) AS linkable
             FROM notifications n LEFT JOIN transactions t ON t.id = n.transaction_id WHERE n.id = ? AND n.member_id = ?',
            [$id, (int) $user['member_id']]
        );
        if ($row === []) {
            $this->abort(404);   // bukan milik pengguna ini = sama dengan tidak ada
        }
        NotificationService::markRead($user, $id);
        return $this->redirect((int) $row[0]['linkable'] === 1 ? '/transaksi/' . (int) $row[0]['transaction_id'] : '/notifikasi');
    }

    /** @param array<string,string> $params */
    public function read(Request $request, array $params = []): Response
    {
        NotificationService::markRead(Auth::user(), (int) $params['id']);
        return $this->redirect('/notifikasi');
    }

    /** @param array<string,string> $params */
    public function readAll(Request $request, array $params = []): Response
    {
        $n = NotificationService::markAllRead(Auth::user());
        Session::flash('success', $n > 0 ? "{$n} notifikasi ditandai sudah dibaca." : 'Tidak ada notifikasi yang belum dibaca.');
        return $this->redirect('/notifikasi');
    }
}
