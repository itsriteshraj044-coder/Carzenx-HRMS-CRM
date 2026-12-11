<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;

/** HR helpdesk tickets raised by employees. */
final class TicketController extends Controller
{
    private const CATS = ['payroll' => 'Payroll', 'attendance' => 'Attendance', 'leave' => 'Leave', 'documents' => 'Documents', 'it' => 'IT / access', 'policy' => 'Policy', 'grievance' => 'Grievance', 'other' => 'Other'];

    private function find(int $id): array
    {
        $t = DB::one("SELECT t.*, e.first_name, e.last_name, e.employee_code, e.user_id AS emp_user, u.name AS assignee FROM hr_tickets t JOIN employees e ON e.id = t.employee_id LEFT JOIN users u ON u.id = t.assigned_to WHERE t.id = ?", [$id]) ?? throw new HttpException(404);
        if ((int) $t['employee_id'] !== Auth::employeeId()) { Auth::authorize('tickets.view'); Scope::assert('employees', (int) $t['employee_id'], ['branch' => 'branch_id', 'employee' => 'id']); }
        return $t;
    }

    public function index(): void
    {
        $all = Auth::can('tickets.view');
        $status = Request::str('status', 'open');
        $p = [];
        if ($all) { [$w, $p] = Scope::where('e', ['branch' => 'branch_id', 'employee' => 'id']); }
        else { $w = 't.employee_id = ?'; $p = [(int) Auth::employeeId()]; }
        if ($status !== 'all') { $w .= $status === 'open' ? " AND t.status IN ('open','in_progress')" : ' AND t.status = ?'; if ($status !== 'open') $p[] = $status; }
        [$rows, $total, $page, $per] = $this->paginate('SELECT t.*, e.first_name, e.last_name', "FROM hr_tickets t JOIN employees e ON e.id = t.employee_id WHERE {$w}", $p, 't.id DESC');
        $body = data_table($rows, [
            'no' => ['Ticket', fn($t) => '<span class="font-semibold">' . e($t['subject']) . '</span><div class="text-xs text-ink-500">' . e($t['ticket_no']) . ($all ? ' · ' . e(trim($t['first_name'] . ' ' . $t['last_name'])) : '') . '</div>'],
            'cat' => ['Category', fn($t) => e(self::CATS[$t['category']] ?? $t['category'])], 'pri' => ['Priority', fn($t) => priority_badge($t['priority'])],
            'status' => ['Status', fn($t) => badge($t['status'])], 'at' => ['Raised', fn($t) => e(time_ago($t['created_at']))],
        ], fn($t) => '/tickets/' . $t['id'], 'tk', empty_state('No tickets', 'Raise a ticket for payroll, attendance, documents or any HR query.', 'life-buoy')) . ($rows ? pagination($total, $page, $per) : '');
        $tabs = $this->tabLinks(['open' => ['Open', '/tickets'], 'resolved' => ['Resolved', '/tickets?status=resolved'], 'closed' => ['Closed', '/tickets?status=closed'], 'all' => ['All', '/tickets?status=all']], $status);
        $this->list('HR helpdesk', $body, ['tabs' => $tabs, 'actions' => Auth::employeeId() ? btn_link('New ticket', '/tickets/create', 'plus', 'btn-primary', ['data-slideover' => '', 'data-title' => 'New HR ticket']) : '', 'crumbs' => ['HR helpdesk' => null]]);
    }

    public function create(): void
    {
        $this->form('New HR ticket', '/tickets', [
            'category' => ['label' => 'Category', 'type' => 'select', 'required' => true, 'options' => self::CATS],
            'priority' => ['label' => 'Priority', 'type' => 'select', 'required' => true, 'options' => ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'], 'default' => 'medium'],
            'subject' => ['label' => 'Subject', 'required' => true, 'col' => 'full'],
            'description' => ['label' => 'Describe your request', 'type' => 'textarea', 'required' => true, 'rows' => 5],
        ], [], ['submit' => 'Raise ticket', 'back' => '/tickets']);
    }

    public function store(): void
    {
        $eid = Auth::employeeId() ?? throw ValidationException::one('subject', 'Only employees can raise HR tickets.');
        $d = Validator::validate(Request::all(), ['category' => 'required|in:' . implode(',', array_keys(self::CATS)), 'priority' => 'required|in:low,medium,high,urgent', 'subject' => 'required|len:190', 'description' => 'required|len:5000']);
        $id = DB::insert('hr_tickets', $d + ['ticket_no' => Numbering::next('ticket'), 'employee_id' => $eid]);
        Notifier::toPermission('tickets.manage', 'approval_pending', 'New HR ticket: ' . $d['subject'], self::CATS[$d['category']], '/tickets/' . $id);
        Audit::log('create', 'hr_tickets', $id);
        Response::success('Ticket raised. HR will respond here.', '/tickets/' . $id);
    }

    public function show(int $id): void
    {
        $t = $this->find($id);
        $comments = DB::all('SELECT c.*, u.name FROM ticket_comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.ticket_id = ? ORDER BY c.id', [$id]);
        View::show('tickets/show', ['title' => $t['subject'], 't' => $t, 'comments' => $comments, 'cats' => self::CATS, 'staff' => can('tickets.manage') ? Scope::assignableUsers() : [], 'crumbs' => ['HR helpdesk' => '/tickets', $t['ticket_no'] => null]]);
    }

    public function comment(int $id): void
    {
        $t = $this->find($id);
        if ($t['status'] === 'closed') throw ValidationException::one('body', 'This ticket is closed.');
        $body = Request::str('body');
        if ($body === '' || mb_strlen($body) > 5000) throw ValidationException::one('body', 'Enter a message (max 5000 characters).');
        DB::insert('ticket_comments', ['ticket_id' => $id, 'user_id' => Auth::id(), 'body' => $body, 'created_at' => date('Y-m-d H:i:s')]);
        $notify = (int) $t['emp_user'] === Auth::id() ? ($t['assigned_to'] ? [(int) $t['assigned_to']] : []) : [(int) $t['emp_user']];
        if ($notify) Notifier::send($notify, 'system', 'New reply on ' . $t['ticket_no'], str_limit($body, 120), '/tickets/' . $id);
        elseif ((int) $t['emp_user'] === Auth::id()) Notifier::toPermission('tickets.manage', 'system', 'New reply on ' . $t['ticket_no'], str_limit($body, 120), '/tickets/' . $id);
        Response::success('Reply posted.', '/tickets/' . $id);
    }

    public function status(int $id): void
    {
        $t = $this->find($id);
        $d = Validator::validate(Request::all(), ['status' => 'required|in:open,in_progress,resolved,closed', 'assigned_to' => 'nullable|int', 'resolution' => 'nullable|len:5000']);
        if (in_array($d['status'], ['resolved', 'closed'], true) && !$d['resolution'] && !$t['resolution']) throw ValidationException::one('resolution', 'Add a resolution note.');
        DB::update('hr_tickets', ['status' => $d['status'], 'assigned_to' => $d['assigned_to'], 'resolution' => $d['resolution'] ?: $t['resolution'], 'resolved_at' => in_array($d['status'], ['resolved', 'closed'], true) ? date('Y-m-d H:i:s') : null], 'id = ?', [$id]);
        if ($t['emp_user']) Notifier::send((int) $t['emp_user'], 'system', 'Ticket ' . $t['ticket_no'] . ' is ' . humanize($d['status']), $d['resolution'] ?? '', '/tickets/' . $id);
        Audit::log('status', 'hr_tickets', $id, $t, $d);
        Response::success('Ticket updated.', '/tickets/' . $id);
    }
}
