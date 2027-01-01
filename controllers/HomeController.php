<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Gate;
use App\Core\Request;
use App\Core\Response;
use App\Models\Dashboard;
use App\Models\Transaction;
use App\Models\Validation;
use App\Services\Auth;
use App\Services\Scope;
use App\Services\ValidationService;

/**
 * Dashboard per peran. Cakupan data mengikuti peran, dan ditegakkan di query (Scope), bukan di tampilan:
 *   Superadmin       : seluruh koperasi (+ antrean validasi, integritas);
 *   Ketua Regu       : regu yang dipimpin (+ pekerjaan sendiri);
 *   Anggota          : dirinya sendiri (tampilan ringkas: saldo tabungan, sisa pinjaman, bunga diperoleh).
 * Purwati (Head + Ketua Regu) mendapat tampilan global ditambah bagian "Regu Saya".
 */
final class HomeController extends BaseController
{
    private const SHORT_MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** @param array<string,string> $params */
    public function index(Request $request, array $params = []): Response
    {
        $user  = Auth::user();
        $level = Scope::level($user, 'transaction');
        if ($level === Scope::SELF) {
            return $this->memberDashboard($request, $user);
        }
        $d = [
            'title'  => 'Dashboard',
            'level'  => $level,
            'period' => Dashboard::activePeriod(),
            'month'  => month_label(\App\Services\MonthClose::horizon()),   // bulan setoran berjalan (ikut penutupan bulan)
            'charts' => true,
            'recent' => Dashboard::recent($user, 6),
            'blocks' => [],
        ];

        if ($level === Scope::ALL || $level === Scope::TEAM) {
            $d['overdue'] = \App\Services\OverdueService::panel($user, 10);
        }
        // Pengingat jatuh tempo: hanya Superadmin (dicek di layanan, bukan hanya di tampilan).
        if (Gate::allows($user, 'due.notify')) {
            $d['due'] = \App\Services\DueNotificationService::forUser($user);
        }
        if ($level !== Scope::NONE) {
            $d['announcements'] = \App\Services\AnnouncementService::latestFor($user, 3);
        }

        $flow = Dashboard::monthly($user);
        $d['flowCharts'] = $this->flowCharts($flow);

        if ($level === Scope::ALL) {
            $d['summary'] = Dashboard::summary();
            $d['teams']   = Dashboard::teams();
            // Cadangan per regu = "Cadangan N%" di Report Pembagian Bunga (sumber yang sama), bukan persen x pokok pinjaman.
            $reserve = \App\Services\ProfitReport::reserveByTeam(null);
            foreach ($d['teams'] as &$tm) {
                $tm['reserve_pct']    = $reserve['pct'];
                $tm['reserve_amount'] = $reserve['teams'][$tm['id']] ?? 0;
            }
            unset($tm);
            $d['reserveTotal'] = $reserve;
            $d['teamChart'] = $this->teamChart($d['teams']);
            $d['splitChart'] = $this->splitChart($d['summary']);
            if (\App\Services\CashPositionService::canView($user)) {
                $d['cashPos'] = \App\Services\CashPositionService::summary($user, (int) $d['summary']['kas_tersedia']);
            }
            if (Gate::allows($user, 'transaction.validate')) {
                $q = Validation::summary();
                $d['queue'] = ['n' => array_sum(array_column($q, 'n')), 'sum' => array_sum(array_column($q, 'sum'))];
            }
            if (Gate::allows($user, 'audit.view')) {
                $d['issues'] = Dashboard::integrityIssues();
            }
        }

        if (Gate::allows($user, 'transaction.view.team') && ($user['team_id'] ?? null) !== null) {
            $members = Dashboard::teamMembers((int) $user['team_id']);
            $d['team'] = [
                'name'        => (string) (\App\Core\Database::select('SELECT name FROM team_leaders WHERE id = ?', [(int) $user['team_id']])[0]['name'] ?? ''),
                'members'     => $members,
                'count'       => count(array_filter($members, static fn (array $m): bool => $m['status'] === 'AKTIF')),
                'savings'     => array_sum(array_column($members, 'savings')),
                'outstanding' => array_sum(array_column($members, 'outstanding')),
                'overdue'     => array_sum(array_column($members, 'overdue')),
                'chart'       => $this->membersChart($members),
                'work'        => Dashboard::ownWork((int) $user['id']),
                'finance'     => \App\Services\TeamFinance::summary((int) $user['team_id']),
                'coop'        => \App\Services\TeamFinance::cooperative(),   // agregat SELURUH koperasi, bukan hanya regu ini
                'reserve'     => (static function (int $teamId): array {
                    $r = \App\Services\ProfitReport::reserveByTeam($teamId);
                    return ['pct' => $r['pct'], 'amount' => (int) ($r['teams'][$teamId] ?? 0)];
                })((int) $user['team_id']),
            ];
        }

        return $this->view($request, 'home', $d);
    }

