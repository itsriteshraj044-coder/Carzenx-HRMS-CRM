<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Services\LeadService;
use App\Services\LoanService;

/** Global search across records the user is authorised to see (each group applies its own scope). */
final class SearchController extends Controller
{
    public function index(): void
    {
        $q = trim(Request::str('q'));
        if (mb_strlen($q) < 2) Response::json(['ok' => true, 'groups' => []]);
        $like = $this->like($q);
        $groups = [];
        $add = function (string $label, string $icon, array $rows, callable $map) use (&$groups) { if ($rows) $groups[] = ['label' => $label, 'icon' => $icon, 'items' => array_map($map, $rows)]; };

        if (Auth::can('leads.view')) {
            [$w, $p] = Scope::where('l', LeadService::SCOPE);
            $add('Leads', 'target', DB::all("SELECT l.id, l.name, l.lead_code, l.mobile FROM leads l WHERE l.deleted_at IS NULL AND {$w} AND (l.name LIKE ? OR l.mobile LIKE ? OR l.lead_code LIKE ? OR l.email LIKE ?) ORDER BY l.id DESC LIMIT 5", [...$p, $like, $like, $like, $like]),
                fn($r) => ['title' => $r['name'], 'sub' => $r['lead_code'] . ' · ' . $r['mobile'], 'url' => url('/leads/' . $r['id'])]);
        }
        if (Auth::can('customers.view')) {
            [$w, $p] = Scope::where('c', CustomerController::SCOPE);
            $add('Customers', 'contact-round', DB::all("SELECT c.id, c.name, c.customer_code, c.mobile FROM customers c WHERE c.deleted_at IS NULL AND {$w} AND (c.name LIKE ? OR c.mobile LIKE ? OR c.customer_code LIKE ? OR c.email LIKE ?) ORDER BY c.id DESC LIMIT 5", [...$p, $like, $like, $like, $like]),
                fn($r) => ['title' => $r['name'], 'sub' => $r['customer_code'] . ' · ' . $r['mobile'], 'url' => url('/customers/' . $r['id'] . '/360')]);
        }
        if (Auth::can('loans.view')) {
            [$w, $p] = Scope::where('la', LoanService::SCOPE);
            $add('Loan applications', 'file-text', DB::all("SELECT la.id, la.application_no, c.name FROM loan_applications la JOIN customers c ON c.id = la.customer_id WHERE la.deleted_at IS NULL AND {$w} AND (la.application_no LIKE ? OR c.name LIKE ? OR c.mobile LIKE ?) ORDER BY la.id DESC LIMIT 5", [...$p, $like, $like, $like]),
                fn($r) => ['title' => $r['application_no'], 'sub' => $r['name'], 'url' => url('/loans/' . $r['id'])]);
        }
        if (Auth::can('employees.view')) {
            [$w, $p] = Scope::where('e', ['branch' => 'branch_id', 'employee' => 'id']);
            $add('Employees', 'users', DB::all("SELECT e.id, e.first_name, e.last_name, e.employee_code FROM employees e WHERE e.deleted_at IS NULL AND {$w} AND (e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_code LIKE ? OR e.mobile LIKE ? OR e.work_email LIKE ?) LIMIT 5", [...$p, $like, $like, $like, $like, $like]),
                fn($r) => ['title' => trim($r['first_name'] . ' ' . $r['last_name']), 'sub' => $r['employee_code'], 'url' => url('/employees/' . $r['id'])]);
        }
        if (Auth::can('banks.view')) {
            $add('Banks & NBFCs', 'landmark', DB::all('SELECT id, name, code FROM bank_partners WHERE deleted_at IS NULL AND (name LIKE ? OR code LIKE ?) LIMIT 4', [$like, $like]), fn($r) => ['title' => $r['name'], 'sub' => $r['code'], 'url' => url('/bank-partners/' . $r['id'])]);
        }
        $ps = ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']];
        if (Auth::can('dsa.view')) {
            [$w, $p] = Scope::where('t', $ps);
            $add('DSA partners', 'handshake', DB::all("SELECT t.id, t.name, t.dsa_code FROM dsa_partners t WHERE t.deleted_at IS NULL AND {$w} AND (t.name LIKE ? OR t.dsa_code LIKE ? OR t.mobile LIKE ? OR t.business_name LIKE ?) LIMIT 4", [...$p, $like, $like, $like, $like]), fn($r) => ['title' => $r['name'], 'sub' => $r['dsa_code'], 'url' => url('/dsa-partners/' . $r['id'])]);
        }
        if (Auth::can('dealers.view')) {
            [$w, $p] = Scope::where('t', $ps);
            $add('Dealers', 'store', DB::all("SELECT t.id, t.showroom_name, t.dealer_code FROM dealers t WHERE t.deleted_at IS NULL AND {$w} AND (t.showroom_name LIKE ? OR t.dealer_code LIKE ? OR t.mobile LIKE ?) LIMIT 4", [...$p, $like, $like, $like]), fn($r) => ['title' => $r['showroom_name'], 'sub' => $r['dealer_code'], 'url' => url('/dealers/' . $r['id'])]);
        }
        if (Auth::can('tasks.view')) {
            $uid = Auth::id();
            $all = Auth::scope() === 'company';
            $add('Tasks', 'list-checks', DB::all('SELECT id, title, task_no FROM tasks WHERE deleted_at IS NULL AND (title LIKE ? OR task_no LIKE ?)' . ($all ? '' : ' AND (assigned_to = ? OR created_by = ? OR id IN (SELECT task_id FROM task_participants WHERE user_id = ?))') . ' ORDER BY id DESC LIMIT 4', $all ? [$like, $like] : [$like, $like, $uid, $uid, $uid]),
                fn($r) => ['title' => $r['title'], 'sub' => $r['task_no'], 'url' => url('/tasks/' . $r['id'])]);
        }
        if (Auth::can('documents.view')) {
            [$w, $p] = Scope::where('c', CustomerController::SCOPE);
            $add('Documents', 'folder-lock', DB::all("SELECT d.id, t.name, c.name AS cust FROM loan_documents d JOIN document_types t ON t.id = d.document_type_id JOIN customers c ON c.id = d.customer_id WHERE d.deleted_at IS NULL AND d.status <> 'superseded' AND {$w} AND (c.name LIKE ? OR c.mobile LIKE ?) ORDER BY d.id DESC LIMIT 4", [...$p, $like, $like]),
                fn($r) => ['title' => $r['name'], 'sub' => $r['cust'], 'url' => url('/documents?q=' . urlencode($r['cust']))]);
        }
        Response::json(['ok' => true, 'groups' => $groups]);
    }
}
