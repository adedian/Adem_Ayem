<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Gate;
use App\Core\Request;
use App\Core\Response;
use App\Services\Auth;
use App\Services\InstallmentScheduleService;
use App\Services\ReportService;
use App\Services\Scope;

/**
 * Jadwal Cicilan: halaman baca-saja atas pinjaman dan cicilan yang sudah ada. Cakupan (semua / regu / sendiri) ditegakkan
 * di SQL oleh InstallmentScheduleService, jadi pinjaman di luar cakupan tidak pernah dimuat; detail di luar cakupan = 404.
 */
final class InstallmentScheduleController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $user    = Auth::user();
        $level   = Scope::level($user, 'transaction');
        $filters = InstallmentScheduleService::filters($request->query, $user);
        $res     = InstallmentScheduleService::page($user, $filters);
        return $this->view($request, 'jadwal/index', [
            'title'     => 'Jadwal Cicilan',
            'filters'   => $filters,
            'rows'      => $res['rows'],
            'summary'   => $res['summary'],
            'pager'     => $res['pager'],
            'teams'     => $level === Scope::ALL ? ReportService::teams() : [],
            'leaders'   => InstallmentScheduleService::leaders($user),
            'showTeam'  => $level !== Scope::SELF,
            'canExport' => Gate::allows($user, 'report.export'),
        ]);
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $detail = InstallmentScheduleService::detail(Auth::user(), (int) $params['id']);
        if ($detail === null) {
            $this->abort(404);
        }
        return $this->view($request, 'jadwal/show', [
            'title'     => 'Jadwal ' . $detail['loan']['loan_no'],
            'loan'      => $detail['loan'],
            'payments'  => $detail['payments'],
            'history'   => $detail['validations'],
        ]);
    }
}
