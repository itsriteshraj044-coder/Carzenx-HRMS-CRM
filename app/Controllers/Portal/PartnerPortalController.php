<?php
declare(strict_types=1);

namespace App\Controllers\Portal;

use App\Controllers\Controller;
use App\Controllers\DocumentController;
use App\Controllers\PartnerAdminController;
use App\Controllers\PayoutController;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Money as M;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Resources\Resource;
use App\Services\LeadService;

/**
 * DSA / dealer partner portal. Partners only ever see rows linked to their own partner id;
 * every query filters on that id explicitly (in addition to Scope rules for partner portals).
 */
final class PartnerPortalController extends Controller
{
    private function ctx(): array
    {
        $u = Auth::user();
        $kind = $u['portal'];
        if (!in_array($kind, ['dsa', 'dealer'], true)) throw new HttpException(403);
        $col = $kind === 'dsa' ? 'dsa_partner_id' : 'dealer_id';
        $pid = (int) ($u[$col] ?? 0);
        if (!$pid) throw new HttpException(403, 'Your login is not linked to a partner profile. Contact Carzenx.');
        $p = DB::one('SELECT * FROM ' . ($kind === 'dsa' ? 'dsa_partners' : 'dealers') . ' WHERE id = ? AND deleted_at IS NULL', [$pid]) ?? throw new HttpException(403);
        if ($p['status'] !== 'active') throw new HttpException(403, 'Your partner account is not active.');
        return ['kind' => $kind, 'col' => $col, 'id' => $pid, 'p' => $p, 'name' => $kind === 'dsa' ? $p['name'] : $p['showroom_name'], 'code' => $kind === 'dsa' ? $p['dsa_code'] : $p['dealer_code']];
    }

    private function page(string $title, string $html, array $crumbs = [], string $actions = ''): never
    {
        View::show('generic/list', ['title' => $title, 'body' => '', 'before' => $html, 'actions' => $actions, 'crumbs' => $crumbs]);
    }

