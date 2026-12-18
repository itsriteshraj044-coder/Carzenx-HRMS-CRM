<?php
declare(strict_types=1);

/*
 * Declarative resource definitions for master data and the simpler CRUD modules.
 * Workflow-heavy modules (employees, attendance, leave, payroll, leads, loans, documents,
 * follow-ups, tasks, commissions, payouts, expenses) have dedicated controllers.
 */

namespace App\Resources;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Scope;

const ACTIVE = ['is_active' => ['label' => 'Active', 'type' => 'bool', 'list' => true, 'filter' => true, 'default' => 1]];

/* ======================= Organization ======================= */

final class Branches extends Resource
{
    public string $slug = 'branches', $table = 'branches', $title = 'Branches', $singular = 'Branch', $icon = 'building', $perm = 'organization';
    public array $searchable = ['name', 'code', 'city'];
    public ?array $numbering = ['column' => 'code', 'type' => 'branch'];
    public string $defaultSort = 't.name ASC';
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'code' => ['label' => 'Branch code', 'list' => true, 'rules' => 'unique:branches,code,{id}', 'help' => 'Leave blank to auto-generate.', 'max' => 20],
            'name' => ['label' => 'Branch name', 'required' => true, 'list' => true],
            'type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => ['head_office' => 'Head office', 'regional_office' => 'Regional office', 'branch' => 'Branch'], 'list' => true, 'filter' => true, 'default' => 'branch'],
            'parent_id' => ['label' => 'Reports to (regional office)', 'type' => 'relation', 'relation' => ['branches', '{a}.name']],
            'city' => ['label' => 'City', 'list' => true],
            'state' => ['label' => 'State', 'type' => 'select', 'options' => self::states(), 'filter' => true],
            'pincode' => ['label' => 'PIN code', 'rules' => 'pincode'],
            'address' => ['label' => 'Address', 'type' => 'textarea', 'max' => 500],
            'phone' => ['label' => 'Phone', 'type' => 'phone'],
            'email' => ['label' => 'Email', 'type' => 'email'],
            'manager_employee_id' => ['label' => 'Branch manager', 'type' => 'relation', 'relation' => self::employeeRelation(), 'list' => true],
            'attendance_policy_id' => ['label' => 'Attendance policy', 'type' => 'relation', 'relation' => ['attendance_policies', '{a}.name', 'x.is_active = 1']],
            'latitude' => ['label' => 'Office latitude', 'type' => 'decimal', 'section' => 'Geofence (optional)', 'help' => 'Used only when geofenced attendance is enabled.'],
            'longitude' => ['label' => 'Office longitude', 'type' => 'decimal'],
            'geofence_radius_m' => ['label' => 'Geofence radius (metres)', 'type' => 'int'],
        ] + ACTIVE;
    }
    public function deleteBlocker(array $row): ?string
    {
        return DB::value('SELECT COUNT(*) FROM employees WHERE branch_id = ? AND deleted_at IS NULL', [$row['id']]) ? 'Employees are assigned to this branch. Transfer them or deactivate the branch instead.' : null;
    }
    public function tabs(array $row): array
    {
        return [
            ['title' => 'Employees', 'icon' => 'users', 'rows' => DB::all("SELECT e.id, e.employee_code, CONCAT(e.first_name,' ',COALESCE(e.last_name,'')) AS name, d.name AS designation, e.status FROM employees e LEFT JOIN designations d ON d.id = e.designation_id WHERE e.branch_id = ? AND e.deleted_at IS NULL ORDER BY e.first_name LIMIT 200", [$row['id']]),
                'columns' => ['employee_code' => 'Code', 'name' => 'Name', 'designation' => 'Designation', 'status' => 'Status'], 'render' => ['status' => fn($x) => badge($x['status'])], 'link' => fn($x) => '/employees/' . $x['id']],
            ['title' => 'Branch holidays', 'icon' => 'calendar', 'rows' => DB::all('SELECT id, name, date, type FROM holidays WHERE branch_id = ? ORDER BY date DESC LIMIT 50', [$row['id']]),
                'columns' => ['date' => 'Date', 'name' => 'Holiday', 'type' => 'Type'], 'render' => ['date' => fn($x) => e(fmt_date($x['date']))], 'link' => fn($x) => '/holidays/' . $x['id']],
        ];
    }
}

final class Departments extends Resource
{
    public string $slug = 'departments', $table = 'departments', $title = 'Departments', $singular = 'Department', $icon = 'layers', $perm = 'organization';
    public array $searchable = ['name', 'code'];
    public string $defaultSort = 't.name ASC';
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Department', 'required' => true, 'list' => true, 'rules' => 'unique:departments,name,{id}'],
            'code' => ['label' => 'Code', 'list' => true, 'max' => 20],
            'parent_id' => ['label' => 'Parent department', 'type' => 'relation', 'relation' => ['departments', '{a}.name'], 'list' => true],
            'head_employee_id' => ['label' => 'Department head', 'type' => 'relation', 'relation' => self::employeeRelation(), 'list' => true],
            'description' => ['label' => 'Description', 'type' => 'textarea', 'max' => 500],
        ] + ACTIVE;
    }
}

final class Designations extends Resource
{
    public string $slug = 'designations', $table = 'designations', $title = 'Designations', $singular = 'Designation', $icon = 'badge', $perm = 'organization';
    public array $searchable = ['name'];
    public string $defaultSort = 't.level ASC, t.name ASC';
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Designation', 'required' => true, 'list' => true],
            'department_id' => ['label' => 'Department', 'type' => 'relation', 'relation' => ['departments', '{a}.name', 'x.is_active = 1'], 'list' => true, 'filter' => true],
            'level' => ['label' => 'Hierarchy level', 'type' => 'int', 'list' => true, 'help' => '1 = most senior'],
            'description' => ['label' => 'Description', 'type' => 'textarea', 'max' => 500],
        ] + ACTIVE;
    }
}

final class Holidays extends Resource
{
    public string $slug = 'holidays', $table = 'holidays', $title = 'Holidays', $singular = 'Holiday', $icon = 'calendar-heart', $perm = 'attendance';
    public array $permMap = ['view' => 'attendance.view', 'create' => 'attendance.configure', 'edit' => 'attendance.configure', 'delete' => 'attendance.configure'];
    public bool $softDelete = false;
    public array $searchable = ['name'];
    public string $defaultSort = 't.date DESC';
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Holiday', 'required' => true, 'list' => true],
            'date' => ['label' => 'Date', 'type' => 'date', 'required' => true, 'list' => true, 'filter' => true],
            'type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => ['public' => 'Public', 'optional' => 'Optional', 'company' => 'Company'], 'list' => true, 'default' => 'public'],
            'branch_id' => ['label' => 'Branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'list' => true, 'filter' => true, 'help' => 'Leave empty to apply to all branches.'],
        ];
    }
    public function display(string $name, array $row): string
    {
        if ($name === 'branch_id' && !$row['branch_id']) return '<span class="text-muted">All branches</span>';
        return parent::display($name, $row);
    }
}

final class AttendancePolicies extends Resource
{
    public string $slug = 'attendance-policies', $table = 'attendance_policies', $title = 'Attendance Policies', $singular = 'Attendance policy', $icon = 'shield-check', $perm = 'attendance';
    public array $permMap = ['view' => 'attendance.configure', 'create' => 'attendance.configure', 'edit' => 'attendance.configure', 'delete' => 'attendance.configure'];
    public bool $softDelete = false;
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Policy name', 'required' => true, 'list' => true],
            'allow_self_checkin' => ['label' => 'Employees can self check-in', 'type' => 'bool', 'default' => 1, 'list' => true],
            'allow_wfh' => ['label' => 'Allow work-from-home check-in', 'type' => 'bool', 'list' => true],
            'allow_field' => ['label' => 'Allow field check-in', 'type' => 'bool', 'default' => 1],
            'require_gps' => ['label' => 'Require GPS location at check-in/out', 'type' => 'bool', 'list' => true, 'help' => 'Location is captured only at the moment of check-in/out; there is no continuous tracking.'],
            'geofence_enabled' => ['label' => 'Enforce office geofence (office mode)', 'type' => 'bool', 'list' => true],
            'geofence_radius_m' => ['label' => 'Default geofence radius (m)', 'type' => 'int'],
            'late_grace_minutes' => ['label' => 'Extra late grace (minutes)', 'type' => 'int', 'default' => 0, 'help' => 'Added to the shift grace period.'],
            'half_day_late_minutes' => ['label' => 'Late beyond (minutes) = half day', 'type' => 'int'],
            'early_leave_grace_minutes' => ['label' => 'Early-leave grace (minutes)', 'type' => 'int', 'default' => 0],
            'min_minutes_full_day' => ['label' => 'Min worked minutes for full day', 'type' => 'int', 'help' => 'Blank = use shift setting.'],
            'min_minutes_half_day' => ['label' => 'Min worked minutes for half day', 'type' => 'int', 'help' => 'Blank = use shift setting.'],
            'overtime_enabled' => ['label' => 'Track overtime', 'type' => 'bool'],
            'is_default' => ['label' => 'Default policy', 'type' => 'bool', 'list' => true],
        ] + ACTIVE;
    }
    public function afterSave(int $id, array $data, ?array $existing): void
    {
        if (!empty($data['is_default'])) DB::query('UPDATE attendance_policies SET is_default = 0 WHERE id <> ?', [$id]);
    }
}

final class Shifts extends Resource
{
    public string $slug = 'shifts', $table = 'shifts', $title = 'Shifts', $singular = 'Shift', $icon = 'clock', $perm = 'shifts';
    public bool $softDelete = false;
    public string $defaultSort = 't.start_time ASC';
    public ?string $createdByColumn = null;
    public string $description = 'Shift timings drive late marks, half days, overtime and payroll attendance.';
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Shift name', 'required' => true, 'list' => true],
            'code' => ['label' => 'Code', 'required' => true, 'list' => true, 'rules' => 'unique:shifts,code,{id}', 'max' => 20],
            'type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => ['general' => 'General', 'morning' => 'Morning', 'evening' => 'Evening', 'night' => 'Night', 'flexible' => 'Flexible', 'custom' => 'Custom'], 'list' => true],
            'start_time' => ['label' => 'Start time', 'type' => 'time', 'required' => true, 'list' => true],
            'end_time' => ['label' => 'End time', 'type' => 'time', 'required' => true, 'list' => true],
            'grace_minutes' => ['label' => 'Grace period (minutes)', 'type' => 'int', 'required' => true, 'default' => 0],
            'break_minutes' => ['label' => 'Break (minutes)', 'type' => 'int', 'required' => true, 'default' => 0],
            'full_day_minutes' => ['label' => 'Minimum minutes — full day', 'type' => 'int', 'required' => true, 'default' => 480],
            'half_day_minutes' => ['label' => 'Minimum minutes — half day', 'type' => 'int', 'required' => true, 'default' => 240],
            'overtime_after_minutes' => ['label' => 'Overtime after (worked minutes)', 'type' => 'int', 'help' => 'Blank = no overtime for this shift.'],
            'weekly_offs' => ['label' => 'Weekly offs', 'required' => true, 'default' => '0', 'help' => 'Comma-separated weekday numbers: 0=Sun, 1=Mon … 6=Sat. Example: 0 or 0,6', 'rules' => 'max:20', 'list' => true],
            'is_flexible' => ['label' => 'Flexible hours (no late marks)', 'type' => 'bool'],
            'is_default' => ['label' => 'Default shift', 'type' => 'bool', 'list' => true],
        ] + ACTIVE;
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        if (!preg_match('/^[0-6](,[0-6])*$/', (string) $data['weekly_offs'])) throw \App\Core\ValidationException::one('weekly_offs', 'Use weekday numbers 0-6 separated by commas.');
        return $data;
    }
    public function afterSave(int $id, array $data, ?array $existing): void
    {
        if (!empty($data['is_default'])) DB::query('UPDATE shifts SET is_default = 0 WHERE id <> ?', [$id]);
    }
    public function display(string $name, array $row): string
    {
        if ($name === 'weekly_offs') {
            $d = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            return e(implode(', ', array_map(fn($x) => $d[(int) $x] ?? $x, explode(',', (string) $row['weekly_offs']))));
        }
        return parent::display($name, $row);
    }
    public function tabs(array $row): array
    {
        return [['title' => 'Employees on this shift', 'icon' => 'users', 'rows' => DB::all("SELECT id, employee_code, CONCAT(first_name,' ',COALESCE(last_name,'')) AS name FROM employees WHERE shift_id = ? AND deleted_at IS NULL LIMIT 200", [$row['id']]),
            'columns' => ['employee_code' => 'Code', 'name' => 'Name'], 'link' => fn($x) => '/employees/' . $x['id']]];
    }
}

