<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Request;
use App\Core\Scope;
use App\Core\View;
use App\Services\Recent;

final class CustomerController extends Controller
{
    public const SCOPE = ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']];

    public function view360(int $id): void
    {
        $c = Scope::assert('customers', $id, self::SCOPE);
        $c['rm'] = DB::value('SELECT name FROM users WHERE id = ?', [$c['relationship_manager_id']]);
        $c['branch'] = DB::value('SELECT name FROM branches WHERE id = ?', [$c['branch_id']]);
        $reveal = can('customers.sensitive') && Request::int('reveal') === 1;
        if ($reveal) Audit::log('view_sensitive', 'customers', $id, null, null, 'PAN revealed');
        Recent::touch('customers', $id, 'Customer: ' . $c['name'], '/customers/' . $id . '/360');
        $apps = DB::all('SELECT la.*, ws.name AS stage, ws.color, ws.is_terminal, lp.name AS product FROM loan_applications la JOIN workflow_stages ws ON ws.id = la.stage_id JOIN loan_products lp ON lp.id = la.loan_product_id WHERE la.customer_id = ? AND la.deleted_at IS NULL ORDER BY la.id DESC', [$id]);
        $appIds = array_column($apps, 'id') ?: [0];
        $leadIds = DB::column('SELECT id FROM leads WHERE (customer_id = ? OR mobile = ?) AND deleted_at IS NULL', [$id, $c['mobile']]) ?: [0];
        View::show('customers/360', [
            'title' => $c['name'], 'c' => $c, 'reveal' => $reveal, 'pan' => $reveal ? Crypto::decrypt($c['pan_enc']) : null, 'apps' => $apps,
            'leads' => DB::all('SELECT l.*, ws.name AS stage, ws.color FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id WHERE l.id IN (' . DB::in($leadIds) . ') ORDER BY l.id DESC', $leadIds),
            'vehicles' => DB::all('SELECT * FROM vehicles WHERE customer_id = ? AND deleted_at IS NULL', [$id]),
            'submissions' => DB::all('SELECT bs.*, b.name AS bank, la.application_no FROM bank_submissions bs JOIN bank_partners b ON b.id = bs.bank_partner_id JOIN loan_applications la ON la.id = bs.loan_application_id WHERE bs.loan_application_id IN (' . DB::in($appIds) . ') ORDER BY bs.id DESC', $appIds),
            'docs' => DB::all("SELECT d.*, t.name AS type_name FROM loan_documents d JOIN document_types t ON t.id = d.document_type_id WHERE d.customer_id = ? AND d.deleted_at IS NULL AND d.status <> 'superseded' ORDER BY d.id DESC", [$id]),
            'followups' => DB::all("SELECT f.*, u.name AS owner FROM follow_ups f LEFT JOIN users u ON u.id = f.assigned_to WHERE (f.related_type = 'customer' AND f.related_id = ?) OR (f.related_type = 'lead' AND f.related_id IN (" . DB::in($leadIds) . ")) OR (f.related_type = 'loan_application' AND f.related_id IN (" . DB::in($appIds) . ")) ORDER BY f.scheduled_at DESC LIMIT 30", [$id, ...$leadIds, ...$appIds]),
            'comms' => DB::all("SELECT cl.*, u.name AS user_name FROM communication_logs cl LEFT JOIN users u ON u.id = cl.user_id WHERE (cl.related_type = 'customer' AND cl.related_id = ?) OR (cl.related_type = 'lead' AND cl.related_id IN (" . DB::in($leadIds) . ")) ORDER BY cl.id DESC LIMIT 30", [$id, ...$leadIds]),
            'consent' => DB::all("SELECT * FROM consent_records WHERE (subject_type = 'customer' AND subject_id = ?) OR (subject_type = 'lead' AND subject_id IN (" . DB::in($leadIds) . ")) ORDER BY id DESC", [$id, ...$leadIds]),
            'rto' => DB::all('SELECT * FROM rto_requests WHERE customer_id = ? AND deleted_at IS NULL ORDER BY id DESC', [$id]),
            'timeline' => DB::all("SELECT 'application' AS kind, h.created_at, CONCAT(la.application_no, ': ', ws.name) AS title, h.remarks AS body FROM loan_status_history h JOIN loan_applications la ON la.id = h.loan_application_id JOIN workflow_stages ws ON ws.id = h.to_stage_id WHERE h.loan_application_id IN (" . DB::in($appIds) . ")
                UNION ALL SELECT 'lead', a.created_at, a.title, a.body FROM lead_activities a WHERE a.lead_id IN (" . DB::in($leadIds) . ") ORDER BY created_at DESC LIMIT 60", [...$appIds, ...$leadIds]),
            'crumbs' => ['Customers' => '/customers', $c['name'] => '/customers/' . $id, '360°' => null],
        ]);
    }
}