    public function home(): void
    {
        $c = $this->ctx();
        $col = $c['col'];
        $m = date('Y-m-01');
        $s = DB::one("SELECT COUNT(*) leads, SUM(created_at >= ?) leads_month, SUM(converted_at IS NOT NULL) converted FROM leads WHERE {$col} = ? AND deleted_at IS NULL", [$m, $c['id']]);
        $a = DB::one("SELECT SUM(ws.is_terminal = 0) active, SUM(la.disbursement_date >= ?) disb_month, COALESCE(SUM(CASE WHEN la.disbursement_date >= ? THEN la.disbursed_amount END),0) disb_amt FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.{$col} = ? AND la.deleted_at IS NULL", [$m, $m, $c['id']]);
        $com = DB::one("SELECT COALESCE(SUM(CASE WHEN status IN ('calculated','approved','in_payout') THEN net_amount END),0) pending, COALESCE(SUM(CASE WHEN status = 'paid' THEN net_amount END),0) paid FROM commissions WHERE direction = 'payable' AND party_type = ? AND party_id = ?", [$c['kind'], $c['id']]);
        $recent = DB::all("SELECT la.id, la.application_no, cu.name, la.requested_amount, ws.name AS stage, ws.color FROM loan_applications la JOIN customers cu ON cu.id = la.customer_id JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.{$col} = ? AND la.deleted_at IS NULL ORDER BY la.updated_at DESC, la.id DESC LIMIT 8", [$c['id']]);
        $targets = \App\Services\PerformanceService::targetsWithProgress(DB::all("SELECT t.*, k.name AS kpi, k.metric, k.unit FROM targets t JOIN kpis k ON k.id = t.kpi_id WHERE t.{$col} = ? AND t.period_start <= CURDATE() AND t.period_end >= CURDATE()", [$c['id']]));
        $html = '<div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">' . kpi_card('Leads this month', (string) (int) $s['leads_month'], 'target', 'brand', (int) $s['leads'] . ' total', '/partner/leads') . kpi_card('Active applications', (string) (int) $a['active'], 'file-text', 'violet', '', '/partner/applications')
            . kpi_card('Disbursed this month', money_short($a['disb_amt']), 'banknote', 'green', (int) $a['disb_month'] . ' loans') . kpi_card('Commission pending', money_short($com['pending']), 'wallet', 'amber', 'Paid to date ' . money_short($com['paid']), '/partner/commissions') . '</div>'
            . '<div class="grid gap-5 xl:grid-cols-3"><div class="card xl:col-span-2"><div class="card-header"><h2 class="card-title">Recent applications</h2><a class="link text-xs" href="' . e(url('/partner/applications')) . '">All</a></div>'
            . data_table($recent, ['a' => ['Application', fn($r) => '<span class="font-semibold">' . e($r['application_no']) . '</span><div class="text-xs text-ink-500">' . e($r['name']) . '</div>'], 'm' => ['Amount', fn($r) => e(money_short($r['requested_amount']))], 's' => ['Status', fn($r) => stage_badge($r['stage'], $r['color'])]], fn($r) => '/partner/applications/' . $r['id'], 'pa', empty_state('No applications yet', 'Submit a lead to get started.', 'file-text', btn_link('Submit lead', '/partner/leads/create', 'plus', 'btn-primary')))
            . '</div><div class="space-y-5"><div class="card"><div class="card-header"><h2 class="card-title">Your profile</h2></div><div class="card-body space-y-2 text-sm"><div class="flex justify-between"><span class="text-muted">Code</span><strong>' . e($c['code']) . '</strong></div><div class="flex justify-between"><span class="text-muted">Relationship manager</span><span>' . e(DB::value('SELECT name FROM users WHERE id = ?', [$c['p']['relationship_manager_id']]) ?? '—') . '</span></div><div class="flex justify-between"><span class="text-muted">Agreement valid till</span><span>' . e(fmt_date($c['p']['agreement_valid_till'])) . '</span></div></div></div>';
        if ($targets) {
            $html .= '<div class="card"><div class="card-header"><h2 class="card-title">Targets</h2></div><div class="card-body space-y-3">';
            foreach ($targets as $t) $html .= '<div><div class="mb-1 flex justify-between text-sm"><span>' . e($t['kpi']) . '</span><span>' . e($t['pct']) . '%</span></div><div class="h-2 rounded-full bg-ink-100 dark:bg-ink-800"><div class="h-2 rounded-full bg-brand-600" style="width:' . min(100, $t['pct']) . '%"></div></div></div>';
            $html .= '</div></div>';
        }
        $html .= '</div></div>';
        $this->page('Welcome, ' . $c['name'], $html, [], btn_link('Submit a lead', '/partner/leads/create', 'plus', 'btn-primary'));
    }

    public function leads(): void
    {
        $c = $this->ctx();
        $p = [$c['id']];
        $w = "l.{$c['col']} = ? AND l.deleted_at IS NULL";
        if (($q = Request::str('q')) !== '') { $w .= ' AND (l.name LIKE ? OR l.mobile LIKE ? OR l.lead_code LIKE ?)'; array_push($p, ...array_fill(0, 3, $this->like($q))); }
        [$rows, $total, $page, $per] = $this->paginate('SELECT l.*, ws.name AS stage, ws.color, lp.name AS product', "FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id LEFT JOIN loan_products lp ON lp.id = l.loan_product_id WHERE {$w}", $p, 'l.id DESC');
        $body = data_table($rows, ['l' => ['Lead', fn($r) => '<span class="font-semibold">' . e($r['name']) . '</span><div class="text-xs text-ink-500">' . e($r['lead_code']) . ' · ' . e(mask_mobile($r['mobile'])) . '</div>'], 'p' => ['Product', fn($r) => e($r['product'] ?? '—')], 'a' => ['Amount', fn($r) => $r['loan_amount'] ? e(money_short($r['loan_amount'])) : '—'], 's' => ['Status', fn($r) => stage_badge($r['stage'], $r['color'])], 'd' => ['Submitted', fn($r) => e(fmt_date($r['created_at']))]],
            fn($r) => '/partner/leads/' . $r['id'], 'pl', empty_state('No leads yet', '', 'target', btn_link('Submit lead', '/partner/leads/create', 'plus', 'btn-primary'))) . ($rows ? pagination($total, $page, $per) : '');
        $this->list('My leads', $body, ['filters' => $this->search('Name, mobile, lead ID'), 'actions' => btn_link('Submit lead', '/partner/leads/create', 'plus', 'btn-primary')]);
    }