final class LeaveTypes extends Resource
{
    public string $slug = 'leave-types', $table = 'leave_types', $title = 'Leave Types', $singular = 'Leave type', $icon = 'plane', $perm = 'leave';
    public array $permMap = ['view' => 'leave.view', 'create' => 'leave.configure', 'edit' => 'leave.configure', 'delete' => 'leave.configure'];
    public bool $softDelete = false;
    public string $defaultSort = 't.name ASC';
    public ?string $createdByColumn = null;
    public string $description = 'Quotas, accrual and carry-forward follow company policy — configure before allocating balances.';
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Leave type', 'required' => true, 'list' => true],
            'code' => ['label' => 'Code', 'required' => true, 'list' => true, 'rules' => 'unique:leave_types,code,{id}', 'max' => 20],
            'is_paid' => ['label' => 'Paid leave', 'type' => 'bool', 'list' => true, 'default' => 1],
            'annual_quota' => ['label' => 'Annual quota (days)', 'type' => 'decimal', 'required' => true, 'list' => true, 'default' => '0'],
            'accrual' => ['label' => 'Accrual', 'type' => 'select', 'required' => true, 'options' => ['annual' => 'Credited at financial-year start', 'monthly' => 'Accrues monthly (quota / 12)', 'none' => 'No automatic credit'], 'list' => true],
            'carry_forward' => ['label' => 'Carry forward unused balance', 'type' => 'bool'],
            'max_carry_forward' => ['label' => 'Max carry forward (days)', 'type' => 'decimal'],
            'allow_half_day' => ['label' => 'Allow half days', 'type' => 'bool', 'default' => 1],
            'allow_negative' => ['label' => 'Allow negative balance', 'type' => 'bool'],
            'attachment_after_days' => ['label' => 'Attachment required when days exceed', 'type' => 'decimal'],
            'min_notice_days' => ['label' => 'Minimum notice (days)', 'type' => 'int'],
            'gender_restriction' => ['label' => 'Applicable to', 'type' => 'select', 'required' => true, 'options' => ['any' => 'All employees', 'female' => 'Female employees', 'male' => 'Male employees'], 'default' => 'any'],
        ] + ACTIVE;
    }
}

final class DocumentTypes extends Resource
{
    public string $slug = 'document-types', $table = 'document_types', $title = 'Document Types', $singular = 'Document type', $icon = 'file-badge', $perm = 'settings';
    public array $permMap = ['view' => 'settings.view', 'create' => 'settings.edit', 'edit' => 'settings.edit', 'delete' => 'settings.edit'];
    public bool $softDelete = false;
    public string $defaultSort = 't.sort_order ASC';
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Name', 'required' => true, 'list' => true],
            'code' => ['label' => 'Code', 'required' => true, 'list' => true, 'rules' => 'unique:document_types,code,{id}', 'max' => 40],
            'category' => ['label' => 'Category', 'type' => 'select', 'required' => true, 'options' => ['kyc' => 'KYC', 'income' => 'Income', 'vehicle' => 'Vehicle', 'loan' => 'Loan', 'employee' => 'Employee', 'partner' => 'Partner', 'other' => 'Other'], 'list' => true, 'filter' => true],
            'applies_to' => ['label' => 'Applies to', 'type' => 'select', 'required' => true, 'options' => ['customer' => 'Customers', 'employee' => 'Employees', 'partner' => 'Partners', 'any' => 'Any'], 'list' => true],
            'is_sensitive' => ['label' => 'Sensitive (restricted access)', 'type' => 'bool', 'list' => true],
            'has_expiry' => ['label' => 'Track expiry date', 'type' => 'bool', 'list' => true],
            'sort_order' => ['label' => 'Sort order', 'type' => 'int', 'default' => 100],
        ] + ACTIVE;
    }
}

final class LeadSources extends Resource
{
    public string $slug = 'lead-sources', $table = 'lead_sources', $title = 'Lead Sources', $singular = 'Lead source', $icon = 'radio-tower', $perm = 'products';
    public array $permMap = ['view' => 'products.view', 'create' => 'products.manage', 'edit' => 'products.manage', 'delete' => 'products.manage'];
    public bool $softDelete = false;
    public string $defaultSort = 't.name ASC';
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Source', 'required' => true, 'list' => true],
            'code' => ['label' => 'Code', 'required' => true, 'list' => true, 'rules' => 'unique:lead_sources,code,{id}', 'max' => 40, 'readonly_on_edit' => true],
        ] + ACTIVE;
    }
    public function deleteBlocker(array $row): ?string
    {
        return $row['is_system'] ? 'Built-in sources cannot be deleted; deactivate instead.' : null;
    }
}

final class ExpenseCategories extends Resource
{
    public string $slug = 'expense-categories', $table = 'expense_categories', $title = 'Expense Categories', $singular = 'Expense category', $icon = 'tags', $perm = 'settings';
    public array $permMap = ['view' => 'expenses.view', 'create' => 'settings.edit', 'edit' => 'settings.edit', 'delete' => 'settings.edit'];
    public bool $softDelete = false;
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Category', 'required' => true, 'list' => true],
            'code' => ['label' => 'Code', 'required' => true, 'list' => true, 'rules' => 'unique:expense_categories,code,{id}', 'max' => 30],
            'monthly_limit' => ['label' => 'Monthly limit per employee (₹)', 'type' => 'money', 'list' => true, 'help' => 'Blank = no limit.'],
            'requires_receipt' => ['label' => 'Receipt mandatory', 'type' => 'bool', 'default' => 1, 'list' => true],
        ] + ACTIVE;
    }
}

final class Kpis extends Resource
{
    public string $slug = 'kpis', $table = 'kpis', $title = 'KPIs', $singular = 'KPI', $icon = 'gauge', $perm = 'performance';
    public bool $softDelete = false;
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'KPI', 'required' => true, 'list' => true],
            'code' => ['label' => 'Code', 'required' => true, 'list' => true, 'rules' => 'unique:kpis,code,{id}', 'max' => 40],
            'metric' => ['label' => 'Measured from', 'type' => 'select', 'required' => true, 'list' => true, 'options' => ['leads_created' => 'Leads created (CRM)', 'leads_converted' => 'Leads converted (CRM)', 'applications_created' => 'Applications created', 'applications_submitted' => 'Applications submitted to bank', 'disbursement_count' => 'Loans disbursed (count)', 'disbursement_amount' => 'Disbursement amount', 'followups_completed' => 'Follow-ups completed', 'manual' => 'Manually entered']],
            'unit' => ['label' => 'Unit', 'type' => 'select', 'required' => true, 'options' => ['count' => 'Count', 'amount' => 'Amount (₹)', 'percent' => 'Percent'], 'list' => true],
            'description' => ['label' => 'Description', 'type' => 'textarea', 'max' => 500],
        ] + ACTIVE;
    }
}

final class OnboardingItems extends Resource
{
    public string $slug = 'onboarding-items', $table = 'onboarding_items', $title = 'Onboarding Checklist', $singular = 'Checklist item', $icon = 'list-checks', $perm = 'employees';
    public array $permMap = ['view' => 'employees.view', 'create' => 'employees.edit', 'edit' => 'employees.edit', 'delete' => 'employees.edit'];
    public bool $softDelete = false;
    public string $defaultSort = 't.sort_order ASC';
    public ?string $createdByColumn = null;
    public string $labelColumn = 'title';
    public function fields(): array
    {
        return [
            'title' => ['label' => 'Item', 'required' => true, 'list' => true, 'col' => 'full'],
            'category' => ['label' => 'Category', 'type' => 'select', 'required' => true, 'options' => ['documents' => 'Documents', 'it' => 'IT', 'hr' => 'HR', 'finance' => 'Finance', 'training' => 'Training', 'other' => 'Other'], 'list' => true],
            'sort_order' => ['label' => 'Order', 'type' => 'int', 'default' => 100, 'list' => true],
        ] + ACTIVE;
    }
}

final class LetterTemplates extends Resource
{
    public string $slug = 'letter-templates', $table = 'letter_templates', $title = 'Letter Templates', $singular = 'Letter template', $icon = 'file-signature', $perm = 'recruitment';
    public array $permMap = ['view' => 'recruitment.letters', 'create' => 'recruitment.letters', 'edit' => 'recruitment.letters', 'delete' => 'recruitment.letters'];
    public bool $softDelete = false;
    public string $description = 'Placeholders: {{date}} {{company_name}} {{employee_name}} {{employee_code}} {{candidate_name}} {{designation}} {{department}} {{branch}} {{joining_date}} {{exit_date}} {{manager_name}} {{probation_months}} {{ctc}} {{monthly_gross}}';
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Template name', 'required' => true, 'list' => true],
            'type' => ['label' => 'Letter type', 'type' => 'select', 'required' => true, 'list' => true, 'filter' => true, 'options' => ['offer' => 'Offer letter', 'appointment' => 'Appointment letter', 'experience' => 'Experience letter', 'relieving' => 'Relieving letter', 'salary_certificate' => 'Salary certificate', 'other' => 'Other']],
            'body' => ['label' => 'Body (HTML allowed: p, strong, br, ul, li, table)', 'type' => 'textarea', 'required' => true, 'rows' => 14, 'max' => 60000],
        ] + ACTIVE;
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        $data['body'] = strip_tags((string) $data['body'], '<p><br><strong><b><em><i><u><ul><ol><li><table><tr><td><th><thead><tbody><h2><h3><div><span>');
        // Drop every attribute from the allowed tags: only plain formatting markup is kept.
        $data['body'] = preg_replace('/<(\/?)([a-z0-9]+)\b[^>]*>/i', '<$1$2>', $data['body']);
        return $data;
    }
    public function display(string $name, array $row): string
    {
        if ($name === 'body') return '<div class="prose max-w-none rounded-lg border border-ink-100 p-4 text-sm dark:border-ink-800">' . $row['body'] . '</div>';
        return parent::display($name, $row);
    }
}

final class CommunicationTemplates extends Resource
{
    public string $slug = 'communication-templates', $table = 'communication_templates', $title = 'Communication Templates', $singular = 'Template', $icon = 'message-square-text', $perm = 'settings';
    public array $permMap = ['view' => 'followups.view', 'create' => 'settings.edit', 'edit' => 'settings.edit', 'delete' => 'settings.edit'];
    public bool $softDelete = false;
    public string $description = 'Placeholders: {{name}} {{agent}} {{company}} {{product}} {{application_no}} {{stage}} {{documents}}. WhatsApp templates open in WhatsApp for the user to send — there is no automated WhatsApp API.';
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Name', 'required' => true, 'list' => true],
            'channel' => ['label' => 'Channel', 'type' => 'select', 'required' => true, 'options' => ['whatsapp' => 'WhatsApp (click-to-chat)', 'email' => 'Email', 'sms' => 'SMS (copy text)'], 'list' => true, 'filter' => true],
            'purpose' => ['label' => 'Purpose', 'list' => true, 'max' => 60],
            'subject' => ['label' => 'Email subject', 'show_when' => 'channel=email'],
            'body' => ['label' => 'Message', 'type' => 'textarea', 'required' => true, 'rows' => 6],
        ] + ACTIVE;
    }
}

/* ======================= Payroll configuration ======================= */

