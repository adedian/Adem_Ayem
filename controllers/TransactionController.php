<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Gate;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Helpers\Money;
use App\Models\Member;
use App\Models\Transaction;
use App\Services\ApprovedRevisionService;
use App\Services\AuditLog;
use App\Services\DeletionService;
use App\Services\Auth;
use App\Services\FormToken;
use App\Services\InstallmentService;
use App\Services\LoanService;
use App\Services\MonthClose;
use App\Services\Pagination;
use App\Services\ReversalService;
use App\Services\RuleViolation;
use App\Services\SavingService;
use App\Services\SettingsService;
use App\Services\TransactionFlow;
use App\Services\ValidationService;

final class TransactionController extends BaseController
{
    /** Segmen URL formulir ubah menurut jenis transaksi, dan layanan yang mengurusnya. */
    private const EDIT_SEGMENT = ['SIMPANAN' => 'simpanan', 'PENCAIRAN_PINJAMAN' => 'pinjaman', 'ANGSURAN' => 'angsuran'];
    private const SERVICE = ['SIMPANAN' => SavingService::class, 'PENCAIRAN_PINJAMAN' => LoanService::class, 'ANGSURAN' => InstallmentService::class];
    private const NOUN = ['SIMPANAN' => 'Tabungan', 'PENCAIRAN_PINJAMAN' => 'Pinjaman', 'ANGSURAN' => 'Pembayaran'];

    // ------------------------------------------------------------------ daftar

    /** Daftar simpanan dalam cakupan pengguna. @param array<string,string> $params */
    public function savings(Request $request, array $params = []): Response
    {
        $user    = Auth::user();
        $filters = $this->filters($request, ['type' => 'SIMPANAN']);
        $result  = Transaction::search($user, $filters, (int) ($request->query['page'] ?? 1));

        return $this->view($request, 'transaksi/savings', [
            'title'     => 'Tabungan',
            'rows'      => $result['rows'],
            'pager'     => $result['pager'],
            'totals'    => $result['totals'],
            'filters'   => $filters,
            'months'    => Transaction::allMonths(),
            'kinds'     => SavingService::KIND_LABELS,
            'member'    => $this->filterMember($user, $filters),
            'canCreate' => $this->canCreate($user),
        ]);
    }

    /** Riwayat semua jenis transaksi dalam cakupan pengguna (hanya baca). @param array<string,string> $params */
    public function history(Request $request, array $params = []): Response
    {
        $user    = Auth::user();
        $filters = $this->filters($request, []);
        $result  = Transaction::search($user, $filters, (int) ($request->query['page'] ?? 1));

        return $this->view($request, 'transaksi/history', [
            'title'   => 'Riwayat Transaksi',
            'rows'    => $result['rows'],
            'pager'   => $result['pager'],
            'totals'  => $result['totals'],
            'filters' => $filters,
            'months'  => Transaction::allMonths(),
            'types'   => Transaction::TYPE_LABELS,
            'member'  => $this->filterMember($user, $filters),
        ]);
    }

    /**
     * Detail transaksi. Di luar cakupan = 404 yang SAMA dengan transaksi yang tidak ada;
     * percobaannya dicatat di audit log.
     * @param array<string,string> $params
     */
    public function show(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);