    public function createLead(): void
    {
        $this->ctx();
        $this->form('Submit a lead', '/partner/leads', [
            'name' => ['label' => 'Customer name', 'required' => true], 'mobile' => ['label' => 'Customer mobile', 'type' => 'mobile', 'required' => true], 'email' => ['label' => 'Email', 'type' => 'email'],
            'city' => ['label' => 'City', 'required' => true], 'state' => ['label' => 'State', 'type' => 'select', 'options' => Resource::states()],
            'employment_type' => ['label' => 'Employment', 'type' => 'select', 'options' => Resource::employmentTypes()], 'monthly_income' => ['label' => 'Monthly income (₹)', 'type' => 'money'],
            'loan_product_id' => ['label' => 'Loan product', 'type' => 'select', 'required' => true], 'loan_amount' => ['label' => 'Loan amount (₹)', 'type' => 'money'],
            'vehicle_make' => ['label' => 'Vehicle make'], 'vehicle_model' => ['label' => 'Vehicle model'], 'vehicle_year' => ['label' => 'Year', 'type' => 'year'], 'vehicle_value' => ['label' => 'Vehicle value (₹)', 'type' => 'money'],
            'notes' => ['label' => 'Notes', 'type' => 'textarea'],
            'consent_given' => ['label' => 'The customer has consented to Carzenx contacting them and processing their details for loan assistance.', 'type' => 'bool', 'required' => true, 'col' => 'full'],
        ], [], ['optionsMap' => ['loan_product_id' => DB::pairs('SELECT id, name FROM loan_products WHERE is_active = 1 AND deleted_at IS NULL ORDER BY name')], 'submit' => 'Submit lead', 'back' => '/partner/leads']);
    }

    public function storeLead(): void
    {
        $c = $this->ctx();
        if (!RateLimiterGuard::ok('partner-lead:' . Auth::id())) throw ValidationException::one('name', 'Too many submissions. Please wait a few minutes.');
        $d = Validator::validate(Request::all(), ['name' => 'required|len:150', 'mobile' => 'required|mobile', 'email' => 'nullable|email', 'city' => 'required|len:80', 'state' => 'nullable|len:80', 'employment_type' => 'nullable|in:salaried,self_employed_business,self_employed_professional,retired,other',
            'monthly_income' => 'nullable|money', 'loan_product_id' => 'required|int|exists:loan_products', 'loan_amount' => 'nullable|money', 'vehicle_make' => 'nullable|len:60', 'vehicle_model' => 'nullable|len:80', 'vehicle_year' => 'nullable|year', 'vehicle_value' => 'nullable|money', 'notes' => 'nullable|len:2000', 'consent_given' => 'bool']);
        if (!$d['consent_given']) throw ValidationException::one('consent_given', 'Customer consent is required.');
        $dups = LeadService::duplicates($d['mobile']);
        $source = DB::value('SELECT id FROM lead_sources WHERE code = ?', [$c['kind'] === 'dsa' ? 'dsa_referral' : 'dealer_referral']);
        $id = LeadService::create($d + [$c['col'] => $c['id'], 'lead_source_id' => $source ?: null, 'branch_id' => $c['p']['branch_id'], 'assigned_to' => $c['p']['relationship_manager_id'] ?: null, 'priority' => 'medium'], 'partner',
            ['purpose' => 'Contact and loan assistance', 'consent_text' => 'Confirmed by partner ' . $c['code'] . ' at submission', 'granted' => 1, 'channel' => 'partner_portal', 'ip' => Request::ip(), 'user_agent' => Request::userAgent()]);
        if ($dups) LeadService::activity($id, 'system', 'Possible duplicate of ' . implode(', ', array_column($dups, 'lead_code')) . ' (flagged for staff review)');
        Response::success('Lead submitted. Reference: ' . DB::value('SELECT lead_code FROM leads WHERE id = ?', [$id]), '/partner/leads/' . $id);
    }

