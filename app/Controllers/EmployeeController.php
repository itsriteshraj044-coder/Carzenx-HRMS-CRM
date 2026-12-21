<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Files;
use App\Core\HttpException;
use App\Core\Notifier;
use App\Core\Numbering;
use App\Core\Request;
use App\Core\Response;
use App\Core\Scope;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Resources\Resource;
use App\Services\Exporter;
use App\Services\Recent;

final class EmployeeController extends Controller
{
    public const SCOPE = ['branch' => 'branch_id', 'employee' => 'id'];
    public const STATUSES = ['onboarding' => 'Onboarding', 'probation' => 'Probation', 'active' => 'Active', 'notice' => 'Notice period', 'resigned' => 'Resigned', 'terminated' => 'Terminated', 'exited' => 'Exited', 'inactive' => 'Inactive'];

    private function fields(?array $e = null): array
    {
        $sens = Auth::can('employees.sensitive');
        $f = [
            'first_name' => ['label' => 'First name', 'required' => true],
            'last_name' => ['label' => 'Last name'],
            'gender' => ['label' => 'Gender', 'type' => 'select', 'options' => ['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'undisclosed' => 'Prefer not to say']],
            'dob' => ['label' => 'Date of birth', 'type' => 'date'],
            'mobile' => ['label' => 'Mobile', 'type' => 'mobile', 'required' => true],
            'alt_mobile' => ['label' => 'Alternate mobile', 'type' => 'mobile'],
            'work_email' => ['label' => 'Work email', 'type' => 'email'],
            'personal_email' => ['label' => 'Personal email', 'type' => 'email'],
            'marital_status' => ['label' => 'Marital status', 'type' => 'select', 'options' => ['single' => 'Single', 'married' => 'Married', 'other' => 'Other']],
            'blood_group' => ['label' => 'Blood group', 'type' => 'select', 'options' => array_combine($bg = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], $bg)],
            'current_address' => ['label' => 'Current address', 'type' => 'textarea', 'section' => 'Address'],
            'permanent_address' => ['label' => 'Permanent address', 'type' => 'textarea'],
            'city' => ['label' => 'City'],
            'state' => ['label' => 'State', 'type' => 'select', 'options' => Resource::states()],
            'pincode' => ['label' => 'PIN code'],
            'emergency_contact_name' => ['label' => 'Emergency contact', 'section' => 'Emergency contact'],
            'emergency_contact_relation' => ['label' => 'Relation'],
            'emergency_contact_phone' => ['label' => 'Emergency phone', 'type' => 'phone'],
            'joining_date' => ['label' => 'Joining date', 'type' => 'date', 'required' => true, 'section' => 'Employment'],
            'branch_id' => ['label' => 'Branch', 'type' => 'select', 'required' => true],
            'department_id' => ['label' => 'Department', 'type' => 'select'],
            'designation_id' => ['label' => 'Designation', 'type' => 'select'],
            'reporting_manager_id' => ['label' => 'Reporting manager', 'type' => 'select'],
            'shift_id' => ['label' => 'Shift', 'type' => 'select'],
            'employment_type' => ['label' => 'Employment type', 'type' => 'select', 'required' => true, 'options' => ['full_time' => 'Full time', 'part_time' => 'Part time', 'contract' => 'Contract', 'intern' => 'Intern', 'consultant' => 'Consultant'], 'default' => 'full_time'],
            'work_mode' => ['label' => 'Work mode', 'type' => 'select', 'required' => true, 'options' => ['office' => 'Office', 'field' => 'Field', 'remote' => 'Remote', 'hybrid' => 'Hybrid'], 'default' => 'office'],
            'probation_months' => ['label' => 'Probation (months)', 'type' => 'int'],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => self::STATUSES, 'default' => 'onboarding'],
            'pt_state' => ['label' => 'Professional tax state', 'type' => 'select', 'options' => Resource::states(), 'help' => 'Blank = branch state'],
            'uan' => ['label' => 'UAN (PF)', 'section' => 'Statutory & bank'],
            'esi_number' => ['label' => 'ESI number'],
            'bank_name' => ['label' => 'Bank name'],
            'bank_ifsc' => ['label' => 'IFSC'],
        ];
        if ($sens) {
            $f['pan'] = ['label' => 'PAN', 'type' => 'secret'];
            $f['bank_account'] = ['label' => 'Bank account number', 'type' => 'secret'];
        }
        $f['photo'] = ['label' => 'Photograph', 'type' => 'file', 'accept' => '.jpg,.jpeg,.png,.webp'];
        return $f;
    }

