<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Money as M;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Services\Exporter;

/** Expense claims & company expenses: submit → manager approval → accounts approval → payment (direct or via payroll). */
final class ExpenseController extends Controller
{
    private const SCOPE = ['branch' => 'branch_id', 'employee' => 'employee_id', 'owners' => ['created_by']];
    private const STATUSES = ['submitted' => 'Awaiting manager', 'manager_approved' => 'Awaiting accounts', 'accounts_approved' => 'Approved — to be paid', 'paid' => 'Paid', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];

    private function query(): array
    {
        [$w, $p] = Scope::where('x', self::SCOPE);
        $where = ['x.deleted_at IS NULL', $w];
        if (Request::str('mine') === '1') { $where[] = 'x.employee_id = ?'; $p[] = (int) Auth::employeeId(); }
        foreach (['status', 'category_id', 'branch_id', 'expense_type'] as $c) if (Request::str($c) !== '') { $where[] = "x.{$c} = ?"; $p[] = Request::str($c); }
        if (($f = Request::str('date_from')) !== '' && strtotime($f)) { $where[] = 'x.expense_date >= ?'; $p[] = $f; }
        if (($t = Request::str('date_to')) !== '' && strtotime($t)) { $where[] = 'x.expense_date <= ?'; $p[] = $t; }
        return ['FROM expenses x JOIN expense_categories c ON c.id = x.category_id LEFT JOIN employees e ON e.id = x.employee_id LEFT JOIN branches b ON b.id = x.branch_id WHERE ' . implode(' AND ', $where), $p];
    }

    public function index(): void
    {
        [$from, $p] = $this->query();
        [$rows, $total, $page, $per] = $this->paginate("SELECT x.*, c.name AS category, CONCAT(e.first_name, ' ', COALESCE(e.last_name,'')) AS emp, b.name AS branch", $from, $p, 'x.id DESC');
        $sum = DB::one("SELECT COALESCE(SUM(x.amount),0) total, COALESCE(SUM(CASE WHEN x.status IN ('submitted','manager_approved') THEN x.amount END),0) pending, COALESCE(SUM(CASE WHEN x.status = 'accounts_approved' THEN x.amount END),0) topay, COALESCE(SUM(CASE WHEN x.status = 'paid' THEN x.amount END),0) paid {$from}", $p);
        $kpis = '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">' . kpi_card('Total (filtered)', money_short($sum['total']), 'receipt') . kpi_card('Pending approval', money_short($sum['pending']), 'hourglass', 'amber') . kpi_card('Approved, unpaid', money_short($sum['topay']), 'clock', 'violet') . kpi_card('Paid', money_short($sum['paid']), 'circle-check', 'green') . '</div>';
        $body = data_table($rows, [
            'no' => ['Expense', fn($x) => '<span class="font-semibold">' . e($x['description']) . '</span><div class="text-xs text-ink-500">' . e($x['expense_no']) . ' · ' . e(fmt_date($x['expense_date'])) . '</div>'],
            'cat' => ['Category', fn($x) => e($x['category'])], 'who' => ['Employee / branch', fn($x) => e($x['emp'] ?: 'Company') . '<div class="text-xs text-ink-500">' . e($x['branch'] ?? '') . '</div>'],
            'amt' => ['Amount', fn($x) => '<strong>' . e(money($x['amount'])) . '</strong>'], 'status' => ['Status', fn($x) => badge($x['status'], self::STATUSES[$x['status']] ?? null)],
        ], fn($x) => '/expenses/' . $x['id'], 'exp', empty_state('No expenses', 'Submit claims with receipts for approval.', 'receipt', can('expenses.create') ? btn_link('New expense', '/expenses/create', 'plus', 'btn-primary') : '')) . ($rows ? pagination($total, $page, $per) : '');
        $filters = $this->select('status', self::STATUSES, 'Any status') . $this->select('category_id', DB::pairs('SELECT id, name FROM expense_categories ORDER BY name'), 'All categories') . (count($b = Scope::allowedBranches()) > 1 ? $this->select('branch_id', $b, 'All branches') : '') . $this->dateRange('date', 'Expense date');
        $tabs = $this->tabLinks(['all' => ['All', '/expenses'], 'mine' => ['My claims', '/expenses?mine=1'], 'submitted' => ['Awaiting manager', '/expenses?status=submitted'], 'manager_approved' => ['Awaiting accounts', '/expenses?status=manager_approved']], Request::str('mine') === '1' ? 'mine' : (Request::str('status') ?: 'all'));
        $this->list('Expenses & reimbursements', $body, ['tabs' => $tabs, 'before' => $kpis, 'filters' => $filters, 'actions' => export_menu('/expenses/export') . btn_link('Categories', '/expense-categories', 'tags') . (can('expenses.create') ? btn_link('New expense', '/expenses/create', 'plus', 'btn-primary') : ''), 'crumbs' => ['Expenses' => null]]);
    }

