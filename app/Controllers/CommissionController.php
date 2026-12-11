<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Money as M;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\CommissionService;
use App\Services\Exporter;
use App\Services\LoanService;

final class CommissionController extends Controller
{
    private const PARTIES = ['bank' => 'Bank / NBFC', 'dsa' => 'DSA', 'dealer' => 'Dealer', 'distributor' => 'Distributor', 'employee' => 'Employee', 'team_leader' => 'Team leader', 'branch' => 'Branch'];
    private const STATUSES = ['calculated' => 'Calculated', 'approved' => 'Approved', 'partially_received' => 'Partially received', 'received' => 'Received', 'in_payout' => 'In payout', 'paid' => 'Paid', 'reversed' => 'Reversed', 'cancelled' => 'Cancelled'];

    private function query(): array
    {
        [$w, $p] = Scope::where('la', LoanService::SCOPE);
        $where = [$w];
        foreach (['direction', 'party_type', 'status'] as $c) if (Request::str($c) !== '') { $where[] = "c.{$c} = ?"; $p[] = Request::str($c); }
        if (($q = Request::str('q')) !== '') { $where[] = '(c.commission_no LIKE ? OR c.party_name LIKE ? OR la.application_no LIKE ?)'; array_push($p, ...array_fill(0, 3, $this->like($q))); }
        if (($f = Request::str('date_from')) !== '' && strtotime($f)) { $where[] = 'c.disbursement_date >= ?'; $p[] = $f; }
        if (($t = Request::str('date_to')) !== '' && strtotime($t)) { $where[] = 'c.disbursement_date <= ?'; $p[] = $t; }
        return ['FROM commissions c JOIN loan_applications la ON la.id = c.loan_application_id WHERE ' . implode(' AND ', $where), $p];
    }

