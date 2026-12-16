<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Auth;
use App\Services\MasterOptionService;
use App\Services\PeriodService;
use App\Services\RuleViolation;

/**
 * Master periode dan bulan setoran (Superadmin, izin option.manage). Lihat PeriodService untuk aturan.
 */
final class PeriodController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        return $this->view($request, 'master/periods', ['title' => 'Periode dan Bulan', 'periods' => PeriodService::all()]);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params = []): Response
    {
        $month = PeriodService::parseMonth($request->str('start'));
        if ($month === null) {
            return $this->backWithErrors('/master/periode', ['start' => 'Bulan awal wajib diisi dengan benar.'], $request->post);
        }
        try {
            $p = PeriodService::create($request, Auth::user(), $month, $request->str('name'));
            Session::flash('success', '"' . $p['name'] . '" dibuat dengan ' . PeriodService::MONTHS . ' bulan. Bulan yang sudah berjalan langsung bisa dipilih di formulir transaksi.');
            return $this->redirect('/master/periode');
        } catch (RuleViolation $e) {
            return $this->backWithErrors('/master/periode', $e->errors, $request->post);
        }
    }

    /** Jadwal pertemuan (tanggal dan lokasi) bulan-bulan satu periode. @param array<string,string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $period = PeriodService::find((int) $params['id']);
        if ($period === null) {
            $this->abort(404);
        }
        $locations = [];
        foreach (MasterOptionService::all('LOKASI') as $o) {
            if ((int) $o['is_active'] === 1) {
                $locations[(string) $o['name']] = (string) $o['name'];
            }
        }
        return $this->view($request, 'master/period', [
            'title'     => (string) $period['name'],
            'period'    => $period,
            'months'    => PeriodService::months((int) $period['id']),
            'locations' => $locations,
        ]);
    }

    /** @param array<string,string> $params */
    public function saveMeetings(Request $request, array $params = []): Response
    {
        $period = PeriodService::find((int) $params['id']);
        if ($period === null) {
            $this->abort(404);
        }
        $path  = '/master/periode/' . (int) $period['id'];
        $input = is_array($request->post['meeting'] ?? null) ? $request->post['meeting'] : [];
        try {
            $n = PeriodService::saveMeetings($request, Auth::user(), (int) $period['id'], $input);
            Session::flash($n > 0 ? 'success' : 'warning', $n > 0 ? 'Jadwal pertemuan disimpan (' . $n . ' bulan berubah).' : 'Tidak ada perubahan jadwal.');
            return $this->redirect($path);
        } catch (RuleViolation $e) {
            return $this->backWithErrors($path, $e->errors, ['meeting' => $input]);
        }
    }

    /**
     * Tambah cepat dari dropdown bulan (JSON): nilai = id bulan, label = nama bulan.
     * @param array<string,string> $params
     */
    public function quickPeriod(Request $request, array $params = []): Response
    {
        try {
            $r = PeriodService::quickPeriod($request, Auth::user(), $request->str('start'), $request->str('name'));
        } catch (RuleViolation $e) {
            return Response::json(['error' => implode(' ', $e->errors)], 422)->withHeader('Cache-Control', 'no-store');
        }
        return Response::json(['value' => (string) $r['id'], 'label' => $r['name'], 'created' => $r['created']])->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string,string> $params */
    public function quick(Request $request, array $params = []): Response
    {
        try {
            $r = PeriodService::quickMonth($request, Auth::user(), $request->str('name'));
        } catch (RuleViolation $e) {
            return Response::json(['error' => implode(' ', $e->errors)], 422)->withHeader('Cache-Control', 'no-store');
        }
        return Response::json(['value' => (string) $r['id'], 'label' => $r['label'], 'created' => $r['created']])->withHeader('Cache-Control', 'no-store');
    }
}