        return $this->view($request, 'transaksi/show', [
            'title'       => $trx['doc_no'],
            'trx'         => $trx,
            'validations' => Transaction::validations($id),
            'canAct'      => $this->isOwner($user, $trx),
            'kinds'       => SavingService::KIND_LABELS,
            'types'       => Transaction::TYPE_LABELS,
            'loanInfo'    => $trx['type'] === 'PENCAIRAN_PINJAMAN' ? Transaction::loanDetail($id) : null,
            'allocations' => $trx['type'] === 'ANGSURAN' ? Transaction::allocations($id) : null,
            'dueInfo'     => $trx['type'] === 'ANGSURAN' && $trx['reverses_id'] === null ? $this->dueInfo($trx) : null,
            'validation'  => $this->validationPanel($user, $trx),
            'canRevise'   => $user !== null && Gate::allows($user, 'transaction.validate') && $this->revisable($trx),
            'revisePath'  => '/validasi/' . $id . '/ubah',
            'reversal'    => ReversalService::offer($user, $trx),
            'deletion'    => DeletionService::offer($user, $trx),
            'canReviseApproved' => ApprovedRevisionService::canOffer($user, $trx),
            'revisions'   => ApprovedRevisionService::history($id),
            'editPath'    =>'/transaksi/' . (self::EDIT_SEGMENT[$trx['type']] ?? 'simpanan') . '/' . $id . '/ubah',
        ]);
    }

    /**
     * Panel validasi di halaman detail: hanya untuk pemilik izin validasi dan hanya selama menunggu validasi.
     * @param array<string,mixed>|null $user @param array<string,mixed> $trx
     * @return array{verdict:array<string,mixed>,cash:?int,noChecker:bool,impact:?array{cash_delta:int,savings_delta:int,member_savings:?int}}|null
     */
    private function validationPanel(?array $user, array $trx): ?array
    {
        if ($user === null || !Gate::allows($user, 'transaction.validate') || $trx['status'] !== 'MENUNGGU_VALIDASI') {
            return null;
        }
        $verdict  = ValidationService::assessFor($user, $trx);
        $reversal = $trx['reverses_id'] !== null;
        $impact   = null;
        if ($reversal) {
            $impact = ReversalService::impact((string) $trx['type'], (int) $trx['amount']) + ['member_savings' => null];
            if ($trx['member_id'] !== null) {
                $row = \App\Core\Database::select('SELECT savings_balance FROM v_member_savings WHERE member_id = ?', [(int) $trx['member_id']])[0] ?? null;
                $impact['member_savings'] = $row === null ? null : (int) $row['savings_balance'];
            }
        }
        return [
            'verdict'   => $verdict,
            'cash'      => $reversal || in_array($trx['type'], ['PENCAIRAN_PINJAMAN', 'PENARIKAN', 'BIAYA'], true) ? ValidationService::cash() : null,
            'impact'    => $impact,
        ];
    }

    // ------------------------------------------------------------------ angsuran

    /** Daftar pembayaran angsuran dalam cakupan pengguna. @param array<string,string> $params */
    public function payments(Request $request, array $params = []): Response
    {
        $user    = Auth::user();
        $filters = $this->filters($request, ['type' => 'ANGSURAN']);
        $result  = Transaction::search($user, $filters, (int) ($request->query['page'] ?? 1));

        return $this->view($request, 'transaksi/payments', [
            'title'     => 'Angsuran',
            'rows'      => $result['rows'],
            'pager'     => $result['pager'],
            'totals'    => $result['totals'],
            'filters'   => $filters,
            'months'    => Transaction::allMonths(),
            'member'    => $this->filterMember($user, $filters),
            'canCreate' => $this->canCreate($user),
        ]);
    }

    /** Tagihan: siapa yang masih punya sisa pinjaman, berapa yang sudah jatuh tempo, dan tunggakannya. @param array<string,string> $params */
    public function dues(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $rows = Transaction::dueByMember($user);
        return $this->view($request, 'transaksi/dues', [
            'title'     => 'Tagihan Angsuran',
            'rows'      => $rows,
            'canCreate' => $this->canCreate($user),
            'monthName' => month_label(date('Y-m-01')),
            'total'     => [
                'outstanding' => array_sum(array_map('intval', array_column($rows, 'outstanding'))),
                'due_now'     => array_sum(array_map('intval', array_column($rows, 'due_now'))),
                'overdue'     => array_sum(array_map('intval', array_column($rows, 'overdue'))),
            ],
        ]);
    }

    /** Tunggakan pinjaman per cicilan (cakupan sesuai peran), dengan pencarian. @param array<string,string> $params */
    public function overdue(Request $request, array $params = []): Response
    {
        $user    = Auth::user();
        $level   = \App\Services\Scope::level($user, 'transaction');
        $per     = $request->queryStr('per');
        $perDate = \DateTime::createFromFormat('!Y-m-d', $per);
        $per     = $perDate !== false && $perDate->format('Y-m-d') === $per && $per < date('Y-m-d') ? $per : '';   // hanya tanggal pemeriksaan yang sudah lewat; kosong = sekarang
        $filters = ['q' => mb_substr(clean_text($request->query['q'] ?? ''), 0, 60), 'anggota' => max(0, (int) $request->queryStr('anggota')), 'team' => $level === \App\Services\Scope::ALL ? max(0, (int) ($request->query['regu'] ?? 0)) : 0, 'asof' => $per];
        $items   = \App\Services\OverdueService::items($user, $filters);
        return $this->view($request, 'transaksi/overdue', [
            'title'    => 'Tunggakan Pinjaman',
            'items'    => $items,
            'summary'  => \App\Services\OverdueService::summary($items),
            'today'    => $per === '' ? \App\Services\OverdueService::dueToday($user) : null,
            'filters'  => $filters,
            'teams'    => $level === \App\Services\Scope::ALL ? \App\Services\ReportService::teams() : [],
            'showTeam' => $level === \App\Services\Scope::ALL,
        ]);
    }

    /** @param array<string,string> $params */
    public function createPayment(Request $request, array $params = []): Response
    {
        $this->requireRecorder(Auth::user());

        $months = Transaction::openMonths();
        $nominal = (int) ($request->query['nominal'] ?? 0);
        return $this->paymentForm($request, null, [
            'member_id' => (string) (int) ($request->query['anggota'] ?? 0) ?: '', 'period_month_id' => (string) ($months[0]['id'] ?? ''),
            'amount' => $nominal > 0 ? number_format($nominal, 0, ',', '.') : '', 'trx_date' => date('Y-m-d'), 'description' => '',
        ]);
    }

    /** @param array<string,string> $params */
    public function storePayment(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $this->requireRecorder($user);

        if (!FormToken::consume($request->str('_form_id'))) {
            Session::flash('warning', 'Formulir ini sudah pernah dikirim, jadi tidak diproses lagi. Periksa daftar angsuran sebelum mencatat ulang.');
            return $this->redirect('/transaksi/angsuran');
        }

        [$errors, $data] = InstallmentService::parse($request->post);
        if ($errors === []) {
            try {
                $submit = $request->str('action', 'draft') === 'submit';
                $id = InstallmentService::create($request, $user, $data, $submit);
                Session::flash('success', $submit ? 'Pembayaran dicatat dan diajukan ke validasi.' : 'Pembayaran disimpan sebagai draft. Periksa pembagiannya ke cicilan, lalu ajukan bila sudah benar.');
                if ($notice = $this->shortfallNotice($user, $id)) {
                    Session::flash('warning', $notice);
                }
                return $this->redirect('/transaksi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/transaksi/angsuran/baru', $errors, $request->post);
    }

    /** @param array<string,string> $params */
    public function editPayment(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);
        if ($trx['type'] !== 'ANGSURAN' || $trx['status'] !== 'DRAFT') {
            Session::flash('warning', 'Hanya draft angsuran yang bisa diubah.');
            return $this->redirect('/transaksi/' . $id);
        }
        return $this->paymentForm($request, $trx, $this->paymentValues($trx));
    }

    /** @param array<string,string> $params */
    public function updatePayment(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);

        [$errors, $data] = InstallmentService::parse($request->post);
        if ($errors === []) {
            try {
                $submit = $request->str('action', 'draft') === 'submit';
                InstallmentService::update($request, $user, $id, $data, $request->str('_version'), $submit);
                Session::flash('success', $submit ? 'Perubahan disimpan dan pembayaran diajukan ke validasi.' : 'Draft pembayaran disimpan dan pembagiannya dihitung ulang.');
                if ($notice = $this->shortfallNotice($user, $id)) {
                    Session::flash('warning', $notice);
                }
                return $this->redirect('/transaksi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/transaksi/angsuran/' . $id . '/ubah', $errors, $request->post);
    }

    /**
     * Tagihan angsuran anggota untuk bulan terpilih (JSON, dipakai formulir Bayar Angsuran untuk pemberitahuan kekurangan).
     * Cakupan sama dengan pencatatan: Ketua Regu hanya anggota regunya. @param array<string,string> $params
     */
    public function dueSummary(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        try {
            $s = InstallmentService::dueSummaryFor($user, (int) $request->queryStr('anggota'), (int) $request->queryStr('bulan'),
                max(0, (int) $request->queryStr('kecuali')) ?: null);
        } catch (RuleViolation $e) {
            return Response::json(['error' => implode(' ', $e->errors)], 422)->withHeader('Cache-Control', 'no-store');
        }
        $s['lines'] = array_map(static fn (array $l): array => $l + ['due_label' => month_label($l['due_month']), 'room_text' => money($l['room'])], $s['lines']);
        $s['tagihan_text'] = money($s['tagihan']);
        $s['outstanding_text'] = money($s['outstanding']);
        return Response::json($s)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Ringkasan tagihan di halaman detail pembayaran. Draft/menunggu: tagihan sampai bulan pembayaran dibanding jumlah pembayaran ini.
     * Disetujui: sisa kewajiban jatuh tempo sampai bulan itu SESUDAH pembayaran ini (semua pembayaran sah sudah terhitung).
     * @param array<string,mixed> $trx @return array{tagihan:int,paid:int,kurang:int,lebih:int,month_label:string,approved:bool}|null
     */
    private function dueInfo(array $trx): ?array
    {
        if ($trx['member_id'] === null || in_array($trx['status'], ['DITOLAK', 'DIBATALKAN'], true)) {
            return null;
        }
        $month = Database::select('SELECT month_date FROM period_months WHERE id = ?', [(int) $trx['period_month_id']])[0]['month_date'] ?? null;
        if ($month === null) {
            return null;
        }
        $approved = $trx['status'] === 'DISETUJUI';
        $s    = InstallmentService::dueSummary(Database::pdo(), (int) $trx['member_id'], (string) $month, $approved ? null : (int) $trx['id']);
        $paid = (int) $trx['amount'];
        return $approved
            ? ['tagihan' => $s['tagihan'] + 0, 'paid' => $paid, 'kurang' => $s['tagihan'], 'lebih' => 0, 'month_label' => $s['month_label'], 'approved' => true]
            : ['tagihan' => $s['tagihan'], 'paid' => $paid, 'kurang' => InstallmentService::shortfall($s['tagihan'], $paid), 'lebih' => max(0, $paid - $s['tagihan']), 'month_label' => $s['month_label'], 'approved' => false];
    }

    /**
     * Pemberitahuan kekurangan setelah pembayaran disimpan: tagihan sampai bulan pembayaran dibanding jumlah yang dibayar.
     * Hanya pemberitahuan: pembayaran sebagian tetap sah dan lunas tidak pernah ditetapkan otomatis. @return string|null
     */
    private function shortfallNotice(array $user, int $id): ?string
    {
        $t = Database::select("SELECT member_id, period_month_id, amount FROM transactions WHERE id = ? AND type = 'ANGSURAN' AND deleted_at IS NULL", [$id])[0] ?? null;
        if ($t === null) {
            return null;
        }
        try {
            $s = InstallmentService::dueSummaryFor($user, (int) $t['member_id'], (int) $t['period_month_id'], $id);
        } catch (RuleViolation) {
            return null;
        }
        $kurang = InstallmentService::shortfall($s['tagihan'], (int) $t['amount']);
        return $kurang > 0 ? InstallmentService::shortfallMessage($kurang) . ' Tagihan ' . money($s['tagihan']) . ', dibayar ' . money((int) $t['amount']) . '. Pembayaran tetap bisa dilanjutkan; sisa kewajiban baru berkurang setelah divalidasi.' : null;
    }

    // ------------------------------------------------------------------ pinjaman

    /** Daftar pencairan pinjaman dalam cakupan pengguna. @param array<string,string> $params */
    public function loans(Request $request, array $params = []): Response
    {
        $user    = Auth::user();
        $filters = $this->filters($request, ['type' => 'PENCAIRAN_PINJAMAN']);
        $result  = Transaction::search($user, $filters, (int) ($request->query['page'] ?? 1));

        return $this->view($request, 'transaksi/loans', [
            'title'     => 'Pinjaman',
            'rows'      => $result['rows'],
            'pager'     => $result['pager'],
            'totals'    => $result['totals'],
            'filters'   => $filters,
            'months'    => Transaction::allMonths(),
            'member'    => $this->filterMember($user, $filters),
            'canCreate' => $this->canCreate($user),
        ]);
    }

    /**
     * Kalkulator pinjaman: hanya menghitung dari pengaturan saat ini, tidak menyimpan apa pun.
     * @param array<string,string> $params
     */
    public function loanSimulation(Request $request, array $params = []): Response
    {
        $principalRaw = trim($request->queryStr('pokok'));
        $tenorRaw     = trim($request->queryStr('tenor'));
        $principal    = Money::parse($principalRaw);
        $tenor        = preg_match('/^\d{1,2}$/', $tenorRaw) === 1 ? (int) $tenorRaw : 0;
        $min     = (int) SettingsService::get('loan_tenor_min');
        $max     = (int) SettingsService::get('loan_tenor_max');
        $ceiling = (int) SettingsService::get('loan_max_amount');

        $errors = [];
        $quote  = null;
        if ($principalRaw !== '' || $tenorRaw !== '') {
            if ($principal === null || $principal <= 0 || $principal > LoanService::MAX_PRINCIPAL) {
                $errors['pokok'] = 'Isi jumlah pinjaman dengan angka bulat rupiah, mis. 5.000.000.';
            } elseif ($ceiling > 0 && $principal > $ceiling) {
                $errors['pokok'] = 'Melebihi plafon pinjaman ' . Money::format($ceiling) . '.';
            }
            if ($tenor < $min || $tenor > $max) {
                $errors['tenor'] = "Tenor harus antara {$min} dan {$max} bulan.";
            }
            if ($errors === []) {
                $quote = LoanService::quote((int) $principal, $tenor, LoanService::currentRateHundredths());
            }
        }
        return $this->view($request, 'transaksi/loan-simulation', [
            'title'     => 'Simulasi Pinjaman',
            'values'    => ['pokok' => $principalRaw, 'tenor' => $tenorRaw],
            'simErrors' => $errors,
            'quote'     => $quote,
            'rate'      => LoanService::currentRateHundredths() / 100,
            'tenorMin'  => $min,
            'tenorMax'  => $max,
            'ceiling'   => $ceiling,
            'principal' => $principal,
            'canCreate' => $this->canCreate(Auth::user()),
        ]);
    }

    /** @param array<string,string> $params */
    public function createLoan(Request $request, array $params = []): Response
    {
        $this->requireRecorder(Auth::user());

        $months = Transaction::openMonths();
        return $this->loanForm($request, null, [
            'member_id' => '', 'period_month_id' => (string) ($months[0]['id'] ?? ''), 'principal' => '', 'tenor' => '',
            'trx_date' => date('Y-m-d'), 'description' => '',
        ]);
    }

    /** @param array<string,string> $params */
    public function storeLoan(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $this->requireRecorder($user);

        if (!FormToken::consume($request->str('_form_id'))) {
            Session::flash('warning', 'Formulir ini sudah pernah dikirim, jadi tidak diproses lagi. Periksa daftar pinjaman sebelum mencatat ulang.');
            return $this->redirect('/transaksi/pinjaman');
        }

        [$errors, $data] = LoanService::parse($request->post);
        if ($errors === []) {
            try {
                $submit = $request->str('action', 'draft') === 'submit';
                $id = LoanService::create($request, $user, $data, $submit);
                Session::flash('success', $submit ? 'Pinjaman dicatat dan diajukan ke validasi.' : 'Pinjaman disimpan sebagai draft. Periksa jadwal cicilannya, lalu ajukan bila sudah benar.');
                return $this->redirect('/transaksi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/transaksi/pinjaman/baru', $errors, $request->post);
    }

    /** @param array<string,string> $params */
    public function editLoan(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);
        if ($trx['type'] !== 'PENCAIRAN_PINJAMAN' || $trx['status'] !== 'DRAFT') {
            Session::flash('warning', 'Hanya draft pinjaman yang bisa diubah.');
            return $this->redirect('/transaksi/' . $id);
        }
        return $this->loanForm($request, $trx, $this->loanValues($trx));
    }

    /** @param array<string,string> $params */
    public function updateLoan(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);

        [$errors, $data] = LoanService::parse($request->post);
        if ($errors === []) {
            try {
                $submit = $request->str('action', 'draft') === 'submit';
                LoanService::update($request, $user, $id, $data, $request->str('_version'), $submit);
                Session::flash('success', $submit ? 'Perubahan disimpan dan pinjaman diajukan ke validasi.' : 'Draft pinjaman disimpan dan jadwal dihitung ulang.');
                return $this->redirect('/transaksi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/transaksi/pinjaman/' . $id . '/ubah', $errors, $request->post);
    }

    // ------------------------------------------------------------------ catat / ubah

    /** @param array<string,string> $params */
    public function createSaving(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $this->requireRecorder($user);

        $months = Transaction::openMonths();
        return $this->form($request, null, [
            'member_id' => '', 'period_month_id' => (string) ($months[0]['id'] ?? ''), 'kind' => 'WAJIB',
            'amount' => '', 'trx_date' => date('Y-m-d'), 'description' => '',
        ]);
    }

    /** @param array<string,string> $params */
    public function storeSaving(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $this->requireRecorder($user);

        // Token formulir sekali pakai: kiriman ganda (klik dua kali, kirim ulang) tidak membuat transaksi kedua.
        if (!FormToken::consume($request->str('_form_id'))) {
            Session::flash('warning', 'Formulir ini sudah pernah dikirim, jadi tidak diproses lagi. Periksa daftar tabungan sebelum mencatat ulang.');
            return $this->redirect('/transaksi/simpanan');
        }

        [$errors, $data] = SavingService::parse($request->post);
        if ($errors === []) {
            try {
                $submit = $request->str('action', 'draft') === 'submit';
                $id = SavingService::create($request, $user, $data, $submit);
                Session::flash('success', $submit ? 'Tabungan dicatat dan diajukan ke validasi.' : 'Tabungan disimpan sebagai draft. Ajukan ke validasi bila sudah benar.');
                return $this->redirect('/transaksi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/transaksi/simpanan/baru', $errors, $request->post);
    }

    /** @param array<string,string> $params */
    public function editSaving(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);
        if ($trx['type'] !== 'SIMPANAN' || $trx['status'] !== 'DRAFT') {
            Session::flash('warning', 'Hanya draft tabungan yang bisa diubah.');
            return $this->redirect('/transaksi/' . $id);
        }
        return $this->form($request, $trx, $this->savingValues($trx));
    }

    /** @param array<string,string> $params */
    public function updateSaving(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);

        [$errors, $data] = SavingService::parse($request->post);
        if ($errors === []) {
            try {
                $submit = $request->str('action', 'draft') === 'submit';
                SavingService::update($request, $user, $id, $data, $request->str('_version'), $submit);
                Session::flash('success', $submit ? 'Perubahan disimpan dan tabungan diajukan ke validasi.' : 'Draft tabungan disimpan.');
                return $this->redirect('/transaksi/' . $id);
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/transaksi/simpanan/' . $id . '/ubah', $errors, $request->post);
    }

    // ------------------------------------------------------------------ ubah oleh validator

    /**
     * Formulir ubah untuk VALIDATOR atas transaksi yang menunggu validasi (tombol Ubah di kartu Validasi). Pembuatnya tidak
     * lewat sini: untuk pembuat, transaksi yang sudah diajukan tidak bisa diubah. @param array<string,string> $params
     */
    public function editPending(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        if (!$this->revisable($trx)) {
            Session::flash('warning', 'Hanya transaksi yang menunggu validasi (bukan pembalik) yang bisa diubah dari sini.');
            return $this->redirect('/transaksi/' . $id);
        }
        return match ($trx['type']) {
            'SIMPANAN'           => $this->form($request, $trx, $this->savingValues($trx), true),
            'PENCAIRAN_PINJAMAN' => $this->loanForm($request, $trx, $this->loanValues($trx), true),
            default              => $this->paymentForm($request, $trx, $this->paymentValues($trx), true),
        };
    }

    /** @param array<string,string> $params */
    public function updatePending(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        if (!$this->revisable($trx)) {
            Session::flash('warning', 'Hanya transaksi yang menunggu validasi (bukan pembalik) yang bisa diubah dari sini.');
            return $this->redirect('/transaksi/' . $id);
        }

        $service = self::SERVICE[$trx['type']];
        [$errors, $data] = $service::parse($request->post);
        if ($errors === []) {
            try {
                if ($service::revise($request, $user, $id, $data, $request->str('_version'))) {
                    Session::flash('success', 'Perubahan disimpan. ' . self::NOUN[$trx['type']] . ' ini tetap menunggu validasi; periksa lagi sebelum menyetujui.');
                    if ($trx['type'] === 'ANGSURAN' && ($notice = $this->shortfallNotice($user, $id))) {
                        Session::flash('warning', $notice);
                    }
                } else {
                    Session::flash('warning', 'Tidak ada yang berubah, jadi tidak ada yang disimpan.');
                }
                return $this->redirect('/transaksi/' . $id . '#validasi');
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/validasi/' . $id . '/ubah', $errors, $request->post);
    }

    // ------------------------------------------------------------------ ubah transaksi yang SUDAH disetujui (Superadmin)

    /**
     * Formulir ubah transaksi tervalidasi. Rute sudah menuntut izin transaction.revise_approved (Superadmin); peran lain 403.
     * @param array<string,string> $params
     */
    public function editApproved(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        if (!ApprovedRevisionService::canOffer($user, $trx)) {
            Session::flash('warning', 'Hanya tabungan, pinjaman, dan angsuran yang sudah disetujui (bukan pembalik) yang bisa diubah dari sini.');
            return $this->redirect('/transaksi/' . $id);
        }
        return match ($trx['type']) {
            'SIMPANAN'           => $this->form($request, $trx, $this->savingValues($trx), true, true),
            'PENCAIRAN_PINJAMAN' => $this->loanForm($request, $trx, $this->loanValues($trx), true, true),
            default              => $this->paymentForm($request, $trx, $this->paymentValues($trx), true, true),
        };
    }

    /** @param array<string,string> $params */
    public function updateApproved(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx  = $this->findOr404($request, $user, $id);
        if (!ApprovedRevisionService::canOffer($user, $trx)) {
            Session::flash('warning', 'Hanya tabungan, pinjaman, dan angsuran yang sudah disetujui (bukan pembalik) yang bisa diubah dari sini.');
            return $this->redirect('/transaksi/' . $id);
        }

        $service = self::SERVICE[$trx['type']];
        [$errors, $data] = $service::parse($request->post);
        $reason = clean_text($request->str('reason'));
        if ($errors === []) {
            try {
                if (ApprovedRevisionService::revise($request, $user, $id, $data, $reason, $request->str('_version'))) {
                    Session::flash('success', self::NOUN[$trx['type']] . ' yang sudah divalidasi berhasil diubah. Status tetap Disetujui; saldo dan laporan sudah mengikuti, dan perubahan tercatat di Riwayat perubahan.');
                } else {
                    Session::flash('warning', 'Tidak ada yang berubah, jadi tidak ada yang disimpan.');
                }
                return $this->redirect('/transaksi/' . $id . '#perubahan');
            } catch (RuleViolation $e) {
                $errors = $e->errors;
            }
        }
        return $this->backWithErrors('/transaksi/' . $id . '/ubah-tervalidasi', $errors, $request->post);
    }

    /** Bisa diubah validator: jenis yang dicatat Admin, masih menunggu validasi, dan bukan pembalik. @param array<string,mixed> $trx */
    private function revisable(array $trx): bool
    {
        return isset(self::SERVICE[$trx['type']]) && $trx['status'] === 'MENUNGGU_VALIDASI' && $trx['reverses_id'] === null;
    }

    /** @param array<string,mixed> $trx @return array<string,string> */
    private function savingValues(array $trx): array
    {
        return [
            'member_id' => (string) $trx['member_id'], 'period_month_id' => (string) $trx['period_month_id'], 'kind' => (string) $trx['kind'],
            'amount' => number_format((int) $trx['amount'], 0, ',', '.'), 'trx_date' => (string) $trx['trx_date'], 'description' => (string) ($trx['description'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $trx @return array<string,string> */
    private function loanValues(array $trx): array
    {
        $info = Transaction::loanDetail((int) $trx['id']);
        return [
            'member_id' => (string) $trx['member_id'], 'period_month_id' => (string) $trx['period_month_id'],
            'principal' => number_format((int) $trx['amount'], 0, ',', '.'), 'tenor' => (string) ($info['loan']['tenor_months'] ?? ''),
            'trx_date' => (string) $trx['trx_date'], 'description' => (string) ($trx['description'] ?? ''),
        ];
    }

    /** @param array<string,mixed> $trx @return array<string,string> */
    private function paymentValues(array $trx): array
    {
        // Cicilan yang sudah tersimpan jadi pilihan awal formulir (pick[id] dan pay[id]); draft lama yang dibagi otomatis pun tampil per cicilan.
        $pick = [];
        $pay  = [];
        foreach (Database::select('SELECT installment_id, amount FROM installment_payments WHERE transaction_id = ? AND amount > 0', [(int) $trx['id']]) as $a) {
            $pick[(int) $a['installment_id']] = '1';
            $pay[(int) $a['installment_id']]  = (string) (int) $a['amount'];
        }
        return [
            'member_id' => (string) $trx['member_id'], 'period_month_id' => (string) $trx['period_month_id'],
            'amount' => number_format((int) $trx['amount'], 0, ',', '.'), 'trx_date' => (string) $trx['trx_date'], 'description' => (string) ($trx['description'] ?? ''),
            'pick' => $pick, 'pay' => $pay,
        ];
    }

    // ------------------------------------------------------------------ status

    /** @param array<string,string> $params */
    public function submit(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);

        try {
            $service = self::SERVICE[$trx['type']];
            $service::submit($request, $user, $id, $request->str('_version'));
            Session::flash('success', self::NOUN[$trx['type']] . ' diajukan ke validasi.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect('/transaksi/' . $id);
    }

    /** @param array<string,string> $params */
    public function cancel(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $trx = $this->findOr404($request, $user, $id);
        $this->requireOwner($user, $trx);

        try {
            $service = self::SERVICE[$trx['type']];
            $service::cancel($request, $user, $id, $request->str('note'), $request->str('_version'));
            Session::flash('success', 'Transaksi dibatalkan. Riwayat dan nomor dokumennya tetap tersimpan.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect('/transaksi/' . $id);
    }

    /**
     * Ajukan transaksi pembalik untuk transaksi yang sudah disetujui. Semua aturan ada di ReversalService;
     * di sini hanya cakupan data (di luar cakupan = 404 yang sama dengan tidak ada) dan pengalihan.
     * @param array<string,string> $params
     */
    public function reverse(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $this->findOr404($request, $user, $id);
        $this->requireRecorder($user);

        try {
            $newId = ReversalService::request($request, $user, $id, $request->str('note'));
            Session::flash('success', 'Koreksi diajukan ke validasi. Transaksi asal tetap berlaku sampai pembalik ini disetujui.');
            return $this->redirect('/transaksi/' . $newId);
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
            return $this->redirect('/transaksi/' . $id . '#koreksi');
        }
    }

    /** Riwayat penghapusan (Superadmin): siapa, kapan, alasan, nominal. Baris ini tidak pernah bisa diubah atau dihapus. @param array<string,string> $params */
    public function deleted(Request $request, array $params = []): Response
    {
        $page  = (int) ($request->query['page'] ?? 1);
        $total = (int) Database::select('SELECT COUNT(*) AS n FROM transaction_deletions')[0]['n'];
        $pager = Pagination::make($total, $page);
        $rows  = Database::select(
            "SELECT d.*, t.deleted_at FROM transaction_deletions d LEFT JOIN transactions t ON t.id = d.transaction_id
             ORDER BY d.id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}"
        );
        return $this->view($request, 'transaksi/deleted', ['title' => 'Riwayat Penghapusan', 'rows' => $rows, 'pager' => $pager, 'types' => Transaction::TYPE_LABELS]);
    }

    /**
     * Hapus satu baris Riwayat Penghapusan (Superadmin). Rute menolak selain Superadmin; DeletionService::purgeLog memeriksanya lagi
     * dan menyalin isi baris ke audit log sebelum menghapus.
     * @param array<string,string> $params
     */
    public function purgeDeletion(Request $request, array $params = []): Response
    {
        try {
            $doc = DeletionService::purgeLog($request, Auth::user(), (int) $params['id']);
            Session::flash('success', 'Catatan penghapusan ' . $doc . ' dihapus dari riwayat. Isinya tetap terekam di Audit.');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
        }
        return $this->redirect('/transaksi/dihapus' . (($p = (int) $request->str('page')) > 1 ? '?page=' . $p : ''));
    }

    /**
     * Hapus transaksi (Superadmin). Rute sudah menolak selain Superadmin; DeletionService memeriksanya lagi dan menjalankan
     * semua aturan keselamatan dalam satu transaksi database. Transaksi yang tidak ada/sudah dihapus = 404.
     * @param array<string,string> $params
     */
    public function destroy(Request $request, array $params = []): Response
    {
        $user = Auth::user();
        $id   = (int) $params['id'];
        $this->findOr404($request, $user, $id);

        try {
            $docs = DeletionService::delete($request, $user, $id, $request->str('reason'));
            Session::flash('success', 'Transaksi ' . implode(', ', $docs) . ' dihapus dan dikeluarkan dari saldo dan laporan. Jejaknya tetap ada di Riwayat Penghapusan dan Audit.');
            return $this->redirect('/transaksi/dihapus');
        } catch (RuleViolation $e) {
            Session::flash('danger', implode(' ', $e->errors));
            return $this->redirect('/transaksi/' . $id . '#hapus');
        }
    }

    // ------------------------------------------------------------------ bantu

    /**
     * Bahan formulir pencatatan yang bergantung pada tutup bulan: opsi Bulan (hanya bulan yang masih terbuka), catatan siklus, dan batas
     * tanggal paling awal. Saat mengubah transaksi yang bulannya kini sudah ditutup, bulan itu tetap tampil (bertanda "ditutup") agar pilihannya
     * tidak hilang diam-diam; menyimpannya ke bulan itu ditolak dengan alasan jelas, kecuali validator/Superadmin yang hanya memperbaiki isi.
     *
     * @param array<string,mixed>|null $trx null = formulir baru
     * @return array{monthOptions:array<int|string,string>,cycleNote:string,dateMin:string}
     */
    private function monthContext(?array $trx): array
    {
        $options = ['' => 'Pilih bulan'];
        $open    = Transaction::openMonths();
        foreach ($open as $mo) {
            $options[$mo['id']] = month_label((string) $mo['month_date']);
        }
        if ($trx !== null && !isset($options[(int) $trx['period_month_id']])) {
            $cur = Database::select('SELECT month_date FROM period_months WHERE id = ?', [(int) $trx['period_month_id']])[0] ?? null;
            if ($cur !== null) {
                $options[(int) $trx['period_month_id']] = month_label((string) $cur['month_date']) . (MonthClose::isClosed((string) $cur['month_date']) ? ' (ditutup)' : '');
            }
        }
        // Batas tanggal paling awal hanya dipasang bila pilihannya satu bulan (selalu benar); selain itu server yang memeriksa.
        $min = count($open) === 1 ? MonthClose::windowStart((string) $open[0]['month_date']) : '';
        return ['monthOptions' => $options, 'cycleNote' => MonthClose::note(), 'dateMin' => $min];
    }

    /**
     * @param array<string,mixed>|null $trx null = formulir baru
     * @param array<string,mixed> $defaults nilai awal bila belum ada isian lama
     */
    private function form(Request $request, ?array $trx, array $defaults, bool $revise = false, bool $approved = false): Response
    {
        $user   = Auth::user();
        $old    = Session::get('_old', []);   // dibaca tanpa dihapus: view() menariknya untuk galat
        $values = $old !== [] ? $old : $defaults;

        return $this->view($request, 'transaksi/saving-form', $this->monthContext($trx) + [
            'title'         => $trx === null ? 'Catat Tabungan' : ($revise ? 'Ubah ' : 'Ubah Draft ') . $trx['doc_no'],
            'trx'           => $trx,
            'values'        => $values,
            'kinds'         => SavingService::KINDS,
            'action'        => $trx === null ? url('/transaksi/simpanan') : ($approved ? url('/transaksi/' . (int) $trx['id'] . '/ubah-tervalidasi') : ($revise ? url('/validasi/' . (int) $trx['id'] . '/ubah') : url('/transaksi/simpanan/' . (int) $trx['id']))),
            'version'       => $trx['updated_at'] ?? '',
            'revise'        => $revise,
            'approved'      => $approved,
            'warnings'      => $approved && $trx !== null ? ApprovedRevisionService::warnings($trx) : [],
            'formId'        => FormToken::issue(),
            'today'         => date('Y-m-d'),
        ]);
    }

    /**
     * @param array<string,mixed>|null $trx null = formulir baru
     * @param array<string,mixed> $defaults
     */
    private function loanForm(Request $request, ?array $trx, array $defaults, bool $revise = false, bool $approved = false): Response
    {
        $user   = Auth::user();
        $old    = Session::get('_old', []);
        $values = $old !== [] ? $old : $defaults;

        return $this->view($request, 'transaksi/loan-form', $this->monthContext($trx) + [
            'title'         => $trx === null ? 'Catat Pinjaman' : ($revise ? 'Ubah ' : 'Ubah Draft ') . $trx['doc_no'],
            'trx'           => $trx,
            'values'        => $values,
            'action'        => $trx === null ? url('/transaksi/pinjaman') : ($approved ? url('/transaksi/' . (int) $trx['id'] . '/ubah-tervalidasi') : ($revise ? url('/validasi/' . (int) $trx['id'] . '/ubah') : url('/transaksi/pinjaman/' . (int) $trx['id']))),
            'version'       => $trx['updated_at'] ?? '',
            'revise'        => $revise,
            'approved'      => $approved,
            'warnings'      => $approved && $trx !== null ? ApprovedRevisionService::warnings($trx) : [],
            'formId'        => FormToken::issue(),
            'today'         => date('Y-m-d'),
            'rate'          => LoanService::currentRateHundredths() / 100,
            'tenorMin'      => (int) SettingsService::get('loan_tenor_min'),
            'tenorMax'      => (int) SettingsService::get('loan_tenor_max'),
            'ceiling'       => (int) SettingsService::get('loan_max_amount'),
        ]);
    }

    /**
     * @param array<string,mixed>|null $trx null = formulir baru
     * @param array<string,mixed> $defaults
     */
    private function paymentForm(Request $request, ?array $trx, array $defaults, bool $revise = false, bool $approved = false): Response
    {
        $user   = Auth::user();
        $old    = Session::get('_old', []);
        $values = $old !== [] ? $old : $defaults;

        return $this->view($request, 'transaksi/payment-form', $this->monthContext($trx) + [
            'scripts'       => ['js/payment-due.js'],
            'title'         => $trx === null ? 'Catat Angsuran' : ($revise ? 'Ubah ' : 'Ubah Draft ') . $trx['doc_no'],
            'trx'           => $trx,
            'values'        => $values,
            'action'        => $trx === null ? url('/transaksi/angsuran') : ($approved ? url('/transaksi/' . (int) $trx['id'] . '/ubah-tervalidasi') : ($revise ? url('/validasi/' . (int) $trx['id'] . '/ubah') : url('/transaksi/angsuran/' . (int) $trx['id']))),
            'version'       => $trx['updated_at'] ?? '',
            'revise'        => $revise,
            'approved'      => $approved,
            'warnings'      => $approved && $trx !== null ? ApprovedRevisionService::warnings($trx) : [],
            'formId'        => FormToken::issue(),
            'today'         => date('Y-m-d'),
        ]);
    }

    /**
     * @param array<string,mixed> $fixed
     * @return array{type:string,status:string,month:int,member:int,q:string,kind:string}
     */
    private function filters(Request $request, array $fixed): array
    {
        return [
            'type'   => (string) ($fixed['type'] ?? $request->query['type'] ?? ''),
            'status' => $request->queryStr('status'),
            'month'  => (int) ($request->query['bulan'] ?? 0),
            'member' => (int) ($request->query['anggota'] ?? 0),
            'q'      => clean_text($request->query['q'] ?? ''),
            'kind'   => $request->queryStr('jenis'),
        ];
    }

    /**
     * Anggota yang sedang disaring (untuk label di halaman), hanya bila dalam cakupan pengguna.
     * @param array<string,mixed> $user @param array<string,mixed> $filters
     * @return array<string,mixed>|null
     */
    private function filterMember(array $user, array $filters): ?array
    {
        return $filters['member'] > 0 ? Member::findScoped($user, (int) $filters['member']) : null;
    }

    /** @param array<string,mixed>|null $user */
    private function canCreate(?array $user): bool
    {
        return TransactionFlow::canRecord($user);
    }

    /** @param array<string,mixed>|null $user */
    private function requireRecorder(?array $user): void
    {
        if (!$this->canCreate($user)) {
            $this->abort(403);
        }
    }

    /**
     * @param array<string,mixed>|null $user @param array<string,mixed> $trx
     */
    private function isOwner(?array $user, array $trx): bool
    {
        return $user !== null && Gate::allows($user, 'transaction.create')
            && isset(self::SERVICE[$trx['type']]) && (int) $trx['created_by'] === (int) $user['id'];
    }

    /** @param array<string,mixed>|null $user @param array<string,mixed> $trx */
    private function requireOwner(?array $user, array $trx): void
    {
        if (!$this->isOwner($user, $trx)) {
            $this->abort(403);
        }
    }

    /**
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    private function findOr404(Request $request, ?array $user, int $id): array
    {
        $trx = Transaction::findScoped($user, $id);
        if ($trx === null) {
            if (Transaction::exists($id)) {
                AuditLog::record($request, $user, 'ACCESS_DENIED_SCOPE', 'transaction', $id, null, null, ['path' => $request->path]);
            }
            $this->abort(404);
        }
        return $trx;
    }
}
