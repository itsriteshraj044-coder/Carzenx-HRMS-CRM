<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Core\View;
use App\Services\AttendanceService;
use App\Services\LeaveService;

/** Employee self-service portal. */
final class SelfServiceController extends Controller
{
    public function index(): void
    {
        if (!Auth::employeeId()) View::show('me/unlinked', ['title' => 'My workspace']);
        $emp = AttendanceService::employeeForUser();
        $eid = (int) $emp['id'];
        $uid = (int) Auth::id();
        $today = DB::one('SELECT * FROM attendance WHERE employee_id = ? AND date = ?', [$eid, AttendanceService::attendanceDate($emp)]);
        $balances = [];
        foreach (DB::all("SELECT * FROM leave_types WHERE is_active = 1 AND is_paid = 1 AND (gender_restriction = 'any' OR gender_restriction = ?) ORDER BY name LIMIT 4", [$emp['gender'] ?? '']) as $t) {
            $balances[] = ['name' => $t['name'], 'available' => LeaveService::balance($eid, (int) $t['id'])['available']];
        }
        View::show('me/index', [
            'title' => 'My workspace', 'emp' => $emp, 'today' => $today, 'balances' => $balances,
            'tasks' => DB::all("SELECT * FROM tasks WHERE deleted_at IS NULL AND status NOT IN ('done','cancelled') AND (assigned_to = ? OR id IN (SELECT task_id FROM task_participants WHERE user_id = ?)) ORDER BY due_at IS NULL, due_at LIMIT 6", [$uid, $uid]),
            'leads' => Auth::can('leads.view') ? DB::all("SELECT l.id, l.lead_code, l.name, l.mobile, l.next_follow_up_at, ws.name AS stage, ws.color FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id WHERE l.assigned_to = ? AND l.deleted_at IS NULL AND l.archived_at IS NULL AND ws.is_terminal = 0 ORDER BY l.next_follow_up_at IS NULL, l.next_follow_up_at LIMIT 6", [$uid]) : [],
            'followups' => DB::all("SELECT f.*, l.name AS lead_name, l.mobile FROM follow_ups f LEFT JOIN leads l ON f.related_type = 'lead' AND l.id = f.related_id WHERE f.assigned_to = ? AND f.status = 'pending' AND f.scheduled_at < ? ORDER BY f.scheduled_at LIMIT 6", [$uid, date('Y-m-d 23:59:59')]),
            'announcements' => \App\Services\AnnouncementService::visible(4),
            'payslip' => DB::one("SELECT p.* FROM payroll p JOIN payroll_runs r ON r.id = p.payroll_run_id WHERE p.employee_id = ? AND r.status IN ('locked','paid') ORDER BY p.month DESC LIMIT 1", [$eid]),
            'targets' => \App\Services\PerformanceService::targetsWithProgress(DB::all('SELECT t.*, k.name AS kpi, k.metric, k.unit FROM targets t JOIN kpis k ON k.id = t.kpi_id WHERE t.employee_id = ? AND t.period_start <= CURDATE() AND t.period_end >= CURDATE()', [$eid])),
        ]);
    }

    public function profile(): void
    {
        $emp = AttendanceService::employeeForUser();
        $this->form('My profile', '/me/profile', [
            'personal_email' => ['label' => 'Personal email', 'type' => 'email'],
            'alt_mobile' => ['label' => 'Alternate mobile', 'type' => 'mobile'],
            'current_address' => ['label' => 'Current address', 'type' => 'textarea'],
            'city' => ['label' => 'City'],
            'pincode' => ['label' => 'PIN code'],
            'marital_status' => ['label' => 'Marital status', 'type' => 'select', 'options' => ['single' => 'Single', 'married' => 'Married', 'other' => 'Other']],
            'blood_group' => ['label' => 'Blood group', 'type' => 'select', 'options' => array_combine($bg = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], $bg)],
            'emergency_contact_name' => ['label' => 'Emergency contact name', 'section' => 'Emergency contact'],
            'emergency_contact_relation' => ['label' => 'Relation'],
            'emergency_contact_phone' => ['label' => 'Emergency phone', 'type' => 'phone'],
        ], $emp, ['submit' => 'Save', 'back' => '/me', 'subtitle' => 'Name, designation, bank and statutory details can only be changed by HR (raise an HR ticket).', 'crumbs' => ['My workspace' => '/me', 'Profile' => null]]);
    }

    public function updateProfile(): void
    {
        $emp = AttendanceService::employeeForUser();
        $d = Validator::validate(Request::all(), ['personal_email' => 'nullable|email|len:190', 'alt_mobile' => 'nullable|mobile', 'current_address' => 'nullable|len:500', 'city' => 'nullable|len:80', 'pincode' => 'nullable|pincode',
            'marital_status' => 'nullable|in:single,married,other', 'blood_group' => 'nullable|len:5', 'emergency_contact_name' => 'nullable|len:120', 'emergency_contact_relation' => 'nullable|len:60', 'emergency_contact_phone' => 'nullable|phone']);
        DB::update('employees', $d, 'id = ?', [$emp['id']]);
        Audit::log('self_update', 'employees', (int) $emp['id'], $emp, $d);
        Response::success('Profile updated.', '/me');
    }

    public function documents(): void
    {
        $emp = AttendanceService::employeeForUser();
        $docs = DB::all('SELECT d.*, t.name AS type_name FROM employee_documents d JOIN document_types t ON t.id = d.document_type_id WHERE d.employee_id = ? AND d.deleted_at IS NULL ORDER BY d.id DESC', [$emp['id']]);
        $letters = DB::all('SELECT * FROM generated_letters WHERE employee_id = ? ORDER BY id DESC', [$emp['id']]);
        $body = data_table($docs, [
            'type' => ['Document', fn($d) => e($d['type_name']) . ' <span class="text-xs text-ink-500">v' . (int) $d['version'] . '</span>'],
            'status' => ['Status', fn($d) => badge($d['status']) . ($d['remarks'] ? '<div class="text-xs text-ink-500">' . e($d['remarks']) . '</div>' : '')],
            'up' => ['Uploaded', fn($d) => e(fmt_date($d['created_at']))],
            'v' => ['', fn($d) => '<a class="btn-ghost btn-sm" target="_blank" rel="noopener" href="' . e(url('/employee-documents/' . $d['id'] . '/view')) . '">View</a>'],
        ], null, 'mydocs', empty_state('No documents yet', 'Upload documents requested by HR.', 'folder'));
        if ($letters) $body .= '<div class="border-t border-ink-100 p-4 text-sm dark:border-ink-800"><div class="mb-2 font-semibold">Letters issued to you</div>' . implode('', array_map(fn($l) => '<a class="link mr-4" href="' . e(url('/letters/' . $l['id'] . '/download')) . '">' . e(humanize($l['type'])) . ' · ' . e(fmt_date($l['created_at'])) . '</a>', $letters)) . '</div>';
        $this->list('My documents', $body, ['actions' => btn_link('Upload document', '/employees/' . $emp['id'] . '/documents/upload', 'upload', 'btn-primary', ['data-slideover' => '', 'data-title' => 'Upload document']), 'crumbs' => ['My workspace' => '/me', 'Documents' => null]]);
    }
}