    public function showLead(int $id): void
    {
        $c = $this->ctx();
        $l = DB::one("SELECT l.*, ws.name AS stage, ws.color, lp.name AS product FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id LEFT JOIN loan_products lp ON lp.id = l.loan_product_id WHERE l.id = ? AND l.{$c['col']} = ? AND l.deleted_at IS NULL", [$id, $c['id']]) ?? throw new HttpException(404);
        $docs = DB::all('SELECT d.id, d.status, d.created_at, d.remarks, t.name FROM loan_documents d JOIN document_types t ON t.id = d.document_type_id WHERE d.lead_id = ? AND d.deleted_at IS NULL AND d.status <> \'superseded\' ORDER BY d.id DESC', [$id]);
        $types = DB::pairs("SELECT id, name FROM document_types WHERE is_active = 1 AND applies_to IN ('customer','any') ORDER BY sort_order");
        $html = '<div class="grid gap-5 lg:grid-cols-3"><div class="card lg:col-span-2"><div class="card-body"><dl class="dl"><div><dt>Customer</dt><dd>' . e($l['name']) . '</dd></div><div><dt>Mobile</dt><dd>' . e(mask_mobile($l['mobile'])) . '</dd></div><div><dt>City</dt><dd>' . e($l['city'] ?? '—') . '</dd></div>'
            . '<div><dt>Product</dt><dd>' . e($l['product'] ?? '—') . '</dd></div><div><dt>Loan amount</dt><dd>' . e($l['loan_amount'] ? money($l['loan_amount']) : '—') . '</dd></div><div><dt>Status</dt><dd>' . stage_badge($l['stage'], $l['color']) . '</dd></div></dl></div></div>'
            . '<div class="card"><div class="card-header"><h2 class="card-title">Documents</h2></div><ul class="divide-y divide-ink-100 dark:divide-ink-800">' . implode('', array_map(fn($d) => '<li class="flex justify-between px-4 py-2 text-sm"><span>' . e($d['name']) . '</span>' . badge($d['status']) . '</li>', $docs)) . '</ul>'
            . '<form method="post" action="' . e(url('/partner/leads/' . $id . '/documents')) . '" data-ajax data-on-success="reload" enctype="multipart/form-data" class="space-y-3 border-t border-ink-100 p-4 dark:border-ink-800">' . csrf_field()
            . form_field('document_type_id', ['label' => 'Document type', 'type' => 'select', 'required' => true, 'col' => 'full'], null, $types) . form_field('file', ['label' => 'File (PDF / image)', 'type' => 'file', 'required' => true, 'col' => 'full']) . '<button class="btn-primary w-full" type="submit">Upload</button></form></div></div>';
        $this->page($l['lead_code'], $html, ['My leads' => '/partner/leads', $l['lead_code'] => null]);
    }

    public function uploadDocument(int $id): void
    {
        $c = $this->ctx();
        $l = DB::one("SELECT * FROM leads WHERE id = ? AND {$c['col']} = ? AND deleted_at IS NULL", [$id, $c['id']]) ?? throw new HttpException(404);
        $d = Validator::validate(Request::all(), ['document_type_id' => 'required|int|exists:document_types']);
        $file = Request::file('file') ?? throw ValidationException::one('file', 'Choose a file.');
        DocumentController::store(['lead_id' => $id, 'customer_id' => $l['customer_id'], 'loan_application_id' => DB::value('SELECT id FROM loan_applications WHERE lead_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1', [$id]) ?: null, 'document_type_id' => $d['document_type_id']], $file, $c['kind']);
        Response::success('Document uploaded for verification.', '/partner/leads/' . $id);
    }

    public function applications(): void
    {
        $c = $this->ctx();
        [$rows, $total, $page, $per] = $this->paginate('SELECT la.*, cu.name AS customer, ws.name AS stage, ws.color, lp.name AS product', "FROM loan_applications la JOIN customers cu ON cu.id = la.customer_id JOIN workflow_stages ws ON ws.id = la.stage_id JOIN loan_products lp ON lp.id = la.loan_product_id WHERE la.{$c['col']} = ? AND la.deleted_at IS NULL", [$c['id']], 'la.id DESC');
        $body = data_table($rows, ['a' => ['Application', fn($r) => '<span class="font-semibold">' . e($r['application_no']) . '</span><div class="text-xs text-ink-500">' . e($r['customer']) . '</div>'], 'p' => ['Product', fn($r) => e($r['product'])],
            'r' => ['Requested', fn($r) => e(money_short($r['requested_amount']))], 'd' => ['Disbursed', fn($r) => $r['disbursed_amount'] ? e(money_short($r['disbursed_amount'])) : '—'], 's' => ['Status', fn($r) => stage_badge($r['stage'], $r['color'])]],
            fn($r) => '/partner/applications/' . $r['id'], 'papps', empty_state('No applications yet', '', 'file-text')) . ($rows ? pagination($total, $page, $per) : '');
        $this->list('Applications', $body);
    }