final class StatutoryRules extends Resource
{
    public string $slug = 'statutory-rules', $table = 'statutory_rules', $title = 'Statutory Rules (PF / ESI / PT)', $singular = 'Statutory rule', $icon = 'scale', $perm = 'payroll';
    public array $permMap = ['view' => 'payroll.configure', 'create' => 'payroll.configure', 'edit' => 'payroll.configure', 'delete' => 'payroll.configure'];
    public bool $softDelete = false;
    public string $defaultSort = 't.rule_type ASC, t.effective_from DESC';
    public string $description = 'Rates are not hard-coded. Enter the rates verified by HR / Accounts with effective dates; payroll uses the rule effective for the payroll month and stores a snapshot.';
    public function fields(): array
    {
        return [
            'rule_type' => ['label' => 'Rule type', 'type' => 'select', 'required' => true, 'options' => ['pf' => 'Provident Fund (PF)', 'esi' => 'ESI', 'pt' => 'Professional Tax (PT)'], 'list' => true, 'filter' => true],
            'name' => ['label' => 'Name', 'required' => true, 'list' => true],
            'state' => ['label' => 'State (PT only)', 'type' => 'select', 'options' => self::states(), 'list' => true, 'show_when' => 'rule_type=pt'],
            'effective_from' => ['label' => 'Effective from', 'type' => 'date', 'required' => true, 'list' => true],
            'effective_to' => ['label' => 'Effective to', 'type' => 'date', 'list' => true, 'rules' => 'after_or_equal:effective_from'],
            'employee_rate' => ['label' => 'Employee contribution %', 'type' => 'decimal', 'list' => true, 'show_when' => 'rule_type=pf,esi'],
            'employer_rate' => ['label' => 'Employer contribution %', 'type' => 'decimal', 'list' => true, 'show_when' => 'rule_type=pf,esi'],
            'wage_ceiling' => ['label' => 'Wage ceiling / eligibility threshold (₹)', 'type' => 'money', 'help' => 'PF: contribution wage cap (blank = no cap). ESI: applies only when monthly gross ≤ this amount.', 'show_when' => 'rule_type=pf,esi'],
            'wage_base' => ['label' => 'Calculated on', 'type' => 'select', 'required' => true, 'options' => ['basic' => 'Earned basic', 'gross' => 'Gross earnings'], 'default' => 'basic', 'show_when' => 'rule_type=pf,esi'],
            'notes' => ['label' => 'Notes / source reference', 'type' => 'textarea', 'max' => 500],
        ] + ACTIVE;
    }
    public function tabs(array $row): array
    {
        if ($row['rule_type'] !== 'pt') return [];
        return [['title' => 'PT slabs (monthly gross)', 'icon' => 'layers', 'rows' => DB::all('SELECT * FROM pt_slabs WHERE statutory_rule_id = ? ORDER BY min_gross', [$row['id']]),
            'columns' => ['min_gross' => 'From (₹)', 'max_gross' => 'To (₹)', 'amount' => 'PT amount', 'month' => 'Only in month', 'gender' => 'Gender'],
            'render' => ['min_gross' => fn($x) => e(money($x['min_gross'])), 'max_gross' => fn($x) => $x['max_gross'] === null ? 'No upper limit' : e(money($x['max_gross'])), 'amount' => fn($x) => e(money($x['amount'])), 'month' => fn($x) => $x['month'] ? e(date('F', mktime(0, 0, 0, (int) $x['month'], 1))) : 'Every month'],
            'link' => fn($x) => '/pt-slabs/' . $x['id'],
            'action' => can('payroll.configure') ? btn_link('Add slab', '/pt-slabs/create?statutory_rule_id=' . $row['id'], 'plus', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Add PT slab']) : '']];
    }
}

final class PtSlabs extends Resource
{
    public string $slug = 'pt-slabs', $table = 'pt_slabs', $title = 'PT Slabs', $singular = 'PT slab', $icon = 'layers', $perm = 'payroll';
    public array $permMap = ['view' => 'payroll.configure', 'create' => 'payroll.configure', 'edit' => 'payroll.configure', 'delete' => 'payroll.configure'];
    public bool $softDelete = false;
    public bool $hasTimestamps = false;
    public ?string $createdByColumn = null;
    public string $labelColumn = 'amount';
    public function fields(): array
    {
        return [
            'statutory_rule_id' => ['label' => 'PT rule', 'type' => 'relation', 'required' => true, 'relation' => ['statutory_rules', '{a}.name', "x.rule_type = 'pt'"], 'list' => true],
            'min_gross' => ['label' => 'Monthly gross from (₹)', 'type' => 'money', 'required' => true, 'list' => true],
            'max_gross' => ['label' => 'Monthly gross up to (₹)', 'type' => 'money', 'list' => true, 'help' => 'Blank = no upper limit'],
            'amount' => ['label' => 'PT amount (₹)', 'type' => 'money', 'required' => true, 'list' => true],
            'month' => ['label' => 'Apply only in month', 'type' => 'select', 'options' => array_combine(range(1, 12), array_map(fn($m) => date('F', mktime(0, 0, 0, $m, 1)), range(1, 12))), 'help' => 'For states with a different amount in one month.'],
            'gender' => ['label' => 'Gender', 'type' => 'select', 'required' => true, 'options' => ['any' => 'Any', 'female' => 'Female', 'male' => 'Male'], 'default' => 'any'],
        ];
    }
}

final class SalaryAdvances extends Resource
{
    public string $slug = 'salary-advances', $table = 'salary_advances', $title = 'Salary Advances & Loans', $singular = 'Advance', $icon = 'hand-coins', $perm = 'payroll';
    public array $permMap = ['view' => 'payroll.view', 'create' => 'payroll.salary', 'edit' => 'payroll.salary', 'delete' => 'payroll.salary'];
    public ?array $scope = ['employee' => 'employee_id'];
    public bool $softDelete = false;
    public string $labelColumn = 'amount';
    public function fields(): array
    {
        return [
            'employee_id' => ['label' => 'Employee', 'type' => 'relation', 'required' => true, 'relation' => self::employeeRelation(), 'list' => true, 'filter' => true],
            'advance_type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => ['advance' => 'Salary advance', 'loan' => 'Employee loan'], 'list' => true],
            'amount' => ['label' => 'Amount (₹)', 'type' => 'money', 'required' => true, 'list' => true],
            'issued_on' => ['label' => 'Issued on', 'type' => 'date', 'required' => true, 'list' => true],
            'monthly_recovery' => ['label' => 'Monthly recovery (₹)', 'type' => 'money', 'required' => true, 'list' => true],
            'recovery_start_month' => ['label' => 'Recovery starts (month)', 'type' => 'date', 'required' => true, 'help' => 'Any date in the first recovery month.'],
            'recovered_amount' => ['label' => 'Recovered so far (₹)', 'type' => 'money', 'list' => true, 'form' => false],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['active' => 'Active', 'closed' => 'Closed', 'cancelled' => 'Cancelled'], 'required' => true, 'default' => 'active', 'list' => true, 'filter' => true, 'badge' => true],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 500],
        ];
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        self::blockSelf($data, $existing, 'advances or loans');
        $data['recovery_start_month'] = date('Y-m-01', strtotime($data['recovery_start_month']));
        if (\App\Core\Money::cmp($data['monthly_recovery'], $data['amount']) > 0) throw \App\Core\ValidationException::one('monthly_recovery', 'Monthly recovery cannot exceed the amount.');
        return $data;
    }
}

final class PayrollAdjustments extends Resource
{
    public string $slug = 'payroll-adjustments', $table = 'payroll_adjustments', $title = 'Payroll Adjustments', $singular = 'Adjustment', $icon = 'sliders-horizontal', $perm = 'payroll';
    public array $permMap = ['view' => 'payroll.view', 'create' => 'payroll.create', 'edit' => 'payroll.create', 'delete' => 'payroll.create'];
    public ?array $scope = ['employee' => 'employee_id'];
    public bool $softDelete = false;
    public string $labelColumn = 'description';
    public string $description = 'Incentives, bonuses, overtime and one-off earnings/deductions picked up by the next payroll run for that month.';
    public function fields(): array
    {
        return [
            'employee_id' => ['label' => 'Employee', 'type' => 'relation', 'required' => true, 'relation' => self::employeeRelation(), 'list' => true, 'filter' => true],
            'month' => ['label' => 'Payroll month', 'type' => 'date', 'required' => true, 'list' => true, 'help' => 'Any date in the payroll month.'],
            'type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'list' => true, 'filter' => true, 'options' => ['performance_incentive' => 'Performance incentive', 'sales_incentive' => 'Sales incentive', 'bonus' => 'Bonus', 'overtime' => 'Overtime payment', 'other_earning' => 'Other earning', 'other_deduction' => 'Other deduction']],
            'amount' => ['label' => 'Amount (₹)', 'type' => 'money', 'required' => true, 'list' => true],
            'description' => ['label' => 'Description', 'required' => true, 'col' => 'full'],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['pending' => 'Pending', 'applied' => 'Applied', 'cancelled' => 'Cancelled'], 'list' => true, 'filter' => true, 'badge' => true, 'form' => false],
        ];
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        self::blockSelf($data, $existing, 'payroll adjustments');
        if ($existing && $existing['status'] === 'applied') throw \App\Core\ValidationException::one('amount', 'This adjustment is already included in a payroll run and cannot be changed.');
        $data['month'] = date('Y-m-01', strtotime($data['month']));
        $locked = DB::value("SELECT COUNT(*) FROM payroll_runs WHERE month = ? AND status IN ('approved','locked','paid')", [$data['month']]);
        if ($locked) throw \App\Core\ValidationException::one('month', 'Payroll for this month is already approved/locked.');
        return $data;
    }
    public function deleteBlocker(array $row): ?string
    {
        return $row['status'] === 'applied' ? 'Applied adjustments are part of a payroll run and cannot be deleted.' : null;
    }
}

/* ======================= Communication ======================= */

final class Announcements extends Resource
{
    public string $slug = 'announcements', $table = 'announcements', $title = 'Announcements', $singular = 'Announcement', $icon = 'megaphone', $perm = 'announcements';
    public array $permMap = ['view' => 'announcements.manage', 'create' => 'announcements.manage', 'edit' => 'announcements.manage', 'delete' => 'announcements.manage', 'export' => 'announcements.manage'];
    public array $searchable = ['title'];
    public string $labelColumn = 'title';
    public string $defaultSort = 't.publish_at DESC';
    public function fields(): array
    {
        return [
            'title' => ['label' => 'Title', 'required' => true, 'list' => true, 'col' => 'full'],
            'body' => ['label' => 'Message', 'type' => 'textarea', 'required' => true, 'rows' => 6],
            'audience' => ['label' => 'Audience', 'type' => 'select', 'required' => true, 'options' => ['all' => 'Everyone', 'role' => 'A role', 'branch' => 'A branch', 'department' => 'A department'], 'list' => true, 'default' => 'all'],
            'role_id' => ['label' => 'Role', 'type' => 'relation', 'relation' => ['roles', '{a}.name'], 'show_when' => 'audience=role'],
            'branch_id' => ['label' => 'Branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'show_when' => 'audience=branch'],
            'department_id' => ['label' => 'Department', 'type' => 'relation', 'relation' => ['departments', '{a}.name'], 'show_when' => 'audience=department'],
            'publish_at' => ['label' => 'Publish at', 'type' => 'datetime', 'required' => true, 'list' => true, 'default' => date('Y-m-d H:i')],
            'expires_at' => ['label' => 'Expires at', 'type' => 'datetime', 'list' => true],
            'is_pinned' => ['label' => 'Pin to top', 'type' => 'bool', 'list' => true],
        ];
    }
    public function afterSave(int $id, array $data, ?array $existing): void
    {
        if ($existing || strtotime((string) $data['publish_at']) > time() + 60) return;
        \App\Services\AnnouncementService::notify($id);
    }
}

final class CompanyPolicies extends Resource
{
    public string $slug = 'company-policies', $table = 'company_policies', $title = 'Company Policies', $singular = 'Policy', $icon = 'book-open', $perm = 'policies';
    public array $permMap = ['view' => 'policies.manage', 'create' => 'policies.manage', 'edit' => 'policies.manage', 'delete' => 'policies.manage', 'export' => 'policies.manage'];
    public array $searchable = ['title', 'category'];
    public string $labelColumn = 'title';
    public function fields(): array
    {
        return [
            'title' => ['label' => 'Title', 'required' => true, 'list' => true],
            'category' => ['label' => 'Category', 'list' => true, 'max' => 60],
            'version' => ['label' => 'Version', 'list' => true, 'max' => 20],
            'effective_date' => ['label' => 'Effective date', 'type' => 'date', 'list' => true],
            'summary' => ['label' => 'Summary', 'type' => 'textarea', 'max' => 1000],
            'file_id' => ['label' => 'Policy document (PDF)', 'type' => 'file', 'ext' => ['pdf'], 'accept' => '.pdf'],
        ] + ACTIVE;
    }
}

/* ======================= Lending partners & products ======================= */

final class LoanProducts extends Resource
{
    public string $slug = 'loan-products', $table = 'loan_products', $title = 'Loan Products', $singular = 'Loan product', $icon = 'package', $perm = 'products';
    public array $permMap = ['view' => 'products.view', 'create' => 'products.manage', 'edit' => 'products.manage', 'delete' => 'products.manage', 'export' => 'products.view'];
    public array $searchable = ['name', 'code'];
    public string $defaultSort = 't.name ASC';
    public ?string $createdByColumn = null;
    public string $description = 'Interest ranges are indicative only and never represent a lender approval.';
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Product name', 'required' => true, 'list' => true],
            'code' => ['label' => 'Code', 'required' => true, 'list' => true, 'rules' => 'unique:loan_products,code,{id}', 'max' => 40],
            'description' => ['label' => 'Description', 'type' => 'textarea', 'max' => 1000],
            'min_amount' => ['label' => 'Minimum loan (₹)', 'type' => 'money', 'list' => true, 'section' => 'Limits'],
            'max_amount' => ['label' => 'Maximum loan (₹)', 'type' => 'money', 'list' => true],
            'interest_min' => ['label' => 'Indicative interest from (% p.a.)', 'type' => 'decimal'],
            'interest_max' => ['label' => 'Indicative interest to (% p.a.)', 'type' => 'decimal'],
            'tenure_min_months' => ['label' => 'Tenure from (months)', 'type' => 'int'],
            'tenure_max_months' => ['label' => 'Tenure to (months)', 'type' => 'int'],
            'max_vehicle_age_years' => ['label' => 'Max vehicle age (years)', 'type' => 'int', 'section' => 'Eligibility'],
            'min_monthly_income' => ['label' => 'Minimum monthly income (₹)', 'type' => 'money'],
            'eligible_employment' => ['label' => 'Eligible employment types', 'help' => 'Comma-separated: salaried, self_employed_business, self_employed_professional, retired, other. Blank = all.'],
            'eligibility_notes' => ['label' => 'Eligibility notes', 'type' => 'textarea', 'max' => 1000],
            'processing_fee_type' => ['label' => 'Processing fee', 'type' => 'select', 'required' => true, 'options' => ['none' => 'None', 'fixed' => 'Fixed amount', 'percent' => 'Percent of loan'], 'default' => 'none', 'section' => 'Fees'],
            'processing_fee_value' => ['label' => 'Fee value', 'type' => 'decimal', 'show_when' => 'processing_fee_type=fixed,percent'],
        ] + ACTIVE;
    }
    public function tabs(array $row): array
    {
        return [
            ['title' => 'Required documents', 'icon' => 'files', 'rows' => DB::all('SELECT dt.id, dt.name, lpd.is_mandatory FROM loan_product_documents lpd JOIN document_types dt ON dt.id = lpd.document_type_id WHERE lpd.loan_product_id = ? ORDER BY dt.sort_order', [$row['id']]),
                'columns' => ['name' => 'Document', 'is_mandatory' => 'Mandatory'], 'render' => ['is_mandatory' => fn($x) => $x['is_mandatory'] ? badge('active', 'Mandatory') : badge('info', 'Optional')],
                'action' => can('products.manage') ? btn_link('Manage', '/loan-products/' . $row['id'] . '/documents', 'settings-2', 'btn-secondary btn-sm') : ''],
            ['title' => 'Lending partners offering this product', 'icon' => 'landmark', 'rows' => DB::all('SELECT bp.id, b.name, bp.interest_min, bp.interest_max, bp.max_ltv_percent, bp.is_active FROM bank_products bp JOIN bank_partners b ON b.id = bp.bank_partner_id WHERE bp.loan_product_id = ?', [$row['id']]),
                'columns' => ['name' => 'Lender', 'interest_min' => 'Indicative rate', 'max_ltv_percent' => 'Max LTV %', 'is_active' => 'Status'],
                'render' => ['interest_min' => fn($x) => $x['interest_min'] ? e($x['interest_min'] . '–' . $x['interest_max'] . '%') : '—', 'is_active' => fn($x) => badge($x['is_active'] ? 'active' : 'inactive')], 'link' => fn($x) => '/bank-products/' . $x['id']],
        ];
    }
}

