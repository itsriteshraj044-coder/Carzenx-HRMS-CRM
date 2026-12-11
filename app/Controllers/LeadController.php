<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Resources\Resource;
use App\Services\Exporter;
use App\Services\LeadService;
use App\Services\Recent;

final class LeadController extends Controller
{
    private function fields(): array
    {
        return [
            'name' => ['label' => 'Customer name', 'required' => true],
            'mobile' => ['label' => 'Mobile', 'type' => 'mobile', 'required' => true, 'attrs' => ['data-dup-check' => url('/leads/check-duplicate')]],
            'alt_mobile' => ['label' => 'Alternate mobile', 'type' => 'mobile'],
            'email' => ['label' => 'Email', 'type' => 'email'],
            'city' => ['label' => 'City'],
            'state' => ['label' => 'State', 'type' => 'select', 'options' => Resource::states()],
            'pincode' => ['label' => 'PIN code'],
            'address' => ['label' => 'Address', 'type' => 'textarea'],
            'employment_type' => ['label' => 'Employment', 'type' => 'select', 'options' => Resource::employmentTypes(), 'section' => 'Income & requirement'],
            'monthly_income' => ['label' => 'Monthly income (₹)', 'type' => 'money'],
            'business_info' => ['label' => 'Business / employer details', 'col' => 'full'],
            'loan_product_id' => ['label' => 'Loan product', 'type' => 'select'],
            'loan_amount' => ['label' => 'Required loan amount (₹)', 'type' => 'money'],
            'preferred_bank_id' => ['label' => 'Preferred bank', 'type' => 'select'],
            'vehicle_make' => ['label' => 'Vehicle make', 'section' => 'Vehicle'],
            'vehicle_model' => ['label' => 'Model'],
            'vehicle_variant' => ['label' => 'Variant'],
            'vehicle_year' => ['label' => 'Manufacturing year', 'type' => 'year'],
            'vehicle_reg_no' => ['label' => 'Registration no.'],
            'vehicle_value' => ['label' => 'Vehicle value (₹)', 'type' => 'money'],
            'down_payment' => ['label' => 'Down payment (₹)', 'type' => 'money'],
            'lead_source_id' => ['label' => 'Lead source', 'type' => 'select', 'required' => true, 'section' => 'Source & ownership'],
            'branch_id' => ['label' => 'Branch', 'type' => 'select'],
            'assigned_to' => ['label' => 'Assign to', 'type' => 'select', 'help' => 'Leave empty for automatic round-robin assignment.'],
            'priority' => ['label' => 'Priority', 'type' => 'select', 'required' => true, 'options' => ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'], 'default' => 'medium'],
            'dealer_id' => ['label' => 'Dealer reference', 'type' => 'select'],
            'dsa_partner_id' => ['label' => 'DSA reference', 'type' => 'select'],
            'referred_by_employee_id' => ['label' => 'Referred by employee', 'type' => 'select'],
            'tags' => ['label' => 'Tags (comma separated)'],
            'next_follow_up_at' => ['label' => 'First follow-up', 'type' => 'datetime'],
            'notes' => ['label' => 'Notes', 'type' => 'textarea'],
            'consent_given' => ['label' => 'Customer consented to be contacted and to processing of their details for loan assistance', 'type' => 'bool', 'col' => 'full'],
        ];
    }

    private function options(): array
    {
        return [
            'loan_product_id' => DB::pairs('SELECT id, name FROM loan_products WHERE is_active = 1 AND deleted_at IS NULL ORDER BY name'),
            'preferred_bank_id' => DB::pairs('SELECT id, name FROM bank_partners WHERE is_active = 1 AND deleted_at IS NULL ORDER BY name'),
            'lead_source_id' => DB::pairs('SELECT id, name FROM lead_sources WHERE is_active = 1 ORDER BY name'),
            'branch_id' => Scope::allowedBranches(),
            'assigned_to' => Scope::assignableUsers(),
            'dealer_id' => DB::pairs("SELECT id, CONCAT(showroom_name, ' · ', dealer_code) FROM dealers WHERE status = 'active' AND deleted_at IS NULL ORDER BY showroom_name"),
            'dsa_partner_id' => DB::pairs("SELECT id, CONCAT(name, ' · ', dsa_code) FROM dsa_partners WHERE status = 'active' AND deleted_at IS NULL ORDER BY name"),
            'referred_by_employee_id' => DB::pairs("SELECT id, CONCAT(first_name, ' ', COALESCE(last_name,'')) FROM employees WHERE deleted_at IS NULL AND status NOT IN ('exited','terminated') ORDER BY first_name"),
        ];
    }

    private function find(int $id): array
    {
        [$w, $p] = Scope::where('l', LeadService::SCOPE);
        return DB::one("SELECT l.*, ws.name AS stage, ws.code AS stage_code, ws.color, ws.is_terminal, ws.outcome, ls.name AS source, lp.name AS product, u.name AS owner, b.name AS branch, bp.name AS bank,
                d.showroom_name AS dealer, dsa.name AS dsa, CONCAT(re.first_name, ' ', COALESCE(re.last_name,'')) AS referrer
            FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id LEFT JOIN lead_sources ls ON ls.id = l.lead_source_id LEFT JOIN loan_products lp ON lp.id = l.loan_product_id
            LEFT JOIN users u ON u.id = l.assigned_to LEFT JOIN branches b ON b.id = l.branch_id LEFT JOIN bank_partners bp ON bp.id = l.preferred_bank_id
            LEFT JOIN dealers d ON d.id = l.dealer_id LEFT JOIN dsa_partners dsa ON dsa.id = l.dsa_partner_id LEFT JOIN employees re ON re.id = l.referred_by_employee_id
            WHERE l.id = ? AND l.deleted_at IS NULL AND {$w}", [$id, ...$p]) ?? throw new HttpException(404);
    }

    private function query(): array
    {
        [$w, $p] = Scope::where('l', LeadService::SCOPE);
        $where = ['l.deleted_at IS NULL', $w];
        $where[] = Request::str('archived') === '1' ? 'l.archived_at IS NOT NULL' : 'l.archived_at IS NULL';
        if (($q = Request::str('q')) !== '') { $where[] = '(l.name LIKE ? OR l.mobile LIKE ? OR l.lead_code LIKE ? OR l.email LIKE ? OR l.city LIKE ? OR l.vehicle_reg_no LIKE ?)'; array_push($p, ...array_fill(0, 6, $this->like($q))); }
        foreach (['stage_id', 'lead_source_id', 'assigned_to', 'branch_id', 'priority', 'loan_product_id', 'dsa_partner_id', 'dealer_id'] as $c) if (Request::str($c) !== '') { $where[] = "l.{$c} = ?"; $p[] = Request::str($c); }
        if (Request::str('mine') === '1') { $where[] = 'l.assigned_to = ?'; $p[] = Auth::id(); }
        if (Request::str('unassigned') === '1') $where[] = 'l.assigned_to IS NULL';
        if (Request::str('open') === '1') $where[] = 'ws.is_terminal = 0';
        if (($t = Request::str('tag')) !== '') { $where[] = 'l.id IN (SELECT lead_id FROM lead_tags WHERE tag = ?)'; $p[] = mb_strtolower($t); }
        if (($f = Request::str('date_from')) !== '' && strtotime($f)) { $where[] = 'l.created_at >= ?'; $p[] = date('Y-m-d', strtotime($f)); }
        if (($t2 = Request::str('date_to')) !== '' && strtotime($t2)) { $where[] = 'l.created_at < ?'; $p[] = date('Y-m-d', strtotime($t2 . ' +1 day')); }
        if (Request::str('followup') === 'overdue') { $where[] = 'l.next_follow_up_at < NOW() AND ws.is_terminal = 0'; }
        return ['FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id LEFT JOIN lead_sources ls ON ls.id = l.lead_source_id LEFT JOIN users u ON u.id = l.assigned_to LEFT JOIN loan_products lp ON lp.id = l.loan_product_id WHERE ' . implode(' AND ', $where), $p];
    }

    private function filters(): string
    {
        $o = $this->options();
        return $this->search('Name, mobile, lead ID, city, reg no.') . $this->select('stage_id', DB::pairs("SELECT id, name FROM workflow_stages WHERE entity = 'lead' ORDER BY sort_order"), 'All stages')
            . $this->select('lead_source_id', $o['lead_source_id'], 'All sources') . $this->select('assigned_to', $o['assigned_to'], 'All owners') . $this->select('priority', ['urgent' => 'Urgent', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'], 'Any priority')
            . (count($o['branch_id']) > 1 ? $this->select('branch_id', $o['branch_id'], 'All branches') : '') . $this->dateRange('date', 'Created');
    }

    public function index(): void
    {
        [$from, $p] = $this->query();
        $sort = match (Request::str('sort')) { 'name' => 'l.name ASC', 'amount' => 'l.loan_amount DESC', 'followup' => 'l.next_follow_up_at IS NULL, l.next_follow_up_at ASC', 'activity' => 'l.last_activity_at DESC', default => 'l.id DESC' };
        [$rows, $total, $page, $per] = $this->paginate('SELECT l.*, ws.name AS stage, ws.color, ls.name AS source, u.name AS owner, lp.name AS product', $from, $p, $sort);
        $canAssign = can('leads.assign');
        $cols = [];
        if ($canAssign) $cols['sel'] = ['<input type="checkbox" class="checkbox" data-bulk-all aria-label="Select all">', fn($r) => '<input type="checkbox" class="checkbox" value="' . (int) $r['id'] . '" data-bulk-item aria-label="Select">'];
        $cols += [
            'lead' => ['Lead', fn($r) => '<a class="font-semibold text-ink-900 hover:underline dark:text-white" href="' . e(url('/leads/' . $r['id'])) . '">' . e($r['name']) . '</a><div class="text-xs text-ink-500">' . e($r['lead_code']) . ' · ' . e($r['city'] ?? '') . '</div>'],
            'contact' => ['Contact', fn($r) => '<div class="flex items-center gap-2"><a class="link" href="' . e(tel_link($r['mobile'])) . '">' . e($r['mobile']) . '</a><a href="' . e(whatsapp_link($r['mobile'])) . '" target="_blank" rel="noopener" class="text-emerald-600" aria-label="WhatsApp">' . icon('message-circle') . '</a></div>'],
            'product' => ['Requirement', fn($r) => e($r['product'] ?? '—') . ($r['loan_amount'] ? '<div class="text-xs text-ink-500">' . e(money_short($r['loan_amount'])) . '</div>' : '')],
            'stage' => ['Stage', fn($r) => stage_badge($r['stage'], $r['color'])],
            'priority' => ['Priority', fn($r) => priority_badge($r['priority'])],
            'owner' => ['Owner', fn($r) => e($r['owner'] ?? 'Unassigned')],
            'followup' => ['Next follow-up', fn($r) => $r['next_follow_up_at'] ? '<span class="' . ($r['next_follow_up_at'] < now() ? 'font-semibold text-red-600' : '') . '">' . e(fmt_datetime($r['next_follow_up_at'])) . '</span>' : '—'],
            'source' => ['Source', fn($r) => e($r['source'] ?? '—')],
        ];
        $colToggle = '<div class="relative" data-dropdown><button type="button" class="btn-secondary" data-dropdown-toggle>' . icon('columns-3') . '<span class="hidden sm:inline">Columns</span></button><div class="dropdown hidden" data-dropdown-menu>';
        foreach (['product' => 'Requirement', 'priority' => 'Priority', 'owner' => 'Owner', 'followup' => 'Next follow-up', 'source' => 'Source'] as $k => $l) $colToggle .= '<label class="dropdown-item"><input type="checkbox" class="checkbox" value="' . $k . '" data-col-toggle data-table="leads-tbl" checked>' . $l . '</label>';
        $colToggle .= '</div></div>';
        $bulk = $canAssign ? '<div class="hidden flex-wrap items-center gap-2 border-b border-ink-100 bg-brand-50/60 px-4 py-2 dark:border-ink-800 dark:bg-brand-500/10" data-bulk-bar><span class="text-sm font-semibold"><span data-bulk-count>0</span> selected</span>'
            . '<form method="post" action="' . e(url('/leads/bulk')) . '" data-ajax data-on-success="reload" class="flex flex-wrap items-center gap-2">' . csrf_field() . '<input type="hidden" name="ids" data-bulk-ids>'
            . '<select name="action" class="input w-auto py-1.5 text-sm" aria-label="Bulk action"><option value="assign">Assign to…</option><option value="round_robin">Round-robin assign</option><option value="archive">Archive</option></select>'
            . '<select name="assigned_to" class="input w-auto py-1.5 text-sm" aria-label="User">' . options(Scope::assignableUsers(), null, 'Select user') . '</select>'
            . '<button class="btn-primary btn-sm" type="submit" data-confirm="Apply this action to the selected leads?">Apply</button></form></div>' : '';
        $body = '<div data-bulk-scope>' . $bulk . data_table($rows, $cols, null, 'leads-tbl', empty_state('No leads found', 'Create a lead, import a file or connect the website lead API.', 'target', can('leads.create') ? btn_link('New lead', '/leads/create', 'plus', 'btn-primary') : '')) . '</div>' . ($rows ? pagination($total, $page, $per) : '');
        $actions = btn_link('Board', '/leads/board' . Request::queryWith(['page' => null]), 'kanban') . $colToggle . (can('leads.import') ? btn_link('Import', '/leads/import', 'upload') : '') . (can('leads.export') ? export_menu('/leads/export') : '') . (can('leads.create') ? btn_link('New lead', '/leads/create', 'plus', 'btn-primary') : '');
        $quick = '<div class="mb-4 flex flex-wrap gap-2">' . implode('', array_map(fn($x) => '<a class="chip ' . (Request::str($x[1]) === $x[2] ? 'active' : '') . '" href="' . e(url('/leads', [$x[1] => $x[2]])) . '">' . $x[0] . '</a>', [['My leads', 'mine', '1'], ['Open', 'open', '1'], ['Unassigned', 'unassigned', '1'], ['Overdue follow-up', 'followup', 'overdue'], ['Archived', 'archived', '1']])) . '</div>';
        $this->list('Leads', $body, ['subtitle' => number_format($total) . ' leads', 'actions' => $actions, 'filters' => $this->filters(), 'before' => $quick, 'crumbs' => ['Leads' => null]]);
    }

    public function board(): void
    {
        [$from, $p] = $this->query();
        $stages = DB::all("SELECT * FROM workflow_stages WHERE entity = 'lead' AND is_active = 1 AND code <> 'converted' ORDER BY sort_order");
        $rows = DB::all('SELECT l.*, ws.name AS stage, u.name AS owner ' . $from . ' AND ws.code <> \'converted\' ORDER BY l.priority = \'urgent\' DESC, l.id DESC LIMIT 600', $p);
        $by = [];
        foreach ($rows as $r) $by[$r['stage_id']][] = $r;
        $canMove = can('leads.edit');
        $html = '<div class="flex gap-3 overflow-x-auto pb-4" data-kanban>';
        foreach ($stages as $s) {
            $html .= '<div class="kanban-col" data-stage-id="' . (int) $s['id'] . '" data-stage-name="' . e($s['name']) . '" data-requires-remarks="' . (int) $s['requires_remarks'] . '"><div class="flex items-center justify-between px-3 py-2.5"><span class="flex items-center gap-2 text-sm font-semibold"><span class="h-2 w-2 rounded-full bg-' . e($s['color']) . '-500"></span>' . e($s['name']) . '</span><span class="badge badge-gray" data-col-count>' . count($by[$s['id']] ?? []) . '</span></div><div class="flex min-h-[5rem] flex-col gap-2 px-2 pb-2" data-col-cards>';
            foreach ($by[$s['id']] ?? [] as $l) {
                $html .= '<div class="kanban-card" ' . ($canMove ? 'draggable="true"' : '') . ' data-move-url="' . e(url('/leads/' . $l['id'] . '/stage')) . '"><div class="flex items-start justify-between gap-2"><a class="text-sm font-semibold hover:underline" href="' . e(url('/leads/' . $l['id'])) . '">' . e($l['name']) . '</a>' . priority_badge($l['priority']) . '</div>'
                    . '<div class="mt-1 text-xs text-ink-500">' . e($l['lead_code']) . ($l['loan_amount'] ? ' · ' . e(money_short($l['loan_amount'])) : '') . '</div><div class="mt-2 flex items-center justify-between text-xs"><span class="text-ink-500">' . e($l['owner'] ?? 'Unassigned') . '</span>'
                    . '<span class="flex gap-2"><a href="' . e(tel_link($l['mobile'])) . '" aria-label="Call">' . icon('phone', 'h-3.5 w-3.5 text-brand-600') . '</a><a href="' . e(whatsapp_link($l['mobile'])) . '" target="_blank" rel="noopener" aria-label="WhatsApp">' . icon('message-circle', 'h-3.5 w-3.5 text-emerald-600') . '</a></span></div>'
                    . ($canMove ? '<select class="input mt-2 py-1 text-xs lg:hidden" data-move-to aria-label="Move to"><option value="">Move to…</option>' . options(array_column(LeadService::allowedTransitions((int) $l['stage_id']), 'name', 'id')) . '</select>' : '') . '</div>';
            }
            $html .= '</div></div>';
        }
        $html .= '</div>';
        View::show('generic/list', ['title' => 'Lead board', 'subtitle' => 'Drag cards to move stages (workflow rules apply). Showing up to 600 leads.', 'actions' => btn_link('Table view', '/leads' . Request::queryWith([]), 'table') . (can('leads.create') ? btn_link('New lead', '/leads/create', 'plus', 'btn-primary') : ''),
            'before' => '<form method="get" class="card mb-4 flex flex-col gap-2 p-3 sm:flex-row sm:flex-wrap">' . $this->filters() . '<button class="btn-secondary">Apply</button></form>' . $html, 'body' => '', 'crumbs' => ['Leads' => '/leads', 'Board' => null]]);
    }

    public function create(): void
    {
        $o = $this->options();
        $vals = ['branch_id' => Auth::user()['branch_id'], 'lead_source_id' => DB::value("SELECT id FROM lead_sources WHERE code = 'manual'")];
        foreach (['name', 'mobile', 'city'] as $k) if (Request::str($k) !== '') $vals[$k] = Request::str($k);
        $this->form('New lead', '/leads', $this->fields(), $vals, ['optionsMap' => $o, 'submit' => 'Create lead', 'back' => '/leads', 'crumbs' => ['Leads' => '/leads', 'New' => null],
            'extra' => '<div id="dup-warning" class="mt-4 hidden rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900"></div>']);
    }

    private function validated(?array $existing): array
    {
        $d = Validator::validate(Request::all(), [
            'name' => 'required|len:150', 'mobile' => 'required|mobile', 'alt_mobile' => 'nullable|mobile', 'email' => 'nullable|email|len:190', 'city' => 'nullable|len:80', 'state' => 'nullable|len:80', 'pincode' => 'nullable|pincode', 'address' => 'nullable|len:500',
            'employment_type' => 'nullable|in:salaried,self_employed_business,self_employed_professional,retired,other', 'monthly_income' => 'nullable|money', 'business_info' => 'nullable|len:500',
            'loan_product_id' => 'nullable|int|exists:loan_products', 'loan_amount' => 'nullable|money', 'preferred_bank_id' => 'nullable|int|exists:bank_partners', 'vehicle_make' => 'nullable|len:60', 'vehicle_model' => 'nullable|len:80', 'vehicle_variant' => 'nullable|len:80',
            'vehicle_year' => 'nullable|year', 'vehicle_reg_no' => 'nullable|vehicle_reg', 'vehicle_value' => 'nullable|money', 'down_payment' => 'nullable|money', 'lead_source_id' => 'required|int|exists:lead_sources', 'branch_id' => 'nullable|int', 'assigned_to' => 'nullable|int',
            'priority' => 'required|in:low,medium,high,urgent', 'dealer_id' => 'nullable|int|exists:dealers', 'dsa_partner_id' => 'nullable|int|exists:dsa_partners', 'referred_by_employee_id' => 'nullable|int|exists:employees',
            'tags' => 'nullable|len:250', 'next_follow_up_at' => 'nullable|datetime', 'notes' => 'nullable|len:5000', 'consent_given' => 'bool',
        ]);
        if ($d['branch_id'] && !array_key_exists((int) $d['branch_id'], Scope::allowedBranches())) throw ValidationException::one('branch_id', 'Select one of your branches.');
        if ($d['assigned_to'] && !array_key_exists((int) $d['assigned_to'], Scope::assignableUsers())) throw ValidationException::one('assigned_to', 'You cannot assign leads to this user.');
        if ($d['assigned_to'] && !Auth::can('leads.assign') && (int) $d['assigned_to'] !== Auth::id() && (!$existing || (int) $existing['assigned_to'] !== (int) $d['assigned_to'])) throw ValidationException::one('assigned_to', 'You do not have permission to assign leads.');
        $d['tags'] = $d['tags'] ? explode(',', $d['tags']) : [];
        return $d;
    }

    public function store(): void
    {
        $d = $this->validated(null);
        $dups = LeadService::duplicates($d['mobile']);
        if ($dups && Request::str('confirm_duplicate') !== '1') {
            Response::json(['ok' => false, 'error' => 'Possible duplicate: ' . count($dups) . ' existing lead(s) use this mobile number. Review them or tick “Create anyway”.',
                'errors' => ['mobile' => 'Existing: ' . implode(', ', array_map(fn($x) => $x['lead_code'] . ' (' . $x['name'] . ', ' . $x['stage'] . ')', $dups))], 'duplicates' => $dups], 422);
        }
        if (!$d['branch_id']) $d['branch_id'] = Auth::user()['branch_id'];
        if (!$d['assigned_to'] && !Auth::can('leads.assign')) $d['assigned_to'] = Auth::id();
        $nextFu = $d['next_follow_up_at'];
        $consent = $d['consent_given'] ? ['purpose' => 'Contact and loan assistance', 'consent_text' => 'Recorded by staff at lead creation', 'granted' => 1, 'channel' => 'verbal', 'ip' => Request::ip(), 'user_agent' => Request::userAgent()] : [];
        $id = LeadService::create($d, 'manual', $consent);
        if ($dups) Audit::log('duplicate_override', 'leads', $id, null, ['duplicates' => array_column($dups, 'lead_code')]);
        if ($nextFu) FollowUpController::schedule('lead', $id, $nextFu, (int) (DB::value('SELECT assigned_to FROM leads WHERE id = ?', [$id]) ?: Auth::id()), 'call', 'First contact', $d['branch_id'] ? (int) $d['branch_id'] : null);
        Response::success('Lead created.', '/leads/' . $id);
    }

    public function checkDuplicate(): void
    {
        $m = preg_replace('/\D/', '', Request::str('mobile'));
        $m = strlen($m) > 10 ? substr($m, -10) : $m;
        Response::json(['ok' => true, 'duplicates' => strlen($m) === 10 ? array_map(fn($x) => ['code' => $x['lead_code'], 'name' => $x['name'], 'stage' => $x['stage'], 'owner' => $x['owner'], 'url' => url('/leads/' . $x['id'])], LeadService::duplicates($m, Request::int('except') ?: null)) : []]);
    }

    public function show(int $id): void
    {
        $l = $this->find($id);
        Recent::touch('leads', $id, 'Lead: ' . $l['name'], '/leads/' . $id);
        $agent = Auth::name();
        View::show('leads/show', [
            'title' => $l['name'], 'l' => $l,
            'activities' => DB::all('SELECT a.*, u.name AS user_name FROM lead_activities a LEFT JOIN users u ON u.id = a.user_id WHERE a.lead_id = ? ORDER BY a.id DESC LIMIT 100', [$id]),
            'followups' => DB::all("SELECT f.*, u.name AS owner FROM follow_ups f LEFT JOIN users u ON u.id = f.assigned_to WHERE f.related_type = 'lead' AND f.related_id = ? ORDER BY f.scheduled_at DESC LIMIT 30", [$id]),
            'transitions' => LeadService::allowedTransitions((int) $l['stage_id']),
            'tags' => DB::column('SELECT tag FROM lead_tags WHERE lead_id = ?', [$id]),
            'docs' => DB::all('SELECT d.*, t.name AS type_name FROM loan_documents d JOIN document_types t ON t.id = d.document_type_id WHERE d.lead_id = ? AND d.deleted_at IS NULL ORDER BY d.id DESC', [$id]),
            'apps' => DB::all('SELECT la.id, la.application_no, la.requested_amount, ws.name AS stage, ws.color FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.lead_id = ? AND la.deleted_at IS NULL', [$id]),
            'dups' => LeadService::duplicates($l['mobile'], $id),
            'users' => Scope::assignableUsers(),
            'templates' => DB::all("SELECT * FROM communication_templates WHERE is_active = 1 AND channel IN ('whatsapp','sms','email') ORDER BY channel, name"),
            'vars' => ['{{name}}' => $l['name'], '{{agent}}' => $agent, '{{company}}' => (string) setting('company.name', 'Carzenx'), '{{product}}' => $l['product'] ?? 'car loan', '{{application_no}}' => '', '{{stage}}' => $l['stage'], '{{documents}}' => 'KYC, income proof, bank statement'],
            'consent' => DB::all("SELECT * FROM consent_records WHERE subject_type = 'lead' AND subject_id = ? ORDER BY id DESC", [$id]),
            'history' => DB::all('SELECT h.*, f.name AS from_name, t.name AS to_name, u.name AS by_name FROM lead_status_history h LEFT JOIN workflow_stages f ON f.id = h.from_stage_id JOIN workflow_stages t ON t.id = h.to_stage_id LEFT JOIN users u ON u.id = h.changed_by WHERE h.lead_id = ? ORDER BY h.id DESC', [$id]),
            'crumbs' => ['Leads' => '/leads', $l['lead_code'] => null],
        ]);
    }

    public function edit(int $id): void
    {
        $l = $this->find($id);
        $l['tags'] = implode(', ', DB::column('SELECT tag FROM lead_tags WHERE lead_id = ?', [$id]));
        $f = $this->fields();
        unset($f['next_follow_up_at'], $f['assigned_to']);
        $this->form('Edit lead', '/leads/' . $id, $f, $l, ['optionsMap' => $this->options(), 'submit' => 'Save changes', 'back' => '/leads/' . $id, 'crumbs' => ['Leads' => '/leads', $l['lead_code'] => '/leads/' . $id, 'Edit' => null]]);
    }

    public function update(int $id): void
    {
        $l = $this->find($id);
        $_POST['assigned_to'] = $l['assigned_to'];
        $d = $this->validated($l);
        $tags = $d['tags'];
        unset($d['tags'], $d['assigned_to'], $d['next_follow_up_at']);
        if ($d['mobile'] !== $l['mobile'] && ($dups = LeadService::duplicates($d['mobile'], $id)) && Request::str('confirm_duplicate') !== '1') {
            throw ValidationException::one('mobile', 'Another lead (' . $dups[0]['lead_code'] . ') uses this mobile.');
        }
        DB::transaction(function () use ($id, $d, $tags, $l) {
            if ($d['consent_given'] && !$l['consent_given']) DB::insert('consent_records', ['subject_type' => 'lead', 'subject_id' => $id, 'purpose' => 'Contact and loan assistance', 'granted' => 1, 'channel' => 'verbal', 'recorded_by' => Auth::id(), 'ip' => Request::ip(), 'created_at' => date('Y-m-d H:i:s')]);
            if (!$d['consent_given'] && $l['consent_given']) DB::query("UPDATE consent_records SET withdrawn_at = NOW() WHERE subject_type = 'lead' AND subject_id = ? AND withdrawn_at IS NULL", [$id]);
            DB::update('leads', $d, 'id = ?', [$id]);
            DB::query('DELETE FROM lead_tags WHERE lead_id = ?', [$id]);
            foreach (array_slice(array_unique(array_filter(array_map(fn($t) => mb_strtolower(trim($t)), $tags))), 0, 10) as $t) DB::query('INSERT IGNORE INTO lead_tags (lead_id, tag) VALUES (?, ?)', [$id, mb_substr($t, 0, 40)]);
            LeadService::activity($id, 'system', 'Lead details updated');
            Audit::log('update', 'leads', $id, $l, $d);
        });
        Response::success('Lead updated.', '/leads/' . $id);
    }

    public function destroy(int $id): void
    {
        $l = $this->find($id);
        if ($l['converted_at']) throw ValidationException::one('_', 'Converted leads cannot be deleted; archive instead.');
        DB::update('leads', ['deleted_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        Audit::log('delete', 'leads', $id, $l, null);
        Response::success('Lead deleted.', '/leads');
    }

    public function stage(int $id): void
    {
        $l = $this->find($id);
        $to = LeadService::changeStage($l, Request::int('stage_id'), Request::str('remarks') ?: null);
        Response::success('Moved to ' . $to['name'] . '.', '/leads/' . $id);
    }

    public function assign(int $id): void
    {
        $l = $this->find($id);
        $uid = Request::int('assigned_to') ?: null;
        if ($uid && !array_key_exists($uid, Scope::assignableUsers())) throw ValidationException::one('assigned_to', 'You cannot assign to this user.');
        LeadService::assign($l, $uid, 'manual', Request::str('remarks') ?: null);
        Response::success('Lead assigned.', '/leads/' . $id);
    }

    public function bulk(): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', Request::str('ids'))))));
        if (!$ids) throw ValidationException::one('ids', 'Select at least one lead.');
        if (count($ids) > 500) throw ValidationException::one('ids', 'Select at most 500 leads at once.');
        $action = Request::str('action');
        $uid = Request::int('assigned_to') ?: null;
        if ($action === 'assign' && (!$uid || !array_key_exists($uid, Scope::assignableUsers()))) throw ValidationException::one('assigned_to', 'Choose a user you can assign to.');
        $n = 0;
        DB::transaction(function () use ($ids, $action, $uid, &$n) {
            foreach ($ids as $id) {
                $l = $this->find($id);
                if ($action === 'assign') LeadService::assign($l, $uid, 'bulk');
                elseif ($action === 'round_robin') LeadService::assign($l, LeadService::roundRobin($l['branch_id'] ? (int) $l['branch_id'] : null), 'round_robin');
                elseif ($action === 'archive') { DB::update('leads', ['archived_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]); LeadService::activity($id, 'system', 'Archived (bulk)'); }
                else throw ValidationException::one('action', 'Unknown action.');
                $n++;
            }
        });
        Audit::log('bulk_' . $action, 'leads', null, null, ['ids' => $ids, 'user' => $uid]);
        Response::success("{$n} lead(s) updated.", '/leads');
    }

    public function activity(int $id): void
    {
        $l = $this->find($id);
        $d = Validator::validate(Request::all(), ['type' => 'required|in:note,call,whatsapp,email,meeting', 'body' => 'required|len:5000', 'template_id' => 'nullable|int']);
        $titles = ['note' => 'Note added', 'call' => 'Call logged', 'whatsapp' => 'WhatsApp message opened', 'email' => 'Email logged', 'meeting' => 'Meeting logged'];
        DB::transaction(function () use ($l, $id, $d, $titles) {
            LeadService::activity($id, $d['type'], $titles[$d['type']], $d['body']);
            if ($d['type'] !== 'note') DB::insert('communication_logs', ['related_type' => 'lead', 'related_id' => $id, 'channel' => $d['type'] === 'meeting' ? 'call' : $d['type'], 'to_value' => $d['type'] === 'email' ? $l['email'] : $l['mobile'], 'template_id' => $d['template_id'], 'body' => $d['body'], 'status' => $d['type'] === 'whatsapp' ? 'opened' : 'logged', 'user_id' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
            $contacted = LeadService::stage('contacted');
            $cur = DB::find('workflow_stages', (int) $l['stage_id']);
            if (in_array($d['type'], ['call', 'whatsapp', 'meeting'], true) && in_array($cur['code'], ['new_lead', 'assigned'], true)) LeadService::changeStage($l, (int) $contacted['id'], 'Auto: first contact logged');
        });
        Response::success('Activity saved.', '/leads/' . $id);
    }

    public function archive(int $id): void
    {
        $l = $this->find($id);
        $restore = (bool) $l['archived_at'];
        DB::update('leads', ['archived_at' => $restore ? null : date('Y-m-d H:i:s')], 'id = ?', [$id]);
        LeadService::activity($id, 'system', $restore ? 'Restored from archive' : 'Archived');
        Audit::log($restore ? 'restore' : 'archive', 'leads', $id);
        Response::success($restore ? 'Lead restored.' : 'Lead archived.', '/leads/' . $id);
    }

    public function merge(int $id): void
    {
        $dupe = $this->find($id);
        $code = Request::str('merge_into');
        $keepId = (int) (DB::value('SELECT id FROM leads WHERE lead_code = ? AND deleted_at IS NULL', [$code]) ?: 0);
        if (!$keepId) throw ValidationException::one('merge_into', 'Enter the lead ID to keep (e.g. LD-2512-00012).');
        $keep = $this->find($keepId);
        LeadService::merge($keep, $dupe);
        Response::success('Merged into ' . $keep['lead_code'] . '.', '/leads/' . $keepId);
    }

    public function export(): void
    {
        [$from, $p] = $this->query();
        $rows = [];
        foreach (DB::query('SELECT l.*, ws.name AS stage, ls.name AS source, u.name AS owner, lp.name AS product ' . $from . ' ORDER BY l.id DESC LIMIT 20000', $p) as $r) {
            $rows[] = [$r['lead_code'], $r['name'], $r['mobile'], $r['email'], $r['city'], $r['state'], $r['product'], $r['loan_amount'], $r['vehicle_make'], $r['vehicle_model'], $r['stage'], $r['priority'], $r['source'], $r['owner'], $r['utm_source'], $r['utm_campaign'], $r['created_at']];
        }
        Audit::log('export', 'leads', null, null, ['rows' => count($rows)]);
        Exporter::send(Request::str('format', 'xlsx'), 'Leads', ['Lead ID', 'Name', 'Mobile', 'Email', 'City', 'State', 'Product', 'Loan amount', 'Make', 'Model', 'Stage', 'Priority', 'Source', 'Owner', 'UTM source', 'UTM campaign', 'Created'], $rows);
    }

    /* ---------------- Import ---------------- */

    private const IMPORT_COLS = ['name', 'mobile', 'alt_mobile', 'email', 'city', 'state', 'pincode', 'employment_type', 'monthly_income', 'loan_product_code', 'loan_amount', 'vehicle_make', 'vehicle_model', 'vehicle_year', 'source_code', 'assigned_email', 'notes', 'consent'];

    public function importForm(): void
    {
        $this->form('Import leads', '/leads/import', [
            'file' => ['label' => 'CSV or Excel (.xlsx) file — max 5,000 rows', 'type' => 'file', 'required' => true, 'accept' => '.csv,.xlsx', 'col' => 'full'],
            'branch_id' => ['label' => 'Branch for imported leads', 'type' => 'select'],
            'duplicates' => ['label' => 'Duplicate mobiles', 'type' => 'select', 'required' => true, 'options' => ['skip' => 'Skip rows matching an existing lead', 'create' => 'Create anyway (flagged in activity)']],
            'assign' => ['label' => 'Assignment when no assigned_email', 'type' => 'select', 'required' => true, 'options' => ['round_robin' => 'Round-robin across branch sales team', 'none' => 'Leave unassigned']],
        ], ['duplicates' => 'skip', 'branch_id' => Auth::user()['branch_id']], ['optionsMap' => ['branch_id' => Scope::allowedBranches()], 'submit' => 'Import', 'back' => '/leads',
            'intro' => '<div class="mb-4 rounded-xl border border-brand-100 bg-brand-50/60 p-4 text-sm dark:border-brand-500/20 dark:bg-brand-500/5">Columns (header row required): <code class="text-xs">' . e(implode(', ', self::IMPORT_COLS)) . '</code>. Only <strong>name</strong> and <strong>mobile</strong> are mandatory. <a class="link" href="' . e(url('/leads/import/template')) . '">Download template</a>. Set <code>consent</code> to yes only when consent was actually obtained.</div>',
            'crumbs' => ['Leads' => '/leads', 'Import' => null]]);
    }

    public function importTemplate(): void
    {
        Response::stream(Exporter::csv(self::IMPORT_COLS, [['Ravi Kumar', '9876500000', '', 'ravi@example.com', 'Mumbai', 'Maharashtra', '400001', 'salaried', '60000', 'new_car_loan', '800000', 'Maruti', 'Brezza', '2025', 'facebook_ads', '', 'Sample row — delete before import', 'yes']]), 'lead-import-template.csv', 'text/csv');
    }

    public function import(): void
    {
        $file = Request::file('file') ?? throw ValidationException::one('file', 'Choose a file.');
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'xlsx'], true)) throw ValidationException::one('file', 'Upload a .csv or .xlsx file.');
        if ($file['size'] > 5 * 1024 * 1024) throw ValidationException::one('file', 'File must be under 5 MB.');
        $branch = Request::int('branch_id') ?: null;
        if ($branch && !array_key_exists($branch, Scope::allowedBranches())) throw new HttpException(403);
        $rows = \App\Services\Importer::read($file['tmp_name'], $ext, 5001);
        if (!$rows) throw ValidationException::one('file', 'The file has no data rows.');
        $header = array_map(fn($h) => strtolower(trim((string) $h)), array_shift($rows));
        if (!in_array('name', $header, true) || !in_array('mobile', $header, true)) throw ValidationException::one('file', 'Header row must include name and mobile columns.');
        if (count($rows) > 5000) throw ValidationException::one('file', 'Maximum 5,000 rows per import.');
        $products = DB::pairs('SELECT code, id FROM loan_products WHERE deleted_at IS NULL');
        $sources = DB::pairs('SELECT code, id FROM lead_sources');
        $users = DB::pairs("SELECT email, id FROM users WHERE status = 'active' AND deleted_at IS NULL");
        $assignable = Scope::assignableUsers();
        $importSource = (int) ($sources['import'] ?? 0);
        $created = $skipped = 0;
        $errors = [];
        foreach ($rows as $i => $raw) {
            $r = [];
            foreach ($header as $k => $h) $r[$h] = isset($raw[$k]) ? trim((string) $raw[$k]) : '';
            if (implode('', $r) === '') continue;
            $line = $i + 2;
            try {
                $v = Validator::validate($r, ['name' => 'required|len:150', 'mobile' => 'required|mobile', 'alt_mobile' => 'nullable|mobile', 'email' => 'nullable|email', 'city' => 'nullable|len:80', 'state' => 'nullable|len:80', 'pincode' => 'nullable|pincode',
                    'employment_type' => 'nullable|in:salaried,self_employed_business,self_employed_professional,retired,other', 'monthly_income' => 'nullable|money', 'loan_amount' => 'nullable|money', 'vehicle_make' => 'nullable|len:60', 'vehicle_model' => 'nullable|len:80', 'vehicle_year' => 'nullable|year', 'notes' => 'nullable|len:2000']);
                if (LeadService::duplicates($v['mobile']) && Request::str('duplicates') !== 'create') { $skipped++; continue; }
                $assignee = null;
                if (($r['assigned_email'] ?? '') !== '') {
                    $assignee = (int) ($users[mb_strtolower($r['assigned_email'])] ?? 0) ?: null;
                    if (!$assignee || !isset($assignable[$assignee])) throw new ValidationException(['assigned_email' => 'Unknown or out-of-scope user ' . $r['assigned_email']]);
                }
                $consentYes = in_array(strtolower($r['consent'] ?? ''), ['yes', 'y', '1', 'true'], true);
                $data = $v + ['loan_product_id' => $products[$r['loan_product_code'] ?? ''] ?? null, 'lead_source_id' => $sources[$r['source_code'] ?? ''] ?? $importSource ?: null, 'branch_id' => $branch, 'assigned_to' => $assignee, 'priority' => 'medium'];
                if (!$assignee && Request::str('assign') === 'none') $data['_no_auto'] = true;
                LeadService::create($data, 'import', $consentYes ? ['purpose' => 'Contact and loan assistance', 'consent_text' => 'Marked as consented in import file', 'granted' => 1, 'channel' => 'import'] : []);
                $created++;
            } catch (ValidationException $e) {
                $errors[] = "Row {$line}: " . implode(' ', $e->errors);
                if (count($errors) > 200) break;
            }
        }
        Audit::log('import', 'leads', null, null, ['created' => $created, 'skipped' => $skipped, 'errors' => count($errors)]);
        $msg = "{$created} lead(s) imported, {$skipped} duplicate(s) skipped" . ($errors ? ', ' . count($errors) . ' row(s) with errors' : '') . '.';
        if ($errors) Response::json(['ok' => $created > 0, 'message' => $msg, 'error' => $msg . ' First errors: ' . implode(' | ', array_slice($errors, 0, 5)), 'redirect' => null], $created > 0 ? 200 : 422);
        Response::success($msg, '/leads');
    }
}