    /**
     * Dashboard Anggota: sengaja ringkas, tiga angka milik anggota itu sendiri (saldo tabungan, sisa pinjaman, bunga diperoleh) dan dua grafik dirinya.
     * Kartu rincian pinjaman dan tabungan dicetak dari menu Laporan. Cakupan tetap dari akun (member_id), bukan dari masukan.
     *
     * @param array<string,mixed>|null $user
     */
    private function memberDashboard(Request $request, ?array $user): Response
    {
        $d = [
            'title'  => 'Dashboard',
            'level'  => Scope::SELF,
            'period' => Dashboard::activePeriod(),
            'month'  => month_label(\App\Services\MonthClose::horizon()),   // bulan setoran berjalan (ikut penutupan bulan)
        ];
        $memberId = (int) ($user['member_id'] ?? 0);
        if ($memberId > 0) {
            $d['charts']     = true;
            $d['flowCharts'] = $this->flowCharts(Dashboard::monthly($user));   // dicakup ke anggota ini di query (Scope), bukan di tampilan
            $d['me'] = Dashboard::member($memberId);
            // Bunga yang diperoleh anggota ini (bagi hasil penabung + peminjam, sesudah cadangan) pada periode aktif; hanya angka dirinya.
            $detail = \App\Services\ProfitReport::memberDetail($user, $memberId, \App\Services\ReportService::filters([], $user));
            $d['me']['interest'] = $detail === null ? null : [
                'total'    => (int) $detail['sum']['total'],
                'saver'    => (int) $detail['sum']['saver'],
                'borrower' => (int) $detail['sum']['borrower'],
                'final'    => $detail['data']['source'] === \App\Services\ProfitReport::SOURCE_SNAPSHOT && $detail['data']['voided'] === null,
            ];
        }
        return $this->view($request, 'home', $d);
    }

    // ------------------------------------------------------------------ grafik

    /**
     * Spesifikasi grafik: dibaca skrip charts.js dari atribut data. Seri memakai nomor "slot" warna
     * (urutan tetap), bukan kode warna; kode warnanya ada di CSS. Null bila tidak ada angka untuk digambar.
     *
     * @param array<int,string> $labels
     * @param array<int,array{label:string,data:array<int,int>,slot:int}> $series
     * @return array<string,mixed>|null
     */
    private function chart(string $id, string $title, string $type, array $labels, array $series, bool $horizontal = false, string $note = ''): ?array
    {
        $any = false;
        foreach ($series as $s) {
            foreach ($s['data'] as $v) {
                if ($v !== 0) {
                    $any = true;
                }
            }
        }
        return $any ? ['id' => $id, 'title' => $title, 'type' => $type, 'labels' => $labels, 'series' => $series, 'horizontal' => $horizontal, 'note' => $note] : null;
    }

    /**
     * @param array{months:array<int,array<string,mixed>>,base:int} $flow
     * @return array{flow:?array<string,mixed>,growth:?array<string,mixed>}
     */
    private function flowCharts(array $flow): array
    {
        $labels = array_map(static fn (array $m): string => self::SHORT_MONTHS[(int) substr($m['month'], 5, 2) - 1] . ' ' . substr($m['month'], 2, 2), $flow['months']);
        $running = $flow['base'];
        $growth = [];
        foreach ($flow['months'] as $m) {
            $running += $m['tabungan'];
            $growth[] = $running;
        }
        return [
            'flow' => $this->chart('flow', 'Arus per bulan', 'bar', $labels, [
                ['label' => 'Tabungan', 'data' => array_column($flow['months'], 'simpanan'), 'slot' => 1],
                ['label' => 'Angsuran', 'data' => array_column($flow['months'], 'angsuran'), 'slot' => 2],
                ['label' => 'Pencairan pinjaman', 'data' => array_column($flow['months'], 'pencairan'), 'slot' => 3],
            ], false, 'Transaksi disetujui, bersih dari koreksi.'),
            'growth' => $this->chart('growth', 'Saldo tabungan', 'line', $labels, [['label' => 'Saldo tabungan', 'data' => $growth, 'slot' => 1]], false, 'Akhir tiap bulan.'),
        ];
    }

    /** @param array<int,array<string,mixed>> $teams */
    private function teamChart(array $teams): ?array
    {
        return $this->chart('teams', 'Tabungan dan sisa pinjaman per regu', 'bar', array_column($teams, 'name'), [
            ['label' => 'Tabungan', 'data' => array_map('intval', array_column($teams, 'savings')), 'slot' => 1],
            ['label' => 'Sisa pinjaman', 'data' => array_map('intval', array_column($teams, 'outstanding')), 'slot' => 2],
        ], true);
    }

    /** @param array<string,int> $summary */
    private function splitChart(array $summary): ?array
    {
        return $this->chart('split', 'Kas dan piutang', 'doughnut', ['Kas tersedia', 'Piutang beredar'], [
            ['label' => 'Dana koperasi', 'data' => [max(0, $summary['kas_tersedia']), max(0, $summary['piutang_beredar'])], 'slot' => 1],
        ], false, 'Dana yang ada di kas dibandingkan dengan yang sedang dipinjam.');
    }

    /** @param array<int,array<string,mixed>> $members */
    private function membersChart(array $members): ?array
    {
        $top = array_slice($members, 0, 10);
        return $this->chart('members', 'Tabungan anggota (10 terbesar)', 'bar', array_column($top, 'name'), [
            ['label' => 'Tabungan', 'data' => array_map('intval', array_column($top, 'savings')), 'slot' => 1],
        ], true);
    }
}