final class BankPartners extends Resource
{
    public string $slug = 'bank-partners', $table = 'bank_partners', $title = 'Banks & NBFCs', $singular = 'Lending partner', $icon = 'landmark', $perm = 'banks';
    public array $permMap = ['export' => 'banks.view'];
    public array $searchable = ['name', 'code', 'rm_name'];
    public string $defaultSort = 't.name ASC';
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Lender name', 'required' => true, 'list' => true],
            'code' => ['label' => 'Short code', 'required' => true, 'list' => true, 'rules' => 'unique:bank_partners,code,{id}', 'max' => 20],
            'type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => ['bank' => 'Bank', 'nbfc' => 'NBFC'], 'list' => true, 'filter' => true],
            'logo_file_id' => ['label' => 'Logo', 'type' => 'file', 'ext' => ['png', 'jpg', 'jpeg', 'webp'], 'accept' => '.png,.jpg,.jpeg,.webp'],
            'website' => ['label' => 'Website', 'rules' => 'url'],
            'empanelment_date' => ['label' => 'Empanelled on', 'type' => 'date'],
            'rm_name' => ['label' => 'Relationship manager', 'list' => true, 'section' => 'Contacts'],
            'rm_mobile' => ['label' => 'RM mobile', 'type' => 'mobile', 'list' => true],
            'rm_email' => ['label' => 'RM email', 'type' => 'email'],
            'support_email' => ['label' => 'Support email', 'type' => 'email'],
            'support_phone' => ['label' => 'Support phone', 'type' => 'phone'],
            'head_office_address' => ['label' => 'Head office address', 'type' => 'textarea', 'max' => 500],
            'payout_terms' => ['label' => 'Commission / payout terms', 'type' => 'textarea', 'max' => 1000, 'help' => 'Narrative terms. Calculations use Commission Rules.'],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 1000],
        ] + ACTIVE;
    }
    public function actions(array $row): array
    {
        return [['label' => 'Performance', 'url' => '/bank-partners/' . $row['id'] . '/performance', 'icon' => 'chart-column']];
    }
    public function tabs(array $row): array
    {
        $id = $row['id'];
        [$aw, $ap] = Scope::where('la', \App\Services\LoanService::SCOPE);
        return [
            ['title' => 'Products & indicative criteria', 'icon' => 'package', 'rows' => DB::all('SELECT bp.*, lp.name AS product FROM bank_products bp JOIN loan_products lp ON lp.id = bp.loan_product_id WHERE bp.bank_partner_id = ?', [$id]),
                'columns' => ['product' => 'Product', 'interest_min' => 'Indicative rate', 'max_ltv_percent' => 'Max LTV %', 'max_tenure_months' => 'Max tenure', 'is_active' => 'Status'],
                'render' => ['interest_min' => fn($x) => $x['interest_min'] ? e($x['interest_min'] . '–' . $x['interest_max'] . '%') : '—', 'is_active' => fn($x) => badge($x['is_active'] ? 'active' : 'inactive')],
                'link' => fn($x) => '/bank-products/' . $x['id'],
                'action' => can('banks.edit') ? btn_link('Add product', '/bank-products/create?bank_partner_id=' . $id, 'plus', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Add product']) : ''],
            ['title' => 'Branches & contacts', 'icon' => 'map-pin', 'rows' => DB::all('SELECT * FROM bank_branches WHERE bank_partner_id = ? ORDER BY name', [$id]),
                'columns' => ['name' => 'Branch', 'city' => 'City', 'contact_name' => 'Contact', 'contact_phone' => 'Phone'], 'link' => fn($x) => '/bank-branches/' . $x['id'],
                'action' => can('banks.edit') ? btn_link('Add branch', '/bank-branches/create?bank_partner_id=' . $id, 'plus', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Add branch']) : ''],
            ['title' => 'Recent submissions (your scope)', 'icon' => 'send', 'rows' => DB::all('SELECT bs.id, bs.status, bs.submitted_at, bs.sanctioned_amount, bs.disbursed_amount, la.application_no, la.id AS app_id, c.name AS customer FROM bank_submissions bs JOIN loan_applications la ON la.id = bs.loan_application_id JOIN customers c ON c.id = la.customer_id WHERE bs.bank_partner_id = ? AND ' . $aw . ' ORDER BY bs.id DESC LIMIT 25', [$id, ...$ap]),
                'columns' => ['application_no' => 'Application', 'customer' => 'Customer', 'status' => 'Status', 'disbursed_amount' => 'Disbursed', 'submitted_at' => 'Submitted'],
                'render' => ['status' => fn($x) => badge($x['status']), 'disbursed_amount' => fn($x) => $x['disbursed_amount'] ? e(money($x['disbursed_amount'])) : '—', 'submitted_at' => fn($x) => e(fmt_date($x['submitted_at']))],
                'link' => fn($x) => '/loans/' . $x['app_id']],
        ];
    }
}

final class BankBranches extends Resource
{
    public string $slug = 'bank-branches', $table = 'bank_branches', $title = 'Lender Branches', $singular = 'Lender branch', $icon = 'map-pin', $perm = 'banks';
    public bool $softDelete = false;
    public array $searchable = ['name', 'city'];
    public ?string $createdByColumn = null;
    public function fields(): array
    {
        return [
            'bank_partner_id' => ['label' => 'Lender', 'type' => 'relation', 'required' => true, 'relation' => ['bank_partners', '{a}.name'], 'list' => true, 'filter' => true],
            'name' => ['label' => 'Branch name', 'required' => true, 'list' => true],
            'city' => ['label' => 'City', 'list' => true],
            'ifsc' => ['label' => 'IFSC', 'rules' => 'ifsc'],
            'address' => ['label' => 'Address', 'type' => 'textarea', 'max' => 500],
            'contact_name' => ['label' => 'Contact person', 'list' => true],
            'contact_phone' => ['label' => 'Contact phone', 'type' => 'phone', 'list' => true],
            'contact_email' => ['label' => 'Contact email', 'type' => 'email'],
        ] + ACTIVE;
    }
}

final class BankProducts extends Resource
{
    public string $slug = 'bank-products', $table = 'bank_products', $title = 'Lender Product Criteria', $singular = 'Lender product', $icon = 'package-check', $perm = 'banks';
    public bool $softDelete = false;
    public ?string $createdByColumn = null;
    public string $labelColumn = 'id';
    public string $description = 'Administrator-maintained indicative criteria used for lender comparison. Not a lender decision.';
    public function fields(): array
    {
        return [
            'bank_partner_id' => ['label' => 'Lender', 'type' => 'relation', 'required' => true, 'relation' => ['bank_partners', '{a}.name'], 'list' => true, 'filter' => true],
            'loan_product_id' => ['label' => 'Loan product', 'type' => 'relation', 'required' => true, 'relation' => ['loan_products', '{a}.name'], 'list' => true, 'filter' => true],
            'interest_min' => ['label' => 'Indicative rate from (%)', 'type' => 'decimal', 'list' => true],
            'interest_max' => ['label' => 'Indicative rate to (%)', 'type' => 'decimal', 'list' => true],
            'max_ltv_percent' => ['label' => 'Max LTV (% of vehicle value)', 'type' => 'decimal', 'list' => true],
            'min_amount' => ['label' => 'Min loan (₹)', 'type' => 'money'],
            'max_amount' => ['label' => 'Max loan (₹)', 'type' => 'money'],
            'min_monthly_income' => ['label' => 'Min monthly income (₹)', 'type' => 'money'],
            'max_tenure_months' => ['label' => 'Max tenure (months)', 'type' => 'int'],
            'max_vehicle_age_years' => ['label' => 'Max vehicle age at maturity (years)', 'type' => 'int'],
            'eligible_employment' => ['label' => 'Eligible employment types', 'help' => 'Comma-separated codes; blank = all.'],
            'processing_fee_text' => ['label' => 'Processing fee (as published by lender)'],
            'eligibility_notes' => ['label' => 'Eligibility notes', 'type' => 'textarea', 'max' => 1000],
            'required_documents_notes' => ['label' => 'Lender-specific documents', 'type' => 'textarea', 'max' => 1000],
        ] + ACTIVE;
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        $dup = DB::value('SELECT id FROM bank_products WHERE bank_partner_id = ? AND loan_product_id = ? AND id <> ?', [$data['bank_partner_id'], $data['loan_product_id'], $existing['id'] ?? 0]);
        if ($dup) throw \App\Core\ValidationException::one('loan_product_id', 'This lender already has criteria for this product.');
        return $data;
    }
    public function label(array $row): string
    {
        return ($row['bank_partner_id__label'] ?? 'Lender') . ' · ' . ($row['loan_product_id__label'] ?? 'Product');
    }
}

final class Distributors extends Resource
{
    public string $slug = 'distributors', $table = 'distributors', $title = 'Distributors', $singular = 'Distributor', $icon = 'network', $perm = 'distributors';
    public array $permMap = ['export' => 'distributors.view'];
    public ?array $scope = ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']];
    public array $searchable = ['name', 'distributor_code', 'mobile', 'city'];
    public ?array $numbering = ['column' => 'distributor_code', 'type' => 'distributor'];
    public function fields(): array
    {
        return [
            'distributor_code' => ['label' => 'Code', 'list' => true, 'form' => false],
            'name' => ['label' => 'Distributor name', 'required' => true, 'list' => true],
            'contact_person' => ['label' => 'Contact person'],
            'mobile' => ['label' => 'Mobile', 'type' => 'mobile', 'required' => true, 'list' => true],
            'email' => ['label' => 'Email', 'type' => 'email'],
            'city' => ['label' => 'City', 'list' => true],
            'state' => ['label' => 'State', 'type' => 'select', 'options' => self::states()],
            'address' => ['label' => 'Address', 'type' => 'textarea', 'max' => 500],
            'gstin' => ['label' => 'GSTIN', 'rules' => 'gstin'],
            'branch_id' => ['label' => 'Branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'list' => true, 'filter' => true],
            'parent_distributor_id' => ['label' => 'Parent distributor (one level)', 'type' => 'relation', 'relation' => ['distributors', '{a}.name', 'x.parent_distributor_id IS NULL']],
            'relationship_manager_id' => ['label' => 'Relationship manager', 'type' => 'relation', 'relation' => self::userRelation()],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['pending' => 'Pending', 'active' => 'Active', 'inactive' => 'Inactive'], 'list' => true, 'filter' => true, 'badge' => true, 'default' => 'pending'],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 1000],
        ];
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        if ($existing && (int) $data['parent_distributor_id'] === (int) $existing['id']) throw \App\Core\ValidationException::one('parent_distributor_id', 'A distributor cannot be its own parent.');
        if ($data['parent_distributor_id'] && $existing && DB::value('SELECT COUNT(*) FROM distributors WHERE parent_distributor_id = ?', [$existing['id']])) {
            throw \App\Core\ValidationException::one('parent_distributor_id', 'This distributor already has sub-distributors; only one level is supported.');
        }
        return $data;
    }
    public function tabs(array $row): array
    {
        return [
            ['title' => 'DSA partners', 'icon' => 'handshake', 'rows' => DB::all('SELECT id, dsa_code, name, status FROM dsa_partners WHERE distributor_id = ? AND deleted_at IS NULL', [$row['id']]), 'columns' => ['dsa_code' => 'Code', 'name' => 'Name', 'status' => 'Status'], 'render' => ['status' => fn($x) => badge($x['status'])], 'link' => fn($x) => '/dsa-partners/' . $x['id']],
            ['title' => 'Dealers', 'icon' => 'store', 'rows' => DB::all('SELECT id, dealer_code, showroom_name, status FROM dealers WHERE distributor_id = ? AND deleted_at IS NULL', [$row['id']]), 'columns' => ['dealer_code' => 'Code', 'showroom_name' => 'Showroom', 'status' => 'Status'], 'render' => ['status' => fn($x) => badge($x['status'])], 'link' => fn($x) => '/dealers/' . $x['id']],
        ];
    }
}

/** Shared behaviour for DSA partners and dealers. */
abstract class PartnerResource extends Resource
{
    public ?array $scope = ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']];
    abstract protected function kind(): string; // dsa | dealer
    protected function fk(): string { return $this->kind() === 'dsa' ? 'dsa_partner_id' : 'dealer_id'; }

    public function tabs(array $row): array
    {
        $id = $row['id'];
        $fk = $this->fk();
        $kind = $this->kind();
        [$lw, $lp] = Scope::where('l', \App\Services\LeadService::SCOPE);
        [$aw, $ap] = Scope::where('la', \App\Services\LoanService::SCOPE);
        return [
            ['title' => 'Leads submitted', 'icon' => 'target', 'rows' => DB::all("SELECT l.id, l.lead_code, l.name, l.loan_amount, ws.name AS stage, ws.color, l.created_at FROM leads l JOIN workflow_stages ws ON ws.id = l.stage_id WHERE l.{$fk} = ? AND l.deleted_at IS NULL AND {$lw} ORDER BY l.id DESC LIMIT 25", [$id, ...$lp]),
                'columns' => ['lead_code' => 'Lead', 'name' => 'Customer', 'loan_amount' => 'Amount', 'stage' => 'Stage', 'created_at' => 'Created'],
                'render' => ['loan_amount' => fn($x) => $x['loan_amount'] ? e(money($x['loan_amount'])) : '—', 'stage' => fn($x) => stage_badge($x['stage'], $x['color']), 'created_at' => fn($x) => e(fmt_date($x['created_at']))], 'link' => fn($x) => '/leads/' . $x['id']],
            ['title' => 'Loan applications', 'icon' => 'file-text', 'rows' => DB::all("SELECT la.id, la.application_no, c.name AS customer, la.requested_amount, la.disbursed_amount, ws.name AS stage, ws.color FROM loan_applications la JOIN customers c ON c.id = la.customer_id JOIN workflow_stages ws ON ws.id = la.stage_id WHERE la.{$fk} = ? AND la.deleted_at IS NULL AND {$aw} ORDER BY la.id DESC LIMIT 25", [$id, ...$ap]),
                'columns' => ['application_no' => 'Application', 'customer' => 'Customer', 'requested_amount' => 'Requested', 'disbursed_amount' => 'Disbursed', 'stage' => 'Stage'],
                'render' => ['requested_amount' => fn($x) => e(money($x['requested_amount'])), 'disbursed_amount' => fn($x) => $x['disbursed_amount'] ? e(money($x['disbursed_amount'])) : '—', 'stage' => fn($x) => stage_badge($x['stage'], $x['color'])], 'link' => fn($x) => '/loans/' . $x['id']],
            ['title' => 'Commissions', 'icon' => 'badge-indian-rupee', 'rows' => can('commissions.view') ? DB::all("SELECT c.id, c.commission_no, c.base_amount, c.net_amount, c.status, c.disbursement_date FROM commissions c JOIN loan_applications la ON la.id = c.loan_application_id WHERE c.party_type = ? AND c.party_id = ? AND {$aw} ORDER BY c.id DESC LIMIT 25", [$kind, $id, ...$ap]) : [],
                'columns' => ['commission_no' => 'No.', 'base_amount' => 'Disbursed', 'net_amount' => 'Net payable', 'status' => 'Status'],
                'render' => ['base_amount' => fn($x) => e(money($x['base_amount'])), 'net_amount' => fn($x) => e(money($x['net_amount'])), 'status' => fn($x) => badge($x['status'])], 'link' => fn($x) => '/commissions/' . $x['id']],
            ['title' => 'Payouts', 'icon' => 'wallet', 'rows' => can('payouts.view') ? DB::all("SELECT id, payout_no, net_amount, status, paid_at FROM payouts WHERE party_type = ? AND party_id = ? ORDER BY id DESC LIMIT 25", [$kind, $id]) : [],
                'columns' => ['payout_no' => 'Payout', 'net_amount' => 'Net', 'status' => 'Status', 'paid_at' => 'Paid on'],
                'render' => ['net_amount' => fn($x) => e(money($x['net_amount'])), 'status' => fn($x) => badge($x['status']), 'paid_at' => fn($x) => e(fmt_date($x['paid_at']))], 'link' => fn($x) => '/payouts/' . $x['id']],
            ['title' => 'Documents', 'icon' => 'folder', 'rows' => DB::all("SELECT pd.id, dt.name AS doc, pd.status, pd.expiry_date, pd.created_at FROM partner_documents pd JOIN document_types dt ON dt.id = pd.document_type_id WHERE pd.partner_type = ? AND pd.partner_id = ? AND pd.deleted_at IS NULL ORDER BY pd.id DESC", [$kind, $id]),
                'columns' => ['doc' => 'Document', 'status' => 'Status', 'expiry_date' => 'Expiry', 'created_at' => 'Uploaded'],
                'render' => ['status' => fn($x) => badge($x['status']), 'expiry_date' => fn($x) => e(fmt_date($x['expiry_date'])), 'created_at' => fn($x) => e(fmt_date($x['created_at']))],
                'link' => fn($x) => '/partner-documents/' . $x['id'] . '/view',
                'action' => can('documents.upload') ? btn_link('Upload', '/partners/' . $kind . '/' . $id . '/documents/upload', 'upload', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Upload partner document']) : ''],
        ];
    }

    public function actions(array $row): array
    {
        $kind = $this->kind();
        $a = [];
        if (($row['status'] ?? '') === 'pending') {
            $a[] = ['label' => 'Approve', 'url' => "/partners/{$kind}/{$row['id']}/approve", 'icon' => 'check', 'post' => true, 'class' => 'btn-success', 'perm' => $kind === 'dsa' ? 'dsa.approve' : 'dealers.approve', 'confirm' => 'Approve and activate this partner?'];
            $a[] = ['label' => 'Reject', 'url' => "/partners/{$kind}/{$row['id']}/reject", 'icon' => 'x', 'post' => true, 'class' => 'btn-secondary', 'perm' => $kind === 'dsa' ? 'dsa.approve' : 'dealers.approve', 'confirm' => 'Reject this registration?', 'input' => 'reason', 'input_label' => 'Rejection reason', 'required' => true];
        }
        if (($row['status'] ?? '') === 'active' && can('users.create')) {
            $has = DB::value('SELECT COUNT(*) FROM users WHERE ' . ($kind === 'dsa' ? 'dsa_partner_id' : 'dealer_id') . ' = ? AND deleted_at IS NULL', [$row['id']]);
            $a[] = $has ? ['label' => 'Portal login active', 'url' => '/users?q=' . urlencode((string) $row['email']), 'icon' => 'user-check']
                : ['label' => 'Create portal login', 'url' => "/partners/{$kind}/{$row['id']}/login", 'icon' => 'key-round', 'post' => true, 'confirm' => 'Create a partner portal account and email the temporary password to ' . ($row['email'] ?: 'the partner') . '?'];
        }
        $a[] = ['label' => 'Statement (PDF)', 'url' => "/partners/{$kind}/{$row['id']}/statement", 'icon' => 'file-down', 'perm' => 'commissions.view'];
        return $a;
    }
}

final class DsaPartners extends PartnerResource
{
    public string $slug = 'dsa-partners', $table = 'dsa_partners', $title = 'DSA Partners', $singular = 'DSA partner', $icon = 'handshake', $perm = 'dsa';
    public array $permMap = ['export' => 'dsa.view'];
    public array $searchable = ['name', 'dsa_code', 'mobile', 'business_name', 'city'];
    public ?array $numbering = ['column' => 'dsa_code', 'type' => 'dsa'];
    protected function kind(): string { return 'dsa'; }
    public function fields(): array
    {
        return [
            'dsa_code' => ['label' => 'DSA code', 'list' => true, 'form' => false],
            'partner_type' => ['label' => 'Partner type', 'type' => 'select', 'required' => true, 'options' => ['individual' => 'Individual', 'business' => 'Business'], 'list' => true, 'filter' => true],
            'name' => ['label' => 'Name', 'required' => true, 'list' => true],
            'business_name' => ['label' => 'Business name', 'show_when' => 'partner_type=business'],
            'contact_person' => ['label' => 'Contact person'],
            'mobile' => ['label' => 'Mobile', 'type' => 'mobile', 'required' => true, 'list' => true],
            'alt_mobile' => ['label' => 'Alternate mobile', 'type' => 'mobile'],
            'email' => ['label' => 'Email', 'type' => 'email'],
            'city' => ['label' => 'City', 'list' => true],
            'state' => ['label' => 'State', 'type' => 'select', 'options' => self::states()],
            'pincode' => ['label' => 'PIN code', 'rules' => 'pincode'],
            'address' => ['label' => 'Address', 'type' => 'textarea', 'max' => 500],
            'pan' => ['label' => 'PAN', 'type' => 'secret', 'rules' => 'pan', 'section' => 'Tax & bank (encrypted)'],
            'gstin' => ['label' => 'GSTIN', 'rules' => 'gstin'],
            'bank_name' => ['label' => 'Bank name'],
            'bank_account' => ['label' => 'Bank account number', 'type' => 'secret', 'rules' => 'bank_account'],
            'bank_ifsc' => ['label' => 'IFSC', 'rules' => 'ifsc'],
            'branch_id' => ['label' => 'Assigned branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'list' => true, 'filter' => true, 'section' => 'Assignment'],
            'relationship_manager_id' => ['label' => 'Relationship manager', 'type' => 'relation', 'relation' => self::userRelation(), 'list' => true],
            'distributor_id' => ['label' => 'Under distributor', 'type' => 'relation', 'relation' => ['distributors', '{a}.name']],
            'agreement_file_id' => ['label' => 'Signed agreement (PDF)', 'type' => 'file', 'ext' => ['pdf'], 'accept' => '.pdf'],
            'agreement_valid_till' => ['label' => 'Agreement valid till', 'type' => 'date'],
            'verification_status' => ['label' => 'Verification', 'type' => 'select', 'options' => ['pending' => 'Pending', 'verified' => 'Verified', 'rejected' => 'Rejected'], 'list' => true, 'filter' => true, 'badge' => true, 'form' => false],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['pending' => 'Pending approval', 'active' => 'Active', 'inactive' => 'Inactive', 'suspended' => 'Suspended'], 'list' => true, 'filter' => true, 'badge' => true, 'form' => false],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 1000],
        ];
    }
}

final class Dealers extends PartnerResource
{
    public string $slug = 'dealers', $table = 'dealers', $title = 'Dealers', $singular = 'Dealer', $icon = 'store', $perm = 'dealers';
    public array $permMap = ['export' => 'dealers.view'];
    public array $searchable = ['showroom_name', 'dealer_code', 'mobile', 'contact_person', 'city', 'vehicle_brands'];
    public ?array $numbering = ['column' => 'dealer_code', 'type' => 'dealer'];
    public string $labelColumn = 'showroom_name';
    protected function kind(): string { return 'dealer'; }
    public function fields(): array
    {
        return [
            'dealer_code' => ['label' => 'Dealer code', 'list' => true, 'form' => false],
            'showroom_name' => ['label' => 'Showroom name', 'required' => true, 'list' => true],
            'business_type' => ['label' => 'Business type', 'type' => 'select', 'required' => true, 'options' => ['authorized_dealer' => 'Authorised dealer', 'multi_brand' => 'Multi-brand', 'used_car' => 'Used car dealer', 'sub_dealer' => 'Sub-dealer', 'other' => 'Other'], 'list' => true, 'filter' => true],
            'vehicle_brands' => ['label' => 'Vehicle brands', 'list' => true, 'help' => 'Comma-separated'],
            'contact_person' => ['label' => 'Contact person', 'required' => true],
            'mobile' => ['label' => 'Mobile', 'type' => 'mobile', 'required' => true, 'list' => true],
            'alt_mobile' => ['label' => 'Alternate mobile', 'type' => 'mobile'],
            'email' => ['label' => 'Email', 'type' => 'email'],
            'city' => ['label' => 'City', 'list' => true],
            'state' => ['label' => 'State', 'type' => 'select', 'options' => self::states()],
            'pincode' => ['label' => 'PIN code', 'rules' => 'pincode'],
            'address' => ['label' => 'Address', 'type' => 'textarea', 'max' => 500],
            'gstin' => ['label' => 'GSTIN', 'rules' => 'gstin', 'section' => 'Tax & bank (encrypted)'],
            'pan' => ['label' => 'PAN', 'type' => 'secret', 'rules' => 'pan'],
            'bank_name' => ['label' => 'Bank name'],
            'bank_account' => ['label' => 'Bank account number', 'type' => 'secret', 'rules' => 'bank_account'],
            'bank_ifsc' => ['label' => 'IFSC', 'rules' => 'ifsc'],
            'branch_id' => ['label' => 'Assigned branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'list' => true, 'filter' => true, 'section' => 'Assignment'],
            'relationship_manager_id' => ['label' => 'Relationship manager', 'type' => 'relation', 'relation' => self::userRelation(), 'list' => true],
            'distributor_id' => ['label' => 'Under distributor', 'type' => 'relation', 'relation' => ['distributors', '{a}.name']],
            'agreement_file_id' => ['label' => 'Dealer agreement (PDF)', 'type' => 'file', 'ext' => ['pdf'], 'accept' => '.pdf'],
            'agreement_valid_till' => ['label' => 'Agreement valid till', 'type' => 'date'],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['pending' => 'Pending approval', 'active' => 'Active', 'inactive' => 'Inactive', 'rejected' => 'Rejected'], 'list' => true, 'filter' => true, 'badge' => true, 'form' => false],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 1000],
        ];
    }
}

/* ======================= Customers & vehicles ======================= */

final class Customers extends Resource
{
    public string $slug = 'customers', $table = 'customers', $title = 'Customers', $singular = 'Customer', $icon = 'contact-round', $perm = 'customers';
    public ?array $scope = ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']];
    public array $searchable = ['name', 'mobile', 'customer_code', 'email', 'city'];
    public ?array $numbering = ['column' => 'customer_code', 'type' => 'customer'];
    public function fields(): array
    {
        $sensitive = Auth::can('customers.sensitive');
        return [
            'customer_code' => ['label' => 'Customer ID', 'list' => true, 'form' => false],
            'name' => ['label' => 'Full name', 'required' => true, 'list' => true],
            'mobile' => ['label' => 'Mobile', 'type' => 'mobile', 'required' => true, 'list' => true],
            'alt_mobile' => ['label' => 'Alternate mobile', 'type' => 'mobile'],
            'email' => ['label' => 'Email', 'type' => 'email'],
            'dob' => ['label' => 'Date of birth', 'type' => 'date'],
            'gender' => ['label' => 'Gender', 'type' => 'select', 'options' => ['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'undisclosed' => 'Prefer not to say']],
            'pan' => ['label' => 'PAN', 'type' => 'secret', 'rules' => 'pan', 'form' => $sensitive, 'hide_show' => !$sensitive],
            'city' => ['label' => 'City', 'list' => true],
            'state' => ['label' => 'State', 'type' => 'select', 'options' => self::states()],
            'pincode' => ['label' => 'PIN code', 'rules' => 'pincode'],
            'address' => ['label' => 'Address', 'type' => 'textarea', 'max' => 500],
            'employment_type' => ['label' => 'Employment', 'type' => 'select', 'options' => self::employmentTypes(), 'section' => 'Income', 'filter' => true],
            'employer_name' => ['label' => 'Employer', 'show_when' => 'employment_type=salaried'],
            'business_name' => ['label' => 'Business name', 'show_when' => 'employment_type=self_employed_business,self_employed_professional'],
            'monthly_income' => ['label' => 'Monthly income (₹)', 'type' => 'money'],
            'branch_id' => ['label' => 'Branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'list' => true, 'filter' => true, 'section' => 'Ownership'],
            'relationship_manager_id' => ['label' => 'Relationship manager', 'type' => 'relation', 'relation' => self::userRelation(), 'list' => true],
            'notes' => ['label' => 'Notes', 'type' => 'textarea'],
        ];
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        $dup = DB::one('SELECT id, customer_code, name FROM customers WHERE mobile = ? AND deleted_at IS NULL AND id <> ?', [$data['mobile'], $existing['id'] ?? 0]);
        if ($dup && \App\Core\Request::str('confirm_duplicate') !== '1') {
            throw new \App\Core\ValidationException(['mobile' => "Customer {$dup['customer_code']} ({$dup['name']}) already uses this mobile. Open that profile instead, or resubmit with duplicate confirmation."]);
        }
        if (!$existing && empty($data['branch_id'])) $data['branch_id'] = Auth::user()['branch_id'] ?? null;
        if (!$existing && empty($data['relationship_manager_id'])) $data['relationship_manager_id'] = Auth::id();
        return $data;
    }
    public function actions(array $row): array
    {
        return [
            ['label' => '360° view', 'url' => '/customers/' . $row['id'] . '/360', 'icon' => 'scan-eye', 'class' => 'btn-primary'],
            ['label' => 'Call', 'url' => tel_link($row['mobile']), 'icon' => 'phone'],
            ['label' => 'WhatsApp', 'url' => whatsapp_link($row['mobile']), 'icon' => 'message-circle'],
        ];
    }
}

final class Vehicles extends Resource
{
    public string $slug = 'vehicles', $table = 'vehicles', $title = 'Vehicles', $singular = 'Vehicle', $icon = 'car-front', $perm = 'customers';
    public array $permMap = ['export' => 'customers.export'];
    public array $searchable = ['make', 'model', 'registration_number'];
    public string $labelColumn = 'model';
    public function extraWhere(): array
    {
        [$w, $p] = Scope::where('c', ['branch' => 'branch_id', 'owners' => ['relationship_manager_id', 'created_by']]);
        return ['(t.customer_id IS NULL AND t.created_by = ? OR t.customer_id IN (SELECT c.id FROM customers c WHERE ' . $w . '))', [Auth::id(), ...$p]];
    }
    public function fields(): array
    {
        return [
            'customer_id' => ['label' => 'Customer', 'type' => 'relation', 'relation' => ['customers', "CONCAT({a}.name, ' · ', {a}.mobile)"], 'list' => true],
            'make' => ['label' => 'Make', 'required' => true, 'list' => true],
            'model' => ['label' => 'Model', 'required' => true, 'list' => true],
            'variant' => ['label' => 'Variant'],
            'manufacturing_year' => ['label' => 'Manufacturing year', 'type' => 'year', 'list' => true],
            'registration_number' => ['label' => 'Registration no.', 'rules' => 'vehicle_reg', 'list' => true],
            'fuel_type' => ['label' => 'Fuel', 'type' => 'select', 'options' => ['petrol' => 'Petrol', 'diesel' => 'Diesel', 'cng' => 'CNG', 'electric' => 'Electric', 'hybrid' => 'Hybrid', 'other' => 'Other']],
            'vehicle_condition' => ['label' => 'Condition', 'type' => 'select', 'required' => true, 'options' => ['new' => 'New', 'used' => 'Used'], 'list' => true, 'filter' => true],
            'vehicle_value' => ['label' => 'Vehicle value (₹)', 'type' => 'money', 'list' => true],
            'dealer_id' => ['label' => 'Dealer', 'type' => 'relation', 'relation' => ['dealers', '{a}.showroom_name']],
            'insurance_valid_till' => ['label' => 'Insurance valid till', 'type' => 'date'],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 500],
        ];
    }
    public function label(array $row): string
    {
        return trim($row['make'] . ' ' . $row['model'] . ' ' . ($row['registration_number'] ?? ''));
    }
}

final class RtoRequests extends Resource
{
    public string $slug = 'rto-requests', $table = 'rto_requests', $title = 'RTO Services', $singular = 'RTO request', $icon = 'car', $perm = 'rto';
    public array $permMap = ['export' => 'rto.view'];
    public ?array $scope = ['branch' => 'branch_id', 'owners' => ['assigned_to', 'created_by']];
    public array $searchable = ['request_no', 'rto_office', 'external_reference'];
    public ?array $numbering = ['column' => 'request_no', 'type' => 'rto'];
    public string $labelColumn = 'request_no';
    public string $description = 'Internal tracking of RTO assistance. No government system integration — references are entered manually.';
    public const SERVICES = ['registration' => 'Vehicle registration', 'ownership_transfer' => 'Ownership transfer', 'hypothecation_addition' => 'Hypothecation addition', 'hypothecation_removal' => 'Hypothecation removal', 'noc' => 'NOC', 'rc_duplicate' => 'Duplicate RC', 'address_change' => 'RC address change', 'other' => 'Other'];
    public const STATUSES = ['new' => 'New', 'documents_pending' => 'Documents pending', 'in_progress' => 'In progress', 'submitted_to_rto' => 'Submitted to RTO', 'completed' => 'Completed', 'on_hold' => 'On hold', 'cancelled' => 'Cancelled'];
    public function fields(): array
    {
        return [
            'request_no' => ['label' => 'Request no.', 'list' => true, 'form' => false],
            'service_type' => ['label' => 'Service', 'type' => 'select', 'required' => true, 'options' => self::SERVICES, 'list' => true, 'filter' => true],
            'customer_id' => ['label' => 'Customer', 'type' => 'relation', 'required' => true, 'relation' => ['customers', "CONCAT({a}.name, ' · ', {a}.mobile)"], 'list' => true],
            'vehicle_id' => ['label' => 'Vehicle', 'type' => 'relation', 'relation' => ['vehicles', "CONCAT({a}.make, ' ', {a}.model, ' ', COALESCE({a}.registration_number, ''))"]],
            'loan_application_id' => ['label' => 'Linked loan application', 'type' => 'relation', 'relation' => ['loan_applications', '{a}.application_no']],
            'branch_id' => ['label' => 'Branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'filter' => true],
            'assigned_to' => ['label' => 'Assigned to', 'type' => 'relation', 'relation' => self::userRelation(), 'list' => true],
            'rto_office' => ['label' => 'RTO office'],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => self::STATUSES, 'list' => true, 'filter' => true, 'badge' => true, 'form' => false],
            'service_charge' => ['label' => 'Service charge (₹)', 'type' => 'money', 'required' => true, 'default' => '0', 'list' => true, 'section' => 'Charges'],
            'govt_fee' => ['label' => 'Government fee collected (₹)', 'type' => 'money', 'required' => true, 'default' => '0'],
            'amount_received' => ['label' => 'Amount received (₹)', 'type' => 'money', 'required' => true, 'default' => '0'],
            'expected_completion_date' => ['label' => 'Expected completion', 'type' => 'date', 'list' => true],
            'external_reference' => ['label' => 'External reference (manual)'],
            'remarks' => ['label' => 'Remarks', 'type' => 'textarea'],
        ];
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        if (!$existing && empty($data['branch_id'])) $data['branch_id'] = Auth::user()['branch_id'] ?? null;
        return $data;
    }
    public function afterSave(int $id, array $data, ?array $existing): void
    {
        if (!$existing) DB::insert('rto_request_history', ['rto_request_id' => $id, 'from_status' => null, 'to_status' => 'new', 'remarks' => 'Request created', 'changed_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s')]);
        if (!empty($data['assigned_to']) && (int) $data['assigned_to'] !== (int) ($existing['assigned_to'] ?? 0)) {
            \App\Core\Notifier::send((int) $data['assigned_to'], 'task', 'RTO request assigned', 'An RTO service request has been assigned to you.', '/rto-requests/' . $id);
        }
    }
    public function actions(array $row): array
    {
        return [['label' => 'Update status', 'url' => '/rto-requests/' . $row['id'] . '/status', 'icon' => 'refresh-cw', 'class' => 'btn-primary', 'slideover' => true, 'perm' => 'rto.edit'],
            ['label' => 'Upload document', 'url' => '/rto-requests/' . $row['id'] . '/documents/upload', 'icon' => 'upload', 'slideover' => true, 'perm' => 'documents.upload']];
    }
    public function tabs(array $row): array
    {
        $checklist = DB::all('SELECT dt.id, dt.name, (SELECT COUNT(*) FROM rto_documents rd WHERE rd.rto_request_id = ? AND rd.document_type_id = dt.id) AS uploaded FROM rto_service_checklists c JOIN document_types dt ON dt.id = c.document_type_id WHERE c.service_type = ?', [$row['id'], $row['service_type']]);
        return [
            ['title' => 'Document checklist', 'icon' => 'list-checks', 'rows' => $checklist, 'columns' => ['name' => 'Document', 'uploaded' => 'Status'], 'render' => ['uploaded' => fn($x) => $x['uploaded'] ? badge('verified', 'Received') : badge('pending', 'Missing')],
                'action' => can('settings.edit') ? btn_link('Configure checklist', '/settings/rto-checklists', 'settings-2', 'btn-ghost btn-sm') : ''],
            ['title' => 'Documents', 'icon' => 'folder', 'rows' => DB::all('SELECT rd.id, rd.file_id, dt.name, rd.is_completion_document, rd.created_at FROM rto_documents rd JOIN document_types dt ON dt.id = rd.document_type_id WHERE rd.rto_request_id = ? ORDER BY rd.id DESC', [$row['id']]),
                'columns' => ['name' => 'Document', 'is_completion_document' => 'Type', 'created_at' => 'Uploaded', 'file_id' => ''],
                'render' => ['is_completion_document' => fn($x) => $x['is_completion_document'] ? badge('completed', 'Completion') : badge('info', 'Supporting'), 'created_at' => fn($x) => e(fmt_datetime($x['created_at'])), 'file_id' => fn($x) => '<a class="link" href="' . e(url('/rto-documents/' . $x['id'] . '/view')) . '" target="_blank" rel="noopener">View</a>']],
            ['title' => 'Status history', 'icon' => 'history', 'rows' => DB::all('SELECT h.*, u.name AS by_name FROM rto_request_history h LEFT JOIN users u ON u.id = h.changed_by WHERE h.rto_request_id = ? ORDER BY h.id DESC', [$row['id']]),
                'columns' => ['created_at' => 'When', 'to_status' => 'Status', 'remarks' => 'Remarks', 'by_name' => 'By'],
                'render' => ['created_at' => fn($x) => e(fmt_datetime($x['created_at'])), 'to_status' => fn($x) => badge($x['to_status'], self::STATUSES[$x['to_status']] ?? null)]],
        ];
    }
}

/* ======================= Recruitment ======================= */

final class RecruitmentJobs extends Resource
{
    public string $slug = 'jobs', $table = 'recruitment_jobs', $title = 'Job Openings', $singular = 'Job opening', $icon = 'briefcase', $perm = 'recruitment';
    public array $permMap = ['export' => 'recruitment.view'];
    public array $searchable = ['title', 'job_code'];
    public ?array $numbering = ['column' => 'job_code', 'type' => 'job'];
    public string $labelColumn = 'title';
    public function fields(): array
    {
        return [
            'job_code' => ['label' => 'Job code', 'list' => true, 'form' => false],
            'title' => ['label' => 'Job title', 'required' => true, 'list' => true],
            'department_id' => ['label' => 'Department', 'type' => 'relation', 'relation' => ['departments', '{a}.name'], 'list' => true, 'filter' => true],
            'designation_id' => ['label' => 'Designation', 'type' => 'relation', 'relation' => ['designations', '{a}.name']],
            'branch_id' => ['label' => 'Location / branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'list' => true, 'filter' => true],
            'openings' => ['label' => 'Openings', 'type' => 'int', 'required' => true, 'default' => 1, 'list' => true],
            'employment_type' => ['label' => 'Employment type', 'type' => 'select', 'required' => true, 'options' => ['full_time' => 'Full time', 'part_time' => 'Part time', 'contract' => 'Contract', 'intern' => 'Intern', 'consultant' => 'Consultant']],
            'experience_min' => ['label' => 'Experience from (years)', 'type' => 'decimal'],
            'experience_max' => ['label' => 'Experience to (years)', 'type' => 'decimal'],
            'salary_min' => ['label' => 'Budget from (₹ / year)', 'type' => 'money'],
            'salary_max' => ['label' => 'Budget to (₹ / year)', 'type' => 'money'],
            'hiring_manager_id' => ['label' => 'Hiring manager', 'type' => 'relation', 'relation' => self::employeeRelation()],
            'posted_on' => ['label' => 'Posted on', 'type' => 'date'],
            'closes_on' => ['label' => 'Closes on', 'type' => 'date', 'list' => true],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['draft' => 'Draft', 'open' => 'Open', 'on_hold' => 'On hold', 'closed' => 'Closed'], 'list' => true, 'filter' => true, 'badge' => true, 'default' => 'open'],
            'description' => ['label' => 'Job description', 'type' => 'textarea', 'rows' => 6],
            'requirements' => ['label' => 'Requirements', 'type' => 'textarea', 'rows' => 4],
        ];
    }
    public function tabs(array $row): array
    {
        return [['title' => 'Candidates', 'icon' => 'users', 'rows' => DB::all('SELECT id, name, mobile, experience_years, stage, rating FROM candidates WHERE job_id = ? AND deleted_at IS NULL ORDER BY id DESC', [$row['id']]),
            'columns' => ['name' => 'Candidate', 'mobile' => 'Mobile', 'experience_years' => 'Experience', 'stage' => 'Stage', 'rating' => 'Rating'],
            'render' => ['stage' => fn($x) => badge($x['stage']), 'rating' => fn($x) => $x['rating'] ? e(str_repeat('★', (int) $x['rating'])) : '—'], 'link' => fn($x) => '/candidates/' . $x['id'],
            'action' => can('recruitment.create') ? btn_link('Add candidate', '/candidates/create?job_id=' . $row['id'], 'user-plus', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Add candidate']) : '']];
    }
}

final class Candidates extends Resource
{
    public string $slug = 'candidates', $table = 'candidates', $title = 'Candidates', $singular = 'Candidate', $icon = 'user-search', $perm = 'recruitment';
    public array $permMap = ['export' => 'recruitment.view'];
    public array $searchable = ['name', 'mobile', 'email', 'current_company'];
    public const STAGES = ['applied' => 'Applied', 'screening' => 'Screening', 'shortlisted' => 'Shortlisted', 'interview' => 'Interview', 'selected' => 'Selected', 'offered' => 'Offered', 'hired' => 'Hired', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'];
    public function fields(): array
    {
        return [
            'job_id' => ['label' => 'Job opening', 'type' => 'relation', 'relation' => ['recruitment_jobs', "CONCAT({a}.title, ' (', {a}.job_code, ')')"], 'list' => true, 'filter' => true],
            'name' => ['label' => 'Name', 'required' => true, 'list' => true],
            'mobile' => ['label' => 'Mobile', 'type' => 'mobile', 'required' => true, 'list' => true],
            'email' => ['label' => 'Email', 'type' => 'email'],
            'city' => ['label' => 'City'],
            'current_company' => ['label' => 'Current company'],
            'experience_years' => ['label' => 'Experience (years)', 'type' => 'decimal', 'list' => true],
            'current_ctc' => ['label' => 'Current CTC (₹ / year)', 'type' => 'money'],
            'expected_ctc' => ['label' => 'Expected CTC (₹ / year)', 'type' => 'money'],
            'notice_days' => ['label' => 'Notice period (days)', 'type' => 'int'],
            'source' => ['label' => 'Source', 'help' => 'Referral, job portal, walk-in…'],
            'resume_file_id' => ['label' => 'Resume', 'type' => 'file', 'ext' => ['pdf', 'doc', 'docx'], 'accept' => '.pdf,.doc,.docx'],
            'stage' => ['label' => 'Stage', 'type' => 'select', 'required' => true, 'options' => self::STAGES, 'list' => true, 'filter' => true, 'badge' => true, 'default' => 'applied'],
            'rating' => ['label' => 'Rating (1-5)', 'type' => 'int', 'rules' => 'min:1|max:5'],
            'offered_ctc' => ['label' => 'Offered CTC (₹ / year)', 'type' => 'money', 'show_when' => 'stage=selected,offered,hired'],
            'expected_joining_date' => ['label' => 'Expected joining date', 'type' => 'date', 'show_when' => 'stage=selected,offered,hired'],
            'rejection_reason' => ['label' => 'Rejection reason', 'show_when' => 'stage=rejected'],
            'notes' => ['label' => 'Evaluation notes', 'type' => 'textarea'],
        ];
    }
    public function actions(array $row): array
    {
        $a = [];
        if ($row['resume_file_id']) $a[] = ['label' => 'Resume', 'url' => '/candidates/' . $row['id'] . '/resume', 'icon' => 'file-text'];
        $a[] = ['label' => 'Schedule interview', 'url' => '/interviews/create?candidate_id=' . $row['id'], 'icon' => 'calendar-plus', 'slideover' => true, 'perm' => 'recruitment.create'];
        if (in_array($row['stage'], ['selected', 'offered'], true)) $a[] = ['label' => 'Offer letter', 'url' => '/letters/generate?type=offer&candidate_id=' . $row['id'], 'icon' => 'file-signature', 'perm' => 'recruitment.letters', 'slideover' => true];
        if (in_array($row['stage'], ['selected', 'offered'], true) && !$row['employee_id']) $a[] = ['label' => 'Convert to employee', 'url' => '/candidates/' . $row['id'] . '/convert', 'icon' => 'user-check', 'class' => 'btn-primary', 'perm' => 'employees.create'];
        if ($row['employee_id']) $a[] = ['label' => 'Employee profile', 'url' => '/employees/' . $row['employee_id'], 'icon' => 'id-card'];
        return $a;
    }
    public function tabs(array $row): array
    {
        return [['title' => 'Interviews', 'icon' => 'calendar', 'rows' => DB::all('SELECT i.*, u.name AS interviewer FROM interviews i LEFT JOIN users u ON u.id = i.interviewer_id WHERE i.candidate_id = ? ORDER BY i.scheduled_at DESC', [$row['id']]),
            'columns' => ['round_name' => 'Round', 'scheduled_at' => 'When', 'interviewer' => 'Interviewer', 'status' => 'Status', 'recommendation' => 'Recommendation'],
            'render' => ['scheduled_at' => fn($x) => e(fmt_datetime($x['scheduled_at'])), 'status' => fn($x) => badge($x['status']), 'recommendation' => fn($x) => e(humanize($x['recommendation']))],
            'link' => fn($x) => '/interviews/' . $x['id']]];
    }
}

final class Interviews extends Resource
{
    public string $slug = 'interviews', $table = 'interviews', $title = 'Interviews', $singular = 'Interview', $icon = 'calendar-clock', $perm = 'recruitment';
    public array $permMap = ['export' => 'recruitment.view'];
    public bool $softDelete = false;
    public string $defaultSort = 't.scheduled_at DESC';
    public string $labelColumn = 'round_name';
    public function fields(): array
    {
        return [
            'candidate_id' => ['label' => 'Candidate', 'type' => 'relation', 'required' => true, 'relation' => ['candidates', "CONCAT({a}.name, ' · ', {a}.mobile)"], 'list' => true],
            'round_name' => ['label' => 'Round', 'required' => true, 'list' => true, 'default' => 'Round 1'],
            'scheduled_at' => ['label' => 'Date & time', 'type' => 'datetime', 'required' => true, 'list' => true, 'filter' => true],
            'mode' => ['label' => 'Mode', 'type' => 'select', 'required' => true, 'options' => ['in_person' => 'In person', 'phone' => 'Phone', 'video' => 'Video'], 'list' => true],
            'interviewer_id' => ['label' => 'Interviewer', 'type' => 'relation', 'relation' => self::userRelation(), 'list' => true],
            'location' => ['label' => 'Location / meeting link'],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['scheduled' => 'Scheduled', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'No show'], 'list' => true, 'filter' => true, 'badge' => true, 'default' => 'scheduled'],
            'rating' => ['label' => 'Rating (1-5)', 'type' => 'int', 'rules' => 'min:1|max:5', 'show_when' => 'status=completed'],
            'recommendation' => ['label' => 'Recommendation', 'type' => 'select', 'options' => ['strong_yes' => 'Strong yes', 'yes' => 'Yes', 'maybe' => 'Maybe', 'no' => 'No'], 'show_when' => 'status=completed'],
            'feedback' => ['label' => 'Feedback', 'type' => 'textarea', 'rows' => 5],
        ];
    }
    public function afterSave(int $id, array $data, ?array $existing): void
    {
        if (!$existing) {
            DB::query("UPDATE candidates SET stage = 'interview' WHERE id = ? AND stage IN ('applied','screening','shortlisted')", [$data['candidate_id']]);
            if (!empty($data['interviewer_id'])) \App\Core\Notifier::send((int) $data['interviewer_id'], 'task', 'Interview scheduled', 'You are the interviewer on ' . fmt_datetime($data['scheduled_at']) . '.', '/interviews/' . $id);
        }
    }
}

/* ======================= Performance ======================= */

final class Targets extends Resource
{
    public string $slug = 'targets', $table = 'targets', $title = 'Targets', $singular = 'Target', $icon = 'crosshair', $perm = 'performance';
    public array $permMap = ['export' => 'performance.view'];
    public ?array $scope = ['employee' => 'employee_id', 'branch' => 'branch_id'];
    public bool $softDelete = false;
    public string $defaultSort = 't.period_start DESC';
    public string $labelColumn = 'id';
    public function fields(): array
    {
        return [
            'assignee_type' => ['label' => 'Target for', 'type' => 'select', 'required' => true, 'options' => ['employee' => 'Employee', 'branch' => 'Branch', 'dsa' => 'DSA partner', 'dealer' => 'Dealer'], 'list' => true, 'filter' => true, 'default' => 'employee'],
            'employee_id' => ['label' => 'Employee', 'type' => 'relation', 'relation' => self::employeeRelation(), 'list' => true, 'show_when' => 'assignee_type=employee'],
            'branch_id' => ['label' => 'Branch', 'type' => 'relation', 'relation' => self::branchRelation(), 'list' => true, 'show_when' => 'assignee_type=branch'],
            'dsa_partner_id' => ['label' => 'DSA partner', 'type' => 'relation', 'relation' => ['dsa_partners', '{a}.name'], 'show_when' => 'assignee_type=dsa'],
            'dealer_id' => ['label' => 'Dealer', 'type' => 'relation', 'relation' => ['dealers', '{a}.showroom_name'], 'show_when' => 'assignee_type=dealer'],
            'kpi_id' => ['label' => 'KPI', 'type' => 'relation', 'required' => true, 'relation' => ['kpis', '{a}.name', 'x.is_active = 1'], 'list' => true, 'filter' => true],
            'period_type' => ['label' => 'Period', 'type' => 'select', 'required' => true, 'options' => ['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'annual' => 'Annual'], 'list' => true, 'filter' => true],
            'period_start' => ['label' => 'Period start', 'type' => 'date', 'required' => true, 'list' => true],
            'period_end' => ['label' => 'Period end', 'type' => 'date', 'required' => true, 'rules' => 'after_or_equal:period_start'],
            'target_value' => ['label' => 'Target value', 'type' => 'decimal', 'required' => true, 'list' => true],
            'manual_achieved' => ['label' => 'Achieved (manual KPIs only)', 'type' => 'decimal'],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 500],
        ];
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        $need = ['employee' => 'employee_id', 'branch' => 'branch_id', 'dsa' => 'dsa_partner_id', 'dealer' => 'dealer_id'][$data['assignee_type']];
        if (empty($data[$need])) throw \App\Core\ValidationException::one($need, 'Select who this target is for.');
        foreach (['employee_id', 'branch_id', 'dsa_partner_id', 'dealer_id'] as $c) if ($c !== $need) $data[$c] = null;
        return $data;
    }
    public function label(array $row): string
    {
        return ($row['kpi_id__label'] ?? 'Target') . ' · ' . fmt_date($row['period_start']);
    }
}

final class Goals extends Resource
{
    public string $slug = 'goals', $table = 'goals', $title = 'Goals', $singular = 'Goal', $icon = 'flag', $perm = 'performance';
    public array $permMap = ['export' => 'performance.view'];
    public ?array $scope = ['employee' => 'employee_id', 'owners' => ['created_by']];
    public bool $softDelete = false;
    public string $labelColumn = 'title';
    public function fields(): array
    {
        return [
            'title' => ['label' => 'Goal', 'required' => true, 'list' => true, 'col' => 'full'],
            'scope' => ['label' => 'Scope', 'type' => 'select', 'required' => true, 'options' => ['individual' => 'Individual', 'team' => 'Team'], 'list' => true, 'filter' => true],
            'employee_id' => ['label' => 'Owner / team lead', 'type' => 'relation', 'required' => true, 'relation' => self::employeeRelation(), 'list' => true],
            'department_id' => ['label' => 'Department (team goals)', 'type' => 'relation', 'relation' => ['departments', '{a}.name'], 'show_when' => 'scope=team'],
            'start_date' => ['label' => 'Start', 'type' => 'date'],
            'due_date' => ['label' => 'Due', 'type' => 'date', 'list' => true],
            'progress' => ['label' => 'Progress %', 'type' => 'int', 'rules' => 'min:0|max:100', 'default' => 0, 'list' => true],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['not_started' => 'Not started', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'], 'list' => true, 'filter' => true, 'badge' => true],
            'description' => ['label' => 'Description', 'type' => 'textarea', 'max' => 1000],
        ];
    }
    public function display(string $name, array $row): string
    {
        if ($name === 'progress') return '<div class="flex items-center gap-2"><div class="h-1.5 w-20 rounded-full bg-ink-100 dark:bg-ink-800"><div class="h-1.5 rounded-full bg-brand-600" style="width:' . (int) $row['progress'] . '%"></div></div><span class="text-xs">' . (int) $row['progress'] . '%</span></div>';
        return parent::display($name, $row);
    }
}

final class Pips extends Resource
{
    public string $slug = 'pips', $table = 'pips', $title = 'Performance Improvement Plans', $singular = 'PIP', $icon = 'life-buoy', $perm = 'performance';
    public array $permMap = ['view' => 'performance.review', 'create' => 'performance.review', 'edit' => 'performance.review', 'delete' => 'performance.review', 'export' => 'performance.review'];
    public ?array $scope = ['employee' => 'employee_id'];
    public bool $softDelete = false;
    public string $labelColumn = 'id';
    public function fields(): array
    {
        return [
            'employee_id' => ['label' => 'Employee', 'type' => 'relation', 'required' => true, 'relation' => self::employeeRelation(), 'list' => true],
            'start_date' => ['label' => 'Start', 'type' => 'date', 'required' => true, 'list' => true],
            'end_date' => ['label' => 'End', 'type' => 'date', 'required' => true, 'list' => true, 'rules' => 'after_or_equal:start_date'],
            'status' => ['label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['active' => 'Active', 'extended' => 'Extended', 'completed' => 'Completed successfully', 'failed' => 'Not met', 'cancelled' => 'Cancelled'], 'list' => true, 'filter' => true, 'badge' => true],
            'objectives' => ['label' => 'Objectives', 'type' => 'textarea', 'required' => true],
            'support_plan' => ['label' => 'Support plan', 'type' => 'textarea'],
            'outcome_notes' => ['label' => 'Outcome notes', 'type' => 'textarea'],
        ];
    }
    public function label(array $row): string
    {
        return 'PIP · ' . ($row['employee_id__label'] ?? '');
    }
}

/* ======================= Commission rules ======================= */

final class CommissionRules extends Resource
{
    public string $slug = 'commission-rules', $table = 'commission_rules', $title = 'Commission Rules', $singular = 'Commission rule', $icon = 'percent', $perm = 'commissions';
    public array $permMap = ['view' => 'commissions.view', 'create' => 'commissions.configure', 'edit' => 'commissions.configure', 'delete' => 'commissions.configure', 'export' => 'commissions.view'];
    public array $searchable = ['name'];
    public string $defaultSort = 't.party_type ASC, t.priority DESC';
    public string $description = 'Rules are matched by party, lender, product and disbursement date; the most specific (then highest priority) wins. A snapshot of the rule is stored on each commission.';
    public function fields(): array
    {
        return [
            'name' => ['label' => 'Rule name', 'required' => true, 'list' => true, 'col' => 'full'],
            'party_type' => ['label' => 'Party', 'type' => 'select', 'required' => true, 'list' => true, 'filter' => true, 'options' => ['bank' => 'Bank / NBFC (receivable)', 'dsa' => 'DSA partner', 'dealer' => 'Dealer', 'distributor' => 'Distributor', 'employee' => 'Sales employee', 'team_leader' => 'Team leader', 'branch' => 'Branch']],
            'bank_partner_id' => ['label' => 'Lender (blank = any)', 'type' => 'relation', 'relation' => ['bank_partners', '{a}.name'], 'list' => true, 'filter' => true],
            'loan_product_id' => ['label' => 'Loan product (blank = any)', 'type' => 'relation', 'relation' => ['loan_products', '{a}.name'], 'list' => true],
            'dsa_partner_id' => ['label' => 'Specific DSA (blank = all)', 'type' => 'relation', 'relation' => ['dsa_partners', "CONCAT({a}.name, ' · ', {a}.dsa_code)"], 'show_when' => 'party_type=dsa'],
            'dealer_id' => ['label' => 'Specific dealer (blank = all)', 'type' => 'relation', 'relation' => ['dealers', '{a}.showroom_name'], 'show_when' => 'party_type=dealer'],
            'distributor_id' => ['label' => 'Specific distributor (blank = all)', 'type' => 'relation', 'relation' => ['distributors', '{a}.name'], 'show_when' => 'party_type=distributor'],
            'employee_id' => ['label' => 'Specific employee (blank = all)', 'type' => 'relation', 'relation' => self::employeeRelation(), 'show_when' => 'party_type=employee,team_leader'],
            'branch_id' => ['label' => 'Branch (blank = all)', 'type' => 'relation', 'relation' => self::branchRelation()],
            'calc_type' => ['label' => 'Calculation', 'type' => 'select', 'required' => true, 'options' => ['percent' => 'Percentage', 'fixed' => 'Fixed amount', 'slab' => 'Slab-based'], 'list' => true, 'section' => 'Calculation'],
            'value' => ['label' => 'Rate % or fixed ₹', 'type' => 'decimal', 'list' => true, 'show_when' => 'calc_type=percent,fixed'],
            'base' => ['label' => 'Calculated on', 'type' => 'select', 'required' => true, 'options' => ['disbursed_amount' => 'Disbursed loan amount', 'bank_commission' => 'Commission received from lender'], 'default' => 'disbursed_amount'],
            'tds_percent' => ['label' => 'TDS % (payables)', 'type' => 'decimal', 'help' => 'Enter the rate verified by Accounts; blank = none.'],
            'min_amount' => ['label' => 'Minimum per case (₹)', 'type' => 'money'],
            'max_amount' => ['label' => 'Cap per case (₹)', 'type' => 'money'],
            'effective_from' => ['label' => 'Effective from', 'type' => 'date', 'required' => true, 'list' => true],
            'effective_to' => ['label' => 'Effective to', 'type' => 'date', 'list' => true, 'rules' => 'after_or_equal:effective_from'],
            'priority' => ['label' => 'Priority', 'type' => 'int', 'default' => 0],
            'notes' => ['label' => 'Notes', 'type' => 'textarea', 'max' => 500],
        ] + ACTIVE;
    }
    public function beforeSave(array $data, ?array $existing): array
    {
        $data['direction'] = $data['party_type'] === 'bank' ? 'receivable' : 'payable';
        if ($data['calc_type'] !== 'slab' && ($data['value'] === null || $data['value'] === '')) throw \App\Core\ValidationException::one('value', 'Enter the rate or amount.');
        if ($data['party_type'] === 'bank' && $data['base'] === 'bank_commission') throw \App\Core\ValidationException::one('base', 'Lender commission must be calculated on the disbursed amount.');
        return $data;
    }
    public function toColumns(array $data): array
    {
        $c = parent::toColumns($data);
        $c['direction'] = $data['direction'];
        return $c;
    }
    public function tabs(array $row): array
    {
        if ($row['calc_type'] !== 'slab') return [];
        return [['title' => 'Slabs', 'icon' => 'layers', 'rows' => DB::all('SELECT * FROM commission_rule_slabs WHERE rule_id = ? ORDER BY min_amount', [$row['id']]),
            'columns' => ['min_amount' => 'From (₹)', 'max_amount' => 'To (₹)', 'calc_type' => 'Type', 'value' => 'Value'],
            'render' => ['min_amount' => fn($x) => e(money($x['min_amount'])), 'max_amount' => fn($x) => $x['max_amount'] === null ? 'No limit' : e(money($x['max_amount'])), 'value' => fn($x) => e($x['calc_type'] === 'percent' ? rtrim(rtrim($x['value'], '0'), '.') . '%' : money($x['value']))],
            'link' => fn($x) => '/commission-slabs/' . $x['id'],
            'action' => can('commissions.configure') ? btn_link('Add slab', '/commission-slabs/create?rule_id=' . $row['id'], 'plus', 'btn-secondary btn-sm', ['data-slideover' => '', 'data-title' => 'Add slab']) : '']];
    }
}

final class CommissionSlabs extends Resource
{
    public string $slug = 'commission-slabs', $table = 'commission_rule_slabs', $title = 'Commission Slabs', $singular = 'Slab', $icon = 'layers', $perm = 'commissions';
    public array $permMap = ['view' => 'commissions.configure', 'create' => 'commissions.configure', 'edit' => 'commissions.configure', 'delete' => 'commissions.configure'];
    public bool $softDelete = false;
    public ?string $createdByColumn = null;
    public string $labelColumn = 'min_amount';
    public string $description = 'Slab applies when the base amount is within [from, to]; the whole base is charged at that slab.';
    public function fields(): array
    {
        return [
            'rule_id' => ['label' => 'Rule', 'type' => 'relation', 'required' => true, 'relation' => ['commission_rules', '{a}.name', "x.calc_type = 'slab'"], 'list' => true],
            'min_amount' => ['label' => 'Base from (₹)', 'type' => 'money', 'required' => true, 'list' => true],
            'max_amount' => ['label' => 'Base to (₹)', 'type' => 'money', 'list' => true, 'help' => 'Blank = no upper limit'],
            'calc_type' => ['label' => 'Type', 'type' => 'select', 'required' => true, 'options' => ['percent' => 'Percentage', 'fixed' => 'Fixed amount'], 'list' => true],
            'value' => ['label' => 'Value', 'type' => 'decimal', 'required' => true, 'list' => true],
        ];
    }
}
