<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Gate;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\AuditLog;
use App\Services\Auth;
use App\Services\InstallmentScheduleService;
use App\Services\NoteService;
use App\Services\ReportPdf;
use App\Services\ReportService;
use App\Services\ReportWorkbook;

/**
 * Alur cetak: Cetak -> pilih PDF atau Excel -> Pratinjau -> Cetak / Unduh.
 * Memakai SATU struktur tabel (ReportService::build, atau catatan) dengan saringan yang sama untuk layar, pratinjau, PDF, dan Excel,
 * dan SELALU seluruh data hasil saringan (bukan hanya halaman yang tampil). Cakupan data tetap ditegakkan di SQL; izin per laporan
 * disamakan dengan halaman laporannya. Excel tetap hanya untuk pemilik report.export, dan setiap unduhan tercatat di audit log.
 */
final class PrintController extends BaseController
{
    /** Laporan yang hanya untuk cakupan seluruh koperasi (sama dengan route /laporan/regu). Kas SHU memakai izin report.view.shu. */
    private const GLOBAL_ONLY = ['regu'];
    /** Tidak ditampilkan untuk akun Anggota (sama dengan route-nya). */
    private const NOT_FOR_MEMBER = ['transaksi', 'bagihasil'];

    /** Pratinjau (potongan HTML tanpa layout) untuk jendela cetak. @param array<string,string> $params */
    public function preview(Request $request, array $params = []): Response
    {
        $user   = Auth::user();
        $key    = (string) $params['key'];
        $format = $request->queryStr('format') === 'xlsx' ? 'xlsx' : 'pdf';
        if ($format === 'xlsx' && !Gate::allows($user, 'report.export')) {
            $this->abort(403);
        }
        $report = $this->report($request, $user, $key);
        return Response::html(View::include('pages/cetak/preview', [
            'report'    => $report,
            'format'    => $format,
            'printedBy' => (string) ($user['name'] ?? ''),
            'printedAt' => date('d-m-Y H:i'),
        ]))->withHeader('Cache-Control', 'no-store');
    }

