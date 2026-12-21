<?php
declare(strict_types=1);

namespace App\Services;

/** Single source of truth for permissions and the default role matrix. */
final class PermissionCatalog
{
    public const MODULES = [
        'dashboard' => ['view' => 'View dashboard', 'finance' => 'See financial figures on dashboards'],
        'organization' => ['view' => 'View branches, departments, designations', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete'],
        'employees' => ['view' => 'View employees', 'create' => 'Create employees', 'edit' => 'Edit employees', 'delete' => 'Delete employees', 'export' => 'Export employees', 'sensitive' => 'View PAN / bank details', 'documents' => 'Manage employee documents', 'lifecycle' => 'Confirm, promote, transfer, exit'],
        'attendance' => ['view' => 'View attendance', 'create' => 'Manual attendance entry', 'edit' => 'Edit attendance', 'approve' => 'Approve corrections', 'export' => 'Export attendance', 'configure' => 'Configure policies & holidays'],
        'shifts' => ['view' => 'View shifts', 'create' => 'Create shifts', 'edit' => 'Edit shifts & assignments', 'delete' => 'Delete shifts', 'approve' => 'Approve shift change requests'],
        'leave' => ['view' => 'View leave requests', 'approve' => 'Approve / reject leave', 'configure' => 'Configure leave types', 'adjust' => 'Adjust leave balances', 'export' => 'Export leave'],
        'payroll' => ['view' => 'View payroll', 'salary' => 'Manage salary structures', 'create' => 'Generate payroll', 'approve' => 'Approve payroll', 'lock' => 'Lock payroll', 'pay' => 'Record salary payments', 'configure' => 'Configure statutory rules', 'export' => 'Export payroll'],
        'recruitment' => ['view' => 'View recruitment', 'create' => 'Create jobs & candidates', 'edit' => 'Edit jobs & candidates', 'delete' => 'Delete', 'letters' => 'Generate HR letters'],
        'performance' => ['view' => 'View performance', 'create' => 'Create targets, goals, reviews', 'edit' => 'Edit', 'delete' => 'Delete targets, goals, KPIs', 'review' => 'Complete manager reviews'],
        'tickets' => ['view' => 'View all HR tickets', 'manage' => 'Resolve HR tickets'],
        'policies' => ['manage' => 'Manage company policies'],
        'leads' => ['view' => 'View leads', 'create' => 'Create leads', 'edit' => 'Edit leads', 'delete' => 'Delete leads', 'assign' => 'Assign / reassign leads', 'import' => 'Import leads', 'export' => 'Export leads', 'merge' => 'Merge leads'],
        'customers' => ['view' => 'View customers', 'create' => 'Create customers', 'edit' => 'Edit customers', 'delete' => 'Delete customers', 'export' => 'Export customers', 'sensitive' => 'View customer PAN'],
        'loans' => ['view' => 'View loan applications', 'create' => 'Create applications', 'edit' => 'Edit applications', 'stage' => 'Change application stage', 'submit' => 'Manage bank submissions', 'approve' => 'Record lender sanction / disbursement', 'delete' => 'Delete applications', 'export' => 'Export applications'],
        'documents' => ['view' => 'View document lists', 'upload' => 'Upload documents', 'verify' => 'Verify / reject documents', 'download' => 'Download documents', 'sensitive' => 'Access sensitive identity documents', 'delete' => 'Delete documents'],
        'products' => ['view' => 'View loan products', 'manage' => 'Manage loan products & workflow'],
        'banks' => ['view' => 'View banks & NBFCs', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete'],
        'dsa' => ['view' => 'View DSA partners', 'create' => 'Register DSA', 'edit' => 'Edit DSA', 'approve' => 'Approve / verify DSA', 'delete' => 'Delete DSA'],
        'dealers' => ['view' => 'View dealers', 'create' => 'Register dealer', 'edit' => 'Edit dealer', 'approve' => 'Approve dealer', 'delete' => 'Delete dealer'],
        'distributors' => ['view' => 'View distributors', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete'],
        'rto' => ['view' => 'View RTO services', 'create' => 'Create requests', 'edit' => 'Update requests', 'delete' => 'Delete requests'],
        'followups' => ['view' => 'View follow-ups', 'create' => 'Schedule follow-ups', 'edit' => 'Update follow-ups'],
        'tasks' => ['view' => 'View tasks', 'create' => 'Create tasks', 'edit' => 'Edit tasks', 'delete' => 'Delete tasks'],
        'commissions' => ['view' => 'View commissions', 'calculate' => 'Calculate commissions', 'approve' => 'Approve commissions', 'receive' => 'Record commission receipts', 'adjust' => 'Adjustments & reversals', 'configure' => 'Manage commission rules'],
        'payouts' => ['view' => 'View payouts', 'create' => 'Create payouts', 'approve' => 'Approve payouts', 'pay' => 'Record payout payment', 'cancel' => 'Cancel payouts'],
        'expenses' => ['view' => 'View expenses', 'create' => 'Submit expenses', 'approve_manager' => 'Manager approval', 'approve_accounts' => 'Accounts approval', 'pay' => 'Record payment'],
        'finance' => ['view' => 'Finance dashboard', 'reconcile' => 'Reconciliation'],
        'reports' => ['view' => 'View reports', 'hr' => 'HR reports', 'crm' => 'CRM reports', 'finance' => 'Finance reports', 'export' => 'Export reports', 'audit' => 'Audit reports'],
        'announcements' => ['manage' => 'Publish announcements'],
        'settings' => ['view' => 'View settings', 'edit' => 'Edit settings'],
        'users' => ['view' => 'View users', 'create' => 'Create users', 'edit' => 'Edit users & roles', 'suspend' => 'Suspend / reset users'],
        'roles' => ['manage' => 'Manage roles & permissions'],
        'audit' => ['view' => 'View audit & login logs'],
        'api' => ['manage' => 'Manage API keys & logs'],
        'backups' => ['manage' => 'Create & download backups'],
    ];

    /** Administration modules reserved for Super Admin. No role can hold them, whatever is stored in role_permissions. */
    public const SUPER_ONLY = ['organization', 'settings', 'api', 'audit', 'backups'];

    public static function superOnly(string $key): bool
    {
        return in_array(explode('.', $key, 2)[0], self::SUPER_ONLY, true);
    }

    /** MODULES without the Super Admin-only ones, for the role editor. */
    public static function grantable(): array
    {
        return array_diff_key(self::MODULES, array_flip(self::SUPER_ONLY));
    }

    public const ROLES = [
        'super_admin' => ['Super Admin', 'company', 'staff', 'Unrestricted access to every module.'],
        'company_admin' => ['Company Admin', 'company', 'staff', 'Administers the whole company.'],
        'hr_manager' => ['HR Manager', 'company', 'staff', 'Employees, attendance, leave, payroll, recruitment.'],
        'branch_manager' => ['Branch Manager', 'branch', 'staff', 'Runs a branch: team, CRM and approvals.'],
        'sales_manager' => ['Sales Manager', 'branch', 'staff', 'Sales pipeline, partners and team performance.'],
        'team_leader' => ['Team Leader', 'team', 'staff', 'Leads a sales team.'],
        'sales_executive' => ['Sales Executive', 'own', 'staff', 'Works own leads and applications.'],
        'telecaller' => ['Telecaller', 'own', 'staff', 'Calls and qualifies assigned leads.'],
        'loan_processing_executive' => ['Loan Processing Executive', 'branch', 'staff', 'Documentation, bank submissions, lender updates.'],
        'accounts_manager' => ['Accounts Manager', 'company', 'staff', 'Commissions, payouts, expenses, payroll approvals.'],
        'accountant' => ['Accountant', 'company', 'staff', 'Day-to-day finance entries.'],
        'employee' => ['Employee', 'own', 'staff', 'Self-service only.'],
        'dsa_partner' => ['DSA Partner', 'own', 'dsa', 'DSA partner portal.'],
        'dealer_partner' => ['Dealer Partner', 'own', 'dealer', 'Dealer partner portal.'],
    ];

    /** Default permissions per role ('*' = all actions of the module). */
    public static function defaults(): array
    {
        $crmBase = ['dashboard' => ['view'], 'banks' => ['view'], 'products' => ['view']];
        $self = ['tasks' => ['view', 'create', 'edit'], 'expenses' => ['view', 'create']];
        return [
            'company_admin' => array_fill_keys(array_keys(self::MODULES), ['*']),
            'hr_manager' => [
                'dashboard' => ['view'], 'organization' => ['*'], 'employees' => ['*'], 'attendance' => ['*'], 'shifts' => ['*'],
                'leave' => ['*'], 'payroll' => ['view', 'salary', 'create', 'configure', 'export'], 'recruitment' => ['*'],
                'performance' => ['*'], 'tickets' => ['*'], 'policies' => ['*'], 'announcements' => ['*'],
                'reports' => ['view', 'hr', 'export'], 'tasks' => ['*'], 'expenses' => ['view', 'create'], 'users' => ['view', 'create', 'edit'],
            ],
            'branch_manager' => self::merge($crmBase, $self, [
                'employees' => ['view'], 'attendance' => ['view', 'create', 'approve', 'export'], 'shifts' => ['view', 'approve'],
                'leave' => ['view', 'approve'], 'performance' => ['view', 'create', 'edit', 'review'],
                'leads' => ['view', 'create', 'edit', 'assign', 'import', 'export', 'merge'], 'customers' => ['view', 'create', 'edit', 'export'],
                'loans' => ['view', 'create', 'edit', 'stage', 'submit', 'export'], 'documents' => ['view', 'upload', 'verify', 'download'],
                'dsa' => ['view', 'create', 'edit'], 'dealers' => ['view', 'create', 'edit'], 'distributors' => ['view'],
                'rto' => ['*'], 'followups' => ['*'], 'tasks' => ['*'], 'commissions' => ['view'],
                'expenses' => ['view', 'create', 'approve_manager'], 'reports' => ['view', 'hr', 'crm', 'export'],
            ]),
            'sales_manager' => self::merge($crmBase, $self, [
                'attendance' => ['view', 'approve'], 'leave' => ['view', 'approve'], 'employees' => ['view'],
                'performance' => ['view', 'create', 'edit', 'review'],
                'leads' => ['view', 'create', 'edit', 'assign', 'import', 'export', 'merge'], 'customers' => ['view', 'create', 'edit', 'export'],
                'loans' => ['view', 'create', 'edit', 'stage', 'submit', 'export'], 'documents' => ['view', 'upload', 'download'],
                'dsa' => ['view', 'create', 'edit'], 'dealers' => ['view', 'create', 'edit'], 'followups' => ['*'], 'tasks' => ['*'],
                'expenses' => ['view', 'create', 'approve_manager'], 'reports' => ['view', 'crm', 'export'], 'commissions' => ['view'],
            ]),
            'team_leader' => self::merge($crmBase, $self, [
                'attendance' => ['view', 'approve'], 'leave' => ['view', 'approve'], 'performance' => ['view', 'review'],
                'leads' => ['view', 'create', 'edit', 'assign'], 'customers' => ['view', 'create', 'edit'],
                'loans' => ['view', 'create', 'edit', 'stage'], 'documents' => ['view', 'upload', 'download'],
                'followups' => ['*'], 'tasks' => ['*'], 'expenses' => ['view', 'create', 'approve_manager'], 'reports' => ['view', 'crm'],
            ]),
            'sales_executive' => self::merge($crmBase, $self, [
                'leads' => ['view', 'create', 'edit'], 'customers' => ['view', 'create', 'edit'], 'loans' => ['view', 'create', 'edit'],
                'documents' => ['view', 'upload', 'download'], 'followups' => ['view', 'create', 'edit'], 'rto' => ['view', 'create'],
            ]),
            'telecaller' => self::merge(['dashboard' => ['view'], 'products' => ['view']], $self, [
                'leads' => ['view', 'create', 'edit'], 'followups' => ['view', 'create', 'edit'],
            ]),
            'loan_processing_executive' => self::merge($crmBase, $self, [
                'leads' => ['view'], 'customers' => ['view', 'edit', 'sensitive'], 'loans' => ['view', 'edit', 'stage', 'submit', 'approve'],
                'documents' => ['*'], 'followups' => ['*'], 'tasks' => ['*'], 'rto' => ['*'], 'dsa' => ['view'], 'dealers' => ['view'],
            ]),
            'accounts_manager' => [
                'dashboard' => ['view', 'finance'], 'commissions' => ['*'], 'payouts' => ['*'], 'expenses' => ['*'], 'finance' => ['*'],
                'payroll' => ['view', 'approve', 'lock', 'pay', 'export'], 'reports' => ['view', 'finance', 'export'],
                'banks' => ['view'], 'dsa' => ['view'], 'dealers' => ['view'], 'distributors' => ['view'], 'loans' => ['view'], 'tasks' => ['*'],
            ],
            'accountant' => [
                'dashboard' => ['view', 'finance'], 'commissions' => ['view', 'calculate', 'receive'], 'payouts' => ['view', 'create'],
                'expenses' => ['view', 'create', 'approve_accounts', 'pay'], 'finance' => ['view'], 'payroll' => ['view', 'export'],
                'reports' => ['view', 'finance'], 'loans' => ['view'], 'banks' => ['view'], 'tasks' => ['view', 'create', 'edit'],
            ],
            'employee' => self::merge(['dashboard' => ['view']], $self),
            'dsa_partner' => [],
            'dealer_partner' => [],
        ];
    }

    private static function merge(array ...$sets): array
    {
        $out = [];
        foreach ($sets as $set) foreach ($set as $m => $acts) $out[$m] = array_values(array_unique([...($out[$m] ?? []), ...$acts]));
        return $out;
    }

    public static function allKeys(): array
    {
        $out = [];
        foreach (self::MODULES as $m => $actions) foreach ($actions as $a => $label) $out["{$m}.{$a}"] = [$m, $a, $label];
        return $out;
    }

    /** Inserts missing permissions (idempotent). */
    public static function sync(): void
    {
        foreach (self::allKeys() as $key => [$m, $a, $label]) {
            \App\Core\DB::query('INSERT INTO permissions (`key`, module, action, label) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE label = VALUES(label), module = VALUES(module), action = VALUES(action)', [$key, $m, $a, $label]);
        }
    }
}
