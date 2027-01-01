<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\CashPositionService;
use App\Services\FormToken;
use App\Services\RuleViolation;

/** Saldo tunai dan rekening. Superadmin mengisi, Bendahara hanya melihat (dikunci di route dan diperiksa lagi di service). */
final class CashPositionController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $user      = Auth::user();
        $canManage = CashPositionService::canManage($user);
        $history   = CashPositionService::history($user, (int) ($request->query['page'] ?? 1));
        return $this->view($request, 'posisi-kas/index', [
            'title'     => 'Tunai dan Rekening',
            'canManage' => $canManage,
            'position'  => CashPositionService::summary($user, CashPositionService::bookCash()),
            'rows'      => $history['rows'],
            'pager'     => $history['pager'],
            'token'     => $canManage ? FormToken::issue() : '',
        ]);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params = []): Response
    {
        [$errors, $data] = CashPositionService::parse($request->post);
        if ($errors === []) {
            if (!FormToken::consume($request->str('_form_id'))) {
                Session::flash('warning', 'Isian itu sudah terkirim. Periksa riwayat di bawah.');
                return $this->redirect('/posisi-kas');
            }
            try {
                CashPositionService::save($request, Auth::user(), $data);
                Session::flash('success', 'Saldo tunai dan rekening disimpan.');
                return $this->redirect('/posisi-kas');
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/posisi-kas', $errors, $request->post);
    }
}
