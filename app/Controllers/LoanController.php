<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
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
use App\Services\Exporter;
use App\Services\LeadService;
use App\Services\LoanService;
use App\Services\Recent;

final class LoanController extends Controller
{
    private function find(int $id): array
    {
        [$w, $p] = Scope::where('la', LoanService::SCOPE);
        return DB::one("SELECT la.*, ws.name AS stage, ws.code AS stage_code, ws.color, ws.is_terminal, c.name AS customer, c.mobile, c.email, c.customer_code, lp.name AS product, b.name AS branch,
                so.name AS sales_owner, pe.name AS processor, dsa.name AS dsa, dl.showroom_name AS dealer, l.lead_code, CONCAT(v.make, ' ', v.model, ' ', COALESCE(v.variant,'')) AS vehicle, v.registration_number, v.manufacturing_year, v.vehicle_value
            FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id JOIN customers c ON c.id = la.customer_id JOIN loan_products lp ON lp.id = la.loan_product_id
            LEFT JOIN branches b ON b.id = la.branch_id LEFT JOIN users so ON so.id = la.sales_owner_id LEFT JOIN users pe ON pe.id = la.processing_executive_id
            LEFT JOIN dsa_partners dsa ON dsa.id = la.dsa_partner_id LEFT JOIN dealers dl ON dl.id = la.dealer_id LEFT JOIN leads l ON l.id = la.lead_id LEFT JOIN vehicles v ON v.id = la.vehicle_id
            WHERE la.id = ? AND la.deleted_at IS NULL AND {$w}", [$id, ...$p]) ?? throw new HttpException(404);
    }

    private function query(): array
    {
        [$w, $p] = Scope::where('la', LoanService::SCOPE);
        $where = ['la.deleted_at IS NULL', $w];
        if (($q = Request::str('q')) !== '') { $where[] = '(la.application_no LIKE ? OR c.name LIKE ? OR c.mobile LIKE ? OR la.id IN (SELECT loan_application_id FROM bank_submissions WHERE bank_reference_no LIKE ?))'; array_push($p, ...array_fill(0, 4, $this->like($q))); }
        foreach (['stage_id', 'loan_product_id', 'branch_id', 'sales_owner_id', 'processing_executive_id', 'dsa_partner_id', 'dealer_id'] as $c) if (Request::str($c) !== '') { $where[] = "la.{$c} = ?"; $p[] = Request::str($c); }
        if (Request::int('bank_partner_id')) { $where[] = 'la.id IN (SELECT loan_application_id FROM bank_submissions WHERE bank_partner_id = ?)'; $p[] = Request::int('bank_partner_id'); }
        if (Request::str('open') === '1') $where[] = 'ws.is_terminal = 0';
        if (($f = Request::str('date_from')) !== '' && strtotime($f)) { $where[] = 'la.created_at >= ?'; $p[] = $f; }
        if (($t = Request::str('date_to')) !== '' && strtotime($t)) { $where[] = 'la.created_at < ?'; $p[] = date('Y-m-d', strtotime($t . ' +1 day')); }
        return ['FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id JOIN customers c ON c.id = la.customer_id JOIN loan_products lp ON lp.id = la.loan_product_id LEFT JOIN users so ON so.id = la.sales_owner_id WHERE ' . implode(' AND ', $where), $p];
    }

    private function filters(): string
    {
        return $this->search('Application no., customer, mobile, bank ref') . $this->select('stage_id', DB::pairs("SELECT id, name FROM workflow_stages WHERE entity = 'application' ORDER BY sort_order"), 'All stages')
            . $this->select('loan_product_id', DB::pairs('SELECT id, name FROM loan_products WHERE deleted_at IS NULL ORDER BY name'), 'All products') . $this->select('bank_partner_id', DB::pairs('SELECT id, name FROM bank_partners WHERE deleted_at IS NULL ORDER BY name'), 'All lenders')
            . (count($b = Scope::allowedBranches()) > 1 ? $this->select('branch_id', $b, 'All branches') : '') . $this->dateRange('date', 'Created');
    }

    public function index(): void
    {
        [$from, $p] = $this->query();
        [$rows, $total, $page, $per] = $this->paginate('SELECT la.*, ws.name AS stage, ws.color, c.name AS customer, c.mobile, lp.name AS product, so.name AS owner', $from, $p, 'la.id DESC');
        $body = data_table($rows, [
            'app' => ['Application', fn($r) => '<span class="font-semibold">' . e($r['application_no']) . '</span><div class="text-xs text-ink-500">' . e(fmt_date($r['created_at'])) . '</div>'],
            'cust' => ['Customer', fn($r) => e($r['customer']) . '<div class="text-xs text-ink-500">' . e($r['mobile']) . '</div>'],
            'prod' => ['Product', fn($r) => e($r['product'])],
            'amt' => ['Requested', fn($r) => e(money_short($r['requested_amount']))],
            'disb' => ['Disbursed', fn($r) => $r['disbursed_amount'] ? '<span class="font-semibold text-emerald-700">' . e(money_short($r['disbursed_amount'])) . '</span>' : '—'],
            'stage' => ['Stage', fn($r) => stage_badge($r['stage'], $r['color'])],
            'owner' => ['Owner', fn($r) => e($r['owner'] ?? '—')],
        ], fn($r) => '/loans/' . $r['id'], 'loans', empty_state('No loan applications', 'Convert a qualified lead or create an application directly.', 'file-text', can('loans.create') ? btn_link('New application', '/loans/create', 'plus', 'btn-primary') : '')) . ($rows ? pagination($total, $page, $per) : '');
        $actions = btn_link('Board', '/loans/board' . Request::queryWith(['page' => null]), 'kanban') . btn_link('Compare lenders', '/lenders/compare', 'scale') . (can('loans.export') ? export_menu('/loans/export') : '') . (can('loans.create') ? btn_link('New application', '/loans/create', 'plus', 'btn-primary') : '');
        $this->list('Loan applications', $body, ['subtitle' => number_format($total) . ' applications', 'actions' => $actions, 'filters' => $this->filters(), 'crumbs' => ['Loan applications' => null]]);
    }

    public function board(): void
    {
        [$from, $p] = $this->query();
        $stages = DB::all("SELECT * FROM workflow_stages WHERE entity = 'application' AND is_active = 1 ORDER BY sort_order");
        $rows = DB::all('SELECT la.*, c.name AS customer, so.name AS owner ' . $from . ' ORDER BY la.id DESC LIMIT 600', $p);
        $by = [];
        foreach ($rows as $r) $by[$r['stage_id']][] = $r;
        $canMove = can('loans.stage');
        $html = '<div class="flex gap-3 overflow-x-auto pb-4" data-kanban>';
        foreach ($stages as $s) {
            $html .= '<div class="kanban-col" data-stage-id="' . (int) $s['id'] . '" data-stage-name="' . e($s['name']) . '" data-requires-remarks="' . (int) $s['requires_remarks'] . '"><div class="flex items-center justify-between px-3 py-2.5"><span class="flex items-center gap-2 text-sm font-semibold"><span class="h-2 w-2 rounded-full bg-' . e($s['color']) . '-500"></span>' . e($s['name']) . '</span><span class="badge badge-gray" data-col-count>' . count($by[$s['id']] ?? []) . '</span></div><div class="flex min-h-[5rem] flex-col gap-2 px-2 pb-2" data-col-cards>';
            foreach ($by[$s['id']] ?? [] as $a) {
                $html .= '<div class="kanban-card" ' . ($canMove ? 'draggable="true"' : '') . ' data-move-url="' . e(url('/loans/' . $a['id'] . '/stage')) . '"><a class="text-sm font-semibold hover:underline" href="' . e(url('/loans/' . $a['id'])) . '">' . e($a['customer']) . '</a>'
                    . '<div class="text-xs text-ink-500">' . e($a['application_no']) . ' · ' . e(money_short($a['disbursed_amount'] ?? $a['sanctioned_amount'] ?? $a['requested_amount'])) . '</div><div class="mt-1 text-xs text-ink-500">' . e($a['owner'] ?? '') . '</div>'
                    . ($canMove ? '<select class="input mt-2 py-1 text-xs lg:hidden" data-move-to aria-label="Move to"><option value="">Move to…</option>' . options(array_column(LeadService::allowedTransitions((int) $a['stage_id']), 'name', 'id')) . '</select>' : '') . '</div>';
            }
            $html .= '</div></div>';
        }
        $html .= '</div>';
        View::show('generic/list', ['title' => 'Loan pipeline', 'subtitle' => 'Sanctioned / Disbursed are set only from verified lender confirmations on bank submissions.', 'actions' => btn_link('Table view', '/loans', 'table'),
            'before' => '<form method="get" class="card mb-4 flex flex-col gap-2 p-3 sm:flex-row sm:flex-wrap">' . $this->filters() . '<button class="btn-secondary">Apply</button></form>' . $html, 'body' => '', 'crumbs' => ['Loan applications' => '/loans', 'Board' => null]]);
    }

    private function appFields(bool $withCustomer): array
    {
        $f = [];
        if ($withCustomer) $f['customer_id'] = ['label' => 'Customer', 'type' => 'select', 'required' => true, 'col' => 'full', 'help' => 'Create the customer first if they are not listed.'];
        return $f + [
            'loan_product_id' => ['label' => 'Loan product', 'type' => 'select', 'required' => true],
            'requested_amount' => ['label' => 'Requested amount (₹)', 'type' => 'money', 'required' => true],
            'requested_tenure_months' => ['label' => 'Requested tenure (months)', 'type' => 'int'],
            'vehicle_id' => ['label' => 'Vehicle', 'type' => 'select'],
            'branch_id' => ['label' => 'Branch', 'type' => 'select'],
            'sales_owner_id' => ['label' => 'Sales owner', 'type' => 'select'],
            'processing_executive_id' => ['label' => 'Processing executive', 'type' => 'select'],
            'dsa_partner_id' => ['label' => 'DSA', 'type' => 'select'],
            'dealer_id' => ['label' => 'Dealer', 'type' => 'select'],
            'remarks' => ['label' => 'Remarks', 'type' => 'textarea'],
        ];
    }

    private function appOptions(?int $customerId = null): array
    {
        [$cw, $cp] = Scope::where('c', ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']]);
        $users = Scope::assignableUsers();
        return [
            'customer_id' => DB::pairs("SELECT c.id, CONCAT(c.name, ' · ', c.mobile, ' · ', c.customer_code) FROM customers c WHERE c.deleted_at IS NULL AND {$cw} ORDER BY c.id DESC LIMIT 1000", $cp),
            'loan_product_id' => DB::pairs('SELECT id, name FROM loan_products WHERE is_active = 1 AND deleted_at IS NULL ORDER BY name'),
            'vehicle_id' => DB::pairs("SELECT id, CONCAT(make, ' ', model, ' ', COALESCE(registration_number,'')) FROM vehicles WHERE deleted_at IS NULL" . ($customerId ? ' AND customer_id = ' . (int) $customerId : ' AND created_by = ' . (int) Auth::id()) . ' ORDER BY id DESC LIMIT 200'),
            'branch_id' => Scope::allowedBranches(), 'sales_owner_id' => $users, 'processing_executive_id' => $users,
            'dsa_partner_id' => DB::pairs("SELECT id, CONCAT(name, ' · ', dsa_code) FROM dsa_partners WHERE status = 'active' AND deleted_at IS NULL ORDER BY name"),
            'dealer_id' => DB::pairs("SELECT id, CONCAT(showroom_name, ' · ', dealer_code) FROM dealers WHERE status = 'active' AND deleted_at IS NULL ORDER BY showroom_name"),
        ];
    }

    private function validateApp(bool $withCustomer): array
    {
        $rules = ['loan_product_id' => 'required|int|exists:loan_products', 'requested_amount' => 'required|money', 'requested_tenure_months' => 'nullable|int|min:1|max:120', 'vehicle_id' => 'nullable|int|exists:vehicles',
            'branch_id' => 'nullable|int', 'sales_owner_id' => 'nullable|int', 'processing_executive_id' => 'nullable|int', 'dsa_partner_id' => 'nullable|int|exists:dsa_partners', 'dealer_id' => 'nullable|int|exists:dealers', 'remarks' => 'nullable|len:5000'];
        if ($withCustomer) $rules['customer_id'] = 'required|int';
        $d = Validator::validate(Request::all(), $rules);
        $users = Scope::assignableUsers();
        foreach (['sales_owner_id', 'processing_executive_id'] as $u) if ($d[$u] && !isset($users[(int) $d[$u]])) throw ValidationException::one($u, 'Select a user in your scope.');
        if ($d['branch_id'] && !array_key_exists((int) $d['branch_id'], Scope::allowedBranches())) throw ValidationException::one('branch_id', 'Select one of your branches.');
        $prod = DB::find('loan_products', (int) $d['loan_product_id']);
        if ($prod['min_amount'] !== null && M::cmp($d['requested_amount'], $prod['min_amount']) < 0) throw ValidationException::one('requested_amount', 'Minimum for this product is ' . M::format($prod['min_amount']) . '.');
        if ($prod['max_amount'] !== null && M::cmp($d['requested_amount'], $prod['max_amount']) > 0) throw ValidationException::one('requested_amount', 'Maximum for this product is ' . M::format($prod['max_amount']) . '.');
        return $d;
    }

    public function create(): void
    {
        $cid = Request::int('customer_id') ?: null;
        $this->form('New loan application', '/loans', $this->appFields(true), ['customer_id' => $cid, 'branch_id' => Auth::user()['branch_id'], 'sales_owner_id' => Auth::id()], ['optionsMap' => $this->appOptions($cid), 'submit' => 'Create application', 'back' => '/loans', 'crumbs' => ['Loan applications' => '/loans', 'New' => null]]);
    }

    public function store(): void
    {
        $d = $this->validateApp(true);
        Scope::assert('customers', (int) $d['customer_id'], ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']]);
        $d['branch_id'] ??= DB::value('SELECT branch_id FROM customers WHERE id = ?', [$d['customer_id']]);
        $id = LoanService::create($d);
        Response::success('Application created.', '/loans/' . $id);
    }

    public function convertForm(int $leadId): void
    {
        [$w, $p] = Scope::where('l', LeadService::SCOPE);
        $lead = DB::one("SELECT l.*, ws.is_terminal FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id WHERE l.id = ? AND l.deleted_at IS NULL AND {$w}", [$leadId, ...$p]) ?? throw new HttpException(404);
        if ($lead['converted_at']) throw ValidationException::one('_', 'This lead is already converted.');
        $f = $this->appFields(false);
        unset($f['vehicle_id']);
        $this->form('Convert lead to loan application', '/leads/' . $leadId . '/convert', $f,
            ['loan_product_id' => $lead['loan_product_id'], 'requested_amount' => $lead['loan_amount'], 'branch_id' => $lead['branch_id'], 'sales_owner_id' => $lead['assigned_to'], 'dsa_partner_id' => $lead['dsa_partner_id'], 'dealer_id' => $lead['dealer_id']],
            ['optionsMap' => $this->appOptions(), 'submit' => 'Convert', 'back' => '/leads/' . $leadId, 'subtitle' => $lead['name'] . ' · ' . $lead['lead_code'] . ' — a customer profile and vehicle record are created (or linked by mobile) automatically.', 'crumbs' => ['Leads' => '/leads', $lead['lead_code'] => '/leads/' . $leadId, 'Convert' => null]]);
    }

    public function convert(int $leadId): void
    {
        [$w, $p] = Scope::where('l', LeadService::SCOPE);
        $lead = DB::one("SELECT * FROM leads WHERE id = ? AND deleted_at IS NULL AND {$w}", [$leadId, ...$p]) ?? throw new HttpException(404);
        if ($lead['converted_at']) throw ValidationException::one('_', 'This lead is already converted.');
        $d = $this->validateApp(false);
        unset($d['vehicle_id']);
        $id = LoanService::create(array_filter($d, fn($v) => $v !== null), $lead);
        Response::success('Lead converted to application.', '/loans/' . $id);
    }

    public function show(int $id): void
    {
        $a = $this->find($id);
        Recent::touch('loans', $id, 'Application: ' . $a['application_no'], '/loans/' . $id);
        View::show('loans/show', [
            'title' => $a['application_no'], 'a' => $a,
            'transitions' => LeadService::allowedTransitions((int) $a['stage_id']),
            'submissions' => DB::all('SELECT bs.*, b.name AS bank, bb.name AS bank_branch, u.name AS confirmed_name FROM bank_submissions bs JOIN bank_partners b ON b.id = bs.bank_partner_id LEFT JOIN bank_branches bb ON bb.id = bs.bank_branch_id LEFT JOIN users u ON u.id = bs.confirmed_by WHERE bs.loan_application_id = ? ORDER BY bs.id DESC', [$id]),
            'subHistory' => DB::all('SELECT h.*, u.name AS by_name, bs.bank_partner_id FROM bank_submission_history h JOIN bank_submissions bs ON bs.id = h.bank_submission_id LEFT JOIN users u ON u.id = h.changed_by WHERE bs.loan_application_id = ? ORDER BY h.id DESC', [$id]),
            'history' => DB::all('SELECT h.*, f.name AS from_name, t.name AS to_name, u.name AS by_name FROM loan_status_history h LEFT JOIN workflow_stages f ON f.id = h.from_stage_id JOIN workflow_stages t ON t.id = h.to_stage_id LEFT JOIN users u ON u.id = h.changed_by WHERE h.loan_application_id = ? ORDER BY h.id DESC', [$id]),
            'docs' => DB::all('SELECT d.*, t.name AS type_name, t.is_sensitive FROM loan_documents d JOIN document_types t ON t.id = d.document_type_id WHERE (d.loan_application_id = ? OR (d.customer_id = ? AND d.loan_application_id IS NULL)) AND d.deleted_at IS NULL AND d.status <> \'superseded\' ORDER BY d.id DESC', [$id, $a['customer_id']]),
            'checklist' => LoanService::checklist($a),
            'banks' => DB::pairs('SELECT id, name FROM bank_partners WHERE is_active = 1 AND deleted_at IS NULL ORDER BY name'),
            'bankBranches' => DB::pairs("SELECT bb.id, CONCAT(b.name, ' · ', bb.name) FROM bank_branches bb JOIN bank_partners b ON b.id = bb.bank_partner_id WHERE bb.is_active = 1 ORDER BY b.name, bb.name"),
            'commissions' => can('commissions.view') ? DB::all('SELECT * FROM commissions WHERE loan_application_id = ? ORDER BY direction, party_type', [$id]) : [],
            'crumbs' => ['Loan applications' => '/loans', $a['application_no'] => null],
        ]);
    }

    public function edit(int $id): void
    {
        $a = $this->find($id);
        $f = $this->appFields(false);
        $f['requested_amount']['readonly_on_edit'] = false;
        $this->form('Edit application ' . $a['application_no'], '/loans/' . $id, $f, $a, ['optionsMap' => $this->appOptions((int) $a['customer_id']), 'submit' => 'Save', 'back' => '/loans/' . $id]);
    }

    public function update(int $id): void
    {
        $a = $this->find($id);
        if ($a['is_terminal']) throw ValidationException::one('_', 'Closed applications cannot be edited.');
        $d = $this->validateApp(false);
        DB::update('loan_applications', $d, 'id = ?', [$id]);
        Audit::log('update', 'loans', $id, $a, $d);
        Response::success('Application updated.', '/loans/' . $id);
    }

    public function stage(int $id): void
    {
        $a = $this->find($id);
        $fid = ($f = Request::file('file')) ? Files::store($f, 'loan-stage') : null;
        $to = LoanService::changeStage($a, Request::int('stage_id'), Request::str('remarks') ?: null, $fid);
        Response::success('Moved to ' . $to['name'] . '.', '/loans/' . $id);
    }

    public function addSubmission(int $id): void
    {
        $a = $this->find($id);
        if ($a['is_terminal']) throw ValidationException::one('bank_partner_id', 'The application is closed.');
        $d = Validator::validate(Request::all(), ['bank_partner_id' => 'required|int|exists:bank_partners', 'bank_branch_id' => 'nullable|int|exists:bank_branches', 'bank_reference_no' => 'nullable|len:60', 'remarks' => 'nullable|len:1000']);
        LoanService::addSubmission($a, $d);
        Response::success('Submission recorded.', '/loans/' . $id . '#submissions');
    }

    public function submissionStatus(int $id): void
    {
        $bs = DB::one('SELECT * FROM bank_submissions WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $this->find((int) $bs['loan_application_id']);
        $d = Validator::validate(Request::all(), ['status' => 'required|in:' . implode(',', array_keys(LoanService::SUB_STATUSES)), 'remarks' => 'nullable|len:1000', 'lender_confirmation_ref' => 'nullable|len:100', 'bank_reference_no' => 'nullable|len:60',
            'sanctioned_amount' => 'nullable|money', 'interest_rate' => 'nullable|decimal|min:0|max:60', 'tenure_months' => 'nullable|int|min:1|max:120', 'emi' => 'nullable|money', 'processing_fee' => 'nullable|money', 'sanction_date' => 'nullable|date',
            'disbursed_amount' => 'nullable|money', 'disbursement_date' => 'nullable|date', 'disbursement_utr' => 'nullable|len:60', 'rejection_reason' => 'nullable|len:500']);
        $fid = ($f = Request::file('file')) ? Files::store($f, 'lender-docs') : null;
        LoanService::updateSubmission($bs, $d['status'], $d, $fid);
        Response::success('Lender update recorded.', '/loans/' . $bs['loan_application_id'] . '#submissions');
    }

    public function export(): void
    {
        [$from, $p] = $this->query();
        $rows = [];
        foreach (DB::query('SELECT la.*, ws.name AS stage, c.name AS customer, c.mobile, lp.name AS product, so.name AS owner, (SELECT GROUP_CONCAT(b.name SEPARATOR \', \') FROM bank_submissions bs JOIN bank_partners b ON b.id = bs.bank_partner_id WHERE bs.loan_application_id = la.id) AS banks ' . $from . ' ORDER BY la.id DESC LIMIT 20000', $p) as $r) {
            $rows[] = [$r['application_no'], $r['customer'], $r['mobile'], $r['product'], $r['requested_amount'], $r['sanctioned_amount'], $r['disbursed_amount'], $r['interest_rate'], $r['tenure_months'], $r['emi'], $r['disbursement_date'], $r['stage'], $r['banks'], $r['owner'], $r['created_at']];
        }
        Audit::log('export', 'loans', null, null, ['rows' => count($rows)]);
        Exporter::send(Request::str('format', 'xlsx'), 'Loan applications', ['Application', 'Customer', 'Mobile', 'Product', 'Requested', 'Sanctioned', 'Disbursed', 'Rate %', 'Tenure', 'EMI', 'Disbursed on', 'Stage', 'Lenders', 'Owner', 'Created'], $rows);
    }

    /** Lender comparison using administrator-maintained indicative criteria (not lender decisions). */
    public function compare(): void
    {
        $d = ['loan_product_id' => Request::int('loan_product_id'), 'amount' => Request::str('amount'), 'income' => Request::str('income'), 'vehicle_value' => Request::str('vehicle_value'), 'vehicle_year' => Request::int('vehicle_year'), 'employment_type' => Request::str('employment_type'), 'tenure' => Request::int('tenure')];
        $results = [];
        if ($d['loan_product_id']) {
            foreach (DB::all('SELECT bp.*, b.name AS bank, b.type FROM bank_products bp JOIN bank_partners b ON b.id = bp.bank_partner_id WHERE bp.loan_product_id = ? AND bp.is_active = 1 AND b.is_active = 1 AND b.deleted_at IS NULL', [$d['loan_product_id']]) as $bp) {
                $fails = [];
                $amt = $d['amount'] !== '' ? M::n($d['amount']) : null;
                if ($amt && $bp['min_amount'] && M::cmp($amt, $bp['min_amount']) < 0) $fails[] = 'Below minimum ' . money_short($bp['min_amount']);
                if ($amt && $bp['max_amount'] && M::cmp($amt, $bp['max_amount']) > 0) $fails[] = 'Above maximum ' . money_short($bp['max_amount']);
                if ($d['income'] !== '' && $bp['min_monthly_income'] && M::cmp($d['income'], $bp['min_monthly_income']) < 0) $fails[] = 'Income below ' . money_short($bp['min_monthly_income']);
                if ($amt && $d['vehicle_value'] !== '' && $bp['max_ltv_percent'] && M::cmp($amt, M::pct($d['vehicle_value'], $bp['max_ltv_percent'])) > 0) $fails[] = 'Exceeds ' . (float) $bp['max_ltv_percent'] . '% LTV';
                if ($d['tenure'] && $bp['max_tenure_months'] && $d['tenure'] > (int) $bp['max_tenure_months']) $fails[] = 'Tenure above ' . $bp['max_tenure_months'] . ' months';
                if ($d['vehicle_year'] && $bp['max_vehicle_age_years'] && ((int) date('Y') - $d['vehicle_year'] + (int) ceil(($d['tenure'] ?: 0) / 12)) > (int) $bp['max_vehicle_age_years']) $fails[] = 'Vehicle age at maturity above ' . $bp['max_vehicle_age_years'] . ' yrs';
                if ($d['employment_type'] && $bp['eligible_employment'] && !in_array($d['employment_type'], array_map('trim', explode(',', $bp['eligible_employment'])), true)) $fails[] = 'Employment type not listed';
                $emi = $amt && $bp['interest_min'] && ($d['tenure'] ?: $bp['max_tenure_months']) ? LoanService::emi($amt, $bp['interest_min'], (int) ($d['tenure'] ?: $bp['max_tenure_months'])) : null;
                $results[] = $bp + ['fails' => $fails, 'emi' => $emi];
            }
            usort($results, fn($x, $y) => [count($x['fails']), (float) $x['interest_min']] <=> [count($y['fails']), (float) $y['interest_min']]);
        }
        View::show('loans/compare', ['title' => 'Lender comparison', 'd' => $d, 'results' => $results, 'products' => DB::pairs('SELECT id, name FROM loan_products WHERE is_active = 1 AND deleted_at IS NULL ORDER BY name'), 'crumbs' => ['Banks & NBFCs' => '/bank-partners', 'Compare' => null]]);
    }

    public function bankPerformance(int $id): void
    {
        $bank = DB::one('SELECT * FROM bank_partners WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new HttpException(404);
        $from = Request::str('from', date('Y-m-d', strtotime('-11 months', strtotime(date('Y-m-01')))));
        $to = Request::str('to', date('Y-m-d'));
        [$w, $p] = Scope::where('la', LoanService::SCOPE);
        $s = DB::one("SELECT COUNT(*) total, SUM(bs.status IN ('submitted','under_review','additional_docs')) pending, SUM(bs.status IN ('sanctioned','disbursed')) approved, SUM(bs.status = 'rejected') rejected, SUM(bs.status = 'disbursed') disbursed,
                COALESCE(SUM(CASE WHEN bs.status = 'disbursed' THEN bs.disbursed_amount END), 0) volume
            FROM bank_submissions bs JOIN loan_applications la ON la.id = bs.loan_application_id WHERE bs.bank_partner_id = ? AND bs.submitted_at BETWEEN ? AND ? AND {$w}", [$id, $from, $to . ' 23:59:59', ...$p]);
        $comm = can('commissions.view') ? DB::one("SELECT COALESCE(SUM(net_amount),0) expected, COALESCE(SUM(received_amount),0) received FROM commissions WHERE party_type = 'bank' AND party_id = ? AND status NOT IN ('cancelled','reversed')", [$id]) : null;
        $monthly = DB::all("SELECT DATE_FORMAT(bs.disbursement_date, '%Y-%m') m, SUM(bs.disbursed_amount) v FROM bank_submissions bs JOIN loan_applications la ON la.id = bs.loan_application_id WHERE bs.bank_partner_id = ? AND bs.status = 'disbursed' AND bs.disbursement_date BETWEEN ? AND ? AND {$w} GROUP BY m ORDER BY m", [$id, $from, $to, ...$p]);
        $kpis = '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-6">' . kpi_card('Submissions', (string) (int) $s['total'], 'send') . kpi_card('Pending', (string) (int) $s['pending'], 'hourglass', 'amber') . kpi_card('Approved', (string) (int) $s['approved'], 'circle-check', 'green')
            . kpi_card('Rejected', (string) (int) $s['rejected'], 'circle-x', 'red') . kpi_card('Conversion', pct((int) $s['approved'], max(1, (int) $s['approved'] + (int) $s['rejected'])), 'percent', 'violet', 'Approved ÷ decided') . kpi_card('Disbursed volume', money_short($s['volume']), 'banknote', 'sky') . '</div>';
        if ($comm) $kpis .= '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3">' . kpi_card('Commission expected', money_short($comm['expected']), 'badge-indian-rupee') . kpi_card('Commission received', money_short($comm['received']), 'wallet', 'green') . kpi_card('Pending receivable', money_short(M::sub($comm['expected'], $comm['received'])), 'clock', 'amber') . '</div>';
        $chart = '<div class="card"><div class="card-header"><h2 class="card-title">Monthly disbursement volume</h2></div><div class="card-body">' . chart(['type' => 'bar', 'format' => 'inr', 'labels' => array_map(fn($r) => date('M y', strtotime($r['m'] . '-01')), $monthly), 'datasets' => [['label' => 'Disbursed', 'data' => array_map(fn($r) => (float) $r['v'], $monthly)]]]) . '</div></div>';
        View::show('generic/list', ['title' => $bank['name'] . ' · performance', 'subtitle' => fmt_date($from) . ' – ' . fmt_date($to), 'body' => '', 'before' => '<form class="card mb-5 flex flex-wrap gap-2 p-3"><input type="date" class="input sm:w-44" name="from" value="' . e($from) . '" aria-label="From"><input type="date" class="input sm:w-44" name="to" value="' . e($to) . '" aria-label="To"><button class="btn-secondary">Apply</button></form>' . $kpis . $chart,
            'crumbs' => ['Banks & NBFCs' => '/bank-partners', $bank['name'] => '/bank-partners/' . $id, 'Performance' => null]]);
    }
}