    public function create(): void
    {
        $company = can('expenses.approve_accounts');
        $fields = [];
        if ($company) $fields['expense_type'] = ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => ['employee_claim' => 'My reimbursement claim', 'company' => 'Company / branch expense'], 'default' => 'employee_claim'];
        $fields += [
            'category_id' => ['label' => 'Category', 'type' => 'select', 'required' => true],
            'expense_date' => ['label' => 'Expense date', 'type' => 'date', 'required' => true],
            'amount' => ['label' => 'Amount (₹)', 'type' => 'money', 'required' => true],
            'vendor' => ['label' => 'Vendor / payee'],
            'description' => ['label' => 'Description / purpose', 'type' => 'textarea', 'required' => true],
            'branch_id' => ['label' => 'Branch', 'type' => 'select', 'show_when' => 'expense_type=company'],
            'payment_mode' => ['label' => 'Reimburse via', 'type' => 'select', 'required' => true, 'options' => ['direct' => 'Direct bank transfer', 'payroll' => 'Next salary (payroll)'], 'default' => 'direct', 'show_when' => 'expense_type=employee_claim'],
            'receipt' => ['label' => 'Receipt / bill (PDF or image)', 'type' => 'file', 'col' => 'full'],
        ];
        $this->form('New expense', '/expenses', $fields, ['expense_date' => date('Y-m-d'), 'expense_type' => 'employee_claim'], ['optionsMap' => ['category_id' => DB::pairs('SELECT id, name FROM expense_categories WHERE is_active = 1 ORDER BY name'), 'branch_id' => Scope::allowedBranches()], 'submit' => 'Submit', 'back' => '/expenses', 'crumbs' => ['Expenses' => '/expenses', 'New' => null]]);
    }

    public function store(): void
    {
        $d = Validator::validate(Request::all(), ['expense_type' => 'nullable|in:employee_claim,company', 'category_id' => 'required|int|exists:expense_categories', 'expense_date' => 'required|date', 'amount' => 'required|money', 'vendor' => 'nullable|len:150', 'description' => 'required|len:1000', 'branch_id' => 'nullable|int', 'payment_mode' => 'nullable|in:direct,payroll']);
        $d['expense_type'] = $d['expense_type'] ?: 'employee_claim';
        if ($d['expense_type'] === 'company') Auth::authorize('expenses.approve_accounts');
        if ($d['expense_date'] > date('Y-m-d')) throw ValidationException::one('expense_date', 'Expense date cannot be in the future.');
        if (M::cmp($d['amount'], 0) <= 0) throw ValidationException::one('amount', 'Enter a positive amount.');
        $cat = DB::find('expense_categories', (int) $d['category_id']);
        $file = Request::file('receipt');
        if ((int) $cat['requires_receipt'] && !$file) throw ValidationException::one('receipt', 'A receipt is required for ' . $cat['name'] . ' expenses.');
        if ($d['expense_type'] === 'employee_claim') {
            $emp = \App\Services\AttendanceService::employeeForUser();
            $d['employee_id'] = $emp['id'];
            $d['branch_id'] = $emp['branch_id'];
            if ($cat['monthly_limit'] !== null) {
                $used = DB::value("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE employee_id = ? AND category_id = ? AND status NOT IN ('rejected','cancelled') AND deleted_at IS NULL AND DATE_FORMAT(expense_date, '%Y-%m') = ?", [$emp['id'], $cat['id'], substr($d['expense_date'], 0, 7)]);
                if (M::cmp(M::add($used, $d['amount']), $cat['monthly_limit']) > 0) throw ValidationException::one('amount', 'This exceeds the monthly ' . $cat['name'] . ' limit of ' . M::format($cat['monthly_limit']) . ' (already claimed ' . M::format($used) . ').');
            }
        } else {
            if (!$d['branch_id'] || !array_key_exists((int) $d['branch_id'], Scope::allowedBranches())) throw ValidationException::one('branch_id', 'Select the branch for this expense.');
            $d['payment_mode'] = 'direct';
        }
        $id = DB::transaction(function () use ($d, $file) {
            $status = $d['expense_type'] === 'company' ? 'manager_approved' : 'submitted';
            $id = DB::insert('expenses', $d + ['expense_no' => Numbering::next('expense', $d['expense_date']), 'receipt_file_id' => $file ? Files::store($file, 'receipts') : null, 'status' => $status, 'created_by' => Auth::id()]);
            Audit::log('create', 'expenses', $id, null, $d);
            if ($d['expense_type'] === 'employee_claim') {
                $mgr = Notifier::managerUserOf((int) $d['employee_id']);
                $mgr ? Notifier::send($mgr, 'approval_pending', 'Expense claim awaiting approval', M::format($d['amount']) . ' · ' . $d['description'], '/expenses/' . $id)
                    : Notifier::toPermission('expenses.approve_manager', 'approval_pending', 'Expense claim awaiting approval', M::format($d['amount']), '/expenses/' . $id, (int) $d['branch_id']);
            }
            return $id;
        });
        Response::success('Expense submitted.', '/expenses/' . $id);
    }

    private function find(int $id): array
    {
        [$w, $p] = Scope::where('x', self::SCOPE);
        return DB::one("SELECT x.*, c.name AS category, CONCAT(e.first_name, ' ', COALESCE(e.last_name,'')) AS emp, e.user_id AS emp_user, b.name AS branch, mu.name AS manager_name, au.name AS accounts_name
            FROM expenses x JOIN expense_categories c ON c.id = x.category_id LEFT JOIN employees e ON e.id = x.employee_id LEFT JOIN branches b ON b.id = x.branch_id LEFT JOIN users mu ON mu.id = x.manager_user_id LEFT JOIN users au ON au.id = x.accounts_user_id
            WHERE x.id = ? AND x.deleted_at IS NULL AND {$w}", [$id, ...$p]) ?? throw new HttpException(404);
    }

    public function show(int $id): void
    {
        $x = $this->find($id);
        $mine = (int) $x['employee_id'] === Auth::employeeId();
        $act = '';
        if ($x['status'] === 'submitted' && can('expenses.approve_manager') && !$mine) $act .= post_button('Approve', '/expenses/' . $id . '/action', 'btn-success', 'check', ['fields' => ['action' => 'approve_manager'], 'confirm' => 'Approve this claim?']);
        if ($x['status'] === 'manager_approved' && can('expenses.approve_accounts') && !$mine) $act .= post_button('Accounts approve', '/expenses/' . $id . '/action', 'btn-success', 'check-check', ['fields' => ['action' => 'approve_accounts'], 'confirm' => 'Approve for payment?']);
        if (in_array($x['status'], ['submitted', 'manager_approved'], true) && (can('expenses.approve_manager') || can('expenses.approve_accounts')) && !$mine) $act .= post_button('Reject', '/expenses/' . $id . '/action', 'btn-secondary', 'x', ['fields' => ['action' => 'reject'], 'confirm' => 'Reject this expense?', 'input' => 'remarks', 'required' => true]);
        if ($x['status'] === 'submitted' && $mine) $act .= post_button('Withdraw', '/expenses/' . $id . '/action', 'btn-ghost text-red-600', 'undo-2', ['fields' => ['action' => 'cancel'], 'confirm' => 'Withdraw this claim?']);
        $html = '<div class="grid gap-5 lg:grid-cols-3"><div class="card lg:col-span-2"><div class="card-body"><dl class="dl">'
            . implode('', array_map(fn($kv) => '<div><dt>' . e($kv[0]) . '</dt><dd>' . $kv[1] . '</dd></div>', [['Amount', '<strong>' . e(money($x['amount'])) . '</strong>'], ['Category', e($x['category'])], ['Date', e(fmt_date($x['expense_date']))], ['Employee', e($x['emp'] ?: 'Company expense')], ['Branch', e($x['branch'] ?? '—')], ['Vendor', e($x['vendor'] ?? '—')],
                ['Reimbursement', e(humanize($x['payment_mode']))], ['Status', badge($x['status'], self::STATUSES[$x['status']] ?? null)], ['Receipt', $x['receipt_file_id'] ? '<a class="link" target="_blank" rel="noopener" href="' . e(url('/expenses/' . $id . '/receipt')) . '">View receipt</a>' : '—']]))
            . '<div class="sm:col-span-2 lg:col-span-3"><dt>Description</dt><dd class="whitespace-pre-line">' . e($x['description']) . '</dd></div>' . ($x['rejection_reason'] ? '<div class="sm:col-span-2 lg:col-span-3"><dt>Rejection reason</dt><dd>' . e($x['rejection_reason']) . '</dd></div>' : '') . '</dl></div></div>'
            . '<div class="space-y-5"><div class="card"><div class="card-header"><h2 class="card-title">Approvals</h2></div><div class="card-body space-y-2 text-sm"><div class="flex justify-between"><span class="text-muted">Manager</span><span>' . e($x['manager_name'] ? $x['manager_name'] . ' · ' . fmt_date($x['manager_action_at']) : '—') . '</span></div>'
            . '<div class="flex justify-between"><span class="text-muted">Accounts</span><span>' . e($x['accounts_name'] ? $x['accounts_name'] . ' · ' . fmt_date($x['accounts_action_at']) : '—') . '</span></div><div class="flex justify-between"><span class="text-muted">Paid</span><span>' . e($x['paid_at'] ? fmt_date($x['paid_at']) . ' · ' . $x['payment_reference'] : ($x['payroll_id'] ? 'Included in payroll' : '—')) . '</span></div></div></div>';
        if ($x['status'] === 'accounts_approved' && $x['payment_mode'] !== 'payroll' && can('expenses.pay')) {
            $html .= '<div class="card"><div class="card-header"><h2 class="card-title">Record payment</h2></div><div class="card-body"><form method="post" action="' . e(url('/expenses/' . $id . '/action')) . '" data-ajax data-on-success="reload" class="space-y-3">' . csrf_field() . '<input type="hidden" name="action" value="pay">'
                . form_field('paid_at', ['label' => 'Paid on', 'type' => 'date', 'required' => true, 'col' => 'full'], date('Y-m-d')) . form_field('payment_reference', ['label' => 'Payment reference', 'required' => true, 'col' => 'full']) . '<button class="btn-primary w-full" type="submit">Mark paid</button></form></div></div>';
        }
        $html .= '</div></div>';
        View::show('generic/list', ['title' => $x['expense_no'], 'subtitle' => $x['description'], 'actions' => $act, 'body' => '', 'before' => $html, 'crumbs' => ['Expenses' => '/expenses', $x['expense_no'] => null]]);
    }

    public function action(int $id): void
    {
        $x = $this->find($id);
        $a = Request::str('action');
        $mine = (int) $x['employee_id'] === Auth::employeeId() || (int) $x['created_by'] === Auth::id();
        DB::transaction(function () use ($x, $a, $mine, $id) {
            $now = date('Y-m-d H:i:s');
            switch ($a) {
                case 'approve_manager':
                    Auth::authorize('expenses.approve_manager');
                    if ($x['status'] !== 'submitted' || $mine) throw ValidationException::one('action', 'Not available.');
                    DB::update('expenses', ['status' => 'manager_approved', 'manager_user_id' => Auth::id(), 'manager_action_at' => $now], 'id = ?', [$id]);
                    Notifier::toPermission('expenses.approve_accounts', 'approval_pending', 'Expense awaiting accounts approval', $x['expense_no'] . ' · ' . M::format($x['amount']), '/expenses/' . $id);
                    break;
                case 'approve_accounts':
                    Auth::authorize('expenses.approve_accounts');
                    if ($x['status'] !== 'manager_approved' || $mine) throw ValidationException::one('action', 'Not available.');
                    DB::update('expenses', ['status' => 'accounts_approved', 'accounts_user_id' => Auth::id(), 'accounts_action_at' => $now], 'id = ?', [$id]);
                    if ($x['employee_id']) DB::query('INSERT IGNORE INTO reimbursements (expense_id, employee_id, amount, mode, status, created_by) VALUES (?, ?, ?, ?, \'pending\', ?)', [$id, $x['employee_id'], $x['amount'], $x['payment_mode'] ?: 'direct', Auth::id()]);
                    break;
                case 'reject':
                    if (!Auth::can('expenses.approve_manager') && !Auth::can('expenses.approve_accounts')) throw new HttpException(403);
                    if (!in_array($x['status'], ['submitted', 'manager_approved'], true) || $mine) throw ValidationException::one('action', 'Not available.');
                    $r = Request::str('remarks');
                    if ($r === '') throw ValidationException::one('remarks', 'Give a reason.');
                    DB::update('expenses', ['status' => 'rejected', 'rejection_reason' => $r], 'id = ?', [$id]);
                    break;
                case 'cancel':
                    if (!$mine || $x['status'] !== 'submitted') throw ValidationException::one('action', 'Not available.');
                    DB::update('expenses', ['status' => 'cancelled'], 'id = ?', [$id]);
                    break;
                case 'pay':
                    Auth::authorize('expenses.pay');
                    if ($x['status'] !== 'accounts_approved' || $x['payment_mode'] === 'payroll') throw ValidationException::one('action', 'Not available.');
                    $d = Validator::validate(Request::all(), ['paid_at' => 'required|date', 'payment_reference' => 'required|len:100']);
                    DB::update('expenses', $d + ['status' => 'paid'], 'id = ?', [$id]);
                    DB::query("UPDATE reimbursements SET status = 'paid', paid_at = ?, payment_reference = ? WHERE expense_id = ?", [$d['paid_at'], $d['payment_reference'], $id]);
                    break;
                default:
                    throw ValidationException::one('action', 'Unknown action.');
            }
            Audit::log('expense_' . $a, 'expenses', $id, ['status' => $x['status']], Request::only(['remarks', 'payment_reference']));
        });
        if ($x['emp_user'] && in_array($a, ['approve_accounts', 'reject', 'pay'], true)) Notifier::send((int) $x['emp_user'], 'approval_pending', 'Expense ' . $x['expense_no'] . ' ' . ($a === 'reject' ? 'rejected' : ($a === 'pay' ? 'paid' : 'approved')), Request::str('remarks'), '/expenses/' . $id);
        Response::success('Expense updated.', '/expenses/' . $id);
    }

    public function receipt(int $id): void
    {
        $x = $this->find($id);
        if (!$x['receipt_file_id']) throw new HttpException(404);
        Audit::log('document_view', 'expenses', $id);
        Files::serve((int) $x['receipt_file_id']);
    }

    public function export(): void
    {
        [$from, $p] = $this->query();
        $rows = [];
        foreach (DB::query("SELECT x.*, c.name AS category, CONCAT(e.first_name, ' ', COALESCE(e.last_name,'')) AS emp, b.name AS branch {$from} ORDER BY x.expense_date DESC LIMIT 20000", $p) as $x) {
            $rows[] = [$x['expense_no'], $x['expense_date'], $x['category'], $x['emp'], $x['branch'], $x['vendor'], $x['description'], $x['amount'], $x['status'], $x['payment_mode'], $x['payment_reference']];
        }
        Audit::log('export', 'expenses', null, null, ['rows' => count($rows)]);
        Exporter::send(Request::str('format', 'xlsx'), 'Expenses', ['No.', 'Date', 'Category', 'Employee', 'Branch', 'Vendor', 'Description', 'Amount', 'Status', 'Mode', 'Reference'], $rows);
    }
}