    public function index(): void
    {
        [$from, $p] = $this->query();
        [$rows, $total, $page, $per] = $this->paginate('SELECT c.*, la.application_no', $from, $p, 'c.id DESC');
        $sum = DB::one("SELECT COALESCE(SUM(CASE WHEN c.direction = 'receivable' AND c.status NOT IN ('reversed','cancelled') THEN c.net_amount - c.received_amount END),0) recv,
                COALESCE(SUM(CASE WHEN c.direction = 'receivable' THEN c.received_amount END),0) got,
                COALESCE(SUM(CASE WHEN c.direction = 'payable' AND c.status IN ('calculated','approved','in_payout') THEN c.net_amount END),0) pay,
                SUM(c.status = 'calculated') pending {$from}", $p);
        $kpis = '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">' . kpi_card('Receivable outstanding', money_short($sum['recv']), 'arrow-down-left', 'sky') . kpi_card('Received from lenders', money_short($sum['got']), 'circle-check', 'green')
            . kpi_card('Payable (unpaid)', money_short($sum['pay']), 'arrow-up-right', 'amber') . kpi_card('Awaiting approval', (string) (int) $sum['pending'], 'hourglass', 'violet', '', '/commissions?status=calculated') . '</div>';
        $body = data_table($rows, [
            'no' => ['Commission', fn($c) => '<span class="font-semibold">' . e($c['commission_no']) . '</span><div class="text-xs text-ink-500">' . e($c['application_no']) . ' · ' . e(fmt_date($c['disbursement_date'])) . '</div>'],
            'party' => ['Party', fn($c) => e($c['party_name']) . '<div class="text-xs text-ink-500">' . e(self::PARTIES[$c['party_type']]) . '</div>'],
            'dir' => ['Direction', fn($c) => $c['direction'] === 'receivable' ? badge('info', 'Receivable') : badge('pending', 'Payable')],
            'base' => ['Base', fn($c) => e(money_short($c['base_amount']))],
            'net' => ['Net', fn($c) => '<strong>' . e(money($c['net_amount'])) . '</strong>' . ($c['direction'] === 'receivable' && !M::isZero($c['received_amount']) ? '<div class="text-xs text-emerald-700">Recd ' . e(money($c['received_amount'])) . '</div>' : '')],
            'status' => ['Status', fn($c) => badge($c['status'], self::STATUSES[$c['status']])],
        ], fn($c) => '/commissions/' . $c['id'], 'cm', empty_state('No commissions yet', 'Commissions are calculated from recorded disbursements using commission rules.', 'badge-indian-rupee')) . ($rows ? pagination($total, $page, $per) : '');
        $filters = $this->search('Commission no., party, application') . $this->select('direction', ['receivable' => 'Receivable', 'payable' => 'Payable'], 'Both directions') . $this->select('party_type', self::PARTIES, 'All parties') . $this->select('status', self::STATUSES, 'Any status') . $this->dateRange('date', 'Disbursed');
        $this->list('Commissions', $body, ['before' => $kpis, 'filters' => $filters, 'actions' => export_menu('/commissions/export') . (can('commissions.configure') ? btn_link('Rules', '/commission-rules', 'percent') : '') . (can('payouts.view') ? btn_link('Payouts', '/payouts', 'wallet') : ''), 'crumbs' => ['Commissions' => null]]);
    }

    private function submission(int $id): array
    {
        $bs = DB::one('SELECT bs.*, b.name AS bank, la.application_no FROM bank_submissions bs JOIN bank_partners b ON b.id = bs.bank_partner_id JOIN loan_applications la ON la.id = bs.loan_application_id WHERE bs.id = ?', [$id]) ?? throw new HttpException(404);
        Scope::assert('loan_applications', (int) $bs['loan_application_id'], LoanService::SCOPE);
        return $bs;
    }

    public function preview(int $submissionId): void
    {
        $bs = $this->submission($submissionId);
        $rows = CommissionService::preview($bs);
        $body = data_table($rows, [
            'p' => ['Party', fn($o) => e($o['party_name']) . '<div class="text-xs text-ink-500">' . e(self::PARTIES[$o['party_type']] . ' · ' . $o['direction']) . '</div>'],
            'r' => ['Rule', fn($o) => isset($o['rule_snapshot']) ? '<span class="text-xs">' . e($o['rule_snapshot']) . '</span>' : '<span class="text-xs text-amber-700">' . e($o['note']) . '</span>'],
            'g' => ['Gross', fn($o) => isset($o['gross_amount']) ? e(money($o['gross_amount'])) : '—'],
            't' => ['TDS', fn($o) => isset($o['tds_amount']) ? e(money($o['tds_amount'])) : '—'],
            'n' => ['Net', fn($o) => isset($o['net_amount']) ? '<strong>' . e(money($o['net_amount'])) . '</strong>' : '—'],
            's' => ['', fn($o) => !empty($o['exists']) ? badge('active', 'Already created') : (isset($o['rule_id']) ? badge('pending', 'Will create') : '')],
        ]);
        $creatable = count(array_filter($rows, fn($o) => isset($o['rule_id']) && !$o['exists'] && !M::isZero($o['gross_amount'])));
        $actions = $creatable ? post_button("Create {$creatable} commission record(s)", '/commissions/calculate/' . $submissionId, 'btn-primary', 'calculator', ['confirm' => 'Create these commission records? Each stores a snapshot of the rule used.']) : '';
        $this->list('Commission preview', $body, ['subtitle' => $bs['application_no'] . ' · ' . $bs['bank'] . ' · disbursed ' . M::format($bs['disbursed_amount']) . ' on ' . fmt_date($bs['disbursement_date']), 'actions' => $actions,
            'crumbs' => ['Loan applications' => '/loans', $bs['application_no'] => '/loans/' . $bs['loan_application_id'], 'Commission preview' => null]]);
    }

    public function calculate(int $submissionId): void
    {
        $bs = $this->submission($submissionId);
        $n = CommissionService::calculate($bs);
        Response::success($n ? "{$n} commission record(s) created." : 'No new commissions to create.', '/loans/' . $bs['loan_application_id']);
    }

    public function show(int $id): void
    {
        $c = DB::one('SELECT c.*, la.application_no, b.name AS bank, ap.name AS approved_name, cr.name AS created_name FROM commissions c JOIN loan_applications la ON la.id = c.loan_application_id JOIN bank_submissions bs ON bs.id = c.bank_submission_id JOIN bank_partners b ON b.id = bs.bank_partner_id LEFT JOIN users ap ON ap.id = c.approved_by LEFT JOIN users cr ON cr.id = c.created_by WHERE c.id = ?', [$id]) ?? throw new HttpException(404);
        Scope::assert('loan_applications', (int) $c['loan_application_id'], LoanService::SCOPE);
        View::show('finance/commission', ['title' => $c['commission_no'], 'c' => $c, 'parties' => self::PARTIES, 'statuses' => self::STATUSES,
            'receipts' => DB::all('SELECT r.*, u.name AS by_name FROM commission_receipts r LEFT JOIN users u ON u.id = r.recorded_by WHERE r.commission_id = ? ORDER BY r.received_on', [$id]),
            'adjustments' => DB::all('SELECT a.*, u.name AS by_name, ap.name AS approved_name FROM commission_adjustments a LEFT JOIN users u ON u.id = a.created_by LEFT JOIN users ap ON ap.id = a.approved_by WHERE a.commission_id = ? ORDER BY a.id DESC', [$id]),
            'payouts' => DB::all('SELECT p.*, pi.net_amount AS item_net FROM payout_items pi JOIN payouts p ON p.id = pi.payout_id WHERE pi.commission_id = ? ORDER BY p.id DESC', [$id]),
            'outstanding' => $c['direction'] === 'payable' ? CommissionService::outstanding($c) : M::sub($c['net_amount'], $c['received_amount']),
            'crumbs' => ['Commissions' => '/commissions', $c['commission_no'] => null]]);
    }

    private function guard(int $id): array
    {
        $c = DB::find('commissions', $id) ?? throw new HttpException(404);
        Scope::assert('loan_applications', (int) $c['loan_application_id'], LoanService::SCOPE);
        return $c;
    }

    public function approve(int $id): void
    {
        $this->guard($id);
        CommissionService::approve($id);
        Response::success('Commission approved.', '/commissions/' . $id);
    }

    public function receipt(int $id): void
    {
        $this->guard($id);
        $d = Validator::validate(Request::all(), ['amount' => 'required|money', 'received_on' => 'required|date', 'reference' => 'required|len:100', 'remarks' => 'nullable|len:500']);
        if ($d['received_on'] > date('Y-m-d')) throw ValidationException::one('received_on', 'Date cannot be in the future.');
        $fid = ($f = Request::file('file')) ? Files::store($f, 'commission-receipts') : null;
        CommissionService::receipt($id, $d, $fid);
        Response::success('Receipt recorded.', '/commissions/' . $id);
    }

    public function adjust(int $id): void
    {
        $this->guard($id);
        $d = Validator::validate(Request::all(), ['type' => 'required|in:adjustment,reversal,clawback', 'amount' => 'nullable|decimal', 'reason' => 'required|len:500']);
        if ($d['type'] !== 'reversal' && ($d['amount'] === null || $d['amount'] === '')) throw ValidationException::one('amount', 'Enter the adjustment amount (negative to reduce).');
        CommissionService::requestAdjustment($id, $d['type'], (string) ($d['amount'] ?? '0'), $d['reason']);
        Response::success('Adjustment submitted for approval.', '/commissions/' . $id);
    }

    public function reviewAdjustment(int $id): void
    {
        $a = DB::find('commission_adjustments', $id) ?? throw new HttpException(404);
        $this->guard((int) $a['commission_id']);
        CommissionService::reviewAdjustment($id, Request::str('decision') === 'approve', Request::str('remarks') ?: null);
        Response::success('Adjustment reviewed.', '/commissions/' . $a['commission_id']);
    }

    public function export(): void
    {
        [$from, $p] = $this->query();
        $rows = [];
        foreach (DB::query('SELECT c.*, la.application_no ' . $from . ' ORDER BY c.id DESC LIMIT 20000', $p) as $c) {
            $rows[] = [$c['commission_no'], $c['application_no'], $c['disbursement_date'], $c['direction'], self::PARTIES[$c['party_type']], $c['party_name'], $c['base_amount'], $c['gross_amount'], $c['tds_amount'], $c['adjustments_total'], $c['net_amount'], $c['received_amount'], $c['status'], $c['rule_snapshot']];
        }
        \App\Core\Audit::log('export', 'commissions', null, null, ['rows' => count($rows)]);
        Exporter::send(Request::str('format', 'xlsx'), 'Commissions', ['No.', 'Application', 'Disbursed on', 'Direction', 'Party type', 'Party', 'Base', 'Gross', 'TDS', 'Adjustments', 'Net', 'Received', 'Status', 'Rule snapshot'], $rows);
    }
}