    public function showApplication(int $id): void
    {
        $c = $this->ctx();
        $a = DB::one("SELECT la.*, cu.name AS customer, ws.name AS stage, ws.color, lp.name AS product FROM loan_applications la JOIN customers cu ON cu.id = la.customer_id JOIN workflow_stages ws ON ws.id = la.stage_id JOIN loan_products lp ON lp.id = la.loan_product_id WHERE la.id = ? AND la.{$c['col']} = ? AND la.deleted_at IS NULL", [$id, $c['id']]) ?? throw new HttpException(404);
        $hist = DB::all('SELECT h.created_at, t.name FROM loan_status_history h JOIN workflow_stages t ON t.id = h.to_stage_id WHERE h.loan_application_id = ? ORDER BY h.id DESC', [$id]);
        $html = '<div class="grid gap-5 lg:grid-cols-3"><div class="card lg:col-span-2"><div class="card-body"><dl class="dl"><div><dt>Customer</dt><dd>' . e($a['customer']) . '</dd></div><div><dt>Product</dt><dd>' . e($a['product']) . '</dd></div><div><dt>Status</dt><dd>' . stage_badge($a['stage'], $a['color']) . '</dd></div>'
            . '<div><dt>Requested</dt><dd>' . e(money($a['requested_amount'])) . '</dd></div><div><dt>Sanctioned</dt><dd>' . e($a['sanctioned_amount'] ? money($a['sanctioned_amount']) : '—') . '</dd></div><div><dt>Disbursed</dt><dd>' . e($a['disbursed_amount'] ? money($a['disbursed_amount']) . ' on ' . fmt_date($a['disbursement_date']) : '—') . '</dd></div></dl></div></div>'
            . '<div class="card"><div class="card-header"><h2 class="card-title">Progress</h2></div><div class="card-body">' . implode('', array_map(fn($h) => '<div class="timeline-item"><span class="timeline-dot"></span><div class="text-sm font-semibold">' . e($h['name']) . '</div><div class="text-xs text-ink-500">' . e(fmt_datetime($h['created_at'])) . '</div></div>', $hist)) . '</div></div></div>';
        $this->page($a['application_no'], $html, ['Applications' => '/partner/applications', $a['application_no'] => null]);
    }

    public function commissions(): void
    {
        $c = $this->ctx();
        $rows = DB::all("SELECT cm.*, la.application_no FROM commissions cm JOIN loan_applications la ON la.id = cm.loan_application_id WHERE cm.direction = 'payable' AND cm.party_type = ? AND cm.party_id = ? AND cm.status NOT IN ('cancelled') ORDER BY cm.disbursement_date DESC LIMIT 500", [$c['kind'], $c['id']]);
        $tot = ['pending' => '0', 'paid' => '0'];
        foreach ($rows as $r) { $k = $r['status'] === 'paid' ? 'paid' : 'pending'; $tot[$k] = M::add($tot[$k], $r['net_amount']); }
        $from = date('Y-m-01', strtotime('-2 months'));
        $html = '<div class="mb-5 grid grid-cols-2 gap-3">' . kpi_card('Pending', money($tot['pending']), 'hourglass', 'amber') . kpi_card('Paid', money($tot['paid']), 'circle-check', 'green') . '</div>'
            . '<div class="card">' . data_table($rows, ['n' => ['Commission', fn($r) => e($r['commission_no']) . '<div class="text-xs text-ink-500">' . e($r['application_no']) . '</div>'], 'd' => ['Disbursed on', fn($r) => e(fmt_date($r['disbursement_date']))], 'b' => ['Loan amount', fn($r) => e(money($r['base_amount']))],
                'g' => ['Gross', fn($r) => e(money($r['gross_amount']))], 't' => ['TDS', fn($r) => e(money($r['tds_amount']))], 'net' => ['Net', fn($r) => '<strong>' . e(money($r['net_amount'])) . '</strong>'], 's' => ['Status', fn($r) => badge($r['status'])]], null, 'pc', empty_state('No commissions yet', 'Commissions appear after disbursement and calculation.', 'badge-indian-rupee')) . '</div>';
        $this->page('Commission statement', $html, [], '<form method="get" action="' . e(url('/partner/statement')) . '" class="flex flex-wrap items-center gap-2"><input type="date" name="from" value="' . e($from) . '" class="input w-auto" aria-label="From"><input type="date" name="to" value="' . e(date('Y-m-d')) . '" class="input w-auto" aria-label="To"><button class="btn-primary" type="submit">' . icon('file-down') . 'Download PDF</button></form>');
    }