    private function options(): array
    {
        return [
            'branch_id' => Scope::allowedBranches(),
            'department_id' => DB::pairs('SELECT id, name FROM departments WHERE deleted_at IS NULL AND is_active = 1 ORDER BY name'),
            'designation_id' => DB::pairs('SELECT id, name FROM designations WHERE deleted_at IS NULL AND is_active = 1 ORDER BY name'),
            'reporting_manager_id' => DB::pairs("SELECT id, CONCAT(first_name, ' ', COALESCE(last_name,''), ' · ', employee_code) FROM employees WHERE deleted_at IS NULL AND status NOT IN ('exited','terminated','resigned') ORDER BY first_name"),
            'shift_id' => DB::pairs('SELECT id, CONCAT(name, " (", TIME_FORMAT(start_time, "%H:%i"), "–", TIME_FORMAT(end_time, "%H:%i"), ")") FROM shifts WHERE is_active = 1 ORDER BY start_time'),
        ];
    }

    private function find(int $id): array
    {
        [$w, $p] = Scope::where('e', self::SCOPE);
        $e = DB::one("SELECT e.*, d.name AS designation, dp.name AS department, b.name AS branch, s.name AS shift_name,
                CONCAT(m.first_name, ' ', COALESCE(m.last_name, '')) AS manager_name, u.email AS login_email, u.status AS login_status
            FROM employees e LEFT JOIN designations d ON d.id = e.designation_id LEFT JOIN departments dp ON dp.id = e.department_id
            LEFT JOIN branches b ON b.id = e.branch_id LEFT JOIN shifts s ON s.id = e.shift_id LEFT JOIN employees m ON m.id = e.reporting_manager_id
            LEFT JOIN users u ON u.id = e.user_id WHERE e.id = ? AND e.deleted_at IS NULL AND {$w}", [$id, ...$p]);
        if (!$e) throw new HttpException(404);
        return $e;
    }

    private function query(): array
    {
        [$w, $p] = Scope::where('e', self::SCOPE);
        $where = ['e.deleted_at IS NULL', $w];
        if (($q = Request::str('q')) !== '') {
            $where[] = "(e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_code LIKE ? OR e.mobile LIKE ? OR e.work_email LIKE ?)";
            array_push($p, ...array_fill(0, 5, $this->like($q)));
        }
        foreach (['branch_id', 'department_id', 'designation_id', 'status', 'employment_type'] as $c) {
            if (Request::str($c) !== '') { $where[] = "e.{$c} = ?"; $p[] = Request::str($c); }
        }
        if (Request::str('status') === '') $where[] = "e.status NOT IN ('exited','terminated')";
        return ['FROM employees e LEFT JOIN designations d ON d.id = e.designation_id LEFT JOIN departments dp ON dp.id = e.department_id LEFT JOIN branches b ON b.id = e.branch_id WHERE ' . implode(' AND ', $where), $p];
    }

    public function index(): void
    {
        [$from, $p] = $this->query();
        [$rows, $total, $page, $per] = $this->paginate("SELECT e.*, d.name AS designation, dp.name AS department, b.name AS branch", $from, $p, 'e.first_name ASC');
        $o = $this->options();
        $filters = $this->search('Name, code, mobile, email') . $this->select('branch_id', $o['branch_id'], 'All branches') . $this->select('department_id', $o['department_id'], 'All departments') . $this->select('status', self::STATUSES, 'Current employees');
        $actions = btn_link('Org chart', '/employees/org-chart', 'network') . (can('employees.export') ? export_menu('/employees/export') : '') . (can('employees.create') ? btn_link('Add employee', '/employees/create', 'user-plus', 'btn-primary') : '');
        $body = data_table($rows, [
            'name' => ['Employee', fn($r) => '<div class="flex items-center gap-3">' . avatar($r['first_name'] . ' ' . $r['last_name']) . '<div><div class="font-semibold text-ink-900 dark:text-white">' . e(trim($r['first_name'] . ' ' . $r['last_name'])) . '</div><div class="text-xs text-ink-500">' . e($r['employee_code']) . '</div></div></div>'],
            'designation' => ['Designation', fn($r) => e($r['designation'] ?? '—') . '<div class="text-xs text-ink-500">' . e($r['department'] ?? '') . '</div>'],
            'branch' => ['Branch', fn($r) => e($r['branch'] ?? '—')],
            'mobile' => ['Mobile', fn($r) => '<a class="link" href="' . e(tel_link($r['mobile'])) . '">' . e($r['mobile']) . '</a>'],
            'joining' => ['Joined', fn($r) => e(fmt_date($r['joining_date']))],
            'status' => ['Status', fn($r) => badge($r['status'], self::STATUSES[$r['status']] ?? null)],
        ], fn($r) => '/employees/' . $r['id'], 'tbl-emp', empty_state('No employees found', 'Add employees or adjust filters.', 'users', can('employees.create') ? btn_link('Add employee', '/employees/create', 'user-plus', 'btn-primary') : '')) . ($rows ? pagination($total, $page, $per) : '');
        $this->list('Employees', $body, ['subtitle' => number_format($total) . ' employees', 'actions' => $actions, 'filters' => $filters, 'crumbs' => ['Employees' => null]]);
    }

    public function export(): void
    {
        [$from, $p] = $this->query();
        $rows = [];
        foreach (DB::query("SELECT e.*, d.name AS designation, dp.name AS department, b.name AS branch {$from} ORDER BY e.employee_code LIMIT 20000", $p) as $r) {
            $rows[] = [$r['employee_code'], trim($r['first_name'] . ' ' . $r['last_name']), $r['mobile'], $r['work_email'], $r['branch'], $r['department'], $r['designation'], $r['employment_type'], $r['joining_date'], $r['status']];
        }
        Audit::log('export', 'employees', null, null, ['rows' => count($rows)]);
        Exporter::send(Request::str('format', 'csv'), 'Employees', ['Code', 'Name', 'Mobile', 'Work email', 'Branch', 'Department', 'Designation', 'Type', 'Joined', 'Status'], $rows);
    }

    public function create(): void
    {
        $values = [];
        if ($cid = Request::int('candidate_id')) {
            $c = DB::one('SELECT c.*, j.branch_id, j.department_id, j.designation_id, j.employment_type FROM candidates c LEFT JOIN recruitment_jobs j ON j.id = c.job_id WHERE c.id = ?', [$cid]);
            if ($c) {
                $parts = explode(' ', $c['name'], 2);
                $values = ['first_name' => $parts[0], 'last_name' => $parts[1] ?? '', 'mobile' => $c['mobile'], 'personal_email' => $c['email'], 'city' => $c['city'], 'joining_date' => $c['expected_joining_date'],
                    'branch_id' => $c['branch_id'], 'department_id' => $c['department_id'], 'designation_id' => $c['designation_id'], 'employment_type' => $c['employment_type'] ?? 'full_time'];
            }
        }
        $this->form('Add employee', '/employees', $this->fields(), $values, ['optionsMap' => $this->options(), 'submit' => 'Create employee', 'back' => '/employees', 'crumbs' => ['Employees' => '/employees', 'New' => null],
            'hidden' => $cid ? ['candidate_id' => $cid] : [], 'subtitle' => 'An employee ID is generated automatically.']);
    }

    private function validated(?array $existing): array
    {
        $rules = [
            'first_name' => 'required|len:80', 'last_name' => 'nullable|len:80', 'gender' => 'nullable|in:male,female,other,undisclosed', 'dob' => 'nullable|date',
            'mobile' => 'required|mobile', 'alt_mobile' => 'nullable|mobile', 'work_email' => 'nullable|email|len:190', 'personal_email' => 'nullable|email|len:190',
            'marital_status' => 'nullable|in:single,married,other', 'blood_group' => 'nullable|len:5', 'current_address' => 'nullable|len:500', 'permanent_address' => 'nullable|len:500',
            'city' => 'nullable|len:80', 'state' => 'nullable|len:80', 'pincode' => 'nullable|pincode', 'emergency_contact_name' => 'nullable|len:120', 'emergency_contact_relation' => 'nullable|len:60',
            'emergency_contact_phone' => 'nullable|phone', 'joining_date' => 'required|date', 'branch_id' => 'required|int', 'department_id' => 'nullable|int|exists:departments',
            'designation_id' => 'nullable|int|exists:designations', 'reporting_manager_id' => 'nullable|int|exists:employees', 'shift_id' => 'nullable|int|exists:shifts',
            'employment_type' => 'required|in:full_time,part_time,contract,intern,consultant', 'work_mode' => 'required|in:office,field,remote,hybrid', 'probation_months' => 'nullable|int|min:0|max:24',
            'status' => 'required|in:' . implode(',', array_keys(self::STATUSES)), 'pt_state' => 'nullable|len:60', 'uan' => 'nullable|len:20', 'esi_number' => 'nullable|len:20', 'bank_name' => 'nullable|len:120', 'bank_ifsc' => 'nullable|ifsc',
        ];
        if (Auth::can('employees.sensitive')) { $rules['pan'] = 'nullable|pan'; $rules['bank_account'] = 'nullable|bank_account'; }
        $d = Validator::validate(Request::all(), $rules);
        if (!array_key_exists((int) $d['branch_id'], Scope::allowedBranches())) throw ValidationException::one('branch_id', 'You cannot assign employees to this branch.');
        if ($existing && (int) $d['reporting_manager_id'] === (int) $existing['id']) throw ValidationException::one('reporting_manager_id', 'An employee cannot report to themselves.');
        if ($existing && $d['reporting_manager_id'] && in_array((int) $d['reporting_manager_id'], $this->descendants((int) $existing['id']), true)) throw ValidationException::one('reporting_manager_id', 'This would create a circular reporting line.');
        $dup = DB::value('SELECT employee_code FROM employees WHERE mobile = ? AND deleted_at IS NULL AND id <> ?', [$d['mobile'], $existing['id'] ?? 0]);
        if ($dup) throw ValidationException::one('mobile', "Employee {$dup} already uses this mobile number.");
        foreach (['pan', 'bank_account'] as $s) {
            if (!empty($d[$s])) { $d[$s . '_enc'] = Crypto::encrypt($d[$s]); $d[$s . '_last4'] = substr($d[$s], -4); }
            unset($d[$s]);
        }
        if ($d['probation_months'] && empty($existing['probation_end_date'])) $d['probation_end_date'] = date('Y-m-d', strtotime($d['joining_date'] . ' +' . (int) $d['probation_months'] . ' months'));
        return $d;
    }

    private function descendants(int $id): array
    {
        $out = [];
        $queue = [$id];
        while ($queue) {
            $cur = array_shift($queue);
            foreach (DB::column('SELECT id FROM employees WHERE reporting_manager_id = ? AND deleted_at IS NULL', [$cur]) as $c) {
                if (!in_array((int) $c, $out, true)) { $out[] = (int) $c; $queue[] = (int) $c; }
            }
        }
        return $out;
    }

    public function store(): void
    {
        $d = $this->validated(null);
        $id = DB::transaction(function () use ($d) {
            $d['employee_code'] = Numbering::next('employee');
            $d['created_by'] = Auth::id();
            $id = DB::insert('employees', $d);
            if ($f = Request::file('photo')) DB::update('employees', ['photo_file_id' => Files::store($f, 'employee-photos', Files::IMAGE_EXT, 4)], 'id = ?', [$id]);
            $this->event($id, 'joined', 'Joined as ' . (DB::value('SELECT name FROM designations WHERE id = ?', [$d['designation_id']]) ?: 'employee'), null, $d['joining_date']);
            foreach (DB::column('SELECT id FROM onboarding_items WHERE is_active = 1') as $item) DB::query('INSERT IGNORE INTO employee_onboarding (employee_id, item_id) VALUES (?, ?)', [$id, $item]);
            if ($cid = Request::int('candidate_id')) {
                DB::query("UPDATE candidates SET employee_id = ?, stage = 'hired' WHERE id = ? AND employee_id IS NULL", [$id, $cid]);
                foreach (DB::all('SELECT * FROM generated_letters WHERE candidate_id = ?', [$cid]) as $l) DB::update('generated_letters', ['employee_id' => $id], 'id = ?', [$l['id']]);
            }
            Audit::log('create', 'employees', $id, null, $d);
            return $id;
        });
        Response::success('Employee created.', '/employees/' . $id);
    }

    public function show(int $id): void
    {
        $self = Auth::employeeId() === $id;
        if (!$self && !Auth::can('employees.view')) throw new HttpException(403);
        $e = $self ? $this->findSelf($id) : $this->find($id);
        Recent::touch('employees', $id, 'Employee: ' . trim($e['first_name'] . ' ' . $e['last_name']), '/employees/' . $id);
        $reveal = Auth::can('employees.sensitive') && Request::int('reveal') === 1;
        if ($reveal) Audit::log('view_sensitive', 'employees', $id, null, null, 'PAN / bank details revealed');
        View::show('employees/show', [
            'title' => trim($e['first_name'] . ' ' . $e['last_name']), 'e' => $e, 'reveal' => $reveal, 'self' => $self,
            'events' => DB::all('SELECT ev.*, u.name AS by_name FROM employee_events ev LEFT JOIN users u ON u.id = ev.created_by WHERE ev.employee_id = ? ORDER BY COALESCE(ev.effective_date, DATE(ev.created_at)) DESC, ev.id DESC LIMIT 100', [$id]),
            'docs' => DB::all('SELECT d.*, t.name AS type_name, t.is_sensitive FROM employee_documents d JOIN document_types t ON t.id = d.document_type_id WHERE d.employee_id = ? AND d.deleted_at IS NULL ORDER BY d.id DESC', [$id]),
            'onboarding' => DB::all('SELECT eo.*, oi.title, oi.category FROM employee_onboarding eo JOIN onboarding_items oi ON oi.id = eo.item_id WHERE eo.employee_id = ? ORDER BY oi.sort_order', [$id]),
            'quals' => DB::all('SELECT * FROM employee_qualifications WHERE employee_id = ? ORDER BY passing_year DESC', [$id]),
            'exp' => DB::all('SELECT * FROM employee_experience WHERE employee_id = ? ORDER BY from_date DESC', [$id]),
            'salary' => (Auth::can('payroll.salary') || Auth::can('payroll.view') || $self) ? DB::all('SELECT * FROM employee_salary_structures WHERE employee_id = ? ORDER BY effective_from DESC', [$id]) : null,
            'letters' => DB::all('SELECT * FROM generated_letters WHERE employee_id = ? ORDER BY id DESC', [$id]),
            'attendance' => DB::one("SELECT SUM(status IN ('present','on_duty')) AS present, SUM(status = 'half_day') AS half, SUM(is_late) AS late, SUM(status = 'leave') AS leaves FROM attendance WHERE employee_id = ? AND date >= ?", [$id, date('Y-m-01')]),
            'docTypes' => DB::pairs("SELECT id, name FROM document_types WHERE is_active = 1 AND applies_to IN ('employee','any') ORDER BY sort_order"),
            'roles' => DB::pairs("SELECT id, name FROM roles WHERE portal = 'staff' AND slug <> 'super_admin' AND id IN (" . DB::in(Auth::grantableRoleIds() ?: [0]) . ') ORDER BY name', Auth::grantableRoleIds() ?: [0]),
            'linkableUsers' => $e['user_id'] ? [] : self::linkableUsers(),
            'designations' => DB::pairs('SELECT id, name FROM designations WHERE deleted_at IS NULL ORDER BY name'),
            'branches' => Scope::allowedBranches(),
            'crumbs' => ['Employees' => '/employees', trim($e['first_name'] . ' ' . $e['last_name']) => null],
        ]);
    }

    private function findSelf(int $id): array
    {
        return DB::one("SELECT e.*, d.name AS designation, dp.name AS department, b.name AS branch, s.name AS shift_name, CONCAT(m.first_name, ' ', COALESCE(m.last_name, '')) AS manager_name, u.email AS login_email, u.status AS login_status
            FROM employees e LEFT JOIN designations d ON d.id = e.designation_id LEFT JOIN departments dp ON dp.id = e.department_id LEFT JOIN branches b ON b.id = e.branch_id
            LEFT JOIN shifts s ON s.id = e.shift_id LEFT JOIN employees m ON m.id = e.reporting_manager_id LEFT JOIN users u ON u.id = e.user_id WHERE e.id = ?", [$id]) ?? throw new HttpException(404);
    }

    public function edit(int $id): void
    {
        $e = $this->find($id);
        $e['pan'] = $e['pan_last4'];
        $e['bank_account'] = $e['bank_account_last4'];
        $this->form('Edit employee', '/employees/' . $id, $this->fields($e), $e, ['optionsMap' => $this->options(), 'submit' => 'Save changes', 'back' => '/employees/' . $id, 'crumbs' => ['Employees' => '/employees', trim($e['first_name'] . ' ' . $e['last_name']) => '/employees/' . $id, 'Edit' => null]]);
    }

    public function update(int $id): void
    {
        $e = $this->find($id);
        $d = $this->validated($e);
        DB::transaction(function () use ($e, $d, $id) {
            DB::update('employees', $d, 'id = ?', [$id]);
            if ($f = Request::file('photo')) DB::update('employees', ['photo_file_id' => Files::store($f, 'employee-photos', Files::IMAGE_EXT, 4)], 'id = ?', [$id]);
            if ($e['status'] !== $d['status']) $this->event($id, 'status_change', 'Status changed', null, date('Y-m-d'), self::STATUSES[$e['status']], self::STATUSES[$d['status']]);
            if ((int) $e['branch_id'] !== (int) $d['branch_id']) $this->event($id, 'transferred', 'Branch transfer', null, date('Y-m-d'), $e['branch'], DB::value('SELECT name FROM branches WHERE id = ?', [$d['branch_id']]));
            if ((int) $e['designation_id'] !== (int) $d['designation_id'] && $d['designation_id']) $this->event($id, 'role_change', 'Designation updated', null, date('Y-m-d'), $e['designation'], DB::value('SELECT name FROM designations WHERE id = ?', [$d['designation_id']]));
            if ($e['user_id']) DB::update('users', ['name' => trim($d['first_name'] . ' ' . $d['last_name']), 'mobile' => $d['mobile'], 'branch_id' => $d['branch_id']], 'id = ?', [$e['user_id']]);
            Audit::log('update', 'employees', $id, $e, $d);
        });
        Response::success('Employee updated.', '/employees/' . $id);
    }

    public function destroy(int $id): void
    {
        $e = $this->find($id);
        if (DB::value('SELECT COUNT(*) FROM payroll WHERE employee_id = ?', [$id])) throw ValidationException::one('_', 'This employee has payroll history. Mark them as exited instead of deleting.');
        DB::transaction(function () use ($e, $id) {
            DB::update('employees', ['deleted_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
            if ($e['user_id']) DB::update('users', ['status' => 'suspended'], 'id = ?', [$e['user_id']]);
            Audit::log('delete', 'employees', $id, $e, null);
        });
        Response::success('Employee removed.', '/employees');
    }

    public function event(int $empId, string $type, string $title, ?string $details = null, ?string $date = null, ?string $from = null, ?string $to = null): void
    {
        DB::insert('employee_events', ['employee_id' => $empId, 'event_type' => $type, 'title' => mb_substr($title, 0, 190), 'details' => $details, 'from_value' => $from, 'to_value' => $to, 'effective_date' => $date, 'created_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
    }

    /** confirm | extend_probation | promote | transfer | resign | terminate | exit | note */
    public function lifecycle(int $id): void
    {
        $e = $this->find($id);
        $action = Request::str('action');
        $date = Request::str('effective_date', date('Y-m-d'));
        if (!strtotime($date)) throw ValidationException::one('effective_date', 'Enter a valid date.');
        $notes = mb_substr(Request::str('notes'), 0, 1000) ?: null;
        DB::transaction(function () use ($e, $id, $action, $date, $notes) {
            switch ($action) {
                case 'confirm':
                    if (!in_array($e['status'], ['onboarding', 'probation'], true)) throw ValidationException::one('action', 'Only employees on probation/onboarding can be confirmed.');
                    DB::update('employees', ['status' => 'active', 'confirmation_date' => $date], 'id = ?', [$id]);
                    $this->event($id, 'confirmed', 'Employment confirmed', $notes, $date);
                    break;
                case 'start_probation':
                    DB::update('employees', ['status' => 'probation'], 'id = ?', [$id]);
                    $this->event($id, 'onboarding', 'Onboarding completed — probation started', $notes, $date);
                    break;
                case 'extend_probation':
                    $months = max(1, min(12, Request::int('months', 1)));
                    $new = date('Y-m-d', strtotime(($e['probation_end_date'] ?: $date) . " +{$months} months"));
                    DB::update('employees', ['probation_end_date' => $new, 'status' => 'probation'], 'id = ?', [$id]);
                    $this->event($id, 'probation_extended', "Probation extended by {$months} month(s)", $notes, $date, $e['probation_end_date'], $new);
                    break;
                case 'promote':
                    $des = Request::int('designation_id');
                    if (!DB::value('SELECT id FROM designations WHERE id = ?', [$des])) throw ValidationException::one('designation_id', 'Select the new designation.');
                    DB::update('employees', ['designation_id' => $des], 'id = ?', [$id]);
                    $this->event($id, 'promoted', 'Promoted', $notes, $date, $e['designation'], DB::value('SELECT name FROM designations WHERE id = ?', [$des]));
                    break;
                case 'transfer':
                    $b = Request::int('branch_id');
                    if (!array_key_exists($b, Scope::allowedBranches())) throw ValidationException::one('branch_id', 'Select a branch you manage.');
                    DB::update('employees', ['branch_id' => $b], 'id = ?', [$id]);
                    if ($e['user_id']) DB::update('users', ['branch_id' => $b], 'id = ?', [$e['user_id']]);
                    $this->event($id, 'transferred', 'Transferred', $notes, $date, $e['branch'], DB::value('SELECT name FROM branches WHERE id = ?', [$b]));
                    break;
                case 'resign':
                case 'terminate':
                    $lwd = Request::str('last_working_day');
                    if (!strtotime($lwd)) throw ValidationException::one('last_working_day', 'Enter the last working day.');
                    DB::insert('employee_exits', ['employee_id' => $id, 'exit_type' => $action === 'resign' ? 'resignation' : 'termination', 'notice_date' => $date, 'last_working_day' => $lwd, 'reason' => $notes, 'status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => date('Y-m-d H:i:s'), 'created_by' => Auth::id()]);
                    DB::update('employees', ['status' => $action === 'resign' ? 'notice' : 'terminated', 'exit_date' => $lwd, 'exit_reason' => $notes], 'id = ?', [$id]);
                    $this->event($id, $action === 'resign' ? 'resigned' : 'terminated', $action === 'resign' ? 'Resignation accepted' : 'Employment terminated', $notes, $date, null, 'Last working day ' . fmt_date($lwd));
                    break;
                case 'exit':
                    DB::update('employees', ['status' => 'exited', 'exit_date' => $e['exit_date'] ?: $date], 'id = ?', [$id]);
                    DB::query("UPDATE employee_exits SET status = 'completed', clearance_notes = ? WHERE employee_id = ? AND status = 'approved'", [$notes, $id]);
                    if ($e['user_id']) { DB::update('users', ['status' => 'suspended'], 'id = ?', [$e['user_id']]); DB::query('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', [$e['user_id']]); }
                    $this->event($id, 'exited', 'Exit formalities completed — access revoked', $notes, $date);
                    break;
                case 'note':
                    if (!$notes) throw ValidationException::one('notes', 'Enter a note.');
                    $this->event($id, 'note', 'Note', $notes, $date);
                    break;
                default:
                    throw ValidationException::one('action', 'Unknown action.');
            }
            Audit::log('lifecycle_' . $action, 'employees', $id, null, ['date' => $date, 'notes' => $notes]);
        });
        Response::success('Employee record updated.', '/employees/' . $id);
    }

    /** Staff logins (incl. the Super Admin) that are not yet linked to any employee profile. */
    private static function linkableUsers(): array
    {
        return DB::pairs("SELECT u.id, CONCAT(u.name, ' (', u.email, ')') FROM users u LEFT JOIN employees e ON e.user_id = u.id
            WHERE e.id IS NULL AND u.deleted_at IS NULL AND u.dsa_partner_id IS NULL AND u.dealer_id IS NULL" . Auth::hideSuperSql('u.id') . " ORDER BY u.name");
    }

    /** Links an EXISTING login (e.g. the Super Admin created by the installer) to this employee profile. Roles are unchanged. */
    public function linkLogin(int $id): void
    {
        $e = $this->find($id);
        if ($e['user_id']) throw ValidationException::one('user_id', 'This employee already has a login.');
        $uid = Request::int('user_id');
        if (!isset(self::linkableUsers()[$uid])) throw ValidationException::one('user_id', 'Select a login that is not linked to another employee.');
        $user = DB::one('SELECT id, email FROM users WHERE id = ?', [$uid]);
        DB::transaction(function () use ($e, $user, $id) {
            DB::update('employees', ['user_id' => $user['id'], 'work_email' => $e['work_email'] ?: $user['email']], 'id = ?', [$id]);
            Audit::log('link_login', 'employees', $id, null, ['user_id' => $user['id'], 'email' => $user['email']]);
        });
        Response::success('Login linked. That user now has My Workspace (attendance, leave, payslips).', '/employees/' . $id);
    }

    public function createLogin(int $id): void
    {
        $e = $this->find($id);
        if ($e['user_id']) throw ValidationException::one('_', 'This employee already has a login.');
        $email = mb_strtolower(Request::str('email', (string) $e['work_email']));
        $role = Request::int('role_id');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw ValidationException::one('email', 'Enter a valid login email.');
        if (DB::value('SELECT COUNT(*) FROM users WHERE email = ?', [$email])) throw ValidationException::one('email', 'This email is already used by another login.');
        $roleRow = DB::one("SELECT * FROM roles WHERE id = ? AND portal = 'staff' AND slug <> 'super_admin'", [$role]);
        if (!$roleRow || !in_array((int) $roleRow['id'], Auth::grantableRoleIds(), true)) throw ValidationException::one('role_id', 'Select a role.');
        $temp = UserController::tempPassword();
        DB::transaction(function () use ($e, $email, $roleRow, $temp, $id) {
            $uid = DB::insert('users', ['name' => trim($e['first_name'] . ' ' . $e['last_name']), 'email' => $email, 'mobile' => $e['mobile'], 'password_hash' => password_hash($temp, PASSWORD_DEFAULT),
                'status' => 'active', 'must_change_password' => 1, 'branch_id' => $e['branch_id'], 'created_by' => Auth::id()]);
            DB::insert('user_roles', ['user_id' => $uid, 'role_id' => $roleRow['id']]);
            DB::update('employees', ['user_id' => $uid, 'work_email' => $e['work_email'] ?: $email], 'id = ?', [$id]);
            Audit::log('create_login', 'employees', $id, null, ['email' => $email, 'role' => $roleRow['slug']]);
        });
        $mailed = UserController::sendWelcome($email, trim($e['first_name'] . ' ' . $e['last_name']), $temp);
        Response::success($mailed ? 'Login created and credentials emailed.' : "Login created. Temporary password: {$temp} — share it securely; the user must change it at first sign-in.", '/employees/' . $id);
    }

    public function onboarding(int $id, int $itemId): void
    {
        $this->find($id);
        $status = Request::str('status');
        if (!in_array($status, ['pending', 'done', 'not_applicable'], true)) throw ValidationException::one('status', 'Invalid status.');
        DB::query('UPDATE employee_onboarding SET status = ?, completed_by = ?, completed_at = ? WHERE employee_id = ? AND item_id = ?', [$status, Auth::id(), $status === 'pending' ? null : date('Y-m-d H:i:s'), $id, $itemId]);
        Response::success('Checklist updated.', '/employees/' . $id . '#onboarding');
    }

    public function addQualification(int $id): void
    {
        $this->find($id);
        $d = Validator::validate(Request::all(), ['qualification' => 'required|len:120', 'institution' => 'nullable|len:190', 'passing_year' => 'nullable|int|min:1950|max:2100', 'grade' => 'nullable|len:30']);
        DB::insert('employee_qualifications', $d + ['employee_id' => $id]);
        Response::success('Qualification added.', '/employees/' . $id . '#profile');
    }

    public function addExperience(int $id): void
    {
        $this->find($id);
        $d = Validator::validate(Request::all(), ['company' => 'required|len:190', 'designation' => 'nullable|len:120', 'from_date' => 'nullable|date', 'to_date' => 'nullable|date|after_or_equal:from_date', 'remarks' => 'nullable|len:500']);
        DB::insert('employee_experience', $d + ['employee_id' => $id]);
        Response::success('Experience added.', '/employees/' . $id . '#profile');
    }

    private function canDocs(int $empId): bool
    {
        return Auth::employeeId() === $empId || Auth::can('employees.documents');
    }

    public function documentForm(int $id): void
    {
        if (!$this->canDocs($id)) throw new HttpException(403);
        if (Auth::employeeId() !== $id) $this->find($id);
        $this->form('Upload document', '/employees/' . $id . '/documents', [
            'document_type_id' => ['label' => 'Document type', 'type' => 'select', 'required' => true],
            'title' => ['label' => 'Title / number (optional)'],
            'expiry_date' => ['label' => 'Expiry date', 'type' => 'date'],
            'file' => ['label' => 'File (PDF / image, max ' . (int) \App\Core\Config::get('app.uploads.max_mb') . ' MB)', 'type' => 'file', 'required' => true, 'col' => 'full'],
        ], [], ['optionsMap' => ['document_type_id' => DB::pairs("SELECT id, name FROM document_types WHERE is_active = 1 AND applies_to IN ('employee','any') ORDER BY sort_order")], 'submit' => 'Upload']);
    }

    public function uploadDocument(int $id): void
    {
        if (!$this->canDocs($id)) throw new HttpException(403);
        if (Auth::employeeId() !== $id) $this->find($id);
        $d = Validator::validate(Request::all(), ['document_type_id' => 'required|int|exists:document_types', 'title' => 'nullable|len:190', 'expiry_date' => 'nullable|date']);
        $file = Request::file('file') ?? throw ValidationException::one('file', 'Choose a file to upload.');
        DB::transaction(function () use ($d, $file, $id) {
            $fid = Files::store($file, 'employee-docs');
            $ver = (int) DB::value('SELECT COALESCE(MAX(version), 0) + 1 FROM employee_documents WHERE employee_id = ? AND document_type_id = ?', [$id, $d['document_type_id']]);
            $docId = DB::insert('employee_documents', $d + ['employee_id' => $id, 'file_id' => $fid, 'version' => $ver, 'status' => 'pending', 'uploaded_by' => Auth::id()]);
            $this->event($id, 'document', 'Document uploaded: ' . DB::value('SELECT name FROM document_types WHERE id = ?', [$d['document_type_id']]) . " (v{$ver})", null, date('Y-m-d'));
            Audit::log('upload', 'employee_documents', $docId);
        });
        Response::success('Document uploaded and sent for verification.', Auth::employeeId() === $id && !Auth::can('employees.view') ? '/me/documents' : '/employees/' . $id . '#documents');
    }

    public function viewDocument(int $docId): void
    {
        $d = DB::one('SELECT d.*, t.is_sensitive FROM employee_documents d JOIN document_types t ON t.id = d.document_type_id WHERE d.id = ? AND d.deleted_at IS NULL', [$docId]) ?? throw new HttpException(404);
        $own = Auth::employeeId() === (int) $d['employee_id'];
        if (!$own) {
            if (!Auth::can('employees.documents')) throw new HttpException(403);
            $this->find((int) $d['employee_id']);
            if ((int) $d['is_sensitive'] && !Auth::can('documents.sensitive') && !Auth::can('employees.sensitive')) throw new HttpException(403, 'This is a sensitive document. You need sensitive-document access.');
        }
        Audit::log('document_access', 'employee_documents', $docId, null, null, $own ? 'self' : 'staff');
        \App\Core\Files::serve((int) $d['file_id'], Request::str('download') !== '1');
    }

    public function verifyDocument(int $docId): void
    {
        $d = DB::one('SELECT * FROM employee_documents WHERE id = ?', [$docId]) ?? throw new HttpException(404);
        $this->find((int) $d['employee_id']);
        $decision = Request::str('decision');
        if (!in_array($decision, ['verified', 'rejected'], true)) throw ValidationException::one('decision', 'Invalid decision.');
        $remarks = Request::str('remarks');
        if ($decision === 'rejected' && $remarks === '') throw ValidationException::one('remarks', 'Give a reason for rejection.');
        DB::update('employee_documents', ['status' => $decision, 'verified_by' => Auth::id(), 'verified_at' => date('Y-m-d H:i:s'), 'remarks' => $remarks ?: null], 'id = ?', [$docId]);
        Audit::log('document_' . $decision, 'employee_documents', $docId, null, ['remarks' => $remarks]);
        $uid = Notifier::userForEmployee((int) $d['employee_id']);
        if ($uid) Notifier::send($uid, 'documents_missing', 'Document ' . $decision, $remarks ?: 'Your document has been ' . $decision . '.', '/me/documents');
        Response::success('Document ' . $decision . '.', '/employees/' . $d['employee_id'] . '#documents');
    }

    public function photo(int $id): void
    {
        if ($id !== Auth::employeeId()) {
            if (!Auth::can('employees.view')) throw new HttpException(404);
            Scope::assert('employees', $id, self::SCOPE);
        }
        $fid = DB::value('SELECT photo_file_id FROM employees WHERE id = ? AND deleted_at IS NULL', [$id]);
        if (!$fid) throw new HttpException(404);
        Files::serve((int) $fid, true);
    }

    public function orgChart(): void
    {
        [$w, $p] = Scope::where('e', self::SCOPE);
        $rows = DB::all("SELECT e.id, e.first_name, e.last_name, e.employee_code, e.reporting_manager_id, d.name AS designation, b.name AS branch FROM employees e LEFT JOIN designations d ON d.id = e.designation_id LEFT JOIN branches b ON b.id = e.branch_id
            WHERE e.deleted_at IS NULL AND e.status NOT IN ('exited','terminated') AND {$w} ORDER BY e.first_name", $p);
        $ids = array_flip(array_column($rows, 'id'));
        $children = [];
        foreach ($rows as $r) $children[isset($ids[$r['reporting_manager_id']]) ? (int) $r['reporting_manager_id'] : 0][] = $r;
        View::show('employees/org-chart', ['title' => 'Organisation chart', 'children' => $children, 'crumbs' => ['Employees' => '/employees', 'Org chart' => null]]);
    }
}