    /** Berkas PDF sungguhan. ?unduh=1 = unduhan (tercatat), selain itu ditampilkan di peramban. @param array<string,string> $params */
    public function pdf(Request $request, array $params = []): Response
    {
        $user   = Auth::user();
        $key    = (string) $params['key'];
        $report = $this->report($request, $user, $key);
        $bytes  = ReportPdf::build($report, [
            'org' => (string) config('app.short'), 'printed_by' => (string) ($user['name'] ?? ''), 'printed_at' => date('d-m-Y H:i'),
        ]);
        $download = $request->queryStr('unduh') === '1';
        if ($download) {
            AuditLog::record($request, $user, 'REPORT_EXPORTED', 'report', null, $key, null, ['format' => 'pdf', 'rows' => count($report['rows'])]);
        }
        $name = 'laporan-' . preg_replace('/[^a-z0-9_-]+/i', '-', str_replace('simpanan', 'tabungan', $key)) . '-' . date('Y-m-d') . '.pdf';
        $headers = [
            'Content-Type'           => 'application/pdf',
            'Content-Disposition'    => ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (!$download) {
            // Pratinjau PDF di jendela cetak (iframe satu asal): hanya halaman aplikasi ini yang boleh membingkainya.
            $headers['X-Frame-Options']         = 'SAMEORIGIN';
            $headers['Content-Security-Policy'] = "frame-ancestors 'self'";
        }
        return new Response($bytes, 200, $headers);
    }

    /** Excel Catatan Pinjaman & Simpanan dan Jadwal Cicilan (laporan lain memakai /laporan/{key}/unduh). @param array<string,string> $params */
    public function excel(Request $request, array $params = []): Response
    {
        $user   = Auth::user();
        $key    = (string) $params['key'];
        $report = $this->report($request, $user, $key);
        $bytes  = ReportWorkbook::build($report);
        AuditLog::record($request, $user, 'REPORT_EXPORTED', 'report', null, $key, null, ['format' => 'xlsx', 'rows' => count($report['rows'])]);
        $file = match ($key) { 'jadwal' => 'jadwal-cicilan', 'biaya' => 'bukti-biaya', default => 'catatan-pinjaman-tabungan' };
        return new Response($bytes, 200, [
            'Content-Type'           => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition'    => 'attachment; filename="' . $file . '-' . date('Y-m-d') . '.xlsx"',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ------------------------------------------------------------------ bantu

    /**
     * Laporan untuk pratinjau, PDF, dan Excel. Catatan keterangan di bawah laporan hanya untuk Superadmin: bagi peran lain
     * catatannya dikosongkan di sini, sebelum sampai ke tampilan, PDF, atau Excel.
     * @param array<string,mixed>|null $user @return array<string,mixed>
     */
    private function report(Request $request, ?array $user, string $key): array
    {
        $report = $this->buildReport($request, $user, $key);
        if (!is_head()) {
            $report['note'] = '';
        }
        return $report;
    }

    /** @param array<string,mixed>|null $user @return array<string,mixed> */
    private function buildReport(Request $request, ?array $user, string $key): array
    {
        if ($key === 'jadwal') {   // izin dan cakupan sama dengan halaman Jadwal Cicilan (transaksi), ditegakkan di SQL
            if (!Gate::allows($user, 'transaction.view.all') && !Gate::allows($user, 'transaction.view.team') && !Gate::allows($user, 'transaction.view.self')) {
                $this->abort(403);
            }
            return InstallmentScheduleService::report($user, InstallmentScheduleService::filters($request->query, $user));
        }
        if ($key === 'biaya') {   // bukti satu biaya (?id=): hanya yang berhak mencatat biaya (Superadmin) atau melihatnya (Bendahara)
            if (!Gate::allows($user, 'expense.manage') && !Gate::allows($user, 'expense.view')) {
                $this->abort(403);
            }
            return \App\Services\ExpenseService::report((int) ($request->query['id'] ?? 0)) ?? $this->abort(404);
        }
        if ($key === 'catatan') {
            if (!Gate::allows($user, 'transaction.view.all') && !Gate::allows($user, 'transaction.view.team')) {
                $this->abort(403);
            }
            return $this->notesReport($request, $user);
        }
        if (!in_array($key, ReportService::KEYS, true)) {
            $this->abort(404);
        }
        if (!Gate::allows($user, 'report.view.global') && !Gate::allows($user, 'report.view.team') && !Gate::allows($user, 'report.view.self')) {
            $this->abort(403);
        }
        if (in_array($key, self::GLOBAL_ONLY, true) && !Gate::allows($user, 'report.view.global')) {
            $this->abort(403);
        }
        if ($key === 'shu' && !Gate::allows($user, 'report.view.shu')) {
            $this->abort(403);
        }
        if (in_array($key, self::NOT_FOR_MEMBER, true) && !Gate::allows($user, 'report.view.global') && !Gate::allows($user, 'report.view.team')) {
            $this->abort(403);   // Laporan Transaksi dan Pembagian Bunga tidak untuk Anggota
        }
        $f = ReportService::filters($request->query, $user);
        return ReportService::build($key, $user, $f, 1, true);
    }

    /** @param array<string,mixed>|null $user @return array<string,mixed> */
    private function notesReport(Request $request, ?array $user): array
    {
        $f = [
            'type' => $request->queryStr('jenis'), 'status' => $request->queryStr('status'), 'team' => (int) ($request->query['regu'] ?? 0),
            'q' => clean_text($request->query['q'] ?? ''), 'from' => $request->queryStr('dari'), 'to' => $request->queryStr('sampai'),
        ];
        $res  = NoteService::search($user, $f, 1, true);
        $rows = [];
        foreach ($res['rows'] as $r) {
            $rows[] = [
                'date'    => date_id((string) $r['note_date']),
                'doc'     => (string) $r['doc_no'],
                'member'  => $r['member_name'] . ' · ' . $r['member_no'],
                'leader'  => trim(($r['leader_name'] ?? '-') . ($r['team_name'] !== null ? ' · ' . $r['team_name'] : '')),
                'type'    => (NoteService::TYPE_LABELS[$r['type']] ?? $r['type']) . ((int) $r['is_reversal'] === 1 ? ' (Pembalik)' : ''),
                'amount'  => ((int) $r['is_reversal'] === 1 ? -1 : 1) * (int) $r['amount'],
                'status'  => NoteService::STATUS_LABELS[$r['status']] ?? $r['status'],
                'desc'    => NoteService::describe($r),
            ];
        }
        return [
            'key' => 'catatan', 'title' => 'Catatan Pinjaman dan Tabungan',
            'subtitle' => 'Dibuat otomatis dari transaksi; pembalik dihitung negatif. ' . $res['totals']['n'] . ' catatan, nominal disetujui '
                . \App\Helpers\Money::format((int) $res['totals']['approved']) . '.',
            'columns' => [
                ['key' => 'date', 'label' => 'Tanggal', 'type' => 'text'], ['key' => 'doc', 'label' => 'No. Dokumen', 'type' => 'text'],
                ['key' => 'member', 'label' => 'Anggota', 'type' => 'text'], ['key' => 'leader', 'label' => 'Ketua Regu', 'type' => 'text'],
                ['key' => 'type', 'label' => 'Jenis', 'type' => 'text'], ['key' => 'amount', 'label' => 'Nominal', 'type' => 'money'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'text'], ['key' => 'desc', 'label' => 'Keterangan', 'type' => 'text'],
            ],
            'rows' => $rows, 'totals' => null, 'note' => '',
        ];
    }
}