    public function statement(): void
    {
        $c = $this->ctx();
        $from = Request::str('from', date('Y-m-01'));
        $to = Request::str('to', date('Y-m-d'));
        if (!strtotime($from) || !strtotime($to)) throw ValidationException::one('from', 'Invalid dates.');
        Response::stream(PartnerAdminController::statementPdf($c['kind'], $c['id'], $from, $to), 'statement-' . $c['code'] . '.pdf', 'application/pdf');
    }

    public function payouts(): void
    {
        $c = $this->ctx();
        $rows = DB::all("SELECT * FROM payouts WHERE party_type = ? AND party_id = ? AND status IN ('approved','paid') ORDER BY id DESC", [$c['kind'], $c['id']]);
        $body = data_table($rows, ['n' => ['Payout', fn($r) => e($r['payout_no'])], 'p' => ['Period', fn($r) => e(fmt_date($r['period_from']) . ' – ' . fmt_date($r['period_to']))], 'net' => ['Net', fn($r) => '<strong>' . e(money($r['net_amount'])) . '</strong>'],
            's' => ['Status', fn($r) => badge($r['status']) . ($r['payment_reference'] ? '<div class="text-xs text-ink-500">' . e(fmt_date($r['paid_at']) . ' · ' . $r['payment_reference']) . '</div>' : '')], 'd' => ['', fn($r) => btn_link('Statement', '/partner/payouts/' . $r['id'] . '/statement', 'file-down', 'btn-secondary btn-sm')]], null, 'pp', empty_state('No payouts yet', '', 'wallet'));
        $this->list('Payouts', $body);
    }

    public function payoutStatement(int $id): void
    {
        $c = $this->ctx();
        $p = DB::one("SELECT * FROM payouts WHERE id = ? AND party_type = ? AND party_id = ? AND status IN ('approved','paid')", [$id, $c['kind'], $c['id']]) ?? throw new HttpException(404);
        Response::stream(PayoutController::statementPdf($p), 'payout-' . $p['payout_no'] . '.pdf', 'application/pdf');
    }

    public function profile(): void
    {
        $c = $this->ctx();
        $p = $c['p'];
        $html = '<div class="card max-w-3xl"><div class="card-body"><dl class="dl">' . implode('', array_map(fn($kv) => '<div><dt>' . e($kv[0]) . '</dt><dd>' . e($kv[1] ?: '—') . '</dd></div>', [['Name', $c['name']], ['Code', $c['code']], ['Mobile', $p['mobile']], ['Email', $p['email']], ['City', $p['city']], ['GSTIN', $p['gstin']], ['PAN', $p['pan_last4'] ? '••••••' . $p['pan_last4'] : ''], ['Bank account', $p['bank_account_last4'] ? '••••' . $p['bank_account_last4'] : ''], ['Agreement valid till', fmt_date($p['agreement_valid_till'])]]))
            . '</dl><p class="mt-6 text-sm text-ink-500">To change bank or tax details, contact your Carzenx relationship manager. Changes are verified before payouts.</p></div></div>';
        $this->page('Partner profile', $html, [], btn_link('Account & password', '/account', 'key-round'));
    }
}

/** Small DB-backed limiter for partner submissions (20 per 10 minutes). */
final class RateLimiterGuard
{
    public static function ok(string $key): bool
    {
        return \App\Core\RateLimiter::hit($key, 20, 600);
    }
}
